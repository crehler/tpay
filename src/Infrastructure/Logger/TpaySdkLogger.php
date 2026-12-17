<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Infrastructure\Logger;

use Psr\Log\{AbstractLogger, LogLevel};
use Stringable;
use Tpay\OpenApi\Utilities\Logger;

use function is_array;
use function is_string;
use function json_decode;
use function preg_replace;
use function sprintf;

/**
 * PSR-3 sink for the Tpay SDK's static Tpay\OpenApi\Utilities\Logger.
 *
 * The SDK logs every request/response at "info" as a JSON blob containing the
 * "Authorization: Bearer …" header, the OAuth client_id/client_secret, card data,
 * BLIK codes and payer details, and TpayException traces with call arguments.
 * Without a PSR-3 logger it writes all of that to vendor/…/Logs/log_<date>.php.
 * This adapter masks secrets/PII, drops the caller IP, downgrades request traffic
 * to debug and forwards it to the crehler_tpay channel.
 */
final class TpaySdkLogger extends AbstractLogger
{
    private const MASK = '***';

    /** JSON keys whose values are secrets or personal data. */
    private const SENSITIVE_KEYS = 'client_secret|client_id|clientSecret|clientId|access_token|refresh_token|token|'
        . 'cardToken|card_token|card|cardData|preauthorizedToken|tokenValue|tokenPaymentData_tokenValue|'
        . 'blikToken|blikCode|code|pan|cvc|cvv|expiryDate|securityCode|password|'
        . 'email|tr_email|payerEmail|phone|name|surname|ownerName|address|ownerAddress|street|houseNumber|flatNumber|'
        . 'city|postalCode|zip|taxId|nip|pesel|dateOfBirth|ip|userAgent|accountNumber|accountNo|iban';

    public function __construct(
        private readonly TpayLogger $logger,
    ) {
    }

    /**
     * Routes the SDK's static logger through this adapter. Idempotent; call before
     * any SDK client/notification object is used.
     */
    public function register(): void
    {
        Logger::setLogger($this);
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $payload = json_decode((string) $message, true);
        $title = is_array($payload) && is_string($payload['title'] ?? null) ? $payload['title'] : 'message';
        $text = is_array($payload) && is_string($payload['message'] ?? null) ? $payload['message'] : (string) $message;

        $level = $level === LogLevel::INFO ? LogLevel::DEBUG : $level;

        $this->logger->log($level, sprintf('Tpay SDK: %s', $title), [
            'sdkMessage' => $this->redact($text),
        ]);
    }

    private function redact(string $text): string
    {
        // Authorization header (JSON-encoded header list or plain text).
        $text = preg_replace('/(Bearer\s+)(?:\\\\\/|[^\s"\\\\,\]])+/i', '$1' . self::MASK, $text) ?? '';

        // "key":"value" / "key":123 pairs in the request/response JSON.
        $text = preg_replace(
            '/"(' . self::SENSITIVE_KEYS . ')"\s*:\s*("(?:[^"\\\\]|\\\\.)*"|[^,}\]\s]+)/i',
            '"$1":"' . self::MASK . '"',
            $text,
        ) ?? '';

        // key=value pairs (form-encoded bodies).
        $text = preg_replace('/\b(' . self::SENSITIVE_KEYS . ')=[^&\s"]*/i', '$1=' . self::MASK, $text) ?? '';

        // TpayException traces: drop call arguments ("#3 file(12): A->b('secret…')").
        return preg_replace('/^(#\d+ [^\n]*?\): [^\n(]*\()[^\n]*(\))$/m', '$1…$2', $text) ?? '';
    }
}
