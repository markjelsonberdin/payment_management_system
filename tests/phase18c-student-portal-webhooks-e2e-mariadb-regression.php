<?php
declare(strict_types=1);

/**
 * Phase 18C (Batch 3) Live MariaDB 11.8.8 Regression Suite:
 * 1. Signed Student Portal Webhooks (`StudentPortalWebhookService`) 1:1 parity with `khnny/sms2-student-portal/webhook.php`
 * 2. Automatic New & Mid-Term Billing Notifications (`StudentBillingNotifier`) across all 3 channels:
 *    Portal Bell (`payment_notifications`), Signed Webhook (`payment.billing_posted`), and Email (`smsSendMail`)
 *    + Bulk threshold (>3 students, MAX_SYNC_BULK_STUDENTS) enqueuing into `service_event_outbox` drained by `OutboxDispatcher`
 *    + Sync channel short-circuit & Outbox retry-on-failure with deterministic event UUIDs
 * 3. `PaymentNotificationService` webhooks for `payment.verified`, `payment.concern_updated`, `payment.credit_updated`
 * 4. Cross-Portal Full Phase 1 E2E Smoke across `/api/v1/me/payments/*` (Term + Initial + Mid-Term + OR-03 + Verified + OR-04 + Concern)
 * 5. Static guardrails: zero `(float)`/`floatval()`, zero real secrets in `.env.example`/`api/v1/README.md`, required docs/config keys
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p18c_payment_test` & `p18c_core_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentPortalWebhookService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBillingNotifier.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/OutboxDispatcher.php';
require_once ROOT_PATH . '/modules/payment/includes/ManagedBillingNotificationDispatcher.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';

$pass = 0;
$fail = 0;
function p18cCheck(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// ============================================================================
// PART 1: Static Guardrails (Zero Float, Docs, Env Template, No Real Secrets)
// ============================================================================
$stripComments = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

foreach ([
    'modules/payment/includes/StudentPortalWebhookService.php',
    'modules/payment/includes/StudentBillingNotifier.php',
    'modules/payment/includes/PaymentNotificationService.php',
    'modules/payment/includes/outbox/OutboxDispatcher.php',
    'modules/payment/includes/ManagedBillingNotificationDispatcher.php',
    'modules/payment/api/accounting/published-schedule-billing.php',
    'modules/payment/api/accounting/ready-to-bill.php',
] as $rel) {
    $code = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    p18cCheck(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code),
        "Static Zero-Float: {$rel} has zero (float)/floatval()"
    );
}

$envExample = (string) file_get_contents(ROOT_PATH . '/modules/payment/.env.example');
p18cCheck(
    str_contains($envExample, 'PAYMENT_SCHOOL_SALES_VOID_ENABLED=false')
        && str_contains($envExample, 'PAYMENT_SERVICE_KEYS=')
        && str_contains($envExample, 'STUDENT_PORTAL_URL=')
        && str_contains($envExample, 'STUDENT_PORTAL_WEBHOOK_URL=')
        && str_contains($envExample, 'STUDENT_PORTAL_WEBHOOK_SECRET='),
    'Static Env Template: modules/payment/.env.example documents all Phase 1 student-portal & webhook keys'
);
p18cCheck(
    !preg_match('/(?:sk_live_|pk_live_|whsk_)[A-Za-z0-9]{16,}/', $envExample),
    'Static Secret Hygiene: modules/payment/.env.example contains zero real PayMongo live keys'
);

$apiReadme = (string) file_get_contents(ROOT_PATH . '/api/v1/README.md');
p18cCheck(
    str_contains($apiReadme, '/api/v1/me/payments/summary')
        && str_contains($apiReadme, '/api/v1/me/payments/soa/{billingId}')
        && str_contains($apiReadme, '/api/v1/me/payments/history')
        && str_contains($apiReadme, '/api/v1/me/payments/receipt/{type}/{id}')
        && str_contains($apiReadme, '/api/v1/me/payments/checkout')
        && str_contains($apiReadme, '/api/v1/me/payments/checkout/{ref}/status')
        && str_contains($apiReadme, '/api/v1/me/payments/checkout/{ref}/cancel')
        && str_contains($apiReadme, '/api/v1/me/payments/concerns')
        && str_contains($apiReadme, '/api/v1/me/payments/concerns/{concernId}')
        && str_contains($apiReadme, '/api/v1/me/payments/concerns/{concernId}/reply')
        && str_contains($apiReadme, 'image/jpeg')
        && str_contains($apiReadme, 'image/png')
        && str_contains($apiReadme, 'image/webp')
        && str_contains($apiReadme, 'idempotent_replay')
        && str_contains($apiReadme, 'X-SMS2-Timestamp')
        && str_contains($apiReadme, 'X-SMS2-Signature')
        && str_contains($apiReadme, 'payment.billing_posted')
        && str_contains($apiReadme, 'SMS2_SMTP_HOST')
        && str_contains($apiReadme, 'hash_equals('),
    'Static API Docs: api/v1/README.md documents all 11 /me/payments/* routes, image-only 5 MB receipts, idempotent_replay note, SMTP config & hash_equals webhook snippet'
);

p18cCheck(
    str_contains($apiReadme, 'PMS-HMAC-v1\nMETHOD\nPATH_WITH_QUERY\nTIMESTAMP\nSHA256(RAW_BODY)\nIDEMPOTENCY_KEY\nSTUDENT_REF')
        && str_contains($apiReadme, 'v1=')
        && !str_contains($apiReadme, 'CORRELATION_ID\nIDEMPOTENCY_KEY')
        && str_contains($apiReadme, "hash_hmac('sha256'"),
    'Static API Docs (Critical #1): api/v1/README.md documents exact 7-line PMS-HMAC-v1 canonical string, v1= prefix & PHP signing snippet'
);

$readyApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/ready-to-bill.php');
p18cCheck(
    str_contains($readyApiSrc, "(\$act === 'process' || (\$act === 'approve' && !empty(\$input['auto_post'])))")
        && !str_contains($readyApiSrc, "}elseif(\$act==='process'")
        && str_contains($readyApiSrc, 'StudentBillingNotifier::notifyReadyBillingRun('),
    'Static Ready-to-Bill Hook: ready-to-bill.php triggers StudentBillingNotifier independently for both process AND approve + auto_post=true'
);
p18cCheck(
    !preg_match('/(?:sk_live_|pk_live_|whsk_)[A-Za-z0-9]{16,}/', $apiReadme),
    'Static Secret Hygiene: api/v1/README.md contains zero real secrets'
);

// ============================================================================
// PART 2: Webhook 1:1 Signature & Contract Parity (Offline Deterministic)
// ============================================================================
$capturedWebhooks = [];
$fixedNow = 1797762000;
$webhookSecret = 'phase18c-test-webhook-secret-32chars!!';
$webhookUrl = 'https://student.bestlinksms2portal.com/webhook.php';

$mockTransport = static function (string $url, array $headers, string $body) use (&$capturedWebhooks): array {
    $capturedWebhooks[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
    return ['status' => 200, 'body' => '{"ok":true}', 'error' => null];
};

$webhookSvc = new StudentPortalWebhookService(
    $webhookUrl,
    $webhookSecret,
    $mockTransport,
    static fn(): int => $fixedNow
);

$whRes = $webhookSvc->sendEvent(
    'payment.billing_posted',
    ['S202600001'],
    'New billing assessment posted for 2026-2027 1st.',
    ['billing_id' => 42, 'added_amount' => '3500.00']
);

$sent = $capturedWebhooks[0] ?? null;
$sentHeadersMap = [];
if (is_array($sent)) {
    foreach ($sent['headers'] as $hLine) {
        $parts = explode(':', $hLine, 2);
        if (count($parts) === 2) {
            $sentHeadersMap[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
    }
}
$sentBody = (string) ($sent['body'] ?? '');
$sentJson = json_decode($sentBody, true);
$expectedSig = 'sha256=' . hash_hmac('sha256', $fixedNow . '.' . $sentBody, $webhookSecret);

p18cCheck(
    ($whRes['sent'] ?? false) === true
        && ($whRes['skipped'] ?? true) === false
        && ($whRes['http_status'] ?? 0) === 200
        && ($sent['url'] ?? '') === $webhookUrl
        && ($sentHeadersMap['x-sms2-timestamp'] ?? '') === (string) $fixedNow
        && ($sentHeadersMap['x-sms2-signature'] ?? '') === $expectedSig
        && str_starts_with($sentHeadersMap['content-type'] ?? '', 'application/json'),
    'Webhook 1:1 Parity: sends exact X-SMS2-Timestamp, X-SMS2-Signature (sha256=HMAC(ts.body, secret)) & Content-Type'
);

p18cCheck(
    is_array($sentJson)
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) ($sentJson['id'] ?? '')) === 1
        && ($sentJson['type'] ?? '') === 'payment.billing_posted'
        && ($sentJson['subjects']['student_ids'] ?? null) === ['S202600001']
        && ($sentJson['data']['message'] ?? '') === 'New billing assessment posted for 2026-2027 1st.'
        && ($sentJson['data']['billing_id'] ?? 0) === 42,
    'Webhook Payload Parity: matches khnny/sms2-student-portal/webhook.php schema (UUID v4 id, type, subjects.student_ids, data.message)'
);

p18cCheck(
    StudentPortalWebhookService::verifySignature((string) $fixedNow, $sentBody, $expectedSig, $webhookSecret, $fixedNow) === true
        && StudentPortalWebhookService::verifySignature((string) $fixedNow, $sentBody . ' ', $expectedSig, $webhookSecret, $fixedNow) === false
        && StudentPortalWebhookService::verifySignature((string) ($fixedNow - 400), $sentBody, $expectedSig, $webhookSecret, $fixedNow, 300) === false,
    'Webhook verifySignature(): accepts valid signature and rejects tampered body & stale timestamp (>300s)'
);

// Unconfigured webhook cleanly skips with zero transport calls
$skipCalls = 0;
$unconfiguredWh = new StudentPortalWebhookService('', '', static function () use (&$skipCalls): array {
    $skipCalls++;
    return ['status' => 200, 'body' => '', 'error' => null];
});
$skipRes = $unconfiguredWh->sendEvent('payment.verified', ['S202600001'], 'Test skip');
p18cCheck(
    ($skipRes['sent'] ?? true) === false
        && ($skipRes['skipped'] ?? false) === true
        && ($skipRes['reason'] ?? '') === 'not_configured'
        && $skipCalls === 0,
    'Webhook Offline-Safe: unconfigured URL/secret cleanly no-ops with zero transport calls'
);

// Non-http/https URLs AND plaintext http:// on non-localhost hosts must be rejected by StudentPortalWebhookService::isConfigured()
$badSchemeUrls = [
    'javascript:alert(1)',
    'ftp://student.example/webhook.php',
    'file:///etc/passwd',
    'data:text/plain,hello',
    'http://student.bestlinksms2portal.com/webhook.php',
    'http://localhost.evil.example/webhook.php',
];
$allBadSchemesRejected = true;
foreach ($badSchemeUrls as $badUrl) {
    $badWh = new StudentPortalWebhookService($badUrl, $webhookSecret, static function () use (&$skipCalls): array {
        $skipCalls++;
        return ['status' => 200, 'body' => '', 'error' => null];
    });
    if ($badWh->isConfigured() !== false) {
        $allBadSchemesRejected = false;
    }
    $badRes = $badWh->sendEvent('payment.verified', ['S202600001'], 'Bad scheme test');
    if (($badRes['skipped'] ?? false) !== true || ($badRes['attempted'] ?? true) !== false || ($badRes['reason'] ?? '') !== 'not_configured') {
        $allBadSchemesRejected = false;
    }
}
$allowedLocalHttp = [
    'http://localhost:8080/webhook.php',
    'http://127.0.0.1:8080/webhook.php',
    'http://[::1]:8080/webhook.php',
    'https://student.bestlinksms2portal.com/webhook.php',
];
$allAllowedUrlsAccepted = true;
foreach ($allowedLocalHttp as $okUrl) {
    $okWh = new StudentPortalWebhookService($okUrl, $webhookSecret, $mockTransport);
    if ($okWh->isConfigured() !== true) {
        $allAllowedUrlsAccepted = false;
    }
}
p18cCheck(
    $allBadSchemesRejected && $allAllowedUrlsAccepted && $skipCalls === 0,
    'Webhook URL Policy (Important #7): rejects non-HTTPS remote URLs & unsafe schemes, allows HTTPS and localhost/127.0.0.1/[::1] HTTP'
);

// Deterministic UUID helper & custom eventId propagation on sendEvent()/emit()
$detUuid1 = StudentPortalWebhookService::deterministicUuid('p18c-seed-1');
$detUuid2 = StudentPortalWebhookService::deterministicUuid('p18c-seed-1');
$detUuid3 = StudentPortalWebhookService::deterministicUuid('p18c-seed-2');
$capturedWebhooks = [];
$emitRes = $webhookSvc->emit('payment.verified', ['S202600001'], 'Deterministic ID check', ['payment_id' => 77], $detUuid1);
$emittedJson = isset($capturedWebhooks[0]) ? json_decode($capturedWebhooks[0]['body'], true) : null;
p18cCheck(
    $detUuid1 === $detUuid2
        && $detUuid1 !== $detUuid3
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $detUuid1) === 1
        && ($emitRes['sent'] ?? false) === true
        && ($emitRes['attempted'] ?? false) === true
        && ($emitRes['event_id'] ?? '') === $detUuid1
        && ($emittedJson['id'] ?? '') === $detUuid1,
    'Webhook Deterministic Event ID (Important #3): deterministicUuid() & emit() preserve exact deterministic UUID across retries'
);

// Failing transport (HTTP 500 AND thrown exception) is strictly non-fatal
$fail500Wh = new StudentPortalWebhookService($webhookUrl, $webhookSecret, static fn(): array => ['status' => 500, 'body' => 'err', 'error' => 'HTTP 500']);
$fail500Res = $fail500Wh->sendEvent('payment.verified', ['S202600001'], 'Fail 500 test');
$throwWh = new StudentPortalWebhookService($webhookUrl, $webhookSecret, static function (): array {
    throw new RuntimeException('Simulated TCP reset');
});
$throwRes = $throwWh->sendEvent('payment.verified', ['S202600001'], 'Throw test');
p18cCheck(
    ($fail500Res['sent'] ?? true) === false && ($fail500Res['http_status'] ?? 0) === 500
        && ($throwRes['sent'] ?? true) === false && ($throwRes['skipped'] ?? true) === false,
    'Webhook Non-Fatal: HTTP 500 and transport exceptions never throw into callers'
);

// ============================================================================
// PART 3: Live MariaDB 11.8.8 Setup (`p18c_payment_test` & `p18c_core_test`)
// ============================================================================
$srv = academicTestServer();
$payDb = 'p18c_payment_test';
$coreDb = 'p18c_core_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg((string) $srv['port']),
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

$origPortalUrl = getenv('STUDENT_PORTAL_URL');

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    $rootPdo->exec("CREATE DATABASE `{$coreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);
    $corePdo->exec(
        "CREATE TABLE users (
            id INT PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            full_name VARCHAR(190) NOT NULL,
            role_key VARCHAR(64) NOT NULL DEFAULT 'student',
            status VARCHAR(32) NOT NULL DEFAULT 'active'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    putenv('PAYMENT_DB_HOST=' . $srv['host']);
    putenv('PAYMENT_DB_PORT=' . (string) $srv['port']);
    putenv('PAYMENT_DB_DATABASE=' . $payDb);
    putenv('PAYMENT_DB_USER=' . $srv['user']);
    putenv('PAYMENT_DB_PASS=' . $srv['pass']);
    putenv('PAYMONGO_SK_TEST=sk_test_phase18c_synthetic_00001');
    putenv('PAYMONGO_PK_TEST=pk_test_phase18c_synthetic_00001');
    putenv('STUDENT_PORTAL_URL=https://student.bestlinksms2portal.com');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $idRow = $pdo->query('SELECT DATABASE() AS db, VERSION() AS ver')->fetch(PDO::FETCH_ASSOC);
    echo "Phase 18C MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']}\n";

    // Seed gateway settings & fee categories
    $upsertSetting = $pdo->prepare(
        "INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    foreach ([
        'gateway_mode' => 'test',
        'test_channel_qrph' => '1',
        'test_channel_gcash' => '1',
        'fee_policy' => 'pass_to_student',
    ] as $k => $v) {
        $upsertSetting->execute([$k, $v]);
    }
    $pdo->exec(
        "INSERT INTO fee_policy_config (setting_key, setting_value) VALUES ('fee_policy', 'pass_to_student')
         ON DUPLICATE KEY UPDATE setting_value = 'pass_to_student'"
    );
    $pdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Miscellaneous', 2, 'Active')");
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Registration & Misc Fee', 2500.00, 1, 'Active')");
    $miscFeeId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Mid-Term Lab Kit Fee', 750.00, 1, 'Active')");
    $midTermFeeId = (int) $pdo->lastInsertId();

    // Seed Open Academic Term 2026-2027 1st
    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
                VALUES ({$ayId}, '1st', '1st Sem 2026-2027', '2026-08-10', '2026-12-20', 'OPEN', '2026-08-10 08:00:00', 1, 1)");
    $termId = (int) $pdo->lastInsertId();

    // Seed primary student in Payment DB & Core DB
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (983001, 'S202600001', 'Clara Bautista', 'BSCS', '3', 'Enrolled')");
    $studentId = (int) $pdo->lastInsertId();
    $corePdo->exec("INSERT INTO users (id, email, full_name, role_key, status) VALUES (983001, 'clara.bautista@student.bestlink.edu.ph', 'Clara Bautista', 'student', 'active')");

    // Seed initial billing (₱2,500.00)
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentId}, {$termId}, '2026-2027', '1st', 'Enrollment', 2500.00, 0.00, 2500.00, 'Unpaid')");
    $billingId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$billingId}, {$miscFeeId}, 'Registration & Misc Fee', 'Enrollment', 2500.00, 0.00, 2500.00, 'Unpaid')");
    $initialItemId = (int) $pdo->lastInsertId();

    // Capture webhooks & emails deterministically
    $capturedWebhooks = [];
    $capturedEmails = [];
    $mailSender = static function (string $to, string $subject, string $html, string $text) use (&$capturedEmails): array {
        $capturedEmails[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text];
        return ['ok' => true, 'error' => ''];
    };

    $billingNotifier = new StudentBillingNotifier($pdo, $webhookSvc, $corePdo, $mailSender);

    // ========================================================================
    // SCENARIO A: Initial Enrollment Billing -> Bell + Webhook + Email
    // ========================================================================
    $initNotify = $billingNotifier->notifyStudentBilling(
        $studentId,
        $billingId,
        '2026-2027 1st',
        '2500.00',
        ['Registration & Misc Fee'],
        false
    );
    $bellRows1 = $pdo->query("SELECT event_key, title, body, target_url FROM payment_notifications WHERE recipient_user_id = 983001 ORDER BY notification_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $wh1 = isset($capturedWebhooks[0]) ? json_decode($capturedWebhooks[0]['body'], true) : null;
    $em1 = $capturedEmails[0] ?? null;

    p18cCheck(
        ($initNotify['bell_inserted'] ?? false) === true
            && count($bellRows1) === 1
            && ($bellRows1[0]['title'] ?? '') === 'New Billing Assessment'
            && str_contains((string) ($bellRows1[0]['body'] ?? ''), '₱2,500.00')
            && ($bellRows1[0]['target_url'] ?? '') === '/modules/student-portal/pages/statement-of-account.php',
        'Initial Billing Bell: inserts payment_notifications row (New Billing Assessment, ₱2,500.00)'
    );
    p18cCheck(
        is_array($wh1)
            && ($wh1['type'] ?? '') === 'payment.billing_posted'
            && ($wh1['subjects']['student_ids'] ?? null) === ['S202600001']
            && ($wh1['data']['is_mid_term'] ?? true) === false
            && ($wh1['data']['added_amount'] ?? '') === '2500.00'
            && ($wh1['data']['remaining_balance'] ?? '') === '2500.00',
        'Initial Billing Webhook: dispatches payment.billing_posted with exact centavo metadata & is_mid_term=false'
    );
    p18cCheck(
        is_array($em1)
            && ($em1['to'] ?? '') === 'clara.bautista@student.bestlink.edu.ph'
            && str_contains((string) ($em1['html'] ?? ''), '₱2,500.00')
            && str_contains((string) ($em1['html'] ?? ''), 'https://student.bestlinksms2portal.com/payment/index.php')
            && str_contains((string) ($em1['text'] ?? ''), 'Registration & Misc Fee'),
        'Initial Billing Email: sends HTML+text email to Core users.email with ₱2,500.00 and STUDENT_PORTAL_URL/payment/index.php link'
    );

    // Idempotent replay of the exact same initial billing must NOT re-send bell, webhook, or email
    $replayNotify = $billingNotifier->notifyStudentBilling(
        $studentId,
        $billingId,
        '2026-2027 1st',
        '2500.00',
        ['Registration & Misc Fee'],
        false
    );
    p18cCheck(
        ($replayNotify['bell_inserted'] ?? true) === false
            && ($replayNotify['webhook']['reason'] ?? '') === 'already_notified'
            && ($replayNotify['email']['reason'] ?? '') === 'already_notified'
            && count($capturedWebhooks) === 1
            && count($capturedEmails) === 1,
        'Initial Billing Idempotency: duplicate replay skips duplicate bell, webhook & email'
    );

    // ========================================================================
    // SCENARIO B: Mid-Term Fee Append -> Distinct Bell + Webhook + Email
    // ========================================================================
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$billingId}, {$midTermFeeId}, 'Mid-Term Lab Kit Fee', 'Mid-term', 750.00, 0.00, 750.00, 'Unpaid')");
    $midTermItemId = (int) $pdo->lastInsertId();
    $pdo->exec("UPDATE billing SET total_amount = 3250.00, remaining_balance = 3250.00 WHERE billing_id = {$billingId}");

    $midNotify = $billingNotifier->notifyStudentBilling(
        $studentId,
        $billingId,
        '2026-2027 1st',
        '750.00',
        ['Mid-Term Lab Kit Fee'],
        true
    );
    $bellRows2 = $pdo->query("SELECT event_key, title, body FROM payment_notifications WHERE recipient_user_id = 983001 ORDER BY notification_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $wh2 = isset($capturedWebhooks[1]) ? json_decode($capturedWebhooks[1]['body'], true) : null;
    $em2 = $capturedEmails[1] ?? null;

    p18cCheck(
        ($midNotify['bell_inserted'] ?? false) === true
            && count($bellRows2) === 2
            && ($bellRows2[0]['event_key'] ?? '') !== ($bellRows2[1]['event_key'] ?? '')
            && ($bellRows2[1]['title'] ?? '') === 'New Mid-Term Fee Added'
            && str_contains((string) ($bellRows2[1]['body'] ?? ''), 'Mid-Term Lab Kit Fee')
            && str_contains((string) ($bellRows2[1]['body'] ?? ''), '₱750.00')
            && str_contains((string) ($bellRows2[1]['body'] ?? ''), '₱3,250.00'),
        'Mid-Term Fee Bell: creates distinct second payment_notifications row (New Mid-Term Fee Added, ₱750.00 added, ₱3,250.00 balance)'
    );
    p18cCheck(
        is_array($wh2)
            && ($wh2['type'] ?? '') === 'payment.billing_posted'
            && ($wh2['data']['is_mid_term'] ?? false) === true
            && ($wh2['data']['added_amount'] ?? '') === '750.00'
            && ($wh2['data']['remaining_balance'] ?? '') === '3250.00',
        'Mid-Term Fee Webhook: dispatches payment.billing_posted with is_mid_term=true & updated authoritative remaining_balance=3250.00'
    );
    p18cCheck(
        is_array($em2)
            && str_contains((string) ($em2['html'] ?? ''), 'Mid-Term Lab Kit Fee')
            && str_contains((string) ($em2['html'] ?? ''), '₱750.00')
            && str_contains((string) ($em2['html'] ?? ''), '₱3,250.00'),
        'Mid-Term Fee Email: includes newly added mid-term fee and updated ₱3,250.00 balance'
    );

    // ========================================================================
    // SCENARIO C: Bulk Threshold (MAX_SYNC_BULK_STUDENTS = 3) + Sync Short-Circuit + Outbox Async Drain
    // ========================================================================
    p18cCheck(
        StudentBillingNotifier::MAX_SYNC_BULK_STUDENTS === 3,
        'Bulk Threshold Constant (Important #4): StudentBillingNotifier::MAX_SYNC_BULK_STUDENTS === 3'
    );

    $bulkEntries = [];
    for ($i = 1; $i <= 5; $i++) {
        $uid = 984000 + $i;
        $snum = sprintf('S20269%04d', $i);
        $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, 'BSIT', '1', 'Enrolled')")
            ->execute([$uid, $snum, "Bulk Student {$i}"]);
        $bSid = (int) $pdo->lastInsertId();
        $corePdo->prepare("INSERT INTO users (id, email, full_name, role_key, status) VALUES (?, ?, ?, 'student', 'active')")
            ->execute([$uid, "bulk{$i}@student.bestlink.edu.ph", "Bulk Student {$i}"]);
        $pdo->prepare("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                       VALUES (?, ?, '2026-2027', '1st', 'Enrollment', 1000.00, 0.00, 1000.00, 'Unpaid')")
            ->execute([$bSid, $termId]);
        $bBid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                       VALUES (?, ?, 'Registration & Misc Fee', 'Enrollment', 1000.00, 0.00, 1000.00, 'Unpaid')")
            ->execute([$bBid, $miscFeeId]);

        $bulkEntries[] = [
            'student_id' => $bSid,
            'student_number' => $snum,
            'billing_id' => $bBid,
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'added_amount' => '1000.00',
            'remaining_balance' => '1000.00',
            'fee_names' => ['Registration & Misc Fee'],
            'is_mid_term' => false,
        ];
    }

    // C1. Default limit (3) spills over 5 students cleanly to async_outbox
    $whBeforeBulk = count($capturedWebhooks);
    $emBeforeBulk = count($capturedEmails);
    $bulkRes = $billingNotifier->notifyBulkBilledStudents($bulkEntries, 701, '2026-2027 1st');
    $bulkBellCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id BETWEEN 984001 AND 984005")->fetchColumn();
    $outboxPendingCount = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'billing.notification_requested' AND status = 'Pending'")->fetchColumn();

    p18cCheck(
        ($bulkRes['mode'] ?? '') === 'async_outbox'
            && $bulkBellCount === 5
            && $outboxPendingCount === 5
            && count($capturedWebhooks) === $whBeforeBulk
            && count($capturedEmails) === $emBeforeBulk,
        'Bulk Threshold (>3): writes 5 immediate bells, enqueues 5 service_event_outbox rows & defers webhook/email synchronously'
    );

    // Drain all 5 queued events via OutboxDispatcher with healthy webhook & notifier -> all 5 delivered!
    $manilaNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $outboxDispatcher = new OutboxDispatcher($pdo, $webhookSvc, $billingNotifier);
    $drainRes = $outboxDispatcher->dispatchOnce('p18c-worker-1', 50, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+10 seconds')->format('Y-m-d H:i:s'));
    $outboxDeliveredCount = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'billing.notification_requested' AND status = 'Delivered'")->fetchColumn();
    p18cCheck(
        ($drainRes['processed'] ?? 0) === 5
            && ($drainRes['delivered'] ?? 0) === 5
            && ($drainRes['failed'] ?? -1) === 0
            && $outboxDeliveredCount === 5
            && (count($capturedWebhooks) - $whBeforeBulk) === 5
            && (count($capturedEmails) - $emBeforeBulk) === 5,
        'OutboxDispatcher Drain: delivers all 5 queued payment.billing_posted webhooks & emails asynchronously'
    );

    // C2. OutboxDispatcher retry-on-failure (Important #3): failed webhook marks Failed (not Delivered), retry succeeds with SAME deterministic event_uuid!
    $flakyAttempts = 0;
    $flakyWebhookIds = [];
    $flakyWhSvc = new StudentPortalWebhookService(
        $webhookUrl,
        $webhookSecret,
        static function (string $url, array $headers, string $body) use (&$flakyAttempts, &$flakyWebhookIds): array {
            $flakyAttempts++;
            $decoded = json_decode($body, true);
            $flakyWebhookIds[] = (string) ($decoded['id'] ?? '');
            if ($flakyAttempts === 1) {
                return ['status' => 503, 'body' => 'Service Unavailable', 'error' => 'Simulated 503'];
            }
            return ['status' => 200, 'body' => '{"ok":true}', 'error' => null];
        },
        static fn(): int => $fixedNow
    );
    $flakyNotifier = new StudentBillingNotifier($pdo, $flakyWhSvc, $corePdo, $mailSender);
    $flakyDispatcher = new OutboxDispatcher($pdo, $flakyWhSvc, $flakyNotifier);
    $flakyPub = (new ServiceEventOutbox($pdo))->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'p18c-flaky-outbox-1',
        'billing',
        (string) $billingId,
        [
            'student_id' => $studentId,
            'student_number' => 'S202600001',
            'billing_id' => $billingId,
            'term_label' => '2026-2027 1st',
            'added_amount' => '150.00',
            'remaining_balance' => '3250.00',
            'event_key' => 'p18c-flaky-outbox-1',
        ]
    );
    $flakyEventId = (int) $flakyPub['event_id'];
    $flakyEventUuid = (string) $flakyPub['event_uuid'];

    $failDrain = $flakyDispatcher->dispatchOnce('p18c-worker-flaky', 5, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+30 seconds')->format('Y-m-d H:i:s'));
    $statusAfterFail = (string) $pdo->query("SELECT status FROM service_event_outbox WHERE event_id = {$flakyEventId}")->fetchColumn();
    // Advance clock past 30s backoff so the failed event is claimed again
    $retryDrain = $flakyDispatcher->dispatchOnce('p18c-worker-flaky', 5, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+180 seconds')->format('Y-m-d H:i:s'));
    $statusAfterRetry = (string) $pdo->query("SELECT status FROM service_event_outbox WHERE event_id = {$flakyEventId}")->fetchColumn();
    p18cCheck(
        ($failDrain['failed'] ?? 0) === 1
            && ($failDrain['delivered'] ?? -1) === 0
            && $statusAfterFail === 'Failed'
            && ($retryDrain['delivered'] ?? 0) === 1
            && $statusAfterRetry === 'Delivered'
            && count($flakyWebhookIds) === 2
            && $flakyWebhookIds[0] === $flakyEventUuid
            && $flakyWebhookIds[1] === $flakyEventUuid,
        'OutboxDispatcher Retry + Deterministic ID (Important #3): failed webhook marks Failed, retry succeeds with IDENTICAL event_uuid'
    );

    // C2b. When webhook & email are both unconfigured (attempted === false), OutboxDispatcher marks Delivered cleanly
    $noopWhSvc = new StudentPortalWebhookService('', '');
    $noopBillingNotifier = new StudentBillingNotifier($pdo, $noopWhSvc, null, null);
    $noopOutboxDisp = new OutboxDispatcher($pdo, $noopWhSvc, $noopBillingNotifier);
    $noopPub = (new ServiceEventOutbox($pdo))->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'p18c-noop-outbox-1',
        'billing',
        (string) $billingId,
        [
            'student_id' => $studentId,
            'student_number' => 'S202600001',
            'billing_id' => $billingId,
            'term_label' => '2026-2027 1st',
            'added_amount' => '100.00',
            'remaining_balance' => '3250.00',
            'event_key' => 'p18c-noop-outbox-1',
        ]
    );
    $noopDrain = $noopOutboxDisp->dispatchOnce('p18c-worker-noop', 5, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+240 seconds')->format('Y-m-d H:i:s'));
    $noopStatus = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . (int) $noopPub['event_id'])->fetchColumn();
    p18cCheck(
        ($noopDrain['delivered'] ?? 0) === 1 && ($noopDrain['failed'] ?? -1) === 0 && $noopStatus === 'Delivered',
        'OutboxDispatcher Skipped Channels (Important #3): unconfigured webhook & email (attempted=false) mark Delivered cleanly'
    );

    // C3. Sync run (<=3 students) short-circuits failing webhook & email channels after first failure while still writing all 3 Bell rows!
    $scWhCalls = 0;
    $scEmCalls = 0;
    $scFailWh = new StudentPortalWebhookService(
        $webhookUrl,
        $webhookSecret,
        static function () use (&$scWhCalls): array {
            $scWhCalls++;
            return ['status' => 502, 'body' => 'Bad Gateway', 'error' => 'Connection timed out'];
        },
        static fn(): int => $fixedNow
    );
    $scFailMail = static function () use (&$scEmCalls): array {
        $scEmCalls++;
        return ['ok' => false, 'error' => 'SMTP connection timed out'];
    };
    $scNotifier = new StudentBillingNotifier($pdo, $scFailWh, $corePdo, $scFailMail);
    $scEntries = array_slice($bulkEntries, 0, 3);
    $scRes = $scNotifier->notifyBulkBilledStudents($scEntries, 709, '2026-2027 1st');
    $scBellCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE event_key LIKE 'ready-run:709:student:%'")->fetchColumn();
    p18cCheck(
        ($scRes['mode'] ?? '') === 'sync'
            && ($scRes['bell_written'] ?? 0) === 3
            && ($scRes['outbox_enqueued'] ?? 0) === 3
            && $scBellCount === 3
            && $scWhCalls === 1
            && $scEmCalls === 1,
        'Sync Channel Short-Circuit (Important #4 + HIGH-01): 3-student sync run writes all 3 Bell rows, short-circuits failing webhook/email (1 call each) & enqueues 3 durable retry outbox rows'
    );
    // Clean up Run 709 synthetic retry outbox rows so subsequent Scenario D2 isolates unlinked user_id=0
    $pdo->exec("DELETE FROM service_event_outbox WHERE idempotency_key LIKE 'ready-run:709:student:%'");

    // ========================================================================
    // SCENARIO D: PaymentNotificationService Webhooks (verified, concern_updated, credit_updated)
    // ========================================================================
    $capturedWebhooks = [];
    $notifSvc = new PaymentNotificationService($pdo, $webhookSvc);

    $notifSvc->notifyVerifiedPayment($studentId, 9001, '1200.00', 'QRPh', 'PAY-P18C-9001');
    $notifSvc->notifyStudentConcernUpdate($studentId, 501, 'Waiting for Student', 'Please upload a clearer HelloMoney receipt.');
    $notifSvc->notifyStudentCreditUpdate($studentId, 'CREDIT_APPLICATION', '300.00', 'PHP 300.00 Student Credit was applied to your billing.');

    $typesFired = array_map(static function (array $cap): string {
        $j = json_decode($cap['body'], true);
        return (string) ($j['type'] ?? '');
    }, $capturedWebhooks);

    $concernBellCnt = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = 983001 AND event_key LIKE 'concern-update:501:%'")->fetchColumn();
    $creditBellCnt = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = 983001 AND event_key LIKE 'credit-update:{$studentId}:credit-application:%'")->fetchColumn();

    p18cCheck(
        $typesFired === ['payment.verified', 'payment.concern_updated', 'payment.credit_updated']
            && $concernBellCnt === 1
            && $creditBellCnt === 1,
        'PaymentNotificationService Webhooks: fires payment.verified, payment.concern_updated & payment.credit_updated + writes bells'
    );

    // Replay of notifyVerifiedPayment(), notifyStudentConcernUpdate(), and notifyStudentCreditUpdate() for linked student must NOT send duplicate webhooks
    $whCountBeforeDupPay = count($capturedWebhooks);
    $notifSvc->notifyVerifiedPayment($studentId, 9001, '1200.00', 'QRPh', 'PAY-P18C-9001');
    $notifSvc->notifyStudentConcernUpdate($studentId, 501, 'Waiting for Student', 'Please upload a clearer HelloMoney receipt.');
    $notifSvc->notifyStudentCreditUpdate($studentId, 'CREDIT_APPLICATION', '300.00', 'PHP 300.00 Student Credit was applied to your billing.');
    p18cCheck(
        count($capturedWebhooks) === $whCountBeforeDupPay,
        'PaymentNotificationService Idempotency (Important #5): duplicate verified/concern/credit replays skip duplicate webhooks when Bell rowCount()===0'
    );

    // ========================================================================
    // SCENARIO D2: Fix Round 1 — Unlinked user_id=0, Ready-to-Bill Auto-Post, & SMTP Lazy-Load
    // ========================================================================
    // 1. Student with user_id = 0 (unlinked) and valid student_number
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (0, 'S2026UNLINKED', 'Unlinked Student', 'BSCS', '1', 'Enrolled')");
    $unlinkedSid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$unlinkedSid}, {$termId}, '2026-2027', '1st', 'Enrollment', 1500.00, 0.00, 1500.00, 'Unpaid')");
    $unlinkedBid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$unlinkedBid}, {$miscFeeId}, 'Registration & Misc Fee', 'Enrollment', 1500.00, 0.00, 1500.00, 'Unpaid')");

    // 1a. OutboxDispatcher with user_id = 0 skips Bell cleanly & delivers payment.billing_posted webhook (never dead-letters!)
    $capturedWebhooks = [];
    $outboxSvc = new ServiceEventOutbox($pdo);
    $unlinkedPub = $outboxSvc->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        "ready-run:702:student:{$unlinkedSid}",
        'billing',
        (string) $unlinkedBid,
        [
            'student_id' => $unlinkedSid,
            'student_number' => 'S2026UNLINKED',
            'billing_id' => $unlinkedBid,
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'term_label' => '2026-2027 1st',
            'added_amount' => '1500.00',
            'remaining_balance' => '1500.00',
            'fee_names' => ['Registration & Misc Fee'],
            'is_mid_term' => false,
            'event_key' => "ready-run:702:student:{$unlinkedSid}",
        ]
    );
    $unlinkedDrain = $outboxDispatcher->dispatchOnce('p18c-worker-unlinked', 10, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION);
    $unlinkedEvStatus = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . (int) $unlinkedPub['event_id'])->fetchColumn();
    $unlinkedWh = isset($capturedWebhooks[0]) ? json_decode($capturedWebhooks[0]['body'], true) : null;
    p18cCheck(
        ($unlinkedDrain['delivered'] ?? 0) === 1
            && ($unlinkedDrain['failed'] ?? -1) === 0
            && ($unlinkedDrain['dead_lettered'] ?? -1) === 0
            && $unlinkedEvStatus === 'Delivered'
            && is_array($unlinkedWh)
            && ($unlinkedWh['type'] ?? '') === 'payment.billing_posted'
            && ($unlinkedWh['subjects']['student_ids'] ?? null) === ['S2026UNLINKED'],
        'Unlinked user_id=0 Outbox: OutboxDispatcher skips Bell gracefully, delivers payment.billing_posted webhook & never dead-letters'
    );

    // 1b. PaymentNotificationService with user_id = 0 skips Bell & emits deterministic webhook IDs across replays (Important #5)
    $capturedWebhooks = [];
    $notifSvc->notifyVerifiedPayment($unlinkedSid, 9002, '1500.00', 'QRPh', 'PAY-P18C-UNLINKED-9002');
    $notifSvc->notifyVerifiedPayment($unlinkedSid, 9002, '1500.00', 'QRPh', 'PAY-P18C-UNLINKED-9002');
    $notifSvc->notifyStudentConcernUpdate($unlinkedSid, 502, 'Resolved', 'Resolved unlinked concern.');
    $notifSvc->notifyStudentConcernUpdate($unlinkedSid, 502, 'Resolved', 'Resolved unlinked concern.');
    $notifSvc->notifyStudentCreditUpdate($unlinkedSid, 'CREDIT_REFUND', '200.00', 'Refunded PHP 200.00.', 88);
    $notifSvc->notifyStudentCreditUpdate($unlinkedSid, 'CREDIT_REFUND', '200.00', 'Refunded PHP 200.00.', 88);
    $unlinkedPayWh = isset($capturedWebhooks[0]) ? json_decode($capturedWebhooks[0]['body'], true) : null;
    $unlinkedPayWh2 = isset($capturedWebhooks[1]) ? json_decode($capturedWebhooks[1]['body'], true) : null;
    $unlinkedConcWh1 = isset($capturedWebhooks[2]) ? json_decode($capturedWebhooks[2]['body'], true) : null;
    $unlinkedConcWh2 = isset($capturedWebhooks[3]) ? json_decode($capturedWebhooks[3]['body'], true) : null;
    $unlinkedCredWh1 = isset($capturedWebhooks[4]) ? json_decode($capturedWebhooks[4]['body'], true) : null;
    $unlinkedCredWh2 = isset($capturedWebhooks[5]) ? json_decode($capturedWebhooks[5]['body'], true) : null;
    p18cCheck(
        is_array($unlinkedPayWh)
            && ($unlinkedPayWh['type'] ?? '') === 'payment.verified'
            && ($unlinkedPayWh['subjects']['student_ids'] ?? null) === ['S2026UNLINKED']
            && ($unlinkedPayWh['data']['payment_id'] ?? 0) === 9002
            && ($unlinkedPayWh['id'] ?? '') !== ''
            && ($unlinkedPayWh['id'] ?? '') === ($unlinkedPayWh2['id'] ?? '')
            && ($unlinkedConcWh1['id'] ?? '') !== ''
            && ($unlinkedConcWh1['id'] ?? '') === ($unlinkedConcWh2['id'] ?? '')
            && ($unlinkedCredWh1['id'] ?? '') !== ''
            && ($unlinkedCredWh1['id'] ?? '') === ($unlinkedCredWh2['id'] ?? ''),
        'Unlinked user_id=0 Deterministic Webhook IDs (Important #5): replays emit identical deterministic UUIDs for payment.verified, payment.concern_updated & payment.credit_updated'
    );

    // 2. Ready-to-Bill auto_post POSTED run -> StudentBillingNotifier::notifyReadyBillingRun() dispatches Bell + Webhook + Email
    $capturedWebhooks = [];
    $capturedEmails = [];
    $pdo->prepare(
        "INSERT INTO ready_billing_runs
            (academic_term_id, operation, revision_no, actor_id, submitted_by, approved_by, status,
             request_key, session_hash, manifest_hash, confirmed_manifest)
         VALUES (?, 'AddMissing', 1, 101, 101, 102, 'POSTED', ?, ?, ?, '{}')"
    )->execute([$termId, hash('sha256', 'p18c-autopost-req'), hash('sha256', 'p18c-autopost-sess'), hash('sha256', 'p18c-autopost-man')]);
    $autoPostRunId = (int) $pdo->lastInsertId();
    $autoPostResultJson = json_encode([
        'outcome' => 'ADDED',
        'billing_id' => $billingId,
        'added_item_count' => 1,
        'amount' => '750.00',
        'items' => [['breakdown_name' => 'Mid-Term Lab Kit Fee', 'amount' => '750.00']],
        'billing_summary' => ['remaining_balance' => '3250.00'],
    ], JSON_THROW_ON_ERROR);
    $pdo->prepare(
        "INSERT INTO ready_billing_assignments
            (run_id, student_id, position_no, confirmed_context, plan_hash, status, billing_id, result_json)
         VALUES (?, ?, 1, '{}', ?, 'Billed', ?, ?)"
    )->execute([$autoPostRunId, $studentId, hash('sha256', 'p18c-autopost-plan'), $billingId, $autoPostResultJson]);

    $autoPostNotify = StudentBillingNotifier::notifyReadyBillingRun($pdo, $autoPostRunId, 'AddMissing', $billingNotifier);
    $autoPostWh = isset($capturedWebhooks[0]) ? json_decode($capturedWebhooks[0]['body'], true) : null;
    p18cCheck(
        ($autoPostNotify['total'] ?? 0) === 1
            && ($autoPostNotify['bell_written'] ?? 0) === 1
            && ($autoPostNotify['webhooks_sent'] ?? 0) === 1
            && ($autoPostNotify['emails_sent'] ?? 0) === 1
            && is_array($autoPostWh)
            && ($autoPostWh['type'] ?? '') === 'payment.billing_posted'
            && ($autoPostWh['data']['is_mid_term'] ?? false) === true,
        'Ready-to-Bill Auto-Post Run: notifyReadyBillingRun() dispatches Bell + payment.billing_posted Webhook + Email for POSTED assignments'
    );

    // 3. StudentBillingNotifier::isSmtpConfigured() lazy-loads includes/mail.php & resolves $_ENV['SMS2_SMTP_HOST']
    $origEnvSmtp = $_ENV['SMS2_SMTP_HOST'] ?? null;
    $origServerSmtp = $_SERVER['SMS2_SMTP_HOST'] ?? null;
    $origGetEnvSmtp = getenv('SMS2_SMTP_HOST');
    try {
        putenv('SMS2_SMTP_HOST');
        unset($_ENV['SMS2_SMTP_HOST'], $_SERVER['SMS2_SMTP_HOST']);
        $smtpOffBefore = $billingNotifier->isSmtpConfigured();
        $mailLoadedByCheck = function_exists('smsMailSetting') && function_exists('smsSendMail');
        $_ENV['SMS2_SMTP_HOST'] = 'smtp.test.invalid';
        $smtpOnViaEnv = $billingNotifier->isSmtpConfigured();
    } finally {
        if ($origGetEnvSmtp === false) {
            putenv('SMS2_SMTP_HOST');
        } else {
            putenv('SMS2_SMTP_HOST=' . $origGetEnvSmtp);
        }
        if ($origEnvSmtp === null) {
            unset($_ENV['SMS2_SMTP_HOST']);
        } else {
            $_ENV['SMS2_SMTP_HOST'] = $origEnvSmtp;
        }
        if ($origServerSmtp === null) {
            unset($_SERVER['SMS2_SMTP_HOST']);
        } else {
            $_SERVER['SMS2_SMTP_HOST'] = $origServerSmtp;
        }
    }
    p18cCheck(
        $mailLoadedByCheck && !$smtpOffBefore && $smtpOnViaEnv,
        'SMTP Config Discovery: StudentBillingNotifier::isSmtpConfigured() lazy-loads includes/mail.php & resolves $_ENV[SMS2_SMTP_HOST]'
    );

    // 4. Defense-in-depth: CRLF stripped from email subject & non-http(s) STUDENT_PORTAL_URL rejected
    $capturedEmails = [];
    putenv('STUDENT_PORTAL_URL=javascript:alert(1)');
    $billingNotifier->notifyStudentBilling(
        $studentId,
        $billingId,
        "2026-2027 1st\r\nBcc: evil@example.com",
        '100.00',
        ['Security Check Fee'],
        true,
        null,
        'p18c-defense-in-depth-1'
    );
    putenv('STUDENT_PORTAL_URL=https://student.bestlinksms2portal.com');
    $secEm = $capturedEmails[0] ?? null;
    p18cCheck(
        is_array($secEm)
            && !preg_match('/[\r\n]/', (string) ($secEm['subject'] ?? ''))
            && !str_contains((string) ($secEm['html'] ?? ''), 'javascript:')
            && str_contains((string) ($secEm['html'] ?? ''), '/modules/student-portal/pages/account-balance.php'),
        'Email Defense-in-Depth: strips CR/LF from email subject & rejects non-http(s) STUDENT_PORTAL_URL scheme'
    );

    // ========================================================================
    // SCENARIO E: Cross-Portal Full Phase 1 E2E Smoke (/api/v1/me/payments/*)
    // ========================================================================
    // Current student billing: Initial ₱2,500.00 + Mid-Term ₱750.00 = ₱3,250.00
    // Post OR-03 CREDIT -₱250.00 on Registration & Misc Fee => Effective Total ₱3,000.00
    $pdo->prepare(
        "INSERT INTO billing_correction_requests
            (billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot, original_amount, original_paid_amount,
             original_remaining_amount, original_item_status, requested_amount, requested_delta, reason,
             before_snapshot, requested_after_snapshot, correlation_id, status,
             requested_by, requested_by_name, approved_by, approved_by_name, decided_at)
         VALUES (?, ?, ?, 'AMOUNT_CHANGE', 'Registration & Misc Fee', '2500.00', '0.00', '2500.00', 'Unpaid', '2250.00', '-250.00',
                 'Phase 18C E2E OR-03 Credit', '{}', '{}', '11111111-aaaa-4bbb-8ccc-dddddddd0001', 'ApprovedPendingPosting', 101, 'Officer', 102, 'Manager', NOW())"
    )->execute([$initialItemId, $billingId, $studentId]);
    $corrReqId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO billing_adjustments
            (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id,
             adjustment_type, amount, business_reference, evidence_reference, reason,
             requested_by, approved_by, posted_by, correlation_id)
         VALUES (?, ?, ?, ?, ?, 'CREDIT', '250.00', 'OR03-P18C-CR-1', 'OR03-P18C-CR-1', 'Phase 18C E2E OR-03 Credit',
                 101, 102, 102, '11111111-aaaa-4bbb-8ccc-dddddddd0002')"
    )->execute([hash('sha256', 'OR03-P18C-CR-1'), $corrReqId, $initialItemId, $billingId, $studentId]);

    // Official Live Verified payment ₱1,000.00 -> Outstanding = ₱3,000.00 - ₱1,000.00 = ₱2,000.00
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, payment_intent_id, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$studentId}, {$billingId}, 'Online', 'Online', 1000.00, 13.58, 1013.58, 'QRPh', 'live', 'pi_live_p18c_001', 'PM-LIVE-P18C-001', 'OR-P18C-LIVE-001', 'Verified', '2026-09-10', '2026-09-10 10:00:00')");
    $e2ePayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$e2ePayId}, {$initialItemId}, 1000.00)");

    // School Sale ₱600.00 (Line 1 ₱400.00 + Line 2 ₱200.00) with executed Partial OR-04 Void ₱200.00 => Net ₱400.00
    $pdo->exec("INSERT INTO cashier_transactions (transaction_number, transaction_type, student_id, cashier_user_id, academic_year_snapshot, semester_snapshot, fee_total, school_sale_total, grand_total, cash_received, change_amount, official_receipt_number, idempotency_key, correlation_id, status)
                VALUES ('CT-P18C-001', 'SCHOOL_SALE', {$studentId}, 105, '2026-2027', '1st', 0.00, 600.00, 600.00, 600.00, 0.00, 'OR-SS-P18C-001', 'idem-ss-p18c-001', '22222222-aaaa-4bbb-8ccc-dddddddd0001', 'Completed')");
    $ctId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sales (cashier_transaction_id, student_id, cashier_id, receipt_number, academic_year_snapshot, year_level_snapshot, total_amount, cash_received, change_amount, sale_status, sold_at)
                VALUES ({$ctId}, {$studentId}, 105, 'OR-SS-P18C-001', '2026-2027', '3', 600.00, 600.00, 0.00, 'Completed', '2026-09-12 09:00:00')");
    $e2eSaleId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, variant_name_snapshot, unit_price_snapshot, quantity, line_total)
                VALUES ({$e2eSaleId}, 'Uniforms', 'Polo Uniform', 'Medium', 400.00, 1, 400.00)");
    $pdo->exec("INSERT INTO cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, variant_name_snapshot, unit_price_snapshot, quantity, line_total)
                VALUES ({$e2eSaleId}, 'Books', 'Lab Manual', '2026 Ed', 200.00, 1, 200.00)");
    $saleLine2Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cashier_sale_voids (original_cashier_transaction_id, original_cash_sale_id, cashier_user_id, refund_slip_number, refund_total, cash_refunded, reason, idempotency_key, correlation_id, status, completed_at)
                VALUES ({$ctId}, {$e2eSaleId}, 105, 'RF-P18C-001', 200.00, 200.00, 'Wrong edition returned', 'idem-void-p18c-001', '22222222-aaaa-4bbb-8ccc-dddddddd0002', 'Completed', '2026-09-12 11:00:00')");
    $e2eVoidId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sale_line_reversals (cashier_sale_void_id, original_cash_sale_line_id, original_cash_sale_id, quantity_snapshot, unit_price_snapshot, refunded_line_total, item_name_snapshot, variant_name_snapshot)
                VALUES ({$e2eVoidId}, {$saleLine2Id}, {$e2eSaleId}, 1, 200.00, 200.00, 'Lab Manual', '2026 Ed')");

    // Seed Phase 3B Concern via PaymentConcernWorkflowService
    $pdo->exec("INSERT INTO payment_concern_staff_availability (staff_user_id, staff_name, role_key, availability_status, last_status_change_at)
                VALUES (101, 'Officer Ana', 'accounting_officer', 'Available', NOW())");
    $concernSvc = new PaymentConcernWorkflowService($pdo);
    $submittedConcern = $concernSvc->submitConcern($studentId, 'S202600001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18C-E2E-001',
        'payment_date' => '2026-09-11',
        'claimed_amount' => '750.00',
        'description' => 'Mid-term fee payment verification check.',
    ]);
    $e2eConcernId = (int) ($submittedConcern['concern_id'] ?? 0);

    // Query all /api/v1/me/payments/* endpoints through StranglerGatewayRouter
    $keysJson = json_encode([
        'keys' => [
            ['key_id' => 'portal-2026c', 'client' => 'student-portal', 'secret' => str_repeat('R', 40), 'scopes' => ['student:self'], 'status' => 'active'],
        ],
    ], JSON_THROW_ON_ERROR);
    $store = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($store, 300, static fn(): int => $fixedNow);
    $middleware = new ServiceGatewayMiddleware($verifier, 200, 100, static fn(): int => $fixedNow);
    $router = new StranglerGatewayRouter($pdo, $middleware);
    $portalKey = $store->findKey('portal-2026c');

    $dispatch = static function (string $method, string $path) use ($router, $portalKey, $fixedNow): GatewayHttpResponse {
        $cid = '33333333-4444-4555-8666-777777777777';
        $headers = ServiceRequestSigner::headers($portalKey, $method, $path, '', $cid, '', 'S202600001', $fixedNow);
        return $router->handle(new GatewayHttpRequest($method, $path, $headers, '', []));
    };

    $sumR = $dispatch('GET', '/api/v1/me/payments/summary');
    $soaR = $dispatch('GET', "/api/v1/me/payments/soa/{$billingId}");
    $histR = $dispatch('GET', '/api/v1/me/payments/history');
    $recSaleR = $dispatch('GET', "/api/v1/me/payments/receipt/cash_sale/{$e2eSaleId}");
    $concR = $dispatch('GET', '/api/v1/me/payments/concerns');

    p18cCheck(
        $sumR->status === 200
            && ($sumR->body['data']['account_summary']['consolidated_effective'] ?? '') === '3000.00'
            && ($sumR->body['data']['account_summary']['consolidated_paid'] ?? '') === '1000.00'
            && ($sumR->body['data']['account_summary']['consolidated_outstanding'] ?? '') === '2000.00',
        'Phase 1 E2E Summary: reconciles Initial (2500) + Mid-Term (750) - OR-03 Credit (250) - Paid (1000) = 2000.00'
    );
    p18cCheck(
        $soaR->status === 200
            && ($soaR->body['data']['soa']['effective_total'] ?? '') === '3000.00'
            && ($soaR->body['data']['soa']['outstanding_balance'] ?? '') === '2000.00'
            && count($soaR->body['data']['soa']['items'] ?? []) === 2
            && count($soaR->body['data']['official_payments'] ?? []) === 1,
        'Phase 1 E2E SOA: reconciles 2 fee items (Initial + Mid-Term), OR-03 adjustment & official payment to 2000.00'
    );
    p18cCheck(
        $histR->status === 200
            && count($histR->body['data']['payments'] ?? []) === 1
            && ($histR->body['data']['payments'][0]['amount'] ?? '') === '1000.00'
            && count($histR->body['data']['school_sales'] ?? []) === 1
            && ($histR->body['data']['school_sales'][0]['net_total'] ?? '') === '400.00',
        'Phase 1 E2E History: reconciles official Verified payment (1000.00) & OR-04 net school sale (400.00)'
    );
    p18cCheck(
        $recSaleR->status === 200
            && ($recSaleR->body['data']['gross_total'] ?? '') === '600.00'
            && ($recSaleR->body['data']['refunded_total'] ?? '') === '200.00'
            && ($recSaleR->body['data']['net_total'] ?? '') === '400.00'
            && ($recSaleR->body['data']['status'] ?? '') === 'Partially Refunded',
        'Phase 1 E2E Receipt (cash_sale): reconciles gross 600.00 - OR-04 void 200.00 = net 400.00 (Partially Refunded)'
    );
    p18cCheck(
        $concR->status === 200
            && count($concR->body['data']['concerns'] ?? []) === 1
            && (int) ($concR->body['data']['concerns'][0]['concern_id'] ?? 0) === $e2eConcernId
            && ($concR->body['data']['concerns'][0]['workflow_status'] ?? '') === 'Under Review',
        'Phase 1 E2E Concerns: lists submitted Phase 3B concern in Under Review status'
    );
} finally {
    if ($origPortalUrl === false) {
        putenv('STUDENT_PORTAL_URL');
    } else {
        putenv('STUDENT_PORTAL_URL=' . $origPortalUrl);
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    } catch (Throwable) {
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    } catch (Throwable) {
    }
}

echo "\nPhase 18C Summary: {$pass} PASSED, {$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
