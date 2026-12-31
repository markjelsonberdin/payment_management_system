<?php

declare(strict_types=1);

/*
 * S0-7 slice 1: service identity for /api/v1 and /internal/v1 (owner: Identity and Access).
 *
 * Decisions this file implements (owner, 2026-11-17; docs/payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md):
 *   S-1  Service credentials are HMAC-signed requests with a key per client (not bearer keys, not JWT, not mTLS).
 *   S-2  The student reference is the Registrar student number, never the internal students.student_id.
 *   S-3  The Student Portal (another department) asserts the student inside the SIGNED request, and only for the
 *        scope 'student:self'. A later slice can swap this for signed assertions from the identity provider.
 *   S-4  Keys rotate at least every 180 days; each client may hold two active keys so rotation needs no downtime.
 *   A-1  Student endpoints are /me/...: the student always comes from the verified request, never from the path.
 *
 * Why HMAC and not a plain bearer key: a bearer key that leaks can be replayed until it is rotated, and it does
 * not protect the body. Here the signature covers the method, the path with its query, a timestamp, a hash of the
 * body, the idempotency key and the asserted student, so a captured request cannot be changed and stops working
 * after the timestamp window. The PayMongo webhook check already uses the same building blocks (hash_hmac and
 * hash_equals), so nothing new is added to the stack.
 *
 * What a caller sends (SECURITY_ARCHITECTURE.md section 4):
 *   X-Client-Id:      the KEY id (one per consumer or Payment service; a client may have two during rotation)
 *   X-Timestamp:      unix seconds; accepted within +/- 300 seconds of the receiver's clock
 *   X-Correlation-Id: UUID v4 (the same correlation id the newest Payment APIs already require)
 *   Idempotency-Key:  required on POST, PUT, PATCH and DELETE; empty on GET
 *   X-Student-Ref:    only for scope 'student:self' (the Student Portal); refused for every other scope
 *   X-Signature:      v1=<hex HMAC-SHA256(secret, canonical string)>; see ServiceRequestSigner::canonical()
 *
 * Fail-closed rules (principle 4):
 *   - A key store that cannot be read or is invalid answers 503 for every request. It never "allows by default".
 *   - Unknown key, disabled key, stale timestamp and wrong signature all answer the SAME 401 code, so a caller
 *     cannot probe which key ids exist. The exact reason is kept in ServiceAuthException::$reason for server logs.
 *   - No message ever contains a secret, a signature or the canonical string.
 *
 * Not in this slice (later S0-7 slices, recorded in the PR):
 *   - Wiring into endpoints. No /api/v1 or /internal/v1 endpoint exists yet; this is a library plus tests.
 *   - Replay cache for GET requests (a captured GET can be repeated inside the 300-second window; reads only).
 *     POST/PUT/PATCH/DELETE are protected by the owning service's idempotency store (API catalogue, section 1).
 *   - Rate limits per client and per student (PaymentRateLimiter exists and is reused when endpoints are wired).
 */

final class ServiceAuthException extends RuntimeException
{
    /**
     * @param string $errorCode  stable code for the response body (never names a file, key or secret)
     * @param int    $httpStatus 400, 401, 403 or 503
     * @param string $reason     detail for server logs only; never sent to the caller, never contains a secret
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        public readonly string $reason
    ) {
        parent::__construct($errorCode);
    }
}

/** One signing key. A client (for example 'student-portal') can have two keys while a key is being rotated. */
final class ServiceKey
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $keyId,
        public readonly string $client,
        public readonly string $secret,
        public readonly array $scopes,
        public readonly bool $active
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}

interface ServiceKeyStore
{
    /**
     * Returns the key, or null when the key id is unknown.
     * Throws ServiceAuthException (503) when the store itself cannot be used: the caller must fail closed.
     */
    public function findKey(string $keyId): ?ServiceKey;
}

/*
 * Keys come from ONE per-app secret variable (HostForge: per-app variables with the secret flag, Q-5):
 *
 *   PAYMENT_SERVICE_KEYS = {"keys":[
 *       {"key_id":"portal-2026a","client":"student-portal","secret":"<at least 32 characters>",
 *        "scopes":["student:self"],"status":"active"}
 *   ]}
 *
 * Why one strict JSON value: every key, its client and its scopes are reviewed in one place, and a mistake
 * (unknown scope, short secret, duplicate key id) makes the WHOLE store unavailable (503) instead of quietly
 * dropping one key or granting a misspelled scope. Rotation = add the new key, move the client, remove the old key.
 */
