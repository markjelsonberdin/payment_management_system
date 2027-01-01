<?php
declare(strict_types=1);

/**
 * Live HTTPS Connectivity & Security Pre-Flight Verifier for PMS <-> CRAD REST API (`/api/v1/crad/*`).
 *
 * Signs real `PMS-HMAC-v1` requests and executes 9 end-to-end checks (4 happy paths + 5 negative
 * security probes) against Staging (`payment-staging`) or Production before handing credentials to CRAD.
 * Never logs or prints the raw HMAC secret.
 *
 * Usage (preferred — secrets via environment variables):
 *   CRAD_VERIFY_BASE_URL="https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com/api/v1"
 *   CRAD_VERIFY_KEY_ID="crad-stg-2026a"
 *   CRAD_VERIFY_SECRET="<64-hex-secret>"
 *   php scripts/verify-crad-integration.php --student=S269990001
 *
 * Optional flags:
 *   --base-url=...   Override CRAD_VERIFY_BASE_URL
 *   --key-id=...     Override CRAD_VERIFY_KEY_ID
 *   --secret=...     Override CRAD_VERIFY_SECRET (avoid in shared shell history)
 *   --student=...    Canonical ^S[0-9]{9}$ test student (default: S269990001)
 *   --insecure       Skip TLS verification (local HTTP/self-signed dev ONLY)
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "ERROR: CLI only.\n");
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "ERROR: PHP cURL extension is required.\n");
    exit(1);
}

$opts = getopt('', ['base-url::', 'key-id::', 'secret::', 'student::', 'insecure']);
$baseUrl = rtrim(trim((string) ($opts['base-url'] ?? getenv('CRAD_VERIFY_BASE_URL') ?: '')), '/');
$keyId = trim((string) ($opts['key-id'] ?? getenv('CRAD_VERIFY_KEY_ID') ?: ''));
$secret = trim((string) ($opts['secret'] ?? getenv('CRAD_VERIFY_SECRET') ?: ''));
$student = strtoupper(trim((string) ($opts['student'] ?? 'S269990001')));
$insecure = array_key_exists('insecure', $opts);

if ($baseUrl === '' || $keyId === '' || $secret === '') {
    fwrite(
        STDERR,
        "USAGE: Set CRAD_VERIFY_BASE_URL, CRAD_VERIFY_KEY_ID, and CRAD_VERIFY_SECRET (or pass --base-url/--key-id/--secret).\n"
    );
    exit(1);
}
if (!preg_match('/^S[0-9]{9}$/', $student)) {
    fwrite(STDERR, "ERROR: --student must match ^S[0-9]{9}$ (got '{$student}').\n");
    exit(1);
}

$baseParts = parse_url($baseUrl);
$basePath = rtrim((string) ($baseParts['path'] ?? '/api/v1'), '/');

$uuidV4 = static function (): string {
    return sprintf(
        '%08x-%04x-4%03x-8%03x-%012x',
        random_int(0, 0xffffffff),
        random_int(0, 0xffff),
        random_int(0, 0xfff),
        random_int(0, 0xfff),
        random_int(0, 0xffffffffffff)
    );
};

/**
 * Sends a signed (or intentionally mutated) GET request to the PMS gateway.
 *
 * @return array{status:int,headers:array<string,string>,body:array<string,mixed>,raw:string,error:?string}
 */
