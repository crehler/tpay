<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Tests\Subscriber;

use Crehler\PaymentBundle\Domain\Event\PaymentNotificationReceivedEvent;
use Crehler\PaymentBundle\Domain\ValueObjects\TransactionStateTransition;
use Crehler\PaymentBundle\Infrastructure\Subscriber\AbstractPaymentNotificationSubscriber;
use Crehler\PaymentBundle\Shared\EnhancedLogger;
use Crehler\Tpay\Subscriber\TpayNotificationSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\{CalculatedTaxCollection, TaxRuleCollection};
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\Request;

final class TpayNotificationSubscriberMapStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{float, array<string, string>, TransactionStateTransition}>
     */
    public static function notifications(): iterable
    {
        yield 'full payment' => [123.45, ['tr_status' => 'TRUE', 'tr_paid' => '123.45', 'tr_error' => 'none'], TransactionStateTransition::PAID];
        yield 'overpay' => [123.45, ['tr_status' => 'TRUE', 'tr_paid' => '130.00', 'tr_error' => 'overpay'], TransactionStateTransition::PAID];
        yield 'float representation of the amount' => [0.1 + 0.2, ['tr_status' => 'TRUE', 'tr_paid' => '0.30', 'tr_error' => 'none'], TransactionStateTransition::PAID];
        yield 'underpaid by one grosz' => [123.45, ['tr_status' => 'TRUE', 'tr_paid' => '123.44', 'tr_error' => 'none'], TransactionStateTransition::PAID_PARTIALLY];
        yield 'underpaid within the same zloty' => [123.45, ['tr_status' => 'TRUE', 'tr_paid' => '123.05', 'tr_error' => 'none'], TransactionStateTransition::PAID_PARTIALLY];
        yield 'surcharge flagged by Tpay' => [123.45, ['tr_status' => 'TRUE', 'tr_paid' => '123.45', 'tr_error' => 'surcharge'], TransactionStateTransition::PAID_PARTIALLY];
        yield 'paid amount missing' => [123.45, ['tr_status' => 'TRUE', 'tr_error' => 'none'], TransactionStateTransition::PAID_PARTIALLY];
        yield 'chargeback' => [123.45, ['tr_status' => 'CHARGEBACK', 'tr_paid' => '123.45', 'tr_error' => 'none'], TransactionStateTransition::REFUNDED];
        yield 'false without payment' => [123.45, ['tr_status' => 'FALSE', 'tr_paid' => '0.00', 'tr_error' => 'none'], TransactionStateTransition::CANCELLED];
        yield 'unknown status' => [123.45, ['tr_status' => 'PENDING', 'tr_paid' => '0.00', 'tr_error' => 'none'], TransactionStateTransition::CANCELLED];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('notifications')]
    public function testMapStatus(float $amount, array $post, TransactionStateTransition $expected): void
    {
        $subscriber = (new ReflectionClass(TpayNotificationSubscriber::class))->newInstanceWithoutConstructor();
        (new ReflectionClass(AbstractPaymentNotificationSubscriber::class))
            ->getProperty('logger')
            ->setValue($subscriber, new EnhancedLogger(new NullLogger()));

        $transaction = new OrderTransactionEntity();
        $transaction->setId('0191aaaabbbbccccddddeeeeffff0000');
        $transaction->setAmount(new CalculatedPrice($amount, $amount, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $event = new PaymentNotificationReceivedEvent(
            request: new Request(request: $post),
            context: Context::createDefaultContext(),
        );

        $result = (new ReflectionMethod($subscriber, 'mapStatus'))->invoke($subscriber, $event, $transaction);

        self::assertSame($expected, $result);
    }
}
