<?php
declare(strict_types=1);
/*
 * S0-2b regression (pms_payment_db_test only): the Ledger posting contract for source CASHIER
 * (PostPaymentCommand + AllocationSelection + CashierTender, InProcessPaymentLedger::postPayment).
 *
 *   - command validation before any database work (AC-30.06, AC-31.13)
 *   - no open transaction -> refused (the Ledger never opens its own)
 *   - a valid post for every selection type: one Walk-in Verified row with the same columns as before S0-2b,
 *     allocations equal to the amount exactly (AC-30.05, AC-30.10)
 *   - change in integer centavos (AC-31.06, change part only)
 *   - replay: same key and body -> the first result, nothing written (AC-30.01, AC-31.03)
 *   - same key with another student / amount / actor / cash -> 409, nothing written (AC-30.02)
 *   - an amount above the selected scope is refused, and after the caller's rollback nothing exists (AC-30.05)
 * S0-2b2a:
 *   - the selection is stored with the payment (one selection row, item rows in the order given) in the posting
 *     transaction; the caller's rollback leaves none; replay with the same selection -> the first result, nothing
 *     written (AC-30.01); same key with another selection or item order -> 409 (AC-30.02); a Cashier row posted before
 *     S0-2b2a (no selection row) replays on the body only (selectionCompared = false)
 *   - several items of one billing: allocations in priority order (until FS-T14), last item partly paid, sum = amount
 *     (AC-30.05); an item of another billing, a paid item, or an amount above the selected total -> refused, nothing
 *     written; FEE_GROUP still refused
 *   - enrollment minimum (AC-30.09, AC-31.07): scope 5,000.00 -> 999.99 refused, 1,000.00 accepted; scope 750.00 ->
 *     750.00 accepted, 500.00 and 750.01 refused; tuition gets nothing (AC-30.10); GATEWAY is not affected and writes
 *     no selection row
 *   - R-3: the receipt pattern lives in the contract, once
 *
 * Keys are receipt numbers of the year 1999 ("OR-1999-NNNNNN"), so they can never meet a real sequence. Fixtures are
 * synthetic ("S02B-TEST") and removed at the end. On MariaDB 11.6+ the test refuses to report PASS unless
 * innodb_snapshot_isolation is ON.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-ledger-cashier-contract-mariadb-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/cashier-ledger-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$checks = 0;
function cc(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
/** Expects a LedgerPostingException with $code (and $http when given). */
function ccRefused(callable $operation, string $code, string $message, ?int $http = null): void
{
    try {
        $operation();
    } catch (LedgerPostingException $e) {
        cc($e->errorCode === $code && ($http === null || $e->httpStatus === $http), "$message (got {$e->errorCode}/{$e->httpStatus})");
        return;
    }
    cc(false, "$message (nothing was refused)");
}
function ccTypeError(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (TypeError) {
        cc(true, $message);
        return;
    }
    cc(false, "$message (no TypeError)");
}
/** A fresh receipt-format key that no real sequence can produce (year 1999). */
function ccKey(): string
{
    static $n = null;
    $n ??= random_int(100000, 899999);
    return sprintf('OR-1999-%06d', $n++);
}
/** @return array<string,mixed> */
function ccRow(PDO $pdo, string $key): array
{
    $s = $pdo->prepare('SELECT *, payment_date = CURDATE() AS is_today FROM payments WHERE reference_number = ?');
    $s->execute([$key]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row === false ? [] : $row;
}
/** @return list<array{0:string,1:string}> [item label, amount] in allocation order */
function ccAllocations(PDO $pdo, array $fx, int $paymentId): array
{
    $s = $pdo->prepare('SELECT billing_item_id, allocated_amount FROM payment_allocations WHERE payment_id = ? ORDER BY allocation_id');
    $s->execute([$paymentId]);
    return array_map(static fn(array $r): array => [$fx['labels'][(int) $r['billing_item_id']] ?? '?', (string) $r['allocated_amount']], $s->fetchAll(PDO::FETCH_ASSOC));
}
function ccCounts(PDO $pdo, array $fx): array
{
    $in = implode(',', array_map('intval', $fx['students']));
    return array_map('strval', $pdo->query("SELECT
        (SELECT COUNT(*) FROM payments WHERE student_id IN ($in)) AS payments,
        (SELECT COUNT(*) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)) AS allocations,
        (SELECT COUNT(*) FROM payment_allocation_selections s JOIN payments p ON p.payment_id = s.payment_id WHERE p.student_id IN ($in)) AS selections,
        (SELECT COUNT(*) FROM payment_selection_items si JOIN payments p ON p.payment_id = si.payment_id WHERE p.student_id IN ($in)) AS selection_items,
        (SELECT COALESCE(SUM(remaining_amount), 0) FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)) AS remaining")
        ->fetch(PDO::FETCH_ASSOC));
}

$pdo = academicTestPdo();
$identity = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

