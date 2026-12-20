<?php
declare(strict_types=1);

require_once __DIR__ . '/../modules/payment/includes/BillingCorrectionRequestService.php';
require_once __DIR__ . '/../modules/payment/includes/StudentBalanceReadModelService.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE students (student_id INTEGER PRIMARY KEY, student_number TEXT, full_name TEXT)");
$pdo->exec("CREATE TABLE billing (billing_id INTEGER PRIMARY KEY, student_id INTEGER, academic_term_id INTEGER, academic_year TEXT, semester TEXT, billing_type TEXT DEFAULT 'Assessment', total_amount TEXT DEFAULT '0.00', discount_amount TEXT DEFAULT '0.00', remaining_balance TEXT DEFAULT '0.00', billing_status TEXT DEFAULT 'Unpaid', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE billing_items (billing_item_id INTEGER PRIMARY KEY, billing_id INTEGER, fee_id INTEGER, fee_name TEXT, amount TEXT, paid_amount TEXT, remaining_amount TEXT, status TEXT, source_context TEXT DEFAULT 'Assessment', added_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE billing_correction_requests (
    correction_request_id INTEGER PRIMARY KEY AUTOINCREMENT, billing_item_id INTEGER, billing_id INTEGER, student_id INTEGER,
    correction_type TEXT, source_module TEXT, source_reference_id TEXT, fee_name_snapshot TEXT,
    original_amount TEXT, original_paid_amount TEXT, original_remaining_amount TEXT, original_item_status TEXT,
    requested_amount TEXT, requested_delta TEXT, reason TEXT, evidence_reference TEXT, evidence_file_ref TEXT, evidence_content_hash TEXT,
    before_snapshot TEXT, requested_after_snapshot TEXT, correlation_id TEXT UNIQUE, status TEXT,
    requested_by INTEGER, requested_by_name TEXT, approved_by INTEGER, approved_by_name TEXT, decision_reason TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, decided_at TEXT, posted_at TEXT)");