final class EnvServiceKeyStore implements ServiceKeyStore
{
    public const ENV_NAME = 'PAYMENT_SERVICE_KEYS';
    public const MIN_SECRET_LENGTH = 32;

    /** Scopes from SECURITY_ARCHITECTURE.md section 6. A scope outside this list is a configuration error. */
    public const KNOWN_SCOPES = [
        'student:self',
        'billing:read',
        'payments:read',
        'enrollment:events:write',
        'notifications:read',
        'fee-catalogue:read',
        'fee-catalogue:fee-policy:read',
        'fee-catalogue:school-sales:read',
        'billing:term-activity:read',
        'billing:balance:read',
        'billing:students:read',
        'billing:approval:write',
        'ledger:close-blockers:read',
        'ledger:payments:write',
        'ledger:pending-status:write',
        'ledger:posted-payments:read',
        'identity:auth:verify',
        'identity:rbac:read',
        'identity:users:read',
        'integrations:read',
        'integrations:ocr:trigger',
        'integrations:aub:validate',
        'concerns:read',
        'concerns:write',
        'concerns:availability:write',
        'bank-recon:read',
        'bank-recon:import',
        'bank-recon:write',
        'school-sales:read',
        'school-sales:catalog:write',
        'school-sales:inventory:write',
        'school-sales:pos:write',
        'school-sales:approval:write',
        'reporting:manager:read',
        'reporting:officer:read',
        'reporting:admin:read',
        'reporting:school-sales:read',
        'reporting:reconciliation:read',
        'crad:fees:read',
        'crad:payments:read',
    ];

    private const ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,63}$/';

    /** @var array<string,ServiceKey>|null */
    private ?array $keys = null;
    private ?string $loadError = null;

    /** @param string|null $json the variable's value; null reads PAYMENT_SERVICE_KEYS from the environment */
    public function __construct(private readonly ?string $json = null)
    {
    }

    public function findKey(string $keyId): ?ServiceKey
    {
        $this->load();
        if ($this->loadError !== null) {
            throw new ServiceAuthException('SERVICE_AUTH_UNAVAILABLE', 503, 'key store invalid: ' . $this->loadError);
        }
        return $this->keys[$keyId] ?? null;
    }

    private function load(): void
    {
        if ($this->keys !== null || $this->loadError !== null) {
            return;
        }
        $raw = $this->json ?? getenv(self::ENV_NAME);
        if ($raw === false || trim((string) $raw) === '') {
            // No keys configured is a valid state (nothing is allowed); it is not an outage.
            $this->keys = [];
            return;
        }
        try {
            $data = json_decode((string) $raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->loadError = 'not valid JSON';
            return;
        }
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys']) || !array_is_list($data['keys'])) {
            $this->loadError = 'expected {"keys":[...]}';
            return;
        }
        $keys = [];
        foreach ($data['keys'] as $i => $row) {
            $error = $this->rowError($row);
            if ($error !== null) {
                // The index is logged, never the row: the row contains the secret.
                $this->loadError = "key #$i: $error";
                return;
            }
            if (isset($keys[$row['key_id']])) {
                $this->loadError = "key #$i: duplicate key_id";
                return;
            }
            $keys[$row['key_id']] = new ServiceKey(
                $row['key_id'],
                $row['client'],
                $row['secret'],
                array_values(array_unique($row['scopes'])),
                $row['status'] === 'active'
            );
        }
        $this->keys = $keys;
    }

    private function rowError(mixed $row): ?string
    {
        if (!is_array($row)) return 'not an object';
        foreach (['key_id', 'client', 'secret', 'status'] as $field) {
            if (!isset($row[$field]) || !is_string($row[$field])) return "missing $field";
        }
        if (!preg_match(self::ID_PATTERN, $row['key_id'])) return 'bad key_id format';
        if (!preg_match(self::ID_PATTERN, $row['client'])) return 'bad client format';
        if (strlen($row['secret']) < self::MIN_SECRET_LENGTH) return 'secret shorter than ' . self::MIN_SECRET_LENGTH;
        if (!in_array($row['status'], ['active', 'disabled'], true)) return 'status must be active or disabled';
        if (!isset($row['scopes']) || !is_array($row['scopes']) || !array_is_list($row['scopes']) || $row['scopes'] === []) {
            return 'scopes must be a non-empty list';
        }
        foreach ($row['scopes'] as $scope) {
            if (!is_string($scope) || !in_array($scope, self::KNOWN_SCOPES, true)) return 'unknown scope';
        }
        return null;
    }
}

