<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Infrastructure\Logger;

use Crehler\PaymentBundle\Shared\EnhancedLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * EnhancedLogger bound to the plugin's own channel crehler_tpay
 * (var/log/crehler/tpay.log). The shared EnhancedLogger service writes to the
 * bundle channel crehler_payment_bundle, so Tpay code must type-hint this class
 * — it still satisfies the bundle's abstract handlers/subscribers.
 */
final class TpayLogger extends EnhancedLogger
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.crehler_tpay')]
        LoggerInterface $decoratedLogger,
    ) {
        parent::__construct($decoratedLogger);
    }
}
