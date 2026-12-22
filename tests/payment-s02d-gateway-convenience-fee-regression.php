<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/../modules/payment/includes/ConvenienceFeeService.php';
require_once __DIR__ . '/../modules/payment/includes/ledger/InProcessPaymentLedger.php';

$checks = 0;
function s02dCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

$fee = new ConvenienceFeeService();

// 1. Exact centavo convenience fee calculations (zero float)
$qrPass = $fee->calculateFeeExact('500.00', 'qrph', 'pass_to_student');
s02dCheck($qrPass['amount_applied'] === '500.00' && $qrPass['amount_applied_centavos'] === 50000, 'QRPh pass_to_student preserves exact base amount');
s02dCheck($qrPass['checkout_total'] === '506.79' && $qrPass['checkout_total_centavos'] === 50679, 'QRPh pass_to_student computes exact checkout_total 506.79');
s02dCheck($qrPass['processing_fee'] === '6.79' && $qrPass['processing_fee_centavos'] === 679, 'QRPh pass_to_student computes exact processing_fee 6.79');

$qrAbsorb = $fee->calculateFeeExact('500.00', 'qrph', 'absorb_by_school');
s02dCheck($qrAbsorb['checkout_total'] === '500.00' && $qrAbsorb['processing_fee'] === '6.70', 'QRPh absorb_by_school computes exact 6.70 fee and 500.00 checkout total');

$cardPass = $fee->calculateFeeExact('4975.00', 'card', 'pass_to_student');
s02dCheck($cardPass['amount_applied'] === '4975.00' && $cardPass['checkout_total_centavos'] === $cardPass['amount_applied_centavos'] + $cardPass['processing_fee_centavos'], 'Card pass_to_student sums exactly in centavos');

$cardAbsorb = $fee->calculateFeeExact('1000.00', 'card', 'absorb_by_school');
s02dCheck($cardAbsorb['checkout_total'] === '1000.00' && $cardAbsorb['processing_fee'] === '44.64', 'Card absorb_by_school computes exact 3.125% + 13.39 = 44.64');

// Backward-compatible numeric entry point delegates to exact centavo engine
$compat = $fee->calculateFee(500.00, 'qrph', 'pass_to_student');
s02dCheck($compat['checkout_total'] === '506.79' && $compat['processing_fee'] === '6.79', 'calculateFee(float) matches calculateFeeExact()');

// Reject invalid channel / zero / negative amounts
foreach ([
    fn() => $fee->calculateFeeExact('0.00', 'qrph', 'pass_to_student'),
    fn() => $fee->calculateFeeExact('-10.00', 'qrph', 'pass_to_student'),
    fn() => $fee->calculateFeeExact('100.00', 'crypto', 'pass_to_student'),
    fn() => $fee->calculateFeeExact('100.123', 'qrph', 'pass_to_student'),
] as $idx => $badCall) {
    $threw = false;
    try {
        $badCall();
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    s02dCheck($threw, "Invalid ConvenienceFeeService input #$idx is rejected");
}

// 2. S0-2d Ledger contract validation (CreatePendingGatewayAttemptCommand + new PendingStatusChangeCommand modes)
$cmd = new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '13.58', '1013.58', 'QRPh', 'PM-1700000000-1234', 'live', 10);
s02dCheck($cmd->amount === '1000.00' && $cmd->processingFee === '13.58' && $cmd->checkoutTotal === '1013.58', 'CreatePendingGatewayAttemptCommand normalizes exact DECIMAL amounts');

foreach ([
    fn() => new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, 1000.0, '0.00', '1000.00', 'QRPh', 'PM-1', 'live', 10),
    fn() => new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '999.99', 'QRPh', 'PM-1', 'live', 10),
    fn() => new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '1000.00', 'QRPh', '   ', 'live', 10),
    fn() => new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '1000.00', 'QRPh', 'PM-1', 'staging', 10),
] as $idx => $badCmd) {
    $threw = false;
    try {
        $badCmd();
    } catch (LedgerPostingException) {
        $threw = true;
    }
    s02dCheck($threw, "Invalid CreatePendingGatewayAttemptCommand #$idx is refused");
}

$attachSession = new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_CHECKOUT_SESSION, 55, 'cs_test_123', null, 'pi_test_456');
s02dCheck($attachSession->paymentId === 55 && $attachSession->providerReference === 'cs_test_123' && $attachSession->secondaryReference === 'pi_test_456', 'ATTACH_CHECKOUT_SESSION command validates');

$attachQr = new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_QR_INTENT, 55, 'pi_test_456', null, 'pm_test_789');
s02dCheck($attachQr->paymentId === 55 && $attachQr->providerReference === 'pi_test_456' && $attachQr->secondaryReference === 'pm_test_789', 'ATTACH_QR_INTENT command validates');

