<?php
declare(strict_types=1);
/*
 * S0-2b regression (pms_payment_db_test only): the Cashier walk-in posting through the Ledger behaves exactly as
 * before (behaviour parity), plus a same-form race.
 *
 * Part 1 (committed, then cleaned): drives CashierWalkInPaymentService::post() through a fixed list of scenarios
 * (each payment context, change, cash below the amount, amounts above the scope, bad inputs, a replay of the same
 * form, the same form key with other details, an unknown billing) and records for each: accepted or refused, the
 * exception class and message text, the receipt number used (as an offset from the sequence start), the inserted
 * payments rows (every column except ids and timestamps), the allocations, the billing and item balances, and the
 * claim rows (fingerprints included). Every scenario also has its own expected result, so the file is a standing
 * regression test (AC-31.03, AC-31.05, AC-31.13).
 *   --record=PATH   writes the record as JSON (used to record the old code from c8168cb)
 *   --compare=PATH  compares this run's record with a saved one; any difference fails (the parity proof)
 * The returned 'amount' changed type on purpose (float before S0-2b, DECIMAL string after; approved in the
 * handoff); it is recorded as normalized text and its PHP type is kept apart, outside the comparison.
 * "Not-yet-billed billing": the billing table has no draft/not-billed state in this schema, so that scenario cannot
 * be built (reported as not applicable).
 *
 * Part 2 (committed, then cleaned): two processes submit the SAME form (same cashier, same key, same body) at the
 * same moment, --rounds times (default 20): exactly one payment and one receipt number; the other gets the first
 * receipt back as a replay; allocated once (AC-30.03, AC-31.03).
 *
 * Part 3 (S0-2b follow-up): float-sensitive amounts (0.29, 0.1 + 0.2, 1.15 * 3, ...) keep the c8168cb fingerprint
 * and are stored as exact decimals; amounts with more than two decimals (1.005, 1/3, 2.675) are refused before any
 * claim or OR number. Not part of the --record/--compare parity record.
 *
 * S0-2b2a:
 *   - the record also holds the stored selection of every posting ('selections'); --compare maps every difference
 *     to an allowed change: (1) the new selection rows, (2) an enrollment-priority scenario now refused by the
 *     enrollment minimum. Any other difference fails.
 *   - Part 4 (not part of the record): item_ids[] input checks (refused before any claim or OR number, AC-31.13);
 *     several items through the service, the fingerprint with item_ids, the same form twice (AC-31.03); the enrollment
 *     minimum through the service with the exact message and no OR number used (AC-30.09, AC-31.07, AC-31.05); and the
 *     same-form race with item_ids (--rounds rounds).
 *   --legacy-parts-only  runs Parts 1-3 only (for recording the 6fe5506 code, which has no item_ids or minimum)
 *
 * On MariaDB 11.6+ the test refuses to report PASS unless innodb_snapshot_isolation is ON.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-cashier-walkin-ledger-mariadb-regression.php [--rounds=20] [--record=PATH] [--compare=PATH] [--legacy-parts-only]
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/cashier-ledger-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$opts = getopt('', ['rounds:', 'record:', 'compare:', 'legacy-parts-only']);
$rounds = max(1, (int) ($opts['rounds'] ?? 20));
$legacyOnly = isset($opts['legacy-parts-only']);
$checks = 0;
function wl(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$pdo = academicTestPdo();
$identity = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";
if ((int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'D1B-TEST%'")->fetchColumn() !== 0) {
    fwrite(STDERR, "REFUSED: D1B-TEST fixtures from an earlier run are still in the test DB.\n");
    exit(2);
}

s02bKitRemoveLeftovers($pdo);
$sequenceBefore = orKitSequence($pdo);
$start = $sequenceBefore ?? 1;
$E = 'Enrollment Assessment';
$fx = s02bKitCreateFixtures($pdo, [
    ['type' => 'Enrollment', 'items' => [['T', 'T', '5000.00', $E], ['M', 'A', '1000.00', $E], ['L', 'B', '500.00', $E]]],
    ['type' => 'Assessment', 'items' => [['A2', 'A', '2000.00', 'Assessment'], ['B2', 'B', '800.00', 'Assessment']]],
    ['type' => 'Assessment', 'items' => [['R', 'A', '10000.00', 'Assessment']]],
    // S0-2b2a Part 4 only. The 46 scenarios never touch these billings, and their state is recorded before Part 4.
    ['type' => 'Assessment', 'items' => [['X1', 'A', '300.00', 'Assessment'], ['X2', 'B', '200.00', 'Assessment'], ['X3', 'T', '1000.00', 'Assessment']]],
    ['type' => 'Enrollment', 'items' => [['ET', 'T', '1000.00', $E], ['EM', 'A', '500.00', $E], ['EL', 'B', '250.00', $E]]],
    ['type' => 'Assessment', 'items' => [['Y1', 'A', '5000.00', 'Assessment'], ['Y2', 'B', '5000.00', 'Assessment']]],
]);
[$s1, $s2, $s3] = $fx['students'];
[$b1, $b2, $b3] = $fx['billings'];
[$c1, $c2] = S02B_CASHIERS;
$svc = new CashierWalkInPaymentService($pdo);
$failed = false;
$record = ['scenarios' => [], 'approved_differences' => [], 'state' => [], 'race' => []];
$keyNames = [];
$key = static function (string $name) use (&$keyNames): string {
    $k = hash('sha256', 'S02B-PARITY|' . $name);
    $keyNames[$k] = $name;
    return $k;
};
$orOffset = static function (?string $receipt) use ($start): ?string {
    if ($receipt === null) return null;
    if (preg_match('/^' . preg_quote(orKitSequenceKey(), '/') . '-(\d{6})$/', $receipt, $m)) return 'OR+' . ((int) $m[1] - $start);
    return 'OTHER:' . $receipt;
};
$paymentLabels = [];
$paymentLabel = static function (?int $paymentId) use (&$paymentLabels): ?string {
    if ($paymentId === null || $paymentId <= 0) return null;
    $paymentLabels[$paymentId] ??= 'P' . (count($paymentLabels) + 1);
    return $paymentLabels[$paymentId];
};
$studentLabel = static fn(int $id): string => ($i = array_search($id, $fx['students'], true)) === false ? "S?$id" : 'S' . ($i + 1);
$billingLabel = static fn(int $id): string => ($i = array_search($id, $fx['billings'], true)) === false ? "B?$id" : 'B' . ($i + 1);

/**
 * The claim fingerprint exactly as c8168cb computed it (float number_format), from the submitted form. The stored
 * fingerprint must equal it byte for byte, so a form submitted just before a deploy still replays afterwards.
 * (Raw hashes differ between runs only because they contain the fixture's auto-increment student and billing ids.)
 */
