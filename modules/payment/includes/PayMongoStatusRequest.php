<?php

declare(strict_types=1);

/**
 * Separates read-only PayMongo status reads from provider checks that make
 * outbound requests and update session verification state.
 */
final class PayMongoStatusRequest
{
    /**
     * @return array{allowed: bool, status: int, provider_check: bool, force: bool}
     */
    public static function evaluate(string $method, array $query, array $body, callable $verifyCsrf): array
    {
        $method = strtoupper($method);
        if ($method === 'GET') {
            if (array_key_exists('provider_check', $query)) {
                return self::deny(405);
            }

            return ['allowed' => true, 'status' => 200, 'provider_check' => false, 'force' => ($query['force'] ?? '') === '1'];
        }

        if ($method !== 'POST' || array_key_exists('provider_check', $query)) {
            return self::deny(405);
        }

        if (($body['provider_check'] ?? '') !== '1') {
            return self::deny(405);
        }

        $token = $body['csrf_token'] ?? null;
        if (!is_string($token) || !$verifyCsrf($token)) {
            return self::deny(403);
        }

        return ['allowed' => true, 'status' => 200, 'provider_check' => true, 'force' => ($body['force'] ?? '') === '1'];
    }

    /** @return array{allowed: false, status: int, provider_check: false, force: false} */
    private static function deny(int $status): array
    {
        return ['allowed' => false, 'status' => $status, 'provider_check' => false, 'force' => false];
    }
}
