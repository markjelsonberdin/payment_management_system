<?php
declare(strict_types=1);

/**
 * Phase 16A (Accounting Officer Portal Hardening — Batch 1) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  - P0-1: `published-schedule-billing.php` locks public HTTP access to `scope === 'student'`:
 *          * `accounting_officer` `scope='student'` (`preview` & `generate`) succeeds (`200`)
 *          * `accounting_officer` `scope='group'` and `scope='term'` return `409 USE_OR05_READY_TO_BILL_FOR_BULK`
 *            after permission + CSRF checks, write zero financial rows, and log access_denied
 *          * `accounting_officer` `scope='group'` with invalid CSRF returns `403 CSRF_INVALID`
 *          * Unauthorized roles (`accounting_manager`, `accounting_admin`, `cashier`, `student`, anonymous)
 *            receive `403 FORBIDDEN` (never `409`) on both `scope='group'` and `scope='term'`
 *  - P0-2: `payment-concern-workspace.php` closes read-only `accounting_manager` write leak on
 *          `confirm_bank_checked_no_match`:
 *          * ZERO mutating POST actions in `payment-concern-workspace.php` accept `payment.concern.review` or `payment.concern.view`
 *          * Live PHP-CGI POST `confirm_bank_checked_no_match` as `accounting_manager` returns `403 FORBIDDEN`
 *            and preserves `Waiting for Bank Verification`
 *          * Live PHP-CGI POST `confirm_bank_checked_no_match` as `accounting_officer` succeeds (`200`)
 *            and transitions to `Needs Manual Verification`
 *  - P1-6: `school-sales-daily-closing.php` enforces `payment.reconciliation.process` (never view-only
 *          `payment.reconciliation.view`) for `verify_closing`:
 *          * `accounting_manager` receives `403 FORBIDDEN`
 *          * `accounting_officer` with `payment.reconciliation.view=1` and `payment.reconciliation.process=0`
 *            receives `403 FORBIDDEN` and leaves closing `SUBMITTED`
 *          * `accounting_officer` with `payment.reconciliation.process=1` succeeds (`200`) and transitions closing to `VERIFIED`
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p16a_core_test` and `p16a_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesDailyClosingService.php';

$pass = 0;
$fail = 0;
function p16aAssert(bool $cond, string $label): void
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

// Resolve php-cgi binary cleanly
$cgiCandidates = array_filter([
    (string) (getenv('RBAC_EV_PHP_CGI') ?: ''),
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    'C:/xampp/php/php-cgi.exe',
]);
$cgi = '';
foreach ($cgiCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $cgi = $candidate;
        break;
    }
}
if ($cgi === '') {
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 16A live endpoint tests.');
}

// ============================================================================
// PART 1: Static & Role-Matrix Guardrails
// ============================================================================
p16aAssert(
    !paymentRoleAllowsPermission('accounting_manager', 'payment_concern.bank_link')
        && !paymentRoleAllowsPermission('accounting_manager', 'payment.concern.verify'),
    'P0-2 Role Matrix: accounting_manager does NOT hold payment_concern.bank_link or payment.concern.verify'
);
p16aAssert(
    paymentRoleAllowsPermission('accounting_officer', 'payment.reconciliation.process')
        && !paymentRoleAllowsPermission('accounting_manager', 'payment.reconciliation.process'),
    'P1-6 Role Matrix: payment.reconciliation.process is granted to accounting_officer and denied to accounting_manager'
);

$pcwSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/payment-concern-workspace.php');
$postOffset = strpos($pcwSrc, "if (\$method !== 'POST')");
$pcwPostSection = $postOffset !== false ? substr($pcwSrc, $postOffset) : '';
p16aAssert(
    $pcwPostSection !== ''
        && !str_contains($pcwPostSection, "'payment.concern.review'")
        && !str_contains($pcwPostSection, "'payment.concern.view'")
        && str_contains($pcwPostSection, "case 'confirm_bank_checked_no_match':")
        && (bool) preg_match("/case\s+'confirm_bank_checked_no_match':\s*pcwRequireCapability\(\s*'payment_concern\.bank_link'\s*,\s*'payment\.concern\.verify'\s*\);/s", $pcwPostSection),
    'P0-2 Static: payment-concern-workspace.php has zero mutating POST actions guarded by payment.concern.review/view and guards confirm_bank_checked_no_match with payment.concern.verify'
);

$closingSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/cashier/school-sales-daily-closing.php');
$closingPostOffset = strpos($closingSrc, "if (\$method !== 'POST')");
$closingPostSection = $closingPostOffset !== false ? substr($closingSrc, $closingPostOffset) : '';
p16aAssert(
    $closingPostSection !== ''
        && str_contains($closingPostSection, "if (\$action === 'verify_closing' && !paymentEffectivePermission(\$role, 'payment.reconciliation.process'))")
        && !str_contains($closingPostSection, "'payment.reconciliation.view'"),
    'P1-6 Static: school-sales-daily-closing.php guards POST verify_closing with payment.reconciliation.process (never payment.reconciliation.view)'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI E2E Verification
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p16a_core_test';
$payDb = 'p16a_pay_test';
$sessDir = sys_get_temp_dir() . '/p16a-cgi-' . bin2hex(random_bytes(8));
$tempFiles = [];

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

try {
    foreach ([$coreDb, $payDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    // Ensure academic_calendar_lock exists for ScheduleKit/pbCommittedFixture
    $payPdo->exec('INSERT IGNORE INTO academic_calendar_lock(lock_id) VALUES(1)');

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    // Seed synthetic active users for all roles
    $users = [];
    $uidSeed = 9916100;
    foreach (['accounting_officer', 'accounting_manager', 'accounting_admin', 'cashier', 'student'] as $roleKey) {
        $uid = $uidSeed++;
        $fullName = 'P16A Synthetic ' . $roleKey;
        $corePdo->prepare(
            "INSERT INTO users(id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
             VALUES(?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
        )->execute([
            $uid,
            'p16a-' . $roleKey,
            'p16a-' . $roleKey . '@example.invalid',
            '$2y$10$' . str_repeat('x', 53),
            $fullName,
            $roleKey,
        ]);
        $users[$roleKey] = [
            'user_id' => $uid,
            'user_name' => $fullName,
            'user_role' => $roleKey,
            'user_role_key' => $roleKey,
        ];
    }

    $cgiPost = static function (
        string $apiRelPath,
        ?string $roleKey,
        array $payload,
        bool $validCsrf = true,
        string $method = 'POST'
    ) use ($cgi, $sessDir, $users, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        if ($roleKey !== null) {
            $sessionData = $users[$roleKey] + [
                'login_at' => time(),
                'last_activity' => time(),
                'csrf_token' => $csrfToken,
            ];
            $encoded = '';
            foreach ($sessionData as $k => $v) {
                $encoded .= $k . '|' . serialize($v);
            }
            file_put_contents($sessionFile, $encoded);
            $tempFiles[] = $sessionFile;
        }

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p16a-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => $method,
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath,
            'QUERY_STRING' => '',
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50160',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P16A Regression Runner',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($body),
            'SMS2_DB_HOST' => $srv['host'],
            'SMS2_DB_PORT' => (string) $srv['port'],
            'SMS2_DB_DATABASE' => $coreDb,
            'SMS2_DB_USER' => $srv['user'],
            'SMS2_DB_PASS' => $srv['pass'],
            'PAYMENT_DB_HOST' => $srv['host'],
            'PAYMENT_DB_PORT' => (string) $srv['port'],
            'PAYMENT_DB_DATABASE' => $payDb,
            'PAYMENT_DB_USER' => $srv['user'],
            'PAYMENT_DB_PASS' => $srv['pass'],
            'APP_ENV' => 'test',
            'PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED' => 'true',
            'SMS2_APP_KEY' => '',
        ];
        if ($roleKey !== null) {
            $env['HTTP_COOKIE'] = 'SMS2SESSID=' . $sessionId;
        }
        if ($validCsrf) {
            $env['HTTP_X_CSRF_TOKEN'] = $csrfToken;
        } else {
            $env['HTTP_X_CSRF_TOKEN'] = 'invalid-csrf-token';
        }

        $inFile = $sessDir . '/in-' . $sessionId;
        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $inFile, $outFile, $errFile);
        file_put_contents($inFile, $body);

        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['file', $inFile, 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $jsonRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m)
            ? (int) $m[1]
            : (preg_match('/^Location:/mi', $headers) ? 302 : 200);

        return [
            'status' => $status,
            'body' => json_decode($jsonRaw, true),
            'raw' => $jsonRaw,
            'headers' => $headers,
        ];
    };

    // ------------------------------------------------------------------------
    // TEST GROUP A: P0-1 — published-schedule-billing.php OR-05 Bulk Gate
    // ------------------------------------------------------------------------
    $fixture = pbCommittedFixture($payPdo);
    $billingPath = '/modules/payment/api/accounting/published-schedule-billing.php';
    $billingCounts = static fn(): array => array_map(
        'intval',
        $payPdo->query('SELECT (SELECT COUNT(*) FROM billing) b, (SELECT COUNT(*) FROM billing_items) i, (SELECT COUNT(*) FROM one_time_fee_ledger) o')->fetch(PDO::FETCH_ASSOC)
    );

    // 1. Legitimate individual scope='student' preview + generate succeeds for accounting_officer
    $studentInput = [
        'scope' => 'student',
        'action' => 'preview',
        'academic_term_id' => $fixture['term'],
        'context' => $fixture['context'],
    ];
    $rPrev = $cgiPost($billingPath, 'accounting_officer', $studentInput);
    p16aAssert(
        $rPrev['status'] === 200 && ($rPrev['body']['ok'] ?? false) === true && ($rPrev['body']['data']['amount'] ?? '') === '15.55',
        'P0-1 Live: accounting_officer scope=student preview still succeeds (200)'
    );

    $studentGen = $studentInput;
    $studentGen['action'] = 'generate';
    $rGen = $cgiPost($billingPath, 'accounting_officer', $studentGen);
    p16aAssert(
        $rGen['status'] === 200 && ($rGen['body']['ok'] ?? false) === true && ($rGen['body']['data']['added_item_count'] ?? 0) === 2,
        'P0-1 Live: accounting_officer scope=student generate still succeeds (200)'
    );

    // 2. accounting_officer scope='group' and scope='term' MUST return 409 USE_OR05_READY_TO_BILL_FOR_BULK
    $beforeBulk = $billingCounts();
    $groupPayload = [
        'scope' => 'group',
        'action' => 'generate',
        'academic_term_id' => $fixture['term'],
        'cohort' => [$fixture['context']],
    ];
    $rGrp = $cgiPost($billingPath, 'accounting_officer', $groupPayload);
    p16aAssert(
        $rGrp['status'] === 409
            && ($rGrp['body']['ok'] ?? true) === false
            && ($rGrp['body']['error'] ?? '') === 'USE_OR05_READY_TO_BILL_FOR_BULK'
            && $billingCounts() === $beforeBulk,
        'P0-1 Live: accounting_officer scope=group blocked with 409 USE_OR05_READY_TO_BILL_FOR_BULK and zero writes'
    );

    $termPayload = [
        'scope' => 'term',
        'action' => 'generate',
        'academic_term_id' => $fixture['term'],
        'cohort' => [$fixture['context']],
    ];
    $rTerm = $cgiPost($billingPath, 'accounting_officer', $termPayload);
    p16aAssert(
        $rTerm['status'] === 409
            && ($rTerm['body']['ok'] ?? true) === false
            && ($rTerm['body']['error'] ?? '') === 'USE_OR05_READY_TO_BILL_FOR_BULK'
            && $billingCounts() === $beforeBulk,
        'P0-1 Live: accounting_officer scope=term blocked with 409 USE_OR05_READY_TO_BILL_FOR_BULK and zero writes'
    );

    // Audit check for bulk bypass block
    $bypassLogCount = (int) $corePdo->query(
        "SELECT COUNT(*) FROM activity_logs WHERE action = 'access_denied' AND detail LIKE '%Published schedule billing bulk bypass blocked: group%'"
    )->fetchColumn();
    p16aAssert(
        $bypassLogCount >= 1,
        'P0-1 Live: bulk bypass attempt recorded in Core activity_logs'
    );

    // 3. accounting_officer scope='group' with INVALID CSRF returns 403 CSRF_INVALID
    $rBadCsrf = $cgiPost($billingPath, 'accounting_officer', $groupPayload, false);
    p16aAssert(
        $rBadCsrf['status'] === 403 && ($rBadCsrf['body']['error'] ?? '') === 'CSRF_INVALID',
        'P0-1 Live: accounting_officer scope=group with invalid CSRF returns 403 CSRF_INVALID'
    );

    // 4. Unauthorized roles receive 403 FORBIDDEN (NOT 409) on both scope='group' and scope='term'
    $allDenied403 = true;
    foreach (['accounting_manager', 'accounting_admin', 'cashier', 'student', null] as $unauthRole) {
        foreach ([$groupPayload, $termPayload] as $bulkReq) {
            $res = $cgiPost($billingPath, $unauthRole, $bulkReq);
            if ($res['status'] !== 403 || ($res['body']['error'] ?? '') !== 'FORBIDDEN') {
                $allDenied403 = false;
                echo "[DEBUG] Unexpected response for role=" . ($unauthRole ?? 'anon') . " scope={$bulkReq['scope']}: status={$res['status']} body={$res['raw']}\n";
            }
        }
    }
    p16aAssert(
        $allDenied403 && $billingCounts() === $beforeBulk,
        'P0-1 Live: unauthorized roles (manager/admin/cashier/student/anon) receive 403 FORBIDDEN on group and term scopes'
    );

    // ------------------------------------------------------------------------
    // TEST GROUP B: P0-2 — payment-concern-workspace.php confirm_bank_checked_no_match
    // ------------------------------------------------------------------------
    $studentId = (int) $fixture['context']['student_id'];
    $officerId = (int) $users['accounting_officer']['user_id'];
    $payPdo->prepare(
        "INSERT INTO payment_concerns (student_id, receipt_path, verification_status, ocr_status)
         VALUES (?, 'uploads/receipts/p16a-test.jpg', 'Pending', 'Not Scanned')"
    )->execute([$studentId]);
    $concernId = (int) $payPdo->lastInsertId();

    $payPdo->prepare(
        "INSERT INTO payment_concern_workflows
            (concern_id, student_number_snapshot, concern_category, hellomoney_reference, claimed_payment_date, claimed_amount, concern_description, workflow_status, assigned_staff_id)
         VALUES (?, 'PB13-COMMITTED-TEST', 'Payment Not Reflected', 'HM-P16A-0001', '2026-12-20', '1500.00', 'P16A test concern', 'Waiting for Bank Verification', ?)"
    )->execute([$concernId, $officerId]);

    $payPdo->prepare(
        "INSERT INTO bank_statements (source_bank, filename, file_hash, uploaded_by, status, row_count)
         VALUES ('AUB', 'p16a-aub-statement.csv', ?, ?, 'In Progress', 5)"
    )->execute([hash('sha256', 'p16a-aub-statement'), $officerId]);
    $statementId = (int) $payPdo->lastInsertId();

    $pcwPath = '/modules/payment/api/accounting/payment-concern-workspace.php';
    $noMatchPayload = [
        'action' => 'confirm_bank_checked_no_match',
        'concern_id' => $concernId,
        'statement_id' => $statementId,
        'notes' => 'Checked AUB statement thoroughly; no matching credit entry found.',
    ];

    $rMgrConcern = $cgiPost($pcwPath, 'accounting_manager', $noMatchPayload);
    $statusAfterMgr = (string) $payPdo->query("SELECT workflow_status FROM payment_concern_workflows WHERE concern_id = {$concernId}")->fetchColumn();
    p16aAssert(
        $rMgrConcern['status'] === 403
            && ($rMgrConcern['body']['error'] ?? '') === 'FORBIDDEN'
            && $statusAfterMgr === 'Waiting for Bank Verification',
        'P0-2 Live: accounting_manager blocked (403 FORBIDDEN) from confirm_bank_checked_no_match; status unchanged'
    );

    $rOffConcern = $cgiPost($pcwPath, 'accounting_officer', $noMatchPayload);
    $statusAfterOff = (string) $payPdo->query("SELECT workflow_status FROM payment_concern_workflows WHERE concern_id = {$concernId}")->fetchColumn();
    p16aAssert(
        $rOffConcern['status'] === 200
            && ($rOffConcern['body']['success'] ?? false) === true
            && $statusAfterOff === 'Needs Manual Verification',
        'P0-2 Live: accounting_officer allowed (200) on confirm_bank_checked_no_match; transitions to Needs Manual Verification'
    );

    // ------------------------------------------------------------------------
    // TEST GROUP C: P1-6 — school-sales-daily-closing.php verify_closing RBAC
    // ------------------------------------------------------------------------
    $cashierId = (int) $users['cashier']['user_id'];
    $closingSvc = new SchoolSalesDailyClosingService($payPdo);
    $opened = $closingSvc->openShift('2026-12-27', $cashierId, '500.00');
    $closingId = (int) $opened['closing_id'];
    $closingSvc->submitClosing($closingId, $cashierId, '500.00', 'Balanced closing drawer');

    $closingPath = '/modules/payment/api/cashier/school-sales-daily-closing.php';
    $verifyPayload = [
        'action' => 'verify_closing',
        'closing_id' => $closingId,
        'verification_remarks' => 'Independent drawer verification passed',
        'escalate_to_manager' => false,
    ];

    // 1. accounting_manager denied
    $rMgrClose = $cgiPost($closingPath, 'accounting_manager', $verifyPayload);
    $closingStatusAfterMgr = (string) $payPdo->query("SELECT status FROM school_sales_daily_closings WHERE closing_id = {$closingId}")->fetchColumn();
    p16aAssert(
        $rMgrClose['status'] === 403
            && ($rMgrClose['body']['error'] ?? '') === 'FORBIDDEN'
            && $closingStatusAfterMgr === 'SUBMITTED',
        'P1-6 Live: accounting_manager denied (403 FORBIDDEN) on verify_closing'
    );

    // 2. View-only reconciliation user (has payment.reconciliation.view=1, payment.reconciliation.process=0) MUST be denied
    $corePdo->exec("UPDATE role_permissions SET granted = 0 WHERE role_key = 'accounting_officer' AND module_key = 'payment.reconciliation.process'");
    $rViewOnlyClose = $cgiPost($closingPath, 'accounting_officer', $verifyPayload);
    $closingStatusAfterViewOnly = (string) $payPdo->query("SELECT status FROM school_sales_daily_closings WHERE closing_id = {$closingId}")->fetchColumn();
    p16aAssert(
        $rViewOnlyClose['status'] === 403
            && ($rViewOnlyClose['body']['error'] ?? '') === 'FORBIDDEN'
            && $closingStatusAfterViewOnly === 'SUBMITTED',
        'P1-6 Live: role with payment.reconciliation.view=1 but payment.reconciliation.process=0 denied (403 FORBIDDEN) on verify_closing'
    );

    // 3. Restoring payment.reconciliation.process=1 allows accounting_officer to verify_closing
    $corePdo->exec("UPDATE role_permissions SET granted = 1 WHERE role_key = 'accounting_officer' AND module_key = 'payment.reconciliation.process'");
    $rOffClose = $cgiPost($closingPath, 'accounting_officer', $verifyPayload);
    $closingStatusAfterOff = (string) $payPdo->query("SELECT status FROM school_sales_daily_closings WHERE closing_id = {$closingId}")->fetchColumn();
    p16aAssert(
        $rOffClose['status'] === 200
            && ($rOffClose['body']['ok'] ?? false) === true
            && $closingStatusAfterOff === 'VERIFIED',
        'P1-6 Live: accounting_officer with payment.reconciliation.process=1 succeeds (200) on verify_closing -> VERIFIED'
    );
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    if (is_dir($sessDir)) {
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($sessDir);
    }
}

echo "\nPhase 16A Accounting Officer Batch 1 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
