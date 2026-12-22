<?php
declare(strict_types=1);
/*
 * D-1b regression (pms_payment_db_test only): cashier walk-in payment and school-item sale on MariaDB 11.8
 * with snapshot isolation ON.
 *
 * Part 1 (one rolled-back transaction, test-only fault PDO):
 *   - the OR sequence row is locked FIRST, before any plain read (source order checks);
 *   - a failure after the OR lock (MariaDB 1020 forced at the billing-item / applicability lock) rolls back
 *     everything: no OR number is used and no gap is left; the user sees the clean "busy" message;
 *   - a replay (same idempotency key) uses no number; a validation error and an internal error never show raw
 *     SQL or exception text.
 * Part 2 (real two-process races, committed then cleaned): two cashiers post at the same moment, 10 rounds of
 *   walk-in payments and 10 rounds of school-item sales. Every posting either succeeds or fails with the clean
 *   409; never a 500. OR numbers are unique and gapless; money totals reconcile.
 * On MariaDB 11.6+ the test refuses to report PASS unless innodb_snapshot_isolation is ON.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-cashier-or-race-mariadb-regression.php [--rounds=10]
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/cashier-or-race-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$rounds = max(1, (int) (getopt('', ['rounds:'])['rounds'] ?? 10));
$checks = 0;
function orc(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

/** Rollback-only PDO that can raise MariaDB error 1020 once, on the first statement matching $failOn (test-only). */
final class OrFaultPdo extends PDO
{
    private int $depth = 0;
    public ?string $failOn = null;
    public function __construct(string $dsn, ?string $user, ?string $pass, array $options)
    {
        parent::__construct($dsn, $user, $pass, $options);
        parent::beginTransaction();
    }
    private function maybeFail(string $sql): void
    {
        if ($this->failOn !== null && preg_match($this->failOn, $sql)) {
            $this->failOn = null;
            $e = new PDOException("SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'billing_items'; try restarting transaction");
            $e->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
            throw $e;
        }
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->maybeFail($query); return parent::prepare($query, $options); }
    public function beginTransaction(): bool { $this->depth++; $this->exec('SAVEPOINT orc_sp' . $this->depth); return true; }
    public function commit(): bool { $this->exec('RELEASE SAVEPOINT orc_sp' . $this->depth); $this->depth--; return true; }
    public function rollBack(): bool
    {
        $this->exec('ROLLBACK TO SAVEPOINT orc_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT orc_sp' . $this->depth);
        $this->depth--;
        return true;
    }
    public function inTransaction(): bool { return $this->depth > 0; }
    public function discardEverything(): void { parent::rollBack(); }
}

$probe = academicTestPdo();
$identity = $probe->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";
$dirty = (int) $probe->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'D1B-TEST%'")->fetchColumn();
if ($dirty !== 0) { fwrite(STDERR, "REFUSED: D1B-TEST fixtures from an earlier run are still in the test DB.\n"); exit(2); }

