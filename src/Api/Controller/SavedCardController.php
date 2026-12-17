<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Api\Controller;

use Crehler\PaymentBundle\Infrastructure\StoreApi\CustomerSavedCard\Abstract\AbstractSavedCardDeleteRoute;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\{NoContentResponse, SalesChannelContext};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @deprecated Legacy Tpay-specific alias kept for backward compatibility of existing clients.
 *             Use DELETE /store-api/cr/payment/saved-card/{id} (operationId crehlerSavedCardDelete)
 *             from crehler/payment-bundle. Ownership checks and error codes are delegated to it.
 */
#[Route(defaults: ['_routeScope' => ['store-api']])]
#[Autoconfigure(public: true)]
class SavedCardController extends AbstractController
{
    public function __construct(
        private readonly AbstractSavedCardDeleteRoute $savedCardDeleteRoute,
    ) {
    }

    #[Route(
        path: '/store-api/cr/tpay/saved-card/{id}',
        name: 'store-api.cr.tpay.saved-card.delete',
        requirements: ['id' => '[0-9a-fA-F]{32}'],
        defaults: [
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
            PlatformRequest::ATTRIBUTE_NO_STORE => true,
        ],
        methods: ['DELETE']
    )]
    public function delete(string $id, SalesChannelContext $context): NoContentResponse
    {
        return $this->savedCardDeleteRoute->delete($id, $context);
    }
}
