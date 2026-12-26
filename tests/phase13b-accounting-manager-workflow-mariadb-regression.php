<?php
declare(strict_types=1);

/**
 * Phase 13B Live MariaDB 11.8.8 Regression Test:
 * - Task 1: Cross-Portal Staff Notification Helpers (PaymentNotificationService)
 * - Task 2: Manager Approval Recent Decisions History & Cross-Portal Notification Wiring
 * - Task 4: Synced 7-Day Bulk Billing Expiry Countdown (OR-05) & Unified CI Gate Registration
 *
 * Runs strictly on disposable schemas `p13b_core_test` and `p13b_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesDailyClosingService.php';

$pass = 0;
function p13bAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$coreDb = 'p13b_core_test';
$payDb = 'p13b_pay_test';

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
        escapeshellarg($srv['port']),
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
    foreach ([$coreDb, $payDb] as $db) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        $rootPdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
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

    $ver = (string) $payPdo->query('SELECT VERSION()')->fetchColumn();
    echo "Phase 13B Task 1 MariaDB Regression: ver={$ver}\n";

    // Seed 2 active accounting_manager, 1 inactive accounting_manager, 1 accounting_officer, 1 cashier
    $pwHash = password_hash('TestPass!2026', PASSWORD_BCRYPT);
    $insertUser = $corePdo->prepare(
        'INSERT INTO users (id, username, email, password_hash, full_name, role_key, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $mgr1Id = 101;
    $mgr2Id = 102;
    $inactiveMgrId = 103;
    $officerId = 104;
    $cashierUserId = 105;

    $insertUser->execute([$mgr1Id, 'p13b_mgr1', 'mgr1@bcp.test', $pwHash, 'Active Manager 1', 'accounting_manager', 'active']);
    $insertUser->execute([$mgr2Id, 'p13b_mgr2', 'mgr2@bcp.test', $pwHash, 'Active Manager 2', 'accounting_manager', 'active']);
    $insertUser->execute([$inactiveMgrId, 'p13b_mgr_inactive', 'mgr3@bcp.test', $pwHash, 'Inactive Manager', 'accounting_manager', 'inactive']);
    $insertUser->execute([$officerId, 'p13b_officer', 'officer@bcp.test', $pwHash, 'Accounting Officer', 'accounting_officer', 'active']);
    $insertUser->execute([$cashierUserId, 'p13b_cashier', 'cashier@bcp.test', $pwHash, 'Cashier User', 'cashier', 'active']);

    $svc = new PaymentNotificationService($payPdo);

    // 1. notifyAccountingManagers targets only active accounting_manager users
    $sentCount = $svc->notifyAccountingManagers(
        'mgr-void-submit:42',
        'Cashier Void Request #42',
        'Cashier requested PHP 250.00 void.',
        '/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids',
        $corePdo
    );
    p13bAssert($sentCount === 2, 'notifyAccountingManagers returns 2 for 2 active accounting managers');

    $rows = $payPdo->query('SELECT recipient_user_id, event_key, title, body, target_url FROM payment_notifications ORDER BY recipient_user_id ASC')->fetchAll();
    p13bAssert(count($rows) === 2, 'Exactly 2 notification rows inserted in payment_notifications');
    p13bAssert((int) $rows[0]['recipient_user_id'] === $mgr1Id && $rows[0]['event_key'] === 'mgr-void-submit:42:u' . $mgr1Id, 'First row targets active manager 1 with per-user event key');
    p13bAssert((int) $rows[1]['recipient_user_id'] === $mgr2Id && $rows[1]['event_key'] === 'mgr-void-submit:42:u' . $mgr2Id, 'Second row targets active manager 2 with per-user event key');
    p13bAssert($rows[0]['title'] === 'Cashier Void Request #42' && $rows[0]['body'] === 'Cashier requested PHP 250.00 void.' && $rows[0]['target_url'] === '/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids', 'Manager notification stores exact title, body, and deep-link target_url');

    // 2. Idempotent replay of notifyAccountingManagers
    $replayCount = $svc->notifyAccountingManagers(
        'mgr-void-submit:42',
        'Cashier Void Request #42',
        'Cashier requested PHP 250.00 void.',
        '/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids',
        $corePdo
    );
    p13bAssert($replayCount === 0, 'Re-calling notifyAccountingManagers with same eventKeyPrefix returns 0');
    $totalAfterReplay = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    p13bAssert($totalAfterReplay === 2, 'Row count remains 2 after idempotent replay');

    // 3. notifyStaffWorkflowDecision first call + replay + exact payload
    $firstDecision = $svc->notifyStaffWorkflowDecision(
        $cashierUserId,
        'cashier-void-decision:42:Approved',
        'Void #42 Approved',
        'Manager approved refund.',
        '/modules/payment/pages/cashier/school-sale-void-requests.php'
    );
    p13bAssert($firstDecision === true, 'notifyStaffWorkflowDecision returns true on first call');

    $replayDecision = $svc->notifyStaffWorkflowDecision(
        $cashierUserId,
        'cashier-void-decision:42:Approved',
        'Void #42 Approved',
        'Manager approved refund.',
        '/modules/payment/pages/cashier/school-sale-void-requests.php'
    );
    p13bAssert($replayDecision === false, 'notifyStaffWorkflowDecision returns false on duplicate replay');

    $stmt = $payPdo->prepare('SELECT recipient_user_id, event_key, title, body, target_url FROM payment_notifications WHERE recipient_user_id = ? AND event_key = ?');
    $stmt->execute([$cashierUserId, 'cashier-void-decision:42:Approved']);
    $decisionRow = $stmt->fetch();
    p13bAssert(is_array($decisionRow), 'Staff workflow decision row exists in payment_notifications');
    p13bAssert(
        $decisionRow['title'] === 'Void #42 Approved'
        && $decisionRow['body'] === 'Manager approved refund.'
        && $decisionRow['target_url'] === '/modules/payment/pages/cashier/school-sale-void-requests.php',
        'Staff workflow decision stores exact title, body, and target_url'
    );

    // 4. Invalid recipient or empty event key returns false without throwing
    p13bAssert($svc->notifyStaffWorkflowDecision(0, 'evt:1', 'T', 'B', '/u') === false, 'Invalid recipient 0 returns false without throwing');
    p13bAssert($svc->notifyStaffWorkflowDecision(-5, 'evt:2', 'T', 'B', '/u') === false, 'Negative recipient returns false without throwing');
    p13bAssert($svc->notifyStaffWorkflowDecision($cashierUserId, '   ', 'T', 'B', '/u') === false, 'Empty/whitespace event key returns false without throwing');
    p13bAssert($svc->notifyAccountingManagers('   ', 'T', 'B', '/u', $corePdo) === 0, 'Empty eventKeyPrefix in notifyAccountingManagers returns 0 without throwing');

    // =========================================================================
    // Task 2: Recent Decisions Read-Only History & 4-API Notification Contracts
    // =========================================================================

    // Seed shared student + billing + billing_item for OR-03 and OR-04 tests
    $payPdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (9001, '2026-P13B-01', 'Phase13B Test Student', 'BSIT', '1', 'Enrolled')");
    $studentId = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('P13B Category', 1, 'Active')");
    $catId = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO fees (fee_name, category_id, default_amount, status) VALUES ('Tuition Fee', {$catId}, '1000.00', 'Active')");
    $feeId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status) VALUES (?, '2026-2027', '1st', 'Assessment', '1000.00', '0.00', '1000.00', 'Unpaid')")
        ->execute([$studentId]);
    $billingId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, amount, paid_amount, remaining_amount, status, source_context) VALUES (?, ?, 'Tuition Fee', '1000.00', '0.00', '1000.00', 'Unpaid', 'Assessment')")
        ->execute([$billingId, $feeId]);
    $billingItemId = (int) $payPdo->lastInsertId();

    // 5. BillingCorrectionRequestService::listRecentDecisions()
    $insCorr = $payPdo->prepare(
        "INSERT INTO billing_correction_requests (
            billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot,
            original_amount, original_paid_amount, original_remaining_amount, original_item_status,
            requested_amount, requested_delta, reason, before_snapshot, requested_after_snapshot,
            correlation_id, status, requested_by, requested_by_name, approved_by, approved_by_name,
            decision_reason, created_at, decided_at
        ) VALUES (?, ?, ?, 'AMOUNT_CHANGE', 'Tuition Fee', '1000.00', '0.00', '1000.00', 'Unpaid', ?, ?, ?, '{}', '{}', ?, ?, ?, 'Accounting Officer', ?, ?, ?, ?, ?)"
    );
    $insCorr->execute([$billingItemId, $billingId, $studentId, '950.00', '-50.00', 'Pending corr', '11111111-1111-4111-8111-111111111101', 'PendingManagerReview', $officerId, null, null, null, '2026-12-20 08:00:00', null]);
    $insCorr->execute([$billingItemId, $billingId, $studentId, '900.00', '-100.00', 'Approved corr', '11111111-1111-4111-8111-111111111102', 'ApprovedPendingPosting', $officerId, $mgr1Id, 'Active Manager 1', 'Verified discount memo', '2026-12-20 09:00:00', '2026-12-20 10:00:00']);
    $approvedCorrId = (int) $payPdo->lastInsertId();
    $insCorr->execute([$billingItemId, $billingId, $studentId, '850.00', '-150.00', 'Rejected corr', '11111111-1111-4111-8111-111111111103', 'Rejected', $officerId, $mgr1Id, 'Active Manager 1', 'Insufficient evidence', '2026-12-20 09:30:00', '2026-12-20 12:00:00']);
    $rejectedCorrId = (int) $payPdo->lastInsertId();
    $insCorr->execute([$billingItemId, $billingId, $studentId, '800.00', '-200.00', 'Stale corr', '11111111-1111-4111-8111-111111111104', 'Stale', $officerId, $mgr1Id, 'Active Manager 1', 'Snapshot changed', '2026-12-20 11:00:00', '2026-12-20 13:00:00']);

    $corrSvc = new BillingCorrectionRequestService($payPdo);
    $corrDecisions = $corrSvc->listRecentDecisions(20);
    p13bAssert(count($corrDecisions) === 2, 'BillingCorrectionRequestService::listRecentDecisions returns only decided approved/posted/rejected rows');
    p13bAssert((int) $corrDecisions[0]['correction_request_id'] === $rejectedCorrId && $corrDecisions[0]['status'] === 'Rejected', 'BillingCorrectionRequestService::listRecentDecisions orders newest decided first');
    p13bAssert((int) $corrDecisions[1]['correction_request_id'] === $approvedCorrId && $corrDecisions[1]['status'] === 'ApprovedPendingPosting', 'BillingCorrectionRequestService::listRecentDecisions places older decision second');
    p13bAssert($corrDecisions[0]['student_number'] === '2026-P13B-01' && $corrDecisions[0]['full_name'] === 'Phase13B Test Student', 'BillingCorrectionRequestService::listRecentDecisions joins student metadata');
    $corrCapped = $corrSvc->listRecentDecisions(1);
    p13bAssert(count($corrCapped) === 1 && (int) $corrCapped[0]['correction_request_id'] === $rejectedCorrId, 'BillingCorrectionRequestService::listRecentDecisions caps at requested limit');

    // 6. CashierSaleVoidService::listRecentDecisions()
    $payPdo->prepare("INSERT INTO cashier_transactions (transaction_number, transaction_type, student_id, cashier_user_id, fee_total, school_sale_total, grand_total, cash_received, change_amount, official_receipt_number, idempotency_key, correlation_id, status) VALUES ('TXN-P13B-1', 'SCHOOL_SALE', ?, ?, '0.00', '600.00', '600.00', '600.00', '0.00', 'OR-P13B-1', 'idem-p13b-1', '22222222-2222-4222-8222-222222222201', 'Completed')")
        ->execute([$studentId, $cashierUserId]);
    $txnId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO cash_sales (cashier_transaction_id, student_id, cashier_id, receipt_number, total_amount, cash_received, change_amount, sale_status) VALUES (?, ?, ?, 'OR-P13B-1', '600.00', '600.00', '0.00', 'Completed')")
        ->execute([$txnId, $studentId, $cashierUserId]);
    $saleId = (int) $payPdo->lastInsertId();
    $insSaleLine = $payPdo->prepare("INSERT INTO cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, variant_name_snapshot, quantity, unit_price_snapshot, line_total) VALUES (?, 'Uniforms', ?, ?, 1, '150.00', '150.00')");
    $lineIds = [];
    foreach (['PE Shirt', 'ID Lace', 'Polo', 'Jacket'] as $idx => $itemName) {
        $insSaleLine->execute([$saleId, $itemName, 'Size M']);
        $lineIds[$idx] = (int) $payPdo->lastInsertId();
    }
    $payPdo->prepare("INSERT INTO cashier_sale_voids (original_cashier_transaction_id, original_cash_sale_id, cashier_user_id, refund_slip_number, refund_total, cash_refunded, reason, idempotency_key, correlation_id, status, completed_at) VALUES (?, ?, ?, 'VOID-P13B-01', '150.00', '150.00', 'Executed refund', 'void-idem-1', '22222222-2222-4222-8222-222222222210', 'Completed', '2026-12-20 15:00:00')")
        ->execute([$txnId, $saleId, $cashierUserId]);
    $executedVoidId = (int) $payPdo->lastInsertId();

    $insVoidReq = $payPdo->prepare(
        "INSERT INTO cashier_sale_void_requests (
            original_cash_sale_id, original_cash_sale_line_id, original_cashier_transaction_id,
            requesting_cashier_user_id, quantity_snapshot, unit_price_snapshot, refund_total,
            item_name_snapshot, variant_name_snapshot, reason, status,
            approved_by, approved_at, rejected_by, rejected_at, decision_note,
            executed_by, cashier_sale_void_id, executed_at, correlation_id
        ) VALUES (?, ?, ?, ?, 1, '150.00', '150.00', ?, 'Size M', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insVoidReq->execute([$saleId, $lineIds[0], $txnId, $cashierUserId, 'PE Shirt', 'Pending void', 'Pending', null, null, null, null, null, null, null, null, '22222222-2222-4222-8222-222222222221']);
    $insVoidReq->execute([$saleId, $lineIds[1], $txnId, $cashierUserId, 'ID Lace', 'Approved void', 'Approved', $mgr1Id, '2026-12-20 11:00:00', null, null, 'OK to refund', null, null, null, '22222222-2222-4222-8222-222222222222']);
    $voidApprovedId = (int) $payPdo->lastInsertId();
    $insVoidReq->execute([$saleId, $lineIds[2], $txnId, $cashierUserId, 'Polo', 'Rejected void', 'Rejected', null, null, $mgr1Id, '2026-12-20 13:00:00', 'Item already worn', null, null, null, '22222222-2222-4222-8222-222222222223']);
    $voidRejectedId = (int) $payPdo->lastInsertId();
    $insVoidReq->execute([$saleId, $lineIds[3], $txnId, $cashierUserId, 'Jacket', 'Executed void', 'Executed', $mgr1Id, '2026-12-20 10:00:00', null, null, 'Verified return', $cashierUserId, $executedVoidId, '2026-12-20 15:00:00', '22222222-2222-4222-8222-222222222224']);
    $voidExecutedId = (int) $payPdo->lastInsertId();

    $voidSvc = new CashierSaleVoidService($payPdo, new PaymentAuditOutboxService($payPdo));
    $voidDecisions = $voidSvc->listRecentDecisions(20);
    p13bAssert(count($voidDecisions) === 3, 'CashierSaleVoidService::listRecentDecisions returns only Approved/Rejected/Executed rows');
    p13bAssert((int) $voidDecisions[0]['request_id'] === $voidExecutedId && $voidDecisions[0]['status'] === 'Executed', 'CashierSaleVoidService::listRecentDecisions puts newest Executed void first');
    p13bAssert((int) $voidDecisions[1]['request_id'] === $voidRejectedId && $voidDecisions[1]['status'] === 'Rejected', 'CashierSaleVoidService::listRecentDecisions puts Rejected void second');
    p13bAssert((int) $voidDecisions[2]['request_id'] === $voidApprovedId && $voidDecisions[2]['status'] === 'Approved', 'CashierSaleVoidService::listRecentDecisions puts oldest Approved void third');
    p13bAssert($voidDecisions[0]['refund_slip_number'] === 'VOID-P13B-01' && $voidDecisions[0]['student_number'] === '2026-P13B-01', 'CashierSaleVoidService::listRecentDecisions includes receipt/refund slip and student metadata');
    $voidCapped = $voidSvc->listRecentDecisions(2);
    p13bAssert(count($voidCapped) === 2 && (int) $voidCapped[0]['request_id'] === $voidExecutedId, 'CashierSaleVoidService::listRecentDecisions caps at requested limit');

    // 7. SchoolSalesDailyClosingService::listRecentDecisions()
    $insClosing = $payPdo->prepare(
        "INSERT INTO school_sales_daily_closings (
            business_date, cashier_user_id, opening_cash, cash_sales_total, approved_refunds_total,
            expected_cash, actual_cash, variance_amount, cashier_remarks, status,
            verified_by, verified_at, verification_remarks,
            escalated_by, escalated_at, escalation_reason,
            resolved_by, resolved_at, resolution_remarks, correlation_id
        ) VALUES (?, ?, '500.00', '1000.00', '0.00', '1500.00', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insClosing->execute(['2026-12-15', $cashierUserId, null, null, null, 'OPEN', null, null, null, null, null, null, null, null, null, '33333333-3333-4333-8333-333333333301']);
    $insClosing->execute(['2026-12-16', $cashierUserId, '1500.00', '0.00', 'Balanced', 'SUBMITTED', null, null, null, null, null, null, null, null, null, '33333333-3333-4333-8333-333333333302']);
    $insClosing->execute(['2026-12-17', $cashierUserId, '1500.00', '0.00', 'Balanced', 'VERIFIED', $officerId, '2026-12-17 18:00:00', 'Verified OK', null, null, null, null, null, null, '33333333-3333-4333-8333-333333333303']);
    $insClosing->execute(['2026-12-18', $cashierUserId, '1450.00', '-50.00', 'Short PHP 50', 'DISCREPANCY_ESCALATED', $officerId, '2026-12-18 18:00:00', 'Escalated shortage', $officerId, '2026-12-18 18:00:00', 'Escalated shortage', null, null, null, '33333333-3333-4333-8333-333333333304']);
    $insClosing->execute(['2026-12-19', $cashierUserId, '1480.00', '-20.00', 'Short PHP 20', 'RESOLVED', $officerId, '2026-12-19 17:00:00', 'Escalated', $officerId, '2026-12-19 17:00:00', 'Escalated', $mgr1Id, '2026-12-19 19:00:00', 'Resolved older variance', '33333333-3333-4333-8333-333333333305']);
    $closingOlderResolvedId = (int) $payPdo->lastInsertId();
    $insClosing->execute(['2026-12-20', $cashierUserId, '1525.00', '25.00', 'Over PHP 25', 'RESOLVED', $officerId, '2026-12-20 17:00:00', 'Escalated overage', $officerId, '2026-12-20 17:00:00', 'Escalated overage', $mgr2Id, '2026-12-20 20:00:00', 'Resolved newer overage', '33333333-3333-4333-8333-333333333306']);
    $closingNewerResolvedId = (int) $payPdo->lastInsertId();

    $closingSvc = new SchoolSalesDailyClosingService($payPdo);
    $closingDecisions = $closingSvc->listRecentDecisions(20);
    p13bAssert(count($closingDecisions) === 2, 'SchoolSalesDailyClosingService::listRecentDecisions returns only RESOLVED escalated closings');
    p13bAssert((int) $closingDecisions[0]['closing_id'] === $closingNewerResolvedId && $closingDecisions[0]['resolution_remarks'] === 'Resolved newer overage', 'SchoolSalesDailyClosingService::listRecentDecisions orders newest resolved_at first');
    p13bAssert((int) $closingDecisions[1]['closing_id'] === $closingOlderResolvedId && $closingDecisions[1]['resolution_remarks'] === 'Resolved older variance', 'SchoolSalesDailyClosingService::listRecentDecisions orders older resolved_at second');
    $closingCapped = $closingSvc->listRecentDecisions(1);
    p13bAssert(count($closingCapped) === 1 && (int) $closingCapped[0]['closing_id'] === $closingNewerResolvedId, 'SchoolSalesDailyClosingService::listRecentDecisions caps at requested limit');

    // 8. Static contract checks for all 4 Manager approval APIs & navbar bell notification reader
    $bellNotifSrc = (string) file_get_contents(ROOT_PATH . '/includes/notifications.php');
    p13bAssert(
        str_contains($bellNotifSrc, "'accounting_manager'")
        && str_contains($bellNotifSrc, "'cashier'")
        && str_contains($bellNotifSrc, "'accounting_officer'")
        && str_contains($bellNotifSrc, "'student'"),
        'includes/notifications.php allows accounting_manager and cashier in navbar bell payment notifications'
    );

    $readyApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/ready-to-bill.php');
    p13bAssert(
        str_contains($readyApiSrc, 'PaymentNotificationService')
        && str_contains($readyApiSrc, 'notifyAccountingManagers(')
        && str_contains($readyApiSrc, 'notifyStaffWorkflowDecision(')
        && str_contains($readyApiSrc, 'mgr-bulk-submit:')
        && str_contains($readyApiSrc, 'off-bulk-decision:')
        && str_contains($readyApiSrc, 'assignment_id')
        && str_contains($readyApiSrc, ':a{$assignmentId}')
        && str_contains($readyApiSrc, '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php')
        && str_contains($readyApiSrc, '/modules/payment/pages/accounting/student-billing-invoicing.php'),
        'ready-to-bill.php wires cross-portal Manager & Officer notifications and disambiguates return-assessment with assignment_id'
    );

    $corrApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/billing-corrections.php');
    p13bAssert(
        str_contains($corrApiSrc, 'PaymentNotificationService')
        && str_contains($corrApiSrc, 'notifyAccountingManagers(')
        && str_contains($corrApiSrc, 'notifyStaffWorkflowDecision(')
        && str_contains($corrApiSrc, 'mgr-corr-submit:')
        && str_contains($corrApiSrc, 'off-corr-decision:')
        && str_contains($corrApiSrc, "'list_recent_decisions'")
        && str_contains($corrApiSrc, 'listRecentDecisions(')
        && str_contains($corrApiSrc, "'billing.correction.approve'"),
        'billing-corrections.php wires notifications and Manager-guarded list_recent_decisions'
    );

    $voidApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/cashier/school-sale-voids.php');
    p13bAssert(
        str_contains($voidApiSrc, 'PaymentNotificationService')
        && str_contains($voidApiSrc, 'notifyAccountingManagers(')
        && str_contains($voidApiSrc, 'notifyStaffWorkflowDecision(')
        && str_contains($voidApiSrc, 'mgr-void-submit:')
        && str_contains($voidApiSrc, 'cashier-void-decision:')
        && str_contains($voidApiSrc, "'recent_decisions'")
        && str_contains($voidApiSrc, 'listRecentDecisions(')
        && str_contains($voidApiSrc, "'cashier.void.approve'"),
        'school-sale-voids.php wires notifications and Manager-guarded recent_decisions'
    );

    $closingApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/cashier/school-sales-daily-closing.php');
    p13bAssert(
        str_contains($closingApiSrc, 'PaymentNotificationService')
        && str_contains($closingApiSrc, 'notifyAccountingManagers(')
        && str_contains($closingApiSrc, 'notifyStaffWorkflowDecision(')
        && str_contains($closingApiSrc, 'mgr-closing-escalate:')
        && str_contains($closingApiSrc, 'closing-resolved:')
        && str_contains($closingApiSrc, '/modules/payment/pages/accounting/collection-reporting-integrated.php')
        && str_contains($closingApiSrc, '/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items')
        && str_contains($closingApiSrc, "'recent_decisions'")
        && str_contains($closingApiSrc, 'listRecentDecisions(')
        && str_contains($closingApiSrc, "paymentEffectivePermission(\$role, 'cashier.void.approve')"),
        'school-sales-daily-closing.php wires notifications, routes Cashier to payment-collection-portal.php?view=school-items, and guards GET recent_decisions'
    );

    // =========================================================================
    // Task 3: Credit Pool Bugfix, Pending Jump Pill, Modal Tabs & Read-Only SLA
    // =========================================================================
    $dashPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/dashboard.php');
    $concernPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/payment-concern-portal.php');
    $corrJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/billing-correction-approvals.js');
    $voidJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/cashier-void-approvals.js');
    $closingJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/school-sales-closing-workspace.js');
    $dashCss = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/css/accounting-admin-dashboard.css');

    // 9. Live MariaDB test: Student Credit Pool SQL in dashboard.php (Bugfix #6a)
    $insCredit = $payPdo->prepare(
        "INSERT INTO student_credit_ledger (
            idempotency_key, student_id, entry_type, source_type, amount,
            reference_number, reason, actor_user_id, approved_by, correlation_id
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insCredit->execute(['p13b-cred-1', $studentId, 'CREDIT_DEPOSIT', 'OVERPAYMENT', '1250.00', 'REF-CR-1', 'Overpayment deposit', $officerId, $mgr1Id, '44444444-4444-4444-8444-444444444401']);
    $insCredit->execute(['p13b-cred-2', $studentId, 'CREDIT_APPLICATION', 'OVERPAYMENT', '250.00', 'REF-CR-2', 'Applied to balance', $officerId, $mgr1Id, '44444444-4444-4444-8444-444444444402']);

    $creditSqlMatch = [];
    $hasCreditSql = preg_match('/\$pdo->query\(\s*"(SELECT COALESCE\(SUM\(CASE[\s\S]*?FROM student_credit_ledger)"\s*\)/', $dashPhp, $creditSqlMatch) === 1;
    p13bAssert($hasCreditSql, 'dashboard.php defines student_credit_ledger pool SQL expression');
    $creditRaw = $hasCreditSql ? trim((string) ($payPdo->query($creditSqlMatch[1])->fetchColumn() ?: '0.00')) : '0.00';
    $creditPool = str_starts_with($creditRaw, '-') ? '0.00' : PaymentMoney::fromDecimalString($creditRaw)->toDecimalString();
    p13bAssert($creditPool === '1000.00', "dashboard.php student_credit_ledger SQL computes 1000.00 from +1250.00 deposit and -250.00 application (got {$creditPool})");

    // 10. Live MariaDB test: Expiring Bulk Billing Runs (< 48h) query on ready_billing_runs
    $payPdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', {$mgr1Id})");
    $ayId = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES ({$ayId}, '1st', '1st Sem 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', NOW(), {$mgr1Id}, {$mgr1Id})");
    $termId = (int) $payPdo->lastInsertId();
    $insRun = $payPdo->prepare(
        "INSERT INTO ready_billing_runs (
            academic_term_id, operation, revision_no, actor_id, submitted_by,
            submitted_at, expires_at, request_key, session_hash, manifest_hash, confirmed_manifest, status
        ) VALUES (?, 'Generate', 1, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? HOUR), ?, ?, ?, '{}', ?)"
    );
    $insRun->execute([$termId, $officerId, $officerId, 12, str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), 'SUBMITTED']);
    $insRun->execute([$termId, $officerId, $officerId, 36, str_repeat('d', 64), str_repeat('b', 64), str_repeat('c', 64), 'RESUBMITTED']);
    $insRun->execute([$termId, $officerId, $officerId, 72, str_repeat('e', 64), str_repeat('b', 64), str_repeat('c', 64), 'SUBMITTED']);
    $insRun->execute([$termId, $officerId, $officerId, -2, str_repeat('f', 64), str_repeat('b', 64), str_repeat('c', 64), 'SUBMITTED']);
    $insRun->execute([$termId, $officerId, $officerId, 10, str_repeat('1', 64), str_repeat('b', 64), str_repeat('c', 64), 'POSTED']);

    $expiringSqlMatch = [];
    $hasExpiringSql = preg_match('/\$oversight\[\'expiring_bulk_runs\'\]\s*=\s*\(int\)\s*\$pdo->query\(\s*"([^"]+)"\s*\)->fetchColumn\(\);/', $dashPhp, $expiringSqlMatch) === 1;
    p13bAssert($hasExpiringSql, 'dashboard.php defines expiring_bulk_runs query against ready_billing_runs.expires_at');
    $expiringCount = $hasExpiringSql ? (int) $payPdo->query($expiringSqlMatch[1])->fetchColumn() : -1;
    p13bAssert($expiringCount === 2, "dashboard.php expiring_bulk_runs SQL returns 2 runs expiring within 48h (got {$expiringCount})");

    // 11. Live MariaDB test: SLA At-Risk & On-Duty Officers queries against staging_payment_schema.sql
    $insConcern = $payPdo->prepare("INSERT INTO payment_concerns (student_id, receipt_path, verification_status, ocr_status) VALUES (?, '/uploads/test.jpg', 'Pending', 'Not Scanned')");
    $insWf = $payPdo->prepare(
        "INSERT INTO payment_concern_workflows (
            concern_id, student_number_snapshot, concern_category, hellomoney_reference,
            claimed_payment_date, claimed_amount, concern_description, workflow_status
        ) VALUES (?, '2026-P13B-01', 'Payment Not Reflected', ?, '2026-12-18', '500.00', 'Test concern', ?)"
    );
    $insSla = $payPdo->prepare(
        "INSERT INTO payment_concern_sla_tracking (
            concern_id, target_business_days, started_at, sla_due_at, is_paused, completed_at
        ) VALUES (?, 3, DATE_ADD(NOW(), INTERVAL ? HOUR), DATE_ADD(NOW(), INTERVAL ? HOUR), ?, IF(? = 1, NOW(), NULL))"
    );
    $slaFixtures = [
        ['HM-P13B-01', 'Under Review', -96, -4, 0, 0], // Breached open
        ['HM-P13B-02', 'Waiting for Bank Verification', -96, -4, 1, 0], // Paused
        ['HM-P13B-03', 'Submitted', -12, 48, 0, 0], // On track
        ['HM-P13B-04', 'Resolved', -96, -4, 0, 1], // Resolved
    ];
    foreach ($slaFixtures as [$hmRef, $wfStatus, $startedOffsetHrs, $dueOffsetHrs, $paused, $isCompleted]) {
        $insConcern->execute([$studentId]);
        $cid = (int) $payPdo->lastInsertId();
        $insWf->execute([$cid, $hmRef, $wfStatus]);
        $insSla->execute([$cid, $startedOffsetHrs, $dueOffsetHrs, $paused, $isCompleted]);
    }

    $insAvail = $payPdo->prepare(
        "INSERT INTO payment_concern_staff_availability (
            staff_user_id, staff_name, role_key, availability_status, last_status_change_at
        ) VALUES (?, ?, ?, ?, NOW())"
    );
    $insAvail->execute([201, 'Officer One', 'accounting_officer', 'Available']);
    $insAvail->execute([202, 'Officer Two', 'accounting_officer', 'Available']);
    $insAvail->execute([203, 'Officer Busy', 'accounting_officer', 'Busy']);
    $insAvail->execute([204, 'Officer Off', 'accounting_officer', 'Offline']);
    $insAvail->execute([205, 'Manager Avail', 'accounting_manager', 'Available']);

    $dashSlaSqlMatch = [];
    $hasDashSlaSql = preg_match('/\$oversight\[\'sla_at_risk_concerns\'\]\s*=\s*\(int\)\s*\$pdo->query\(\s*"([^"]+)"\s*\)->fetchColumn\(\);/s', $dashPhp, $dashSlaSqlMatch) === 1;
    p13bAssert($hasDashSlaSql, 'dashboard.php defines sla_at_risk_concerns query against payment_concern_sla_tracking');
    $dashSlaCount = $hasDashSlaSql ? (int) $payPdo->query($dashSlaSqlMatch[1])->fetchColumn() : -1;
    p13bAssert($dashSlaCount === 1, "dashboard.php sla_at_risk_concerns SQL returns 1 open unpaused breached concern (got {$dashSlaCount})");

    $portalSlaSqlMatch = [];
    $hasPortalSlaSql = preg_match('/\$mgrOversight\[\'sla_at_risk_count\'\]\s*=\s*\(int\)\s*\$pdo->query\(\s*"([^"]+)"\s*\)->fetchColumn\(\);/s', $concernPhp, $portalSlaSqlMatch) === 1;
    p13bAssert($hasPortalSlaSql, 'payment-concern-portal.php defines Manager read-only sla_at_risk_count query');
    $portalSlaCount = $hasPortalSlaSql ? (int) $payPdo->query($portalSlaSqlMatch[1])->fetchColumn() : -1;
    p13bAssert($portalSlaCount === 1, "payment-concern-portal.php SLA at-risk SQL returns 1 (got {$portalSlaCount})");

    $portalAvailSqlMatch = [];
    $hasPortalAvailSql = preg_match('/\$mgrOversight\[\'on_duty_officers_available\'\]\s*=\s*\(int\)\s*\$pdo->query\(\s*"([^"]+)"\s*\)->fetchColumn\(\);/s', $concernPhp, $portalAvailSqlMatch) === 1;
    p13bAssert($hasPortalAvailSql, 'payment-concern-portal.php defines Manager read-only on_duty_officers_available query');
    $portalAvailCount = $hasPortalAvailSql ? (int) $payPdo->query($portalAvailSqlMatch[1])->fetchColumn() : -1;
    p13bAssert($portalAvailCount === 2, "payment-concern-portal.php On-Duty Officers SQL returns 2 available accounting_officer rows (got {$portalAvailCount})");

    // 12. Static UI/RBAC/CSS/JS checks for Task 3
    p13bAssert(
        str_contains($dashPhp, "entry_type = 'CREDIT_DEPOSIT'")
        && str_contains($dashPhp, "'CREDIT_APPLICATION'")
        && str_contains($dashPhp, "'CREDIT_REFUND'")
        && !str_contains($dashPhp, "entry_type = 'CREDIT'"),
        'dashboard.php uses canonical CREDIT_DEPOSIT/CREDIT_APPLICATION/CREDIT_REFUND enum values'
    );
    p13bAssert(
        str_contains($dashPhp, 'mgr-pending-pill')
        && str_contains($dashPhp, 'href="#managerTaskReminders"')
        && str_contains($dashPhp, 'mgr-expiry-soon')
        && str_contains($dashPhp, 'SLA At-Risk'),
        'dashboard.php renders top-header Pending jump pill, < 48h expiring badge, and SLA At-Risk indicator'
    );
    p13bAssert(
        !str_contains($dashPhp, 'class="modal fade mgr-modal"')
        && substr_count($dashPhp, 'class="modal-content mgr-modal"') === 3
        && substr_count($dashPhp, 'class="mgr-modal-tabs"') === 3,
        'dashboard.php places mgr-modal on modal-content (not outer modal fade) and includes mgr-modal-tabs in all 3 modals'
    );

    $mgrStart = strpos($concernPhp, '<?php if ($isManagerReadOnly): ?>');
    $offMarker = $mgrStart !== false ? strpos($concernPhp, 'payment-operational-tables.css', $mgrStart) : false;
    $mgrBranchHtml = ($mgrStart !== false && $offMarker !== false) ? substr($concernPhp, $mgrStart, $offMarker - $mgrStart) : '';
    $offBranchHtml = $offMarker !== false ? substr($concernPhp, $offMarker) : '';
    p13bAssert(
        str_contains($mgrBranchHtml, 'SLA At-Risk / Breached')
        && str_contains($mgrBranchHtml, 'On-Duty Officers Available')
        && !str_contains($mgrBranchHtml, 'pcwSetAvailability')
        && !str_contains($mgrBranchHtml, 'action_concern')
        && !str_contains($mgrBranchHtml, 'scanConcernOCR')
        && !str_contains($offBranchHtml, 'mgrConcernSlaAtRiskChip')
        && !str_contains($offBranchHtml, 'mgrConcernOnDutyOfficersChip'),
        'payment-concern-portal.php renders read-only SLA & On-Duty Officer counters exclusively in Manager branch with zero write controls'
    );

    p13bAssert(
        str_contains($corrJs, 'list_recent_decisions')
        && str_contains($corrJs, 'data-corr-tab')
        && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $corrJs),
        'billing-correction-approvals.js wires list_recent_decisions modal tabs with zero float money ops'
    );
    p13bAssert(
        str_contains($voidJs, 'recent_decisions')
        && str_contains($voidJs, 'data-void-tab')
        && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $voidJs),
        'cashier-void-approvals.js wires recent_decisions modal tabs with zero float money ops'
    );
    p13bAssert(
        str_contains($closingJs, 'recent_decisions')
        && str_contains($closingJs, 'data-closing-tab')
        && (bool) preg_match('/\bRESOLVED\s*:/', $closingJs)
        && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $closingJs),
        'school-sales-closing-workspace.js wires recent_decisions modal tabs, RESOLVED statusBadge, and zero float money ops'
    );
    p13bAssert(
        str_contains($dashCss, '.mgr-pending-pill')
        && str_contains($dashCss, '.mgr-expiry-soon')
        && str_contains($dashCss, '.mgr-modal-tabs'),
        'accounting-admin-dashboard.css defines .mgr-pending-pill, .mgr-expiry-soon, and .mgr-modal-tabs'
    );
    p13bAssert(
        (bool) preg_match('/\.accounting-dashboard\s*,\s*\.mgr-modal\s*\{[^}]*--acct-panel\s*:/s', $dashCss)
        && (bool) preg_match('/\[data-theme="dark"\]\s+\.accounting-dashboard\s*,\s*\[data-theme="dark"\]\s+\.mgr-modal\s*\{[^}]*--acct-ink\s*:/s', $dashCss),
        'accounting-admin-dashboard.css scopes --acct-* custom properties to reparented .mgr-modal in both light and dark modes'
    );

    // =========================================================================
    // Task 4: Synced 7-Day Bulk Billing Expiry Countdown (OR-05) & CI Gate
    // =========================================================================
    $bulkPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php');
    $billJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/billing-invoicing.js');
    $gatePhp = (string) file_get_contents(ROOT_PATH . '/scripts/run-phase-gate.php');

    p13bAssert(
        str_contains($bulkPhp, 'function formatExpiryCountdown(')
        && str_contains($bulkPhp, '+08:00')
        && (bool) preg_match('/totalHours\s*<=\s*48/', $bulkPhp)
        && str_contains($bulkPhp, 'mgr-expiry-soon')
        && str_contains($bulkPhp, '<td>${expiryBadgeHtml}</td>')
        && str_contains($bulkPhp, 'mgr-mobile-card__meta mt-0">${s.included_count ?? \'—\'} / ${s.held_count ?? 0} · ${expiryBadgeHtml}</div>'),
        'bulk-billing-approvals.php defines formatExpiryCountdown (+08:00, <= 48h threshold) and renders mgr-expiry-soon in both desktop and mobile cards'
    );

    p13bAssert(
        str_contains($billJs, 'function formatExpiryCountdown(')
        && str_contains($billJs, '+08:00')
        && (bool) preg_match('/totalHours\s*<=\s*48/', $billJs)
        && str_contains($billJs, 'Awaiting Manager')
        && str_contains($billJs, 'mgr-expiry-soon')
        && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $billJs),
        'billing-invoicing.js defines formatExpiryCountdown (+08:00, <= 48h threshold), renders Awaiting Manager with mgr-expiry-soon, and has zero float money ops'
    );

    p13bAssert(
        str_contains($gatePhp, "'tests/phase13b-accounting-manager-workflow-mariadb-regression.php'"),
        'scripts/run-phase-gate.php registers tests/phase13b-accounting-manager-workflow-mariadb-regression.php'
    );

    // =========================================================================
    // Accounting Manager 3-Item Polish (Task 1: Payment Concerns Sidebar Link)
    // =========================================================================
    $configPhp = (string) file_get_contents(ROOT_PATH . '/config/config.php');
    $mgrGroupMatch = [];
    preg_match("/'ACCOUNTING MANAGER PORTAL'\s*=>\s*\[(.*?)\]/s", $configPhp, $mgrGroupMatch);
    $mgrGroupSlugs = [];
    if (!empty($mgrGroupMatch[1])) {
        preg_match_all("/'([^']+)'/", $mgrGroupMatch[1], $mSlugs);
        $mgrGroupSlugs = $mSlugs[1] ?? [];
    }
    p13bAssert(
        in_array('accounting/payment-concern-portal', $mgrGroupSlugs, true)
        && in_array('accounting_manager/bulk-billing-approvals', $mgrGroupSlugs, true),
        'ACCOUNTING MANAGER PORTAL navigation includes dedicated read-only payment-concern-portal link'
    );
    p13bAssert(
        paymentRoleAllowsPermission('accounting_manager', 'payment.concern.view')
        && paymentRoleAllowsPermission('accounting_manager', 'payment_concern.view')
        && !paymentRoleAllowsPermission('accounting_manager', 'payment.concern.verify')
        && !paymentRoleAllowsPermission('accounting_manager', 'payment.concern.decision')
        && !paymentRoleAllowsPermission('accounting_manager', 'payment.concern.evidence.review'),
        'Accounting Manager RBAC bundle allows read-only payment.concern.view while denying concern mutation capabilities'
    );

    // =========================================================================
    // Accounting Manager 3-Item Polish (Task 2: Direct Approval Modal Deep-Link)
    // =========================================================================
    p13bAssert(
        str_contains($corrApiSrc, '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections')
        && str_contains($voidApiSrc, '/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids')
        && str_contains($closingApiSrc, '/modules/payment/pages/accounting_manager/dashboard.php#modalCashDiscrepancies'),
        'OR-03, OR-04, and SS-BR-11 Manager notifications deep-link directly to their respective approval modals'
    );
    $deeplinkJsPath = ROOT_PATH . '/modules/payment/assets/js/manager-modal-deeplink.js';
    $deeplinkJs = is_file($deeplinkJsPath) ? (string) file_get_contents($deeplinkJsPath) : '';
    p13bAssert(
        is_file($deeplinkJsPath)
        && str_contains($dashPhp, 'manager-modal-deeplink.js?v=')
        && str_contains($deeplinkJs, '#modalBillingCorrections')
        && str_contains($deeplinkJs, '#modalCashierVoids')
        && str_contains($deeplinkJs, '#modalCashDiscrepancies')
        && str_contains($deeplinkJs, 'hashchange')
        && str_contains($deeplinkJs, 'bootstrap.Modal.getOrCreateInstance'),
        'dashboard.php loads manager-modal-deeplink.js which allowlists OR-03/OR-04/SS-BR-11 modals on load and hashchange'
    );

    // =========================================================================
    // Accounting Manager 3-Item Polish (Task 3: Float-Free PaymentMoney Display)
    // =========================================================================
    require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
    p13bAssert(
        PaymentMoney::formatPeso('40789.01') === '₱40,789.01'
        && PaymentMoney::formatPeso('40789.01', true) === '₱ 40,789.01'
        && PaymentMoney::formatPeso('-150.00') === '-₱150.00'
        && PaymentMoney::formatPeso('-150.00', true) === '-₱ 150.00'
        && PaymentMoney::formatPeso('0') === '₱0.00'
        && PaymentMoney::formatPeso('9999999999999.99') === '₱9,999,999,999,999.99'
        && PaymentMoney::signedCentavosFromDecimal('1250.5000') === 125050,
        'PaymentMoney::formatPeso and signedCentavosFromDecimal preserve exact centavos including negatives and large sums'
    );
    $floatRejected = false;
    try {
        PaymentMoney::signedCentavosFromDecimal(12.34);
    } catch (InvalidArgumentException $e) {
        $floatRejected = true;
    }
    p13bAssert($floatRejected, 'PaymentMoney::signedCentavosFromDecimal rejects binary floats');

    $reportPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/collection-reporting-integrated.php');
    $historyPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/payment-history-ledger-system.php');
    $historySvcPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/PaymentHistoryService.php');
    $historyJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/payment-history-ledger.js');
    p13bAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $reportPhp)
        && str_contains($reportPhp, 'PaymentMoney::formatPeso('),
        'collection-reporting-integrated.php uses PaymentMoney exact formatting with zero (float) casts'
    );
    p13bAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $historyPhp)
        && str_contains($historyPhp, 'PaymentMoney::formatPeso('),
        'payment-history-ledger-system.php uses PaymentMoney exact formatting with zero (float) casts'
    );
    p13bAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $historySvcPhp)
        && str_contains($historySvcPhp, 'PaymentMoney::signedCentavosFromDecimal('),
        'PaymentHistoryService.php computes ledger snapshots via PaymentMoney integer centavos with zero (float) casts'
    );
    p13bAssert(
        !str_contains($historyJs, 'toLocaleString(')
        && str_contains($historyJs, 'SMS2MoneyFormat')
        && str_contains($historyJs, 'moneyFmt.toCentavos'),
        'payment-history-ledger.js formats monetary amounts with SMS2MoneyFormat centavos instead of float toLocaleString'
    );

    echo "\nPhase 13B Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
}