$initFailed = new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_INIT_FAILED, 55, null, null, null, 'QR payment initialization failed at create_payment_intent.');
s02dCheck($initFailed->paymentId === 55 && str_contains((string) $initFailed->remarks, 'create_payment_intent'), 'MARK_INIT_FAILED command validates');

// 3. Static boundary verification: zero direct INSERT/UPDATE payments SQL left in create-qr-payment.php; dead writer removed
$createQrSrc = (string) file_get_contents(__DIR__ . '/../modules/payment/api/paymongo/create-qr-payment.php');
s02dCheck(!preg_match('/\b(?:INSERT\s+INTO|UPDATE)\s+payments\b/i', $createQrSrc), 'create-qr-payment.php has zero direct INSERT/UPDATE payments SQL (S0-2d)');
s02dCheck(str_contains($createQrSrc, 'createPendingGatewayAttempt') && str_contains($createQrSrc, 'calculateFeeExact'), 'create-qr-payment.php routes through InProcessPaymentLedger and ConvenienceFeeService::calculateFeeExact');
s02dCheck(!file_exists(__DIR__ . '/../modules/payment/includes/InternalPendingPaymentService.php'), 'Dead-code InternalPendingPaymentService.php direct writer is removed');

// 4. SQLite in-memory roundtrip for createPendingGatewayAttempt + ATTACH_CHECKOUT_SESSION + MARK_INIT_FAILED
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'), 0);
$pdo->exec("CREATE TABLE payments (
    payment_id INTEGER PRIMARY KEY AUTOINCREMENT,
    student_id INTEGER NOT NULL,
    billing_id INTEGER NOT NULL,
    category_id INTEGER NULL,
    allocation_context TEXT NOT NULL,
    billing_item_id INTEGER NULL,
    transaction_type TEXT NOT NULL,
    payment_method TEXT NOT NULL,
    amount TEXT NOT NULL,
    processing_fee TEXT NOT NULL,
    checkout_total TEXT NOT NULL,
    payment_channel TEXT NOT NULL,
    reference_number TEXT NOT NULL UNIQUE,
    payment_status TEXT NOT NULL,
    payment_date TEXT NOT NULL,
    expires_at TEXT NULL,
    gateway_environment TEXT NOT NULL,
    checkout_session_id TEXT NULL,
    payment_intent_id TEXT NULL,
    payment_method_id TEXT NULL,
    remarks TEXT NULL
)");

$ledger = new InProcessPaymentLedger($pdo);
$noTx = false;
try {
    $ledger->createPendingGatewayAttempt($cmd);
} catch (LedgerPostingException $e) {
    $noTx = ($e->errorCode === 'NO_ACTIVE_TRANSACTION');
}
s02dCheck($noTx, 'createPendingGatewayAttempt refuses calls outside an active transaction');

// Test Pending -> ATTACH_CHECKOUT_SESSION -> MARK_INIT_FAILED (and verify Verified is never overwritten!)
$pdo->beginTransaction();
$pid = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(101, 202, null, 'ENROLLMENT_PRIORITY', null, '500.00', '6.79', '506.79', 'QRPh', 'PM-SQLITE-1', 'live', null));
$pdo->commit();
s02dCheck($pid > 0, 'createPendingGatewayAttempt inserts Pending gateway attempt inside transaction');

$pdo->beginTransaction();
$r1 = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_CHECKOUT_SESSION, $pid, 'cs_live_1', null, 'pi_live_1'));
$pdo->commit();
s02dCheck($r1 === 1, 'ATTACH_CHECKOUT_SESSION updates Pending row');

$pdo->beginTransaction();
$r2 = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_INIT_FAILED, $pid, null, null, null, 'Failed at attach_payment_method.'));
$pdo->commit();
$row = $pdo->query("SELECT payment_status, checkout_session_id, payment_intent_id, remarks FROM payments WHERE payment_id = $pid")->fetch(PDO::FETCH_ASSOC);
s02dCheck($r2 === 1 && $row['payment_status'] === 'Failed' && $row['checkout_session_id'] === 'cs_live_1' && $row['payment_intent_id'] === 'pi_live_1', 'MARK_INIT_FAILED transitions Pending -> Failed safely');

// Already Failed/Verified row cannot be mutated by MARK_INIT_FAILED or ATTACH_CHECKOUT_SESSION
$pdo->exec("UPDATE payments SET payment_status = 'Verified' WHERE payment_id = $pid");
$pdo->beginTransaction();
$r3 = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_INIT_FAILED, $pid, null, null, null, 'Attempt to overwrite verified'));
$pdo->commit();
$statusAfter = (string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = $pid")->fetchColumn();
s02dCheck($r3 === 0 && $statusAfter === 'Verified', 'MARK_INIT_FAILED never overwrites an already-Verified payment');

echo "PASS: {$checks} S0-2d gateway ledger & exact-centavo ConvenienceFeeService checks.\n";
