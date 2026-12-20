<?php
declare(strict_types=1);
/*
 * S0-7 slice 1 regression (no database): HMAC-signed service requests and the Portal-asserted student.
 *
 * Covers SECURITY_ARCHITECTURE.md section 9 (decisions S-1 to S-4, A-1):
 *   Part 1  key store: valid config, every invalid config fails CLOSED (503), no secret in any message
 *   Part 2  a correctly signed request passes (GET and POST), and the verified caller is what the endpoint sees
 *   Part 3  authentication failures: unknown key, disabled key, stale or future timestamp, altered method, path,
 *           query, body, idempotency key, student ref; missing or malformed signature; all answer the same 401
 *   Part 4  request-shape failures: missing correlation id, write without Idempotency-Key, student scope without
 *           X-Student-Ref, X-Student-Ref on a non-student scope
 *   Part 5  authorization: a proven caller without the scope gets 403, and only after the signature is checked
 *   Part 6  rotation: two active keys for one client both work; a removed key stops working
 *   Part 7  hygiene: no secret, signature or canonical string in any exception message; hash_equals is used
 * Usage: php tests/payment-service-identity-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
require_once $root . '/modules/payment/includes/ServiceRequestAuthentication.php';

$checks = 0;
function sid(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) { echo "FAIL: $message\n"; exit(1); }
}

const NOW = 1_800_000_000;
const PORTAL_SECRET = 'portal-secret-AAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
const PORTAL_SECRET_2 = 'portal-secret-BBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
const GATEWAY_SECRET = 'gateway-secret-CCCCCCCCCCCCCCCCCCCCCCCCCCCCC';
const OLD_SECRET = 'disabled-secret-DDDDDDDDDDDDDDDDDDDDDDDDDDDD';
const CORR = '3f2b8c1e-9d4a-4b6f-8e2a-1c5d7e9f0a1b';

$config = json_encode(['keys' => [
    ['key_id' => 'portal-2026a', 'client' => 'student-portal', 'secret' => PORTAL_SECRET, 'scopes' => ['student:self'], 'status' => 'active'],
    ['key_id' => 'portal-2026b', 'client' => 'student-portal', 'secret' => PORTAL_SECRET_2, 'scopes' => ['student:self'], 'status' => 'active'],
    ['key_id' => 'gateway-01', 'client' => 'payment-gateway', 'secret' => GATEWAY_SECRET,
     'scopes' => ['ledger:payments:write', 'fee-catalogue:fee-policy:read'], 'status' => 'active'],
    ['key_id' => 'old-key-01', 'client' => 'payment-gateway', 'secret' => OLD_SECRET, 'scopes' => ['ledger:payments:write'], 'status' => 'disabled'],
]], JSON_THROW_ON_ERROR);

$store = new EnvServiceKeyStore($config);
$verifier = new ServiceRequestVerifier($store, 300, static fn(): int => NOW);
$messages = [];

/** Runs verify() and returns the exception, or null on success. */
function attempt(ServiceRequestVerifier $v, string $method, string $path, array $headers, string $body, string $scope, array &$messages): ?ServiceAuthException
{
    try {
        $v->verify($method, $path, $headers, $body, $scope);
        return null;
    } catch (ServiceAuthException $e) {
        $messages[] = $e->getMessage() . ' | ' . $e->reason;
        return $e;
    }
}
function expectFail(?ServiceAuthException $e, int $status, string $code, string $label): void
{
    sid($e !== null, "$label: refused");
    sid($e !== null && $e->httpStatus === $status && $e->errorCode === $code,
        "$label: expected $status $code, got " . ($e ? "{$e->httpStatus} {$e->errorCode}" : 'success'));
}

$portal = $store->findKey('portal-2026a');
$portal2 = $store->findKey('portal-2026b');
$gateway = $store->findKey('gateway-01');
$old = $store->findKey('old-key-01');
$bodyPost = '{"amount":"1350.00","amount_centavos":135000,"source":"GATEWAY"}';
$sign = static fn(ServiceKey $k, string $m, string $p, string $b, string $idem = '', string $stu = '', ?int $at = null): array
    => ServiceRequestSigner::headers($k, $m, $p, $b, CORR, $idem, $stu, $at ?? NOW);

