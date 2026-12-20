<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/../modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once __DIR__ . '/../modules/payment/includes/PaymentValidationService.php';

$checks = 0;
function v01Check(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

$root = realpath(__DIR__ . '/..');
v01Check(is_string($root) && $root !== '', 'Repository root resolved');

// 1. Repository-wide V-01 gate: ZERO direct INSERT INTO payments / UPDATE payments outside InProcessPaymentLedger.php
$dirIter = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
$filterIter = new RecursiveCallbackFilterIterator($dirIter, static function (SplFileInfo $current): bool {
    if ($current->isDir()) {
        return !in_array($current->getFilename(), ['vendor', 'tests', 'docs', 'database', 'node_modules', '.git'], true);
    }
    return true;
});
$iter = new RecursiveIteratorIterator($filterIter);
$directWriters = [];
foreach ($iter as $fileInfo) {
    /** @var SplFileInfo $fileInfo */
    if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'php') {
        continue;
    }
    $path = str_replace('\\', '/', $fileInfo->getPathname());
    $rel = ltrim(substr($path, strlen(str_replace('\\', '/', $root))), '/');
    if ($rel === 'modules/payment/includes/ledger/InProcessPaymentLedger.php') {
        continue;
    }
    // Strip comments so prose comments do not false-positive
    $src = (string) file_get_contents($fileInfo->getPathname());
    $code = '';
    foreach (token_get_all($src) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }
    if (preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $code)) {
        $directWriters[] = $rel;
    }
}
v01Check($directWriters === [], 'V-01 CLOSED: zero PHP files outside InProcessPaymentLedger.php write directly to payments (found: ' . implode(', ', $directWriters) . ')');

// 2. Verify all 3 frozen Student Portal endpoints route through InProcessPaymentLedger::changePendingStatus
foreach ([
    'modules/student-portal/api/cancel-payment.php' => 'MARK_CANCELLED',
    'modules/student-portal/api/check-payment-status.php' => 'MARK_EXPIRED_IF_DUE',
    'modules/student-portal/api/resume-payment.php' => 'REPLACE_CHECKOUT_SESSION',
] as $file => $expectedCommand) {
    $src = (string) file_get_contents($root . '/' . $file);
    v01Check(str_contains($src, 'InProcessPaymentLedger') && str_contains($src, $expectedCommand), "$file uses InProcessPaymentLedger::$expectedCommand");
}

// 3. Functional SQLite roundtrip of S0-2e commands (MARK_CANCELLED, MARK_EXPIRED_IF_DUE, MARK_EXPIRED_BY_ID, REPLACE_CHECKOUT_SESSION)
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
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

// Create 3 pending attempts via Ledger
$pdo->beginTransaction();
$pCancel = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(1, 10, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '1000.00', 'QRPh', 'PM-S02E-1', 'live', null));
$pExpireDue = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(1, 10, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '1000.00', 'QRPh', 'PM-S02E-2', 'live', null));
$pReplace = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(1, 10, null, 'ENROLLMENT_PRIORITY', null, '1000.00', '0.00', '1000.00', 'GCash', 'PM-S02E-3', 'test', null));
$pdo->commit();

// MARK_CANCELLED transitions Pending -> Cancelled, and refuses second transition
$pdo->beginTransaction();
$c1 = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_CANCELLED, $pCancel));
$c2 = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_CANCELLED, $pCancel));
$pdo->commit();
v01Check($c1 === 1 && $c2 === 0, 'MARK_CANCELLED transitions Pending -> Cancelled once');
v01Check((string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = $pCancel")->fetchColumn() === 'Cancelled', 'Cancelled status persisted');

// MARK_EXPIRED_IF_DUE respects expires_at <= NOW()
$pdo->exec("UPDATE payments SET expires_at = '2099-01-01 00:00:00' WHERE payment_id = $pExpireDue");
$pdo->beginTransaction();
$notDue = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED_IF_DUE, $pExpireDue));
$pdo->commit();
v01Check($notDue === 0, 'MARK_EXPIRED_IF_DUE does not expire future-dated Pending attempt');

