<?php
declare(strict_types=1);
/*
 * S0-2c regression (pms_payment_db_test only): the Ledger posting contract for source CONCERN
 * (PostPaymentCommand + ConcernEvidence + AllocationSelection, InProcessPaymentLedger::postPayment).
 *
 *   - constructor refusals before any database work: key not concern:{id}, missing actor, missing evidence, other
 *     selection types (SELECTION_NOT_SUPPORTED), tender / provider total / remarks set, bad reference, bad date,
 *     channel other than Bank Transfer (UNSUPPORTED_CHANNEL, AC-41.26); GATEWAY and CASHIER refuse a concern (AC-30.06)
 *   - no open transaction -> refused
 *   - a valid post: payment, selection (CONCERN / ALL_OUTSTANDING) and key rows in one transaction; the caller's rollback
 *     leaves none; the C-7 values; allocation by ALL_OUTSTANDING across enrollment items and tuition in priority order,
 *     sum = amount (AC-30.05)
 *   - replay with the same body -> the first result, nothing written (AC-30.01); same key with another amount,
 *     reference, date, actor or billing -> 409 (AC-30.02); a key held by another source -> 409
 *   - an amount above the outstanding total -> refused, nothing written; a second concern with the same bank reference
 *     -> refused by the database (payments.reference_number UNIQUE, as before)
 * Fixtures are synthetic ("S02C-TEST") and removed at the end. On MariaDB 11.6+ the test refuses to report PASS unless
 * innodb_snapshot_isolation is ON.
 * Exit: 0 PASS, 77 NOT RUN (prints "SKIP: <reason>"), anything else FAIL.
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/concern-ledger-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$checks = 0;
function kc(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function kcRefused(callable $operation, string $code, string $message, ?int $http = null, ?string $text = null): void
{
    try {
        $operation();
    } catch (LedgerPostingException $e) {
        kc($e->errorCode === $code && ($http === null || $e->httpStatus === $http) && ($text === null || $e->getMessage() === $text),
            "$message (got {$e->errorCode}/{$e->httpStatus}: {$e->getMessage()})");
        return;
    }
    kc(false, "$message (nothing was refused)");
}

$pdo = academicTestPdo();
$identity = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

s02cKitRemoveLeftovers($pdo);
$E = 'Enrollment Assessment';
$fx = s02cKitCreateFixtures($pdo, [
    'E1' => ['type' => 'Enrollment', 'items' => [['T', 'T', '1500.00', $E], ['M', 'A', '300.00', $E], ['L', 'B', '200.00', $E]]],
    'E2' => ['type' => 'Assessment', 'items' => [['A', 'A', '1000.00', 'Assessment']]],
    'E3' => ['type' => 'Assessment', 'items' => [['A', 'A', '500.00', 'Assessment']]],
    'E4' => ['type' => 'Assessment', 'items' => [['A', 'A', '100.00', 'Assessment']]],
    'E5' => ['type' => 'Assessment', 'items' => [['A', 'A', '100.00', 'Assessment']]],
]);
$officer = S02C_OFFICERS[0];
$ledger = new InProcessPaymentLedger($pdo);
$failed = false;
$all = AllocationSelection::allOutstanding();
$evidence = static fn(int $concernId, string $ref = 'AUB-S02C-0001', string $date = S02C_TRANSACTION_DATE, string $channel = 'Bank Transfer'): ConcernEvidence
    => new ConcernEvidence($concernId, $ref, $date, $channel);
$cmd = static fn(int $concernId, string $sl, string $amount, ?ConcernEvidence $ev, ?int $actor = null, ?AllocationSelection $sel = null, ?string $key = null, ?string $bl = null): PostPaymentCommand
    => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, $key ?? 'concern:' . $concernId, $fx['students'][$sl], $fx['billings'][$bl ?? $sl], $amount,
        null, $actor ?? $officer, $sel ?? $all, null, null, $ev);
$post = static function (PostPaymentCommand $c) use ($pdo, $ledger): LedgerPostingResult {
    $pdo->beginTransaction();
    try {
        $r = $ledger->postPayment($c);
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
};
$counts = static function () use ($pdo, $fx): array {
    $in = implode(',', array_map('intval', $fx['students']));
    return array_map('strval', $pdo->query("SELECT
        (SELECT COUNT(*) FROM payments WHERE student_id IN ($in)) AS payments,
        (SELECT COUNT(*) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)) AS allocations,
        (SELECT COUNT(*) FROM payment_allocation_selections s JOIN payments p ON p.payment_id = s.payment_id WHERE p.student_id IN ($in)) AS selections,
        (SELECT COUNT(*) FROM payment_posting_keys k JOIN payments p ON p.payment_id = k.payment_id WHERE p.student_id IN ($in)) AS posting_keys,
        (SELECT COALESCE(SUM(remaining_amount), 0) FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)) AS remaining")->fetch(PDO::FETCH_ASSOC));
};
$allocations = static function (int $paymentId) use ($pdo, $fx): array {
    $s = $pdo->prepare('SELECT billing_item_id, allocated_amount FROM payment_allocations WHERE payment_id = ? ORDER BY allocation_id');
    $s->execute([$paymentId]);
    return array_map(static fn(array $r): array => [$fx['labels'][(int) $r['billing_item_id']] ?? '?', (string) $r['allocated_amount']], $s->fetchAll(PDO::FETCH_ASSOC));
};
$row = static function (int $paymentId) use ($pdo): array {
    $s = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ?');
    $s->execute([$paymentId]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};

try {
    // ---------------------------------------------------------------- 1. command validation (no database), AC-30.06 / AC-41.26
    $channelText = 'Not a supported channel. Please pay online by QR Ph.';
    foreach (['GCash', 'Maya', 'PayMongo', 'Other', 'bank transfer', 'Bank', ''] as $channel) {
        kcRefused(fn() => new ConcernEvidence(1, 'AUB-1', S02C_TRANSACTION_DATE, $channel), 'UNSUPPORTED_CHANNEL', "AC-41.26 channel '$channel' is refused", 422, $channelText);
    }
    kcRefused(fn() => new ConcernEvidence(0, 'AUB-1', S02C_TRANSACTION_DATE, 'Bank Transfer'), 'INVALID_COMMAND', 'AC-30.06 concern id 0 is refused');
    foreach (['empty' => '', 'lower case' => 'aub-1', 'untrimmed' => ' AUB-1', 'control character' => "AUB\x01-1", '101 characters' => str_repeat('A', 101),
        'invalid UTF-8' => "AUB-\xC3\x28"] as $what => $ref) {
        kcRefused(fn() => new ConcernEvidence(1, $ref, S02C_TRANSACTION_DATE, 'Bank Transfer'), 'INVALID_COMMAND', "AC-30.06 a bank reference that is $what is refused");
    }
    kc((new ConcernEvidence(1, str_repeat('A', 100), S02C_TRANSACTION_DATE, 'Bank Transfer'))->bankReference === str_repeat('A', 100), 'a 100-character reference is accepted');
    foreach (['2026-02-30', '2026/11/20', '20261120', '', '2026-11-20 10:00'] as $date) {
        kcRefused(fn() => new ConcernEvidence(1, 'AUB-1', $date, 'Bank Transfer'), 'INVALID_COMMAND', "AC-30.06 transaction date '$date' is refused");
    }
    $ev7 = $evidence(7);
    kcRefused(fn() => $cmd(7, 'E1', '10.00', $ev7, null, null, 'concern:8'), 'INVALID_COMMAND', 'AC-30.06 a key that is not concern:{the evidence id} is refused');
    kcRefused(fn() => $cmd(7, 'E1', '10.00', $ev7, null, null, 'CONCERN:7'), 'INVALID_COMMAND', 'AC-30.06 the key is exact (CONCERN:7 is refused)');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:7', $fx['students']['E1'], $fx['billings']['E1'], '10.00', null, null, $all, null, null, $ev7),
        'INVALID_COMMAND', 'AC-30.06 a concern post without the Officer is refused');
    kcRefused(fn() => $cmd(7, 'E1', '10.00', $ev7, 0), 'INVALID_COMMAND', 'AC-30.06 actor 0 is refused');
    kcRefused(fn() => $cmd(7, 'E1', '10.00', null), 'INVALID_COMMAND', 'AC-30.06 a concern post without the concern evidence is refused');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:7', $fx['students']['E1'], $fx['billings']['E1'], '10.00', null, $officer, null, null, null, $ev7),
        'INVALID_COMMAND', 'AC-30.06 a concern post without a selection is refused');
    foreach (['ENROLLMENT_PRIORITY' => AllocationSelection::enrollmentPriority(), 'LEGACY_CATEGORY' => AllocationSelection::legacyCategory(3),
        'SPECIFIC_ITEMS' => AllocationSelection::specificItems([$fx['items']['E1.M']])] as $what => $sel) {
        kcRefused(fn() => $cmd(7, 'E1', '10.00', $ev7, null, $sel), 'SELECTION_NOT_SUPPORTED', "C-3 a concern with selection $what is refused", 422);
    }
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:7', $fx['students']['E1'], $fx['billings']['E1'], '10.00', 1000, $officer, $all, null, null, $ev7),
        'INVALID_COMMAND', 'a concern post with a provider total is refused');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:7', $fx['students']['E1'], $fx['billings']['E1'], '10.00', null, $officer, $all, new CashierTender('10.00'), null, $ev7),
        'INVALID_COMMAND', 'a concern post with a cash tender is refused');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:7', $fx['students']['E1'], $fx['billings']['E1'], '10.00', null, $officer, $all, null, 'x', $ev7),
        'INVALID_COMMAND', 'a concern post with remarks is refused');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02C-TEST-gw', $fx['students']['E1'], $fx['billings']['E1'], '10.00', 1000, null, null, null, null, $ev7),
        'INVALID_COMMAND', 'AC-30.06 a gateway command with a concern is refused');
    kcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, 'OR-1999-000001', $fx['students']['E1'], $fx['billings']['E1'], '10.00', null, $officer, $all, new CashierTender('10.00'), null, $ev7),
        'INVALID_COMMAND', 'AC-30.06 a cashier command with a concern is refused');
    foreach (['1500.505', '1e3', '-5', '0', 'abc'] as $bad) {
        kcRefused(fn() => $cmd(7, 'E1', $bad, $ev7), 'INVALID_AMOUNT', "AC-41.16 amount '$bad' is refused (centavos, no float)");
    }

    // ---------------------------------------------------------------- 2. no open transaction
    $before = $counts();
    kcRefused(fn() => $ledger->postPayment($cmd(7, 'E1', '10.00', $ev7)), 'NO_ACTIVE_TRANSACTION', 'a concern post without a transaction is refused', 500);
    kc($counts() === $before, 'the refused call wrote nothing');

    // ---------------------------------------------------------------- 3. one transaction; the caller's rollback leaves none
    $c1 = s02cKitConcern($pdo, $fx, 'K1', 'E1');
    $pdo->beginTransaction();
    $inside = $ledger->postPayment($cmd($c1, 'E1', '10.00', $evidence($c1, 'AUB-S02C-ROLLED')));
    $insideRows = [ledgerSelectionRead($pdo, $inside->paymentId), ledgerPostingKeyRead($pdo, $inside->paymentId), $row($inside->paymentId) !== []];
    $pdo->rollBack();
    kc($insideRows[0] !== null && $insideRows[1] === ['concern:' . $c1, 'CONCERN'] && $insideRows[2], 'payment, selection and key rows are written inside the posting transaction');
    kc($row($inside->paymentId) === [] && ledgerSelectionRead($pdo, $inside->paymentId) === null && ledgerPostingKeyRead($pdo, $inside->paymentId) === null && $counts() === $before,
        "after the caller's rollback no payment, selection or key row exists");

    // ---------------------------------------------------------------- 4. a valid post, AC-30.05, C-3, C-7
    $r1 = $post($cmd($c1, 'E1', '1400.00', $evidence($c1)));
    $p1 = $row($r1->paymentId);
    kc(!$r1->replayed && $r1->status === 'Verified' && $r1->referenceNumber === 'AUB-S02C-0001' && $r1->amount === '1400.00' && $r1->allocationApplied && $r1->changeAmount === null,
        'the first result: Verified, the bank reference, allocated');
    kc($p1['transaction_type'] === 'Payment Concern' && $p1['payment_method'] === 'Bank Transfer' && $p1['payment_channel'] === 'Bank' && $p1['payment_status'] === 'Verified'
        && $p1['reference_number'] === 'AUB-S02C-0001' && $p1['payment_date'] === S02C_TRANSACTION_DATE && (int) $p1['verified_by'] === $officer && $p1['verified_at'] !== null
        && $p1['amount'] === '1400.00' && (int) $p1['student_id'] === $fx['students']['E1'] && (int) $p1['billing_id'] === $fx['billings']['E1'],
        'C-7 the concern row: Payment Concern, Bank Transfer, channel Bank, Verified, bank reference, transaction date, Officer');
    kc($p1['cash_received'] === null && $p1['change_amount'] === null && $p1['receipt_number'] === null && $p1['checkout_total'] === null && $p1['gateway_environment'] === null
        && $p1['payment_intent_id'] === null && $p1['billing_item_id'] === null && $p1['category_id'] === null && $p1['allocation_context'] === 'ENROLLMENT_PRIORITY',
        'no other column is set (allocation_context keeps the column default; the selection row is the record of the mode)');
    kc($allocations($r1->paymentId) === [['E1.M', '300.00'], ['E1.L', '200.00'], ['E1.T', '900.00']],
        'C-3 / AC-30.05 ALL_OUTSTANDING: enrollment items and tuition in priority order, the last one partly paid');
    kc(array_sum(array_map(static fn(array $a): int => s02cCents($a[1]), $allocations($r1->paymentId))) === 140000, 'AC-30.05 allocations equal the payment exactly');
    kc(ledgerSelectionRead($pdo, $r1->paymentId) === ['source' => 'CONCERN', 'type' => 'ALL_OUTSTANDING', 'category_id' => null, 'fee_catalog_group_id' => null, 'items' => []]
        && ledgerPostingKeyRead($pdo, $r1->paymentId) === ['concern:' . $c1, 'CONCERN'], 'the selection (CONCERN / ALL_OUTSTANDING) and the key concern:{id} are stored');

    // ---------------------------------------------------------------- 5. replay and conflicts, AC-30.01 / AC-30.02
    $afterPost = $counts();
    $replay = $post($cmd($c1, 'E1', '1400.00', $evidence($c1)));
    kc($replay->replayed && $replay->toArray() === $r1->toArray() && $replay->selectionCompared === true, 'AC-30.01 replay (same key and body) returns the first result');
    kc($counts() === $afterPost && $row($r1->paymentId)['verified_at'] === $p1['verified_at'], 'AC-30.01 the replay wrote nothing');
    $conflicts = [
        'another amount' => $cmd($c1, 'E1', '1399.99', $evidence($c1)),
        'another bank reference' => $cmd($c1, 'E1', '1400.00', $evidence($c1, 'AUB-S02C-0002')),
        'another transaction date' => $cmd($c1, 'E1', '1400.00', $evidence($c1, 'AUB-S02C-0001', '2026-11-19')),
        'another Officer' => $cmd($c1, 'E1', '1400.00', $evidence($c1), S02C_OFFICERS[1]),
        'another billing' => $cmd($c1, 'E1', '1400.00', $evidence($c1), null, null, null, 'E2'),
    ];
    foreach ($conflicts as $what => $command) {
        kcRefused(fn() => $post($command), 'IDEMPOTENCY_CONFLICT', "AC-30.02 same key with $what -> 409", 409);
    }
    // A key held by another source is never a replay of it.
    $fxPayment = s02cKitPayment($pdo, $fx, 'GW-HOLDER', 'E4', ['payment_status' => 'Verified', 'verified_by' => $officer, 'verified_at' => date('Y-m-d H:i:s')]);
    $pdo->prepare("INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:777777', 'GATEWAY', ?)")->execute([$fxPayment]);
    kcRefused(fn() => $post(new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, 'concern:777777', $fx['students']['E4'], $fx['billings']['E4'], '10.00', null, $officer, $all, null, null,
        new ConcernEvidence(777777, 'AUB-S02C-0777', S02C_TRANSACTION_DATE, 'Bank Transfer'))), 'IDEMPOTENCY_CONFLICT', 'AC-30.02 a key held by another source -> 409', 409);
    kc($counts() === array_replace($afterPost, ['payments' => (string) ((int) $afterPost['payments'] + 1), 'posting_keys' => (string) ((int) $afterPost['posting_keys'] + 1)]),
        'AC-30.02 the conflicts wrote nothing');

    // ---------------------------------------------------------------- 6. refused postings write nothing
    $c3 = s02cKitConcern($pdo, $fx, 'K3', 'E3');
    $beforeOver = $counts();
    try {
        $post($cmd($c3, 'E3', '600.00', $evidence($c3, 'AUB-S02C-0003')));
        kc(false, 'AC-30.05 an amount above the outstanding total is refused');
    } catch (RuntimeException $e) {
        kc(!($e instanceof LedgerPostingException) && str_contains($e->getMessage(), 'exceeds the payable balance'), 'AC-30.05 an amount above the outstanding total is refused by the allocation service');
    }
    kc($counts() === $beforeOver, "AC-30.05 after the caller's rollback nothing exists");
    $c5 = s02cKitConcern($pdo, $fx, 'K5', 'E5');
    try {
        $post($cmd($c5, 'E5', '10.00', $evidence($c5, 'AUB-S02C-0001')));
        kc(false, 'a second concern with the same bank reference is refused');
    } catch (PDOException $e) {
        kc((int) ($e->errorInfo[1] ?? 0) === 1062, 'a second concern with the same bank reference is refused by payments.reference_number UNIQUE (as before)');
    }
    kc($counts() === $beforeOver, 'the duplicate-reference refusal wrote nothing');

    // ---------------------------------------------------------------- 7. source rules
    $src = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php');
    $concernBranch = substr($src, (int) strpos($src, 'private function postConcern('), (int) strpos($src, 'private function sameConcernBody(') - (int) strpos($src, 'private function postConcern('));
    $p = static fn(string $n): int => ($x = strpos($concernBranch, $n)) === false ? PHP_INT_MAX : $x;
    kc(!str_contains($src, 'beginTransaction(') && !str_contains($src, '->commit(') && !str_contains($src, '->rollBack('), 'the Ledger never begins, commits or rolls back');
    kc($p('FROM payment_posting_keys WHERE posting_key = :key FOR UPDATE') < $p('INSERT INTO payments') && $p('INSERT INTO payments') < $p('storeSelection(')
        && $p('storeSelection(') < $p('INSERT INTO payment_posting_keys') && $p('INSERT INTO payment_posting_keys') < $p('allocatePayment(') && $p('allocatePayment(') !== PHP_INT_MAX,
        'postConcern order: key locked -> payment -> selection -> key -> allocation');
    kc(str_contains($concernBranch, "'Bank', :reference, 'Verified', :verified_by, CURRENT_TIMESTAMP, 'Payment Concern', 'Bank Transfer'"), 'C-7 the INSERT writes channel Bank, Payment Concern, Bank Transfer');
    kc(str_contains($concernBranch, 'FROM payments WHERE payment_id = :pid FOR UPDATE') && str_contains($concernBranch, '$this->storedSelection('), 'S2A-1 the replay reads the payment and the selection with locking reads');
    $gatewayBranch = substr($src, (int) strpos($src, 'public function postPayment('), (int) strpos($src, 'private function postCashier(') - (int) strpos($src, 'public function postPayment('));
    kc(!str_contains($gatewayBranch, 'payment_posting_keys') && !str_contains(substr($src, (int) strpos($src, 'private function postCashier('), (int) strpos($src, 'private function assertEnrollmentMinimum(') - (int) strpos($src, 'private function postCashier(')), 'payment_posting_keys'),
        'GATEWAY and CASHIER write no posting key (S0-2d for the gateway)');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    try {
        s02cKitCleanup(academicTestPdo(), $fx);
    } catch (Throwable $e) {
        echo 'CLEAN-UP ERROR: ' . $e->getMessage() . "\n";
        $failed = true;
    }
}

if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. S0-2c must be proven with it ON.\n";
    $failed = true;
}
$left = s02cKitLeft($pdo);
echo ($left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": S02C-TEST fixture rows left $left\n";
if ($failed || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Ledger CONCERN contract checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
