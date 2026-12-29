<?php
declare(strict_types=1);

/**
 * Phase 13C Live MariaDB 11.8.8 Regression Test:
 * Student Credit Application (Officer -> Manager) & Credit Refund (Cashier -> Manager -> Cashier) Workflow (G-3).
 *
 * Runs strictly on disposable schema `p13c_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditRequestService.php';

$pass = 0;
function p13cAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$payDb = 'p13c_pay_test';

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
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');
    // Re-importing the standalone additive Production SQL must be 100% idempotent
    $additiveSql = ROOT_PATH . '/database/migrations/phase13/stage_c_student_credit_requests_additive.sql';
    p13cAssert(is_file($additiveSql), 'Additive Production SQL stage_c_student_credit_requests_additive.sql exists');
    $importSql($payDb, $additiveSql);

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $creditLedger = new StudentCreditLedgerService($pdo);
    $balanceSvc = new StudentBalanceReadModelService($pdo);
    $reqSvc = new StudentCreditRequestService($pdo);

    p13cAssert($reqSvc->isSchemaReady(), 'StudentCreditRequestService reports schema ready');

    // Seed student, fee, billing, and unpaid billing item (PHP 2,000.00)
    $pdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (901, 5001, '2026-0901', 'Dela Cruz, Juan', 'BSIT', '2', 'Enrolled')");
    $pdo->exec("INSERT INTO fees (fee_id, fee_name, default_amount, is_required, status) VALUES (601, 'Computer Lab Fee', 2000.00, 1, 'Active')");
    $pdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (801, 901, 'Assessment', '2026-2027', '1st', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $pdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (701, 801, 601, 'Computer Lab Fee', 'Assessment', 2000.00, 0.00, 2000.00, 'Unpaid')");

    // Deposit PHP 1,500.00 Student Credit (e.g., from OR-03 overpayment)
    $dep = $creditLedger->recordDeposit(901, 150000, 'OR03_ADJUSTMENT', 'OR03-2026-0001', 'Overpayment transfer', 201, 'dep-901-1');
    p13cAssert(($dep['entry_type'] ?? '') === 'CREDIT_DEPOSIT', 'Seeded PHP 1,500.00 CREDIT_DEPOSIT for student 901');

    // Check summary before any requests
    $summary0 = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summary0['available_credit'] === '1500.00' && $summary0['reservable_credit'] === '1500.00' && count($summary0['unpaid_items']) === 1, 'Student credit summary shows 1500.00 available, 1500.00 reservable, and 1 unpaid item');

    // 1. Accounting Officer (user 301) submits CREDIT_APPLICATION for PHP 900.00
    $appReq = $reqSvc->submitApplicationRequest(901, 801, 701, '900.00', 'APP-REF-001', 'Apply student overpayment credit toward Computer Lab Fee', 301, 'idem-app-1');
    $appId = (int) $appReq['request_id'];
    p13cAssert($appId > 0 && $appReq['status'] === 'PendingManagerReview' && $appReq['request_type'] === 'CREDIT_APPLICATION' && $appReq['amount'] === '900.00', 'Officer submitted PendingManagerReview CREDIT_APPLICATION #1 for PHP 900.00');
    p13cAssert($reqSvc->pendingCount() === 1, 'pendingCount() returns 1');

    // Reservable credit drops to 600.00 while available remains 1500.00
    $summary1 = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summary1['available_credit'] === '1500.00' && $summary1['reserved_credit'] === '900.00' && $summary1['reservable_credit'] === '600.00', 'Pending request reserves PHP 900.00 leaving PHP 600.00 reservable');

    // 2. Over-commitment guard: Cashier (user 401) tries to request PHP 700.00 refund (> 600.00 reservable) -> MUST FAIL 409
    $overCommitted = false;
    try {
        $reqSvc->submitRefundRequest(901, '700.00', 'REF-OVER-1', 'Excess refund attempt', 401, 'idem-ref-over');
    } catch (StudentCreditException $e) {
        $overCommitted = ($e->errorCode === 'INSUFFICIENT_RESERVABLE_CREDIT' && $e->httpStatus === 409);
    }
    p13cAssert($overCommitted, 'Over-committing credit refund above reservable balance rejected with 409 INSUFFICIENT_RESERVABLE_CREDIT');

    // 3. Maker-Checker guard: Officer (301) tries to self-approve their own CREDIT_APPLICATION -> MUST FAIL 403
    $selfApproveBlocked = false;
    try {
        $reqSvc->decideRequest($appId, 'Approve', 'Self approval attempt', 301);
    } catch (StudentCreditException $e) {
        $selfApproveBlocked = ($e->errorCode === 'CREDIT_MAKER_CANNOT_APPROVE' && $e->httpStatus === 403);
    }
    p13cAssert($selfApproveBlocked, 'Maker-Checker blocks requester from approving their own CREDIT_APPLICATION');

    // 4. Manager (user 101) approves & atomically posts CREDIT_APPLICATION -> status Executed + credit_entry_id linked
    $appPosted = $reqSvc->decideRequest($appId, 'Approve', 'Verified student authorization form; approved for posting.', 101);
    p13cAssert(
        $appPosted['status'] === 'Executed'
        && (int) $appPosted['credit_entry_id'] > 0
        && (int) $appPosted['reviewed_by'] === 101,
        'Manager approval atomically posts CREDIT_APPLICATION to student_credit_ledger and marks request Executed'
    );

    // Verify StudentBalanceReadModelService reflects PHP 900.00 applied -> PHP 1,100.00 outstanding, PHP 600.00 remaining credit
    $pos = $balanceSvc->billingSummary(801);
    p13cAssert(
        $pos !== null
        && $pos['credit_applications'] === '900.00'
        && $pos['outstanding_balance'] === '1100.00',
        'StudentBalanceReadModelService reflects PHP 900.00 CREDIT_APPLICATION and PHP 1,100.00 outstanding balance'
    );
    $summary2 = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summary2['available_credit'] === '600.00' && $summary2['reserved_credit'] === '0.00' && $summary2['reservable_credit'] === '600.00', 'After posting application, student has PHP 600.00 available and PHP 0.00 reserved');

    // 5. Cashier (401) submits CREDIT_REFUND for PHP 400.00 -> Manager (101) approves -> status Approved (no outflow yet!)
    $refReq = $reqSvc->submitRefundRequest(901, '400.00', 'VOUCHER-REQ-01', 'Student requested partial cash refund of remaining credit', 401, 'idem-ref-1');
    $refId = (int) $refReq['request_id'];
    p13cAssert($refId > 0 && $refReq['status'] === 'PendingManagerReview' && $refReq['request_type'] === 'CREDIT_REFUND', 'Cashier submitted PendingManagerReview CREDIT_REFUND for PHP 400.00');

    $refApproved = $reqSvc->decideRequest($refId, 'Approve', 'Approved for counter disbursement.', 101);
    p13cAssert($refApproved['status'] === 'Approved' && $refApproved['credit_entry_id'] === null, 'Manager approval moves CREDIT_REFUND to Approved without prematurely deducting ledger');

    // Available credit is still 600.00 while reserved is 400.00 (reservable 200.00)
    $summary3 = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summary3['available_credit'] === '600.00' && $summary3['reserved_credit'] === '400.00' && $summary3['reservable_credit'] === '200.00', 'Approved refund keeps PHP 400.00 reserved until Cashier executes payout');

    // 6. Cashier tries to execute refund with empty execution reference -> MUST FAIL 422
    $missingRefBlocked = false;
    try {
        $reqSvc->executeApprovedRefund($refId, '   ', 401);
    } catch (StudentCreditException $e) {
        $missingRefBlocked = ($e->errorCode === 'CREDIT_REFERENCE_REQUIRED');
    }
    p13cAssert($missingRefBlocked, 'Executing approved refund without disbursement slip reference is rejected');

    // 7. Manager (101) tries to execute their own approved refund -> Maker-Checker MUST FAIL 403
    $mgrSelfExecBlocked = false;
    try {
        $reqSvc->executeApprovedRefund($refId, 'SLIP-2026-99', 101);
    } catch (StudentCreditException $e) {
        $mgrSelfExecBlocked = ($e->errorCode === 'CREDIT_MAKER_CANNOT_APPROVE' && $e->httpStatus === 403);
    }
    p13cAssert($mgrSelfExecBlocked, 'Approving Manager cannot self-execute cash refund disbursement');

    // 8. Cashier (401) executes approved refund with slip ref -> Executed + CREDIT_REFUND posted + available credit drops to 200.00
    $refExec = $reqSvc->executeApprovedRefund($refId, 'SLIP-2026-0042', 401);
    p13cAssert(
        $refExec['status'] === 'Executed'
        && (int) $refExec['credit_entry_id'] > 0
        && $refExec['execution_reference'] === 'SLIP-2026-0042',
        'Cashier executes approved CREDIT_REFUND, posting immutable CREDIT_REFUND ledger entry'
    );
    $summary4 = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summary4['available_credit'] === '200.00' && $summary4['reserved_credit'] === '0.00' && $summary4['reservable_credit'] === '200.00', 'After executed refund, student has PHP 200.00 remaining credit');

    // 9. Reject workflow releases reservation back to reservable pool
    $rejReq = $reqSvc->submitRefundRequest(901, '200.00', 'VOUCHER-REQ-02', 'Duplicate refund test', 401, 'idem-ref-2');
    $rejId = (int) $rejReq['request_id'];
    $summaryBeforeRej = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summaryBeforeRej['reservable_credit'] === '0.00', 'Pending PHP 200.00 refund reserves remaining credit');
    $rejected = $reqSvc->decideRequest($rejId, 'Reject', 'Student withdrew refund request.', 101);
    p13cAssert($rejected['status'] === 'Rejected' && $rejected['credit_entry_id'] === null, 'Manager Reject marks request Rejected with no ledger entry');
    $summaryAfterRej = $reqSvc->getStudentCreditSummary(901);
    p13cAssert($summaryAfterRej['reservable_credit'] === '200.00', 'Rejecting request releases PHP 200.00 back to reservable credit');

    // 10. Recent decisions & searchStudentsWithCredit
    $recent = $reqSvc->listRecentDecisions(20);
    p13cAssert(count($recent) === 3, 'listRecentDecisions returns all 3 Manager-decided requests');
    $search = $reqSvc->searchStudentsWithCredit('Dela Cruz');
    p13cAssert(count($search) === 1 && $search[0]['available_credit'] === '200.00', 'searchStudentsWithCredit finds student with exact PHP 200.00 balance');

    // 11. Zero PHP float casts in StudentCreditRequestService
    $svcSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/StudentCreditRequestService.php');
    p13cAssert(!preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $svcSrc), 'StudentCreditRequestService.php uses zero PHP float casts');

    // 12. API RBAC, CSRF, notifications, and zero-float static contract
    $apiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/student-credit-requests.php');
    p13cAssert(
        str_contains($apiSrc, 'requireAuth();')
        && str_contains($apiSrc, 'requireCsrf(')
        && str_contains($apiSrc, "'billing.correction.request'")
        && str_contains($apiSrc, "'cashier.void.request'")
        && str_contains($apiSrc, "'billing.correction.approve'")
        && str_contains($apiSrc, "'cashier.void.approve'")
        && str_contains($apiSrc, '/modules/payment/pages/accounting_manager/dashboard.php#modalStudentCredits')
        && str_contains($apiSrc, 'notifyAccountingManagers(')
        && str_contains($apiSrc, 'notifyStaffWorkflowDecision(')
        && !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $apiSrc),
        'student-credit-requests.php enforces RBAC, CSRF, #modalStudentCredits bell deep-links, and zero PHP float casts'
    );

    // 13. Manager, Officer, and Cashier UI + JS zero-float & zero raw alert/confirm checks
    $mgrDash = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/dashboard.php');
    $offBill = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/student-billing-invoicing.php');
    $cashVoid = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/cashier/school-sale-void-requests.php');
    $deeplinkJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/manager-modal-deeplink.js');
    $mgrJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/manager-student-credits.js');
    $offJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/officer-student-credits.js');
    $cashJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/cashier-credit-refunds.js');

    p13cAssert(
        str_contains($mgrDash, 'id="modalStudentCredits"')
        && (bool) preg_match('/manager-student-credits\.js\?v=([2-9]|\d{2,})/', $mgrDash)
        && str_contains($deeplinkJs, '#modalStudentCredits'),
        'Accounting Manager dashboard exposes #modalStudentCredits, loads manager-student-credits.js (>=v2), and allowlists deep-link'
    );
    p13cAssert(
        str_contains($offBill, 'id="officerStudentCreditsApp"')
        && (bool) preg_match('/officer-student-credits\.js\?v=([2-9]|\d{2,})/', $offBill)
        && str_contains($cashVoid, 'id="cashierCreditRefundsApp"')
        && (bool) preg_match('/cashier-credit-refunds\.js\?v=([2-9]|\d{2,})/', $cashVoid),
        'Officer billing and Cashier refund workspaces expose G-3 Student Credit tabs and JS controllers'
    );
    foreach (['manager-student-credits.js' => $mgrJs, 'officer-student-credits.js' => $offJs, 'cashier-credit-refunds.js' => $cashJs] as $jsName => $jsSrc) {
        p13cAssert(
            str_contains($jsSrc, 'SMS2MoneyFormat')
            && str_contains($jsSrc, 'smsPopup')
            && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $jsSrc)
            && !preg_match('/(?<!\.)\b(?:alert|confirm|prompt)\s*\(|\bwindow\.(?:alert|confirm|prompt)\s*\(/', $jsSrc),
            "{$jsName} uses SMS2MoneyFormat + smsPopup with zero float money ops and zero raw alert/confirm"
        );
    }

    echo "\nPhase 13C Student Credit Workflow Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}