$call = static function (
    string $relPathWithQuery,
    ?string $overrideSecret = null,
    ?string $extraStudentRefHeader = null
) use ($baseUrl, $basePath, $keyId, $secret, $insecure, $uuidV4): array {
    $rel = '/' . ltrim($relPathWithQuery, '/');
    $fullUrl = $baseUrl . $rel;
    $signedPath = $basePath . $rel;
    $ts = (string) time();
    $corr = $uuidV4();
    $bodyHash = hash('sha256', '');
    $sRef = $extraStudentRefHeader ?? '';
    $canonical = implode("\n", ['PMS-HMAC-v1', 'GET', $signedPath, $ts, $bodyHash, '', $sRef]);
    $sig = 'v1=' . hash_hmac('sha256', $canonical, $overrideSecret ?? $secret);

    $reqHeaders = [
        'Accept: application/json',
        'X-Client-Id: ' . $keyId,
        'X-Timestamp: ' . $ts,
        'X-Correlation-Id: ' . $corr,
        'X-Signature: ' . $sig,
    ];
    if ($extraStudentRefHeader !== null) {
        $reqHeaders[] = 'X-Student-Ref: ' . $extraStudentRefHeader;
    }

    $respHeaders = [];
    $ch = curl_init($fullUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => $reqHeaders,
        CURLOPT_SSL_VERIFYPEER => !$insecure,
        CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $k = strtolower(trim(substr($line, 0, $pos)));
                $v = trim(substr($line, $pos + 1));
                $respHeaders[$k] = $v;
            }
            return strlen($line);
        },
    ]);
    $raw = curl_exec($ch);
    $err = $raw === false ? curl_error($ch) : null;
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'headers' => $respHeaders,
        'body' => is_array($decoded) ? $decoded : [],
        'raw' => is_string($raw) ? $raw : '',
        'error' => $err,
    ];
};

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

echo "=== PMS <-> CRAD Live Pre-Flight Verification ===\n";
echo "Target Base URL : {$baseUrl}\n";
echo "Client Key ID   : {$keyId}\n";
echo "Test Student    : {$student}\n\n";

// 1. GET /crad/fees
$r1 = $call('/crad/fees');
$fees = (array) ($r1['body']['data']['fees'] ?? []);
$feeCodes = array_column($fees, 'fee_code');
$hasTuitionLeak = false;
foreach ($feeCodes as $fc) {
    if (str_starts_with(strtoupper((string) $fc), 'TUI-')) {
        $hasTuitionLeak = true;
    }
}
$check(
    $r1['status'] === 200
        && ($r1['body']['ok'] ?? false) === true
        && str_contains(strtolower($r1['headers']['cache-control'] ?? ''), 'no-store')
        && !$hasTuitionLeak,
    '1. GET /crad/fees returns 200, Cache-Control: no-store, and zero Tuition leak',
    $r1['error'] ?: ('HTTP ' . $r1['status'] . ', fees=' . count($fees))
);

// 2. GET /crad/students/{student}/fees
$r2 = $call('/crad/students/' . rawurlencode($student) . '/fees');
$assessments = (array) ($r2['body']['data']['assessments'] ?? []);
$clearanceInvariantOk = true;
$tuitionInStudent = false;
foreach ($assessments as $a) {
    $fc = strtoupper((string) ($a['fee_code'] ?? ''));
    if (str_starts_with($fc, 'TUI-')) {
        $tuitionInStudent = true;
    }
    $expectedCleared = (($a['remaining_balance'] ?? '') === '0.00')
        && in_array((string) ($a['payment_status'] ?? ''), ['Paid', 'Verified'], true);
    if (($a['crad_cleared'] ?? null) !== $expectedCleared) {
        $clearanceInvariantOk = false;
    }
}
$check(
    $r2['status'] === 200
        && ($r2['body']['ok'] ?? false) === true
        && ($r2['body']['data']['student_number'] ?? '') === $student
        && $clearanceInvariantOk
        && !$tuitionInStudent,
    "2. GET /crad/students/{$student}/fees enforces 3-part clearance gate and privacy boundary",
    $r2['error'] ?: ('HTTP ' . $r2['status'] . ', assessments=' . count($assessments))
);