$c8168cbFingerprint = static function (array $form): string {
    $amount = (float) trim((string) $form['amount_paid']);
    $cashText = trim((string) ($form['cash_received'] ?? ''));
    $cash = $cashText === '' ? $amount : (float) $cashText;
    $cat = $form['category_id'] ?? null;
    $item = $form['item_id'] ?? null;
    return hash('sha256', json_encode([
        'student_id' => (int) $form['student_id'], 'billing_id' => (int) $form['billing_id'],
        'amount_paid' => number_format($amount, 2, '.', ''), 'cash_received' => number_format($cash, 2, '.', ''),
        'payment_context' => $form['payment_context'] ?? 'GENERAL_PRIORITY',
        'category_id' => $cat !== null && is_scalar($cat) && preg_match('/^\d+$/D', (string) $cat) ? (int) $cat : null,
        'item_id' => $item !== null && is_scalar($item) && preg_match('/^\d+$/D', (string) $item) ? (int) $item : null,
        'remarks' => trim((string) ($form['remarks'] ?? '')),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
};
$formsByKey = [];

/** Runs one scenario and records it. $expect: ['ok' => true, 'replay' => bool] or ['message' => exact text]. */
$scenario = function (string $name, array $form, int $cashier, array $expect) use ($pdo, $svc, &$record, &$formsByKey, $orOffset, $paymentLabel, $studentLabel, $billingLabel): void {
    $formsByKey[$cashier . '|' . (string) ($form['idempotency_key'] ?? '')] ??= $form;   // the first form sent with this key
    $seq0 = orKitSequence($pdo) ?? 1;
    $out = [];
    try {
        $r = $svc->post($form, $cashier);
        $amountType = get_debug_type($r['amount']);
        $out = ['ok' => true, 'payment' => $paymentLabel((int) $r['payment_id']), 'receipt' => $orOffset((string) $r['receipt_number']),
            'student' => $studentLabel((int) $r['student_id']), 'billing' => $billingLabel((int) $r['billing_id']),
            // float before S0-2b, DECIMAL string after (approved); compared as normalized text
            'amount' => is_float($r['amount']) ? number_format($r['amount'], 2, '.', '') : (string) $r['amount'],
            'payment_context' => $r['payment_context'], 'replay' => $r['replay']];
        $record['approved_differences'][$name] = ['returned_amount_type' => $amountType];
    } catch (Throwable $e) {
        $safe = PaymentSafeError::forUser($e, 's02b-parity-test');
        $out = ['ok' => false, 'class' => get_class($e), 'message' => $e->getMessage(), 'safe_kind' => $safe['kind'],
            'safe_message' => $safe['kind'] === 'error' ? '(generic message with a reference)' : $safe['message']];
    }
    $out['or_used'] = (orKitSequence($pdo) ?? 1) - $seq0;
    $record['scenarios'][$name] = $out;
    if (isset($expect['message'])) {
        wl(!$out['ok'] && $out['message'] === $expect['message'] && $out['or_used'] === 0,
            "$name: refused with \"{$expect['message']}\" and no OR number used (got " . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');
    } else {
        $replay = (bool) ($expect['replay'] ?? false);
        wl($out['ok'] && $out['replay'] === $replay && $out['or_used'] === ($replay ? 0 : 1),
            "$name: posted" . ($replay ? ' as a replay (no OR number used)' : ' with one OR number') . ' (got ' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');
    }
};

try {
    $f = static fn(int $sid, int $bid, mixed $amount, mixed $cash, string $context = 'GENERAL_PRIORITY', array $extra = [], ?string $k = null): array
        => s02bKitForm($sid, $bid, $amount, $cash, $context, $extra, $k);
    $plainKey = static fn(string $n) => $key($n);
    $mustUse = 'must be a positive amount with up to two decimal places.';

    // ------------------------------------------------ bad input (refused before the transaction; AC-31.13)
    $scenario('b01 cashier 0', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', [], $plainKey('b01')), 0, ['message' => 'Cashier account required.']);
    $scenario('b02 billing missing', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', ['billing_id' => ''], $plainKey('b02')), $c1, ['message' => 'Billing record is required. Refresh and select the student again.']);
    $scenario('b03 student not a number', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', ['student_id' => 'abc'], $plainKey('b03')), $c1, ['message' => 'Student record is required.']);
    $scenario('b04 amount 3 decimals', $f($s2, $b2, '10.001', '20.00', 'GENERAL_PRIORITY', [], $plainKey('b04')), $c1, ['message' => "Amount applied $mustUse"]);
    $scenario('b05 amount exponent', $f($s2, $b2, '1e3', '2000.00', 'GENERAL_PRIORITY', [], $plainKey('b05')), $c1, ['message' => "Amount applied $mustUse"]);
    $scenario('b06 amount negative', $f($s2, $b2, '-5.00', '20.00', 'GENERAL_PRIORITY', [], $plainKey('b06')), $c1, ['message' => "Amount applied $mustUse"]);
    $scenario('b07 amount 9 digits', $f($s2, $b2, '100000000.00', '100000000.00', 'GENERAL_PRIORITY', [], $plainKey('b07')), $c1, ['message' => "Amount applied $mustUse"]);
    $scenario('b08 amount array', $f($s2, $b2, ['10'], '20.00', 'GENERAL_PRIORITY', [], $plainKey('b08')), $c1, ['message' => 'Amount applied must be a valid amount.']);
    $scenario('b09 amount missing', $f($s2, $b2, null, '20.00', 'GENERAL_PRIORITY', ['amount_paid' => null], $plainKey('b09')), $c1, ['message' => 'Amount applied must be a valid amount.']);
    $scenario('b10 cash 3 decimals', $f($s2, $b2, '10.00', '12.345', 'GENERAL_PRIORITY', [], $plainKey('b10')), $c1, ['message' => "Cash received $mustUse"]);
    $scenario('b11 cash array', $f($s2, $b2, '10.00', ['x'], 'GENERAL_PRIORITY', [], $plainKey('b11')), $c1, ['message' => 'Cash received must be a valid amount.']);
    $scenario('b12 remarks array', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', ['remarks' => ['x']], $plainKey('b12')), $c1, ['message' => 'Remarks must be plain text.']);
    $scenario('b13 student 0', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', ['student_id' => '0'], $plainKey('b13')), $c1, ['message' => 'Student record is required.']);
    $scenario('b14 form key expired', $f($s2, $b2, '10.00', '10.00', 'GENERAL_PRIORITY', [], 'abc'), $c1, ['message' => 'This payment form expired. Refresh the page and try again.']);
    $scenario('b15 unknown context', $f($s2, $b2, '10.00', '10.00', 'FEE_GROUP', [], $plainKey('b15')), $c1, ['message' => 'Select a valid payment context.']);

    // ------------------------------------------------ refused after the OR lock: no number used (AC-31.05)
    $scenario('v01 amount 0', $f($s2, $b2, '0', '0', 'GENERAL_PRIORITY', [], $plainKey('v01')), $c1, ['message' => 'Invalid Payment Amount: Must be greater than zero.']);
    $scenario('v02 amount 0.00', $f($s2, $b2, '0.00', '', 'GENERAL_PRIORITY', [], $plainKey('v02')), $c1, ['message' => 'Invalid Payment Amount: Must be greater than zero.']);
    $scenario('v03 unknown billing', $f($s2, 2147483000, '10.00', '10.00', 'GENERAL_PRIORITY', [], $plainKey('v03')), $c1, ['message' => 'Billing record not found.']);
    $scenario('v04 above the outstanding balance', $f($s2, $b2, '99999.00', '99999.00', 'GENERAL_PRIORITY', [], $plainKey('v04')), $c1, ['message' => 'Invalid Payment Amount: Amount cannot exceed the outstanding balance.']);
    $scenario('v05 cash below amount', $f($s2, $b2, '100.00', '50.00', 'GENERAL_PRIORITY', [], $plainKey('v05')), $c1, ['message' => 'Cash received (₱50.00) cannot be less than the amount applied to balance (₱100.00).']);
    $scenario('v06 cash below amount, thousands', $f($s1, $b1, '1500.00', '1000.00', 'GENERAL_PRIORITY', [], $plainKey('v06')), $c1, ['message' => 'Cash received (₱1,000.00) cannot be less than the amount applied to balance (₱1,500.00).']);
    $scenario('v07 cash 0', $f($s2, $b2, '10.00', '0', 'GENERAL_PRIORITY', [], $plainKey('v07')), $c1, ['message' => 'Cash received (₱0.00) cannot be less than the amount applied to balance (₱10.00).']);
    $scenario('v08 enrollment mode on an assessment billing', $f($s2, $b2, '10.00', '10.00', 'ENROLLMENT_PRIORITY', [], $plainKey('v08')), $c1, ['message' => 'Invalid Context: Cannot apply Enrollment Priority Mode to a non-enrollment billing.']);
    $scenario('v09 category missing', $f($s2, $b2, '10.00', '10.00', 'CATEGORY_PRIORITY', [], $plainKey('v09')), $c1, ['message' => 'Invalid Context: Category must be provided for CATEGORY_PRIORITY context.']);
    $scenario('v10 category with no balance', $f($s2, $b2, '10.00', '10.00', 'CATEGORY_PRIORITY', ['category_id' => '2147483000'], $plainKey('v10')), $c1, ['message' => 'Invalid Context: The selected category has no outstanding balance.']);
    $scenario('v11 above the category balance', $f($s2, $b2, '900.00', '900.00', 'CATEGORY_PRIORITY', ['category_id' => (string) $fx['categories']['B']], $plainKey('v11')), $c1, ['message' => "Invalid Payment Amount: Amount (₱900.00) exceeds the selected category's outstanding balance (₱800.00)."]);
    $scenario('v12 item missing', $f($s2, $b2, '10.00', '10.00', 'SPECIFIC_ITEM', [], $plainKey('v12')), $c1, ['message' => 'Invalid Context: Specific item must be provided for SPECIFIC_ITEM context.']);
    $scenario('v13 item 0', $f($s2, $b2, '10.00', '10.00', 'SPECIFIC_ITEM', ['item_id' => '0'], $plainKey('v13')), $c1, ['message' => 'Invalid Context: Specific item must be provided for SPECIFIC_ITEM context.']);
    $scenario('v14 item of another billing', $f($s2, $b2, '10.00', '10.00', 'SPECIFIC_ITEM', ['item_id' => (string) $fx['items']['T']], $plainKey('v14')), $c1, ['message' => 'Invalid Context: The selected item is either not payable or does not exist.']);
    $scenario('v15 above the item balance', $f($s2, $b2, '2500.00', '2500.00', 'SPECIFIC_ITEM', ['item_id' => (string) $fx['items']['A2']], $plainKey('v15')), $c1, ['message' => "Invalid Payment Amount: Amount (₱2,500.00) exceeds the item's outstanding balance (₱2,000.00)."]);
    $scenario('v16 above the balance, large amount', $f($s1, $b1, '12345.67', '20000', 'GENERAL_PRIORITY', [], $plainKey('v16')), $c1, ['message' => 'Invalid Payment Amount: Amount cannot exceed the outstanding balance.']);

    // ------------------------------------------------ postings, scope limits, replays
    $scenario('p01 enrollment priority with change', $f($s1, $b1, '1200.00', '1500.00', 'ENROLLMENT_PRIORITY', ['remarks' => 'S02B-TEST p01'], $plainKey('p01')), $c1, ['ok' => true]);
    $scenario('o01 enrollment above the enrollment scope', $f($s1, $b1, '400.00', '400.00', 'ENROLLMENT_PRIORITY', [], $plainKey('o01')), $c1, ['message' => 'Verified payment exceeds the payable balance in the selected scope.']);
    $scenario('p02 general priority with change', $f($s1, $b1, '1625.00', '2000.00', 'GENERAL_PRIORITY', ['category_id' => (string) $fx['categories']['A']], $plainKey('p02')), $c1, ['ok' => true]);
    $scenario('o02 enrollment with nothing left', $f($s1, $b1, '50.00', '50.00', 'ENROLLMENT_PRIORITY', [], $plainKey('o02')), $c1, ['message' => 'No eligible billing items found for allocation.']);
    $scenario('p03 category, cash left empty', $f($s2, $b2, '500.5', '', 'CATEGORY_PRIORITY', ['category_id' => (string) $fx['categories']['A']], $plainKey('p03')), $c1, ['ok' => true]);
    $scenario('p04 specific item, leading zero', $f($s2, $b2, '0300.00', '300', 'SPECIFIC_ITEM', ['item_id' => (string) $fx['items']['B2']], $plainKey('p04')), $c1, ['ok' => true]);
    $scenario('p05 general, float and int input, unicode remarks', $f($s2, $b2, 10.5, 20, 'GENERAL_PRIORITY', ['remarks' => "  Bayad ni Juan — ₱ ñ  "], $plainKey('p05')), $c1, ['ok' => true]);
    $p01 = $f($s1, $b1, '1200.00', '1500.00', 'ENROLLMENT_PRIORITY', ['remarks' => 'S02B-TEST p01'], $plainKey('p01'));
    $scenario('r01 replay of the same form', $p01, $c1, ['ok' => true, 'replay' => true]);
    $scenario('r02 same form key, other amount', array_replace($p01, ['amount_paid' => '1100.00', 'cash_received' => '1500.00']), $c1, ['message' => 'This payment form was already used for different payment details. Refresh and review the student and amount.']);
    $scenario('r03 same form key, other student', array_replace($p01, ['student_id' => (string) $s2, 'billing_id' => (string) $b2]), $c1, ['message' => 'This payment form was already used for different payment details. Refresh and review the student and amount.']);
    $scenario('r04 same form key, other remarks', array_replace($p01, ['remarks' => 'other']), $c1, ['message' => 'This payment form was already used for different payment details. Refresh and review the student and amount.']);
    $scenario('r05 same form key, other cashier', $p01, $c2, ['message' => 'No eligible billing items found for allocation.']);
    $scenario('p06 next posting after failures', $f($s1, $b1, '100.00', '100.00', 'SPECIFIC_ITEM', ['item_id' => (string) $fx['items']['T']], $plainKey('p06')), $c1, ['ok' => true]);
    $scenario('p07 general pays the billing in full', $f($s2, $b2, '1989.00', '2000.00', 'GENERAL_PRIORITY', [], $plainKey('p07')), $c1, ['ok' => true]);
    $scenario('v17 a fully paid billing', $f($s2, $b2, '1.00', '1.00', 'GENERAL_PRIORITY', [], $plainKey('v17')), $c1, ['message' => 'Invalid Payment Amount: Amount cannot exceed the outstanding balance.']);

    // ------------------------------------------------ the state the scenarios left behind
    $in = implode(',', array_map('intval', $fx['students']));
    $payments = [];
    foreach ($pdo->query("SELECT *, payment_date = CURDATE() AS paid_today FROM payments WHERE student_id IN ($in) ORDER BY payment_id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $label = $paymentLabel((int) $row['payment_id']);
        $row['student_id'] = $studentLabel((int) $row['student_id']);
        $row['billing_id'] = $billingLabel((int) $row['billing_id']);
        $row['reference_number'] = $orOffset($row['reference_number']);
        $row['receipt_number'] = $orOffset($row['receipt_number']);
        $row['payment_date'] = (int) $row['paid_today'] === 1 ? 'today' : $row['payment_date'];
        $row['verified_at'] = $row['verified_at'] !== null;
        unset($row['payment_id'], $row['created_at'], $row['paid_today']);
        $payments[$label] = $row;
    }
    $allocations = [];
    foreach ($pdo->query("SELECT pa.payment_id, pa.billing_item_id, pa.allocated_amount FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id
        WHERE p.student_id IN ($in) ORDER BY pa.allocation_id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $allocations[] = [$paymentLabel((int) $row['payment_id']), $fx['labels'][(int) $row['billing_item_id']] ?? '?', (string) $row['allocated_amount']];
    }
    $billing = [];
    foreach ($fx['billings'] as $bid) {
        $b = $pdo->query("SELECT total_amount, remaining_balance, billing_status FROM billing WHERE billing_id = $bid")->fetch(PDO::FETCH_ASSOC);
        foreach ($pdo->query("SELECT billing_item_id, amount, paid_amount, remaining_amount, status FROM billing_items WHERE billing_id = $bid ORDER BY billing_item_id")->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $b['items'][$fx['labels'][(int) $it['billing_item_id']]] = [$it['amount'], $it['paid_amount'], $it['remaining_amount'], $it['status']];
        }
        $billing[$billingLabel($bid)] = $b;
    }
    $claims = [];
    foreach ($pdo->query('SELECT cashier_user_id, idempotency_key, request_fingerprint, payment_id FROM cashier_payment_idempotency
        WHERE cashier_user_id IN (' . implode(',', S02B_CASHIERS) . ') ORDER BY cashier_payment_idempotency_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sent = $formsByKey[$row['cashier_user_id'] . '|' . $row['idempotency_key']] ?? null;
        $claims[] = [(int) $row['cashier_user_id'], $keyNames[$row['idempotency_key']] ?? '?',
            'fingerprint_equals_c8168cb_formula' => $sent !== null && hash_equals($c8168cbFingerprint($sent), (string) $row['request_fingerprint']),
            $paymentLabel($row['payment_id'] === null ? null : (int) $row['payment_id'])];
    }
    $record['state'] = ['payments' => $payments, 'allocations' => $allocations, 'billing' => $billing, 'claims' => $claims,
        'or_sequence_used' => (orKitSequence($pdo) ?? 1) - $start];
    // S0-2b2a: the stored selection of each posting, kept apart from 'state' (allowed difference (1) against 6fe5506).
    $selections = [];
    $categoryCode = array_flip($fx['categories']);
    foreach ($pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in) ORDER BY payment_id")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $sel = ledgerSelectionRead($pdo, (int) $pid);
        if ($sel === null) continue;
        $selections[$paymentLabel((int) $pid)] = [$sel['source'], $sel['type'], $sel['category_id'] === null ? null : ($categoryCode[$sel['category_id']] ?? '?'),
            array_map(static fn(int $i): string => $fx['labels'][$i] ?? '?', $sel['items'])];
    }
    $record['selections'] = $selections;
    if (!$legacyOnly) {
        wl($selections === ['P1' => ['CASHIER', 'ENROLLMENT_PRIORITY', null, []], 'P2' => ['CASHIER', 'ALL_OUTSTANDING', null, []],
            'P3' => ['CASHIER', 'LEGACY_CATEGORY', 'A', []], 'P4' => ['CASHIER', 'SPECIFIC_ITEMS', null, ['B2']], 'P5' => ['CASHIER', 'ALL_OUTSTANDING', null, []],
            'P6' => ['CASHIER', 'SPECIFIC_ITEMS', null, ['T']], 'P7' => ['CASHIER', 'ALL_OUTSTANDING', null, []]],
            'AC-30.01 S0-2b2a: each of the 7 postings stored its selection (general -> ALL_OUTSTANDING, category -> LEGACY_CATEGORY, item -> SPECIFIC_ITEMS); got ' . json_encode($selections));
    }

    // Expected state (standing checks; the comparison with the old code is the parity proof).
    wl(count($payments) === 7 && $record['state']['or_sequence_used'] === 7, 'seven postings used exactly seven OR numbers (failures used none)');
    wl(array_column(array_values($payments), 'receipt_number') === ['OR+0', 'OR+1', 'OR+2', 'OR+3', 'OR+4', 'OR+5', 'OR+6'], 'AC-31.05 receipt numbers are consecutive, no gap after the refused postings');
    wl($allocations === [['P1', 'M', '1000.00'], ['P1', 'L', '200.00'], ['P2', 'L', '300.00'], ['P2', 'T', '1325.00'], ['P3', 'A2', '500.50'], ['P4', 'B2', '300.00'],
        ['P5', 'A2', '10.50'], ['P6', 'T', '100.00'], ['P7', 'A2', '1489.00'], ['P7', 'B2', '500.00']], 'allocations per payment as before (enrollment skips tuition; general reaches it)');
    wl([$payments['P1']['cash_received'], $payments['P1']['change_amount'], $payments['P2']['change_amount'], $payments['P3']['cash_received'], $payments['P3']['change_amount'],
        $payments['P4']['amount'], $payments['P5']['amount'], $payments['P5']['change_amount'], $payments['P7']['change_amount']]
        === ['1500.00', '300.00', '375.00', '500.50', '0.00', '300.00', '10.50', '9.50', '11.00'], 'cash received and change as before (AC-31.06)');
    wl($payments['P5']['remarks'] === 'Bayad ni Juan — ₱ ñ' && $payments['P1']['remarks'] === 'S02B-TEST p01', 'remarks stored trimmed, unicode kept');
    wl(count(array_filter($payments, static fn(array $p): bool => $p['transaction_type'] === 'Walk-in' && $p['payment_method'] === 'Walk-in' && $p['payment_channel'] === 'Cash'
        && $p['payment_status'] === 'Verified' && $p['payment_date'] === 'today' && $p['verified_at'] === true && $p['allocation_context'] === 'ENROLLMENT_PRIORITY'
        && $p['reference_number'] === $p['receipt_number'] && $p['gateway_environment'] === null)) === 7,
        'every row: Walk-in, Cash, Verified today, reference = receipt; allocation_context keeps the column default (S2B-3)');
    wl($billing['B1']['remaining_balance'] === '3575.00' && $billing['B1']['billing_status'] === 'Partial' && $billing['B2']['remaining_balance'] === '0.00' && $billing['B2']['billing_status'] === 'Paid',
        'billing balances follow the allocations');
    wl(count($claims) === 7 && count(array_filter($claims, static fn(array $c): bool => $c[2] !== null)) === 7, 'one completed claim per posting; refused submissions left no claim');
    wl(count(array_filter($claims, static fn(array $c): bool => $c['fingerprint_equals_c8168cb_formula'] === true)) === 7,
        'every stored claim fingerprint is byte-identical to the c8168cb formula (number_format of the float) for the same form');
    wl($record['scenarios']['r01 replay of the same form']['receipt'] === $record['scenarios']['p01 enrollment priority with change']['receipt']
        && $record['scenarios']['r01 replay of the same form']['payment'] === 'P1', 'AC-31.03 the second submission of a form shows the first receipt');
    // The fingerprint text is byte-identical to the old float formula for the same input (forms sent before deploy replay).
    $same = true;
    foreach (['0.1', '0.10', '1', '10.5', '0100.5', '1625', '1625.00', '99999999.99', '12345678.9', '0.01', '00000001.01', '5000000.05'] as $raw) {
        $cents = ((int) explode('.', $raw . '.')[0]) * 100 + (int) str_pad(explode('.', $raw . '.')[1], 2, '0');
        $same = $same && number_format((float) $raw, 2, '.', '') === LedgerMoney::fromCentavos($cents);
    }
    wl($same, 'fingerprint amount text: centavos give the same bytes as number_format((float) x, 2) did');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
}

// ---------------------------------------------------------------- Part 2: the same form twice at the same moment
$race = ['rounds' => 0, 'one_post_one_replay' => 0, 'bad' => 0];
if (!$failed) {
    try {
        $worker = __DIR__ . '/helpers/cashier-ledger-race-worker.php';
        $seqRace = orKitSequence($pdo) ?? 1;
        $receipts = [];
        for ($i = 1; $i <= $rounds; $i++) {
            $formKey = bin2hex(random_bytes(32));
            $at = microtime(true) + 0.6;
            $procs = $pipes = $out = [];
            foreach ([0, 1] as $w) {
                $procs[$w] = proc_open([PHP_BINARY, $worker, (string) $at, (string) $c1, (string) $s3, (string) $b3, '10.00', $formKey],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], null, null, ['bypass_shell' => true]);
            }
            foreach ([0, 1] as $w) {
                $raw = trim((string) stream_get_contents($pipes[$w][1]));
                $err = trim((string) stream_get_contents($pipes[$w][2]));
                proc_close($procs[$w]);
                $out[$w] = json_decode($raw, true) ?: ['status' => 0, 'raw' => $raw . ' ' . $err];
            }
            $race['rounds']++;
            $ok = ($out[0]['status'] ?? 0) === 200 && ($out[1]['status'] ?? 0) === 200;
            $posted = $ok ? (int) !$out[0]['replay'] + (int) !$out[1]['replay'] : -1;
            $sameReceipt = $ok && $out[0]['receipt'] === $out[1]['receipt'] && $out[0]['payment_id'] === $out[1]['payment_id'];
            $rows = $ok ? (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE receipt_number = ' . $pdo->quote((string) $out[0]['receipt']))->fetchColumn() : 0;
            $allocated = $ok ? (string) $pdo->query('SELECT COALESCE(SUM(allocated_amount), 0) FROM payment_allocations WHERE payment_id = ' . (int) $out[0]['payment_id'])->fetchColumn() : '';
            if ($posted === 1 && $sameReceipt && $rows === 1 && $allocated === '10.00') {
                $race['one_post_one_replay']++;
                $receipts[] = (string) $out[0]['receipt'];
            } else {
                $race['bad']++;
                echo "  round $i: " . json_encode($out) . " rows=$rows allocated=$allocated\n";
            }
        }
        $expected = array_map(static fn(int $k): string => sprintf('%s-%06d', orKitSequenceKey(), $seqRace + $k), range(0, $rounds - 1));
        $paid = (string) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE student_id = $s3")->fetchColumn();
        $allocatedAll = (string) $pdo->query("SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id = $s3")->fetchColumn();
        $race['receipts_gapless'] = $receipts === $expected && (orKitSequence($pdo) ?? 1) === $seqRace + $rounds;
        $race['money'] = ['paid' => $paid, 'allocated' => $allocatedAll];
        wl($race['bad'] === 0 && $race['one_post_one_replay'] === $rounds,
            "AC-30.03 / AC-31.03 the same form twice at the same moment: exactly one payment and one receipt, the other a replay of it ($rounds rounds)");
        wl($race['receipts_gapless'] && bccomp($paid, sprintf('%d.00', 10 * $rounds), 2) === 0 && bccomp($allocatedAll, $paid, 2) === 0,
            'race: one OR number per round, gapless; allocated once (paid = allocated)');
        $record['race'] = ['rounds' => $rounds, 'one_post_one_replay' => $race['one_post_one_replay'], 'bad' => $race['bad']];
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
        $failed = true;
    }
}

// ---------------------------------------------------------------- Part 3: float-sensitive amounts (S0-2b follow-up)
// Forms whose amounts are awkward in binary floating point (0.29, 0.57, 4.35, 0.1 + 0.2, 1.15 * 3, ...) are posted
// through the real service. For each accepted form the stored claim fingerprint must be byte-identical to the
// c8168cb formula, and the stored amount, cash and change must be the exact decimals. Forms with more than two
// decimals (1.005, 1/3, 2.675) must be refused before any claim or OR number, as at c8168cb.
// Kept out of the parity record on purpose, so the recorded 46-scenario comparison is unchanged.
$part3 = ['accepted' => 0, 'fingerprint_same' => 0, 'refused' => 0];
if (!$failed) {
    try {
        $claimOf = $pdo->prepare('SELECT request_fingerprint, payment_id FROM cashier_payment_idempotency WHERE cashier_user_id = ? AND idempotency_key = ?');
        $paymentOf = $pdo->prepare('SELECT amount, cash_received, change_amount FROM payments WHERE payment_id = ?');
        $accepted = [
            ['f01 0.29 with 1.15 cash', '0.29', '1.15', ['0.29', '1.15', '0.86']],
            ['f02 float 0.1 + 0.2 with float 0.1 + 0.2 + 0.4 cash', 0.1 + 0.2, 0.1 + 0.2 + 0.4, ['0.30', '0.70', '0.40']],
            ['f03 4.35 exact cash', '4.35', '4.35', ['4.35', '4.35', '0.00']],
            ['f04 0.57 with 1.13 cash', '0.57', '1.13', ['0.57', '1.13', '0.56']],
            ['f05 one decimal 8.2 with 16.1 cash', '8.2', '16.1', ['8.20', '16.10', '7.90']],
            ['f06 float 1.15 * 3 with 3.45 cash', 1.15 * 3, '3.45', ['3.45', '3.45', '0.00']],
            ['f07 1234.56 with 2000.10 cash', '1234.56', '2000.10', ['1234.56', '2000.10', '765.54']],
        ];
        foreach ($accepted as [$name, $amount, $cash, $stored]) {
            $form = s02bKitForm($s3, $b3, $amount, $cash, 'GENERAL_PRIORITY', [], $key('P3|' . $name));
            $seq0 = orKitSequence($pdo) ?? 1;
            $r = $svc->post($form, $c1);
            $claimOf->execute([$c1, $form['idempotency_key']]);
            $claim = $claimOf->fetch(PDO::FETCH_ASSOC) ?: [];
            $paymentOf->execute([(int) $r['payment_id']]);
            $row = array_values($paymentOf->fetch(PDO::FETCH_ASSOC) ?: []);
            $same = hash_equals($c8168cbFingerprint($form), (string) ($claim['request_fingerprint'] ?? ''));
            $part3['accepted']++;
            $part3['fingerprint_same'] += (int) $same;
            echo "  part 3 $name: fingerprint " . ($same ? 'same as c8168cb' : 'DIFFERENT') . '; stored ' . json_encode($row) . "\n";
            wl($same && $r['replay'] === false && (int) ($claim['payment_id'] ?? 0) === (int) $r['payment_id']
                && $row === $stored && (orKitSequence($pdo) ?? 1) - $seq0 === 1,
                "part 3 $name: posted with one OR number; stored fingerprint = c8168cb formula; amount/cash/change stored as " . json_encode($stored));
        }
        $mustUse = 'must be a positive amount with up to two decimal places.';
        $refused = [
            ['x01 string 1.005', '1.005', '2.00', "Amount applied $mustUse"],
            ['x02 float 1.005', 1.005, '2.00', "Amount applied $mustUse"],
            ['x03 float 1/3', 1 / 3, '2.00', "Amount applied $mustUse"],
            ['x04 cash 2.675', '1.00', '2.675', "Cash received $mustUse"],
            ['x05 float 0.1 + 0.2 with cash 0.305', 0.1 + 0.2, '0.305', "Cash received $mustUse"],
        ];
        foreach ($refused as [$name, $amount, $cash, $message]) {
            $form = s02bKitForm($s3, $b3, $amount, $cash, 'GENERAL_PRIORITY', [], $key('P3|' . $name));
            $seq0 = orKitSequence($pdo) ?? 1;
            $got = null;
            try {
                $svc->post($form, $c1);
            } catch (Throwable $e) {
                $got = $e->getMessage();
            }
            $claimOf->execute([$c1, $form['idempotency_key']]);
            $part3['refused'] += (int) ($got === $message);
            wl($got === $message && $claimOf->fetch() === false && (orKitSequence($pdo) ?? 1) === $seq0,
                "part 3 $name: refused with \"$message\", no claim, no OR number (got " . json_encode($got) . ')');
        }
    } catch (Throwable $e) {
        echo 'PART 3 ERROR: ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
        $failed = true;
    }
}

// ---------------------------------------------------------------- Part 4: several items and the enrollment minimum (S0-2b2a)
// Through the real service, on billings B4-B6 that the 46 scenarios never touch. Not part of the parity record.
$part4 = ['input_refused' => 0, 'race_rounds' => 0, 'race_ok' => 0, 'race_bad' => 0];
if (!$failed && !$legacyOnly) {
    try {
        [, , , $s4, $s5, $s6] = $fx['students'];
        [, , , $b4, $b5, $b6] = $fx['billings'];
        $itemId = static fn(string $label): int => $fx['items'][$label];
        $claimCount = $pdo->prepare('SELECT COUNT(*) FROM cashier_payment_idempotency WHERE cashier_user_id = ? AND idempotency_key = ?');
        /** $claims = the claim rows the key must have afterwards (0 for a new key; 1 when the key's first form already posted). */
        $refusedWith = static function (array $form, string $message, string $what, int $claims = 0) use ($pdo, $svc, $c1, $claimCount): string {
            $seq0 = orKitSequence($pdo) ?? 1;
            $got = null;
            try {
                $svc->post($form, $c1);
            } catch (Throwable $e) {
                $got = $e->getMessage();
            }
            $claimCount->execute([$c1, $form['idempotency_key']]);
            wl($got === $message && (int) $claimCount->fetchColumn() === $claims && (orKitSequence($pdo) ?? 1) === $seq0,
                "$what: refused with \"$message\", no new claim, no OR number (got " . json_encode($got, JSON_UNESCAPED_UNICODE) . ')');
            return (string) $got;
        };
        /** The S0-2b2a fingerprint of a form with item_ids: the c8168cb fields unchanged, plus 'item_ids' (integers, in the order sent). */
        $itemIdsFingerprint = static function (array $form): string {
            $amount = (float) trim((string) $form['amount_paid']);
            $cashText = trim((string) ($form['cash_received'] ?? ''));
            $cash = $cashText === '' ? $amount : (float) $cashText;
            return hash('sha256', json_encode([
                'student_id' => (int) $form['student_id'], 'billing_id' => (int) $form['billing_id'],
                'amount_paid' => number_format($amount, 2, '.', ''), 'cash_received' => number_format($cash, 2, '.', ''),
                'payment_context' => $form['payment_context'], 'category_id' => null, 'item_id' => null,
                'remarks' => trim((string) ($form['remarks'] ?? '')),
                'item_ids' => array_map('intval', $form['item_ids']),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        };

        // a. item_ids input checks (AC-31.13): refused before the transaction.
        $list = static fn(array $ids): array => array_map('strval', $ids);
        $badInput = [
            'item_id and item_ids together' => ['SPECIFIC_ITEM', ['item_id' => (string) $itemId('X1'), 'item_ids' => $list([$itemId('X2')])], 'Invalid Context: Send either one item or a list of items, not both.'],
            'item_ids with GENERAL_PRIORITY' => ['GENERAL_PRIORITY', ['item_ids' => $list([$itemId('X1')])], 'Invalid Context: A list of items is only allowed for SPECIFIC_ITEM context.'],
            'an empty item_ids list' => ['SPECIFIC_ITEM', ['item_ids' => []], 'Invalid Context: Select at least one item.'],
            'item_ids that is not a list' => ['SPECIFIC_ITEM', ['item_ids' => ['a' => (string) $itemId('X1')]], 'Invalid Context: Select at least one item.'],
            'item_ids as one value' => ['SPECIFIC_ITEM', ['item_ids' => (string) $itemId('X1')], 'Invalid Context: Select at least one item.'],
            'a decimal item id' => ['SPECIFIC_ITEM', ['item_ids' => ['1.5']], 'Invalid Context: Each selected item must be a valid item.'],
            'item id 0' => ['SPECIFIC_ITEM', ['item_ids' => ['0']], 'Invalid Context: Each selected item must be a valid item.'],
            'a negative item id' => ['SPECIFIC_ITEM', ['item_ids' => ['-3']], 'Invalid Context: Each selected item must be a valid item.'],
            'an array inside item_ids' => ['SPECIFIC_ITEM', ['item_ids' => [[1]]], 'Invalid Context: Each selected item must be a valid item.'],
            'the same item twice' => ['SPECIFIC_ITEM', ['item_ids' => $list([$itemId('X1'), $itemId('X1')])], 'Invalid Context: An item is selected more than once.'],
            '51 items' => ['SPECIFIC_ITEM', ['item_ids' => $list(range(1, 51))], 'Invalid Context: Select at most 50 items.'],
        ];
        foreach ($badInput as $what => [$context, $extra, $message]) {
            $refusedWith(s02bKitForm($s4, $b4, '100.00', '100.00', $context, $extra, $key('P4|' . $what)), $message, "part 4 AC-31.13 $what");
            $part4['input_refused']++;
        }

        // b. several items through the service: priority order, last partly paid, the fingerprint, the same form twice.
        $formX = s02bKitForm($s4, $b4, '400.00', '500.00', 'SPECIFIC_ITEM', ['item_ids' => $list([$itemId('X2'), $itemId('X1')])], $key('P4|several'));
        $seq0 = orKitSequence($pdo) ?? 1;
        $rx = $svc->post($formX, $c1);
        $claimRow = $pdo->prepare('SELECT request_fingerprint, payment_id FROM cashier_payment_idempotency WHERE cashier_user_id = ? AND idempotency_key = ?');
        $claimRow->execute([$c1, $formX['idempotency_key']]);
        $claimX = $claimRow->fetch(PDO::FETCH_ASSOC) ?: [];
        $allocX = $pdo->query('SELECT billing_item_id, allocated_amount FROM payment_allocations WHERE payment_id = ' . (int) $rx['payment_id'] . ' ORDER BY allocation_id')->fetchAll(PDO::FETCH_ASSOC);
        wl(!$rx['replay'] && $rx['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $seq0) && (orKitSequence($pdo) ?? 1) === $seq0 + 1
            && array_map(static fn(array $a): array => [$fx['labels'][(int) $a['billing_item_id']], (string) $a['allocated_amount']], $allocX) === [['X1', '300.00'], ['X2', '100.00']],
            'part 4 AC-30.05 several items through the service: one OR number, priority order (until FS-T14), the last item partly paid');
        wl(ledgerSelectionRead($pdo, (int) $rx['payment_id']) === ['source' => 'CASHIER', 'type' => 'SPECIFIC_ITEMS', 'category_id' => null, 'fee_catalog_group_id' => null,
            'items' => [$itemId('X2'), $itemId('X1')]], 'part 4 the stored selection keeps the items in the order sent');
        wl(hash_equals($itemIdsFingerprint($formX), (string) ($claimX['request_fingerprint'] ?? '')) && !hash_equals($c8168cbFingerprint($formX), (string) ($claimX['request_fingerprint'] ?? '')),
            'part 4 the fingerprint with item_ids = the c8168cb fields plus one canonical item_ids field');
        $seq1 = orKitSequence($pdo) ?? 1;
        $rx2 = $svc->post($formX, $c1);
        wl($rx2['replay'] && $rx2['receipt_number'] === $rx['receipt_number'] && $rx2['payment_id'] === $rx['payment_id'] && (orKitSequence($pdo) ?? 1) === $seq1,
            'part 4 AC-31.03 the same form with item_ids twice: the first receipt, no new OR number');
        $refusedWith(array_replace($formX, ['item_ids' => $list([$itemId('X1'), $itemId('X2')])]),
            'This payment form was already used for different payment details. Refresh and review the student and amount.', 'part 4 same form key, the items in another order', 1);
        $refusedWith(s02bKitForm($s4, $b4, '10.00', '10.00', 'SPECIFIC_ITEM', ['item_ids' => $list([$itemId('X3'), $itemId('M')])], $key('P4|other billing')),
            'One or more selected billing items are not payable for this billing.', 'part 4 AC-30.05 an item of another billing (the whole posting is refused)');
        $refusedWith(s02bKitForm($s4, $b4, '10.00', '10.00', 'SPECIFIC_ITEM', ['item_ids' => $list([$itemId('X3'), $itemId('X1')])], $key('P4|paid item')),
            'One or more selected billing items are not payable for this billing.', 'part 4 AC-30.05 a paid item (the whole posting is refused)');
        $refusedWith(s02bKitForm($s4, $b4, '1100.01', '1100.01', 'SPECIFIC_ITEM', ['item_ids' => $list([$itemId('X3'), $itemId('X2')])], $key('P4|above outstanding')),
            'Invalid Payment Amount: Amount cannot exceed the outstanding balance.', 'part 4 several items above the billing outstanding');

        // c. the enrollment minimum through the service (AC-30.09, AC-31.07, AC-31.05). Scope of B5: 500.00 + 250.00.
        $minimumMessage = 'Enrollment payment must be exactly the remaining enrollment balance of ₱750.00.';
        $formE = s02bKitForm($s5, $b5, '500.00', '500.00', 'ENROLLMENT_PRIORITY', [], $key('P4|enrollment 500'));
        $seqE = orKitSequence($pdo) ?? 1;
        $gotE = $refusedWith($formE, $minimumMessage, 'part 4 AC-31.07 enrollment 500.00 on a 750.00 enrollment scope');
        try {
            $svc->post(s02bKitForm($s5, $b5, '500.00', '500.00', 'ENROLLMENT_PRIORITY', [], $key('P4|enrollment 500 again')), $c1);
        } catch (Throwable $e) {
            $safeE = PaymentSafeError::forUser($e, 's02b2a-parity-test');
        }
        wl(isset($safeE) && $safeE['kind'] === 'validation' && $safeE['message'] === $minimumMessage, 'part 4 AC-31.07 the Cashier sees the minimum as a validation pop-up with the exact amount');
        $re = $svc->post(s02bKitForm($s5, $b5, '750.00', '800.00', 'ENROLLMENT_PRIORITY', [], $key('P4|enrollment 750')), $c1);
        wl($gotE === $minimumMessage && $re['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $seqE) && (orKitSequence($pdo) ?? 1) === $seqE + 1
            && (string) $pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id = ' . $itemId('ET'))->fetchColumn() === '1000.00',
            'part 4 AC-31.05 the refusal used no OR number; the 750.00 posting got the very next one; AC-30.10 tuition untouched');

        // d. the same form with item_ids at the same moment, $rounds rounds (AC-30.03, AC-31.03).
        $worker = __DIR__ . '/helpers/cashier-ledger-race-worker.php';
        $seqRace4 = orKitSequence($pdo) ?? 1;
        $raceReceipts = [];
        for ($i = 1; $i <= $rounds; $i++) {
            $formKey = bin2hex(random_bytes(32));
            $at = microtime(true) + 0.6;
            $procs = $pipes = $out = [];
            foreach ([0, 1] as $w) {
                $procs[$w] = proc_open([PHP_BINARY, $worker, (string) $at, (string) $c1, (string) $s6, (string) $b6, '10.00', $formKey, $itemId('Y2') . ',' . $itemId('Y1')],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], null, null, ['bypass_shell' => true]);
            }
            foreach ([0, 1] as $w) {
                $raw = trim((string) stream_get_contents($pipes[$w][1]));
                $err = trim((string) stream_get_contents($pipes[$w][2]));
                proc_close($procs[$w]);
                $out[$w] = json_decode($raw, true) ?: ['status' => 0, 'raw' => $raw . ' ' . $err];
            }
            $part4['race_rounds']++;
            $ok = ($out[0]['status'] ?? 0) === 200 && ($out[1]['status'] ?? 0) === 200;
            $posted = $ok ? (int) !$out[0]['replay'] + (int) !$out[1]['replay'] : -1;
            $same = $ok && $out[0]['receipt'] === $out[1]['receipt'] && $out[0]['payment_id'] === $out[1]['payment_id'];
            $sel = $ok ? ledgerSelectionRead($pdo, (int) $out[0]['payment_id']) : null;
            $allocated = $ok ? (string) $pdo->query('SELECT COALESCE(SUM(allocated_amount), 0) FROM payment_allocations WHERE payment_id = ' . (int) $out[0]['payment_id'])->fetchColumn() : '';
            if ($posted === 1 && $same && $allocated === '10.00' && $sel !== null && $sel['items'] === [$itemId('Y2'), $itemId('Y1')]) {
                $part4['race_ok']++;
                $raceReceipts[] = (string) $out[0]['receipt'];
            } else {
                $part4['race_bad']++;
                echo "  part 4 race round $i: " . json_encode($out) . " allocated=$allocated\n";
            }
        }
        $expectedReceipts = array_map(static fn(int $k): string => sprintf('%s-%06d', orKitSequenceKey(), $seqRace4 + $k), range(0, $rounds - 1));
        wl($part4['race_bad'] === 0 && $part4['race_ok'] === $rounds && $raceReceipts === $expectedReceipts,
            "part 4 AC-30.03 / AC-31.03 the same item_ids form twice at the same moment: one payment, one receipt, one stored selection per round, gapless ($rounds rounds)");
    } catch (Throwable $e) {
        echo 'PART 4 ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
        $failed = true;
    }
}

try {
    s02bKitCleanup(academicTestPdo(), $fx, $sequenceBefore);
} catch (Throwable $e) {
    echo 'CLEAN-UP ERROR: ' . $e->getMessage() . "\n";
    $failed = true;
}

// ---------------------------------------------------------------- record / compare (the parity proof)
if (isset($opts['record'])) {
    file_put_contents((string) $opts['record'], json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    echo 'RECORD written: ' . $opts['record'] . "\n";
}
if (isset($opts['compare'])) {
    $old = json_decode((string) file_get_contents((string) $opts['compare']), true);
    $diffs = 0;
    // S0-2b2a: only two kinds of difference are allowed, and each one is listed: (1) a new selection row; (2) an
    // enrollment-priority scenario that the old code accepted and the new code refuses with the enrollment minimum.
    $allowed = ['(1) stored selection' => 0, '(2) enrollment minimum' => 0];
    $refusedByMinimum = static fn(?array $s): bool => is_array($s) && ($s['ok'] ?? true) === false && str_starts_with((string) ($s['message'] ?? ''), 'Enrollment payment must be');
    foreach (['scenarios', 'state', 'race'] as $part) {
        $a = json_encode($old[$part] ?? null, JSON_UNESCAPED_UNICODE);
        $b = json_encode($record[$part] ?? null, JSON_UNESCAPED_UNICODE);
        if ($part === 'scenarios') {
            foreach (array_unique(array_merge(array_keys($old['scenarios'] ?? []), array_keys($record['scenarios']))) as $name) {
                $was = $old['scenarios'][$name] ?? null;
                $now = $record['scenarios'][$name] ?? null;
                if ($was === $now) continue;
                if (($was['ok'] ?? false) === true && $refusedByMinimum($now)) {
                    $allowed['(2) enrollment minimum']++;
                    echo "  ALLOWED (2) $name: was accepted, now refused: " . json_encode($now['message'], JSON_UNESCAPED_UNICODE) . "\n";
                    continue;
                }
                $diffs++;
                echo "  DIFF $name:\n    old " . json_encode($was, JSON_UNESCAPED_UNICODE) . "\n    new " . json_encode($now, JSON_UNESCAPED_UNICODE) . "\n";
            }
        } elseif ($a !== $b) {
            if ($part === 'state' && $allowed['(2) enrollment minimum'] > 0) {
                echo "  ALLOWED (2) state: differs only because of the refused enrollment-priority scenario(s) above\n    old $a\n    new $b\n";
                continue;
            }
            $diffs++;
            echo "  DIFF $part:\n    old $a\n    new $b\n";
        }
    }
    if (($old['selections'] ?? []) !== []) {
        $diffs++;
        echo '  DIFF selections: the old record has selection rows: ' . json_encode($old['selections']) . "\n";
    }
    foreach ($record['selections'] ?? [] as $label => $selection) {
        $allowed['(1) stored selection']++;
        echo "  ALLOWED (1) $label: new selection row " . json_encode($selection) . "\n";
    }
    $checks++;
    echo 'PARITY: ' . count($record['scenarios']) . " scenarios, state and race compared with {$opts['compare']}: $diffs unmapped difference(s); allowed: "
        . $allowed['(1) stored selection'] . ' x (1) stored selection, ' . $allowed['(2) enrollment minimum'] . " x (2) enrollment minimum.\n";
    echo '  approved difference (not compared): returned amount type old=' . json_encode(array_unique(array_column($old['approved_differences'] ?? [], 'returned_amount_type')))
        . ' new=' . json_encode(array_unique(array_column($record['approved_differences'], 'returned_amount_type'))) . "\n";
    if ($diffs !== 0) $failed = true;
}

echo "race: {$race['one_post_one_replay']}/{$race['rounds']} rounds with exactly one posting and one replay, {$race['bad']} bad\n";
echo "part 3: {$part3['fingerprint_same']}/{$part3['accepted']} float-sensitive postings keep the c8168cb fingerprint; {$part3['refused']}/5 forms with more than two decimals refused before any claim\n";
echo $legacyOnly ? "part 4: not run (--legacy-parts-only)\n"
    : "part 4: {$part4['input_refused']} item_ids input refusals; item_ids race {$part4['race_ok']}/{$part4['race_rounds']} rounds with one posting and one replay, {$part4['race_bad']} bad\n";
if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. S0-2b must be proven with it ON.\n";
    $failed = true;
}
$left = s02bKitLeft($pdo);
$sequenceNow = orKitSequence($pdo);
echo ($left === 0 && $sequenceNow === $sequenceBefore ? 'CLEAN' : 'NOT CLEAN') . ": S02B-TEST fixture rows left $left; OR sequence restored to " . json_encode($sequenceNow) . "\n";
if ($failed || $left !== 0 || $sequenceNow !== $sequenceBefore) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Cashier walk-in through the Ledger checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
