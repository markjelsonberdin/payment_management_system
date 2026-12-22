<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-01 / P1-02): Canonical UUID v4 Correlation ID utility.
 *
 * Ensures every HTTP request, response, structured log line, and transactional outbox
 * event carries a safe, CRLF-free RFC 4122 UUID v4 `X-Correlation-Id`.
 */
final class ServiceCorrelation
{
    private const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    public static function isValidUuidV4(string $value): bool
    {
        return preg_match(self::UUID_V4_PATTERN, $value) === 1;
    }

    public static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Resolves a valid lowercase UUID v4 from incoming HTTP headers (case-insensitive)
     * or generates a fresh UUID v4 when absent, malformed, or containing control characters.
     *
     * @param array<string,string> $headers
     */
    public static function resolveFromHeaders(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'X-Correlation-Id') === 0) {
                $candidate = trim((string) $value);
                if (self::isValidUuidV4($candidate)) {
                    return strtolower($candidate);
                }
                break;
            }
        }
        return self::generateUuidV4();
    }
}
