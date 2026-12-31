<?php
declare(strict_types=1);

/**
 * Phase 18A (Batch 1) Live MariaDB 11.8.8 Regression Suite:
 * - Authoritative OR-03 DEBIT + CREDIT + G-3 online payment validation in PaymentValidationService
 * - HMAC-signed /api/v1/me/payments/summary (multi-term, student_credit, channels/fee rules, unexpired pending_intents, Cache-Control: no-store)
 * - HMAC-signed /api/v1/me/payments/soa/{billingId} (authoritative SOA + official_payments + strict 404 anti-IDOR)
 * - HMAC-signed /api/v1/me/payments/history & hardened /api/v1/me/payments (zero sandbox test Verified leak + OR-04 net school_sales)
 * - HMAC-signed /api/v1/me/payments/receipt/{type}/{id} (payment + cash_sale + OR-04 net/status + strict 404 anti-IDOR + 400 invalid type)
 * - Zero-float static checks on PaymentValidationService, StudentPortalRestController, StranglerGatewayRouter
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p18a_student_api_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentValidationService.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';

$pass = 0;
$fail = 0;
function p18aCheck(bool $ok, string $label): void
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
// PART 1: Zero-Float & Security Header Static Guardrails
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
    'modules/payment/includes/PaymentValidationService.php',
    'api/v1/controllers/StudentPortalRestController.php',
    'modules/payment/includes/gateway/StranglerGatewayRouter.php',
] as $rel) {
    $code = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    p18aCheck(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(|\bround\s*\(|\bnumber_format\s*\(/i', $code),
        "Static Zero-Float: {$rel} has zero (float)/floatval/round/number_format"
    );
}

$ctrlSrc = (string) file_get_contents(ROOT_PATH . '/api/v1/controllers/StudentPortalRestController.php');
p18aCheck(
    str_contains($ctrlSrc, "'Cache-Control' => 'no-store'"),
    'Static Security Header: StudentPortalRestController::ok() sets Cache-Control: no-store'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Setup (disposable DB `p18a_student_api_test`)
// ============================================================================
$srv = academicTestServer();
$testDb = 'p18a_student_api_test';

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
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($testDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    // Point PayMongoService / db_connect.php to the isolated test DB with synthetic test-only key
    putenv('PAYMENT_DB_HOST=' . $srv['host']);
    putenv('PAYMENT_DB_PORT=' . (string) $srv['port']);
    putenv('PAYMENT_DB_DATABASE=' . $testDb);
    putenv('PAYMENT_DB_USER=' . $srv['user']);
    putenv('PAYMENT_DB_PASS=' . $srv['pass']);
    putenv('PAYMONGO_SK_TEST=sk_test_phase18a_synthetic_00001');
    putenv('PAYMONGO_PK_TEST=pk_test_phase18a_synthetic_00001');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $testDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $idRow = $pdo->query("SELECT DATABASE() AS db, VERSION() AS ver")->fetch(PDO::FETCH_ASSOC);
    echo "Phase 18A MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']}\n";

    // Configure gateway settings: test mode, all channels enabled, fee policy = pass_to_student
    $upsertSetting = $pdo->prepare(
        "INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    foreach ([
        'gateway_mode' => 'test',
        'test_channel_qrph' => '1',
        'test_channel_gcash' => '1',
        'test_channel_maya' => '1',
        'test_channel_card' => '1',
        'fee_policy' => 'pass_to_student',
    ] as $k => $v) {
        $upsertSetting->execute([$k, $v]);
    }
    $pdo->exec(
        "INSERT INTO fee_policy_config (setting_key, setting_value) VALUES ('fee_policy', 'pass_to_student')
         ON DUPLICATE KEY UPDATE setting_value = 'pass_to_student'"
    );

    // Ensure fee categories 1 (Tuition) and 2 (Misc) exist
    $pdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Miscellaneous', 2, 'Active')");
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (1, 'Tuition Fee', 2000.00, 1, 'Active')");
    $tuitionFeeId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Laboratory & Misc Fee', 3000.00, 1, 'Active')");
    $miscFeeId = (int) $pdo->lastInsertId();

    // Create 2 Academic Years + 2 Terms: 2025-2026 2nd (CLOSED) and 2026-2027 1st (OPEN)
    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2025-2026', '2025-08-01', '2026-05-31', 1)");
    $ay1Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ay2Id = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, closed_at, closed_by, close_reason, created_by)
                VALUES ({$ay1Id}, '2nd', '2nd Sem 2025-2026', '2026-01-10', '2026-05-20', 'CLOSED', '2026-01-10 08:00:00', 1, '2026-05-21 17:00:00', 1, 'Term ended', 1)");
    $termClosedId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
                VALUES ({$ay2Id}, '1st', '1st Sem 2026-2027', '2026-08-10', '2026-12-20', 'OPEN', '2026-08-10 08:00:00', 1, 1)");
    $termOpenId = (int) $pdo->lastInsertId();

    // Create Student A & Student B (plus Student C for isolated PaymentValidationService cases)
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (981001, '2026-880001', 'Maria Santos', 'BSCS', '3', 'Enrolled')");
    $studentAId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (981002, '2026-880002', 'Jose Reyes', 'BSIT', '2', 'Enrolled')");
    $studentBId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (981003, '2026-880003', 'Elena Cruz', 'BSBA', '1', 'Enrolled')");
    $studentCId = (int) $pdo->lastInsertId();

    // Helper to post an OR-03 adjustment (request + adjustment row)
    $postOr03 = static function (
        PDO $pdo,
        int $billingId,
        int $itemId,
        int $studentId,
        string $feeName,
        string $origAmt,
        string $reqAmt,
        string $delta,
        string $type,
        string $absAmt,
        string $refKey
    ): void {
        $corr1 = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $corr2 = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $reqStmt = $pdo->prepare(
            "INSERT INTO billing_correction_requests
                (billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot, original_amount, original_paid_amount,
                 original_remaining_amount, original_item_status, requested_amount, requested_delta, reason,
                 before_snapshot, requested_after_snapshot, correlation_id, status,
                 requested_by, requested_by_name, approved_by, approved_by_name, decided_at)
             VALUES (?, ?, ?, 'AMOUNT_CHANGE', ?, ?, '0.00', ?, 'Unpaid', ?, ?, 'Phase 18A test adjustment',
                     '{}', '{}', ?, 'ApprovedPendingPosting', 101, 'Officer', 102, 'Manager', NOW())"
        );
        $reqStmt->execute([$itemId, $billingId, $studentId, $feeName, $origAmt, $origAmt, $reqAmt, $delta, $corr1]);
        $reqId = (int) $pdo->lastInsertId();

        $adjStmt = $pdo->prepare(
            "INSERT INTO billing_adjustments
                (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id,
                 adjustment_type, amount, business_reference, evidence_reference, reason,
                 requested_by, approved_by, posted_by, correlation_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Phase 18A test adjustment', 101, 102, 102, ?)"
        );
        $adjStmt->execute([hash('sha256', $refKey), $reqId, $itemId, $billingId, $studentId, $type, $absAmt, $refKey, $refKey, $corr2]);
    };

    // ========================================================================
    // SCENARIO 1: PaymentValidationService with OR-03 CREDIT + G-3 + OR-03 DEBIT
    // ========================================================================
    // 1a. Seed ₱3,000.00 billing -> OR-03 CREDIT -₱1,000.00 + G-3 CREDIT_APPLICATION ₱500.00 => authoritative ₱1,500.00
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentCId}, {$termOpenId}, '2026-2027', '1st', 'Enrollment', 3000.00, 0.00, 3000.00, 'Unpaid')");
    $valBilling1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$valBilling1}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 3000.00, 0.00, 3000.00, 'Unpaid')");
    $valItem1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$valBilling1}, {$tuitionFeeId}, 'Tuition Fee', 'Enrollment Assessment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $valTuitionItem = (int) $pdo->lastInsertId();

    $postOr03($pdo, $valBilling1, $valItem1, $studentCId, 'Laboratory & Misc Fee', '3000.00', '2000.00', '-1000.00', 'CREDIT', '1000.00', 'OR03-P18A-CREDIT-1');
    // Seed G-3 deposit (1000.00) + application (500.00) on valItem1
    $corrDep = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeee0001';
    $corrApp = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeee0002';
    $pdo->prepare(
        "INSERT INTO student_credit_ledger
            (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id)
         VALUES ('p18a-dep-c1', ?, 'CREDIT_DEPOSIT', 'OVERPAYMENT', '1000.00', 'CR-DEP-C1', 'Test deposit', 101, ?)"
    )->execute([$studentCId, $corrDep]);
    $pdo->prepare(
        "INSERT INTO student_credit_ledger
            (idempotency_key, student_id, entry_type, source_type, amount, applied_billing_id, applied_billing_item_id,
             reference_number, reason, actor_user_id, approved_by, correlation_id)
         VALUES ('p18a-app-c1', ?, 'CREDIT_APPLICATION', 'OVERPAYMENT', '500.00', ?, ?, 'CR-APP-C1', 'Test apply', 101, 102, ?)"
    )->execute([$studentCId, $valBilling1, $valItem1, $corrApp]);

    $validator = new PaymentValidationService($pdo);
    $rejOverEnr = $validator->validatePaymentRequest($studentCId, $valBilling1, '2000.00', 'qrph', 'ENROLLMENT_PRIORITY');
    p18aCheck($rejOverEnr['valid'] === false, 'P0-3 ENROLLMENT_PRIORITY rejects ₱2,000.00 when OR-03 CREDIT + G-3 reduced authoritative balance to ₱1,500.00');
    $accExactEnr = $validator->validatePaymentRequest($studentCId, $valBilling1, '1500.00', 'qrph', 'ENROLLMENT_PRIORITY');
    p18aCheck($accExactEnr['valid'] === true, 'P0-3 ENROLLMENT_PRIORITY accepts ₱1,500.00 authoritative balance');

    $rejOverSpec = $validator->validatePaymentRequest($studentCId, $valBilling1, '2000.00', 'qrph', 'SPECIFIC_ITEM', $valItem1);
    p18aCheck($rejOverSpec['valid'] === false, 'P0-3 SPECIFIC_ITEM rejects ₱2,000.00 above ₱1,500.00 authoritative balance');
    $accExactSpec = $validator->validatePaymentRequest($studentCId, $valBilling1, '1500.00', 'qrph', 'SPECIFIC_ITEM', $valItem1);
    p18aCheck($accExactSpec['valid'] === true, 'P0-3 SPECIFIC_ITEM accepts ₱1,500.00 authoritative balance');

    $rejTuition = $validator->validatePaymentRequest($studentCId, $valBilling1, '1000.00', 'qrph', 'SPECIFIC_ITEM', $valTuitionItem);
    p18aCheck($rejTuition['valid'] === false && str_contains($rejTuition['error'], 'Tuition'), 'P0-3 SPECIFIC_ITEM preserves Tuition online exclusion');

    // 1b. Seed already-Paid ₱2,000.00 billing -> post OR-03 DEBIT +₱500.00 => accepts ₱500.00!
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentCId}, {$termClosedId}, '2025-2026', '2nd', 'Enrollment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $valBillingPaid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$valBillingPaid}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $valItemPaid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$studentCId}, {$valBillingPaid}, 101, 'Walk-in', 'Walk-in', 2000.00, 'Cash', 'WALKIN-C2', 'OR-P18A-C2', 'Verified', '2026-02-01', '2026-02-01 10:00:00')");
    $walkInPayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$walkInPayId}, {$valItemPaid}, 2000.00)");
    $pdo->exec("UPDATE billing SET remaining_balance = 0.00, billing_status = 'Paid' WHERE billing_id = {$valBillingPaid}");

    // Confirm before OR-03 DEBIT, it is rejected as fully paid
    $rejBeforeDebit = $validator->validatePaymentRequest($studentCId, $valBillingPaid, '500.00', 'qrph', 'ENROLLMENT_PRIORITY');
    p18aCheck($rejBeforeDebit['valid'] === false && str_contains($rejBeforeDebit['error'], 'fully paid'), 'P0-3 Paid billing with ₱0.00 authoritative balance is rejected as fully paid');

    // Post OR-03 DEBIT +₱500.00 while billing_status remains stale 'Paid'
    $postOr03($pdo, $valBillingPaid, $valItemPaid, $studentCId, 'Laboratory & Misc Fee', '2000.00', '2500.00', '500.00', 'DEBIT', '500.00', 'OR03-P18A-DEBIT-1');
    $accAfterDebitEnr = $validator->validatePaymentRequest($studentCId, $valBillingPaid, '500.00', 'qrph', 'ENROLLMENT_PRIORITY');
    p18aCheck($accAfterDebitEnr['valid'] === true, 'P0-3 Paid billing reopened by OR-03 DEBIT +₱500.00 accepts ₱500.00 online payment (ENROLLMENT_PRIORITY)');
    $accAfterDebitSpec = $validator->validatePaymentRequest($studentCId, $valBillingPaid, '500.00', 'qrph', 'SPECIFIC_ITEM', $valItemPaid);
    p18aCheck($accAfterDebitSpec['valid'] === true, 'P0-3 Paid billing reopened by OR-03 DEBIT +₱500.00 accepts ₱500.00 online payment (SPECIFIC_ITEM)');

    // 1c. Billing reduced to 0.00 by OR-03 CREDIT (-500) + G-3 CREDIT_APPLICATION (500) (stale status='Unpaid') must be rejected as fully paid!
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentBId}, {$termOpenId}, '2026-2027', '1st', 'Enrollment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $valBillingZeroed = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$valBillingZeroed}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $valItemZeroed = (int) $pdo->lastInsertId();
    $postOr03($pdo, $valBillingZeroed, $valItemZeroed, $studentBId, 'Laboratory & Misc Fee', '1000.00', '500.00', '-500.00', 'CREDIT', '500.00', 'OR03-P18A-ZERO-1');
    $pdo->prepare(
        "INSERT INTO student_credit_ledger
            (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id)
         VALUES ('p18a-dep-b1', ?, 'CREDIT_DEPOSIT', 'OVERPAYMENT', '500.00', 'CR-DEP-B1', 'Test deposit B', 101, ?)"
    )->execute([$studentBId, 'eeeeeeee-bbbb-4ccc-8ddd-eeeeeeee0001']);
    $pdo->prepare(
        "INSERT INTO student_credit_ledger
            (idempotency_key, student_id, entry_type, source_type, amount, applied_billing_id, applied_billing_item_id,
             reference_number, reason, actor_user_id, approved_by, correlation_id)
         VALUES ('p18a-app-b1', ?, 'CREDIT_APPLICATION', 'OVERPAYMENT', '500.00', ?, ?, 'CR-APP-B1', 'Test apply B', 101, 102, ?)"
    )->execute([$studentBId, $valBillingZeroed, $valItemZeroed, 'eeeeeeee-bbbb-4ccc-8ddd-eeeeeeee0002']);
    $rejZeroed = $validator->validatePaymentRequest($studentBId, $valBillingZeroed, '1000.00', 'qrph', 'ENROLLMENT_PRIORITY');
    p18aCheck($rejZeroed['valid'] === false && str_contains($rejZeroed['error'], 'fully paid'), 'P0-3 Unpaid billing reduced to ₱0.00 by OR-03 CREDIT + G-3 Credit Application is rejected as fully paid');

    // ========================================================================
    // SCENARIO 2 & 3: Student A Multi-Term Summary, SOA, Official History & Receipts
    // ========================================================================
    // Term 1 (CLOSED 2025-2026 2nd): unpaid ₱1,500.00
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentAId}, {$termClosedId}, '2025-2026', '2nd', 'Enrollment', 1500.00, 0.00, 1500.00, 'Unpaid')");
    $billingAClosed = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$billingAClosed}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 1500.00, 0.00, 1500.00, 'Unpaid')");

    // Term 2 (OPEN 2026-2027 1st): ₱4,200.00 original -> OR-03 CREDIT -₱500.00 -> Official Live Verified Payment ₱1,200.00 => authoritative outstanding ₱2,500.00
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status, created_at)
                VALUES ({$studentAId}, {$termOpenId}, '2026-2027', '1st', 'Enrollment', 4200.00, 0.00, 4200.00, 'Unpaid', '2026-08-15 08:00:00')");
    $billingAOpen = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status, added_at)
                VALUES ({$billingAOpen}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 4200.00, 0.00, 4200.00, 'Unpaid', '2026-08-15 08:00:00')");
    $itemAOpen = (int) $pdo->lastInsertId();

    $postOr03($pdo, $billingAOpen, $itemAOpen, $studentAId, 'Laboratory & Misc Fee', '4200.00', '3700.00', '-500.00', 'CREDIT', '500.00', 'OR03-P18A-STUDA-1');

    // Student A Credit: ₱750.00 available
    $pdo->prepare(
        "INSERT INTO student_credit_ledger
            (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id)
         VALUES ('p18a-dep-a1', ?, 'CREDIT_DEPOSIT', 'OVERPAYMENT', '750.00', 'CR-DEP-A1', 'Student A credit balance', 101, ?)"
    )->execute([$studentAId, 'bbbbbbbb-bbbb-4ccc-8ddd-eeeeeeee0001']);

    // Official Live Verified QRPh payment (₱1,200.00) + allocation + 2 print events (1 original + 1 reprint => reprint_count=1)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, payment_intent_id, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$studentAId}, {$billingAOpen}, 'Online', 'Online', 1200.00, 16.30, 1216.30, 'QRPh', 'live', 'pi_live_p18a_001', 'PM-LIVE-P18A-001', 'OR-P18A-LIVE-001', 'Verified', '2026-09-01', '2026-09-01 12:00:00')");
    $officialPayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$officialPayId}, {$itemAOpen}, 1200.00)");
    $pdo->exec("INSERT INTO cashier_receipt_print_events (record_type, record_id, rendered_by) VALUES ('payment', {$officialPayId}, 101), ('payment', {$officialPayId}, 101)");

    // Sandbox TEST Verified payment (₱999.00) -> MUST BE EXCLUDED from official history & receipts!
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, payment_intent_id, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$studentAId}, {$billingAOpen}, 'Online', 'Online', 999.00, 0.00, 999.00, 'QRPh', 'test', 'pi_test_p18a_999', 'PM-TEST-P18A-999', 'OR-P18A-TEST-999', 'Verified', '2026-09-02', '2026-09-02 12:00:00')");
    $testVerifiedPayId = (int) $pdo->lastInsertId();

    // Active unexpired Pending intent (test env) + Expired Pending intent (test env) + Cancelled attempt (test env)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, reference_number, payment_status, payment_date, expires_at)
                VALUES ({$studentAId}, {$billingAOpen}, 'Online', 'Online', 1000.00, 13.58, 1013.58, 'QRPh', 'test', 'PM-PEND-ACTIVE-001', 'Pending', CURDATE(), DATE_ADD(NOW(), INTERVAL 25 MINUTE))");
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, reference_number, payment_status, payment_date, expires_at)
                VALUES ({$studentAId}, {$billingAOpen}, 'Online', 'Online', 1000.00, 13.58, 1013.58, 'QRPh', 'test', 'PM-PEND-EXPIRED-001', 'Pending', CURDATE(), DATE_SUB(NOW(), INTERVAL 10 MINUTE))");
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, gateway_environment, reference_number, payment_status, payment_date)
                VALUES ({$studentAId}, {$billingAOpen}, 'Online', 'Online', 400.00, 0.00, 400.00, 'GCash', 'test', 'PM-CANCEL-TEST-001', 'Cancelled', CURDATE())");

    // School Sale (₱500.00 = Line 1 ₱300.00 + Line 2 ₱200.00) with executed partial OR-04 void on Line 2 (₱200.00)
    $pdo->exec("INSERT INTO cashier_transactions (transaction_number, transaction_type, student_id, cashier_user_id, academic_year_snapshot, semester_snapshot, fee_total, school_sale_total, grand_total, cash_received, change_amount, official_receipt_number, idempotency_key, correlation_id, status)
                VALUES ('CT-P18A-001', 'SCHOOL_SALE', {$studentAId}, 105, '2026-2027', '1st', 0.00, 500.00, 500.00, 500.00, 0.00, 'OR-SS-P18A-001', 'idem-ss-p18a-001', 'cccccccc-bbbb-4ccc-8ddd-eeeeeeee0001', 'Completed')");
    $ctSaleId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sales (cashier_transaction_id, student_id, cashier_id, receipt_number, academic_year_snapshot, year_level_snapshot, total_amount, cash_received, change_amount, sale_status, sold_at)
                VALUES ({$ctSaleId}, {$studentAId}, 105, 'OR-SS-P18A-001', '2026-2027', '3', 500.00, 500.00, 0.00, 'Completed', '2026-09-05 09:30:00')");
    $cashSaleId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, variant_name_snapshot, unit_price_snapshot, quantity, line_total)
                VALUES ({$cashSaleId}, 'Uniforms', 'PE T-Shirt', 'Large', 300.00, 1, 300.00)");
    $saleLine1Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, variant_name_snapshot, unit_price_snapshot, quantity, line_total)
                VALUES ({$cashSaleId}, 'Merch', 'School Lanyard', 'Standard', 200.00, 1, 200.00)");
    $saleLine2Id = (int) $pdo->lastInsertId();

    // Executed OR-04 void for Line 2 (₱200.00)
    $pdo->exec("INSERT INTO cashier_sale_voids (original_cashier_transaction_id, original_cash_sale_id, cashier_user_id, refund_slip_number, refund_total, cash_refunded, reason, idempotency_key, correlation_id, status, completed_at)
                VALUES ({$ctSaleId}, {$cashSaleId}, 105, 'RF-P18A-001', 200.00, 200.00, 'Defective lanyard returned', 'idem-void-p18a-001', 'dddddddd-bbbb-4ccc-8ddd-eeeeeeee0001', 'Completed', '2026-09-06 10:15:00')");
    $voidId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cash_sale_line_reversals (cashier_sale_void_id, original_cash_sale_line_id, original_cash_sale_id, quantity_snapshot, unit_price_snapshot, refunded_line_total, item_name_snapshot, variant_name_snapshot)
                VALUES ({$voidId}, {$saleLine2Id}, {$cashSaleId}, 1, 200.00, 200.00, 'School Lanyard', 'Standard')");

    // Build StranglerGatewayRouter with HMAC verifier
    $keysJson = json_encode([
        'keys' => [
            ['key_id' => 'portal-2026a', 'client' => 'student-portal', 'secret' => str_repeat('P', 40), 'scopes' => ['student:self'], 'status' => 'active'],
        ],
    ], JSON_THROW_ON_ERROR);
    $fixedNow = 1797760000;
    $store = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($store, 300, static fn(): int => $fixedNow);
    $middleware = new ServiceGatewayMiddleware($verifier, 200, 100, static fn(): int => $fixedNow);
    $router = new StranglerGatewayRouter($pdo, $middleware);
    $portalKey = $store->findKey('portal-2026a');

    $dispatch = static function (string $method, string $pathWithQuery, string $studentRef) use ($router, $portalKey, $fixedNow): GatewayHttpResponse {
        $cid = '11111111-2222-4333-8444-555555555555';
        $headers = ServiceRequestSigner::headers($portalKey, $method, $pathWithQuery, '', $cid, '', $studentRef, $fixedNow);
        $q = [];
        $qPos = strpos($pathWithQuery, '?');
        if ($qPos !== false) {
            parse_str(substr($pathWithQuery, $qPos + 1), $q);
        }
        return $router->handle(new GatewayHttpRequest($method, $pathWithQuery, $headers, '', $q));
    };

    // --- Test Route 1: GET /api/v1/me/payments/summary ---
    $sumResp = $dispatch('GET', '/api/v1/me/payments/summary', '2026-880001');
    p18aCheck($sumResp->status === 200, 'GET /api/v1/me/payments/summary returns HTTP 200');
    p18aCheck(($sumResp->headers['Cache-Control'] ?? '') === 'no-store', 'GET /api/v1/me/payments/summary sets Cache-Control: no-store');
    $sumData = $sumResp->body['data'] ?? [];
    p18aCheck(
        ($sumData['student_number'] ?? '') === '2026-880001'
            && ($sumData['course'] ?? '') === 'BSCS'
            && ($sumData['year_level'] ?? '') === '3',
        'Summary returns verified student profile fields (student_number, course, year_level)'
    );
    $acct = $sumData['account_summary'] ?? [];
    $terms = $acct['terms'] ?? [];
    p18aCheck(count($terms) === 2, 'Summary returns BOTH terms (Closed 2025-2026 2nd + Open 2026-2027 1st)');
    p18aCheck(
        ($acct['consolidated_outstanding'] ?? '') === '4000.00'
            && ($acct['student_credit']['available_credit'] ?? '') === '750.00',
        'Summary returns exact OR-03 adjusted consolidated_outstanding (4000.00) & separate student_credit (750.00)'
    );
    $termByBilling = [];
    foreach ($terms as $t) {
        $termByBilling[(int) $t['billing_id']] = $t;
    }
    p18aCheck(
        ($termByBilling[$billingAClosed]['term_status'] ?? null) === 'CLOSED'
            && ($termByBilling[$billingAClosed]['enrollment_scope_remaining'] ?? '') === '1500.00'
            && ($termByBilling[$billingAClosed]['enrollment_minimum'] ?? '') === '1000.00'
            && ($termByBilling[$billingAOpen]['term_status'] ?? null) === 'OPEN'
            && ($termByBilling[$billingAOpen]['enrollment_scope_remaining'] ?? '') === '2500.00'
            && ($termByBilling[$billingAOpen]['enrollment_minimum'] ?? '') === '1000.00',
        'Summary enriches each term with term_status, enrollment_scope_remaining, and enrollment_minimum'
    );
    p18aCheck(
        ($sumData['active_environment'] ?? '') === 'test'
            && is_array($sumData['available_channels'] ?? null)
            && count($sumData['available_channels']) === 4,
        'Summary returns active_environment=test and 4 enabled available_channels with fee rules'
    );
    $pendingRefs = array_map(static fn(array $p): string => (string) ($p['reference_number'] ?? ''), $sumData['pending_intents'] ?? []);
    p18aCheck(
        in_array('PM-PEND-ACTIVE-001', $pendingRefs, true) && !in_array('PM-PEND-EXPIRED-001', $pendingRefs, true),
        'Summary pending_intents includes unexpired active-env Pending intent and excludes expired Pending intent'
    );

    // --- Test Route 2: GET /api/v1/me/payments/soa/{billingId} ---
    $soaResp = $dispatch('GET', "/api/v1/me/payments/soa/{$billingAOpen}", '2026-880001');
    p18aCheck($soaResp->status === 200 && ($soaResp->headers['Cache-Control'] ?? '') === 'no-store', 'GET /api/v1/me/payments/soa/{billingId} returns 200 with Cache-Control: no-store');
    $soaData = $soaResp->body['data'] ?? [];
    $soaOfficialIds = array_map(static fn(array $p): int => (int) ($p['payment_id'] ?? 0), $soaData['official_payments'] ?? []);
    p18aCheck(
        ($soaData['soa']['outstanding_balance'] ?? '') === '2500.00'
            && in_array($officialPayId, $soaOfficialIds, true)
            && !in_array($testVerifiedPayId, $soaOfficialIds, true),
        'SOA returns exact authoritative outstanding (2500.00) and official_payments without sandbox test leak'
    );
    $soaItems = $soaData['soa']['items'] ?? [];
    $soaCResp = $dispatch('GET', "/api/v1/me/payments/soa/{$valBilling1}", '2026-880003');
    $soaCItems = $soaCResp->body['data']['soa']['items'] ?? [];
    $soaCByName = [];
    foreach ($soaCItems as $ci) {
        $soaCByName[(string) ($ci['fee_name'] ?? '')] = $ci;
    }
    p18aCheck(
        $soaItems !== []
            && ($soaItems[0]['category_code'] ?? '') === 'NON_ACADEMIC'
            && ($soaItems[0]['online_payable'] ?? null) === true
            && in_array($soaItems[0]['section_bucket'] ?? '', ['miscellaneous', 'supplementary'], true)
            && array_key_exists('billing_date', $soaItems[0])
            && array_key_exists('last_payment_date', $soaItems[0])
            && $soaCResp->status === 200
            && ($soaCByName['Tuition Fee']['category_code'] ?? '') === 'ACADEMIC'
            && ($soaCByName['Tuition Fee']['section_bucket'] ?? '') === 'tuition'
            && ($soaCByName['Tuition Fee']['online_payable'] ?? null) === false
            && ($soaCByName['Laboratory & Misc Fee']['category_code'] ?? '') === 'NON_ACADEMIC'
            && ($soaCByName['Laboratory & Misc Fee']['online_payable'] ?? null) === true,
        'SOA items include additive category_code, section_bucket, and online_payable metadata'
    );

    // Historical ?as_of= must also filter official_payments by COALESCE(verified_at, created_at) <= as_of_cutoff
    $soaBeforePay = $dispatch('GET', "/api/v1/me/payments/soa/{$billingAOpen}?as_of=2026-08-31", '2026-880001');
    $soaAfterPay = $dispatch('GET', "/api/v1/me/payments/soa/{$billingAOpen}?as_of=2026-09-02", '2026-880001');
    $beforePayIds = array_map(static fn(array $p): int => (int) ($p['payment_id'] ?? 0), $soaBeforePay->body['data']['official_payments'] ?? []);
    $afterPayIds = array_map(static fn(array $p): int => (int) ($p['payment_id'] ?? 0), $soaAfterPay->body['data']['official_payments'] ?? []);
    p18aCheck(
        $soaBeforePay->status === 200
            && !in_array($officialPayId, $beforePayIds, true)
            && $soaAfterPay->status === 200
            && in_array($officialPayId, $afterPayIds, true),
        'Historical SOA (?as_of=): official_payments excludes payments verified after cutoff (2026-08-31) and includes them after verified_at (2026-09-02)'
    );

    // Non-scalar ?as_of[]=2026-09-01 must return 422 AS_OF_DATE_INVALID cleanly without PHP array-to-string warnings
    $arrayAsOfPath = '/api/v1/me/payments/summary?as_of[]=2026-09-01';
    $arrayAsOfHeaders = ServiceRequestSigner::headers($portalKey, 'GET', $arrayAsOfPath, '', '11111111-2222-4333-8444-555555555555', '', '2026-880001', $fixedNow);
    $arrayAsOfResp = $router->handle(new GatewayHttpRequest('GET', $arrayAsOfPath, $arrayAsOfHeaders, '', ['as_of' => ['2026-09-01']]));
    p18aCheck(
        $arrayAsOfResp->status === 422 && ($arrayAsOfResp->body['error'] ?? '') === 'AS_OF_DATE_INVALID',
        'Scalar Guard: non-scalar ?as_of[] array returns 422 AS_OF_DATE_INVALID cleanly'
    );

    // Cross-student IDOR check: Student B requesting Student A's billing SOA -> 404 BILLING_NOT_FOUND
    $soaIdor = $dispatch('GET', "/api/v1/me/payments/soa/{$billingAOpen}", '2026-880002');
    p18aCheck(
        $soaIdor->status === 404 && ($soaIdor->body['error'] ?? '') === 'BILLING_NOT_FOUND',
        'Anti-IDOR: Student B calling /soa/{studentA_billingId} receives 404 BILLING_NOT_FOUND'
    );

    // --- Test Route 3: GET /api/v1/me/payments/history & hardened GET /api/v1/me/payments ---
    $histResp = $dispatch('GET', '/api/v1/me/payments/history', '2026-880001');
    p18aCheck($histResp->status === 200 && ($histResp->headers['Cache-Control'] ?? '') === 'no-store', 'GET /api/v1/me/payments/history returns 200 with Cache-Control: no-store');
    $histData = $histResp->body['data'] ?? [];
    $histPayIds = array_map(static fn(array $p): int => (int) ($p['payment_id'] ?? 0), $histData['payments'] ?? []);
    p18aCheck(
        in_array($officialPayId, $histPayIds, true) && !in_array($testVerifiedPayId, $histPayIds, true),
        'P0-4 History includes official live Verified payment (₱1,200.00) and EXCLUDES sandbox test Verified payment (₱999.00)'
    );

    $sales = $histData['school_sales'] ?? [];
    p18aCheck(count($sales) === 1, 'History includes student completed School Sale');
    $s0 = $sales[0] ?? [];
    p18aCheck(
        ($s0['gross_total'] ?? '') === '500.00'
            && ($s0['refunded_total'] ?? '') === '200.00'
            && ($s0['net_total'] ?? '') === '300.00'
            && ($s0['status'] ?? '') === 'Partially Refunded'
            && ($s0['receipt_number'] ?? '') === 'OR-SS-P18A-001',
        'OR-04 History School Sale reports exact gross=500.00, refunded=200.00, net=300.00, status=Partially Refunded'
    );
    $saleItems = $s0['items'] ?? [];
    p18aCheck(
        count($saleItems) === 2
            && ($saleItems[0]['net_line_total'] ?? '') === '300.00'
            && ($saleItems[1]['refunded_quantity'] ?? 0) === 1
            && ($saleItems[1]['net_line_total'] ?? '') === '0.00',
        'OR-04 History School Sale line items report exact refunded_quantity and net_line_total'
    );

    // Hardened legacy GET /api/v1/me/payments also excludes sandbox test Verified payment!
    $legacyPayResp = $dispatch('GET', '/api/v1/me/payments', '2026-880001');
    $legacyPayIds = array_map(static fn(array $p): int => (int) ($p['payment_id'] ?? 0), $legacyPayResp->body['data']['payments'] ?? []);
    p18aCheck(
        $legacyPayResp->status === 200
            && ($legacyPayResp->headers['Cache-Control'] ?? '') === 'no-store'
            && in_array($officialPayId, $legacyPayIds, true)
            && !in_array($testVerifiedPayId, $legacyPayIds, true),
        'P0-4 Hardened GET /api/v1/me/payments excludes sandbox test Verified payment while preserving shape'
    );

    // --- Test Route 4: GET /api/v1/me/payments/receipt/{type}/{id} ---
    $recPayResp = $dispatch('GET', "/api/v1/me/payments/receipt/payment/{$officialPayId}", '2026-880001');
    $recPayData = $recPayResp->body['data'] ?? [];
    p18aCheck(
        $recPayResp->status === 200
            && ($recPayResp->headers['Cache-Control'] ?? '') === 'no-store'
            && ($recPayData['receipt_number'] ?? '') === 'OR-P18A-LIVE-001'
            && ($recPayData['amount'] ?? '') === '1200.00'
            && count($recPayData['allocations'] ?? []) === 1
            && ($recPayData['reprint_count'] ?? -1) === 1,
        'Receipt (payment) returns 200 with exact amount, allocations, and reprint_count'
    );

    $recTestPayResp = $dispatch('GET', "/api/v1/me/payments/receipt/payment/{$testVerifiedPayId}", '2026-880001');
    p18aCheck(
        $recTestPayResp->status === 404 && ($recTestPayResp->body['error'] ?? '') === 'RECEIPT_NOT_FOUND',
        'Receipt (payment) returns 404 RECEIPT_NOT_FOUND for sandbox test-mode Verified payment'
    );

    $recSaleResp = $dispatch('GET', "/api/v1/me/payments/receipt/cash_sale/{$cashSaleId}", '2026-880001');
    $recSaleData = $recSaleResp->body['data'] ?? [];
    p18aCheck(
        $recSaleResp->status === 200
            && ($recSaleResp->headers['Cache-Control'] ?? '') === 'no-store'
            && ($recSaleData['gross_total'] ?? '') === '500.00'
            && ($recSaleData['refunded_total'] ?? '') === '200.00'
            && ($recSaleData['net_total'] ?? '') === '300.00'
            && ($recSaleData['status'] ?? '') === 'Partially Refunded'
            && count($recSaleData['items'] ?? []) === 2,
        'Receipt (cash_sale) returns 200 with exact OR-04 net_total=300.00 and Partially Refunded status'
    );

    $recBadType = $dispatch('GET', '/api/v1/me/payments/receipt/bogus/1', '2026-880001');
    p18aCheck(
        $recBadType->status === 400 && ($recBadType->body['error'] ?? '') === 'INVALID_RECEIPT_TYPE',
        'Receipt with unsupported type returns 400 INVALID_RECEIPT_TYPE'
    );

    $recIdorPay = $dispatch('GET', "/api/v1/me/payments/receipt/payment/{$officialPayId}", '2026-880002');
    $recIdorSale = $dispatch('GET', "/api/v1/me/payments/receipt/cash_sale/{$cashSaleId}", '2026-880002');
    p18aCheck(
        $recIdorPay->status === 404 && ($recIdorPay->body['error'] ?? '') === 'RECEIPT_NOT_FOUND'
            && $recIdorSale->status === 404 && ($recIdorSale->body['error'] ?? '') === 'RECEIPT_NOT_FOUND',
        'Anti-IDOR: Student B requesting Student A payment or cash_sale receipt receives 404 RECEIPT_NOT_FOUND'
    );
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    } catch (Throwable) {
    }
}

echo "\nPhase 18A Summary: {$pass} PASSED, {$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