$pdo->exec("UPDATE payments SET expires_at = '2020-01-01 00:00:00' WHERE payment_id = $pExpireDue");
$pdo->beginTransaction();
$due = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED_IF_DUE, $pExpireDue));
$pdo->commit();
v01Check($due === 1 && (string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = $pExpireDue")->fetchColumn() === 'Expired', 'MARK_EXPIRED_IF_DUE expires past-due Pending attempt');

// REPLACE_CHECKOUT_SESSION updates only Pending row and never mutates Verified row
$pdo->beginTransaction();
$rep = $ledger->changePendingStatus(new PendingStatusChangeCommand(
    PendingStatusChangeCommand::REPLACE_CHECKOUT_SESSION,
    $pReplace,
    'cs_new_999',
    null,
    'pi_new_888',
    null,
    'PM-S02E-3_999'
));
$pdo->commit();
$repRow = $pdo->query("SELECT checkout_session_id, payment_intent_id, reference_number FROM payments WHERE payment_id = $pReplace")->fetch(PDO::FETCH_ASSOC);
v01Check($rep === 1 && $repRow['checkout_session_id'] === 'cs_new_999' && $repRow['payment_intent_id'] === 'pi_new_888' && $repRow['reference_number'] === 'PM-S02E-3_999', 'REPLACE_CHECKOUT_SESSION updates session, intent, and reference on Pending row');

$pdo->exec("UPDATE payments SET payment_status = 'Verified' WHERE payment_id = $pReplace");
$pdo->beginTransaction();
$repVerified = $ledger->changePendingStatus(new PendingStatusChangeCommand(
    PendingStatusChangeCommand::REPLACE_CHECKOUT_SESSION,
    $pReplace,
    'cs_hack',
    null,
    'pi_hack',
    null,
    'PM-HACK'
));
$expVerified = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED_BY_ID, $pReplace));
$canVerified = $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_CANCELLED, $pReplace));
$pdo->commit();
v01Check($repVerified === 0 && $expVerified === 0 && $canVerified === 0, 'S0-2e commands never mutate an already-Verified payment');

// 4. Exact-centavo PaymentValidationService rejects 1-centavo overpay and 1-centavo underpay
$vPdo = new PDO('sqlite::memory:');
$vPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$vPdo->exec("CREATE TABLE billing (billing_id INTEGER PRIMARY KEY, student_id INTEGER, remaining_balance TEXT, billing_status TEXT)");
$vPdo->exec("CREATE TABLE fees (fee_id INTEGER PRIMARY KEY, category_id INTEGER)");
$vPdo->exec("CREATE TABLE billing_items (billing_item_id INTEGER PRIMARY KEY, billing_id INTEGER, fee_id INTEGER, remaining_amount TEXT, source_context TEXT)");
$vPdo->exec("INSERT INTO billing VALUES (1, 10, '1000.00', 'Unpaid')");
$vPdo->exec("INSERT INTO fees VALUES (5, 2)");
$vPdo->exec("INSERT INTO billing_items VALUES (50, 1, 5, '1000.00', 'Enrollment')");
$validator = new PaymentValidationService($vPdo);
$over1c = $validator->validatePaymentRequest(10, 1, '1000.01', 'qrph', 'SPECIFIC_ITEM', 50);
$under1c = $validator->validatePaymentRequest(10, 1, '999.99', 'qrph', 'SPECIFIC_ITEM', 50);
v01Check(!$over1c['valid'] && str_contains($over1c['error'], '1,000.00'), 'PaymentValidationService rejects 1-centavo overpayment (exact centavos)');
v01Check(!$under1c['valid'] && str_contains($under1c['error'], '1,000.00'), 'PaymentValidationService rejects 1-centavo underpayment below 1,000.00 minimum');

echo "PASS: {$checks} S0-2e / V-01-closed & exact-centavo validation checks.\n";