s02bKitRemoveLeftovers($pdo);
$E = 'Enrollment Assessment';
$fx = s02bKitCreateFixtures($pdo, [
    ['type' => 'Enrollment', 'items' => [['T1', 'T', '1000.00', $E], ['M1', 'A', '300.00', $E], ['L1', 'B', '200.00', $E]]],
    ['type' => 'Enrollment', 'items' => [['T2', 'T', '1000.00', $E], ['M2', 'A', '300.00', $E], ['L2', 'B', '200.00', $E]]],
    ['type' => 'Enrollment', 'items' => [['T3', 'T', '1000.00', $E], ['M3', 'A', '300.00', $E], ['L3', 'B', '200.00', $E]]],
    ['type' => 'Assessment', 'items' => [['A4', 'A', '5000.00', 'Assessment']]],
    ['type' => 'Enrollment', 'items' => [['T5', 'T', '1000.00', $E], ['M5', 'A', '100.00', $E]]],
    // S0-2b2a: several items (one Assessment billing) and the enrollment minimum (scope 5,000.00 and 750.00)
    ['type' => 'Assessment', 'items' => [['A6a', 'A', '300.00', 'Assessment'], ['B6a', 'B', '200.00', 'Assessment'], ['T6', 'T', '1000.00', 'Assessment'],
        ['A6b', 'A', '100.00', 'Assessment'], ['B6b', 'B', '80.00', 'Assessment']]],
    ['type' => 'Enrollment', 'items' => [['T7', 'T', '2000.00', $E], ['M7', 'A', '3000.00', $E], ['L7', 'B', '2000.00', $E]]],
    ['type' => 'Enrollment', 'items' => [['T8', 'T', '1000.00', $E], ['M8', 'A', '500.00', $E], ['L8', 'B', '250.00', $E]]],
]);
[$s1, $s2, $s3, $s4, $s5, $s6, $s7, $s8] = $fx['students'];
[$b1, $b2, $b3, $b4, $b5, $b6, $b7, $b8] = $fx['billings'];
$cashier = S02B_CASHIERS[0];
$ledger = new InProcessPaymentLedger($pdo);
$failed = false;
$cmd = static fn(string $key, int $sid, int $bid, string $amount, ?AllocationSelection $sel, ?string $cash, ?int $actor = null, ?string $remarks = 'S02B-TEST'): PostPaymentCommand
    => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, $key, $sid, $bid, $amount, null, $actor ?? $cashier, $sel, $cash === null ? null : new CashierTender($cash), $remarks);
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

