<?php
declare(strict_types=1);
/*
 * S0-2c regression (pms_payment_db_test only): the Accounting Officer's payment concern decision
 * (PaymentConcernService::verifyConcern) posts through the Ledger (postPayment CONCERN).
 *
 * Part 1: a fixed list of scenarios, each on its own fixture student, billing and concern, through the real service:
 *   path (B) posts once (C-7 row, ALL_OUTSTANDING across enrollment items and tuition, selection and key rows, concern
 *   Verified, notification with a DECIMAL amount and the old label, AC-41.15); path (A) refused with the C-4 message,
 *   nothing written; a linked non-concern payment keeps today's message; GCash / Maya / PayMongo / Other / empty refused
 *   with the AC-41.26 message, nothing written; amounts "0.10", "1500.5", " 1500.50 " post exactly; "1500.505", "1e3",
 *   "-5", "0", "+5", "0100.50" and non-numeric text refused with today's message, nothing written (AC-41.16); duplicate
 *   reference, future date, missing or foreign billing, missing review confirmation, an invalid action, an already
 *   processed concern: today's messages; Hold and Reject unchanged. A refused scenario must leave its group exactly as
 *   the fixtures created it.
 * Part 2 (AC-41.11): two processes verify the same concern at the same moment, --rounds rounds (default 20): exactly one
 *   payment, one key row, one selection, one allocation set; the loser gets "already processed" or the busy message;
 *   0 x 1020 and 0 deadlocks. Then two different concerns on the same billing at once: both post, no over-allocation.
 * --compare: runs the same Part 1 scenarios against the 3b3e3ff versions of modules/payment/includes (PaymentConcernService,
 *   the Ledger, the allocation service; loaded from `git archive` into a temp dir, in a child process) and compares the
 *   records strictly (helpers/concern-parity-compare.php): only the differences (1) to (4) of the S0-2c handoff are
 *   allowed, each listed by scenario id; any other difference fails.
 * Exit: 0 PASS, 77 NOT RUN (prints "SKIP: <reason>"), anything else FAIL. On MariaDB 11.6+ PASS needs
 * innodb_snapshot_isolation ON.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-concern-verify-ledger-mariadb-regression.php [--rounds=20] [--compare] [--record=PATH]
 *        (--code-root=DIR is internal: the child process of --compare)
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$opts = getopt('', ['rounds:', 'record:', 'compare', 'code-root:']);
$legacy = isset($opts['code-root']);
if ($legacy) define('S02C_CODE_ROOT', rtrim((string) $opts['code-root'], '/\\'));
require_once __DIR__ . '/helpers/concern-ledger-test-kit.php';
require_once S02C_CODE_ROOT . '/modules/payment/includes/PaymentSafeError.php';
require_once __DIR__ . '/helpers/concern-parity-compare.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$rounds = max(1, (int) ($opts['rounds'] ?? 20));
$checks = 0;
function vc(bool $ok, string $message): void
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
echo ($legacy ? '[3b3e3ff code] ' : '') . "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

$officer = S02C_OFFICERS[0];
$amountMessage = 'Verified amount, reference, and transaction date are required.';
$channelMessage = 'Not a supported channel. Please pay online by QR Ph.';
$future = date('Y-m-d', time() + 5 * 86400);
// name => [action, evidence(amount, reference, channel, date, confirmed), billing own|none|other, link null|pathA|walkin, concern status, remarks, expect]
$scenarios = [
    'v01 post 1400.00 across enrollment and tuition' => ['Verify', ['1400.00', 'AUB-S02C-V01'], 'own', null, 'Pending', '', ['ok' => true, 'alloc' => [['M', '300.00'], ['L', '200.00'], ['T', '900.00']], 'amount' => '1400.00', 'text' => '1,400.00']],
    'v02 amount 0.10' => ['Verify', ['0.10', 'AUB-S02C-V02'], 'own', null, 'Pending', '', ['ok' => true, 'alloc' => [['M', '0.10']], 'amount' => '0.10', 'text' => '0.10']],
    'v03 amount 1500.5' => ['Verify', ['1500.5', 'AUB-S02C-V03'], 'own', null, 'Pending', '', ['ok' => true, 'alloc' => [['M', '300.00'], ['L', '200.00'], ['T', '1000.50']], 'amount' => '1500.50', 'text' => '1,500.50']],
    'v04 amount with spaces' => ['Verify', [' 1500.50 ', 'aub-s02c-v04 '], 'own', null, 'Pending', '', ['ok' => true, 'alloc' => [['M', '300.00'], ['L', '200.00'], ['T', '1000.50']], 'amount' => '1500.50', 'text' => '1,500.50', 'ref' => 'AUB-S02C-V04']],
    'v05 amount 1500.505' => ['Verify', ['1500.505', 'AUB-S02C-V05'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v06 amount 1e3' => ['Verify', ['1e3', 'AUB-S02C-V06'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v07 amount -5' => ['Verify', ['-5', 'AUB-S02C-V07'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v08 amount 0' => ['Verify', ['0', 'AUB-S02C-V08'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v09 amount not a number' => ['Verify', ['abc', 'AUB-S02C-V09'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v10 amount +5' => ['Verify', ['+5', 'AUB-S02C-V10'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v11 amount 0100.50' => ['Verify', ['0100.50', 'AUB-S02C-V11'], 'own', null, 'Pending', '', ['message' => $amountMessage]],
    'v12 reference already verified by v01' => ['Verify', ['10.00', 'AUB-S02C-V01'], 'own', null, 'Pending', '', ['message' => 'A verified payment already uses this reference. Investigate before posting another.']],
    'c01 GCash' => ['Verify', ['10.00', 'AUB-S02C-C01', 'GCash'], 'own', null, 'Pending', '', ['message' => $channelMessage]],
    'c02 Maya' => ['Verify', ['10.00', 'AUB-S02C-C02', 'Maya'], 'own', null, 'Pending', '', ['message' => $channelMessage]],
    'c03 PayMongo' => ['Verify', ['10.00', 'AUB-S02C-C03', 'PayMongo'], 'own', null, 'Pending', '', ['message' => $channelMessage]],
    'c04 Other' => ['Verify', ['10.00', 'AUB-S02C-C04', 'Other'], 'own', null, 'Pending', '', ['message' => $channelMessage]],
    'c05 no channel' => ['Verify', ['10.00', 'AUB-S02C-C05', ''], 'own', null, 'Pending', '', ['message' => $channelMessage]],
    'a01 path A: linked Pending concern payment' => ['Verify', ['500.00', 'AUB-S02C-A01'], 'own', 'pathA', 'Pending', '', ['message' => 'This concern is linked to an unposted payment. Hold it and contact MIS.']],
    'a02 linked verified walk-in payment' => ['Verify', ['100.00', 'AUB-S02C-A02'], 'own', 'walkin', 'Pending', '', ['message' => 'Linked payment is not an unposted concern payment.']],
    'd01 duplicate reference' => ['Verify', ['10.00', 'AUB-S02C-DUP'], 'own', null, 'Pending', '', ['message' => 'A verified payment already uses this reference. Investigate before posting another.']],
    'f01 future date' => ['Verify', ['10.00', 'AUB-S02C-F01', 'Bank Transfer', $future], 'own', null, 'Pending', '', ['message' => 'Transaction date cannot be in the future.']],
    'b01 no billing selected' => ['Verify', ['10.00', 'AUB-S02C-B01'], 'none', null, 'Pending', '', ['message' => 'Select the student billing to credit before approval.', 'kind' => 'error']],   // pre-existing: PaymentSafeError INTERNAL_TEXT matches "Select" (known gap, unchanged)
    'b02 billing of another student' => ['Verify', ['10.00', 'AUB-S02C-B02'], 'other', null, 'Pending', '', ['message' => 'No billing owned by this student is available for the concern.']],
    'o01 amount above the outstanding total' => ['Verify', ['2500.00', 'AUB-S02C-O01'], 'own', null, 'Pending', '', ['message' => 'Verified payment exceeds the payable balance in the selected scope.']],
    'rc01 review not confirmed' => ['Verify', ['10.00', 'AUB-S02C-RC1', 'Bank Transfer', S02C_TRANSACTION_DATE, false], 'own', null, 'Pending', '', ['message' => 'Confirm that the original receipt and available evidence were reviewed.']],
    'x01 already processed' => ['Verify', ['10.00', 'AUB-S02C-X01'], 'own', null, 'Verified', '', ['message' => 'This concern has already been processed (Status: Verified).']],
    'i01 invalid action' => ['Approve', ['10.00', 'AUB-S02C-I01'], 'own', null, 'Pending', '', ['message' => 'Invalid concern decision.']],
    'h01 hold with a reason' => ['Hold', ['10.00', 'AUB-S02C-H01'], 'own', null, 'Pending', 'S02C-TEST hold reason', ['ok' => true, 'status' => 'On Hold']],
    'h02 hold without a reason' => ['Hold', ['10.00', 'AUB-S02C-H02'], 'own', null, 'Pending', '', ['message' => 'An investigation reason is required to hold this concern.']],
    'r01 reject with a reason' => ['Reject', ['10.00', 'AUB-S02C-R01'], 'own', null, 'Pending', 'S02C-TEST reject reason', ['ok' => true, 'status' => 'Rejected']],
    'r02 reject without a reason' => ['Reject', ['10.00', 'AUB-S02C-R02'], 'own', null, 'Pending', '', ['message' => 'A rejection reason is required.']],
];

s02cKitRemoveLeftovers($pdo);
$E = 'Enrollment Assessment';
$standard = ['type' => 'Enrollment', 'items' => [['T', 'T', '1500.00', $E], ['M', 'A', '300.00', $E], ['L', 'B', '200.00', $E]]];
$layout = [];
$studentOf = [];
$n = 0;
foreach (array_keys($scenarios) as $name) {
    $studentOf[$name] = 'S' . str_pad((string) ++$n, 2, '0', STR_PAD_LEFT);
    $layout[$studentOf[$name]] = $standard;
}
$layout['DUPHOLDER'] = ['type' => 'Assessment', 'items' => [['A', 'A', '100.00', 'Assessment']]];
$layout['OTHER'] = ['type' => 'Assessment', 'items' => [['A', 'A', '100.00', 'Assessment']]];
if (!$legacy) {
    $layout['RACE1'] = ['type' => 'Assessment', 'items' => [['A', 'A', '5000.00', 'Assessment']]];
    $layout['RACE2'] = ['type' => 'Assessment', 'items' => [['A', 'A', '5000.00', 'Assessment']]];
}
$fx = s02cKitCreateFixtures($pdo, $layout);
$failed = false;
$record = ['scenarios' => [], 'groups' => [], 'initial' => [], 'extra' => []];
$race = ['same_rounds' => 0, 'same_ok' => 0, 'same_bad' => 0, 'pair_rounds' => 0, 'pair_ok' => 0, 'pair_bad' => 0, 'errors_1020' => 0, 'deadlocks' => 0, 'busy' => 0];

/** Everything one fixture student's scenario can change, with stable labels (payments: fixture label or @scenario). */
$group = static function (string $studentLabel, string $scenario) use ($pdo, &$fx): array {
    $sid = $fx['students'][$studentLabel];
    $fixtureLabel = array_flip($fx['payments']);
    $label = [];
    $payments = [];
    foreach ($pdo->query("SELECT * FROM payments WHERE student_id = $sid ORDER BY payment_id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) $row['payment_id'];
        $label[$id] = $fixtureLabel[$id] ?? ('@' . $scenario . (in_array('@' . $scenario, $label, true) ? '#' . $id : ''));
        $row['billing_id'] = array_search((int) $row['billing_id'], $fx['billings'], true) ?: 'B?';
        $row['verified_at'] = $row['verified_at'] !== null;
        unset($row['payment_id'], $row['student_id'], $row['created_at']);
        $payments[$label[$id]] = $row;
    }
    $concerns = [];
    foreach ($pdo->query("SELECT verification_status, payment_id, reviewed_by, held_by, hold_reason, remarks, reviewed_at IS NOT NULL AS reviewed, held_at IS NOT NULL AS held
        FROM payment_concerns WHERE student_id = $sid ORDER BY concern_id")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $c['payment_id'] = $c['payment_id'] === null ? null : ($label[(int) $c['payment_id']] ?? 'P?');
        $concerns[] = $c;
    }
    $allocations = [];
    $notifications = [];
    $selections = [];
    $keys = [];
    foreach ($label as $id => $l) {
        foreach ($pdo->query("SELECT billing_item_id, allocated_amount FROM payment_allocations WHERE payment_id = $id ORDER BY allocation_id")->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $allocations[] = [$l, $fx['labels'][(int) $a['billing_item_id']] ?? '?', (string) $a['allocated_amount']];
        }
        $note = $pdo->query("SELECT title, body FROM payment_notifications WHERE event_key = 'payment-success:$id'")->fetch(PDO::FETCH_ASSOC);
        if ($note) $notifications[$l] = [$note['title'], $note['body']];
        if (($sel = ledgerSelectionRead($pdo, $id)) !== null) $selections[$l] = $sel;
        if (($key = ledgerPostingKeyRead($pdo, $id)) !== null) $keys[$l] = $key;
    }
    $bid = $fx['billings'][$studentLabel];
    $billing = $pdo->query("SELECT remaining_balance, billing_status FROM billing WHERE billing_id = $bid")->fetch(PDO::FETCH_ASSOC);
    foreach ($pdo->query("SELECT billing_item_id, paid_amount, remaining_amount, status FROM billing_items WHERE billing_id = $bid ORDER BY billing_item_id")->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $billing['items'][$fx['labels'][(int) $it['billing_item_id']]] = [$it['paid_amount'], $it['remaining_amount'], $it['status']];
    }
    return ['concerns' => $concerns, 'payments' => $payments, 'allocations' => $allocations, 'billing' => $billing, 'notifications' => $notifications,
        'selections' => $selections, 'keys' => $keys];
};

try {
    // ---------------------------------------------------------------- fixtures per scenario
    s02cKitPayment($pdo, $fx, 'dup', 'DUPHOLDER', ['payment_status' => 'Verified', 'verified_by' => $officer, 'verified_at' => date('Y-m-d H:i:s'), 'reference_number' => 'AUB-S02C-DUP', 'amount' => '10.00']);
    foreach ($scenarios as $name => [, , , $link, $status]) {
        $sl = $studentOf[$name];
        $paymentId = null;
        if ($link === 'pathA') {
            $paymentId = s02cKitPayment($pdo, $fx, 'pathA', $sl, ['amount' => '500.00', 'reference_number' => 'AUB-S02C-A01']);
        } elseif ($link === 'walkin') {
            $paymentId = s02cKitPayment($pdo, $fx, 'walkin', $sl, ['transaction_type' => 'Walk-in', 'payment_method' => 'Walk-in', 'payment_channel' => 'Cash',
                'payment_status' => 'Verified', 'verified_by' => S02C_OFFICERS[1], 'verified_at' => date('Y-m-d H:i:s'), 'amount' => '100.00', 'reference_number' => 'S02C-TEST-WALKIN',
                'cash_received' => '100.00', 'change_amount' => '0.00']);
        }
        s02cKitConcern($pdo, $fx, $name, $sl, $paymentId, $status);
    }
    foreach ($scenarios as $name => $_) $record['initial'][$name] = $group($studentOf[$name], $name);

    // ---------------------------------------------------------------- Part 1: the scenarios through the real service
    $service = new PaymentConcernService($pdo);
    foreach ($scenarios as $name => [$action, $ev, $billingMode, , , $remarks]) {
        $sl = $studentOf[$name];
        $billingId = ['own' => $fx['billings'][$sl], 'none' => null, 'other' => $fx['billings']['OTHER']][$billingMode];
        $evidence = s02cKitEvidence($ev[0], $ev[1], $ev[2] ?? 'Bank Transfer', $ev[3] ?? S02C_TRANSACTION_DATE, $ev[4] ?? true);
        try {
            $service->verifyConcern($fx['concerns'][$name], $action, $officer, $remarks, $billingId, $evidence);
            $record['scenarios'][$name] = ['ok' => true];
        } catch (Throwable $e) {
            $safe = PaymentSafeError::forUser($e, 's02c-parity-test');
            $record['scenarios'][$name] = ['ok' => false, 'class' => get_class($e), 'message' => $e->getMessage(), 'safe_kind' => $safe['kind']];
        }
    }
    foreach ($scenarios as $name => $_) $record['groups'][$name] = $group($studentOf[$name], $name);
    $record['extra'] = ['DUPHOLDER' => $group('DUPHOLDER', 'DUPHOLDER'), 'OTHER' => $group('OTHER', 'OTHER')];

    // ---------------------------------------------------------------- standing checks (the S0-2c code only)
    if (!$legacy) {
        foreach ($scenarios as $name => [$action, $ev, , , , $remarks, $expect]) {
            $out = $record['scenarios'][$name];
            $g = $record['groups'][$name];
            $i = $record['initial'][$name];
            $sl = $studentOf[$name];
            if (isset($expect['message'])) {
                vc(!$out['ok'] && $out['message'] === $expect['message'] && $out['safe_kind'] === ($expect['kind'] ?? 'validation'),
                    "$name: refused with \"{$expect['message']}\" shown as " . ($expect['kind'] ?? 'validation') . ' (got ' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');
                vc(json_encode($g) === json_encode($i), "$name: nothing written (AC-41.26 / AC-41.16 / C-4 where it applies)");
                continue;
            }
            vc($out['ok'] === true, "$name: accepted (got " . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');
            if (isset($expect['status'])) {
                $c = $g['concerns'][0];
                vc($c['verification_status'] === $expect['status'] && $g['payments'] === $i['payments'] && $g['allocations'] === [] && $g['keys'] === [] && $g['selections'] === []
                    && ($expect['status'] === 'On Hold' ? ($c['hold_reason'] === $remarks && (int) $c['held_by'] === $officer) : (str_ends_with((string) $c['remarks'], "\n[Review] $remarks") && (int) $c['reviewed_by'] === $officer)),
                    "$name: {$expect['status']} as before, no payment written");
                continue;
            }
            $p = $g['payments']['@' . $name] ?? [];
            $ref = $expect['ref'] ?? $ev[1];
            vc(count($g['payments']) === 1 && ($p['transaction_type'] ?? '') === 'Payment Concern' && $p['payment_method'] === 'Bank Transfer' && $p['payment_channel'] === 'Bank'
                && $p['payment_status'] === 'Verified' && $p['amount'] === $expect['amount'] && $p['reference_number'] === $ref && $p['payment_date'] === S02C_TRANSACTION_DATE
                && (int) $p['verified_by'] === $officer && $p['verified_at'] === true && $p['billing_id'] === $sl,
                "$name: one posting with the C-7 values, amount {$expect['amount']} exactly, reference $ref (AC-41.16)");
            vc($g['allocations'] === array_map(static fn(array $a): array => ['@' . $name, $sl . '.' . $a[0], $a[1]], $expect['alloc']),
                "$name: C-3 allocation by ALL_OUTSTANDING (enrollment items, then tuition): " . json_encode($g['allocations']));
            vc($g['selections'] === ['@' . $name => ['source' => 'CONCERN', 'type' => 'ALL_OUTSTANDING', 'category_id' => null, 'fee_catalog_group_id' => null, 'items' => []]]
                && $g['keys'] === ['@' . $name => ['concern:' . $fx['concerns'][$name], 'CONCERN']], "$name: the selection and the key concern:{id} are stored (C-2)");
            $c = $g['concerns'][0];
            vc($c['verification_status'] === 'Verified' && $c['payment_id'] === '@' . $name && (int) $c['reviewed_by'] === $officer && (int) $c['reviewed'] === 1,
                "$name: the concern is Verified and linked to its payment");
            vc(($g['notifications']['@' . $name] ?? null) === ['Payment Successful', sprintf('Verified payment concern (Bank Transfer) payment of PHP %s was successfully posted. Reference: %s.', $expect['text'], $ref)],
                "$name: AC-41.15 the student notice has the DECIMAL amount and the old label (Bank Transfer)");
        }
        vc(json_encode($record['extra']['DUPHOLDER']['payments']) === json_encode([
            'dup' => $record['extra']['DUPHOLDER']['payments']['dup'] ?? null]) && $record['extra']['OTHER']['payments'] === [], 'the other fixtures are untouched');
        foreach (s02cConcernParityCompareSelfTest() as [$ok, $message]) vc($ok, $message);
    }

    // ---------------------------------------------------------------- Part 2: races (the S0-2c code only), AC-41.11
    if (!$legacy) {
        $worker = __DIR__ . '/helpers/concern-verify-race-worker.php';
        $nul = DIRECTORY_SEPARATOR === "\\" ? "NUL" : "/dev/null";
        $run = static function (array $jobs) use (&$race, $nul): array {
            $at = microtime(true) + 0.6;
            $procs = $pipes = $out = [];
            foreach ($jobs as $w => $args) {
                $procs[$w] = proc_open(array_merge([PHP_BINARY, __DIR__ . '/helpers/concern-verify-race-worker.php', (string) $at], array_map('strval', $args)),
                    [1 => ['pipe', 'w'], 2 => ['file', $nul, 'w']], $pipes[$w], null, null, ['bypass_shell' => true]);
            }
            foreach ($jobs as $w => $_) {
                $raw = trim((string) stream_get_contents($pipes[$w][1]));
                $err = '';
                proc_close($procs[$w]);
                $out[$w] = json_decode($raw, true) ?: ['status' => 0, 'raw' => $raw . ' ' . $err];
                if (($out[$w]['driver'] ?? null) === 1020) $race['errors_1020']++;
                if (($out[$w]['driver'] ?? null) === 1213) $race['deadlocks']++;
                if (($out[$w]['status'] ?? 0) === 409) $race['busy']++;
            }
            return $out;
        };
        $paymentsOfConcern = static function (int $concernId) use ($pdo): array {
            return array_map('intval', $pdo->query("SELECT k.payment_id FROM payment_posting_keys k WHERE k.posting_key = 'concern:$concernId'")->fetchAll(PDO::FETCH_COLUMN));
        };
        $sid1 = $fx['students']['RACE1'];
        for ($i = 1; $i <= $rounds; $i++) {
            $concernId = s02cKitConcern($pdo, $fx, "race-same-$i", 'RACE1');
            $ref = sprintf('AUB-S02C-RS-%03d', $i);
            $out = $run([0 => [$concernId, $officer, $fx['billings']['RACE1'], '10.00', $ref, S02C_TRANSACTION_DATE], 1 => [$concernId, $officer, $fx['billings']['RACE1'], '10.00', $ref, S02C_TRANSACTION_DATE]]);
            $race['same_rounds']++;
            $statuses = [$out[0]['status'] ?? 0, $out[1]['status'] ?? 0];
            sort($statuses);
            $loser = $out[0]['status'] === 200 ? $out[1] : $out[0];
            $loserOk = in_array($loser['message'] ?? '', ['This concern has already been processed (Status: Verified).'], true) || ($loser['kind'] ?? '') === 'busy';
            $keys = $paymentsOfConcern($concernId);
            $rows = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = $sid1 AND reference_number = " . $pdo->quote($ref))->fetchColumn();
            $sel = $keys === [] ? null : ledgerSelectionRead($pdo, $keys[0]);
            $alloc = $keys === [] ? '' : (string) $pdo->query('SELECT COALESCE(SUM(allocated_amount), 0) FROM payment_allocations WHERE payment_id = ' . $keys[0])->fetchColumn();
            if ($statuses[0] === 200 && $statuses[1] !== 200 && $statuses[1] !== 500 && $loserOk && count($keys) === 1 && $rows === 1 && $sel !== null && $alloc === '10.00') {
                $race['same_ok']++;
            } else {
                $race['same_bad']++;
                echo "  same-concern round $i: " . json_encode($out) . " keys=" . count($keys) . " rows=$rows alloc=$alloc\n";
            }
        }
        $paidSame = (string) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE student_id = $sid1")->fetchColumn();
        $allocSame = (string) $pdo->query("SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id = $sid1")->fetchColumn();
        vc($race['same_bad'] === 0 && $race['same_ok'] === $rounds && bccomp($paidSame, sprintf('%d.00', 10 * $rounds), 2) === 0 && bccomp($allocSame, $paidSame, 2) === 0,
            "AC-41.11 the same concern verified twice at the same moment: one payment, one key, one selection, allocated once ($rounds rounds)");
        $sid2 = $fx['students']['RACE2'];
        for ($i = 1; $i <= $rounds; $i++) {
            $ca = s02cKitConcern($pdo, $fx, "race-pair-a-$i", 'RACE2');
            $cb = s02cKitConcern($pdo, $fx, "race-pair-b-$i", 'RACE2');
            $out = $run([0 => [$ca, $officer, $fx['billings']['RACE2'], '10.00', sprintf('AUB-S02C-RPA-%03d', $i), S02C_TRANSACTION_DATE],
                1 => [$cb, S02C_OFFICERS[1], $fx['billings']['RACE2'], '10.00', sprintf('AUB-S02C-RPB-%03d', $i), S02C_TRANSACTION_DATE]]);
            $race['pair_rounds']++;
            if (($out[0]['status'] ?? 0) === 200 && ($out[1]['status'] ?? 0) === 200 && count($paymentsOfConcern($ca)) === 1 && count($paymentsOfConcern($cb)) === 1) {
                $race['pair_ok']++;
            } else {
                $race['pair_bad']++;
                echo "  same-billing round $i: " . json_encode($out) . "\n";
            }
        }
        $paidPair = (string) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE student_id = $sid2")->fetchColumn();
        $allocPair = (string) $pdo->query("SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id = $sid2")->fetchColumn();
        $remaining = (string) $pdo->query('SELECT remaining_amount FROM billing_items WHERE billing_item_id = ' . $fx['items']['RACE2.A'])->fetchColumn();
        vc($race['pair_bad'] === 0 && bccomp($paidPair, sprintf('%d.00', 20 * $rounds), 2) === 0 && bccomp($allocPair, $paidPair, 2) === 0
            && bccomp($remaining, bcsub('5000.00', $paidPair, 2), 2) === 0,
            "AC-41.11 two concerns on the same billing at once: both post, no over-allocation ($rounds rounds; paid $paidPair = allocated $allocPair, remaining $remaining)");
        vc($race['errors_1020'] === 0 && $race['deadlocks'] === 0, "0 x error 1020 and 0 deadlocks (1020: {$race['errors_1020']}, 1213: {$race['deadlocks']})");
    }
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
if (isset($opts['record'])) {
    file_put_contents((string) $opts['record'], json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    echo 'RECORD written: ' . $opts['record'] . "\n";
}

// ---------------------------------------------------------------- --compare: the same scenarios on the 3b3e3ff code
if (isset($opts['compare']) && !$legacy && !$failed) {
    $base = '3b3e3ff70023ebe4d2a36b887e71e0240775a476';
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 's02c-base-' . bin2hex(random_bytes(4));
    try {
        mkdir($dir);
        $tar = $dir . DIRECTORY_SEPARATOR . 'base.tar';
        $proc = proc_open(['git', '-C', ROOT_PATH, 'archive', '--format=tar', '-o', $tar, $base, 'modules/payment/includes'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        if (proc_close($proc) !== 0) throw new RuntimeException('git archive failed: ' . trim($err));
        (new PharData($tar))->extractTo($dir);
        $oldRecordPath = $dir . DIRECTORY_SEPARATOR . 'old.json';
        // stderr goes to a file: the payment error log lines can fill a pipe while stdout is read (deadlock).
        $errPath = $dir . DIRECTORY_SEPARATOR . 'child.err';
        $proc = proc_open([PHP_BINARY, __FILE__, '--code-root=' . $dir, '--record=' . $oldRecordPath], [1 => ['pipe', 'w'], 2 => ['file', $errPath, 'w']], $pipes, null, null, ['bypass_shell' => true]);
        $childOut = (string) stream_get_contents($pipes[1]);
        $childCode = proc_close($proc);
        $childErr = implode("\n", array_slice(array_filter(preg_split('/\R/', (string) @file_get_contents($errPath)), static fn(string $l): bool => $l !== '' && !str_starts_with($l, '[payment:')), -20));
        foreach (preg_split('/\R/', trim($childOut)) as $line) if ($line !== '' && !str_starts_with($line, '[payment:')) echo "  [base] $line\n";
        if ($childCode !== 0 || !is_file($oldRecordPath)) throw new RuntimeException("the 3b3e3ff run failed (exit $childCode): " . trim($childErr));
        $old = json_decode((string) file_get_contents($oldRecordPath), true);
        if (isset($opts['record'])) copy($oldRecordPath, (string) $opts['record'] . '.3b3e3ff.json');
        $result = s02cConcernParityCompare($old, $record);
        foreach ($result['lines'] as $line) echo '  ' . $line . "\n";
        $checks++;
        echo 'PARITY vs 3b3e3ff: ' . count($record['scenarios']) . ' scenarios: ' . $result['unmapped'] . ' unmapped difference(s); allowed: ' . $result['type1'] . ' x (1) selection/key rows, '
            . count($result['type2']) . ' x (2), ' . count($result['type3']) . ' x (3), ' . count($result['type4']) . " x (4).\n";
        if ($result['unmapped'] !== 0) $failed = true;
    } catch (Throwable $e) {
        echo 'COMPARE ERROR: ' . $e->getMessage() . "\n";
        $failed = true;
    } finally {
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            rmdir($dir);
        }
    }
}

if (!$legacy) {
    echo "race: same concern {$race['same_ok']}/{$race['same_rounds']} rounds with exactly one posting, {$race['same_bad']} bad; same billing {$race['pair_ok']}/{$race['pair_rounds']} rounds with both posted, {$race['pair_bad']} bad; busy {$race['busy']}, 1020: {$race['errors_1020']}, deadlocks: {$race['deadlocks']}\n";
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
echo 'PASS: ' . $checks . ($legacy ? ' (3b3e3ff record only)' : '') . " payment concern Verify checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
