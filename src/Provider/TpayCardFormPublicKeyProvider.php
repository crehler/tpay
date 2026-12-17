<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Provider;

use Crehler\PaymentBundle\Application\Port\Driven\CardFormPublicKeyProviderPort;
use Crehler\Tpay\Handler\CardHandler;
use Shopware\Core\System\SystemConfig\SystemConfigService;

use function trim;

/**
 * Publishes the Tpay Cards API RSA public key (base64, public by design) used by the
 * embedded card form to encrypt "PAN|MM/YY|CVC|origin" in the browser.
 *
 * Single source for the storefront page extension and headless clients
 * (payment_method.crPaymentContract.cardFormPublicKey). Sandbox mode switches to the
 * sandbox key. Never returns a secret.
 */
final readonly class TpayCardFormPublicKeyProvider implements CardFormPublicKeyProviderPort
{
    private const PUBLIC_KEY_CONFIG = 'CrehlerTpay.config.cardsApiPublicKey';
    private const SANDBOX_PUBLIC_KEY_CONFIG = 'CrehlerTpay.config.sandboxCardsApiPublicKey';
    private const ENABLE_SANDBOX_CONFIG = 'CrehlerTpay.config.enableSandbox';

    public function __construct(
        private SystemConfigService $systemConfigService,
    ) {
    }

    public function supports(string $handlerIdentifier): bool
    {
        return $handlerIdentifier === CardHandler::class;
    }

    public function getPublicKey(?string $salesChannelId): ?string
    {
        $configKey = $this->systemConfigService->getBool(self::ENABLE_SANDBOX_CONFIG, $salesChannelId)
            ? self::SANDBOX_PUBLIC_KEY_CONFIG
            : self::PUBLIC_KEY_CONFIG;

        $publicKey = trim($this->systemConfigService->getString($configKey, $salesChannelId));

        return $publicKey === '' ? null : $publicKey;
    }
}
