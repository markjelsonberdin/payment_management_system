<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/ServiceRequestAuthentication.php';
require_once dirname(__DIR__, 4) . '/services/_shared/ServiceCorrelation.php';

/**
 * Phase 4B (S0-7 Slice 2): Reusable HMAC-SHA256 Authentication & Rate-Limit Middleware
 * for all `/api/v1` and `/internal/v1` Strangler Gateway routes.
 *
 * Enforces:
 * - Fail-closed HMAC verification via ServiceRequestVerifier + EnvServiceKeyStore (PAYMENT_SERVICE_KEYS).
 * - Per-client and per-student sliding-window rate limits (in-memory/file or injectable limiter).
 * - Strict Registrar student_number resolution for `student:self` delegated calls (S-2 / A-1).
 * - Safe JSON error envelopes that NEVER leak secrets, signatures, canonical strings, or raw SQL.
 */
final class GatewayHttpRequest
{
    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>  $query
     */
    public function __construct(
        public readonly string $method,
        public readonly string $pathWithQuery,
        public readonly array $headers,
        public readonly string $rawBody = '',
        public readonly array $query = []
    ) {}

    public function path(): string
    {
        $pos = strpos($this->pathWithQuery, '?');
        return $pos === false ? $this->pathWithQuery : substr($this->pathWithQuery, 0, $pos);
    }

    public function correlationId(): string
    {
        return ServiceCorrelation::resolveFromHeaders($this->headers);
    }

    /** @return array<string,mixed> */
    public function jsonBody(): array
    {
        if (trim($this->rawBody) === '') {
            return [];
        }
        try {
            $decoded = json_decode($this->rawBody, true, 16, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : [];
        } catch (JsonException) {
            throw new GatewayRouteException('INVALID_JSON', 'Request body must be valid JSON.', 400);
        }
    }

    /**
     * Builds a GatewayHttpRequest from PHP superglobals ($_SERVER, $_GET, php://input).
     */
    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        // Strip BASE_URL prefix if deployed under a subdirectory (e.g. /SMS2_system/api/v1/...)
        if (defined('BASE_URL') && is_string(BASE_URL) && BASE_URL !== '' && !str_starts_with(BASE_URL, 'http')) {
            $prefix = rtrim(BASE_URL, '/');
            if ($prefix !== '' && str_starts_with($requestUri, $prefix . '/')) {
                $requestUri = substr($requestUri, strlen($prefix));
            }
        }
        $headers = [];
        foreach ($_SERVER as $serverKey => $serverVal) {
            if (!is_string($serverKey) || !is_string($serverVal) || $serverVal === '') {
                continue;
            }
            if (str_starts_with($serverKey, 'HTTP_')) {
                $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($serverKey, 5)))));
                $headers[$headerName] = $serverVal;
            }
        }
        // Preserve canonical S0-7 header casing from ServiceRequestVerifier (e.g., X-Client-Id, X-Signature, X-Correlation-Id)
        $headers = array_merge($headers, ServiceRequestVerifier::headersFromServer($_SERVER));
        $rawBody = (string) file_get_contents('php://input');
        return new self($method, $requestUri, $headers, $rawBody, $_GET);
    }
}

final class GatewayHttpResponse
{
    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly array $headers = []
    ) {}

    public function emit(): void
    {
        http_response_code($this->status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        foreach ($this->headers as $name => $val) {
            header($name . ': ' . $val);
        }
        echo json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

final class GatewayRouteException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}

final class ServiceGatewayMiddleware
{
    /** @var array<string,list<int>> In-process sliding window buckets for lightweight rate limiting */
    private array $rateBuckets = [];

    /** @var callable():int */
    private $clock;

    public function __construct(
        private readonly ServiceRequestVerifier $verifier,
        private readonly int $clientRateLimitPerMinute = 300,
        private readonly int $studentRateLimitPerMinute = 60,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Authenticates, authorizes (scope), and rate-limits an incoming gateway request.
     *
     * @throws ServiceAuthException (400/401/403/503)
     * @throws GatewayRouteException (429 RATE_LIMIT_EXCEEDED)
     */
    public function authenticate(GatewayHttpRequest $request, string $requiredScope): VerifiedServiceCaller
    {
        $caller = $this->verifier->verify(
            $request->method,
            $request->pathWithQuery,
            $request->headers,
            $request->rawBody,
            $requiredScope
        );

        $now = ($this->clock)();
        $this->enforceSlidingWindow('client:' . $caller->client, $this->clientRateLimitPerMinute, $now);
        if ($caller->studentRef !== null && $caller->studentRef !== '') {
            $this->enforceSlidingWindow('student:' . $caller->studentRef, $this->studentRateLimitPerMinute, $now);
        }

        return $caller;
    }

    /**
     * Resolves a canonical Registrar student_number (S-2) to its internal students row.
     *
     * @return array{student_id:int,user_id:int,student_number:string,full_name:string,course:string,year_level:string,status:string}
     */
    public static function resolveStudentByRef(PDO $pdo, string $studentRef): array
    {
        $clean = trim($studentRef);
        $stmt = $pdo->prepare(
            'SELECT student_id, user_id, student_number, full_name, course, year_level, status
             FROM students
             WHERE student_number = ?
             LIMIT 1'
        );
        $stmt->execute([$clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('STUDENT_NOT_FOUND', 'No student record matches the verified student reference.', 404);
        }
        return [
            'student_id' => (int) $row['student_id'],
            'user_id' => (int) ($row['user_id'] ?? 0),
            'student_number' => (string) $row['student_number'],
            'full_name' => (string) $row['full_name'],
            'course' => (string) ($row['course'] ?? ''),
            'year_level' => (string) ($row['year_level'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
        ];
    }

    private function enforceSlidingWindow(string $bucketKey, int $maxPerMinute, int $now): void
    {
        if ($maxPerMinute <= 0) {
            return;
        }
        $cutoff = $now - 60;
        $entries = array_values(array_filter(
            $this->rateBuckets[$bucketKey] ?? [],
            static fn(int $ts): bool => $ts > $cutoff
        ));
        if (count($entries) >= $maxPerMinute) {
            $this->rateBuckets[$bucketKey] = $entries;
            throw new GatewayRouteException('RATE_LIMIT_EXCEEDED', 'Too many requests for this client or student scope. Retry shortly.', 429);
        }
        $entries[] = $now;
        $this->rateBuckets[$bucketKey] = $entries;
    }
}
