<?php
declare(strict_types=1);

require_once __DIR__ . '/../modules/payment/includes/BillingCorrectionRequestService.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE students (student_id INTEGER PRIMARY KEY, student_number TEXT, full_name TEXT)");
$pdo->exec("CREATE TABLE billing (billing_id INTEGER PRIMARY KEY, student_id INTEGER, academic_year TEXT, semester TEXT)");
$pdo->exec("CREATE TABLE billing_items (billing_item_id INTEGER PRIMARY KEY, billing_id INTEGER, fee_name TEXT, amount NUMERIC, paid_amount NUMERIC, remaining_amount NUMERIC, status TEXT)");
$pdo->exec("CREATE TABLE billing_correction_requests (
 correction_request_id INTEGER PRIMARY KEY AUTOINCREMENT,billing_item_id INTEGER,billing_id INTEGER,student_id INTEGER,
 correction_type TEXT,fee_name_snapshot TEXT,original_amount NUMERIC,original_paid_amount NUMERIC,original_remaining_amount NUMERIC,
 original_item_status TEXT,requested_amount NUMERIC,requested_delta NUMERIC,reason TEXT,before_snapshot TEXT,requested_after_snapshot TEXT,
 correlation_id TEXT UNIQUE,status TEXT,requested_by INTEGER,requested_by_name TEXT,approved_by INTEGER,approved_by_name TEXT,
 decision_reason TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,decided_at TEXT)");
$pdo->exec("CREATE TABLE billing_correction_request_events (
 correction_event_id INTEGER PRIMARY KEY AUTOINCREMENT,correction_request_id INTEGER,event_type TEXT,before_state TEXT,
 after_state TEXT,reason TEXT,actor_user_id INTEGER,actor_user_name TEXT,correlation_id TEXT UNIQUE,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE billing_adjustment_intents (
 adjustment_intent_id INTEGER PRIMARY KEY AUTOINCREMENT,correction_request_id INTEGER UNIQUE,billing_item_id INTEGER,billing_id INTEGER,
 student_id INTEGER,original_amount NUMERIC,requested_amount NUMERIC,adjustment_delta NUMERIC,posting_status TEXT,posting_block_reason TEXT,
 created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO students VALUES (1,'S000000001','Correction Test Student')");
$pdo->exec("INSERT INTO billing VALUES (10,1,'2097-2098','1st')");
$pdo->exec("INSERT INTO billing_items VALUES (100,10,'Laboratory Fee',100,25,75,'Partial'),(101,10,'RFID Fee',50,0,50,'Unpaid'),(102,10,'SSC Fee',80,10,70,'Partial')");

$checks=0;
function correctionCheck(bool $ok,string $message):void{global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
$service=new BillingCorrectionRequestService($pdo);

$submitted=$service->submitAmountChange(100,701,'Accounting Officer','90.00','Registrar-confirmed fee correction');
$requestId=(int)$submitted['correction_request_id'];
correctionCheck($submitted['status']==='PendingManagerReview','Officer request enters pending Manager review');
correctionCheck((float)$submitted['original_amount']===100.0 && (float)$submitted['requested_amount']===90.0,'Request stores original and proposed amounts');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_correction_request_events')->fetchColumn()===1,'Submission writes immutable request event');

try{$service->submitAmountChange(100,701,'Accounting Officer','95','duplicate open request');correctionCheck(false,'Duplicate pending request accepted');}
catch(BillingCorrectionWorkflowException $e){correctionCheck($e->errorCode==='CORRECTION_ALREADY_OPEN','Only one open correction request per billing item');}

try{$service->decide($requestId,701,'Accounting Officer','approve','same maker');correctionCheck(false,'Maker self-approved correction');}
catch(BillingCorrectionWorkflowException $e){correctionCheck($e->errorCode==='CORRECTION_MAKER_CANNOT_APPROVE','Correction maker cannot approve own request');}

$approved=$service->decide($requestId,702,'Accounting Manager','approve','Evidence verified against Registrar source');
correctionCheck($approved['status']==='ApprovedPendingPosting','Manager approval advances request to approved-pending-posting');
correctionCheck($approved['adjustment_intent']['posting_status']==='AwaitingLedgerIntegration','Approval creates an adjustment intent, not a posted ledger adjustment');
correctionCheck((float)$pdo->query('SELECT amount FROM billing_items WHERE billing_item_id=100')->fetchColumn()===100.0,'Original billing item amount remains unchanged');
correctionCheck((float)$pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id=100')->fetchColumn()===75.0,'Original billing item balance remains unchanged');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_adjustment_intents')->fetchColumn()===1,'Exactly one adjustment intent exists after approval');

try{$service->decide($requestId,703,'Another Manager','approve','duplicate decision');correctionCheck(false,'Duplicate decision accepted');}
catch(BillingCorrectionWorkflowException $e){correctionCheck($e->errorCode==='CORRECTION_REQUEST_NOT_PENDING','Duplicate correction decision is rejected');}

$rejectedRequest=$service->submitAmountChange(101,701,'Accounting Officer','55','Incorrect RFID amount');
$rejected=$service->decide((int)$rejectedRequest['correction_request_id'],702,'Accounting Manager','reject','Supporting document does not support the requested amount');
correctionCheck($rejected['status']==='Rejected','Manager can reject a correction request');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_adjustment_intents')->fetchColumn()===1,'Rejected request creates no adjustment intent');
correctionCheck((float)$pdo->query('SELECT amount FROM billing_items WHERE billing_item_id=101')->fetchColumn()===50.0,'Rejected request leaves financial record unchanged');

$staleRequest=$service->submitAmountChange(102,701,'Accounting Officer','85','Proposed SSC fee correction');
$pdo->exec('UPDATE billing_items SET amount=82,remaining_amount=72 WHERE billing_item_id=102');
$stale=$service->decide((int)$staleRequest['correction_request_id'],702,'Accounting Manager','approve','Recheck current billing item');
correctionCheck($stale['status']==='Stale','Changed source record makes the correction request stale');
correctionCheck((int)$pdo->query('SELECT COUNT(*) FROM billing_adjustment_intents')->fetchColumn()===1,'Stale request creates no adjustment intent');

try{$service->submitAmountChange(100,701,'Accounting Officer','20','Below paid amount');correctionCheck(false,'Proposed amount below paid amount accepted');}
catch(BillingCorrectionWorkflowException $e){correctionCheck($e->errorCode==='CORRECTION_BELOW_PAID_AMOUNT','Proposed amount cannot be lower than already paid amount');}
try{$service->submitAmountChange(101,701,'Accounting Officer','60','');correctionCheck(false,'Missing correction reason accepted');}
catch(BillingCorrectionWorkflowException $e){correctionCheck($e->errorCode==='CORRECTION_REASON_REQUIRED','Correction request requires a reason');}

echo "PASS: {$checks} OR-03 correction request and Manager decision checks.\n";