try {
    // ---------------------------------------------------------------- 1. command validation (no database), AC-30.06 / AC-31.13
    $all = AllocationSelection::allOutstanding();
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', null, '10.00'), 'INVALID_COMMAND', 'AC-30.06 a cashier post without a selection is refused');
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', $all, null), 'INVALID_COMMAND', 'AC-30.06 a cashier post without the cash received is refused');
    ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, ccKey(), $s1, $b1, '10.00', null, null, $all, new CashierTender('10.00')),
        'INVALID_COMMAND', 'AC-31.13 a cashier post without the cashier (actor null) is refused');
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', $all, '10.00', 0), 'INVALID_COMMAND', 'AC-31.13 a cashier post with actor 0 is refused');
    foreach (['S02B-TEST-x', 'OR-99-000001', 'OR-1999-00001', 'OR-1999-0000001', 'or-1999-000001', 'OR-1999-000001x', 'PM-1999-000001'] as $badKey) {
        ccRefused(fn() => $cmd($badKey, $s1, $b1, '10.00', $all, '10.00'), 'INVALID_COMMAND', "AC-30.06 key '$badKey' (not a receipt number) is refused");
    }
    foreach (['NULL' => null, 'empty' => '', 'blank' => "   \t"] as $what => $badKey) {
        ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, $badKey, $s1, $b1, '10.00', null, $cashier, $all, new CashierTender('10.00')),
            'INVALID_COMMAND', "AC-30.06 a $what key is refused");
    }
    ccTypeError(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, ccKey(), $s1, $b1, 10.5, null, $cashier, $all, new CashierTender('20.00')),
        'AC-30.06 a float amount is refused (TypeError)');
    ccTypeError(fn() => new CashierTender(20.5), 'AC-30.06 a float cash received is refused (TypeError)');
    foreach (['0', '-5.00', '10.001', '1e3'] as $bad) {
        ccRefused(fn() => $cmd(ccKey(), $s1, $b1, $bad, $all, '10.00'), 'INVALID_AMOUNT', "AC-30.06 amount '$bad' is refused");
        ccRefused(fn() => new CashierTender($bad), 'INVALID_AMOUNT', "AC-30.06 cash received '$bad' is refused");
    }
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', $all, '9.99'), 'INVALID_AMOUNT', 'AC-31.13 cash received below the amount is refused');
    ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER, ccKey(), $s1, $b1, '10.00', 1000, $cashier, $all, new CashierTender('10.00')),
        'INVALID_COMMAND', 'a cashier post with a provider total is refused');
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', $all, '10.00', null, ' padded '), 'INVALID_COMMAND', 'remarks that are not trimmed are refused');
    ccRefused(fn() => $cmd(ccKey(), $s1, $b1, '10.00', $all, '10.00', null, "bad \xC3\x28 utf8"), 'INVALID_COMMAND', 'remarks that are not valid UTF-8 are refused');
    ccRefused(fn() => AllocationSelection::feeGroup(5), 'SELECTION_NOT_SUPPORTED', 'AC-30.06 FEE_GROUP is not supported until S0-2b2', 422);
    // S0-2b2a: several items are accepted now (this check replaced "two items are not supported until S0-2b2").
    $two = AllocationSelection::specificItems([$fx['items']['T1'], $fx['items']['M1']]);
    cc($two->billingItemIds === [$fx['items']['T1'], $fx['items']['M1']] && $two->toAllocationContext() === ['SPECIFIC_ITEMS', null]
        && $two->allocationItemIds() === [$fx['items']['T1'], $fx['items']['M1']] && AllocationSelection::specificItems([12])->allocationItemIds() === [],
        'AC-30.06 two items are accepted (context SPECIFIC_ITEMS with the list); one item keeps the legacy pair');
    ccRefused(fn() => AllocationSelection::specificItems(range(1, AllocationSelection::MAX_ITEMS + 1)), 'INVALID_COMMAND', 'AC-30.06 more than 50 items are refused');
    cc(count(AllocationSelection::specificItems(range(1, AllocationSelection::MAX_ITEMS))->billingItemIds) === 50, 'AC-30.06 50 items are accepted');
    ccRefused(fn() => AllocationSelection::specificItems([]), 'INVALID_COMMAND', 'an empty item list is refused');
    ccRefused(fn() => AllocationSelection::specificItems([7, 7]), 'INVALID_COMMAND', 'a duplicate item is refused');
    ccRefused(fn() => AllocationSelection::specificItems([0]), 'INVALID_COMMAND', 'item id 0 is refused');
    ccRefused(fn() => AllocationSelection::specificItems(['7']), 'INVALID_COMMAND', 'a non-integer item id is refused');
    ccRefused(fn() => AllocationSelection::legacyCategory(0), 'INVALID_COMMAND', 'a category target 0 is refused');
    ccRefused(fn() => new AllocationSelection(AllocationSelection::LEGACY_CATEGORY), 'INVALID_COMMAND', 'a category selection without a target is refused');
    ccRefused(fn() => new AllocationSelection(AllocationSelection::ALL_OUTSTANDING, 3), 'INVALID_COMMAND', 'a target on a selection that takes none is refused');
    ccRefused(fn() => new AllocationSelection(AllocationSelection::ENROLLMENT_PRIORITY, null, [3]), 'INVALID_COMMAND', 'items on a non-item selection are refused');
    ccRefused(fn() => new AllocationSelection('GENERAL_PRIORITY'), 'INVALID_COMMAND', 'an unknown selection type is refused');
    cc(AllocationSelection::enrollmentPriority()->toAllocationContext() === ['ENROLLMENT_PRIORITY', null]
        && AllocationSelection::allOutstanding()->toAllocationContext() === ['GENERAL_PRIORITY', null]
        && AllocationSelection::legacyCategory(9)->toAllocationContext() === ['CATEGORY_PRIORITY', 9]
        && AllocationSelection::specificItems([12])->toAllocationContext() === ['SPECIFIC_ITEM', 12],
        'each selection maps to the legacy allocation context pair');
    ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02B-TEST-gw', $s1, $b1, '10.00', 1000, null, $all),
        'INVALID_COMMAND', 'AC-30.06 a gateway command with a selection is refused');
    ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02B-TEST-gw', $s1, $b1, '10.00', 1000, null, null, new CashierTender('10.00')),
        'INVALID_COMMAND', 'AC-30.06 a gateway command with a tender is refused');
    ccRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02B-TEST-gw', $s1, $b1, '10.00', 1000, null, null, null, 'x'),
        'INVALID_COMMAND', 'a gateway command with remarks is refused');
    $tender = new CashierTender('2000.5');
    cc($tender->cashReceived === '2000.50' && $tender->cashReceivedCentavos === 200050, 'cash received is normalized to a 2-decimal string and centavos');
    cc(LedgerMoney::formatCentavos(0) === '0.00' && LedgerMoney::formatCentavos(5) === '0.05' && LedgerMoney::formatCentavos(123456) === '1,234.56'
        && LedgerMoney::formatCentavos(9999999999) === '99,999,999.99' && LedgerMoney::formatCentavos(100000) === '1,000.00',
        'formatCentavos gives number_format text without float');

    // ---------------------------------------------------------------- 2. no open transaction
    $before = ccCounts($pdo, $fx);
    ccRefused(fn() => $ledger->postPayment($cmd(ccKey(), $s1, $b1, '10.00', $all, '10.00')), 'NO_ACTIVE_TRANSACTION', 'a cashier post without a transaction is refused', 500);
    cc(ccCounts($pdo, $fx) === $before, 'the refused call wrote nothing');

    // ---------------------------------------------------------------- 3. valid post per selection type, AC-30.05 / AC-30.10
    $k1 = ccKey();
    $r1 = $post($cmd($k1, $s1, $b1, '1500.00', $all, '1500.00'));
    $row = ccRow($pdo, $k1);
    cc(!$r1->replayed && $r1->status === 'Verified' && $r1->referenceNumber === $k1 && $r1->amount === '1500.00' && $r1->allocationApplied && $r1->changeAmount === '0.00',
        'AC-30.10 ALL_OUTSTANDING: first result, Verified, allocated');
    cc($row['transaction_type'] === 'Walk-in' && $row['payment_method'] === 'Walk-in' && $row['payment_channel'] === 'Cash' && $row['payment_status'] === 'Verified'
        && (int) $row['is_today'] === 1 && $row['verified_at'] !== null && (int) $row['verified_by'] === $cashier
        && $row['reference_number'] === $k1 && $row['receipt_number'] === $k1 && $row['amount'] === '1500.00' && $row['cash_received'] === '1500.00'
        && $row['change_amount'] === '0.00' && $row['remarks'] === 'S02B-TEST' && (int) $row['student_id'] === $s1 && (int) $row['billing_id'] === $b1,
        'AC-30.10 the inserted row has the same columns and values as the Cashier insert before S0-2b');
    cc($row['allocation_context'] === 'ENROLLMENT_PRIORITY' && $row['category_id'] === null && $row['billing_item_id'] === null && $row['gateway_environment'] === null
        && $row['payment_intent_id'] === null && $row['checkout_session_id'] === null && $row['processing_fee'] === null && $row['checkout_total'] === null && $row['expires_at'] === null,
        'S2B-3: no other column is set (allocation_context keeps the column default, known gap)');
    cc(ccAllocations($pdo, $fx, $r1->paymentId) === [['M1', '300.00'], ['L1', '200.00'], ['T1', '1000.00']], 'AC-30.10 ALL_OUTSTANDING reaches tuition (priority order)');
    cc(array_sum(array_map(static fn(array $a): int => LedgerMoney::storedToCentavos($a[1]), ccAllocations($pdo, $fx, $r1->paymentId))) === 150000,
        'AC-30.05 allocations equal the payment exactly');

    // S0-2b2a (B2-4): the enrollment scope here is 500.00 (below PHP 1,000.00), so the payment must be exactly 500.00.
    // Before S0-2b2a this check posted 400.00; 400.00 is now refused (behaviour change (2), AC-30.09).
    $k2 = ccKey();
    ccRefused(fn() => $post($cmd(ccKey(), $s2, $b2, '400.00', AllocationSelection::enrollmentPriority(), '400.00')), 'BELOW_ENROLLMENT_MINIMUM',
        'AC-30.09 ENROLLMENT_PRIORITY 400.00 on a 500.00 enrollment scope is refused', 422);
    $r2 = $post($cmd($k2, $s2, $b2, '500.00', AllocationSelection::enrollmentPriority(), '500.00'));
    cc(ccAllocations($pdo, $fx, $r2->paymentId) === [['M2', '300.00'], ['L2', '200.00']], 'AC-30.10 ENROLLMENT_PRIORITY: nothing is allocated to tuition');
    cc((string) $pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id = ' . $fx['items']['T2'])->fetchColumn() === '1000.00', 'tuition item untouched');

    $k3 = ccKey();
    $r3 = $post($cmd($k3, $s3, $b3, '150.00', AllocationSelection::legacyCategory($fx['categories']['B']), '150.00'));
    cc(ccAllocations($pdo, $fx, $r3->paymentId) === [['L3', '150.00']], 'AC-30.10 LEGACY_CATEGORY: only that category');
    $k3b = ccKey();
    $r3b = $post($cmd($k3b, $s3, $b3, '250.00', AllocationSelection::specificItems([$fx['items']['T3']]), '250.00'));
    cc(ccAllocations($pdo, $fx, $r3b->paymentId) === [['T3', '250.00']], 'AC-30.10 SPECIFIC_ITEMS: exactly the one item');

    // ---------------------------------------------------------------- 4. change in centavos, AC-31.06 (change part only)
    $k4 = ccKey();
    $r4 = $post($cmd($k4, $s4, $b4, '1625.00', $all, '2000.00'));
    $row4 = ccRow($pdo, $k4);
    cc($row4['change_amount'] === '375.00' && $row4['cash_received'] === '2000.00' && $row4['amount'] === '1625.00' && $r4->changeAmount === '375.00',
        'AC-31.06 amount 1625.00, cash 2000.00 -> change_amount 375.00 exactly');
    $k4b = ccKey();
    $r4b = $post($cmd($k4b, $s4, $b4, '0.10', $all, '0.30'));
    cc(ccRow($pdo, $k4b)['change_amount'] === '0.20' && $r4b->changeAmount === '0.20', 'change 0.30 - 0.10 = 0.20 exactly (no float rounding)');

    // ---------------------------------------------------------------- 5. replay, AC-30.01 / AC-31.03
    $afterPosts = ccCounts($pdo, $fx);
    $verifiedAt = $row4['verified_at'];
    $replay = $post($cmd($k4, $s4, $b4, '1625.00', $all, '2000.00'));
    cc($replay->replayed && $replay->toArray() === $r4->toArray(), 'AC-30.01 replay (same key and body) returns the first result');
    cc(ccCounts($pdo, $fx) === $afterPosts && ccRow($pdo, $k4)['verified_at'] === $verifiedAt, 'AC-31.03 replay writes nothing (rows, allocations, time)');
    cc($replay->selectionCompared === true, 'AC-30.01 the replay compared the stored selection');
    // S0-2b2a: the selection is stored now, so another selection on the same key is a conflict (before: the first result).
    ccRefused(fn() => $post($cmd($k4, $s4, $b4, '1625.00', AllocationSelection::enrollmentPriority(), '2000.00')), 'IDEMPOTENCY_CONFLICT',
        'AC-30.02 same receipt number with another selection -> 409', 409);
    $replayOtherRemarks = $post($cmd($k4, $s4, $b4, '1625.00', $all, '2000.00', null, 'other remarks'));
    cc($replayOtherRemarks->replayed && $replayOtherRemarks->toArray() === $r4->toArray(),
        'known limit: remarks are not compared on a Ledger replay (the claim fingerprint guards them)');
    cc(ccCounts($pdo, $fx) === $afterPosts, 'AC-30.02 the conflict and the replays wrote nothing');

    // ---------------------------------------------------------------- 6. same key, other body -> 409, AC-30.02
    $conflicts = [
        'another student' => $cmd($k4, $s1, $b4, '1625.00', $all, '2000.00'),
        'another billing' => $cmd($k4, $s4, $b1, '1625.00', $all, '2000.00'),
        'another amount' => $cmd($k4, $s4, $b4, '1624.99', $all, '2000.00'),
        'another cashier' => $cmd($k4, $s4, $b4, '1625.00', $all, '2000.00', S02B_CASHIERS[1]),
        'other cash received' => $cmd($k4, $s4, $b4, '1625.00', $all, '2000.01'),
    ];
    foreach ($conflicts as $what => $command) {
        ccRefused(fn() => $post($command), 'IDEMPOTENCY_CONFLICT', "AC-30.02 same receipt number with $what -> 409", 409);
    }
    // An online attempt's reference used as a cashier key: never a replay of someone else's payment.
    $online = ccKey();
    $pdo->prepare("INSERT INTO payments (student_id, billing_id, allocation_context, transaction_type, payment_method, amount, checkout_total, payment_channel, reference_number, payment_status, payment_date, gateway_environment)
        VALUES (?, ?, 'ENROLLMENT_PRIORITY', 'Online', 'Online', '10.00', '10.23', 'QRPh', ?, 'Pending', CURDATE(), 'live')")->execute([$s5, $b5, $online]);
    $afterOnline = ccCounts($pdo, $fx);
    ccRefused(fn() => $post($cmd($online, $s5, $b5, '10.00', $all, '10.00')), 'IDEMPOTENCY_CONFLICT', 'AC-30.02 a key held by an online attempt -> 409', 409);
    cc(ccCounts($pdo, $fx) === $afterOnline && ccRow($pdo, $online)['payment_status'] === 'Pending', 'AC-30.02 conflicts wrote nothing');

    // ---------------------------------------------------------------- 7. above the selected scope, AC-30.05
    $over = [
        'ENROLLMENT_PRIORITY above the non-tuition balance' => [ccKey(), '200.00', AllocationSelection::enrollmentPriority()],
        'SPECIFIC_ITEMS above the item balance' => [ccKey(), '150.00', AllocationSelection::specificItems([$fx['items']['M5']])],
    ];
    foreach ($over as $what => [$key, $amount, $selection]) {
        $beforeOver = ccCounts($pdo, $fx);
        try {
            $post($cmd($key, $s5, $b5, $amount, $selection, $amount));
            cc(false, "AC-30.05 $what is refused");
        } catch (RuntimeException $e) {
            cc(!($e instanceof LedgerPostingException) && str_contains($e->getMessage(), 'exceeds the payable balance'), "AC-30.05 $what is refused by the allocation service");
        }
        cc(ccRow($pdo, $key) === [] && ccCounts($pdo, $fx) === $beforeOver, "AC-30.05 after the caller's rollback nothing exists ($what)");
    }

    $id = static fn(string $label): int => $fx['items'][$label];

    // ---------------------------------------------------------------- 9. stored selection (S0-2b2a, B2-2), AC-30.01 / AC-30.02
    cc(ledgerSelectionRead($pdo, $r1->paymentId) === ['source' => 'CASHIER', 'type' => 'ALL_OUTSTANDING', 'category_id' => null, 'fee_catalog_group_id' => null, 'items' => []]
        && ledgerSelectionRead($pdo, $r2->paymentId) === ['source' => 'CASHIER', 'type' => 'ENROLLMENT_PRIORITY', 'category_id' => null, 'fee_catalog_group_id' => null, 'items' => []]
        && ledgerSelectionRead($pdo, $r3->paymentId) === ['source' => 'CASHIER', 'type' => 'LEGACY_CATEGORY', 'category_id' => $fx['categories']['B'], 'fee_catalog_group_id' => null, 'items' => []]
        && ledgerSelectionRead($pdo, $r3b->paymentId) === ['source' => 'CASHIER', 'type' => 'SPECIFIC_ITEMS', 'category_id' => null, 'fee_catalog_group_id' => null, 'items' => [$id('T3')]],
        'AC-30.01 every cashier posting stored its selection (type, target, items) with posting_source CASHIER');
    $beforeRollback = ccCounts($pdo, $fx);
    $kRolled = ccKey();
    $pdo->beginTransaction();
    $rolled = $ledger->postPayment($cmd($kRolled, $s6, $b6, '10.00', AllocationSelection::specificItems([$id('A6a'), $id('B6a')]), '10.00'));
    $inside = ledgerSelectionRead($pdo, $rolled->paymentId);
    $pdo->rollBack();
    cc($inside !== null && $inside['items'] === [$id('A6a'), $id('B6a')], 'the selection and its items are written inside the posting transaction');
    cc(ccRow($pdo, $kRolled) === [] && ledgerSelectionRead($pdo, $rolled->paymentId) === null && ccCounts($pdo, $fx) === $beforeRollback,
        "after the caller's rollback no payment, selection or item row exists");

    // ---------------------------------------------------------------- 10. several items of one billing, AC-30.05
    $k6 = ccKey();
    $r6 = $post($cmd($k6, $s6, $b6, '400.00', AllocationSelection::specificItems([$id('B6a'), $id('A6a')]), '400.00'));
    cc(ccAllocations($pdo, $fx, $r6->paymentId) === [['A6a', '300.00'], ['B6a', '100.00']],
        'AC-30.05 two items: filled in priority order (category priority, then id; until FS-T14), the last one partly paid');
    cc(ledgerSelectionRead($pdo, $r6->paymentId)['items'] === [$id('B6a'), $id('A6a')], 'the stored item list keeps the order the payer gave');
    $k6b = ccKey();
    $r6b = $post($cmd($k6b, $s6, $b6, '1150.00', AllocationSelection::specificItems([$id('T6'), $id('A6b'), $id('B6a')]), '1200.00'));
    cc(ccAllocations($pdo, $fx, $r6b->paymentId) === [['A6b', '100.00'], ['B6a', '100.00'], ['T6', '950.00']] && $r6b->changeAmount === '50.00',
        'AC-30.05 three items: priority order, the last one (tuition) partly paid, sum 1150.00 = amount');
    // Replay of a several-items posting: same order -> first result; other order -> 409.
    $replay6 = $post($cmd($k6, $s6, $b6, '400.00', AllocationSelection::specificItems([$id('B6a'), $id('A6a')]), '400.00'));
    cc($replay6->replayed && $replay6->selectionCompared === true && $replay6->toArray() === $r6->toArray(), 'AC-30.01 same items in the same order -> the first result');
    ccRefused(fn() => $post($cmd($k6, $s6, $b6, '400.00', AllocationSelection::specificItems([$id('A6a'), $id('B6a')]), '400.00')), 'IDEMPOTENCY_CONFLICT',
        'AC-30.02 same receipt number with the items in another order -> 409', 409);
    ccRefused(fn() => $post($cmd($k6, $s6, $b6, '400.00', AllocationSelection::specificItems([$id('B6a')]), '400.00')), 'IDEMPOTENCY_CONFLICT',
        'AC-30.02 same receipt number with fewer items -> 409', 409);
    $refusedItems = [
        'an item of another billing' => [[$id('T6'), $id('M1')], '10.00', 'not payable for this billing'],
        'a paid item' => [[$id('T6'), $id('A6a')], '10.00', 'not payable for this billing'],
        'an amount above the selected total' => [[$id('T6'), $id('B6b')], '130.01', 'exceeds the payable balance'],
    ];
    foreach ($refusedItems as $what => [$items, $amount, $text]) {
        $beforeItems = ccCounts($pdo, $fx);
        $key = ccKey();
        try {
            $post($cmd($key, $s6, $b6, $amount, AllocationSelection::specificItems($items), $amount));
            cc(false, "AC-30.05 several items with $what is refused");
        } catch (RuntimeException $e) {
            cc(!($e instanceof LedgerPostingException) && str_contains($e->getMessage(), $text), "AC-30.05 several items with $what is refused by the allocation service ({$e->getMessage()})");
        }
        cc(ccRow($pdo, $key) === [] && ccCounts($pdo, $fx) === $beforeItems, "AC-30.05 nothing written after the refusal ($what)");
    }
    $r6c = $post($cmd(ccKey(), $s6, $b6, '130.00', AllocationSelection::specificItems([$id('T6'), $id('B6b')]), '130.00'));
    cc(ccAllocations($pdo, $fx, $r6c->paymentId) === [['B6b', '80.00'], ['T6', '50.00']], 'AC-30.05 exactly the selected total pays both items in full');

    // A Cashier row posted before S0-2b2a: no selection row (B2-3). Its replay is compared on the body only.
    $kOld = ccKey();
    $pdo->prepare("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, remarks, verified_at)
        VALUES (?, ?, ?, 'Walk-in', 'Walk-in', '5.00', '5.00', '0.00', 'Cash', ?, 'Verified', CURDATE(), ?, 'S02B-TEST pre-S0-2b2a', CURRENT_TIMESTAMP)")
        ->execute([$s6, $b6, $cashier, $kOld, $kOld]);
    $afterOld = ccCounts($pdo, $fx);
    $replayOld = $post($cmd($kOld, $s6, $b6, '5.00', AllocationSelection::enrollmentPriority(), '5.00'));
    cc($replayOld->replayed && $replayOld->selectionCompared === false && ledgerSelectionRead($pdo, $replayOld->paymentId) === null && ccCounts($pdo, $fx) === $afterOld,
        'B2-3 a pre-S0-2b2a row (no selection) replays on the body only: selectionCompared = false, no selection invented, nothing written');

    // ---------------------------------------------------------------- 11. enrollment minimum (B2-4), AC-30.09 / AC-31.07 / AC-30.10
    $minimum = [
        'scope 5,000.00, amount 999.99' => [$s7, $b7, '999.99', 'Enrollment payment must be at least ₱1,000.00.'],
        'scope 750.00, amount 500.00' => [$s8, $b8, '500.00', 'Enrollment payment must be exactly the remaining enrollment balance of ₱750.00.'],
    ];
    foreach ($minimum as $what => [$sid, $bid, $amount, $message]) {
        $beforeMin = ccCounts($pdo, $fx);
        $key = ccKey();
        try {
            $post($cmd($key, $sid, $bid, $amount, AllocationSelection::enrollmentPriority(), $amount));
            cc(false, "AC-30.09 $what is refused");
        } catch (LedgerPostingException $e) {
            cc($e->errorCode === 'BELOW_ENROLLMENT_MINIMUM' && $e->httpStatus === 422 && $e->getMessage() === $message,
                "AC-30.09 / AC-31.07 $what -> BELOW_ENROLLMENT_MINIMUM with the exact message (got {$e->errorCode}: {$e->getMessage()})");
        }
        cc(ccRow($pdo, $key) === [] && ccCounts($pdo, $fx) === $beforeMin, "AC-30.09 nothing written ($what)");
    }
    $beforeOver = ccCounts($pdo, $fx);
    $kOver = ccKey();
    try {
        $post($cmd($kOver, $s8, $b8, '750.01', AllocationSelection::enrollmentPriority(), '750.01'));
        cc(false, 'AC-30.09 scope 750.00, amount 750.01 is refused');
    } catch (RuntimeException $e) {
        cc(!($e instanceof LedgerPostingException) && str_contains($e->getMessage(), 'exceeds the payable balance'), 'AC-30.09 scope 750.00, amount 750.01 -> refused above the scope (as before)');
    }
    cc(ccRow($pdo, $kOver) === [] && ccCounts($pdo, $fx) === $beforeOver, 'AC-30.09 nothing written (750.01)');
    $r7 = $post($cmd(ccKey(), $s7, $b7, '1000.00', AllocationSelection::enrollmentPriority(), '1000.00'));
    cc(ccAllocations($pdo, $fx, $r7->paymentId) === [['M7', '1000.00']], 'AC-30.09 scope 5,000.00, amount 1,000.00 is accepted; AC-30.10 tuition gets nothing');
    $r8 = $post($cmd(ccKey(), $s8, $b8, '750.00', AllocationSelection::enrollmentPriority(), '800.00'));
    cc(ccAllocations($pdo, $fx, $r8->paymentId) === [['M8', '500.00'], ['L8', '250.00']] && $r8->changeAmount === '50.00',
        'AC-30.09 scope 750.00, amount 750.00 (exactly the scope) is accepted; AC-30.10 tuition gets nothing');
    cc((string) $pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id = ' . $id('T7'))->fetchColumn() === '2000.00'
        && (string) $pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id = ' . $id('T8'))->fetchColumn() === '1000.00',
        'AC-30.10 the tuition items are untouched');

    // GATEWAY is not affected by the minimum and stores no selection in this task: a live 10.00 QR Ph attempt with the
    // enrollment context on the 4,000.00 enrollment scope posts and allocates.
    $kGw = 'S02B2A-TEST-gw-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO payments (student_id, billing_id, allocation_context, transaction_type, payment_method, amount, checkout_total, payment_channel, reference_number, payment_status, payment_date, gateway_environment, payment_intent_id)
        VALUES (?, ?, 'ENROLLMENT_PRIORITY', 'Online', 'Online', '10.00', '10.23', 'QRPh', ?, 'Pending', CURDATE(), 'live', ?)")->execute([$s7, $b7, $kGw, 'pi_' . $kGw]);
    $gw = $post(new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $kGw, $s7, $b7, '10.00', 1023));
    cc(!$gw->replayed && $gw->allocationApplied && ccAllocations($pdo, $fx, $gw->paymentId) === [['M7', '10.00']] && $gw->selectionCompared === null,
        'GATEWAY: a 10.00 enrollment-context posting is not refused by the cashier minimum');
    cc(ledgerSelectionRead($pdo, $gw->paymentId) === null, 'GATEWAY: no selection row is written in this task (S0-2d)');

    // ---------------------------------------------------------------- 8. source rules
    $src = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php');
    cc(!str_contains($src, 'beginTransaction(') && !str_contains($src, '->commit(') && !str_contains($src, '->rollBack('), 'the Ledger never begins, commits or rolls back');
    cc((bool) preg_match('/FROM payments WHERE reference_number = :reference_number FOR UPDATE/', substr($src, (int) strpos($src, 'function postCashier'))),
        'the cashier branch locks the key FOR UPDATE');
    cc(!preg_match('/allocation_context/', (string) preg_replace('/^\s*(\/\/|\*).*$/m', '', substr($src, (int) strpos($src, 'function postCashier'), (int) strpos($src, 'function sameCashierBody') - (int) strpos($src, 'function postCashier')))),
        'S2B-3: the cashier insert does not set allocation_context');
    $gatewayBranch = substr($src, (int) strpos($src, 'public function postPayment('), (int) strpos($src, 'private function postCashier(') - (int) strpos($src, 'public function postPayment('));
    cc($gatewayBranch !== '' && !str_contains($gatewayBranch, 'storeSelection(') && !str_contains($gatewayBranch, 'payment_allocation_selections'),
        'the GATEWAY branch writes no selection');
    // Review S2A-1: the replay reads the stored selection with locking reads, so a committed selection is never missed.
    $storedSelectionSrc = substr($src, (int) strpos($src, 'private function storedSelection('), (int) strpos($src, 'private function sameSelection(') - (int) strpos($src, 'private function storedSelection('));
    cc($storedSelectionSrc !== '' && preg_match_all('/\bFOR UPDATE\b/', $storedSelectionSrc) === 2
        && str_contains($storedSelectionSrc, 'FROM payment_allocation_selections WHERE payment_id = :payment_id FOR UPDATE')
        && str_contains($storedSelectionSrc, 'FROM payment_selection_items WHERE payment_id = :payment_id ORDER BY `position` FOR UPDATE'),
        'S2A-1 storedSelection() reads payment_allocation_selections and payment_selection_items with FOR UPDATE (locking reads)');
    // R-3: the receipt pattern lives in the contract, once; the contract requires no caller.
    $contractSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/ledger/PaymentLedgerPosting.php');
    cc(!preg_match('/require(_once)?\s*\(?[^;]*OfficialReceiptService\.php/', $contractSrc), 'R-3 the contract file does not require OfficialReceiptService.php');
    $patternCount = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT_PATH . '/modules/payment', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) $patternCount += substr_count((string) file_get_contents($file->getPathname()), 'OR-[0-9]{4}-[0-9]{6}');
    }
    cc($patternCount === 1 && OfficialReceiptService::RECEIPT_NUMBER_PATTERN === PostPaymentCommand::RECEIPT_NUMBER_PATTERN
        && preg_match(PostPaymentCommand::RECEIPT_NUMBER_PATTERN, 'OR-2026-000001') === 1,
        "R-3 the receipt pattern exists once (found $patternCount) and OfficialReceiptService refers to the contract's constant");
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    s02bKitCleanup(academicTestPdo(), $fx, null, false);   // no OR sequence was touched (keys are of the year 1999)
}

if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. S0-2b must be proven with it ON.\n";
    $failed = true;
}
$left = s02bKitLeft($pdo);
echo ($left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": S02B-TEST fixture rows left $left\n";
if ($failed || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Ledger CASHIER contract checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
