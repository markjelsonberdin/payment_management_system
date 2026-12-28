<?php
declare(strict_types=1);

/**
 * Phase 17D (Cashier Portal Hardening — Batch 4) Full Cross-Portal Real-Time E2E Regression Suite:
 *
 * Verifies:
 *  1. Whole-Cashier Static Guardrails:
 *     - `modules/payment/pages/cashier/dashboard.php` renders `#cashierQuickActions`, net-of-voids disclosure,
 *       status pill tones (`Partially Refunded` -> `is-warning`, `Voided / Refunded` -> `is-danger`),
 *       Gross/Refunded subline, `SMS2MoneyFormat.formatDecimal` + `SMS2MoneyFormat.toCentavos`,
 *       zero `(float)` / `floatval()`, and zero legacy light-only classes (`bg-white`, `bg-light`,
 *       `text-dark`, `btn-light`, `table-light`, `alert alert-`, `fas fa-`).
 *     - Zero `(float)` / `floatval()` across ALL modified Cashier PHP files across Batches 1-4.
 *  2. Cross-Portal Real-Time Flow 1 (Fee Setup -> Officer Billing -> OR-03 DEBIT + CREDIT -> Cashier Walk-In
 *     -> Real-Time Student & Officer Balance):
 *     - Seed OPEN term (`2026-2027 1st`), student, PHP 4,000.00 billing (Item 1 PHP 2,000.00 + Item 2 PHP 2,000.00).
 *     - Post Manager-approved OR-03 DEBIT (+PHP 500.00 on Item 2 -> PHP 4,500.00 authoritative) and
 *       Manager-approved OR-03 CREDIT (-PHP 1,000.00 on Item 1 -> PHP 3,500.00 authoritative net).
 *     - Live HTTP `fetch_collection_billing.php` (as Cashier) returns `balance === '3500.00'`.
 *     - Post Cashier walk-in payment of PHP 3,500.00 via `CashierWalkInPaymentService` -> verify IMMEDIATELY:
 *       * `billing.remaining_balance === '0.00'` and `billing.billing_status === 'Paid'`
 *       * `StudentBalanceReadModelService::billingSummary()` shows `outstanding_balance === '0.00'` & `Paid`
 *       * `BillingService::getBillingData()` (Officer SOA) shows `remaining_balance === '0.00'` & `Paid`.
 *  3. Cross-Portal Real-Time Flow 2 (Admin School Item Config -> Cashier POS -> Low-Stock Alert -> OR-04 Void
 *     -> Cross-Portal Exact Centavo Reconciliation):
 *     - Seed active School Sale variants configured by Accounting Admin (Variant 1: price PHP 250.00,
 *       available_qty=4, low_stock_threshold=2; Variant 2: price PHP 250.00, available_qty=5, low_stock_threshold=2)
 *       and an OPEN Daily Cash Closing shift (`opening_cash = 1000.00`).
 *     - Verify `CashierSchoolSalesCatalogService` returns exact price `'250.00'` and `stock_status === 'IN_STOCK'`.
 *     - Execute Cashier School Sale checkout of 3 total units (Line 1: Variant 1 qty 2 = PHP 500.00;
 *       Line 2: Variant 2 qty 1 = PHP 250.00; gross = PHP 750.00) via `CashSaleService::create()` -> verify IMMEDIATELY:
 *       * Catalog returns Variant 1 `available_qty === 2`, `stock_status === 'LOW_STOCK'`
 *       * Accounting Admin low-stock bell notification exists in `payment_notifications`.
 *     - Manager approves & Cashier executes full-line OR-04 void on Line 2 (PHP 250.00 -> net = PHP 500.00).
 *     - Verify EXACT CENTAVO RECONCILIATION across ALL 4 portals/surfaces simultaneously:
 *       * Live HTTP `api/cashier-dashboard-data.php`: `kpis.sales === '500.00'`, `kpis.academic === '3500.00'`,
 *         `kpis.total_cash === '4000.00'`, recent school sale row `total === '500.00'`, `gross_total === '750.00'`,
 *         `refunded_total === '250.00'`, `status === 'Partially Refunded'`
 *       * `CashierHistoryExportService`: school sale row net `'500.00'` & `'Partially Refunded'`
 *       * `SchoolSalesDailyClosingService::listClosings()`: OPEN shift `live_expected_cash === '1500.00'` (1000+750-250)
 *       * `AccountingReportingPageService::loadForDashboard()`: `school_sales.total === '500.00'`!
 *     - Live HTTP `pages/cashier/dashboard.php` renders HTTP 200 with `#cashierQuickActions` and permission-gated links.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p17d_core_test` and `p17d_pay_test` (dropped in `finally`).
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
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierWalkInPaymentService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSchoolSalesCatalogService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryAlertService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierHistoryExportService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesDailyClosingService.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php';

$pass = 0;
$fail = 0;
function p17dAssert(bool $cond, string $label): void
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
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 17D live endpoint tests.');
}

// ============================================================================
// PART 1: Whole-Cashier Static Guardrails (Dashboard Polish + Zero-Float B1-B4)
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

$dashPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/cashier/dashboard.php');
p17dAssert(
    str_contains($dashPhp, 'id="cashierQuickActions"')
        && str_contains($dashPhp, 'paymentEffectivePermission(')
        && str_contains($dashPhp, 'Collect Academic Payment')
        && str_contains($dashPhp, 'School Sales POS')
        && str_contains($dashPhp, 'Daily Cash Closing')
        && str_contains($dashPhp, 'Voids &amp; Credit Refunds')
        && str_contains($dashPhp, 'Transaction History'),
    'Dashboard Quick Actions Static: #cashierQuickActions present with permission-gated links'
);
p17dAssert(
    stripos($dashPhp, 'net of approved voids') !== false
        && str_contains($dashPhp, "'Partially Refunded'")
        && str_contains($dashPhp, 'is-warning')
        && str_contains($dashPhp, "'Voided / Refunded'")
        && str_contains($dashPhp, 'is-danger')
        && str_contains($dashPhp, 'Gross ')
        && str_contains($dashPhp, 'Refunded '),
    'Dashboard Net-of-Voids & Status Pill Static: disclosure text, is-warning/is-danger pill tones, and Gross/Refunded subline present'
);
p17dAssert(
    str_contains($dashPhp, "money=v=>'₱'+window.SMS2MoneyFormat.formatDecimal")
        && str_contains($dashPhp, 'SMS2MoneyFormat.toCentavos')
        && !str_contains($dashPhp, 'Number(v||0).toLocaleString')
        && !str_contains($dashPhp, 'Number(efficiency.percentage).toLocaleString')
        && !str_contains($dashPhp, '.toFixed('),
    'Dashboard Exact-Centavo JS Static: money formatter uses SMS2MoneyFormat.formatDecimal & toCentavos with zero float money formatting'
);
p17dAssert(
    !str_contains($dashPhp, 'bg-white')
        && !str_contains($dashPhp, 'bg-light')
        && !str_contains($dashPhp, 'text-dark')
        && !str_contains($dashPhp, 'btn-light')
        && !str_contains($dashPhp, 'table-light')
        && !str_contains($dashPhp, 'alert alert-')
        && !str_contains($dashPhp, 'fas fa-'),
    'Dashboard Dark-Mode & Theme Safety Static: zero bg-white/bg-light/text-dark/btn-light/table-light/alert alert-/fas fa-'
);

// Zero (float) / floatval() across ALL modified Cashier PHP files across Batches 1-4
$allCashierBatchFiles = [
    'modules/payment/api/cashier-dashboard-data.php',
    'modules/payment/api/fetch_collection_billing.php',
    'modules/payment/api/cashier-student-search.php',
    'modules/payment/api/cashier/school-sales-daily-closing.php',
    'modules/payment/api/cashier/school-sale-voids.php',
    'modules/payment/includes/CashierHistoryExportService.php',
    'modules/payment/includes/SimpleXlsxWriter.php',
    'modules/payment/includes/SchoolSalesDailyClosingService.php',
    'modules/payment/includes/CashierSaleVoidService.php',
    'modules/payment/includes/PaymentNotificationService.php',
    'modules/payment/includes/CashierSchoolSalesCatalogService.php',
    'modules/payment/pages/cashier/dashboard.php',
    'modules/payment/pages/cashier/payment-collection-portal.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/pages/cashier/print-receipt.php',
];
$floatViolations = [];
foreach ($allCashierBatchFiles as $rel) {
    $code = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    if (preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code)) {
        $floatViolations[] = $rel;
    }
}
p17dAssert(
    $floatViolations === [],
    'Zero-Float Batches 1-4 Static: zero (float) casts or floatval() across all 16 modified Cashier PHP files'
        . ($floatViolations ? ' (found in: ' . implode(', ', $floatViolations) . ')' : '')
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI Full Cross-Portal Real-Time E2E
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p17d_core_test';
$payDb = 'p17d_pay_test';
$sessDir = sys_get_temp_dir() . '/p17d-cgi-' . bin2hex(random_bytes(8));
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

    // Ensure Phase 2D OR-03 columns/enums/CHECK constraint are present on disposable test DB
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

    // Seed cross-portal actors: Cashier, Accounting Officer, Accounting Admin, Accounting Manager
    $cashierId = 9917401;
    $officerId = 9917402;
    $adminId   = 9917403;
    $managerId = 9917404;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $insUser = $corePdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    $insUser->execute([$cashierId, 'p17d-cashier', 'p17d-c@example.invalid', $pwdHash, 'Cashier E2E', 'cashier']);
    $insUser->execute([$officerId, 'p17d-officer', 'p17d-o@example.invalid', $pwdHash, 'Officer E2E', 'accounting_officer']);
    $insUser->execute([$adminId,   'p17d-admin',   'p17d-a@example.invalid', $pwdHash, 'Admin E2E',   'accounting_admin']);
    $insUser->execute([$managerId, 'p17d-manager', 'p17d-m@example.invalid', $pwdHash, 'Manager E2E', 'accounting_manager']);

    foreach (['payment.cashier_dashboard', 'payment.collection', 'payment.school_sales', 'payment.walkin_history', 'cashier.void.request', 'cashier.void.execute'] as $perm) {
        $corePdo->prepare("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', ?, 1) ON DUPLICATE KEY UPDATE granted = 1")->execute([$perm]);
    }

    $cgiGet = static function (string $apiRelPath, string $queryString = '', string $accept = 'application/json') use ($cgi, $sessDir, $cashierId, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $sessionData = [
            'user_id' => $cashierId,
            'user_name' => 'Cashier E2E',
            'full_name' => 'Cashier E2E',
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
            'SERVER_SOFTWARE' => 'p17d-cgi',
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
            'REMOTE_PORT' => '50174',
            'HTTP_ACCEPT' => $accept,
            'HTTP_USER_AGENT' => 'P17D E2E Regression Runner',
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
            'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => 'true',
            'PAYMENT_SCHOOL_SALES_VOID_ENABLED' => 'true',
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

    // ========================================================================
    // FLOW 1: Fee Setup -> Officer Billing -> OR-03 DEBIT+CREDIT -> Cashier Walk-In
    //         -> Immediate Real-Time Student & Officer Balance Sync
    // ========================================================================
    $payPdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (17401, '2026-2027', '2026-08-01', '2027-05-31', {$managerId})");
    $payPdo->exec(
        "INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
         VALUES (17411, 17401, '1st', 'AY 2026-2027 1st Sem', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', {$managerId}, {$managerId})"
    );
    $payPdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Laboratory', 2, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount, is_required, status) VALUES (17401, 1, 'Tuition Assessment', '2000.00', 1, 'Active'), (17402, 2, 'Computer Laboratory Fee', '2000.00', 1, 'Active')");

    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17401, 517401, 'S2026017401', 'Dela Cruz, Clara Isabel', 'BSIT', '3', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17401, 17401, 17411, 'Enrollment', '2026-2027', '1st', '4000.00', '0.00', '4000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17401, 17401, 17401, 'Tuition Assessment', 'Enrollment', '2000.00', '0.00', '2000.00', 'Unpaid'), (17402, 17401, 17402, 'Computer Laboratory Fee', 'Enrollment', '2000.00', '0.00', '2000.00', 'Unpaid')");

    $corrSvc = new BillingCorrectionRequestService($payPdo);
    $readModel = new StudentBalanceReadModelService($payPdo);
    $billingSvc = new BillingService($payPdo);
    $walkInSvc = new CashierWalkInPaymentService($payPdo);

    // 1a. Post Manager-approved OR-03 DEBIT (+PHP 500.00 on Item 2 -> PHP 4,500.00 authoritative)
    $debitReq = $corrSvc->submitAmountChange(17402, $officerId, 'Officer E2E', '2500.00', 'Added hardware lab module surcharge', 'MEMO-DR-17D-1', 'evidence/dr-17d-1.pdf');
    $corrSvc->decide((int) $debitReq['correction_request_id'], $managerId, 'Manager E2E', 'approve', 'Verified lab surcharge');
    $corrSvc->postApprovedAdjustment((int) $debitReq['correction_request_id'], $managerId, 'Manager E2E');
    $midReadModel = $readModel->billingSummary(17401);
    p17dAssert(
        ($midReadModel['outstanding_balance'] ?? null) === '4500.00',
        'Flow 1 (OR-03 DEBIT): ReadModel authoritative balance immediately rises from 4000.00 to 4500.00'
    );

    // 1b. Post Manager-approved OR-03 CREDIT (-PHP 1,000.00 on Item 1 -> PHP 3,500.00 authoritative net)
    $creditReq = $corrSvc->submitAmountChange(17401, $officerId, 'Officer E2E', '1000.00', 'Dean academic grant reduction', 'MEMO-CR-17D-1', 'evidence/cr-17d-1.pdf');
    $corrSvc->decide((int) $creditReq['correction_request_id'], $managerId, 'Manager E2E', 'approve', 'Verified academic grant');
    $corrSvc->postApprovedAdjustment((int) $creditReq['correction_request_id'], $managerId, 'Manager E2E');

    // 1c. Live HTTP fetch_collection_billing.php as Cashier returns exact net 3500.00
    $fetchRes = $cgiGet('/modules/payment/api/fetch_collection_billing.php', 'student_number=S2026017401');
    $fetchBody = $fetchRes['body'] ?? [];
    p17dAssert(
        $fetchRes['status'] === 200
            && ($fetchBody['success'] ?? false) === true
            && ($fetchBody['balance'] ?? null) === '3500.00'
            && ($fetchBody['authoritative_summary']['debit_adjustments'] ?? null) === '500.00'
            && ($fetchBody['authoritative_summary']['credit_adjustments'] ?? null) === '1000.00'
            && ($fetchBody['breakdown']['has_error'] ?? true) === false,
        'Flow 1 (Cashier Lookup): Live HTTP fetch_collection_billing.php returns authoritative balance=3500.00 (4000 + 500 DEBIT - 1000 CREDIT)'
    );

    // 1d. Cashier posts walk-in cash payment of PHP 3,500.00 -> verify real-time sync across Billing, Student ReadModel, and Officer SOA
    $walkInPay = $walkInSvc->post([
        'student_id' => '17401',
        'billing_id' => '17401',
        'amount_paid' => '3500.00',
        'cash_received' => '4000.00',
        'payment_context' => 'GENERAL_PRIORITY',
        'idempotency_key' => hash('sha256', 'p17d-flow1-walkin-3500'),
        'remarks' => 'Flow 1 full settlement after OR-03 DEBIT+CREDIT',
    ], $cashierId);
    $walkInPayId = (int) ($walkInPay['payment_id'] ?? 0);

    // Pin verified_at to current PHT minute - 15s so it falls strictly inside today's reporting window
    $nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $todayDateStr = $nowPht->format('Y-m-d');
    $walkInTsStr = $nowPht->modify('-15 seconds')->format('Y-m-d H:i:s');
    $payPdo->prepare('UPDATE payments SET verified_at = ? WHERE payment_id = ?')->execute([$walkInTsStr, $walkInPayId]);

    $billingRowAfter = $payPdo->query('SELECT remaining_balance, billing_status FROM billing WHERE billing_id = 17401')->fetch(PDO::FETCH_ASSOC);
    $studentSummaryAfter = $readModel->billingSummary(17401);
    $officerSoaAfter = $billingSvc->getBillingData(17401);

    p17dAssert(
        $walkInPayId > 0
            && ($billingRowAfter['remaining_balance'] ?? null) === '0.00'
            && ($billingRowAfter['billing_status'] ?? null) === 'Paid'
            && ($studentSummaryAfter['outstanding_balance'] ?? null) === '0.00'
            && ($studentSummaryAfter['outstanding_balance_centavos'] ?? -1) === 0
            && ($studentSummaryAfter['billing_status'] ?? null) === 'Paid'
            && ($officerSoaAfter['remaining_balance'] ?? null) === '0.00'
            && ($officerSoaAfter['outstanding_balance'] ?? null) === '0.00'
            && ($officerSoaAfter['billing_status'] ?? null) === 'Paid'
            && ($officerSoaAfter['summary']['outstanding_balance'] ?? null) === '0.00',
        'Flow 1 (Real-Time Cross-Portal Sync): Cashier PHP 3,500.00 payment immediately sets billing, Student ReadModel, and Officer SOA to 0.00 / Paid'
    );

    // ========================================================================
    // FLOW 2: Admin School Item Config -> Cashier POS -> Low-Stock Alert
    //         -> OR-04 Void -> 4-Surface Exact Centavo Reconciliation
    // ========================================================================
    $payPdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $typeId = (int) $payPdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();
    $payPdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, status, sort_order, created_by) VALUES ('UNIFORMS_P17D', 'Uniforms', 'Active', 10, ?)")->execute([$adminId]);
    $catId = (int) $payPdo->lastInsertId();

    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'PE-POLO-17D', 'PE Polo Shirt', 'ALL', 'Active', ?)")->execute([$catId, $typeId, $adminId]);
    $itemId = (int) $payPdo->lastInsertId();

    // Variant 1: price=250.00, available_qty=4, low_stock_threshold=2 (IN_STOCK -> qty 2 sold -> 2 = LOW_STOCK!)
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'PE-M-17D', 'Medium', 'SKU-PE-M-17D', 'M', 1, 'Active', ?)")->execute([$itemId, $adminId]);
    $var1Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '250.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var1Id, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 4, 2, ?)")->execute([$var1Id, $adminId]);

    // Variant 2: price=250.00, available_qty=5, low_stock_threshold=2 (IN_STOCK -> qty 1 sold -> Line 2 voided for PHP 250.00!)
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'PE-S-17D', 'Small', 'SKU-PE-S-17D', 'S', 2, 'Active', ?)")->execute([$itemId, $adminId]);
    $var2Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '250.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var2Id, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 5, 2, ?)")->execute([$var2Id, $adminId]);

    // Open Daily Cash Closing shift with opening_cash = PHP 1,000.00
    $closingSvc = new SchoolSalesDailyClosingService($payPdo);
    $openShift = $closingSvc->openShift($todayDateStr, $cashierId, '1000.00');
    $closingId = (int) ($openShift['closing_id'] ?? 0);
    p17dAssert($closingId > 0 && ($openShift['opening_cash'] ?? null) === '1000.00', 'Flow 2 (Shift Open): OPEN Daily Cash Closing shift created with opening_cash=1000.00');

    // Verify catalog BEFORE checkout
    $catalogSvc = new CashierSchoolSalesCatalogService($payPdo);
    $beforeCat = $catalogSvc->listSellableItems(17401);
    $beforeVars = [];
    foreach ($beforeCat['items'][0]['variants'] ?? [] as $v) {
        $beforeVars[(int) $v['variant_id']] = $v;
    }
    p17dAssert(
        ($beforeVars[$var1Id]['current_price']['amount'] ?? null) === '250.00'
            && ($beforeVars[$var1Id]['inventory']['available_qty'] ?? null) === 4
            && ($beforeVars[$var1Id]['inventory']['stock_status'] ?? null) === 'IN_STOCK'
            && ($beforeVars[$var2Id]['current_price']['amount'] ?? null) === '250.00'
            && ($beforeVars[$var2Id]['inventory']['available_qty'] ?? null) === 5
            && ($beforeVars[$var2Id]['inventory']['stock_status'] ?? null) === 'IN_STOCK',
        'Flow 2 (Admin Config -> Cashier Catalog): Catalog reflects Admin price=250.00 and IN_STOCK inventory'
    );

    // Execute Cashier School Sale checkout: Line 1 = Variant 1 qty 2 (PHP 500.00), Line 2 = Variant 2 qty 1 (PHP 250.00) -> Total PHP 750.00 (3 units)
    $saleSvc = new CashSaleService($payPdo, $corePdo);
    $sale = $saleSvc->create(
        17401,
        $cashierId,
        [
            ['sale_variant_id' => $var1Id, 'quantity' => 2],
            ['sale_variant_id' => $var2Id, 'quantity' => 1],
        ],
        '1000.00',
        'Flow 2 2-line school sale (3 units total)',
        'p17d-flow2-sale-0001'
    );
    $saleId = (int) ($sale['cash_sale_id'] ?? 0);
    $saleTsStr = $nowPht->modify('-10 seconds')->format('Y-m-d H:i:s');
    $payPdo->prepare('UPDATE cash_sales SET sold_at = ? WHERE cash_sale_id = ?')->execute([$saleTsStr, $saleId]);
    p17dAssert($saleId > 0 && ($sale['total'] ?? null) === '750.00' && ($sale['change'] ?? null) === '250.00', 'Flow 2 (POS Checkout): CashSaleService::create() completed 2-line sale (750.00, change 250.00)');

    // Verify IMMEDIATE stock drop to LOW_STOCK (qty 2) and Accounting Admin low-stock bell notification
    $afterCat = $catalogSvc->listSellableItems(17401);
    $afterVars = [];
    foreach ($afterCat['items'][0]['variants'] ?? [] as $v) {
        $afterVars[(int) $v['variant_id']] = $v;
    }
    $notifStmt = $payPdo->prepare("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = ? AND event_key LIKE ?");
    $notifStmt->execute([$adminId, "ss-inv-alert:{$var1Id}:%"]);
    $adminLowStockNotifCount = (int) $notifStmt->fetchColumn();
    p17dAssert(
        ($afterVars[$var1Id]['inventory']['available_qty'] ?? null) === 2
            && ($afterVars[$var1Id]['inventory']['stock_status'] ?? null) === 'LOW_STOCK'
            && $adminLowStockNotifCount >= 1,
        'Flow 2 (Real-Time Stock & Admin Alert): Catalog immediately drops to available_qty=2 (LOW_STOCK) and Admin notification created in payment_notifications'
    );

    // Manager approves & Cashier executes OR-04 void on Line 2 (Variant 2, qty 1 = PHP 250.00 -> net = PHP 500.00)
    $line2Id = (int) $payPdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$saleId} AND sale_variant_id = {$var2Id} LIMIT 1")->fetchColumn();
    $voidSvc = new CashierSaleVoidService($payPdo, new PaymentAuditOutboxService($payPdo));
    $voidReq = $voidSvc->request($line2Id, $cashierId, 'Student returned Size Small shirt', ['user_id' => $cashierId, 'role_key' => 'cashier']);
    $voidSvc->decide((int) $voidReq['request_id'], $managerId, true, 'Approved line reversal', ['user_id' => $managerId, 'role_key' => 'accounting_manager']);
    $voidExec = $voidSvc->execute((int) $voidReq['request_id'], $cashierId, ['user_id' => $cashierId, 'role_key' => 'cashier']);
    $voidId = (int) ($voidExec['cashier_sale_void_id'] ?? 0);
    $payPdo->prepare('UPDATE cashier_sale_voids SET completed_at = ? WHERE cashier_sale_void_id = ?')->execute([$saleTsStr, $voidId]);
    p17dAssert($voidId > 0, 'Flow 2 (OR-04 Void): Manager-approved & Cashier-executed Line 2 void (PHP 250.00 -> net PHP 500.00)');

    // ------------------------------------------------------------------------
    // 4-SURFACE EXACT CENTAVO RECONCILIATION
    // ------------------------------------------------------------------------
    // Surface 1: Live HTTP api/cashier-dashboard-data.php
    $dashApiRes = $cgiGet('/modules/payment/api/cashier-dashboard-data.php', 'period=today');
    $dashBody = $dashApiRes['body'] ?? [];
    $recentSaleRow = null;
    foreach ($dashBody['recent_transactions'] ?? [] as $rt) {
        if (($rt['transaction_type'] ?? '') === 'School Sale') {
            $recentSaleRow = $rt;
            break;
        }
    }
    p17dAssert(
        $dashApiRes['status'] === 200
            && ($dashBody['ok'] ?? false) === true
            && ($dashBody['kpis']['academic'] ?? null) === '3500.00'
            && ($dashBody['kpis']['sales'] ?? null) === '500.00'
            && ($dashBody['kpis']['total_cash'] ?? null) === '4000.00'
            && $recentSaleRow !== null
            && ($recentSaleRow['total'] ?? null) === '500.00'
            && ($recentSaleRow['gross_total'] ?? null) === '750.00'
            && ($recentSaleRow['refunded_total'] ?? null) === '250.00'
            && ($recentSaleRow['status'] ?? null) === 'Partially Refunded',
        'Reconciliation Surface 1 (Cashier Dashboard API): kpis.sales=500.00, academic=3500.00, total_cash=4000.00, recent sale=(500.00 net, 750.00 gross, 250.00 refunded, Partially Refunded)'
    );

    // Surface 2: CashierHistoryExportService
    $exportSvc = new CashierHistoryExportService($payPdo, $cashierId);
    $exportRows = $exportSvc->cursor(['date_range' => 'today'])->fetchAll(PDO::FETCH_ASSOC);
    $exportSaleRow = null;
    $exportAcademicRow = null;
    foreach ($exportRows as $er) {
        if (($er['transaction_type'] ?? '') === 'School Sale') {
            $exportSaleRow = $er;
        } elseif (($er['transaction_type'] ?? '') === 'Academic Payment') {
            $exportAcademicRow = $er;
        }
    }
    p17dAssert(
        count($exportRows) === 2
            && $exportAcademicRow !== null
            && (string) ($exportAcademicRow['total'] ?? '') === '3500.00'
            && $exportSaleRow !== null
            && (string) ($exportSaleRow['total'] ?? '') === '500.00'
            && (string) ($exportSaleRow['status'] ?? '') === 'Partially Refunded',
        'Reconciliation Surface 2 (CashierHistoryExportService): academic=3500.00 & school sale net=500.00 (Partially Refunded)'
    );

    // Surface 3: SchoolSalesDailyClosingService::listClosings() OPEN shift
    $openClosings = $closingSvc->listClosings('OPEN', 10, $cashierId);
    p17dAssert(
        count($openClosings) === 1
            && (int) ($openClosings[0]['closing_id'] ?? 0) === $closingId
            && ($openClosings[0]['live_expected_cash'] ?? null) === '1500.00'
            && ($openClosings[0]['live_cash_sales_total'] ?? null) === '750.00'
            && ($openClosings[0]['live_approved_refunds_total'] ?? null) === '250.00',
        'Reconciliation Surface 3 (Daily Cash Closing): OPEN shift live_expected_cash=1500.00 (1000.00 + 750.00 - 250.00)'
    );

    // Surface 4: AccountingReportingPageService (Manager/Officer Reporting Dashboard)
    $reportSvc = new AccountingReportingPageService($payPdo);
    $reportData = $reportSvc->loadForDashboard([
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'period' => 'today',
    ]);
    p17dAssert(
        ($reportData['school_sales']['total'] ?? null) === '500.00'
            && (int) ($reportData['school_sales']['units'] ?? -1) === 2,
        'Reconciliation Surface 4 (AccountingReportingPageService): Manager/Officer school_sales.total=500.00 & units=2'
    );

    // Live HTTP Dashboard HTML Render check (Quick Actions + Net-of-Voids + Status Pills)
    $dashPageRes = $cgiGet('/modules/payment/pages/cashier/dashboard.php', 'period=today', 'text/html');
    $dashPageHtml = $dashPageRes['raw'];
    p17dAssert(
        $dashPageRes['status'] === 200
            && str_contains($dashPageHtml, 'id="cashierQuickActions"')
            && str_contains($dashPageHtml, 'Collect Academic Payment')
            && str_contains($dashPageHtml, 'School Sales POS')
            && str_contains($dashPageHtml, 'Daily Cash Closing')
            && str_contains($dashPageHtml, 'Voids &amp; Credit Refunds')
            && str_contains($dashPageHtml, 'Transaction History')
            && stripos($dashPageHtml, 'Net of approved voids') !== false,
        'Live HTTP pages/cashier/dashboard.php renders HTTP 200 with permission-gated #cashierQuickActions & net-of-voids disclosure'
    );

    // Revoke void permissions -> Quick Actions strip must omit "Voids & Credit Refunds" while keeping permitted links
    $corePdo->exec("UPDATE role_permissions SET granted = 0 WHERE role_key = 'cashier' AND module_key IN ('cashier.void.request','cashier.void.execute')");
    $dashRestrictedRes = $cgiGet('/modules/payment/pages/cashier/dashboard.php', 'period=today', 'text/html');
    $dashRestrictedHtml = $dashRestrictedRes['raw'];
    p17dAssert(
        $dashRestrictedRes['status'] === 200
            && str_contains($dashRestrictedHtml, 'id="cashierQuickActions"')
            && str_contains($dashRestrictedHtml, 'Collect Academic Payment')
            && !str_contains($dashRestrictedHtml, 'Voids &amp; Credit Refunds'),
        'Live HTTP Dashboard Quick Actions RBAC: revoking void permissions hides Voids & Credit Refunds button'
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

echo "\nPhase 17D Cashier Batch 4 Cross-Portal E2E Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
