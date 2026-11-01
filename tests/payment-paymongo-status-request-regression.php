<?php
declare(strict_types=1);

require_once __DIR__ . '/../modules/payment/includes/PayMongoStatusRequest.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};
$csrf = static fn(string $token): bool => hash_equals('synthetic-csrf', $token);

$localRead = PayMongoStatusRequest::evaluate('GET', [], [], $csrf);
$assert($localRead['allowed'] && !$localRead['provider_check'], 'Plain GET must remain a read-only status request.');
$forcedRead = PayMongoStatusRequest::evaluate('GET', ['force' => '1'], [], $csrf);
$assert($forcedRead['allowed'] && $forcedRead['force'] && !$forcedRead['provider_check'], 'GET force refresh must remain local-only.');
$assert(PayMongoStatusRequest::evaluate('GET', ['provider_check' => '1'], [], $csrf)['status'] === 405, 'GET provider check must be rejected.');
$assert(PayMongoStatusRequest::evaluate('GET', ['provider_check' => '0'], [], $csrf)['status'] === 405, 'Any GET provider_check parameter must be rejected.');
$assert(PayMongoStatusRequest::evaluate('POST', [], [], $csrf)['status'] === 405, 'POST without explicit provider_check must be rejected.');
$assert(PayMongoStatusRequest::evaluate('POST', ['provider_check' => '1'], ['provider_check' => '1', 'csrf_token' => 'synthetic-csrf'], $csrf)['status'] === 405, 'Provider check selector must not be accepted in the query string.');
$validPost = PayMongoStatusRequest::evaluate('POST', [], ['provider_check' => '1', 'csrf_token' => 'synthetic-csrf', 'force' => '1'], $csrf);
$assert($validPost['allowed'] && $validPost['provider_check'] && $validPost['force'], 'POST with valid CSRF must authorize an explicit provider check.');
$assert(PayMongoStatusRequest::evaluate('POST', [], ['provider_check' => '1'], $csrf)['status'] === 403, 'Missing CSRF must be rejected.');
$assert(PayMongoStatusRequest::evaluate('POST', [], ['provider_check' => '1', 'csrf_token' => 'wrong'], $csrf)['status'] === 403, 'Invalid CSRF must be rejected.');
$assert(PayMongoStatusRequest::evaluate('PUT', [], [], $csrf)['status'] === 405, 'Unsupported methods must be rejected.');

$endpoint = file_get_contents(__DIR__ . '/../modules/payment/api/paymongo/status.php');
$dashboard = file_get_contents(__DIR__ . '/../modules/payment/assets/js/payment-admin-dashboard.js');
$integration = file_get_contents(__DIR__ . '/../modules/payment/pages/mis_admin/online-payment-integration.php');
$dashboardPage = file_get_contents(__DIR__ . '/../modules/payment/pages/mis_admin/dashboard.php');
$assert(is_string($endpoint) && str_contains($endpoint, "PayMongoStatusRequest::evaluate("), 'Status endpoint must use the request policy helper.');
$assert(is_string($endpoint) && str_contains($endpoint, 'verifyCsrfToken($token)'), 'Endpoint must validate CSRF before provider-check execution.');
$assert(is_string($endpoint) && str_contains($endpoint, '$providerCheckRequested = $request[\'provider_check\'];') && str_contains($endpoint, 'if ($providerCheckRequested && $apiCredentialsFormatValid)'), 'Only the validated request decision may dispatch provider calls.');
$assert(is_string($dashboard) && str_contains($dashboard, "method: 'POST'") && str_contains($dashboard, 'csrf_token: window.MIS_CSRF_TOKEN'), 'MIS dashboard must send provider checks as CSRF-protected POST.');
$assert(is_string($dashboardPage) && str_contains($dashboardPage, 'window.MIS_CSRF_TOKEN ='), 'MIS dashboard must provide its session CSRF token.');
$assert(is_string($integration) && str_contains($integration, "method: providerCheck ? 'POST' : 'GET'") && str_contains($integration, "body.set('csrf_token', csrfToken)"), 'PayMongo integration page must POST provider checks with CSRF.');

echo "PayMongo status request policy passed. Assertions: {$assertions}.", PHP_EOL;
