<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-01 & P1-02) TDD Regression Suite:
 * - Clean shared service toolkit under services/_shared/
 * - X-Correlation-Id (UUID v4) validation, generation, and header propagation
 * - Structured JSON stderr logging with secret/PII redaction
 * - Safe JSON error envelopes (never leaking stack traces, secrets, or SQL)
 * - Reusable ServiceHttpKernel & ServiceGatewayMiddleware integration
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p1Assert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$sharedBootstrap = $root . '/services/_shared/bootstrap.php';
p1Assert(is_file($sharedBootstrap), 'services/_shared/bootstrap.php exists');
if (!is_file($sharedBootstrap)) {
    echo "\nResult: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $sharedBootstrap;
require_once $root . '/modules/payment/includes/gateway/ServiceGatewayMiddleware.php';

// 1. ServiceCorrelation: valid UUID v4 preserved, invalid/CRLF replaced with fresh UUID v4
p1Assert(class_exists('ServiceCorrelation'), 'ServiceCorrelation class loaded');
$validUuid = '550e8400-e29b-41d4-a716-446655440000';
p1Assert(
    ServiceCorrelation::resolveFromHeaders(['X-Correlation-Id' => $validUuid]) === $validUuid,
    'Preserves valid incoming X-Correlation-Id UUID v4'
);
p1Assert(
    ServiceCorrelation::resolveFromHeaders(['x-correlation-id' => strtoupper($validUuid)]) === strtolower($validUuid),
    'Normalizes uppercase UUID v4 header case-insensitively'
);

$injected = ServiceCorrelation::resolveFromHeaders(['X-Correlation-Id' => "bad\r\nX-Injected: 1"]);
p1Assert(
    ServiceCorrelation::isValidUuidV4($injected) && !str_contains($injected, "\r") && !str_contains($injected, "\n"),
    'Rejects CRLF/malformed X-Correlation-Id and generates clean UUID v4'
);

$generated = ServiceCorrelation::resolveFromHeaders([]);
p1Assert(ServiceCorrelation::isValidUuidV4($generated), 'Generates valid UUID v4 when X-Correlation-Id is absent');

// 2. ServiceStructuredLogger: structured JSON lines + secret redaction
p1Assert(class_exists('ServiceStructuredLogger'), 'ServiceStructuredLogger class loaded');
$capturedLogs = [];
$logger = new ServiceStructuredLogger('sms2-test-service', static function (string $line) use (&$capturedLogs): void {
    $capturedLogs[] = $line;
});
$logger->error('Gateway call failed', $validUuid, [
    'password' => 'SuperSecret123!',
    'api_secret' => 'sk_live_99999',
    'authorization' => 'Bearer tok_abc',
    'x-signature' => 'v1=deadbeef',
    'nested' => ['client_secret' => 'hidden_value', 'safe_code' => 'OK_123'],
    'route' => '/internal/v1/fee-policy',
]);

p1Assert(count($capturedLogs) === 1, 'Structured logger emits exactly one JSON line per event');
$decoded = json_decode($capturedLogs[0] ?? '{}', true);
p1Assert(is_array($decoded), 'Log line is valid JSON');
p1Assert(($decoded['service'] ?? '') === 'sms2-test-service', 'Log JSON includes service name');
p1Assert(($decoded['level'] ?? '') === 'ERROR', 'Log JSON includes uppercase level');
p1Assert(($decoded['correlation_id'] ?? '') === $validUuid, 'Log JSON includes correlation_id');
p1Assert(!empty($decoded['timestamp']), 'Log JSON includes ISO-8601 timestamp');
p1Assert(($decoded['context']['password'] ?? '') === '[REDACTED]', 'Redacts password field');
p1Assert(($decoded['context']['api_secret'] ?? '') === '[REDACTED]', 'Redacts api_secret field');
p1Assert(($decoded['context']['authorization'] ?? '') === '[REDACTED]', 'Redacts authorization field');
p1Assert(($decoded['context']['x-signature'] ?? '') === '[REDACTED]', 'Redacts x-signature field');
p1Assert(($decoded['context']['nested']['client_secret'] ?? '') === '[REDACTED]', 'Redacts nested client_secret field');
p1Assert(($decoded['context']['nested']['safe_code'] ?? '') === 'OK_123', 'Preserves non-sensitive nested fields');
p1Assert(!str_contains($capturedLogs[0], 'SuperSecret123!') && !str_contains($capturedLogs[0], 'sk_live_99999'), 'Raw secrets never appear anywhere in serialized JSON log');

// 3. ServiceJsonResponse: echoes X-Correlation-Id header & envelope consistently
p1Assert(class_exists('ServiceJsonResponse'), 'ServiceJsonResponse class loaded');
$okResp = ServiceJsonResponse::ok(['balance' => '1500.00'], $validUuid, 200);
p1Assert($okResp instanceof GatewayHttpResponse, 'ServiceJsonResponse::ok returns GatewayHttpResponse');
p1Assert($okResp->status === 200, 'ok response has HTTP 200');
p1Assert(($okResp->headers['X-Correlation-Id'] ?? '') === $validUuid, 'ok response echoes X-Correlation-Id header');
p1Assert(($okResp->body['correlation_id'] ?? '') === $validUuid, 'ok response includes correlation_id in JSON body');
p1Assert(($okResp->body['ok'] ?? false) === true, 'ok response sets ok=true');

$errResp = ServiceJsonResponse::error(500, 'INTERNAL_ERROR', 'Unexpected error.', $validUuid);
p1Assert($errResp->status === 500, 'error response has HTTP 500');
p1Assert(($errResp->headers['X-Correlation-Id'] ?? '') === $validUuid, 'error response echoes X-Correlation-Id header');
p1Assert(($errResp->body['ok'] ?? true) === false && ($errResp->body['error'] ?? '') === 'INTERNAL_ERROR', 'error response includes safe error envelope');

// 4. ServiceHttpKernel: dispatches routes, enforces safe error handling, propagates correlation ID even on uncaught Throwable
p1Assert(class_exists('ServiceHttpKernel'), 'ServiceHttpKernel class loaded');
$kernelLogs = [];
$kernelLogger = new ServiceStructuredLogger('sms2-kernel-test', static function (string $line) use (&$kernelLogs): void {
    $kernelLogs[] = $line;
});
$kernel = new ServiceHttpKernel('sms2-kernel-test', $kernelLogger);
$kernel->addRoute('GET', '#^/internal/v1/ping$#', static function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
    return ServiceJsonResponse::ok(['pong' => true], $cid);
});
$kernel->addRoute('GET', '#^/internal/v1/boom$#', static function (): GatewayHttpResponse {
    throw new RuntimeException('SQLSTATE[42S02]: Table secret_internal_table missing; password=leakme');
});

