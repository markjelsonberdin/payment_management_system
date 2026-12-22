<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-02): Structured JSON stderr logger with recursive secret/token redaction.
 *
 * Emits single-line JSON entries suitable for HostForge container logs without ever
 * leaking passwords, API keys, HMAC signatures, authorization headers, or bearer tokens.
 */
final class ServiceStructuredLogger
{
    /** @var list<string> Lowercase substrings that trigger automatic redaction */
    private const SENSITIVE_KEY_TOKENS = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'signature',
        'api_key',
        'apikey',
        'private_key',
        'webhook_secret',
        'credential',
    ];

    /** @var callable(string):void */
    private $sink;

    /**
     * @param (callable(string):void)|null $sink Defaults to PHP stderr / error_log
     */
    public function __construct(
        private readonly string $serviceName,
        ?callable $sink = null
    ) {
        $this->sink = $sink ?? static function (string $line): void {
            if (defined('STDERR') && is_resource(STDERR)) {
                @fwrite(STDERR, $line . "\n");
                return;
            }
            error_log($line);
        };
    }

    /** @param array<string,mixed> $context */
    public function info(string $message, ?string $correlationId = null, array $context = []): void
    {
        $this->log('INFO', $message, $correlationId, $context);
    }

    /** @param array<string,mixed> $context */
    public function warning(string $message, ?string $correlationId = null, array $context = []): void
    {
        $this->log('WARNING', $message, $correlationId, $context);
    }

    /** @param array<string,mixed> $context */
    public function error(string $message, ?string $correlationId = null, array $context = []): void
    {
        $this->log('ERROR', $message, $correlationId, $context);
    }

    /** @param array<string,mixed> $context */
    public function log(string $level, string $message, ?string $correlationId = null, array $context = []): void
    {
        $tz = new DateTimeZone('Asia/Manila');
        $entry = [
            'timestamp' => (new DateTimeImmutable('now', $tz))->format(DateTimeInterface::ATOM),
            'level' => strtoupper(trim($level)),
            'service' => $this->serviceName,
            'correlation_id' => ($correlationId !== null && trim($correlationId) !== '') ? trim($correlationId) : null,
            'message' => $message,
            'context' => self::redactRecursive($context),
        ];

        $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            $json = '{"level":"ERROR","service":"' . addslashes($this->serviceName) . '","message":"Log serialization failed"}';
        }
        ($this->sink)($json);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function redactRecursive(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $out[$key] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $out[$key] = self::redactRecursive($value);
                continue;
            }
            if (is_object($value)) {
                $out[$key] = '[OBJECT:' . get_class($value) . ']';
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace('-', '_', trim($key)));
        foreach (self::SENSITIVE_KEY_TOKENS as $token) {
            if (str_contains($normalized, $token)) {
                return true;
            }
        }
        return false;
    }
}
