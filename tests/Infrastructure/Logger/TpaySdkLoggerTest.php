<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Tests\Infrastructure\Logger;

use ArrayObject;
use Crehler\Tpay\Infrastructure\Logger\{TpayLogger, TpaySdkLogger};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, NullLogger};
use Stringable;
use Tpay\OpenApi\Utilities\Logger;

use function implode;
use function json_encode;
use function sprintf;
use function vsprintf;

final class TpaySdkLoggerTest extends TestCase
{
    /** @var ArrayObject<int, string> */
    private ArrayObject $records;

    protected function setUp(): void
    {
        $this->records = new ArrayObject();
        $sink = new class($this->records) extends AbstractLogger {
            /** @param ArrayObject<int, string> $records */
            public function __construct(private readonly ArrayObject $records)
            {
            }

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records->append(sprintf('%s %s', $message, (string) ($context['sdkMessage'] ?? '')));
            }
        };

        (new TpaySdkLogger(new TpayLogger($sink)))->register();
    }

    protected function tearDown(): void
    {
        Logger::setLogger(new NullLogger());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bearerTokens(): iterable
    {
        yield 'plain' => ['abc123secret', 'abc123secret'];
        yield 'slash inside' => ['ab/cdSecretTail', 'cdSecretTail'];
        yield 'leading slash' => ['/leadingSecret', 'leadingSecret'];
        yield 'base64 alphabet' => ['eyJh+bGc/iOi==', 'iOi=='];
    }

    #[DataProvider('bearerTokens')]
    public function testBearerTokenFromTheJsonEncodedHeaderListIsMasked(string $token, string $leakedPart): void
    {
        $this->logOutgoingRequest([], [sprintf('Authorization: Bearer %s', $token), 'Content-Type: application/json']);

        $log = $this->log();
        self::assertStringContainsString('Bearer ***', $log);
        self::assertStringNotContainsString($leakedPart, $log);
        self::assertStringContainsString('Content-Type', $log);
    }

    public function testTokensOfCardAndTokenPaymentDataAreMasked(): void
    {
        $this->logOutgoingRequest([
            'groupId' => 103,
            'cardPaymentData' => ['preauthorizedToken' => 'preauth-secret-1'],
            'tokenPaymentData' => ['tokenValue' => 'token-value-secret-2'],
            'tokenPaymentData_tokenValue' => 'flat-token-secret-3',
        ], []);

        $log = $this->log();
        self::assertStringNotContainsString('preauth-secret-1', $log);
        self::assertStringNotContainsString('token-value-secret-2', $log);
        self::assertStringNotContainsString('flat-token-secret-3', $log);
        self::assertStringContainsString('groupId', $log);
    }

    public function testAlreadyMaskedFieldsStayMasked(): void
    {
        $this->logOutgoingRequest([
            'client_secret' => 'client-secret-4',
            'pay' => ['cardPaymentData' => ['card' => 'encrypted-card-5', 'token' => 'saved-card-6']],
            'payer' => ['email' => 'jan@example.com', 'name' => 'Jan Kowalski'],
            'amount' => 12.34,
        ], []);

        $log = $this->log();
        foreach (['client-secret-4', 'encrypted-card-5', 'saved-card-6', 'jan@example.com', 'Jan Kowalski'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        self::assertStringContainsString('12.34', $log);
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $headers
     */
    private function logOutgoingRequest(array $fields, array $headers): void
    {
        Logger::log(
            'Outgoing request',
            vsprintf(
                "URL: %s \n Method: %s \n Fields: %s \n Headers: %s",
                ['https://openapi.sandbox.tpay.com/transactions', 'POST', json_encode($fields), json_encode($headers)]
            )
        );
    }

    private function log(): string
    {
        self::assertGreaterThan(0, $this->records->count());

        return implode("\n", $this->records->getArrayCopy());
    }
}