$pingReq = new GatewayHttpRequest('GET', '/internal/v1/ping', ['X-Correlation-Id' => $validUuid]);
$pingRes = $kernel->handle($pingReq);
p1Assert($pingRes->status === 200 && ($pingRes->headers['X-Correlation-Id'] ?? '') === $validUuid, 'Kernel routes GET /internal/v1/ping with X-Correlation-Id');

$boomReq = new GatewayHttpRequest('GET', '/internal/v1/boom', []);
$boomRes = $kernel->handle($boomReq);
$boomJson = json_encode($boomRes->body);
p1Assert($boomRes->status === 500, 'Kernel catches uncaught Throwable and returns HTTP 500');
p1Assert(ServiceCorrelation::isValidUuidV4((string) ($boomRes->headers['X-Correlation-Id'] ?? '')), 'Kernel generates & attaches X-Correlation-Id header on 500 response');
p1Assert(is_string($boomJson) && !str_contains($boomJson, 'SQLSTATE') && !str_contains($boomJson, 'leakme'), 'Kernel 500 response never leaks SQLSTATE or exception message');
p1Assert(count($kernelLogs) === 1, 'Kernel logs uncaught Throwable as structured JSON');

$notFoundRes = $kernel->handle(new GatewayHttpRequest('GET', '/internal/v1/does-not-exist', ['X-Correlation-Id' => $validUuid]));
p1Assert($notFoundRes->status === 404 && ($notFoundRes->headers['X-Correlation-Id'] ?? '') === $validUuid, 'Kernel returns 404 with X-Correlation-Id header on unmatched route');

// 5. Shared PaymentMoney & OutboxWriter availability through services/_shared/bootstrap.php
p1Assert(class_exists('PaymentMoney'), 'services/_shared/bootstrap.php loads PaymentMoney');
p1Assert(PaymentMoney::fromDecimalString('125.50')->add(PaymentMoney::fromDecimalString('0.50'))->toDecimalString() === '126.00', 'Shared PaymentMoney performs exact centavo math');
p1Assert(class_exists('ServiceEventOutbox'), 'services/_shared/bootstrap.php loads ServiceEventOutbox');

// 6. Existing GatewayHttpRequest::correlationId() helper + StranglerGatewayRouter error header propagation
$reqWithCid = new GatewayHttpRequest('GET', '/api/v1/unknown', ['X-Correlation-Id' => $validUuid]);
p1Assert(method_exists($reqWithCid, 'correlationId') && $reqWithCid->correlationId() === $validUuid, 'GatewayHttpRequest::correlationId() resolves valid X-Correlation-Id');

echo "\nPhase 1 (P1-01/P1-02) Toolkit Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