// ------------------------------------------------------------ Part 1: key store
sid($portal instanceof ServiceKey && $portal->client === 'student-portal' && $portal->active, 'store loads an active key');
sid($old instanceof ServiceKey && !$old->active, 'store loads a disabled key as inactive');
sid($store->findKey('nobody') === null, 'unknown key id returns null (not an error)');
sid((new EnvServiceKeyStore(''))->findKey('portal-2026a') === null, 'empty config means no keys (nothing allowed), not an outage');

$secretLike = 'x-very-secret-value-that-must-not-leak-0000000';
$badConfigs = [
    'invalid JSON' => '{"keys":[',
    'wrong top level' => '{"key":[]}',
    'short secret' => json_encode(['keys' => [['key_id' => 'abc', 'client' => 'svc', 'secret' => 'short', 'scopes' => ['billing:read'], 'status' => 'active']]]),
    'unknown scope' => json_encode(['keys' => [['key_id' => 'abc', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => ['ledger:everything'], 'status' => 'active']]]),
    'empty scopes' => json_encode(['keys' => [['key_id' => 'abc', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => [], 'status' => 'active']]]),
    'bad status' => json_encode(['keys' => [['key_id' => 'abc', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => ['billing:read'], 'status' => 'enabled']]]),
    'bad key id' => json_encode(['keys' => [['key_id' => 'A B', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => ['billing:read'], 'status' => 'active']]]),
    'duplicate key id' => json_encode(['keys' => [
        ['key_id' => 'abc', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => ['billing:read'], 'status' => 'active'],
        ['key_id' => 'abc', 'client' => 'svc', 'secret' => $secretLike, 'scopes' => ['billing:read'], 'status' => 'active'],
    ]]),
];
foreach ($badConfigs as $label => $json) {
    $bad = new EnvServiceKeyStore((string) $json);
    try {
        $bad->findKey('abc');
        sid(false, "bad config ($label): must fail closed");
    } catch (ServiceAuthException $e) {
        sid($e->httpStatus === 503 && $e->errorCode === 'SERVICE_AUTH_UNAVAILABLE', "bad config ($label): 503 SERVICE_AUTH_UNAVAILABLE");
        sid(!str_contains($e->getMessage() . $e->reason, $secretLike), "bad config ($label): secret not in the message");
        $messages[] = $e->getMessage() . ' | ' . $e->reason;
    }
    // A verifier on a broken store refuses every request with 503, it never lets one through.
    $e = attempt(new ServiceRequestVerifier($bad, 300, static fn(): int => NOW), 'GET', '/api/v1/me/billing',
        $sign($portal, 'GET', '/api/v1/me/billing', '', '', '2023-00001'), '', 'student:self', $messages);
    expectFail($e, 503, 'SERVICE_AUTH_UNAVAILABLE', "verifier on bad config ($label)");
}

// ------------------------------------------------------------ Part 2: correct requests pass
$getPath = '/api/v1/me/billing?term=7';
$caller = $verifier->verify('GET', $getPath, $sign($portal, 'GET', $getPath, '', '', '2023-00001'), '', 'student:self');
sid($caller->client === 'student-portal' && $caller->keyId === 'portal-2026a', 'signed GET: caller is the Student Portal');
sid($caller->studentRef === '2023-00001', 'signed GET: the student comes from the signed X-Student-Ref');
sid($caller->correlationId === CORR, 'signed GET: correlation id is passed through');

$postPath = '/internal/v1/ledger/payments';
$caller = $verifier->verify('POST', $postPath, $sign($gateway, 'POST', $postPath, $bodyPost, 'paymongo-evt-123'), $bodyPost, 'ledger:payments:write');
sid($caller->client === 'payment-gateway' && $caller->idempotencyKey === 'paymongo-evt-123', 'signed POST: gateway with its idempotency key');
sid($caller->studentRef === null, 'signed POST: no student on a service scope');

$lower = array_change_key_case($sign($portal, 'GET', $getPath, '', '', '2023-00001'), CASE_LOWER);
sid($verifier->verify('get', $getPath, $lower, '', 'student:self')->client === 'student-portal', 'header names and method are case-insensitive');

$server = [];
foreach ($sign($gateway, 'POST', $postPath, $bodyPost, 'evt-9') as $name => $value) {
    $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
}
sid($verifier->verify('POST', $postPath, ServiceRequestVerifier::headersFromServer($server), $bodyPost, 'ledger:payments:write')->client === 'payment-gateway',
    'headersFromServer() reads the same headers PHP puts in $_SERVER');

