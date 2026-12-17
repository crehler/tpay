<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Subscriber;

use Crehler\PaymentBundle\Infrastructure\Configuration\PaymentBundleConfigService;
use Crehler\Tpay\Provider\TpayCardFormPublicKeyProvider;
use Crehler\Tpay\Struct\TpayCardFormStruct;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[Autoconfigure(tags: [['name' => 'kernel.event_subscriber']])]
final readonly class TpayCardFormPageSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TpayCardFormPublicKeyProvider $publicKeyProvider,
        private PaymentBundleConfigService $bundleConfigService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutConfirmPageLoadedEvent::class => ['onPageLoaded', 900],
            AccountEditOrderPageLoadedEvent::class => ['onPageLoaded', 900],
        ];
    }

    public function onPageLoaded(CheckoutConfirmPageLoadedEvent|AccountEditOrderPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $paymentMethod = $context->getPaymentMethod();

        if (!$this->publicKeyProvider->supports($paymentMethod->getHandlerIdentifier())) {
            return;
        }

        $salesChannelId = $context->getSalesChannelId();

        if (!$this->bundleConfigService->isEmbedCardFormEnabled($paymentMethod, $salesChannelId)) {
            return;
        }

        $publicKey = $this->publicKeyProvider->getPublicKey($salesChannelId);

        if ($publicKey === null) {
            return;
        }

        $struct = new TpayCardFormStruct(cardsApiPublicKey: $publicKey);
        $event->getPage()->addExtension($struct->getApiAlias(), $struct);
    }
}
