<?php
declare(strict_types=1);

if (is_file(__DIR__ . '/../config/env_loader.php')) {
    require_once __DIR__ . '/../config/env_loader.php';
}

/**
 * Outbound HMAC-SHA256 Signed Student Portal Webhook Service.
 *
 * Implements the exact 1:1 contract expected by `khnny/sms2-student-portal/webhook.php`:
 * - Headers:
 *     Content-Type: application/json; charset=utf-8
 *     X-SMS2-Timestamp: <unix-seconds>
 *     X-SMS2-Signature: sha256=<HMAC-SHA256(timestamp + "." + rawBody, secret)>
 * - Payload:
 *     {"id":"<uuid-v4>","type":"payment.*","subjects":{"student_ids":["..."]},"data":{"message":"...",...}}
 *
 * Strictly non-fatal and offline-safe: no-ops with zero network I/O when
 * `STUDENT_PORTAL_WEBHOOK_URL` or `STUDENT_PORTAL_WEBHOOK_SECRET` is unset,
 * and never throws transport or serialization errors into financial callers.
 */
final class StudentPortalWebhookService
{
    public const EVENT_PAYMENT_VERIFIED = 'payment.verified';
    public const EVENT_BILLING_POSTED = 'payment.billing_posted';
    public const EVENT_CONCERN_UPDATED = 'payment.concern_updated';
    public const EVENT_CREDIT_UPDATED = 'payment.credit_updated';

    private readonly string $webhookUrl;
    private readonly string $webhookSecret;
    private readonly ?Closure $transport;
    private readonly ?Closure $clock;

    /**
     * @param ?callable(string, list<string>, string): (array{status:int,body?:string,error?:?string}|int) $transport
     * @param ?callable(): int $clock
     */
    public function __construct(
        ?string $webhookUrl = null,
        ?string $webhookSecret = null,
        ?callable $transport = null,
        ?callable $clock = null
    ) {
        if ($webhookUrl === null || $webhookSecret === null) {
            self::ensureEnvLoaded();
        }

        $resolvedUrl = $webhookUrl !== null
            ? $webhookUrl
            : (string) (getenv('STUDENT_PORTAL_WEBHOOK_URL') ?: '');
        $resolvedSecret = $webhookSecret !== null
            ? $webhookSecret
            : (string) (getenv('STUDENT_PORTAL_WEBHOOK_SECRET') ?: '');

        $this->webhookUrl = trim($resolvedUrl);
        $this->webhookSecret = trim($resolvedSecret);
        $this->transport = $transport !== null ? Closure::fromCallable($transport) : null;
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : null;
    }

