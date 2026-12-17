<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Subscriber;

use Crehler\PaymentBundle\Infrastructure\StoreApi\PaymentSubMethods\PaymentSubMethodRoute;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\System\SystemConfig\Event\SystemConfigChangedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

use function str_starts_with;

/**
 * The Tpay bank list is fetched with the sales channel's Tpay credentials and environment
 * (live/sandbox). Once any of them changes, the cached channel lists are no longer the
 * ones this shop is offered, so they are dropped.
 */
final readonly class TpayChannelListCacheInvalidationSubscriber
{
    private const CONFIG_PREFIX = 'CrehlerTpay.config.';

    public function __construct(
        private CacheInvalidator $cacheInvalidator,
    ) {
    }

    #[AsEventListener]
    public function __invoke(SystemConfigChangedEvent $event): void
    {
        if (!str_starts_with($event->getKey(), self::CONFIG_PREFIX)) {
            return;
        }

        $this->cacheInvalidator->invalidate([PaymentSubMethodRoute::ALL_TAG]);
    }
}
