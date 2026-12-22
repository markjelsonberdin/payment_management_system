<?php
declare(strict_types=1);
/*
 * S0-2a regression (pms_payment_db_test only): the Ledger posting contract (PaymentLedgerPosting).
 *
 *   - command validation: amount 0, negative, more than 2 decimals, float, missing provider total -> refused
 *   - no open transaction -> refused (the Ledger never opens its own)
 *   - a valid post: Verified, allocated in full, never more than the payment
 *   - a replay (same key, same body) returns the first result and writes nothing
 *   - the same key with a different body -> IDEMPOTENCY_CONFLICT (409)
 *   - a payment larger than the payable balance is refused and leaves nothing behind
 *   - state rules (test environment, late Expired confirmation, Failed, unknown key, source not moved yet)
 *   - changePendingStatus touches Pending rows only (out-of-order events are safe)
 *   - real two-process races: two identical posts at the same moment give exactly one posting, the other a replay
 *
 * Fixtures are synthetic ("S02A-TEST") and removed at the end. On MariaDB 11.6+ the test refuses to report PASS
 * unless innodb_snapshot_isolation is ON (D-1 rule 5).
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-ledger-posting-contract-mariadb-regression.php [--rounds=20]
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/ledger-posting-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$rounds = max(1, (int) (getopt('', ['rounds:'])['rounds'] ?? 20));
$checks = 0;
function lc(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
/** Expects a LedgerPostingException with $code (and $http when given). */
function lcRefused(callable $operation, string $code, string $message, ?int $http = null): void
{
    try {
        $operation();
    } catch (LedgerPostingException $e) {
        lc($e->errorCode === $code && ($http === null || $e->httpStatus === $http), "$message (got {$e->errorCode}/{$e->httpStatus})");
        return;
    }
    lc(false, "$message (nothing was refused)");
}

$pdo = academicTestPdo();
$identity = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

ledgerKitRemoveLeftovers($pdo);
$fx = ledgerKitCreateFixtures($pdo);
[$s1, $s2] = $fx['students'];
[$b1, $b2] = $fx['billings'];
$ledger = new InProcessPaymentLedger($pdo);
$failed = false;
$raceSummary = ['rounds' => 0, 'one_post_one_replay' => 0, 'bad' => 0];

