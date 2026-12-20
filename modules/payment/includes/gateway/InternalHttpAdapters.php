<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceGatewayMiddleware.php';
require_once dirname(__DIR__) . '/PublishedFeeScheduleReader.php';
require_once dirname(__DIR__) . '/AcademicTermContracts.php';

/**
 * Phase 4B: HTTP Client Adapters mirroring in-process PHP interfaces (`S0-4`).
 *
 * Allows any module or extracted microservice (Phase 5) to consume Fee Catalogue, Billing, and
 * Payment & Ledger over `/internal/v1` with identical return contracts and zero business-logic changes.
 *
 * Transport is injectable (`callable(string $method, string $pathWithQuery, array $headers, string $rawBody): array{status:int,body:string}`)
 * so contract tests run identically in-process against StranglerGatewayRouter or over live HTTP/cURL.
 */
final class InternalHttpTransport
{
    /** @var callable(string,string,array<string,string>,string):array{status:int,body:string} */
    private $transport;

    /** @var callable():int */
    private $clock;

    /**
     * @param (callable(string,string,array<string,string>,string):array{status:int,body:string})|null $transport
     * @param (callable():int)|null $clock
     */
    public function __construct(
        private readonly ServiceKey $serviceKey,
        private readonly string $baseUrl = '',
        ?callable $transport = null,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn(): int => time();
        $this->transport = $transport ?? $this->defaultCurlTransport();
    }

    /**
     * @param array<string,mixed>|null $jsonPayload
     * @return array{status:int,data:array<string,mixed>}
     */
    public function request(
        string $method,
        string $pathWithQuery,
        ?array $jsonPayload = null,
        string $idempotencyKey = '',
        string $studentRef = '',
        ?string $correlationId = null
    ): array {
        $method = strtoupper($method);
        $rawBody = $jsonPayload !== null
            ? json_encode($jsonPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : '';
        $cid = $correlationId ?? self::uuidV4();
        $headers = ServiceRequestSigner::headers(
            $this->serviceKey,
            $method,
            $pathWithQuery,
            $rawBody,
            $cid,
            $idempotencyKey,
            $studentRef,
            ($this->clock)()
        );
        $headers['Accept'] = 'application/json';
        if ($rawBody !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        $res = ($this->transport)($method, $pathWithQuery, $headers, $rawBody);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        return [
            'status' => (int) ($res['status'] ?? 500),
            'data' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * @return callable(string,string,array<string,string>,string):array{status:int,body:string}
     */
    private function defaultCurlTransport(): callable
    {
        $baseUrl = rtrim($this->baseUrl, '/');
        return static function (string $method, string $pathWithQuery, array $headers, string $rawBody) use ($baseUrl): array {
            if ($baseUrl === '') {
                throw new RuntimeException('InternalHttpTransport requires a baseUrl or custom transport.');
            }
            $ch = curl_init($baseUrl . $pathWithQuery);
            if ($ch === false) {
                throw new RuntimeException('Unable to initialize cURL transport.');
            }
            $headerLines = [];
            foreach ($headers as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            if ($rawBody !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['status' => $status > 0 ? $status : 503, 'body' => is_string($body) ? $body : ''];
        };
    }

    private static function uuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

/**
 * HTTP implementation of FS-T11 PublishedFeeScheduleReader calling
 * GET /internal/v1/terms/{termId}/published-fee-schedule.
 */
final class HttpPublishedFeeScheduleReader implements PublishedFeeScheduleReader
{
    public function __construct(private readonly InternalHttpTransport $http) {}

    public function publishedSchedule(int $academicTermId): array
    {
        if ($academicTermId <= 0) {
            throw new PublishedFeeScheduleException(
                PublishedFeeScheduleException::INVALID_TERM_ID,
                'Academic term id must be a positive integer.'
            );
        }
        $res = $this->http->request('GET', '/internal/v1/terms/' . $academicTermId . '/published-fee-schedule');
        if ($res['status'] === 200 && !empty($res['data']['ok']) && is_array($res['data']['data'] ?? null)) {
            return $res['data']['data'];
        }
        $code = (string) ($res['data']['error'] ?? PublishedFeeScheduleException::PUBLISHED_SCHEDULE_INVALID);
        $msg = (string) ($res['data']['message'] ?? 'Unable to load published fee schedule via internal HTTP contract.');
        throw new PublishedFeeScheduleException($code, $msg);
    }
}

/**
 * HTTP implementation of TermActivityReader calling
 * GET /internal/v1/billing/term-activity?ay_code=...&semester=...
 */
final class HttpTermActivityReader implements TermActivityReader
{
    public function __construct(private readonly InternalHttpTransport $http) {}

    public function hasFinancialActivity(string $ayCode, string $semesterType): bool
    {
        $qs = http_build_query(['ay_code' => $ayCode, 'semester' => $semesterType]);
        $res = $this->http->request('GET', '/internal/v1/billing/term-activity?' . $qs);
        if ($res['status'] !== 200 || empty($res['data']['ok'])) {
            throw new RuntimeException('Internal term-activity read failed (HTTP ' . $res['status'] . ').');
        }
        return (bool) ($res['data']['data']['has_financial_activity'] ?? false);
    }
}

/**
 * HTTP implementation of TermCloseBlockerReader calling
 * POST /internal/v1/ledger/close-blockers.
 */
final class HttpTermCloseBlockerReader implements TermCloseBlockerReader
{
    public function __construct(private readonly InternalHttpTransport $http) {}

    public function closeBlockers(array $term): array
    {
        $key = 'close-blockers:' . (string) ($term['academic_term_id'] ?? '0') . ':' . gmdate('YmdHi');
        $res = $this->http->request('POST', '/internal/v1/ledger/close-blockers', $term, $key);
        if ($res['status'] !== 200 || empty($res['data']['ok']) || !is_array($res['data']['data']['blockers'] ?? null)) {
            throw new RuntimeException('Internal close-blockers check failed (HTTP ' . $res['status'] . ').');
        }
        return $res['data']['data']['blockers'];
    }
}