/** Builds the string that is signed, and the headers a caller sends. Used by Payment callers and by the tests. */
final class ServiceRequestSigner
{
    public const VERSION = 'v1';
    private const PREFIX = 'PMS-HMAC-v1';

    /**
     * The exact bytes that are signed. Both sides must build it from the SAME values:
     *   - $pathWithQuery is the request target as sent ("/api/v1/me/billing?term=7"), never re-encoded or sorted.
     *   - The body is hashed as raw bytes, so whitespace changes break the signature (by design).
     *   - Empty idempotency key and empty student ref are signed as empty lines, so they cannot be added later.
     */
    public static function canonical(
        string $method,
        string $pathWithQuery,
        string $timestamp,
        string $rawBody,
        string $idempotencyKey,
        string $studentRef
    ): string {
        return implode("\n", [
            self::PREFIX,
            strtoupper($method),
            $pathWithQuery,
            $timestamp,
            hash('sha256', $rawBody),
            $idempotencyKey,
            $studentRef,
        ]);
    }

    public static function signature(string $secret, string $canonical): string
    {
        return self::VERSION . '=' . hash_hmac('sha256', $canonical, $secret);
    }

    /** @return array<string,string> headers to send */
    public static function headers(
        ServiceKey $key,
        string $method,
        string $pathWithQuery,
        string $rawBody,
        string $correlationId,
        string $idempotencyKey = '',
        string $studentRef = '',
        ?int $now = null
    ): array {
        $timestamp = (string) ($now ?? time());
        $headers = [
            'X-Client-Id' => $key->keyId,
            'X-Timestamp' => $timestamp,
            'X-Correlation-Id' => $correlationId,
            'X-Signature' => self::signature(
                $key->secret,
                self::canonical($method, $pathWithQuery, $timestamp, $rawBody, $idempotencyKey, $studentRef)
            ),
        ];
        if ($idempotencyKey !== '') $headers['Idempotency-Key'] = $idempotencyKey;
        if ($studentRef !== '') $headers['X-Student-Ref'] = $studentRef;
        return $headers;
    }
}

/** Who called, after verification. Endpoints use this, never the raw headers. */
final class VerifiedServiceCaller
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $keyId,
        public readonly string $client,
        public readonly array $scopes,
        public readonly ?string $studentRef,
        public readonly string $correlationId,
        public readonly string $idempotencyKey
    ) {
    }
}

final class ServiceRequestVerifier
{
    public const STUDENT_SCOPE = 'student:self';
    public const DEFAULT_WINDOW_SECONDS = 300;

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    private const IDEMPOTENCY_KEY = '/^[A-Za-z0-9._:-]{1,128}$/';
    // Registrar student number (S-2). The exact Registrar format is not confirmed (DEF-11), so this accepts
    // letters, digits and hyphens, 1 to 32 characters, and nothing that could carry SQL, HTML or a path.
    private const STUDENT_REF = '/^[A-Za-z0-9-]{1,32}$/';
    private const SIGNATURE = '/^v1=[0-9a-f]{64}$/';

    /** @var callable():int */
    private $clock;