$failed = false;
// ------------------------------------------------------------ static: lock order and safe errors in the source
try {
    $read = static fn(string $f): string => (string) file_get_contents(ROOT_PATH . '/' . $f);
    $walk = $read('modules/payment/includes/CashierWalkInPaymentService.php');
    $sale = $read('modules/payment/includes/CashSaleService.php');
    $concern = $read('modules/payment/includes/PaymentConcernService.php');
    $p = static fn(string $s, string $n): int => ($x = strpos($s, $n)) === false ? PHP_INT_MAX : $x;
    orc($p($walk, '$receipts->lock()') < $p($walk, 'INSERT INTO cashier_payment_idempotency') && $p($walk, 'INSERT INTO cashier_payment_idempotency') < $p($walk, 'lockBillingForPosting(')
        && $p($walk, 'lockBillingForPosting(') < $p($walk, 'validatePaymentContext(') && $p($walk, 'validatePaymentContext(') < $p($walk, '$receipts->consume()')
        // S0-2b (AC-31.04): the Ledger posts after the OR number is used, and the service itself writes no payment.
        && $p($walk, '->postPayment(') !== PHP_INT_MAX && $p($walk, '$receipts->consume()') < $p($walk, '->postPayment(')
        && !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(payments|payment_allocations)\b/i', $walk) && !str_contains($walk, '->allocatePayment('),
        'walk-in: OR lock -> claim -> billing+items lock -> validation reads -> OR used -> Ledger postPayment (no direct payments write)');
    orc($p($sale, '$receipts->lock()') < $p($sale, 'FROM school_sale_item_variants') && $p($sale, 'FROM school_sale_item_applicability') < $p($sale, 'FROM cashier_transactions ct')
        && $p($sale, 'FROM students WHERE student_id=? FOR UPDATE') < $p($sale, 'FROM cashier_transactions ct') && $p($sale, 'FROM cashier_transactions ct') < $p($sale, '$receipts->consume()'),
        'school sale: OR lock -> catalogue -> applicability -> student lock -> plain reads -> OR used');
    orc(!str_contains($sale, '->reserve()') && !str_contains($walk, '->reserve()'), 'no posting path takes an OR number in one step (lock and use are separate)');
    // S0-2c: the concern approval keeps the D-1b order (concern row -> reference scan -> billing+items), then the Ledger
    // posts and allocates (postPayment CONCERN); the service itself writes no payment and allocates nothing directly.
    orc($p($concern, 'FROM payment_concerns WHERE concern_id = :cid FOR UPDATE') < $p($concern, 'WHERE UPPER(TRIM(reference_number)) = ?')
        && $p($concern, 'WHERE UPPER(TRIM(reference_number)) = ?') < $p($concern, 'lockBillingForPosting((int) $billingId)')
        && $p($concern, '->postPayment(') !== PHP_INT_MAX && $p($concern, 'lockBillingForPosting((int) $billingId)') < $p($concern, '->postPayment(')
        && !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(payments|payment_allocations)\b/i', $concern) && !str_contains($concern, '->allocatePayment('),
        'concern approval: concern lock -> reference scan -> billing+items lock -> Ledger postPayment (no direct payments write)');
    foreach (['modules/payment/pages/cashier/payment-collection-portal.php', 'modules/payment/pages/accounting/payment-concern-portal.php'] as $page) {
        $src = $read($page);
        orc(!str_contains($src, "\$_GET['error']") && !preg_match('/urlencode\(\$e->getMessage\(\)\)/', $src) && str_contains($src, 'PaymentSafeError::'),
            "$page: no ?error= text and no raw exception message; uses PaymentSafeError");
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . "\n";
    $failed = true;
}

// ------------------------------------------------------------ Part 1: forced failure, replay, safe messages (rolled back)
if (!$failed) {
    $server = academicTestServer();
    $pdo = new OrFaultPdo("mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4',
        $server['user'], $server['pass'], academicTestPdoOptions());
    academicTestAssertTarget($pdo);
    academicTestApplySession($pdo);
    try {
        $fx = orKitCreateFixtures($pdo);
        [$s1] = $fx['students'];
        [$b1] = $fx['billings'];
        $walkSvc = new CashierWalkInPaymentService($pdo);
        $saleSvc = new CashSaleService($pdo);
        $start = orKitSequence($pdo) ?? 1;

        $first = orKitWalkIn($s1, $b1);
        $r1 = $walkSvc->post($first, ORKIT_CASHIERS[0]);
        orc($r1['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $start) && orKitSequence($pdo) === $start + 1, 'walk-in posts and uses the next OR number');

        $pdo->failOn = '/FROM billing_items WHERE billing_id = \? ORDER BY billing_item_id FOR UPDATE/';
        $paymentsBefore = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = $s1")->fetchColumn();
        try { $walkSvc->post(orKitWalkIn($s1, $b1), ORKIT_CASHIERS[0]); orc(false, 'forced 1020 must fail'); }
        catch (PDOException $e) {
            $safe = PaymentSafeError::forUser($e, 'or-race-test');
            orc($safe['kind'] === 'busy' && $safe['message'] === PaymentSafeError::BUSY_MESSAGE, 'walk-in: 1020 after the OR lock -> clean busy message');
        }
        orc(orKitSequence($pdo) === $start + 1 && (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = $s1")->fetchColumn() === $paymentsBefore,
            'walk-in failure used no OR number and posted nothing');
        $r2 = $walkSvc->post(orKitWalkIn($s1, $b1), ORKIT_CASHIERS[0]);
        orc($r2['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $start + 1), 'next walk-in gets the very next number (no gap)');

        $replay = $walkSvc->post($first, ORKIT_CASHIERS[0]);
        orc($replay['replay'] === true && $replay['receipt_number'] === $r1['receipt_number'] && orKitSequence($pdo) === $start + 2, 'replay returns the first receipt and uses no number');

        try { $walkSvc->post(orKitWalkIn($s1, $b1, '99999.00'), ORKIT_CASHIERS[0]); orc(false, 'over-balance must fail'); }
        catch (Throwable $e) {
            $safe = PaymentSafeError::forUser($e, 'or-race-test');
            orc($safe['kind'] === 'validation' && str_contains($safe['message'], 'outstanding balance') && orKitSequence($pdo) === $start + 2,
                'validation error: plain user message, no OR number used');
        }
        $internal = new PDOException('SQLSTATE[42000]: Syntax error or access violation: 1064 near "SELECT" at line 1');
        $internal->errorInfo = ['42000', 1064, 'syntax'];
        $safe = PaymentSafeError::forUser($internal, 'or-race-test');
        orc($safe['kind'] === 'error' && !preg_match('/SQLSTATE|1064|SELECT|PDO/i', $safe['message']) && str_contains($safe['message'], 'Reference: '),
            'internal error: generic message with a reference, never SQL text');
        $popup = PaymentSafeError::popupScript(['kind' => 'error', 'message' => '</script><b>x</b>']);
        orc(!str_contains($popup, '</script><b>') && str_contains($popup, 'smsPopup.notify'), 'pop-up script escapes the message (no HTML injection)');

        $saleStart = orKitSequence($pdo);
        $sale1 = $saleSvc->create($s1, ORKIT_CASHIERS[1], [['sale_variant_id' => $fx['variant_id'], 'quantity' => 1]], 150.00, 'D1B-TEST', bin2hex(random_bytes(16)));
        orc($sale1['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $saleStart), 'school sale posts and uses the next OR number');
        $pdo->failOn = '/FROM school_sale_item_applicability WHERE sale_item_id IN/';
        try { $saleSvc->create($s1, ORKIT_CASHIERS[1], [['sale_variant_id' => $fx['variant_id'], 'quantity' => 1]], 150.00, 'D1B-TEST', bin2hex(random_bytes(16))); orc(false, 'forced 1020 must fail'); }
        catch (PDOException $e) {
            orc(PaymentSafeError::forUser($e, 'or-race-test')['kind'] === 'busy' && orKitSequence($pdo) === $saleStart + 1, 'school sale: 1020 after the OR lock -> busy, no OR number used');
        }
        $sale2 = $saleSvc->create($s1, ORKIT_CASHIERS[1], [['sale_variant_id' => $fx['variant_id'], 'quantity' => 1]], 150.00, 'D1B-TEST', bin2hex(random_bytes(16)));
        orc($sale2['receipt_number'] === sprintf('%s-%06d', orKitSequenceKey(), $saleStart + 1), 'next school sale gets the very next number (no gap)');
    } catch (Throwable $e) {
        echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
        $failed = true;
    } finally {
        try { $pdo->discardEverything(); } catch (Throwable) {}
    }
}

// ------------------------------------------------------------ Part 2: two cashiers at the same moment (committed, cleaned)
$summary = ['walkin' => ['ok' => 0, 'busy' => 0, 'bad' => 0], 'sale' => ['ok' => 0, 'busy' => 0, 'bad' => 0]];
if (!$failed) {
    $writer = academicTestPdo();
    $sequenceBefore = orKitSequence($writer);
    $fx = [];
    try {
        $fx = orKitCreateFixtures($writer);
        $startNumber = $sequenceBefore ?? 1;
        $worker = __DIR__ . '/helpers/cashier-or-race-worker.php';
        $receipts = [];
        $serverLogs = [];
        foreach (['walkin', 'sale'] as $mode) {
            for ($i = 1; $i <= $rounds; $i++) {
                // Odd rounds: two different students. Even rounds: the same student and billing (also contends on billing).
                $students = $i % 2 === 1 ? $fx['students'] : [$fx['students'][0], $fx['students'][0]];
                $billings = $i % 2 === 1 ? $fx['billings'] : [$fx['billings'][0], $fx['billings'][0]];
                $at = microtime(true) + 0.6;
                $procs = $pipes = [];
                foreach ([0, 1] as $n) {
                    $target = $mode === 'walkin' ? $billings[$n] : $fx['variant_id'];
                    $procs[$n] = proc_open([PHP_BINARY, $worker, $mode, (string) ORKIT_CASHIERS[$n], (string) $students[$n], (string) $target, (string) $at],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$n], null, null, ['bypass_shell' => true]);
                }
                foreach ([0, 1] as $n) {
                    // stdout carries the one JSON result line; stderr carries the server-side log line (kept apart).
                    $raw = trim((string) stream_get_contents($pipes[$n][1]));
                    $log = trim((string) stream_get_contents($pipes[$n][2]));
                    proc_close($procs[$n]);
                    $o = json_decode($raw, true);
                    if ($log !== '') $serverLogs[] = $log;
                    $status = (int) ($o['status'] ?? 0);
                    if ($status === 200) { $summary[$mode]['ok']++; $receipts[] = (string) $o['receipt']; }
                    elseif ($status === 409 && ($o['message'] ?? '') === PaymentSafeError::BUSY_MESSAGE) $summary[$mode]['busy']++;
                    else { $summary[$mode]['bad']++; echo "  $mode round $i cashier $n: $raw\n"; }
                }
            }
        }
        $okTotal = $summary['walkin']['ok'] + $summary['sale']['ok'];
        $expected = array_map(fn(int $k): string => sprintf('%s-%06d', orKitSequenceKey(), $startNumber + $k), range(0, max(0, $okTotal - 1)));
        $sorted = $receipts;
        sort($sorted);
        $checks++;
        $gapless = $okTotal === 0 ? false : ($sorted === $expected && count(array_unique($receipts)) === count($receipts) && orKitSequence($writer) === $startNumber + $okTotal);
        $in = implode(',', array_map('intval', $fx['students']));
        $paid = (string) $writer->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE student_id IN ($in) AND transaction_type = 'Walk-in'")->fetchColumn();
        $allocated = (string) $writer->query("SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)")->fetchColumn();
        $remaining = (string) $writer->query("SELECT COALESCE(SUM(remaining_balance), 0) FROM billing WHERE student_id IN ($in)")->fetchColumn();
        $sales = (int) $writer->query("SELECT COUNT(*) FROM cash_sales WHERE student_id IN ($in)")->fetchColumn();
        $walkOk = $summary['walkin']['ok'];
        $moneyOk = bccomp($paid, sprintf('%d.00', 100 * $walkOk), 2) === 0 && bccomp($allocated, $paid, 2) === 0
            && bccomp($remaining, sprintf('%d.00', 20000 - 100 * $walkOk), 2) === 0 && $sales === $summary['sale']['ok'];
        foreach ($serverLogs as $l) echo '  server log: ' . substr(str_replace("\n", ' | ', $l), 0, 220) . "\n";
        echo "OR numbers: $okTotal issued, " . ($gapless ? 'unique and gapless' : 'NOT gapless or not unique') . "; walk-in paid $paid, allocated $allocated, billing remaining $remaining; school sales $sales\n";
        if (!$gapless || !$moneyOk || $summary['walkin']['bad'] + $summary['sale']['bad'] > 0) $failed = true;
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
        $failed = true;
    } finally {
        orKitCleanup(academicTestPdo(), $fx, $sequenceBefore);
    }
    foreach ($summary as $mode => $s) {
        $total = $rounds * 2;
        echo "$mode: two cashiers x $rounds rounds -> {$s['ok']}/$total posted, {$s['busy']} clean 409 busy, {$s['bad']} other (must be 0, never a 500)\n";
    }
}

if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. D-1b must be proven with it ON.\n";
    $failed = true;
}
$left = (int) $probe->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'D1B-TEST%'")->fetchColumn();
echo ($left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": D1B-TEST fixture rows left $left\n";
if ($failed || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks cashier OR race checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