// ------------------------------------------------------------ Part 3: authentication failures (all the same 401)
$h = $sign($gateway, 'POST', $postPath, $bodyPost, 'evt-1');
$cases = [
    'unknown key id' => ['POST', $postPath, ['X-Client-Id' => 'nobody-01'] + $h, $bodyPost],
    'disabled key' => ['POST', $postPath, $sign($old, 'POST', $postPath, $bodyPost, 'evt-1'), $bodyPost],
    'timestamp 301 s old' => ['POST', $postPath, $sign($gateway, 'POST', $postPath, $bodyPost, 'evt-1', '', NOW - 301), $bodyPost],
    'timestamp 301 s ahead' => ['POST', $postPath, $sign($gateway, 'POST', $postPath, $bodyPost, 'evt-1', '', NOW + 301), $bodyPost],
    'timestamp not a number' => ['POST', $postPath, ['X-Timestamp' => '1800000000.5'] + $h, $bodyPost],
    'altered body (amount changed)' => ['POST', $postPath, $h, str_replace('1350.00', '9350.00', $bodyPost)],
    'altered body (whitespace)' => ['POST', $postPath, $h, $bodyPost . ' '],
    'altered method' => ['PUT', $postPath, $h, $bodyPost],
    'altered path' => ['POST', '/internal/v1/ledger/payments/other', $h, $bodyPost],
    'altered query' => ['POST', $postPath . '?dry_run=0', $h, $bodyPost],
    'altered idempotency key' => ['POST', $postPath, ['Idempotency-Key' => 'evt-2'] + $h, $bodyPost],
    'signature from another key' => ['POST', $postPath, ['X-Signature' => $sign($portal, 'POST', $postPath, $bodyPost, 'evt-1')['X-Signature']] + $h, $bodyPost],
    'malformed signature' => ['POST', $postPath, ['X-Signature' => 'v1=xyz'] + $h, $bodyPost],
    'wrong signature version' => ['POST', $postPath, ['X-Signature' => 'v2=' . substr($h['X-Signature'], 3)] + $h, $bodyPost],
];
foreach ($cases as $label => [$m, $p, $headers, $b]) {
    expectFail(attempt($verifier, $m, $p, $headers, $b, 'ledger:payments:write', $messages), 401, 'SERVICE_AUTH_FAILED', $label);
}
$hs = $sign($portal, 'GET', $getPath, '', '', '2023-00001');
expectFail(attempt($verifier, 'GET', $getPath, ['X-Student-Ref' => '2023-00002'] + $hs, '', 'student:self', $messages),
    401, 'SERVICE_AUTH_FAILED', 'student ref changed after signing (acting for another student)');
$noSig = $h;
unset($noSig['X-Signature']);
expectFail(attempt($verifier, 'POST', $postPath, $noSig, $bodyPost, 'ledger:payments:write', $messages), 401, 'SERVICE_AUTH_REQUIRED', 'missing signature');
expectFail(attempt($verifier, 'GET', '/api/v1/me/billing', [], '', 'student:self', $messages), 401, 'SERVICE_AUTH_REQUIRED', 'no credentials at all');

// ------------------------------------------------------------ Part 4: request-shape failures (400)
$noCorr = $h;
unset($noCorr['X-Correlation-Id']);
expectFail(attempt($verifier, 'POST', $postPath, $noCorr, $bodyPost, 'ledger:payments:write', $messages), 400, 'INVALID_CORRELATION_ID', 'missing correlation id');
expectFail(attempt($verifier, 'POST', $postPath, ['X-Correlation-Id' => 'not-a-uuid'] + $h, $bodyPost, 'ledger:payments:write', $messages), 400, 'INVALID_CORRELATION_ID', 'non-UUID correlation id');
$noIdem = $sign($gateway, 'POST', $postPath, $bodyPost);
expectFail(attempt($verifier, 'POST', $postPath, $noIdem, $bodyPost, 'ledger:payments:write', $messages), 400, 'IDEMPOTENCY_KEY_REQUIRED', 'POST without Idempotency-Key');
expectFail(attempt($verifier, 'GET', $getPath, $sign($portal, 'GET', $getPath, ''), '', 'student:self', $messages), 400, 'STUDENT_REF_REQUIRED', 'student:self without X-Student-Ref');
expectFail(attempt($verifier, 'GET', $getPath, $sign($portal, 'GET', $getPath, '', '', "2023' OR 1=1"), '', 'student:self', $messages), 400, 'STUDENT_REF_REQUIRED', 'student ref with SQL characters');
expectFail(attempt($verifier, 'POST', $postPath, $sign($gateway, 'POST', $postPath, $bodyPost, 'evt-1', '2023-00001'), $bodyPost, 'ledger:payments:write', $messages),
    400, 'STUDENT_REF_NOT_ALLOWED', 'X-Student-Ref on a service scope');

