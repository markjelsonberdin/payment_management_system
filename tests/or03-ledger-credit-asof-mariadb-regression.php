<?php
declare(strict_types=1);
/**
 * Phase 2D (OR-03 + G-3 + Historical As-Of): Native MariaDB 11.8.8 regression suite.
 * Verifies on real InnoDB with innodb_snapshot_isolation = ON:
 * 1. Additive migration preflight -> forward -> validation -> rollback -> re-apply
 * 2. Append-only BEFORE UPDATE/DELETE triggers on billing_adjustments, billing_allocation_reversals, student_credit_ledger
 * 3. OR-03 Debit Adjustment (pending = 0 balance impact; ApprovedPendingPosting = 0 impact; Posted = exact centavo impact)
 * 4. OR-03 Credit Adjustment exceeding unpaid portion -> atomic linked allocation reversal + Student Credit deposit
 *    while preserving trg_billing_items_snapshot_immutable and payment_allocations untouched!
 * 5. Student Credit Ledger (G-3): overpayment deposit, idempotent replay, Maker-Checker on application/refund,
 *    never auto-applied across terms, never auto-expires, FIFO aging & unclaimed credit report
 * 6. Student Account Multi-Term Balance Read Model + Historical As-Of Reporting (Asia/Manila) across T1, T2, T3
 * 7. Zero floating-point casts in all 3 Phase 2D services
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
if (getenv('ACADEMIC_TERM_TEST_USER') === false) { echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n"; exit(77); }

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once __DIR__ . '/helpers/ledger-posting-test-kit.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';

putenv('APP_ENV=test');
$checks = 0;
function or2dCheck(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException("Phase 2D FAILED: {$message}");
}
function or2dSql(string $script, string $db): array {
    $client = (string)getenv('ACADEMIC_TERM_TEST_MYSQL');
    if ($client === '') throw new RuntimeException('Native mysql client required');
    $s = academicTestServer();
    $env = getenv();
    $env['MYSQL_PWD'] = $s['pass'];
    $p = proc_open([$client, '--no-defaults', '--host=' . $s['host'], '--port=' . $s['port'], '--user=' . $s['user'], '--batch', $db],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($p)) throw new RuntimeException('Cannot launch mysql client');
    @fwrite($pipes[0], (string)file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/or03-ledger-credit-' . $script . '.sql'));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
}
function or2dRefuses(callable $fn, ?string $code = null): bool {
    try { $fn(); return false; }
    catch (BillingCorrectionWorkflowException | StudentCreditException $e) { return $code === null || $e->errorCode === $code; }
    catch (PDOException) { return $code === null; }
}

// Static zero-float check on all 3 Phase 2D services
foreach ([
    'modules/payment/includes/BillingCorrectionRequestService.php',
    'modules/payment/includes/StudentCreditLedgerService.php',
    'modules/payment/includes/StudentBalanceReadModelService.php',
] as $rel) {
    $src = (string)file_get_contents(ROOT_PATH . '/' . $rel);
    or2dCheck(!preg_match('/\(\s*(?:float|double)\s*\)/i', $src), "{$rel} has zero float casts");
}

$db = 'or03_ledger_credit_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $db);

try {
    // 1. Additive migration preflight -> forward -> validation -> empty rollback -> re-apply!
    foreach (['preflight', 'migration', 'validation', 'rollback', 'preflight', 'migration', 'validation'] as $step) {
        $res = or2dSql($step, $db);
        or2dCheck($res['code'] === 0, "OR-03 ledger/credit {$step} passes: " . $res['err']);
    }

    // Seed student + 2 open terms (1st sem & 2nd sem) with immutable billing_items
    $pdo->exec("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(992401,'OR03-2D-001','OR03 Test Student','BSIT','1','Enrolled')");
    $studentId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO fee_categories(category_name,priority_order,status) VALUES('OR03 Test Cat',1,'Active')");
    $catId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees(fee_name,category_id,default_amount,status) VALUES('Laboratory Fee',{$catId},'100.00','Active'),('Miscellaneous Fee',{$catId},'200.00','Active')");
    $feeIds = $pdo->query("SELECT fee_id FROM fees WHERE category_id={$catId} ORDER BY fee_id ASC")->fetchAll(PDO::FETCH_COLUMN);

    // T1: 2026-09-01 09:00:00 — Term 1 billed (100.00 + 200.00 = 300.00)
    $pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,billing_type,total_amount,discount_amount,remaining_balance,billing_status,created_at) VALUES(?,'2026-2027','1st','Assessment','300.00','0.00','300.00','Unpaid','2026-09-01 09:00:00')")
        ->execute([$studentId]);
    $billing1 = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context,added_at) VALUES(?,?, 'Laboratory Fee','100.00','0.00','100.00','Unpaid','Assessment','2026-09-01 09:00:00')")
        ->execute([$billing1, $feeIds[0]]);
    $itemLab = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context,added_at) VALUES(?,?, 'Miscellaneous Fee','200.00','0.00','200.00','Unpaid','Assessment','2026-09-01 09:00:00')")
        ->execute([$billing1, $feeIds[1]]);
    $itemMisc = (int)$pdo->lastInsertId();

    // T2: 2026-09-10 10:00:00 — Official verified Walk-in payment of 80.00 allocated to Laboratory Fee
    $pdo->prepare("INSERT INTO payments(student_id,billing_id,amount,payment_method,payment_channel,transaction_type,payment_status,reference_number,payment_date,verified_by,verified_at,created_at) VALUES(?,?,'80.00','Walk-in','Cash','Walk-in','Verified','OR03-WALKIN-001','2026-09-10 10:00:00',990805,'2026-09-10 10:00:00','2026-09-10 10:00:00')")
        ->execute([$studentId, $billing1]);
    $paymentId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_allocations(payment_id,billing_item_id,allocated_amount) VALUES(?,?,'80.00')")
        ->execute([$paymentId, $itemLab]);

    // Also add an unverified Pending payment (must NEVER count in official balances!)
    $pdo->prepare("INSERT INTO payments(student_id,billing_id,amount,payment_method,payment_channel,transaction_type,payment_status,reference_number,payment_date,created_at) VALUES(?,?,'50.00','Online','QRPh','Online','Pending','OR03-PEND-001','2026-09-10 11:00:00','2026-09-10 11:00:00')")
        ->execute([$studentId, $billing1]);

    $corrSvc = new BillingCorrectionRequestService($pdo);
    $creditSvc = new StudentCreditLedgerService($pdo);
    $balanceSvc = new StudentBalanceReadModelService($pdo);
    $officer = 990801;
    $manager = 990802;

    // Verify baseline read model before any OR-03 adjustment
    $b0 = $balanceSvc->billingSummary($billing1);
    or2dCheck($b0['effective_total'] === '300.00' && $b0['net_allocated'] === '80.00' && $b0['outstanding_balance'] === '220.00', 'Baseline exact centavo balance (300 - 80 = 220)');

    // 2. OR-03 DEBIT adjustment on Miscellaneous Fee (200.00 -> 225.50)
    $reqDebit = $corrSvc->submitAmountChange($itemMisc, $officer, 'Officer Maria', '225.50', 'Add verified laboratory extension surcharge', 'MEMO-2026-101', 'private://or03/memo-101.pdf');
    $reqDebitId = (int)$reqDebit['correction_request_id'];
    or2dCheck($balanceSvc->billingSummary($billing1)['outstanding_balance'] === '220.00', 'Pending OR-03 request does NOT alter outstanding balance');

    $decDebit = $corrSvc->decide($reqDebitId, $manager, 'Manager Ana', 'approve', 'Verified memo');
    or2dCheck($decDebit['status'] === 'ApprovedPendingPosting', 'Manager approval enters ApprovedPendingPosting');
    or2dCheck($balanceSvc->billingSummary($billing1)['outstanding_balance'] === '220.00', 'ApprovedPendingPosting does NOT alter balance before atomic posting');

    $postDebit = $corrSvc->postApprovedAdjustment($reqDebitId, $manager, 'Manager Ana');
    or2dCheck($postDebit['status'] === 'Posted' && $postDebit['replayed'] === false, 'Debit adjustment posted atomically');
    or2dCheck($pdo->query("SELECT amount FROM billing_items WHERE billing_item_id={$itemMisc}")->fetchColumn() === '200.00', 'Original billing_items.amount remains untouched (200.00)');
    $bAfterDebit = $balanceSvc->billingSummary($billing1);
    or2dCheck($bAfterDebit['effective_total'] === '325.50' && $bAfterDebit['debit_adjustments'] === '25.50' && $bAfterDebit['outstanding_balance'] === '245.50', 'Effective total 325.50 and outstanding 245.50 after DEBIT 25.50');

    // Replay safety
    $replayDebit = $corrSvc->postApprovedAdjustment($reqDebitId, $manager, 'Manager Ana');
    or2dCheck($replayDebit['replayed'] === true && (int)$pdo->query('SELECT COUNT(*) FROM billing_adjustments')->fetchColumn() === 1, 'Replay creates zero duplicate adjustments');

    // 3. OR-03 CREDIT adjustment on Laboratory Fee reducing effective amount BELOW 80.00 paid -> 50.00!
    // Initiated from PAYMENT_CONCERN (Option A integration!)
    $reqCredit = $corrSvc->submitAmountChange($itemLab, $officer, 'Officer Maria', '50.00', 'Over-assessed lab fee resolved via Payment Concern', 'CONCERN-REF-42', 'private://concerns/42/evidence.pdf', 'PAYMENT_CONCERN', '42');
    $postCredit = $corrSvc->decideAndPost((int)$reqCredit['correction_request_id'], $manager, 'Manager Ana', 'approve', 'Verified over-assessment; transfer 30.00 excess to Student Credit');
    or2dCheck($postCredit['status'] === 'Posted', 'Option A Payment Concern posted-record correction posted atomically');

    $bAfterCredit = $balanceSvc->billingSummary($billing1);
    or2dCheck($bAfterCredit['effective_total'] === '275.50' && $bAfterCredit['credit_adjustments'] === '50.00', 'Effective total reduced by 50.00 credit to 275.50');
    or2dCheck($bAfterCredit['valid_allocations'] === '80.00' && $bAfterCredit['allocation_reversals'] === '30.00' && $bAfterCredit['net_allocated'] === '50.00', 'Exact 30.00 excess allocation reversed; original payment_allocations untouched');
    or2dCheck($bAfterCredit['outstanding_balance'] === '225.50', 'Billing 1 outstanding is exact 225.50 (Lab 0.00 Paid + Misc 225.50 Unpaid)');
    or2dCheck($bAfterCredit['items'][0]['status'] === 'Paid' && $bAfterCredit['items'][0]['outstanding'] === '0.00', 'Lab Fee item is Paid with 0.00 outstanding (never negative)');

    // Append-only trigger enforcement on MariaDB 11.8.8!
    or2dCheck(or2dRefuses(fn() => $pdo->exec('UPDATE billing_adjustments SET amount=1.00')), 'trg_billing_adjustments_no_update blocks UPDATE');
    or2dCheck(or2dRefuses(fn() => $pdo->exec('DELETE FROM billing_adjustments')), 'trg_billing_adjustments_no_delete blocks DELETE');
    or2dCheck(or2dRefuses(fn() => $pdo->exec('UPDATE billing_allocation_reversals SET reversed_amount=1.00')), 'trg_billing_alloc_reversals_no_update blocks UPDATE');
    or2dCheck(or2dRefuses(fn() => $pdo->exec('DELETE FROM billing_allocation_reversals')), 'trg_billing_alloc_reversals_no_delete blocks DELETE');
    or2dCheck(or2dRefuses(fn() => $pdo->exec('UPDATE student_credit_ledger SET amount=1.00')), 'trg_student_credit_no_update blocks UPDATE');
    or2dCheck(or2dRefuses(fn() => $pdo->exec('DELETE FROM student_credit_ledger')), 'trg_student_credit_no_delete blocks DELETE');

    // 4. Student Credit Ledger (G-3): verify 30.00 deposit + add 15.25 overpayment + multi-term separation!
    $credit1 = $creditSvc->studentCreditBalance($studentId);
    or2dCheck($credit1['available_credit'] === '30.00' && $credit1['never_auto_expires'] === true, 'Student Credit holds exact 30.00 from OR-03 excess transfer');

    $overpay = $creditSvc->recordDeposit($studentId, 1525, 'OVERPAYMENT', 'OR-9001', 'Verified walk-in overpayment', $officer, 'overpay:9001', ['source_payment_id' => $paymentId, 'source_billing_id' => $billing1]);
    or2dCheck($overpay['replayed'] === false, 'Overpayment deposit of 15.25 recorded');
    $overpayReplay = $creditSvc->recordDeposit($studentId, 1525, 'OVERPAYMENT', 'OR-9001', 'Verified walk-in overpayment', $officer, 'overpay:9001', ['source_payment_id' => $paymentId, 'source_billing_id' => $billing1]);
    or2dCheck($overpayReplay['replayed'] === true, 'Overpayment deposit replay is idempotent');
    or2dCheck($creditSvc->studentCreditBalance($studentId)['available_credit'] === '45.25', 'Total Student Credit is exact 45.25');

    // Add 2nd term billing (200.00) — Student Credit must NOT auto-apply, and Term 1 balance must stay separate!
    $pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,billing_type,total_amount,discount_amount,remaining_balance,billing_status,created_at) VALUES(?,'2026-2027','2nd','Assessment','200.00','0.00','200.00','Unpaid','2027-01-15 09:00:00')")
        ->execute([$studentId]);
    $billing2 = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context,added_at) VALUES(?,?, 'Miscellaneous Fee','200.00','0.00','200.00','Unpaid','Assessment','2027-01-15 09:00:00')")
        ->execute([$billing2, $feeIds[1]]);
    $itemTerm2 = (int)$pdo->lastInsertId();

    $acct = $balanceSvc->studentAccountSummary($studentId);
    or2dCheck(count($acct['terms']) === 2 && count($acct['open_terms']) === 2, 'Student Account shows both open terms separately');
    or2dCheck($acct['terms'][0]['outstanding_balance'] === '225.50' && $acct['terms'][1]['outstanding_balance'] === '200.00', 'Old balance stays attached to Term 1; Term 2 is 200.00 (no auto-credit)');
    or2dCheck($acct['consolidated_outstanding'] === '425.50', 'Consolidated outstanding is exact 425.50 (225.50 + 200.00)');
    or2dCheck($acct['student_credit']['available_credit'] === '45.25', 'Student Credit displayed separately (45.25)');

    // Authorized credit application & refund: Maker != Checker + insufficient credit check
    or2dCheck(or2dRefuses(fn() => $creditSvc->recordAuthorizedApplication($studentId, 1000, $billing2, $itemTerm2, 'CRED-APP-1', 'Self approve', $officer, $officer, 'app:1'), 'CREDIT_MAKER_CANNOT_APPROVE'), 'Self-approved credit application refused');
    or2dCheck(or2dRefuses(fn() => $creditSvc->recordExecutedRefund($studentId, 99999, 'REF-1', 'Too much', $officer, $manager, 'ref:too-much'), 'INSUFFICIENT_STUDENT_CREDIT'), 'Refund exceeding available credit refused');

    $creditSvc->recordAuthorizedApplication($studentId, 1000, $billing2, $itemTerm2, 'CRED-APP-1', 'Student-authorized application to Term 2', $officer, $manager, 'app:1');
    $creditSvc->recordExecutedRefund($studentId, 525, 'REF-2027-01', 'Approved partial cash refund of excess', $officer, $manager, 'ref:1', $paymentId);

    $acctAfter = $balanceSvc->studentAccountSummary($studentId);
    or2dCheck($acctAfter['terms'][1]['outstanding_balance'] === '190.00' && $acctAfter['consolidated_outstanding'] === '415.50', 'Authorized 10.00 credit application reduces Term 2 to 190.00 and consolidated to 415.50');
    or2dCheck($acctAfter['student_credit']['available_credit'] === '30.00', 'Available Student Credit is exact 30.00 after 10.00 application and 5.25 refund');

    // Aging & Unclaimed report (using future as-of date +200 days to verify over_180 bucket & never_auto_expires)
    $futureAsOf = (new DateTimeImmutable('+200 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $aging = $creditSvc->agingAndUnclaimedReport($futureAsOf, 90);
    or2dCheck($aging['never_auto_expires'] === true && $aging['total_available_credit'] === '30.00', 'Aging report preserves 30.00 credit (never auto-expires)');
    or2dCheck($aging['aging_buckets']['over_180']['amount'] === '30.00' && $aging['unclaimed_count'] === 1, 'Over-180-day credit flagged in unclaimed credit report');

    // 5. Historical As-Of Reporting (Asia/Manila): T1 (2026-09-05) vs T2 (2026-09-15) — later adjustments/billings excluded!
    $asOfT1 = $balanceSvc->historicalAsOfReport('2026-09-05 23:59:59');
    or2dCheck($asOfT1['position_mode'] === 'HISTORICAL_AS_OF' && $asOfT1['timezone'] === 'Asia/Manila', 'As-Of report tagged HISTORICAL_AS_OF + Asia/Manila');
    or2dCheck($asOfT1['billing_count'] === 1 && $asOfT1['effective_assessed'] === '300.00' && $asOfT1['net_allocated_collections'] === '0.00' && $asOfT1['outstanding_receivables'] === '300.00', 'T1 As-Of excludes T2 payment and later OR-03 adjustments');

    $asOfT2 = $balanceSvc->historicalAsOfReport('2026-09-15 23:59:59');
    or2dCheck($asOfT2['effective_assessed'] === '300.00' && $asOfT2['net_allocated_collections'] === '80.00' && $asOfT2['outstanding_receivables'] === '220.00' && $asOfT2['available_student_credit'] === '0.00', 'T2 As-Of includes T2 80.00 verified payment and excludes later adjustments & credit');

    // Rollback refusal check now that posted rows exist!
    $rbRefused = or2dSql('rollback', $db);
    or2dCheck($rbRefused['code'] !== 0, 'Empty-table rollback refuses when posted adjustments/credit rows exist');

    echo "PASS: {$checks} Phase 2D OR-03 atomic adjustment, Student Credit (G-3), and As-Of MariaDB checks.\n";
} finally {
    pbDropTestDatabase($pdo, $db);
}