$pdo->exec("CREATE TABLE billing_correction_request_events (
    correction_event_id INTEGER PRIMARY KEY AUTOINCREMENT, correction_request_id INTEGER, event_type TEXT,
    before_state TEXT, after_state TEXT, reason TEXT, actor_user_id INTEGER, actor_user_name TEXT,
    correlation_id TEXT UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE billing_adjustment_intents (
    adjustment_intent_id INTEGER PRIMARY KEY AUTOINCREMENT, correction_request_id INTEGER UNIQUE, billing_item_id INTEGER,
    billing_id INTEGER, student_id INTEGER, original_amount TEXT, requested_amount TEXT, adjustment_delta TEXT,
    posting_status TEXT, posting_block_reason TEXT, posting_group_key TEXT, posted_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE billing_adjustments (
    adjustment_id INTEGER PRIMARY KEY AUTOINCREMENT, posting_group_key TEXT, correction_request_id INTEGER, billing_item_id INTEGER,
    billing_id INTEGER, student_id INTEGER, adjustment_type TEXT, amount TEXT, business_reference TEXT UNIQUE,
    evidence_reference TEXT, reason TEXT, requested_by INTEGER, approved_by INTEGER, posted_by INTEGER,
    effective_posted_at TEXT DEFAULT CURRENT_TIMESTAMP, correlation_id TEXT)");
$pdo->exec("CREATE TABLE billing_allocation_reversals (
    reversal_id INTEGER PRIMARY KEY AUTOINCREMENT, posting_group_key TEXT, adjustment_id INTEGER, billing_item_id INTEGER,
    billing_id INTEGER, student_id INTEGER, payment_allocation_id INTEGER, reversed_amount TEXT, reason TEXT,
    effective_posted_at TEXT DEFAULT CURRENT_TIMESTAMP, correlation_id TEXT)");
$pdo->exec("CREATE TABLE student_credit_ledger (
    credit_entry_id INTEGER PRIMARY KEY AUTOINCREMENT, idempotency_key TEXT UNIQUE, student_id INTEGER, entry_type TEXT,
    source_type TEXT, amount TEXT, source_billing_id INTEGER, source_billing_item_id INTEGER, source_payment_id INTEGER,
    source_adjustment_id INTEGER, applied_billing_id INTEGER, applied_billing_item_id INTEGER, reference_number TEXT,
    reason TEXT, actor_user_id INTEGER, approved_by INTEGER, effective_posted_at TEXT DEFAULT CURRENT_TIMESTAMP, correlation_id TEXT)");

$pdo->exec("INSERT INTO students VALUES (1,'S000000001','Correction Test Student')");
$pdo->exec("INSERT INTO billing (billing_id,student_id,academic_year,semester,total_amount,discount_amount,remaining_balance,billing_status) VALUES (10,1,'2097-2098','1st','230.00','0.00','195.00','Partial')");
$pdo->exec("INSERT INTO billing_items (billing_item_id,billing_id,fee_name,amount,paid_amount,remaining_amount,status) VALUES (100,10,'Laboratory Fee','100.00','25.00','75.00','Partial'),(101,10,'RFID Fee','50.00','0.00','50.00','Unpaid'),(102,10,'SSC Fee','80.00','10.00','70.00','Partial')");

$checks = 0;
function correctionCheck(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

$service = new BillingCorrectionRequestService($pdo);

// Mandatory evidence guards
try { $service->submitAmountChange(100, 701, 'Officer', '90.00', 'Reason', '', 'private://doc-1'); correctionCheck(false, 'Missing evidence reference accepted'); }
catch (BillingCorrectionWorkflowException $e) { correctionCheck($e->errorCode === 'CORRECTION_EVIDENCE_REFERENCE_REQUIRED', 'Missing evidence reference rejected'); }

try { $service->submitAmountChange(100, 701, 'Officer', '90.00', 'Reason', 'MEMO-001', ''); correctionCheck(false, 'Missing evidence document accepted'); }
catch (BillingCorrectionWorkflowException $e) { correctionCheck($e->errorCode === 'CORRECTION_EVIDENCE_DOCUMENT_REQUIRED', 'Missing evidence document rejected'); }

try { $service->submitAmountChange(101, 701, 'Officer', '60.00', '', 'MEMO-002', 'private://doc-2'); correctionCheck(false, 'Missing reason accepted'); }
catch (BillingCorrectionWorkflowException $e) { correctionCheck($e->errorCode === 'CORRECTION_REASON_REQUIRED', 'Missing correction reason rejected'); }

// Submit & verify non-mutating
$submitted = $service->submitAmountChange(100, 701, 'Accounting Officer', '90.00', 'Registrar-confirmed fee correction', 'MEMO-2026-01', 'private://or03/memo-01.pdf');
$requestId = (int)$submitted['correction_request_id'];
correctionCheck($submitted['status'] === 'PendingManagerReview', 'Officer request enters pending Manager review');
correctionCheck($submitted['original_amount'] === '100.00' && $submitted['requested_amount'] === '90.00' && $submitted['requested_delta'] === '-10.00', 'Exact decimal original, requested, and delta stored');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_correction_request_events')->fetchColumn() === 1, 'Submission writes immutable request event');

try { $service->submitAmountChange(100, 701, 'Accounting Officer', '95.00', 'duplicate', 'MEMO-DUP', 'private://dup'); correctionCheck(false, 'Duplicate open request accepted'); }
catch (BillingCorrectionWorkflowException $e) { correctionCheck($e->errorCode === 'CORRECTION_ALREADY_OPEN', 'Only one open correction request per billing item'); }

try { $service->decide($requestId, 701, 'Accounting Officer', 'approve', 'same maker'); correctionCheck(false, 'Maker self-approved correction'); }
catch (BillingCorrectionWorkflowException $e) { correctionCheck($e->errorCode === 'CORRECTION_MAKER_CANNOT_APPROVE', 'Correction maker cannot approve own request'); }

// Manager approval is separate from posting (ApprovedPendingPosting -> zero adjustments posted yet)
$approved = $service->decide($requestId, 702, 'Accounting Manager', 'approve', 'Evidence verified against Registrar source');
correctionCheck($approved['status'] === 'ApprovedPendingPosting', 'Manager approval advances request to ApprovedPendingPosting');
correctionCheck($approved['adjustment_intent']['posting_status'] === 'AwaitingLedgerIntegration', 'Approval creates adjustment intent before atomic posting');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_adjustments')->fetchColumn() === 0, 'Approval alone does not post adjustment');

// Atomic posting + idempotent replay
$posted = $service->postApprovedAdjustment($requestId, 702, 'Accounting Manager');
correctionCheck($posted['status'] === 'Posted' && $posted['replayed'] === false, 'Atomic posting transitions request to Posted');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_adjustments')->fetchColumn() === 1, 'Exactly one compensating CREDIT adjustment appended');
correctionCheck($pdo->query('SELECT amount FROM billing_items WHERE billing_item_id=100')->fetchColumn() === '100.00', 'Original billing_items.amount preserved immutable');

$replay = $service->postApprovedAdjustment($requestId, 702, 'Accounting Manager');
correctionCheck($replay['status'] === 'Posted' && $replay['replayed'] === true && (int)$pdo->query('SELECT COUNT(*) FROM billing_adjustments')->fetchColumn() === 1, 'Posting replay is idempotent with zero duplicate adjustments');

// Credit adjustment reducing effective amount BELOW already-paid amount -> atomic Student Credit transfer!
$overpaidReq = $service->submitAmountChange(100, 701, 'Accounting Officer', '15.00', 'Fee waived after payment', 'MEMO-2026-02', 'private://or03/memo-02.pdf', 'PAYMENT_CONCERN', 'CONCERN-99');
$overpaidPosted = $service->decideAndPost((int)$overpaidReq['correction_request_id'], 702, 'Accounting Manager', 'approve', 'Verified credit transfer');
correctionCheck($overpaidPosted['status'] === 'Posted', 'Credit adjustment below paid amount posts cleanly');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_allocation_reversals')->fetchColumn() === 1, 'Excess allocation reversed via append-only reversal row');
correctionCheck($pdo->query('SELECT reversed_amount FROM billing_allocation_reversals LIMIT 1')->fetchColumn() === '10.00', 'Exact 10.00 excess (25.00 paid - 15.00 effective) reversed');
correctionCheck($pdo->query('SELECT amount FROM student_credit_ledger LIMIT 1')->fetchColumn() === '10.00', 'Exact 10.00 deposited to separate Student Credit ledger');

// Reject path
$rejectedRequest = $service->submitAmountChange(101, 701, 'Accounting Officer', '55.00', 'Incorrect RFID amount', 'MEMO-2026-03', 'private://or03/memo-03.pdf');
$rejected = $service->decide((int)$rejectedRequest['correction_request_id'], 702, 'Accounting Manager', 'reject', 'Evidence does not support change');
correctionCheck($rejected['status'] === 'Rejected' && (int)$pdo->query('SELECT COUNT(*) FROM billing_adjustments')->fetchColumn() === 2, 'Rejected request writes zero adjustments');

// Stale target path
$staleRequest = $service->submitAmountChange(102, 701, 'Accounting Officer', '85.00', 'Proposed SSC fee correction', 'MEMO-2026-04', 'private://or03/memo-04.pdf');
$pdo->exec("UPDATE billing_items SET amount='82.00', remaining_amount='72.00' WHERE billing_item_id=102");
$stale = $service->decide((int)$staleRequest['correction_request_id'], 702, 'Accounting Manager', 'approve', 'Recheck item');
correctionCheck($stale['status'] === 'Stale', 'Changed source record marks request Stale with zero adjustments');

echo "PASS: {$checks} OR-03 correction, atomic posting, and credit transfer unit checks.\n";