    /**
     * Sends a signed event to the external Student Portal webhook receiver.
     *
     * @param list<string> $studentIds
     * @param array<string,mixed> $extraData
     * @return array{sent:bool,skipped:bool,attempted:bool,reason?:string,http_status?:int,event_id?:string,error:?string}
     */
    public function sendEvent(
        string $eventType,
        array $studentIds,
        string $message,
        array $extraData = [],
        ?string $eventId = null
    ): array {
        try {
            if (!$this->isConfigured()) {
                return [
                    'sent' => false,
                    'skipped' => true,
                    'attempted' => false,
                    'reason' => 'not_configured',
                    'error' => null,
                ];
            }

            $cleanType = trim($eventType);
            $cleanStudentIds = array_values(array_unique(array_filter(
                array_map(static fn(mixed $v): string => trim((string) $v), $studentIds),
                static fn(string $v): bool => $v !== ''
            )));

            if ($cleanType === '' || $cleanStudentIds === []) {
                return [
                    'sent' => false,
                    'skipped' => true,
                    'attempted' => false,
                    'reason' => 'invalid_payload',
                    'error' => null,
                ];
            }

            $resolvedEventId = ($eventId !== null && trim($eventId) !== '') ? trim($eventId) : self::uuidV4();
            $data = $extraData;
            $data['message'] = trim($message);

            $payload = [
                'id' => $resolvedEventId,
                'type' => $cleanType,
                'subjects' => [
                    'student_ids' => $cleanStudentIds,
                ],
                'data' => $data,
            ];

            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $nowUnix = $this->clock !== null ? (int) ($this->clock)() : time();
            $timestamp = (string) $nowUnix;
            $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $this->webhookSecret);

            $headers = [
                'Content-Type: application/json; charset=utf-8',
                'X-SMS2-Timestamp: ' . $timestamp,
                'X-SMS2-Signature: ' . $signature,
            ];

            $result = $this->dispatch($this->webhookUrl, $headers, $body);
            $status = (int) ($result['status'] ?? 0);
            $err = isset($result['error']) && is_string($result['error']) ? trim($result['error']) : '';

            if ($status >= 200 && $status < 300) {
                return [
                    'sent' => true,
                    'skipped' => false,
                    'attempted' => true,
                    'http_status' => $status,
                    'event_id' => $resolvedEventId,
                    'error' => null,
                ];
            }

            $errorDetail = $err !== '' ? $err : ('Webhook returned HTTP ' . $status);
            error_log(sprintf(
                'StudentPortalWebhookService delivery failed (%s, event=%s): %s',
                $cleanType,
                $resolvedEventId,
                $errorDetail
            ));

            return [
                'sent' => false,
                'skipped' => false,
                'attempted' => true,
                'http_status' => $status,
                'event_id' => $resolvedEventId,
                'error' => $errorDetail,
            ];
        } catch (Throwable $e) {
            error_log('StudentPortalWebhookService unexpected error: ' . $e->getMessage());
            return [
                'sent' => false,
                'skipped' => false,
                'attempted' => true,
                'http_status' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Alias for `sendEvent()` supporting deterministic `$eventId` across retries.
     *
     * @param list<string> $studentIds
     * @param array<string,mixed> $extraData
     * @return array{sent:bool,skipped:bool,attempted:bool,reason?:string,http_status?:int,event_id?:string,error:?string}
     */
    public function emit(
        string $eventType,
        array $studentIds,
        string $message,
        array $extraData = [],
        ?string $eventId = null
    ): array {
        return $this->sendEvent($eventType, $studentIds, $message, $extraData, $eventId);
    }

    /**
     * Formats a deterministic UUID-style identifier from SHA-256 so receiver-side deduplication
     * remains stable across outbox retries and unlinked-account replays.
     */
    public static function deterministicUuid(string $seed): string
    {
        $bytes = substr(hash('sha256', $seed, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Verifies a webhook signature using the exact `khnny/sms2-student-portal/webhook.php` formula.
     */
    public static function verifySignature(
        string $timestamp,
        string $body,
        string $signature,
        string $secret,
        int $now,
        int $toleranceSeconds = 300
    ): bool {
        $cleanSecret = trim($secret);
        $cleanTs = trim($timestamp);
        if ($cleanSecret === '' || !preg_match('/^\d+$/', $cleanTs)) {
            return false;
        }
        $tsInt = (int) $cleanTs;
        if (abs($now - $tsInt) > max(0, $toleranceSeconds)) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $cleanTs . '.' . $body, $cleanSecret);
        return hash_equals($expected, $signature);
    }

    public function isConfigured(): bool
    {
        if ($this->webhookUrl === '' || $this->webhookSecret === '') {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $this->webhookUrl) === 1) {
            return false;
        }
        if (filter_var($this->webhookUrl, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($this->webhookUrl);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return false;
        }
        if ($scheme === 'https') {
            return true;
        }
        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * @param list<string> $headers
     * @return array{status:int,body:string,error:?string}
     */
    private function dispatch(string $url, array $headers, string $body): array
    {
        if ($this->transport !== null) {
            $res = ($this->transport)($url, $headers, $body);
            if (is_int($res)) {
                return ['status' => $res, 'body' => '', 'error' => null];
            }
            if (is_array($res)) {
                return [
                    'status' => (int) ($res['status'] ?? 0),
                    'body' => (string) ($res['body'] ?? ''),
                    'error' => isset($res['error']) && $res['error'] !== null ? (string) $res['error'] : null,
                ];
            }
            return ['status' => 0, 'body' => '', 'error' => 'Invalid custom webhook transport response'];
        }

        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'cURL extension unavailable'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL'];
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            $responseBody = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);

            return [
                'status' => $status,
                'body' => is_string($responseBody) ? $responseBody : '',
                'error' => $curlErr !== '' ? $curlErr : null,
            ];
        } finally {
            curl_close($ch);
        }
    }

    private static function ensureEnvLoaded(): void
    {
        if (function_exists('paymentEnsureModuleEnvLoaded')) {
            paymentEnsureModuleEnvLoaded();
            return;
        }
        if (function_exists('payment_load_env')) {
            $envPath = __DIR__ . '/../.env';
            if (is_file($envPath)) {
                payment_load_env($envPath, false);
            }
        }
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
