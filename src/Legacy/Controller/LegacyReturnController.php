<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Legacy\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\{OrderTransactionCollection, OrderTransactionEntity};
use Shopware\Core\Checkout\Payment\Cart\Token\{JWTFactoryV2, TokenFactoryInterfaceV2, TokenStruct};
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\{Autoconfigure, Autowire};
use Symfony\Component\HttpFoundation\{RedirectResponse, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

use function base64_decode;
use function count;
use function explode;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function strtr;
use function time;

#[Route(defaults: ['_routeScope' => ['storefront']])]
#[Autoconfigure(public: true)]
class LegacyReturnController extends AbstractController
{
    private const FINALIZE_TOKEN_TTL = 1800;

    /**
     * @param EntityRepository<OrderTransactionCollection> $orderTransactionRepository
     */
    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: JWTFactoryV2::class)]
        private readonly TokenFactoryInterfaceV2 $tokenFactory,
        private readonly RouterInterface $router,
        #[Autowire(service: 'order_transaction.repository')]
        private readonly EntityRepository $orderTransactionRepository,
    ) {
    }

    #[Route(
        path: '/tpay/payment/return-url/{tokenId}',
        name: 'crehler.tpay.legacy.return',
        requirements: ['tokenId' => '[0-9a-fA-F]{32}'],
        defaults: ['auth_required' => false, PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: ['GET']
    )]
    public function handle(string $tokenId, Context $context): Response
    {
        $claims = $this->legacyTokenClaims($tokenId);
        $transactionId = $claims['sub'] ?? null;

        if (!is_string($transactionId) || !Uuid::isValid($transactionId)) {
            return new Response('Transaction not found', Response::HTTP_NOT_FOUND);
        }

        $expiresAt = $claims['exp'] ?? null;

        if (!is_numeric($expiresAt) || (float) $expiresAt < time()) {
            return new Response('Payment link expired', Response::HTTP_GONE);
        }

        $orderTransaction = $this->orderTransactionRepository->search(new Criteria([$transactionId]), $context)->first();

        if (!$orderTransaction instanceof OrderTransactionEntity) {
            return new Response('Transaction not found', Response::HTTP_NOT_FOUND);
        }

        $orderId = $orderTransaction->getOrderId();

        $paymentToken = $this->tokenFactory->generateToken(new TokenStruct(
            paymentMethodId: $orderTransaction->getPaymentMethodId(),
            transactionId: $transactionId,
            finishUrl: $this->router->generate(
                'frontend.checkout.finish.page',
                ['orderId' => $orderId],
                UrlGeneratorInterface::ABSOLUTE_URL,
            ),
            expires: self::FINALIZE_TOKEN_TTL,
            errorUrl: $this->router->generate(
                'frontend.checkout.finish.page',
                ['orderId' => $orderId, 'changedPayment' => false, 'paymentFailed' => true],
                UrlGeneratorInterface::ABSOLUTE_URL,
            ),
        ));

        return new RedirectResponse($this->router->generate(
            'payment.finalize.transaction',
            ['_sw_payment_token' => $paymentToken],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyTokenClaims(string $tokenId): array
    {
        try {
            $legacyToken = $this->connection->fetchOne(
                'SELECT token FROM tpay_payment_tokens WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($tokenId)],
            );
        } catch (TableNotFoundException) {
            return [];
        }

        if (!is_string($legacyToken)) {
            return [];
        }

        $segments = explode('.', $legacyToken);

        if (count($segments) !== 3) {
            return [];
        }

        $claims = json_decode((string) base64_decode(strtr($segments[1], '-_', '+/'), true), true);

        return is_array($claims) ? $claims : [];
    }
}
