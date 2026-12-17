<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Tests\Legacy\Controller;

use Crehler\Tpay\Legacy\Controller\LegacyReturnController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\{OrderTransactionCollection, OrderTransactionEntity};
use Shopware\Core\Checkout\Payment\Cart\Token\{TokenFactoryInterfaceV2, TokenStruct};
use Shopware\Core\Framework\Context;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\{RedirectResponse, Response};
use Symfony\Component\Routing\RouterInterface;

use function base64_encode;
use function http_build_query;
use function json_encode;
use function rtrim;
use function strtr;
use function time;

final class LegacyReturnControllerTest extends TestCase
{
    private const TOKEN_ID = '01a0cc8f777373a1b46eca47be3f9b4c';

    private const TRANSACTION_ID = '0191aaaabbbbccccddddeeeeffff0000';

    private const ORDER_ID = '0191aaaabbbbccccddddeeeeffff0001';

    private const PAYMENT_METHOD_ID = 'eedbc1b5dd78469a84177f97bc742277';

    private ?TokenStruct $generated = null;

    public function testValidLegacyTokenRedirectsToFinalizeWithAFreshPaymentToken(): void
    {
        $response = $this->controller($this->jwt(['sub' => self::TRANSACTION_ID, 'exp' => time() + 600]), $this->transactionRow())
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=fresh-jwt', $response->getTargetUrl());
        self::assertNotNull($this->generated);
        self::assertSame(self::TRANSACTION_ID, $this->generated->getTransactionId());
        self::assertSame(self::PAYMENT_METHOD_ID, $this->generated->getPaymentMethodId());
        self::assertSame('https://shop.test/checkout/finish?orderId=' . self::ORDER_ID, $this->generated->getFinishUrl());
        self::assertSame(
            'https://shop.test/checkout/finish?orderId=' . self::ORDER_ID . '&changedPayment=0&paymentFailed=1',
            $this->generated->getErrorUrl(),
        );
    }

    public function testLegacyTokenWithMicrosecondExpiryIsAccepted(): void
    {
        $response = $this->controller($this->jwt(['sub' => self::TRANSACTION_ID, 'exp' => time() + 600.25]), $this->transactionRow())
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
    }

    public function testExpiredLegacyTokenIsRejectedWithoutIssuingAPaymentToken(): void
    {
        $response = $this->controller($this->jwt(['sub' => self::TRANSACTION_ID, 'exp' => time() - 1]), $this->transactionRow())
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_GONE, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testLegacyTokenWithoutExpiryIsRejected(): void
    {
        $response = $this->controller($this->jwt(['sub' => self::TRANSACTION_ID]), $this->transactionRow())
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_GONE, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testUnknownTokenIdIsNotFound(): void
    {
        $response = $this->controller(false, $this->transactionRow())->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testMalformedLegacyTokenIsNotFound(): void
    {
        $response = $this->controller('not-a-jwt', $this->transactionRow())->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testLegacyTokenWithInvalidSubjectIsNotFound(): void
    {
        $response = $this->controller($this->jwt(['sub' => 'x', 'exp' => time() + 600]), $this->transactionRow())
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testMissingOrderTransactionIsNotFound(): void
    {
        $response = $this->controller($this->jwt(['sub' => self::TRANSACTION_ID, 'exp' => time() + 600]), false)
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertNull($this->generated);
    }

    public function testMissingLegacyTableIsNotFound(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willThrowException(
            new TableNotFoundException($this->createStub(DriverException::class), null),
        );

        $response = (new LegacyReturnController($connection, $this->tokenFactory(), $this->router(), $this->orderTransactionRepository(false)))
            ->handle(self::TOKEN_ID, Context::createDefaultContext());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    private function controller(string|false $legacyToken, OrderTransactionEntity|false $orderTransaction): LegacyReturnController
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($legacyToken);

        return new LegacyReturnController($connection, $this->tokenFactory(), $this->router(), $this->orderTransactionRepository($orderTransaction));
    }

    /**
     * @return StaticEntityRepository<OrderTransactionCollection>
     */
    private function orderTransactionRepository(OrderTransactionEntity|false $orderTransaction): StaticEntityRepository
    {
        return new StaticEntityRepository([
            new OrderTransactionCollection($orderTransaction === false ? [] : [$orderTransaction]),
        ]);
    }

    private function tokenFactory(): TokenFactoryInterfaceV2
    {
        $tokenFactory = $this->createStub(TokenFactoryInterfaceV2::class);
        $tokenFactory->method('generateToken')->willReturnCallback(function (TokenStruct $token): string {
            $this->generated = $token;

            return 'fresh-jwt';
        });

        return $tokenFactory;
    }

    private function router(): RouterInterface
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name, array $parameters): string => match ($name) {
                'frontend.checkout.finish.page' => 'https://shop.test/checkout/finish?' . http_build_query($parameters),
                'payment.finalize.transaction' => 'https://shop.test/payment/finalize-transaction?' . http_build_query($parameters),
                default => throw new LogicException('Unexpected route ' . $name),
            },
        );

        return $router;
    }

    private function transactionRow(): OrderTransactionEntity
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TRANSACTION_ID);
        $orderTransaction->setOrderId(self::ORDER_ID);
        $orderTransaction->setPaymentMethodId(self::PAYMENT_METHOD_ID);

        return $orderTransaction;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function jwt(array $claims): string
    {
        $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');

        return $encode('{"alg":"HS256","typ":"JWT"}') . '.' . $encode((string) json_encode($claims)) . '.signature';
    }
}