// ------------------------------------------------------------ Part 5: authorization (403 only after a valid signature)
$denied = attempt($verifier, 'POST', $postPath, $sign($portal, 'POST', $postPath, $bodyPost, 'evt-1'), $bodyPost, 'ledger:payments:write', $messages);
expectFail($denied, 403, 'SCOPE_NOT_GRANTED', 'Student Portal key cannot post payments');
$badSigNoScope = ['X-Signature' => 'v1=' . str_repeat('0', 64)] + $sign($portal, 'POST', $postPath, $bodyPost, 'evt-1');
expectFail(attempt($verifier, 'POST', $postPath, $badSigNoScope, $bodyPost, 'ledger:payments:write', $messages), 401, 'SERVICE_AUTH_FAILED',
    'bad signature AND missing scope answers 401, so scopes cannot be probed without a valid key');
expectFail(attempt($verifier, 'GET', '/internal/v1/fee-catalogue/payment-fee-policy',
    $sign($gateway, 'GET', '/internal/v1/fee-catalogue/payment-fee-policy', ''), '', 'billing:read', $messages), 403, 'SCOPE_NOT_GRANTED', 'gateway lacks billing:read');

// ------------------------------------------------------------ Part 6: rotation (S-4)
sid($verifier->verify('GET', $getPath, $sign($portal2, 'GET', $getPath, '', '', '2023-00001'), '', 'student:self')->client === 'student-portal',
    'rotation: the second active key of the same client works');
$rotated = new EnvServiceKeyStore((string) json_encode(['keys' => [
    ['key_id' => 'portal-2026b', 'client' => 'student-portal', 'secret' => PORTAL_SECRET_2, 'scopes' => ['student:self'], 'status' => 'active'],
]]));
$afterRotation = new ServiceRequestVerifier($rotated, 300, static fn(): int => NOW);
expectFail(attempt($afterRotation, 'GET', $getPath, $sign($portal, 'GET', $getPath, '', '', '2023-00001'), '', 'student:self', $messages),
    401, 'SERVICE_AUTH_FAILED', 'rotation: the removed key stops working');
sid($afterRotation->verify('GET', $getPath, $sign($portal2, 'GET', $getPath, '', '', '2023-00001'), '', 'student:self')->keyId === 'portal-2026b',
    'rotation: the remaining key still works');

// ------------------------------------------------------------ Part 7: hygiene
$allMessages = implode("\n", $messages);
foreach ([PORTAL_SECRET, PORTAL_SECRET_2, GATEWAY_SECRET, OLD_SECRET, $secretLike, substr($h['X-Signature'], 3), 'PMS-HMAC-v1'] as $needle) {
    sid(!str_contains($allMessages, $needle), 'no secret, signature or canonical string in any exception message or reason');
}
sid(count($messages) >= 30, 'the hygiene scan saw every refusal (' . count($messages) . ' messages)');
$src = (string) file_get_contents($root . '/modules/payment/includes/ServiceRequestAuthentication.php');
sid(str_contains($src, 'hash_equals($expected, $signature)'), 'signatures are compared with hash_equals (constant time)');
sid(!preg_match('/\$expected\s*(===|==|!==|!=)\s*\$signature|\$signature\s*(===|==|!==|!=)\s*\$expected/', $src), 'no plain comparison of signatures');
sid(!preg_match('/\b(echo|print|error_log|var_dump|print_r)\b/', $src), 'the library prints and logs nothing itself');

echo "PASS: $checks service-identity checks (S0-7 slice 1: key store, signatures, scopes, rotation, hygiene).\n";
