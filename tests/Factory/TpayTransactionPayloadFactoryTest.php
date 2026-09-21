<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Tests\Factory;

use Crehler\PaymentBundle\Application\Service\TransactionDescriptionRenderer;
use Crehler\PaymentBundle\Domain\Entity\Customer;
use Crehler\PaymentBundle\Domain\Entity\Order\{BillingAddress, Order};
use Crehler\PaymentBundle\Domain\Entity\OrderTransaction\{OrderTransaction, PaymentMethod, PaymentStatus};
use Crehler\PaymentBundle\Domain\ValueObjects\Money;
use Crehler\Tpay\Factory\TpayTransactionPayloadFactory;
use Crehler\Tpay\Handler\BankHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function mb_strlen;
use function str_repeat;
use function strlen;

final class TpayTransactionPayloadFactoryTest extends TestCase
{
    private const ORDER_ID = 'e7cd0a2b4f1e4c8ba9d6f30512c7bb41';
    private const TRANSACTION_ID = '4d2f9a1c8e3b47569012ab34cd56ef78';

    #[DataProvider('phoneProvider')]
    public function testNormalizePhoneStripsPolishPrefix(string $input, string $expected): void
    {
        $factory = new TpayTransactionPayloadFactory($this->renderer(''));
        $method = new ReflectionMethod($factory, 'normalizePhone');

        self::assertSame($expected, $method->invoke($factory, $input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function phoneProvider(): array
    {
        return [
            'plus 48 with spaces' => ['+48 555 666 444', '555666444'],
            'plus 48 no spaces' => ['+48555666444', '555666444'],
            'double zero 48 prefix' => ['0048 555 666 444', '555666444'],
            'bare 48 prefix' => ['48555666444', '555666444'],
            'mixed separators' => ['+48 (555) 666-444', '555666444'],
            'plain 9 digits unchanged' => ['555666444', '555666444'],
            'with dashes only' => ['555-666-444', '555666444'],
            'empty input' => ['', ''],
            'foreign +49 untouched' => ['+49 30 1234567', '49301234567'],
            'too short to strip' => ['48', '48'],
            'wrong length after 48' => ['4855566644', '4855566644'],
        ];
    }

    /**
     * The configured description carries the order id(s) that integrations map payments by.
     */
    public function testDescriptionCarriesTheRenderedTemplate(): void
    {
        $payload = $this->basePayload('74449 ' . self::ORDER_ID);

        self::assertSame('74449 ' . self::ORDER_ID, $payload['description']);
    }

    /**
     * Regression guard: hiddenDescription is the tr_crc key TpayNotificationSubscriber matches
     * notifications on. It is the only "clean" machine-readable field in the payload, which makes
     * it a tempting place to put an order id — doing so would silently break payment booking.
     */
    public function testHiddenDescriptionStaysTheOrderTransactionId(): void
    {
        $payload = $this->basePayload('74449 ' . self::ORDER_ID);

        self::assertSame(self::TRANSACTION_ID, $payload['hiddenDescription']);
    }

    /**
     * The factory must hand the gateway limit to the renderer — Tpay validates the field with
     * strlen(), so an over-long description fails the whole transaction.
     */
    public function testDescriptionIsCappedAtTheGatewayByteLimit(): void
    {
        $payload = $this->basePayload(str_repeat('x', 200));

        self::assertSame(128, strlen($payload['description']));
    }

    public function testPayerAddressCarriesTheTrimmedStreet(): void
    {
        $payload = $this->basePayload('74449', '  Testowa 1  ');

        self::assertSame('Testowa 1', $payload['payer']['address']);
    }

    /**
     * The SDK rejects a payer address shorter than 3 characters and throws before the request is
     * sent, which fails BLIK, bank transfer and card alike. An address with no street name holds
     * just the house number and is perfectly valid, so the field is dropped instead — everything
     * Tpay actually requires (email, name) still goes out.
     */
    #[DataProvider('shortStreetProvider')]
    public function testPayerAddressIsDroppedWhenTheGatewayWouldRejectIt(string $street): void
    {
        $payer = $this->basePayload('74449', $street)['payer'];

        self::assertArrayNotHasKey('address', $payer);
        self::assertSame('jan@example.com', $payer['email']);
        self::assertSame('Jan Kowalski', $payer['name']);
        self::assertSame('Gdańsk', $payer['city']);
        self::assertSame('80-000', $payer['code']);
    }

    /**
     * The gateway measures the limit with strlen(), so a two-character street built from a
     * multi-byte letter is long enough for it and must not be dropped.
     */
    public function testPayerAddressLengthIsMeasuredInBytesLikeTheGateway(): void
    {
        $payload = $this->basePayload('74449', 'Ła');

        self::assertSame(2, mb_strlen('Ła'));
        self::assertSame(3, strlen('Ła'));
        self::assertSame('Ła', $payload['payer']['address']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function shortStreetProvider(): array
    {
        return [
            'house number only' => ['61'],
            'single digit' => ['7'],
            'placeholder dash' => ['-'],
            'empty street' => [''],
            'two characters after trimming' => ['  12  '],
            'single multi-byte character' => ['Ł'],
        ];
    }

    /**
     * The paywall method rests entirely on this: a transaction with no `pay` object is what
     * makes Tpay return its own selection page rather than a redirect to one instrument.
     * The SDK agrees — Transaction::getRequiredFields() names amount, description and payer,
     * so `pay` is optional by contract, not by tolerance.
     *
     * An empty `pay` would not do. Pay::getRequiredFields() requires groupId, so sending the
     * key with nothing in it is a validation error, and sending channelId = 0 is a different
     * request again: still a bank transfer, landing on Tpay's bank list.
     */
    public function testTheBasePayloadCommitsToNoPaymentInstrument(): void
    {
        self::assertArrayNotHasKey('pay', $this->basePayload('Order 74449'));
    }

    public function testTheBankPayloadDoesCommitToOne(): void
    {
        $factory = new TpayTransactionPayloadFactory($this->renderer('Order 74449'));

        $payload = $factory->createBankPayload(
            $this->orderTransaction(),
            'https://example.test/return',
            'https://example.test/notify',
            64,
        );

        self::assertSame(['channelId' => 64], $payload['pay']);
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(string $renderedDescription, string $street = 'Testowa 1'): array
    {
        $factory = new TpayTransactionPayloadFactory($this->renderer($renderedDescription));

        return $factory->createBasePayload(
            $this->orderTransaction($street),
            'https://example.test/return',
            'https://example.test/notify',
        );
    }

    /**
     * Real renderer over a stubbed config: keeps the byte-limit contract between the two classes
     * under test instead of asserting against a mocked return value.
     */
    private function renderer(string $template): TransactionDescriptionRenderer
    {
        $systemConfigService = $this->createStub(SystemConfigService::class);
        $systemConfigService->method('getString')->willReturn($template);

        return new TransactionDescriptionRenderer(
            $systemConfigService,
            $this->createStub(EntityRepository::class),
            new EventDispatcher(),
            new NullLogger(),
        );
    }

    private function orderTransaction(string $street = 'Testowa 1'): OrderTransaction
    {
        $order = new Order(
            id: self::ORDER_ID,
            orderNumber: '74449',
            totalAmount: new Money(12300, 'PLN'),
            netAmount: new Money(10000, 'PLN'),
            shippingAmount: new Money(0, 'PLN'),
            currencyCode: 'PLN',
            customer: new Customer(
                id: 'c0ffee00000000000000000000000001',
                customerNumber: '10000',
                email: 'jan@example.com',
                firstName: 'Jan',
                lastName: 'Kowalski',
            ),
            billingAddress: new BillingAddress(
                id: 'b1111100000000000000000000000001',
                firstName: 'Jan',
                lastName: 'Kowalski',
                street: $street,
                city: 'Gdańsk',
                zipCode: '80-000',
                countryCode: 'PL',
                countryName: 'Polska',
            ),
            lineItems: [],
        );

        return new OrderTransaction(
            id: self::TRANSACTION_ID,
            paymentMethod: new PaymentMethod(
                id: 'aa11111111111111111111111111111f',
                handlerIdentifier: BankHandler::class,
                active: true,
                technicalName: 'payment_crehler_tpay_bank',
            ),
            paymentStatus: new PaymentStatus(
                stateId: 'bb11111111111111111111111111111f',
                name: 'open',
            ),
            totalAmount: new Money(12300, 'PLN'),
            order: $order,
        );
    }
}
