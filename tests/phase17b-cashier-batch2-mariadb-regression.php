<?php
declare(strict_types=1);

/**
 * Phase 17B (Cashier Portal Hardening — Batch 2) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Static UI / No-Float / Trigger Guardrails:
 *     - `database/migrations/stage_f_cashier_debit_trigger.sql` exists, has zero DEFINER, and applies idempotently.
 *     - Zero `parseFloat(`, `Number(`, `.toFixed(` in `payment-collection.js`.
 *     - `'Enrollment Priority'` label present in `payment-collection.js`.
 *     - Quick Tender (`quickTenderBar`), Allocation Waterfall (`allocationWaterfallPreview`), Multi-Term Selector
 *       (`billingTermSelect`), Adjustments Strip (`billingAdjustmentStrip`), and Name Search Dropdown
 *       (`studentSearchDropdown`) present in `payment-collection-portal.php`.
 *  2. OR-03 CREDIT End-to-End (Live MariaDB 11.8.8 + PHP-CGI + CashierWalkInPaymentService):
 *     - Seed PHP 5,000.00 billing -> post Manager-approved -PHP 1,500.00 OR-03 CREDIT ->
 *       `fetch_collection_billing.php` returns `balance === '3500.00'` & `credit_adjustments === '1500.00'`;
 *       PHP 4,000.00 walk-in payment is REFUSED; PHP 3,500.00 settles cleanly to `0.00` / `Paid`.
 *  3. OR-03 DEBIT End-to-End (Validates `stage_f_cashier_debit_trigger.sql`):
 *     - Seed PHP 2,000.00 billing -> post Manager-approved +PHP 500.00 OR-03 DEBIT ->
 *       `fetch_collection_billing.php` returns `balance === '2500.00'`;
 *       PHP 2,500.00 walk-in payment succeeds cleanly (`remaining_balance === '0.00'`, `billing_status === 'Paid'`);
 *       another PHP 1.00 payment is REFUSED.
 *     - Also verifies post-settlement DEBIT on a previously `Paid` item (PHP 1,000.00 paid + PHP 400.00 DEBIT)
 *       is surfaced by `fetch_collection_billing.php` (`balance === '400.00'`) and collected cleanly.
 *  4. G-3 Credit Application End-to-End:
 *     - Seed PHP 3,000.00 billing + PHP 1,000.00 `CREDIT_APPLICATION` ->
 *       `fetch_collection_billing.php` returns `balance === '2000.00'`; PHP 2,500.00 REFUSED; PHP 2,000.00 Paid!
 *  5. Multi-Term Lookup & Cashier Name Search (`payment.collection` without `payment.cashier_dashboard`):
 *     - Seed `2025-2026 2nd` (CLOSED) + `2026-2027 1st` (OPEN) unpaid billings -> `unpaid_billings` count 2,
 *       defaults to `OPEN` term, `?billing_id=<older_id>` switches cleanly to `CLOSED` term.
 *     - `cashier-student-search.php?q=<name>` succeeds with HTTP 200 when `payment.collection` is granted
 *       even with `payment.cashier_dashboard` explicitly revoked.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p17b_core_test` and `p17b_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierWalkInPaymentService.php';

$pass = 0;
$fail = 0;
function p17bAssert(bool $cond, string $label): void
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
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 17B live endpoint tests.');
}

// ============================================================================
// PART 1: Static UI, Zero-Float & Trigger Migration Checks
// ============================================================================
$triggerSqlPath = ROOT_PATH . '/database/migrations/stage_f_cashier_debit_trigger.sql';
$triggerSql = is_file($triggerSqlPath) ? (string) file_get_contents($triggerSqlPath) : '';
p17bAssert(
    is_file($triggerSqlPath)
        && str_contains($triggerSql, 'before_billing_items_update')
        && !preg_match('/\bDEFINER\s*=/i', $triggerSql),
    'Static Trigger: database/migrations/stage_f_cashier_debit_trigger.sql exists, updates before_billing_items_update, and has zero DEFINER'
);

$collJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/payment-collection.js');
$collPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/cashier/payment-collection-portal.php');
$fetchPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/fetch_collection_billing.php');

p17bAssert(
    !preg_match('/\b(?:parseFloat|Number)\s*\(|\.toFixed\s*\(/', $collJs),
    'Static No-Float JS: payment-collection.js has zero parseFloat(, Number(, or .toFixed('
);
p17bAssert(
    str_contains($collJs, "'Enrollment Priority'") && str_contains($collJs, "'General Priority'"),
    'Static Review Modal Label (P1-4): payment-collection.js renders explicit Enrollment Priority & General Priority labels'
);
p17bAssert(
    str_contains($collPhp, 'id="quickTenderBar"')
        && str_contains($collPhp, 'id="allocationWaterfallPreview"')
        && str_contains($collPhp, 'id="billingTermSelect"')
        && str_contains($collPhp, 'id="billingAdjustmentStrip"')
        && str_contains($collPhp, 'id="studentSearchDropdown"'),
    'Static UI Markers: payment-collection-portal.php includes Quick Tender, Allocation Waterfall, Multi-Term Selector, Adjustments Strip, and Name Search Dropdown'
);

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
p17bAssert(
    !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(|\bround\s*\(|\bnumber_format\s*\(/i', $stripComments($fetchPhp)),
    'Static No-Float PHP: fetch_collection_billing.php has zero (float), floatval, round, or number_format calls'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI End-to-End Integration Tests
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p17b_core_test';
$payDb = 'p17b_pay_test';
$sessDir = sys_get_temp_dir() . '/p17b-cgi-' . bin2hex(random_bytes(8));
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
    // Re-applying standalone Stage F trigger SQL must be 100% idempotent
    $importSql($payDb, $triggerSqlPath);
    p17bAssert(true, 'Live MariaDB: stage_f_cashier_debit_trigger.sql applies cleanly and idempotently');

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

    // Ensure Phase 2D OR-03 columns/enums/CHECK constraint are present on disposable test DB (matches Phase 16B/16C)
    $payPdo->exec("
        ALTER TABLE billing_correction_requests
            MODIFY COLUMN correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
            ADD COLUMN IF NOT EXISTS source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING' AFTER correction_type,
            ADD COLUMN IF NOT EXISTS source_reference_id VARCHAR(120) NULL DEFAULT NULL AFTER source_module,
            ADD COLUMN IF NOT EXISTS evidence_reference VARCHAR(120) NOT NULL DEFAULT '' AFTER reason,
            ADD COLUMN IF NOT EXISTS evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '' AFTER evidence_reference,
            ADD COLUMN IF NOT EXISTS evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER evidence_file_ref,
            MODIFY COLUMN status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER decided_at,
            DROP CONSTRAINT IF EXISTS chk_billing_correction_request_amounts,
            ADD CONSTRAINT chk_billing_correction_request_amounts CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0)
    ");
    $payPdo->exec("
        ALTER TABLE billing_adjustment_intents
            MODIFY COLUMN posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
            ADD COLUMN IF NOT EXISTS posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER posting_block_reason,
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER posting_group_key
    ");

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    $cashierId = 9917201;
    $officerId = 9917202;
    $managerId = 9917203;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $insUser = $corePdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    $insUser->execute([$cashierId, 'p17b-cashier', 'p17b-c@example.invalid', $pwdHash, 'Cashier Batch2', 'cashier']);
    $insUser->execute([$officerId, 'p17b-officer', 'p17b-o@example.invalid', $pwdHash, 'Officer Batch2', 'accounting_officer']);
    $insUser->execute([$managerId, 'p17b-manager', 'p17b-m@example.invalid', $pwdHash, 'Manager Batch2', 'accounting_manager']);

    $corePdo->exec("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'payment.collection', 1) ON DUPLICATE KEY UPDATE granted = 1");
    $corePdo->exec("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'payment.cashier_dashboard', 1) ON DUPLICATE KEY UPDATE granted = 1");

    $cgiGet = static function (string $apiRelPath, string $queryString = '') use ($cgi, $sessDir, $cashierId, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $sessionData = [
            'user_id' => $cashierId,
            'user_name' => 'Cashier Batch2',
            'full_name' => 'Cashier Batch2',
            'user_role' => 'cashier',
            'user_role_key' => 'cashier',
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

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p17b-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath . ($queryString !== '' ? '?' . $queryString : ''),
            'QUERY_STRING' => $queryString,
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50172',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P17B Regression Runner',
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sessionId,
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
            'SMS2_APP_KEY' => '',
        ];

        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $outFile, $errFile);
        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        fclose($pipes[0]);
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $bodyRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m) ? (int) $m[1] : 200;
        return ['status' => $status, 'body' => json_decode($bodyRaw, true), 'raw' => $bodyRaw];
    };

    // Seed Academic Years & Terms (2025-2026 2nd CLOSED, 2026-2027 1st OPEN)
    $payPdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (17201, '2025-2026', '2025-08-01', '2026-05-31', {$managerId}), (17202, '2026-2027', '2026-08-01', '2027-05-31', {$managerId})");
    $payPdo->exec(
        "INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, closed_at, closed_by, close_reason, created_by) VALUES
            (17211, 17201, '2nd', 'AY 2025-2026 2nd Sem', '2026-01-05', '2026-05-20', 'CLOSED', '2026-01-05 08:00:00', {$managerId}, '2026-05-25 17:00:00', {$managerId}, 'Term ended', {$managerId}),
            (17212, 17202, '1st', 'AY 2026-2027 1st Sem', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', {$managerId}, NULL, NULL, NULL, {$managerId})"
    );

    // Seed Fee Category & Fee
    $payPdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (2, 'Miscellaneous', 2, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount, is_required, status) VALUES (17201, 2, 'Miscellaneous Assessment', '5000.00', 1, 'Active')");

    $corrSvc = new BillingCorrectionRequestService($payPdo);
    $creditSvc = new StudentCreditLedgerService($payPdo);
    $readModel = new StudentBalanceReadModelService($payPdo);
    $walkInSvc = new CashierWalkInPaymentService($payPdo);

    // ========================================================================
    // TEST 1: OR-03 CREDIT End-to-End (PHP 5,000.00 - PHP 1,500.00 = PHP 3,500.00)
    // ========================================================================
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17201, 517201, 'S2026017201', 'Rizal, Jose Protacio', 'BSIT', '3', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17201, 17201, 17212, 'Enrollment', '2026-2027', '1st', '5000.00', '0.00', '5000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17201, 17201, 17201, 'Miscellaneous Assessment', 'Enrollment', '5000.00', '0.00', '5000.00', 'Unpaid')");

    $reqCredit = $corrSvc->submitAmountChange(17201, $officerId, 'Officer Batch2', '3500.00', 'Scholarship fee reduction', 'MEMO-CR-17B-1', 'evidence/cr-17b-1.pdf');
    $corrSvc->decide((int) $reqCredit['correction_request_id'], $managerId, 'Manager Batch2', 'approve', 'Verified memo');
    $corrSvc->postApprovedAdjustment((int) $reqCredit['correction_request_id'], $managerId, 'Manager Batch2');

    $fetchCredit = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017201');
    $fcBody = $fetchCredit['body'] ?? [];
    p17bAssert(
        $fetchCredit['status'] === 200
            && ($fcBody['success'] ?? false) === true
            && ($fcBody['balance'] ?? null) === '3500.00'
            && ($fcBody['authoritative_summary']['credit_adjustments'] ?? null) === '1500.00'
            && ($fcBody['authoritative_summary']['has_adjustments_or_credits'] ?? false) === true
            && ($fcBody['breakdown']['has_error'] ?? true) === false,
        'OR-03 CREDIT Lookup: fetch_collection_billing.php returns authoritative balance=3500.00, credit_adjustments=1500.00, zero consistency error'
    );

    $overCreditRefused = false;
    try {
        $walkInSvc->post([
            'student_id' => '17201',
            'billing_id' => '17201',
            'amount_paid' => '4000.00',
            'cash_received' => '4000.00',
            'payment_context' => 'GENERAL_PRIORITY',
            'idempotency_key' => hash('sha256', 'p17b-credit-over'),
            'remarks' => 'Overpayment attempt after OR-03 credit',
        ], $cashierId);
    } catch (Throwable) {
        $overCreditRefused = true;
    }
    p17bAssert($overCreditRefused, 'OR-03 CREDIT Over-Collection Blocked: PHP 4,000.00 walk-in payment refused above authoritative PHP 3,500.00');

    $creditPay = $walkInSvc->post([
        'student_id' => '17201',
        'billing_id' => '17201',
        'amount_paid' => '3500.00',
        'cash_received' => '4000.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17b-credit-exact'),
        'remarks' => 'Exact payment after OR-03 credit',
    ], $cashierId);
    $b1After = $payPdo->query('SELECT remaining_balance, billing_status FROM billing WHERE billing_id = 17201')->fetch(PDO::FETCH_ASSOC);
    $rm1After = $readModel->billingSummary(17201);
    p17bAssert(
        ($creditPay['payment_id'] ?? 0) > 0
            && ($b1After['remaining_balance'] ?? null) === '0.00'
            && ($b1After['billing_status'] ?? null) === 'Paid'
            && ($rm1After['outstanding_balance_centavos'] ?? -1) === 0,
        'OR-03 CREDIT Settlement: PHP 3,500.00 walk-in settles billing.remaining_balance=0.00, billing_status=Paid, and ReadModel outstanding=0'
    );

    // ========================================================================
    // TEST 2: OR-03 DEBIT End-to-End (PHP 2,000.00 + PHP 500.00 = PHP 2,500.00)
    // ========================================================================
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17202, 517202, 'S2026017202', 'Mabini, Apolinario', 'BSCS', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17202, 17202, 17212, 'Enrollment', '2026-2027', '1st', '2000.00', '0.00', '2000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17202, 17202, 17201, 'Miscellaneous Assessment', 'Enrollment', '2000.00', '0.00', '2000.00', 'Unpaid')");

    $reqDebit = $corrSvc->submitAmountChange(17202, $officerId, 'Officer Batch2', '2500.00', 'Added lab surcharge adjustment', 'MEMO-DR-17B-2', 'evidence/dr-17b-2.pdf');
    $corrSvc->decide((int) $reqDebit['correction_request_id'], $managerId, 'Manager Batch2', 'approve', 'Verified debit surcharge');
    $corrSvc->postApprovedAdjustment((int) $reqDebit['correction_request_id'], $managerId, 'Manager Batch2');

    $fetchDebit = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017202');
    $fdBody = $fetchDebit['body'] ?? [];
    p17bAssert(
        $fetchDebit['status'] === 200
            && ($fdBody['success'] ?? false) === true
            && ($fdBody['balance'] ?? null) === '2500.00'
            && ($fdBody['authoritative_summary']['debit_adjustments'] ?? null) === '500.00'
            && ($fdBody['breakdown']['has_error'] ?? true) === false,
        'OR-03 DEBIT Lookup: fetch_collection_billing.php returns authoritative balance=2500.00, debit_adjustments=500.00'
    );

    $debitPay = $walkInSvc->post([
        'student_id' => '17202',
        'billing_id' => '17202',
        'amount_paid' => '2500.00',
        'cash_received' => '2500.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17b-debit-exact'),
        'remarks' => 'Full collection including OR-03 DEBIT',
    ], $cashierId);
    $b2After = $payPdo->query('SELECT remaining_balance, billing_status FROM billing WHERE billing_id = 17202')->fetch(PDO::FETCH_ASSOC);
    $rm2After = $readModel->billingSummary(17202);
    p17bAssert(
        ($debitPay['payment_id'] ?? 0) > 0
            && ($b2After['remaining_balance'] ?? null) === '0.00'
            && ($b2After['billing_status'] ?? null) === 'Paid'
            && ($rm2After['outstanding_balance_centavos'] ?? -1) === 0,
        'OR-03 DEBIT Settlement (Stage F Trigger): PHP 2,500.00 walk-in allowed cleanly, billing.remaining_balance=0.00, billing_status=Paid'
    );

    $extraAfterDebitRefused = false;
    try {
        $walkInSvc->post([
            'student_id' => '17202',
            'billing_id' => '17202',
            'amount_paid' => '1.00',
            'cash_received' => '1.00',
            'payment_context' => 'GENERAL_PRIORITY',
            'idempotency_key' => hash('sha256', 'p17b-debit-extra-1'),
            'remarks' => 'Extra peso after full settlement',
        ], $cashierId);
    } catch (Throwable) {
        $extraAfterDebitRefused = true;
    }
    p17bAssert($extraAfterDebitRefused, 'OR-03 DEBIT Post-Settlement Guard: Attempting another PHP 1.00 after settling PHP 2,500.00 is REFUSED');

    // Post-payment OR-03 DEBIT on an already-Paid billing item (PHP 1,000 paid -> +PHP 400 DEBIT -> collect PHP 400)
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17205, 517205, 'S2026017205', 'Silang, Gabriela', 'BSA', '4', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17205, 17205, 17212, 'Enrollment', '2026-2027', '1st', '1000.00', '0.00', '1000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17205, 17205, 17201, 'Miscellaneous Assessment', 'Enrollment', '1000.00', '0.00', '1000.00', 'Unpaid')");
    $walkInSvc->post([
        'student_id' => '17205',
        'billing_id' => '17205',
        'amount_paid' => '1000.00',
        'cash_received' => '1000.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17b-paid-initial'),
        'remarks' => 'Initial full payment',
    ], $cashierId);
    $reqPostDebit = $corrSvc->submitAmountChange(17205, $officerId, 'Officer Batch2', '1400.00', 'Post-settlement debit fee', 'MEMO-DR-17B-5', 'evidence/dr-17b-5.pdf');
    $corrSvc->decide((int) $reqPostDebit['correction_request_id'], $managerId, 'Manager Batch2', 'approve', 'Verified post-settlement debit');
    $corrSvc->postApprovedAdjustment((int) $reqPostDebit['correction_request_id'], $managerId, 'Manager Batch2');
    $fetchPostDebit = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017205');
    $walkInSvc->post([
        'student_id' => '17205',
        'billing_id' => '17205',
        'amount_paid' => '400.00',
        'cash_received' => '400.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17b-post-debit-collect'),
        'remarks' => 'Collect post-settlement OR-03 debit',
    ], $cashierId);
    $b5After = $payPdo->query('SELECT remaining_balance, billing_status FROM billing WHERE billing_id = 17205')->fetch(PDO::FETCH_ASSOC);
    p17bAssert(
        ($fetchPostDebit['body']['balance'] ?? null) === '400.00'
            && ($b5After['remaining_balance'] ?? null) === '0.00'
            && ($b5After['billing_status'] ?? null) === 'Paid',
        'OR-03 Post-Payment DEBIT: Previously Paid item (+PHP 400.00 DEBIT) surfaced as balance=400.00 and settled cleanly to 0.00 / Paid'
    );

    // ========================================================================
    // TEST 3: G-3 Credit Application End-to-End (PHP 3,000.00 - PHP 1,000.00 = PHP 2,000.00)
    // ========================================================================
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17203, 517203, 'S2026017203', 'Luna, Antonio', 'BSCE', '3', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17203, 17203, 17212, 'Assessment', '2026-2027', '1st', '3000.00', '0.00', '3000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17203, 17203, 17201, 'Miscellaneous Assessment', 'Assessment', '3000.00', '0.00', '3000.00', 'Unpaid')");

    $creditSvc->recordDeposit(17203, 100000, 'OVERPAYMENT', 'DEP-17B-3', 'Prior term overpayment', $officerId, 'p17b-dep-17203');
    $creditSvc->recordAuthorizedApplication(17203, 100000, 17203, 17203, 'APP-17B-3', 'Apply student credit to assessment', $officerId, $managerId, 'p17b-app-17203');

    $fetchG3 = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017203');
    $fgBody = $fetchG3['body'] ?? [];
    p17bAssert(
        $fetchG3['status'] === 200
            && ($fgBody['success'] ?? false) === true
            && ($fgBody['balance'] ?? null) === '2000.00'
            && ($fgBody['authoritative_summary']['credit_applications'] ?? null) === '1000.00'
            && ($fgBody['breakdown']['has_error'] ?? true) === false,
        'G-3 Credit Application Lookup: fetch_collection_billing.php returns authoritative balance=2000.00, credit_applications=1000.00'
    );

    $overG3Refused = false;
    try {
        $walkInSvc->post([
            'student_id' => '17203',
            'billing_id' => '17203',
            'amount_paid' => '2500.00',
            'cash_received' => '2500.00',
            'payment_context' => 'GENERAL_PRIORITY',
            'idempotency_key' => hash('sha256', 'p17b-g3-over'),
            'remarks' => 'Overpayment attempt after G-3 credit application',
        ], $cashierId);
    } catch (Throwable) {
        $overG3Refused = true;
    }
    p17bAssert($overG3Refused, 'G-3 Over-Collection Blocked: PHP 2,500.00 walk-in refused above authoritative PHP 2,000.00');

    $g3Pay = $walkInSvc->post([
        'student_id' => '17203',
        'billing_id' => '17203',
        'amount_paid' => '2000.00',
        'cash_received' => '2000.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17b-g3-exact'),
        'remarks' => 'Exact payment after G-3 credit application',
    ], $cashierId);
    $b3After = $payPdo->query('SELECT remaining_balance, billing_status FROM billing WHERE billing_id = 17203')->fetch(PDO::FETCH_ASSOC);
    $rm3After = $readModel->billingSummary(17203);
    p17bAssert(
        ($g3Pay['payment_id'] ?? 0) > 0
            && ($b3After['remaining_balance'] ?? null) === '0.00'
            && ($b3After['billing_status'] ?? null) === 'Paid'
            && ($rm3After['outstanding_balance_centavos'] ?? -1) === 0,
        'G-3 Credit Settlement: PHP 2,000.00 settles cleanly to billing.remaining_balance=0.00, billing_status=Paid, ReadModel outstanding=0'
    );

    // ========================================================================
    // TEST 4: Multi-Term Lookup & Cashier Student Name Search
    // ========================================================================
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17204, 517204, 'S2026017204', 'Bonifacio, Andres', 'BSBA', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17241, 17204, 17211, 'Assessment', '2025-2026', '2nd', '1200.00', '0.00', '1200.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17241, 17241, 17201, 'Miscellaneous Assessment', 'Assessment', '1200.00', '0.00', '1200.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17242, 17204, 17212, 'Enrollment', '2026-2027', '1st', '1800.00', '0.00', '1800.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17242, 17242, 17201, 'Miscellaneous Assessment', 'Enrollment', '1800.00', '0.00', '1800.00', 'Unpaid')");

    $mtDefault = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017204');
    $mtd = $mtDefault['body'] ?? [];
    p17bAssert(
        $mtDefault['status'] === 200
            && ($mtd['success'] ?? false) === true
            && is_array($mtd['unpaid_billings'] ?? null)
            && count($mtd['unpaid_billings']) === 2
            && (int) ($mtd['billing_id'] ?? 0) === 17242
            && ($mtd['term_status'] ?? null) === 'OPEN'
            && ($mtd['balance'] ?? null) === '1800.00'
            && ($mtd['enrollment_scope_remaining'] ?? null) === '1800.00'
            && ($mtd['enrollment_minimum'] ?? null) === '1000.00',
        'Multi-Term Default: returns 2 unpaid_billings, defaults to OPEN 2026-2027 1st (1800.00) with enrollment_minimum=1000.00'
    );

    $mtSwitch = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017204&billing_id=17241');
    $mts = $mtSwitch['body'] ?? [];
    p17bAssert(
        $mtSwitch['status'] === 200
            && ($mts['success'] ?? false) === true
            && (int) ($mts['billing_id'] ?? 0) === 17241
            && ($mts['academic_year'] ?? null) === '2025-2026'
            && ($mts['semester'] ?? null) === '2nd'
            && ($mts['term_status'] ?? null) === 'CLOSED'
            && ($mts['balance'] ?? null) === '1200.00',
        'Multi-Term Switch: ?billing_id=17241 switches cleanly to CLOSED 2025-2026 2nd billing (1200.00)'
    );

    // Revoke payment.cashier_dashboard while keeping payment.collection=1 -> Cashier name search MUST STILL SUCCEED!
    $corePdo->exec("UPDATE role_permissions SET granted = 0 WHERE role_key = 'cashier' AND module_key = 'payment.cashier_dashboard'");
    $nameSearch = $cgiGet('/modules/payment/api/cashier-student-search.php', 'q=Bonifacio');
    $nsBody = $nameSearch['body'] ?? [];
    p17bAssert(
        $nameSearch['status'] === 200
            && ($nsBody['success'] ?? false) === true
            && count($nsBody['students'] ?? []) === 1
            && ($nsBody['students'][0]['student_number'] ?? null) === 'S2026017204',
        'Name Search RBAC (P1-3): cashier-student-search.php allows payment.collection without payment.cashier_dashboard and finds student by name'
    );
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    } catch (Throwable) {
    }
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

echo "\nPhase 17B Cashier Batch 2 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