try {
    // ---------------------------------------------------------------- 1. command validation (no database)
    foreach (['0', '0.00', '-5.00', '10.001', '1e3', ' 10', '10.', '.5', '', '+10', '100000000.00', '1,000.00'] as $bad) {
        lcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-x', $s1, $b1, $bad, 100),
            'INVALID_AMOUNT', "amount '$bad' is refused");
    }
    try {
        new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-x', $s1, $b1, 10.5, 1050);
        lc(false, 'a float amount is refused');
    } catch (TypeError) {
        lc(true, 'a float amount is refused (type error)');
    }
    lcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-x', $s1, $b1, '10.00', null), 'INVALID_AMOUNT', 'gateway post without the provider total is refused');
    lcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-x', $s1, $b1, '10.00', 0), 'INVALID_AMOUNT', 'provider total 0 is refused');
    lcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, '', $s1, $b1, '10.00', 1000), 'INVALID_COMMAND', 'an empty idempotency key is refused');
    lcRefused(fn() => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, "x'; DROP TABLE payments;--", $s1, $b1, '10.00', 1000), 'INVALID_COMMAND', 'a malformed idempotency key is refused');
    lcRefused(fn() => new PostPaymentCommand('BANK', 'S02A-TEST-x', $s1, $b1, '10.00', 1000), 'INVALID_COMMAND', 'an unknown source is refused');
    $normalized = new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-x', $s1, $b1, '1500.5', 150050);
    lc($normalized->amount === '1500.50' && $normalized->amountCentavos === 150050, 'amount is normalized to a 2-decimal string and integer centavos');
    lcRefused(fn() => new PendingStatusChangeCommand('DELETE'), 'INVALID_COMMAND', 'an unknown status change is refused');
    lcRefused(fn() => new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED, null, 'pi_x', 'prod'), 'INVALID_COMMAND', 'an expiry without a valid environment is refused');

    // ---------------------------------------------------------------- 2. no open transaction
    $a1 = ledgerKitPendingPayment($pdo, $s1, $b1, '500.00', '511.40');
    $cmd1 = ledgerKitCommand($a1, $s1, $b1, '500.00', 51140);
    lcRefused(fn() => $ledger->postPayment($cmd1), 'NO_ACTIVE_TRANSACTION', 'postPayment without a transaction is refused', 500);
    lcRefused(fn() => $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_FAILED, null, $a1['intent'])),
        'NO_ACTIVE_TRANSACTION', 'changePendingStatus without a transaction is refused', 500);
    lc(ledgerKitPayment($pdo, $a1['payment_id'])['payment_status'] === 'Pending' && ledgerKitAllocatedCentavos($pdo, $a1['payment_id']) === 0,
        'the refused calls wrote nothing');

    // ---------------------------------------------------------------- 2b. follow-up A: NULL / empty / blank reference
    // An attempt whose reference_number is NULL (UNIQUE allows many NULLs). Every post or status change that names
    // no usable reference is refused before any write, even inside an open transaction.
    $noRef = ledgerKitPendingPayment($pdo, $s1, $b1, '100.00', '102.28');
    $pdo->prepare('UPDATE payments SET reference_number = NULL WHERE payment_id = ?')->execute([$noRef['payment_id']]);
    $beforeNoRef = ledgerKitCounts($pdo, $fx);
    foreach (['NULL' => null, 'empty' => '', 'whitespace-only' => "   \t"] as $what => $key) {
        $pdo->beginTransaction();
        lcRefused(fn() => $ledger->postPayment(new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $key, $s1, $b1, '100.00', 10228)),
            'INVALID_COMMAND', "postPayment with a $what reference is refused");
        foreach ([PendingStatusChangeCommand::MARK_FAILED, PendingStatusChangeCommand::MARK_EXPIRED] as $change) {
            lcRefused(fn() => $ledger->changePendingStatus(new PendingStatusChangeCommand($change, null, $key, 'live')),
                'INVALID_COMMAND', "changePendingStatus $change with a $what reference is refused");
        }
        lcRefused(fn() => $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_PROVIDER_INTENT, $noRef['payment_id'], $key)),
            'INVALID_COMMAND', "attaching a $what provider intent is refused");
        $pdo->commit();   // commit on purpose: if anything had been written, it would now be visible
    }
    lc(ledgerKitCounts($pdo, $fx) === $beforeNoRef, 'the refused NULL / empty / blank references created no payment row and no allocation row');
    lc(ledgerKitPayment($pdo, $noRef['payment_id'])['payment_status'] === 'Pending' && ledgerKitPayment($pdo, $noRef['payment_id'])['payment_intent_id'] === $noRef['intent'],
        'the attempt without a reference is untouched (still Pending, same intent)');

    // ---------------------------------------------------------------- 3. a valid post
    $before = ledgerKitCounts($pdo, $fx);
    $pdo->beginTransaction();
    $r1 = $ledger->postPayment($cmd1);
    $pdo->commit();
    $p1 = ledgerKitPayment($pdo, $a1['payment_id']);
    lc(!$r1->replayed && $r1->status === 'Verified' && $r1->paymentId === $a1['payment_id'] && $r1->referenceNumber === $a1['reference'], 'valid post: first result, Verified');
    lc($r1->allocationApplied && $r1->amount === '500.00', 'valid post: live payment is allocated');
    lc(array_column($r1->allocations, 'amount') === ['300.00', '200.00'], 'valid post: enrollment priority fills the first item, then the next');
    lc($p1['payment_status'] === 'Verified' && $p1['verified_at'] !== null, 'valid post: the row is Verified with a time');
    lc(ledgerKitAllocatedCentavos($pdo, $a1['payment_id']) === 50000, 'valid post: allocations equal the payment exactly (never more)');
    $bill = $pdo->query("SELECT remaining_balance, billing_status FROM billing WHERE billing_id = $b1")->fetch();
    lc((string) $bill['remaining_balance'] === '500.00' && $bill['billing_status'] === 'Partial', 'valid post: billing balance updated in the same transaction (R6)');
    $after = ledgerKitCounts($pdo, $fx);
    lc($after['payments'] === $before['payments'] && (int) $after['verified'] === (int) $before['verified'] + 1 && (int) $after['allocations'] === (int) $before['allocations'] + 2,
        'valid post: no new payment row, one more Verified, two allocations');

    // ---------------------------------------------------------------- 4. replay: same key, same body
    $pdo->beginTransaction();
    $r2 = $ledger->postPayment($cmd1);
    $pdo->commit();
    lc($r2->replayed && $r2->toArray() === $r1->toArray(), 'replay returns the first result');
    lc(ledgerKitCounts($pdo, $fx) === $after && ledgerKitPayment($pdo, $a1['payment_id'])['verified_at'] === $p1['verified_at'],
        'replay writes nothing (no second payment, allocation or time change)');

    // ---------------------------------------------------------------- 5. same key, different body -> 409
    $conflicts = [
        'a different amount' => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $a1['reference'], $s1, $b1, '400.00', 51140),
        'a different provider total' => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $a1['reference'], $s1, $b1, '500.00', 51141),
        'another student' => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $a1['reference'], $s2, $b1, '500.00', 51140),
        'another billing' => new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $a1['reference'], $s1, $b2, '500.00', 51140),
    ];
    foreach ($conflicts as $what => $command) {
        $pdo->beginTransaction();
        lcRefused(fn() => $ledger->postPayment($command), 'IDEMPOTENCY_CONFLICT', "same key with $what -> 409", 409);
        $pdo->rollBack();
    }
    lc(ledgerKitCounts($pdo, $fx) === $after, 'conflicts wrote nothing');

    // ---------------------------------------------------------------- 6. the allocation can never exceed what is payable
    $big = ledgerKitPendingPayment($pdo, $s1, $b1, '2000.00', '2045.60');   // only 500.00 is still payable on b1
    $pdo->beginTransaction();
    try {
        $ledger->postPayment(ledgerKitCommand($big, $s1, $b1, '2000.00', 204560));
        lc(false, 'a payment above the payable balance is refused');
    } catch (RuntimeException $e) {
        lc(str_contains($e->getMessage(), 'exceeds the payable balance'), 'a payment above the payable balance is refused by the allocation service');
    }
    $pdo->rollBack();
    lc(ledgerKitPayment($pdo, $big['payment_id'])['payment_status'] === 'Pending' && ledgerKitAllocatedCentavos($pdo, $big['payment_id']) === 0,
        'the refused post left the attempt Pending with no allocation');
    $rest = ledgerKitPendingPayment($pdo, $s1, $b1, '500.00', '511.40');
    $pdo->beginTransaction();
    $ledger->postPayment(ledgerKitCommand($rest, $s1, $b1, '500.00', 51140));
    $pdo->commit();
    $bill = $pdo->query("SELECT remaining_balance, billing_status FROM billing WHERE billing_id = $b1")->fetch();
    $billAllocated = (string) $pdo->query("SELECT SUM(pa.allocated_amount) FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id WHERE bi.billing_id = $b1")->fetchColumn();
    lc((string) $bill['remaining_balance'] === '0.00' && $bill['billing_status'] === 'Paid' && $billAllocated === '1000.00',
        'two posts fill the billing exactly (1000.00 allocated, 0.00 left)');

    // ---------------------------------------------------------------- 7. mismatch before posting, and state rules
    $a2 = ledgerKitPendingPayment($pdo, $s2, $b2, '100.00', '102.28');
    $pdo->beginTransaction();
    lcRefused(fn() => $ledger->postPayment(ledgerKitCommand($a2, $s2, $b2, '100.00', 10227)), 'POSTING_MISMATCH', 'provider total 1 centavo short is refused before posting');
    $pdo->rollBack();
    lc(ledgerKitPayment($pdo, $a2['payment_id'])['payment_status'] === 'Pending', 'the mismatch left the attempt Pending');

    $test = ledgerKitPendingPayment($pdo, $s2, $b2, '50.00', '51.14', 'test');
    $pdo->beginTransaction();
    $rt = $ledger->postPayment(ledgerKitCommand($test, $s2, $b2, '50.00', 5114));
    $pdo->commit();
    lc(!$rt->allocationApplied && $rt->allocations === [] && ledgerKitPayment($pdo, $test['payment_id'])['payment_status'] === 'Verified',
        'a TEST attempt is Verified but never allocated');

    $late = ledgerKitPendingPayment($pdo, $s2, $b2, '100.00', '102.28', 'live', 'QRPh', 'Expired');
    $pdo->beginTransaction();
    $rl = $ledger->postPayment(ledgerKitCommand($late, $s2, $b2, '100.00', 10228));
    $pdo->commit();
    lc($rl->allocationApplied && ledgerKitAllocatedCentavos($pdo, $late['payment_id']) === 10000, 'a late confirmation of an Expired attempt still posts (as before)');

    $dead = ledgerKitPendingPayment($pdo, $s2, $b2, '100.00', '102.28', 'live', 'QRPh', 'Failed');
    $pdo->beginTransaction();
    lcRefused(fn() => $ledger->postPayment(ledgerKitCommand($dead, $s2, $b2, '100.00', 10228)), 'INVALID_STATE', 'a Failed attempt cannot be posted', 409);
    lcRefused(fn() => $ledger->postPayment(new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, 'S02A-TEST-unknown', $s2, $b2, '100.00', 10228)),
        'PAYMENT_NOT_FOUND', 'an unknown key is refused');
    // S0-2b moved the Cashier onto the Ledger (its checks: payment-ledger-cashier-contract-mariadb-regression.php).
    // S0-2c moved the payment concern too (its checks: payment-ledger-concern-contract-mariadb-regression.php). A gateway
    // attempt's reference used as a CONCERN command, without the concern evidence, is refused before any database work.
    lcRefused(fn() => $ledger->postPayment(new PostPaymentCommand(PostPaymentCommand::SOURCE_CONCERN, $a2['reference'], $s2, $b2, '100.00')),
        'INVALID_COMMAND', 'a concern command without the concern evidence is refused (S0-2c)');
    $pdo->rollBack();

    // ---------------------------------------------------------------- 8. changePendingStatus: Pending rows only
    $change = static function (PendingStatusChangeCommand $c) use ($pdo, $ledger): int {
        $pdo->beginTransaction();
        $n = $ledger->changePendingStatus($c);
        $pdo->commit();
        return $n;
    };
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_FAILED, null, $a1['intent'])) === 0
        && ledgerKitPayment($pdo, $a1['payment_id'])['payment_status'] === 'Verified', 'payment.failed after payment.paid changes nothing (out of order)');
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED, null, $a1['intent'], 'live')) === 0
        && ledgerKitPayment($pdo, $a1['payment_id'])['payment_status'] === 'Verified', 'an expiry after payment.paid changes nothing (out of order)');
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED, null, $a2['intent'], 'test')) === 0
        && ledgerKitPayment($pdo, $a2['payment_id'])['payment_status'] === 'Pending', 'an expiry for another environment changes nothing');
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED, null, $a2['intent'], 'live')) === 1
        && ($e2 = ledgerKitPayment($pdo, $a2['payment_id']))['payment_status'] === 'Expired' && str_contains((string) $e2['remarks'], '[QR Expired]'),
        'an expiry of a Pending attempt sets Expired with the remark');
    $f = ledgerKitPendingPayment($pdo, $s2, $b2, '10.00', '10.23');
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_FAILED, null, $f['intent'])) === 1
        && ledgerKitPayment($pdo, $f['payment_id'])['payment_status'] === 'Failed', 'payment.failed on a Pending attempt sets Failed');
    $n = ledgerKitPendingPayment($pdo, $s2, $b2, '10.00', '10.23', 'test');
    $change(new PendingStatusChangeCommand(PendingStatusChangeCommand::NOTE_TEST_ATTEMPT_FAILED, $n['payment_id']));
    $change(new PendingStatusChangeCommand(PendingStatusChangeCommand::NOTE_TEST_ATTEMPT_FAILED, $n['payment_id']));
    $noted = ledgerKitPayment($pdo, $n['payment_id']);
    lc($noted['payment_status'] === 'Pending' && substr_count((string) $noted['remarks'], '[PayMongo test attempt failed]') === 1,
        'a failed test attempt is noted once and stays Pending for a retry');
    $newIntent = 'pi_s02atest' . bin2hex(random_bytes(8));
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_PROVIDER_INTENT, $n['payment_id'], $newIntent)) === 1
        && ledgerKitPayment($pdo, $n['payment_id'])['payment_intent_id'] === $newIntent, 'a new provider intent is attached to an open attempt');
    lc($change(new PendingStatusChangeCommand(PendingStatusChangeCommand::ATTACH_PROVIDER_INTENT, $a1['payment_id'], 'pi_s02atestposted')) === 0
        && ledgerKitPayment($pdo, $a1['payment_id'])['payment_intent_id'] === $a1['intent'], 'a posted payment never gets a new provider intent');

    // ---------------------------------------------------------------- 9. two identical posts at the same moment
    $worker = __DIR__ . '/helpers/ledger-posting-race-worker.php';
    for ($i = 1; $i <= $rounds; $i++) {
        $attempt = ledgerKitPendingPayment($pdo, $s2, $b2, '10.00', '10.23');
        $at = microtime(true) + 0.6;
        $procs = $pipes = $out = [];
        foreach ([0, 1] as $w) {
            $procs[$w] = proc_open([PHP_BINARY, $worker, (string) $at, $attempt['reference'], (string) $s2, (string) $b2, '10.00', '1023'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], null, null, ['bypass_shell' => true]);
        }
        foreach ([0, 1] as $w) {
            $raw = trim((string) stream_get_contents($pipes[$w][1]));
            $err = trim((string) stream_get_contents($pipes[$w][2]));
            proc_close($procs[$w]);
            $out[$w] = json_decode($raw, true) ?: ['ok' => false, 'code' => 'NO_OUTPUT', 'raw' => $raw . $err];
        }
        $raceSummary['rounds']++;
        $bothOk = ($out[0]['ok'] ?? false) && ($out[1]['ok'] ?? false);
        $posted = $bothOk ? (int) !$out[0]['replayed'] + (int) !$out[1]['replayed'] : -1;
        $sameBody = $bothOk && $out[0]['body'] === $out[1]['body'];
        $exact = ledgerKitAllocatedCentavos($pdo, $attempt['payment_id']) === 1000
            && ledgerKitPayment($pdo, $attempt['payment_id'])['payment_status'] === 'Verified';
        if ($bothOk && $posted === 1 && $sameBody && $exact) {
            $raceSummary['one_post_one_replay']++;
        } else {
            $raceSummary['bad']++;
            echo "  round $i: " . json_encode($out) . ' allocated=' . ledgerKitAllocatedCentavos($pdo, $attempt['payment_id']) . "\n";
        }
    }
    lc($raceSummary['bad'] === 0 && $raceSummary['one_post_one_replay'] === $rounds,
        "two identical concurrent posts: exactly one posting and one replay with the same body, allocated once ($rounds rounds)");
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();   // release our row locks before the clean-up connection deletes
    ledgerKitCleanup(academicTestPdo(), $fx);
}

echo "race: {$raceSummary['one_post_one_replay']}/{$raceSummary['rounds']} rounds with exactly one posting and one replay, {$raceSummary['bad']} bad\n";
if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. S0-2a must be proven with it ON.\n";
    $failed = true;
}
$left = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02A-TEST-%'")->fetchColumn();
echo ($left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": S02A-TEST fixture students left $left\n";
if ($failed || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Ledger posting contract checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
