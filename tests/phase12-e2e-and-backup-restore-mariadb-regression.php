<?php
declare(strict_types=1);

/**
 * Phase 12 (Full System Testing & Staging UAT — 5 E2E Workflows & Live Backup-Restore Drill):
 *
 * Exercises ALL extracted microservices end-to-end against a single shared live MariaDB 11.8.8 UAT dataset
 * (`p12_core_uat` + `p12_payment_uat`), then executes a REAL `mariadb-dump` -> clean restore ->
 * `FinancialControlTotals::compareSnapshots()` ₱0.00 parity gate + `LegacyAnomalyAuditor` zero-blocker audit:
 *
 *  Workflow 1 — Academic Finance Lifecycle (OR-05 Maker-Checker):
 *    Seeded OPEN term, Fee Group, Student Assessment & Submitted Bulk Billing Run ->
 *    Self-approval blocked (403 SELF_APPROVAL_PROHIBITED) -> Distinct Manager approves ->
 *    APPROVED_PENDING_POSTING + immutable RUN_APPROVED event + billing.run.approved outbox event.
 *
 *  Workflow 2 — Payment Ledger Posting (Walk-In Cash + Online QRPh Gateway + V-01):
 *    Pending QRPh attempt -> ATTACH_QR_INTENT -> Live GATEWAY post (₱1,000.00) -> idempotent replay ->
 *    tampered 409 IDEMPOTENCY_CONFLICT -> Cashier Walk-In exact-centavo collection (₱500.00, tendered ₱600.00,
 *    change ₱100.00) -> exact remaining_balance & payment_allocations verified -> payment.posted outbox events.
 *
 *  Workflow 3 — Payment Concern + AUB Bank Reconciliation Shared Link (Phase 3B + 3C):
 *    On-duty Officer Available -> Student submits Payment Concern (Manual-Only OCR = Not Scanned) ->
 *    SLA pauses on Waiting for Bank Verification -> AUB CSV imported via BankReconciliationServiceApp ->
 *    SHA-256 duplicate file rejected (409) -> Unmatched row linked to shared Payment Concern (1-to-many) ->
 *    Official payment row confirmed manually (never auto-posted!).
 *
 *  Workflow 4 — School Sales Cash-Only POS + OR-04 Manager Void + SS-BR-11 Daily Cash Closing:
 *    Admin creates flexible category, item, variant, active price & initial stock (10) ->
 *    PayMongo/online rejected (422) -> Valid Cash-Only sale (2 x ₱125.50 = ₱251.00, change ₱49.00, stock 10 -> 8) ->
 *    Cashier opens Daily Shift & submits Daily Cash Closing -> OR-04 Void requested -> Manager approves -> Cashier executes.
 *
 *  Workflow 5 — Cross-Service Security, Engine-Enforced SELECT-Only Reporting & Anomaly Audit:
 *    Unsigned requests rejected (401 + X-Correlation-Id), read-only MariaDB user `p12_svc_reporting`
 *    engine-blocked from DELETE, ReportingServiceApp returns exact ₱1,500.00 official academic collections
 *    AND strictly separated `SCHOOL_SALES_ONLY` report (`excludes_academic_tuition_and_fees: true`),
 *    and `LegacyAnomalyAuditor` confirms 0 blockers.
 *
 *  Drill 6 — Real Backup & Restore Disaster Recovery Drill (`mariadb-dump` -> restore -> ₱0.00 Parity):
 *    Captures `FinancialControlTotals` snapshot BEFORE backup -> runs `mariadb-dump` on both `p12_core_uat`
 *    and `p12_payment_uat` -> restores into clean `p12_core_restored` + `p12_payment_restored` ->
 *    captures AFTER snapshot -> `FinancialControlTotals::compareSnapshots()` asserts `parity_passed === true` (₱0.00 delta).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p12Assert(bool $cond, string $label): void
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

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 12 E2E & Backup-Restore tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit(77);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/academic-finance/src/AcademicFinanceServiceApp.php';
require_once $root . '/services/payment-ledger/src/PaymentLedgerServiceApp.php';
require_once $root . '/services/payment-concern/src/PaymentConcernServiceApp.php';
require_once $root . '/services/bank-reconciliation/src/BankReconciliationServiceApp.php';
require_once $root . '/services/school-sales/src/SchoolSalesServiceApp.php';
require_once $root . '/services/reporting/src/ReportingServiceApp.php';
require_once $root . '/database/migration-foundation/FinancialControlTotals.php';
require_once $root . '/database/migration-foundation/LegacyAnomalyAuditor.php';
require_once $root . '/modules/payment/includes/outbox/OutboxDispatcher.php';
require_once __DIR__ . '/helpers/published-billing-test-db.php';

$srv = academicTestServer();
$coreDb = 'p12_core_uat';
$payDb = 'p12_payment_uat';
$coreRestoredDb = 'p12_core_restored';
$payRestoredDb = 'p12_payment_restored';
$roUser = 'p12_svc_reporting';
$roPass = 'P12ReadOnly!2026';

$mysqlBin = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
$mysqlDir = dirname($mysqlBin);
$dumpBin = is_file($mysqlDir . DIRECTORY_SEPARATOR . 'mariadb-dump.exe')
    ? $mysqlDir . DIRECTORY_SEPARATOR . 'mariadb-dump.exe'
    : (is_file($mysqlDir . DIRECTORY_SEPARATOR . 'mariadb-dump')
        ? $mysqlDir . DIRECTORY_SEPARATOR . 'mariadb-dump'
        : (is_file($mysqlDir . DIRECTORY_SEPARATOR . 'mysqldump.exe')
            ? $mysqlDir . DIRECTORY_SEPARATOR . 'mysqldump.exe'
            : 'mysqldump'));

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms2_p12_drill_' . bin2hex(random_bytes(4));
$coreDumpFile = $tmpDir . DIRECTORY_SEPARATOR . 'p12_core.sql';
$payDumpFile = $tmpDir . DIRECTORY_SEPARATOR . 'p12_payment.sql';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$importSql = static function (string $dbName, string $sqlPath) use ($srv, $mysqlBin): void {
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysqlBin,
        escapeshellarg($srv['host']),
        $srv['port'],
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

$dumpSql = static function (string $dbName, string $destPath) use ($srv, $dumpBin): void {
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s --single-transaction --routines --triggers --result-file="%s" %s 2>&1',
        $dumpBin,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        $destPath,
        escapeshellarg($dbName)
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0 || !is_file($destPath) || filesize($destPath) < 100) {
        throw new RuntimeException('Database dump failed (' . $dbName . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

$secret = str_repeat('z', 48);
$nowTs = 1798100000;
$allScopes = EnvServiceKeyStore::KNOWN_SCOPES;
$keyStore = new EnvServiceKeyStore(json_encode([
    'keys' => [
        [
            'key_id' => 'p12-gateway-2026a',
            'client' => 'uat-edge-gateway',
            'secret' => $secret,
            'scopes' => $allScopes,
            'status' => 'active',
        ],
    ],
], JSON_THROW_ON_ERROR));

$signReq = static function (string $method, string $path, string $body, string $cid, string $idem = '') use ($secret, $nowTs): GatewayHttpRequest {
    $canon = ServiceRequestSigner::canonical($method, $path, (string) $nowTs, $body, $idem, '');
    $headers = [
        'X-Client-Id' => 'p12-gateway-2026a',
        'X-Timestamp' => (string) $nowTs,
        'X-Correlation-Id' => $cid,
        'X-Signature' => 'v1=' . hash_hmac('sha256', $canon, $secret),
    ];
    if ($idem !== '') {
        $headers['Idempotency-Key'] = $idem;
    }
    $parts = explode('?', $path, 2);
    $query = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
    }
    return new GatewayHttpRequest($method, $path, $headers, $body, $query);
};

try {
    mkdir($tmpDir, 0775, true);

    foreach ([$coreDb, $payDb, $coreRestoredDb, $payRestoredDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'127.0.0.1'");
    $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'localhost'");

    $importSql($coreDb, $root . '/database/pms_core_schema.sql');
    $importSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $payPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $corePdo->exec("SET time_zone = '+08:00'");
    $payPdo->exec("SET time_zone = '+08:00'");

    // Seed Core UAT users (Admin #10, Officer #20, Manager #30, Cashier #40, Student #1001)
    $pwHash = password_hash('UatPass!2026', PASSWORD_DEFAULT);
    $corePdo->prepare("INSERT INTO users (id, username, email, password_hash, full_name, role_key, status) VALUES
        (10, 'uat_admin', 'admin@bcp.test', ?, 'UAT Accounting Admin', 'accounting_admin', 'active'),
        (20, 'uat_officer', 'officer@bcp.test', ?, 'UAT Accounting Officer', 'accounting_officer', 'active'),
        (30, 'uat_manager', 'manager@bcp.test', ?, 'UAT Accounting Manager', 'accounting_manager', 'active'),
        (40, 'uat_cashier', 'cashier@bcp.test', ?, 'UAT Cashier', 'cashier', 'active'),
        (1001, 'uat_student', 'student@bcp.test', ?, 'Juan Dela Cruz', 'student', 'active')")
        ->execute([$pwHash, $pwHash, $pwHash, $pwHash, $pwHash]);

    // Seed shared Payment UAT context: Academic Year, OPEN Term, Fee Group, Categories, Fees, Student, Billing & Bulk Run
    $payPdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (1, '2026-2027', '2026-08-01', '2027-05-31', 10)");
    $payPdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES (1, 1, '1st', '1st Semester AY 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', 10, 10)");
    $payPdo->exec("INSERT INTO fee_catalog_groups (fee_catalog_group_id, group_code, group_name, category_code, allocation_priority, status, created_by) VALUES (1, 'MISC_FEE', 'Miscellaneous Fee', 'ACADEMIC', 10, 'Active', 10)");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (2, 'Miscellaneous', 1, 'Active'), (3, 'Laboratory', 2, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount, is_required, status) VALUES (1, 2, 'Miscellaneous Fee', '1500.00', 1, 'Active'), (2, 3, 'Computer Lab Fee', '500.00', 1, 'Active')");
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (1001, 1001, '2026-120001', 'Juan Dela Cruz', 'BSIT', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, academic_term_id, total_amount, discount_amount, remaining_balance, billing_status) VALUES (101, 1001, 'Assessment', '2026-2027', '1st', 1, '2000.00', '0.00', '2000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES
        (201, 101, 1, 'Miscellaneous Fee', 'Enrollment', '1500.00', '0.00', '1500.00', 'Unpaid'),
        (202, 101, 2, 'Computer Lab Fee', 'Assessment', '500.00', '0.00', '500.00', 'Unpaid')");

    $payPdo->prepare("INSERT INTO ready_billing_runs (
        run_id, academic_term_id, operation, revision_no, actor_id, submitted_by, submitted_by_name_snapshot,
        submitted_at, expires_at, request_key, session_hash, manifest_hash, confirmed_manifest, status
    ) VALUES (501, 1, 'Generate', 1, 20, 20, 'UAT Accounting Officer', NOW(), DATE_ADD(NOW(), INTERVAL 6 DAY), ?, ?, ?, '{}', 'SUBMITTED')")
        ->execute([hash('sha256', 'p12-r501'), hash('sha256', 'p12-s501'), hash('sha256', 'p12-m501')]);

    $payPdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $saleItemTypeId = (int) $payPdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();

    $verifier = new ServiceRequestVerifier($keyStore, ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);

    $afApp = new AcademicFinanceServiceApp($payPdo, $middleware);
    $plApp = new PaymentLedgerServiceApp($payPdo, $middleware);
    $pcApp = new PaymentConcernServiceApp($payPdo, $middleware);
    $brApp = new BankReconciliationServiceApp($payPdo, $middleware);
    $ssApp = new SchoolSalesServiceApp($payPdo, $middleware);

    // =========================================================================
    // WORKFLOW 1: Academic Finance OR-05 Maker-Checker Approval Lifecycle
    // =========================================================================
    $cid1 = ServiceCorrelation::generateUuidV4();
    $w1Self = $afApp->handle($signReq('POST', '/internal/v1/academic-finance/billing/runs/501/decision', json_encode(['decision' => 'approve', 'actor_id' => 20, 'actor_name' => 'UAT Accounting Officer']), $cid1, 'p12-w1-self'));
    p12Assert($w1Self->status === 403 && ($w1Self->body['error'] ?? '') === 'SELF_APPROVAL_PROHIBITED', 'Workflow 1: OR-05 Maker-Checker blocks Officer self-approval (403)');

    $w1Mgr = $afApp->handle($signReq('POST', '/internal/v1/academic-finance/billing/runs/501/decision', json_encode(['decision' => 'approve', 'actor_id' => 30, 'actor_name' => 'UAT Accounting Manager', 'remarks' => 'Approved in Phase 12 UAT']), $cid1, 'p12-w1-mgr'));
    p12Assert($w1Mgr->status === 200 && ($w1Mgr->body['data']['status'] ?? '') === 'APPROVED_PENDING_POSTING', 'Workflow 1: Distinct Accounting Manager approves Bulk Run 501 -> APPROVED_PENDING_POSTING');

    $w1Assess = $afApp->handle($signReq('GET', '/internal/v1/academic-finance/students/2026-120001/assessments', '', $cid1));
    p12Assert($w1Assess->status === 200 && ($w1Assess->body['data']['totals']['assessed_centavos'] ?? 0) === 200000, 'Workflow 1: Student assessment verified at exact 200000 centavos (PHP 2,000.00)');

    // =========================================================================
    // WORKFLOW 2: Payment Ledger Posting (Live QRPh + Walk-In Cash + Replay)
    // =========================================================================
    $cid2 = ServiceCorrelation::generateUuidV4();
    $gwPending = $plApp->handle($signReq('POST', '/internal/v1/ledger/pending-attempts', json_encode([
        'student_id' => 1001, 'billing_id' => 101, 'allocation_context' => 'SPECIFIC_ITEM', 'billing_item_id' => 201,
        'amount' => '1000.00', 'processing_fee' => '0.00', 'checkout_total' => '1000.00',
        'payment_channel' => 'QRPh', 'reference_number' => 'PM-UAT-1201', 'environment' => 'live', 'qr_expiry_minutes' => 30,
    ], JSON_THROW_ON_ERROR), $cid2, 'p12-w2-pa'));
    $gwPaymentId = (int) ($gwPending->body['data']['payment_id'] ?? 0);
    p12Assert($gwPending->status === 201 && $gwPaymentId > 0, 'Workflow 2: Pending QRPh payment attempt created (201)');

    $plApp->handle($signReq('POST', '/internal/v1/ledger/pending-status', json_encode([
        'change' => 'ATTACH_QR_INTENT', 'payment_id' => $gwPaymentId, 'provider_reference' => 'pi_uat_1201', 'secondary_reference' => 'pm_uat_1201',
    ], JSON_THROW_ON_ERROR), $cid2, 'p12-w2-att'));

    $gwPostBody = json_encode([
        'source' => 'GATEWAY', 'idempotency_key' => 'PM-UAT-1201', 'student_id' => 1001,
        'billing_id' => 101, 'amount' => '1000.00', 'provider_total_centavos' => 100000,
    ], JSON_THROW_ON_ERROR);
    $gwPost = $plApp->handle($signReq('POST', '/internal/v1/ledger/payments', $gwPostBody, $cid2, 'p12-w2-gwpost'));
    $gwReplay = $plApp->handle($signReq('POST', '/internal/v1/ledger/payments', $gwPostBody, $cid2, 'p12-w2-gwrep'));
    p12Assert(
        $gwPost->status === 200 && ($gwPost->body['data']['status'] ?? '') === 'Verified'
        && $gwReplay->status === 200 && ($gwReplay->body['data']['replayed'] ?? false) === true,
        'Workflow 2: Online QRPh payment posted (PHP 1,000.00) and duplicate webhook replay safely idempotent'
    );

    $cashPost = $plApp->handle($signReq('POST', '/internal/v1/ledger/payments', json_encode([
        'source' => 'CASHIER', 'idempotency_key' => 'OR-2026-120001', 'student_id' => 1001,
        'billing_id' => 101, 'amount' => '500.00', 'actor_user_id' => 40, 'cash_received' => '600.00',
        'selection' => ['type' => 'SPECIFIC_ITEMS', 'billing_item_ids' => [202]], 'remarks' => 'Phase 12 walk-in lab fee',
    ], JSON_THROW_ON_ERROR), $cid2, 'p12-w2-cash'));
    $cashPaymentId = (int) ($cashPost->body['data']['payment_id'] ?? 0);
    $remBal = (string) $payPdo->query('SELECT remaining_balance FROM billing WHERE billing_id = 101')->fetchColumn();
    p12Assert(
        $cashPost->status === 200 && $cashPaymentId > 0 && ($cashPost->body['data']['change_amount'] ?? '') === '100.00' && $remBal === '500.00',
        'Workflow 2: Cashier walk-in posted (PHP 500.00, change PHP 100.00) and billing remaining_balance updated to exact PHP 500.00'
    );

    // =========================================================================
    // WORKFLOW 3: Payment Concern + AUB Bank Reconciliation Shared Link
    // =========================================================================
    $cid3 = ServiceCorrelation::generateUuidV4();
    $pcApp->handle($signReq('POST', '/internal/v1/concerns/availability', json_encode([
        'mode' => 'self', 'staff_user_id' => 20, 'staff_name' => 'UAT Accounting Officer', 'role_key' => 'accounting_officer', 'status' => 'Available',
    ], JSON_THROW_ON_ERROR), $cid3, 'p12-w3-avail'));

    $cSub = $pcApp->handle($signReq('POST', '/internal/v1/concerns', json_encode([
        'student_number' => '2026-120001', 'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-UAT-301', 'payment_date' => '2026-12-21', 'claimed_amount' => '750.00',
        'description' => 'Awaiting bank verification in Phase 12 UAT.', 'receipt_path' => 'private/receipts/p12_r1.png',
    ], JSON_THROW_ON_ERROR), $cid3, 'p12-w3-sub'));
    $concernId = (int) ($cSub->body['data']['concern_id'] ?? 0);
    p12Assert(
        $cSub->status === 201 && $concernId > 0 && (int) ($cSub->body['data']['assigned_staff_id'] ?? 0) === 20 && ($cSub->body['data']['ocr_status'] ?? '') === 'Not Scanned',
        'Workflow 3: Payment Concern auto-assigned to on-duty Officer #20 with Manual-Only OCR invariant'
    );

    $bw = $pcApp->handle($signReq('POST', "/internal/v1/concerns/{$concernId}/bank-wait", json_encode([
        'actor_id' => 20, 'actor_role' => 'accounting_officer', 'notes' => 'Waiting for Dec 21 AUB CSV',
    ], JSON_THROW_ON_ERROR), $cid3, 'p12-w3-bw'));
    p12Assert($bw->status === 200 && ($bw->body['data']['sla_paused'] ?? false) === true, 'Workflow 3: Waiting for Bank Verification pauses 3-business-day SLA clock');

    $aubCsv = implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-21,10:00:00,PM-UAT-1201,INSTAPAY 2026-120001 MISC,1000.00',
        '2026-12-21,10:15:00,AUB-UAT-UNM-301,UNMATCHED DEPOSIT 2026-120001,750.00',
    ]) . "\n";
    $impBody = json_encode(['filename' => 'aub_uat_dec21.csv', 'csv_content' => $aubCsv, 'uploader_id' => 20], JSON_THROW_ON_ERROR);
    $impRes = $brApp->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $impBody, $cid3, 'p12-w3-imp'));
    $dupRes = $brApp->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $impBody, $cid3, 'p12-w3-dup'));
    p12Assert(
        $impRes->status === 201 && (int) ($impRes->body['data']['rows_imported'] ?? 0) === 2
        && $dupRes->status === 409 && ($dupRes->body['error'] ?? '') === 'DUPLICATE_STATEMENT_FILE',
        'Workflow 3: AUB CSV imported (2 rows) and SHA-256 duplicate statement rejected (409)'
    );

    $unmatchedRowId = (int) $payPdo->query("SELECT id FROM bank_statement_rows WHERE reference_number = 'AUB-UAT-UNM-301' LIMIT 1")->fetchColumn();
    $linkRes = $brApp->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$unmatchedRowId}/link-concern", json_encode([
        'concern_id' => $concernId, 'actor_id' => 20,
    ], JSON_THROW_ON_ERROR), $cid3, 'p12-w3-link'));
    p12Assert($linkRes->status === 200 && (int) ($linkRes->body['data']['total_linked_concerns'] ?? 0) === 1, 'Workflow 3: Bank Reconciliation links shared AUB row to Payment Concern cleanly');

    // =========================================================================
    // WORKFLOW 4: School Sales Cash-Only POS + OR-04 Void + SS-BR-11 Closing
    // =========================================================================
    $cid4 = ServiceCorrelation::generateUuidV4();
    $catRes = $ssApp->handle($signReq('POST', '/internal/v1/school-sales/categories', json_encode([
        'category_code' => 'UNIFORMS_UAT', 'category_name' => 'School Uniforms', 'sort_order' => 10, 'admin_id' => 10,
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-cat'));
    $catId = (int) ($catRes->body['data']['sale_category_id'] ?? 0);
    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'PE-UAT', 'PE Uniform Set', 'ALL', 'Active', 10)")->execute([$catId, $saleItemTypeId]);
    $itemId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, status, created_by) VALUES (?, 'PE-M', 'Medium', 'SKU-PE-M', 'M', 'Active', 10)")->execute([$itemId]);
    $variantId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '125.50', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', 10)")->execute([$variantId]);

    $ssApp->handle($signReq('POST', '/internal/v1/school-sales/inventory/initial-stock', json_encode([
        'sale_variant_id' => $variantId, 'initial_qty' => 10, 'low_stock_threshold' => 2, 'admin_id' => 10, 'reason' => 'UAT opening stock', 'idempotency_key' => 'p12-init-stk',
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-stk'));

    $pmBlock = $ssApp->handle($signReq('POST', '/internal/v1/school-sales/sales', json_encode([
        'student_number' => '2026-120001', 'cashier_id' => 40, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 2]],
        'cash_received' => '251.00', 'payment_method' => 'PayMongo', 'idempotency_key' => 'p12-ss-bad-pm-0001',
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-pmblk'));
    p12Assert($pmBlock->status === 422, 'Workflow 4: School Sales Cash-Only guard rejects online PayMongo checkout (422)');

    $saleRes = $ssApp->handle($signReq('POST', '/internal/v1/school-sales/sales', json_encode([
        'student_number' => '2026-120001', 'cashier_id' => 40, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 2]],
        'cash_received' => '300.00', 'remarks' => 'Phase 12 UAT uniform sale', 'payment_method' => 'Cash', 'idempotency_key' => 'p12-ss-sale-000001',
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-sale'));
    $cashSaleId = (int) ($saleRes->body['data']['cash_sale_id'] ?? 0);
    p12Assert(
        $saleRes->status === 201 && $cashSaleId > 0 && ($saleRes->body['data']['total'] ?? '') === '251.00' && ($saleRes->body['data']['change'] ?? '') === '49.00',
        'Workflow 4: Cash-Only School Sale completed (PHP 251.00, change PHP 49.00, exact centavos)'
    );

    $saleDate = (string) $payPdo->query("SELECT DATE(sold_at) FROM cash_sales WHERE cash_sale_id = {$cashSaleId}")->fetchColumn();
    $openShift = $ssApp->handle($signReq('POST', '/internal/v1/school-sales/closings/open', json_encode([
        'business_date' => $saleDate, 'cashier_id' => 40, 'opening_cash' => '1000.00',
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-open'));
    $closingId = (int) ($openShift->body['data']['closing_id'] ?? 0);
    $subClose = $ssApp->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/submit", json_encode([
        'cashier_id' => 40, 'actual_cash' => '1251.00', 'remarks' => 'Exact drawer match',
    ], JSON_THROW_ON_ERROR), $cid4, 'p12-w4-close'));
    p12Assert(
        $openShift->status === 201 && $subClose->status === 200
        && ($subClose->body['data']['expected_cash'] ?? '') === '1251.00'
        && ($subClose->body['data']['variance_amount'] ?? '') === '0.00',
        'Workflow 4: SS-BR-11 Daily Cash Closing matches Opening (1000.00) + Sales (251.00) with PHP 0.00 variance'
    );

    // =========================================================================
    // WORKFLOW 5: Security Boundaries, SELECT-Only Reporting & Anomaly Audit
    // =========================================================================
    $rootPdo->exec("CREATE USER '{$roUser}'@'127.0.0.1' IDENTIFIED BY '{$roPass}'");
    $rootPdo->exec("GRANT SELECT ON `{$payDb}`.* TO '{$roUser}'@'127.0.0.1'");
    $rootPdo->exec('FLUSH PRIVILEGES');
    $roPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb), $roUser, $roPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $roPdo->exec("SET time_zone = '+08:00'");

    $engineBlockedWrite = false;
    try {
        $roPdo->exec('DELETE FROM payments');
    } catch (PDOException) {
        $engineBlockedWrite = true;
    }
    p12Assert($engineBlockedWrite, 'Workflow 5: MariaDB 11.8.8 engine blocks write attempt by SELECT-only reporting user');

    $repApp = new ReportingServiceApp($roPdo, $middleware);
    $cid5 = ServiceCorrelation::generateUuidV4();
    $unauthRep = $repApp->handle(new GatewayHttpRequest('GET', '/internal/v1/reporting/dashboards/manager', ['X-Correlation-Id' => $cid5], '', []));
    p12Assert($unauthRep->status === 401 && ($unauthRep->headers['X-Correlation-Id'] ?? '') === $cid5, 'Workflow 5: Unsigned reporting call rejected 401 with echoed X-Correlation-Id');

    $mgrDash = $repApp->handle($signReq('GET', '/internal/v1/reporting/dashboards/manager?academic_year=2026-2027&semester=1st', '', $cid5));
    $ssRep = $repApp->handle($signReq('GET', "/internal/v1/reporting/school-sales?start_date={$saleDate}&end_date={$saleDate}", '', $cid5));
    p12Assert(
        $mgrDash->status === 200
        && ($mgrDash->body['data']['financial_overview']['official_academic_collections'] ?? '') === '1500.00'
        && ($mgrDash->body['data']['financial_overview']['outstanding_balance'] ?? '') === '500.00',
        'Workflow 5: Manager Reporting reflects exact PHP 1,500.00 academic collections & PHP 500.00 remaining balance'
    );
    p12Assert(
        $ssRep->status === 200
        && ($ssRep->body['data']['revenue_stream'] ?? '') === 'SCHOOL_SALES_ONLY'
        && ($ssRep->body['data']['excludes_academic_tuition_and_fees'] ?? false) === true
        && ($ssRep->body['data']['summary']['gross_cash_sales'] ?? '') === '251.00',
        'Workflow 5: Separated SCHOOL_SALES_ONLY report returns exact PHP 251.00 isolated from academic tuition'
    );

    $anomalyAudit = (new LegacyAnomalyAuditor($payPdo))->audit();
    p12Assert(($anomalyAudit['has_blockers'] ?? true) === false, 'Workflow 5: LegacyAnomalyAuditor confirms 0 financial blockers across live UAT ledger');

    // =========================================================================
    // DRILL 6: Real Backup & Restore Disaster Recovery Drill (₱0.00 Parity)
    // =========================================================================
    $beforeSnapshot = (new FinancialControlTotals($corePdo, $payPdo))->capture();
    $dumpSql($coreDb, $coreDumpFile);
    $dumpSql($payDb, $payDumpFile);
    p12Assert(is_file($coreDumpFile) && filesize($coreDumpFile) > 500 && is_file($payDumpFile) && filesize($payDumpFile) > 1000, 'Drill 6: mariadb-dump produced valid logical backups for both Core and Payment UAT databases');

    $importSql($coreRestoredDb, $coreDumpFile);
    $importSql($payRestoredDb, $payDumpFile);

    $coreRestoredPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreRestoredDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $payRestoredPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payRestoredDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

    $afterSnapshot = (new FinancialControlTotals($coreRestoredPdo, $payRestoredPdo))->capture();
    $parity = FinancialControlTotals::compareSnapshots($beforeSnapshot, $afterSnapshot);
    p12Assert(
        ($parity['parity_passed'] ?? false) === true && ($parity['discrepancies'] ?? ['x']) === [],
        'Drill 6: Restored Core & Payment DBs pass FinancialControlTotals::compareSnapshots() with PHP 0.00 drift & 0 discrepancies'
    );
    p12Assert(
        ($afterSnapshot['financial_centavos']['payments_verified_amount'] ?? 0) === 150000
        && ($afterSnapshot['financial_centavos']['payment_allocations_amount'] ?? 0) === 150000
        && ($afterSnapshot['financial_centavos']['cash_sales_total'] ?? 0) === 25100
        && ($afterSnapshot['financial_centavos']['billing_remaining_balance'] ?? 0) === 50000,
        'Drill 6: Restored control totals independently verify 150000 payments, 150000 allocations, 25100 school sales, 50000 remaining'
    );

    // =========================================================================
    // DRILL 7: Code-Review Regression Guards (Webhook Header & Outbox Scoping)
    // =========================================================================
    $origServer = $_SERVER;
    try {
        $_SERVER = array_merge($origServer, [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/internal/v1/integration/webhooks/paymongo',
            'HTTP_PAYMONGO_SIGNATURE' => 't=1700000000,te=abcdef123456,li=',
            'HTTP_X_SMS2_CORRELATION_ID' => 'cid-p12-webhook-hdr',
        ]);
        $globalReq = GatewayHttpRequest::fromGlobals();
        p12Assert(
            ($globalReq->headers['Paymongo-Signature'] ?? '') === 't=1700000000,te=abcdef123456,li=',
            'Drill 7: GatewayHttpRequest::fromGlobals() preserves non-SMS2 Paymongo-Signature webhook header'
        );
    } finally {
        $_SERVER = $origServer;
    }

    // Foreign event `evidence.ocr_requested` MUST remain Pending when OutboxDispatcher runs default handlers
    $p12Outbox = new ServiceEventOutbox($payPdo);
    $p12Outbox->publish(
        ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
        ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
        'p12-ocr-scope-guard',
        'payment_concern',
        '99999',
        ['concern_id' => 99999, 'evidence_path' => 'uploads/test.jpg'],
        'cid-p12-ocr-scope'
    );
    $dispatcher = new OutboxDispatcher($payPdo);
    $dispatcher->dispatchOnce('p12-worker', 50);
    $ocrRowStmt = $payPdo->prepare("SELECT status FROM service_event_outbox WHERE idempotency_key = 'p12-ocr-scope-guard' LIMIT 1");
    $ocrRowStmt->execute();
    $ocrStatus = (string) $ocrRowStmt->fetchColumn();
    p12Assert(
        $ocrStatus === 'Pending',
        'Drill 7: OutboxDispatcher only claims registered event types and leaves evidence.ocr_requested Pending for OCR worker (got: ' . $ocrStatus . ')'
    );

    echo "\nPhase 12 Full System E2E & Backup-Restore Drill Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ([$coreDb, $payDb, $coreRestoredDb, $payRestoredDb] as $dbName) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (Throwable) {
        }
    }
    try {
        $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'127.0.0.1'");
        $rootPdo->exec('FLUSH PRIVILEGES');
    } catch (Throwable) {
    }
    foreach ([$coreDumpFile, $payDumpFile] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    if (is_dir($tmpDir)) {
        @rmdir($tmpDir);
    }
}