    /** @param (callable():int)|null $clock returns unix seconds; tests pass a fixed clock */
    public function __construct(
        private readonly ServiceKeyStore $store,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Verifies one request. Throws ServiceAuthException on any failure; returns the caller on success.
     *
     * Order matters: cheap format checks first (400), then authentication (401), then authorization (403).
     * A request is never authorized before its signature is proven.
     *
     * @param array<string,string> $headers header name => value, any letter case
     */
    public function verify(
        string $method,
        string $pathWithQuery,
        array $headers,
        string $rawBody,
        string $requiredScope
    ): VerifiedServiceCaller {
        $method = strtoupper($method);
        $h = [];
        foreach ($headers as $name => $value) {
            $h[strtolower((string) $name)] = trim((string) $value);
        }
        $keyId = $h['x-client-id'] ?? '';
        $timestamp = $h['x-timestamp'] ?? '';
        $signature = $h['x-signature'] ?? '';
        $correlationId = $h['x-correlation-id'] ?? '';
        $idempotencyKey = $h['idempotency-key'] ?? '';
        $studentRef = $h['x-student-ref'] ?? '';

        // 1. Shape of the request (400). These say nothing about which keys exist.
        if ($keyId === '' || $timestamp === '' || $signature === '') {
            throw new ServiceAuthException('SERVICE_AUTH_REQUIRED', 401, 'missing X-Client-Id, X-Timestamp or X-Signature');
        }
        if (!preg_match(self::UUID_V4, $correlationId)) {
            throw new ServiceAuthException('INVALID_CORRELATION_ID', 400, 'X-Correlation-Id is not a UUID v4');
        }
        if ($pathWithQuery === '' || $pathWithQuery[0] !== '/') {
            throw new ServiceAuthException('INVALID_REQUEST', 400, 'path must start with /');
        }
        if (in_array($method, self::WRITE_METHODS, true)) {
            if (!preg_match(self::IDEMPOTENCY_KEY, $idempotencyKey)) {
                throw new ServiceAuthException('IDEMPOTENCY_KEY_REQUIRED', 400, 'write without a valid Idempotency-Key');
            }
        } elseif ($idempotencyKey !== '' && !preg_match(self::IDEMPOTENCY_KEY, $idempotencyKey)) {
            throw new ServiceAuthException('INVALID_REQUEST', 400, 'malformed Idempotency-Key');
        }
        if ($requiredScope === self::STUDENT_SCOPE) {
            if (!preg_match(self::STUDENT_REF, $studentRef)) {
                throw new ServiceAuthException('STUDENT_REF_REQUIRED', 400, 'student:self without a valid X-Student-Ref');
            }
        } elseif ($studentRef !== '') {
            // A student assertion on a non-student endpoint is never meaningful; refusing it keeps the two
            // identity types (service and delegated student) from being mixed up (IDENTITY_MIGRATION_DECISION.md).
            throw new ServiceAuthException('STUDENT_REF_NOT_ALLOWED', 400, 'X-Student-Ref on a non-student scope');
        }

        // 2. Authentication (401). One error code for every failure here.
        $key = $this->store->findKey($keyId); // may throw 503 (fail closed)
        if ($key === null) {
            throw new ServiceAuthException('SERVICE_AUTH_FAILED', 401, 'unknown key id');
        }
        if (!$key->active) {
            throw new ServiceAuthException('SERVICE_AUTH_FAILED', 401, 'key disabled');
        }
        if (!ctype_digit($timestamp) || abs(($this->clock)() - (int) $timestamp) > $this->windowSeconds) {
            throw new ServiceAuthException('SERVICE_AUTH_FAILED', 401, 'timestamp outside the window');
        }
        if (!preg_match(self::SIGNATURE, $signature)) {
            throw new ServiceAuthException('SERVICE_AUTH_FAILED', 401, 'signature format');
        }
        $expected = ServiceRequestSigner::signature(
            $key->secret,
            ServiceRequestSigner::canonical($method, $pathWithQuery, $timestamp, $rawBody, $idempotencyKey, $studentRef)
        );
        // Constant-time comparison: the time taken must not reveal how much of the signature matched.
        if (!hash_equals($expected, $signature)) {
            throw new ServiceAuthException('SERVICE_AUTH_FAILED', 401, 'signature mismatch');
        }

        // 3. Authorization (403), only after the caller is proven.
        if (!$key->hasScope($requiredScope)) {
            throw new ServiceAuthException('SCOPE_NOT_GRANTED', 403, 'missing scope ' . $requiredScope);
        }

        return new VerifiedServiceCaller(
            $key->keyId,
            $key->client,
            $key->scopes,
            $requiredScope === self::STUDENT_SCOPE ? $studentRef : null,
            $correlationId,
            $idempotencyKey
        );
    }

    /**
     * Collects the headers this verifier needs from $_SERVER (PHP turns "X-Client-Id" into HTTP_X_CLIENT_ID).
     *
     * @param array<string,mixed> $server
     * @return array<string,string>
     */
    public static function headersFromServer(array $server): array
    {
        $map = [
            'HTTP_X_CLIENT_ID' => 'X-Client-Id',
            'HTTP_X_TIMESTAMP' => 'X-Timestamp',
            'HTTP_X_SIGNATURE' => 'X-Signature',
            'HTTP_X_CORRELATION_ID' => 'X-Correlation-Id',
            'HTTP_IDEMPOTENCY_KEY' => 'Idempotency-Key',
            'HTTP_X_STUDENT_REF' => 'X-Student-Ref',
        ];
        $out = [];
        foreach ($map as $serverKey => $name) {
            if (isset($server[$serverKey]) && is_string($server[$serverKey])) {
                $out[$name] = $server[$serverKey];
            }
        }
        return $out;
    }
}