// 3. GET /crad/payments/status?student_number={student}
$r3 = $call('/crad/payments/status?student_number=' . rawurlencode($student));
$txs = (array) ($r3['body']['data']['transactions'] ?? []);
$txFieldsOk = true;
foreach ($txs as $tx) {
    if (!array_key_exists('payment_date', $tx) || !array_key_exists('confirmation_number', $tx) || !array_key_exists('allow_crad_progress', $tx)) {
        $txFieldsOk = false;
    }
}
$check(
    $r3['status'] === 200 && ($r3['body']['ok'] ?? false) === true && $txFieldsOk,
    "3. GET /crad/payments/status?student_number={$student} returns 200 with payment_date & confirmation_number",
    $r3['error'] ?: ('HTTP ' . $r3['status'] . ', transactions=' . count($txs))
);

// 4. GET /crad/payments?limit=10
$r4 = $call('/crad/payments?limit=10');
$check(
    $r4['status'] === 200
        && ($r4['body']['ok'] ?? false) === true
        && (int) ($r4['body']['data']['recommended_next_poll_seconds'] ?? 0) === 300
        && array_key_exists('has_more', (array) ($r4['body']['data'] ?? []))
        && array_key_exists('next_cursor', (array) ($r4['body']['data'] ?? [])),
    '4. GET /crad/payments?limit=10 returns 200 with cursor metadata and recommended_next_poll_seconds=300',
    $r4['error'] ?: ('HTTP ' . $r4['status'])
);

// 5. Negative: Bad signature -> 401
$r5 = $call('/crad/fees', str_repeat('0', 64));
$check(
    $r5['status'] === 401 && ($r5['body']['error'] ?? '') === 'SERVICE_AUTH_FAILED',
    '5. [Security] Tampered HMAC signature rejected with 401 SERVICE_AUTH_FAILED',
    'HTTP ' . $r5['status'] . ' ' . (string) ($r5['body']['error'] ?? '')
);

// 6. Negative: X-Student-Ref on CRAD route -> 400 STUDENT_REF_NOT_ALLOWED
$r6 = $call('/crad/fees', null, $student);
$check(
    $r6['status'] === 400 && ($r6['body']['error'] ?? '') === 'STUDENT_REF_NOT_ALLOWED',
    '6. [Security] X-Student-Ref on CRAD route refused with 400 STUDENT_REF_NOT_ALLOWED',
    'HTTP ' . $r6['status'] . ' ' . (string) ($r6['body']['error'] ?? '')
);

// 7. Negative: Unknown student -> 404 STUDENT_NOT_FOUND
$r7 = $call('/crad/students/S999999999/fees');
$check(
    $r7['status'] === 404 && ($r7['body']['error'] ?? '') === 'STUDENT_NOT_FOUND',
    '7. [Negative] Unknown S999999999 returns 404 STUDENT_NOT_FOUND',
    'HTTP ' . $r7['status'] . ' ' . (string) ($r7['body']['error'] ?? '')
);

// 8. Negative: Empty /crad/payments/status -> 400 INVALID_QUERY
$r8 = $call('/crad/payments/status');
$check(
    $r8['status'] === 400 && ($r8['body']['error'] ?? '') === 'INVALID_QUERY',
    '8. [Negative] Empty /crad/payments/status query returns 400 INVALID_QUERY',
    'HTTP ' . $r8['status'] . ' ' . (string) ($r8['body']['error'] ?? '')
);

// 9. Negative: Malformed updated_since -> 422 INVALID_TIMESTAMP
$r9 = $call('/crad/payments?updated_since=not-a-timestamp');
$check(
    $r9['status'] === 422 && ($r9['body']['error'] ?? '') === 'INVALID_TIMESTAMP',
    '9. [Negative] Malformed updated_since returns 422 INVALID_TIMESTAMP',
    'HTTP ' . $r9['status'] . ' ' . (string) ($r9['body']['error'] ?? '')
);

echo "\n=== CRAD Live Verification Summary: {$pass} PASSED, {$fail} FAILED ===\n";
exit($fail === 0 ? 0 : 1);
