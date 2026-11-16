<?php
declare(strict_types=1);
/*
 * D-1 regression (pms_payment_db_test only): MariaDB 11.8 snapshot isolation must never turn a concurrent
 * write into an HTTP 500.
 *
 * Part 1 (one rolled-back transaction): a test-only PDO raises MariaDB error 1020 ("Record has changed since
 *   last read") exactly at the row-lock query of each service, and the API must answer 409 with the
 *   "reload" message for the Fee Schedule, Fee Catalogue, and Academic Term services. Nothing may be saved.
 * Part 2 (real two-process races, committed then reset): two requests activate the same Draft at the same
 *   moment through FeeScheduleApiController, 10 rounds; every round must be exactly one 200 and one 409,
 *   one Active version, one audit row, never a 500.
 *
 * On MariaDB 11.6+ the test refuses to report PASS unless innodb_snapshot_isolation is ON (D-1 rule 5).
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-snapshot-isolation-conflict-mariadb-regression.php [--rounds=10]
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/fee-schedule-test-kit.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/AcademicTermApiController.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$rounds = max(1, (int) (getopt('', ['rounds:'])['rounds'] ?? 10));
$checks = 0;
function d1(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

/**
 * Rollback-only PDO (same savepoint scheme as ScheduleRollbackOnlyPdo) that can raise MariaDB error 1020 once,
 * on the first statement whose SQL matches $failOn. Test-only: it imitates what 11.8 does when another request
 * changed a row this transaction had already read.
 */
final class D1FaultPdo extends PDO
{
    private int $depth = 0;
    public ?string $failOn = null;
    public int $raised = 0;
    public function __construct(string $dsn, ?string $user, ?string $pass, array $options)
    {
        parent::__construct($dsn, $user, $pass, $options);
        parent::beginTransaction();
    }
    private function maybeFail(string $sql): void
    {
        if ($this->failOn !== null && preg_match($this->failOn, $sql)) {
            $this->failOn = null;
            $this->raised++;
            $e = new PDOException("SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'x'; try restarting transaction");
            $e->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
            throw $e;
        }
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->maybeFail($query); return parent::prepare($query, $options); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->maybeFail($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
    public function beginTransaction(): bool { $this->depth++; $this->exec('SAVEPOINT d1_sp' . $this->depth); return true; }
    public function commit(): bool { $this->exec('RELEASE SAVEPOINT d1_sp' . $this->depth); $this->depth--; return true; }
    public function rollBack(): bool
    {
        $this->exec('ROLLBACK TO SAVEPOINT d1_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT d1_sp' . $this->depth);
        $this->depth--;
        return true;
    }
    public function inTransaction(): bool { return $this->depth > 0; }
    public function discardEverything(): void { parent::rollBack(); }
}

$probe = academicTestPdo();
scheduleKitRefuseIfDirty($probe);
$identity = $probe->query("SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
$is116plus = (bool) preg_match('/^(1[2-9]|11\.(6|7|8|9|[1-9][0-9]))\./', (string) $identity['version']);
$snapOn = in_array(strtoupper((string) $identity['snap']), ['ON', '1'], true);
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

$server = academicTestServer();
$pdo = new D1FaultPdo("mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4',
    $server['user'], $server['pass'], academicTestPdoOptions());
academicTestAssertTarget($pdo);
academicTestApplySession($pdo);
$k = new ScheduleKit($pdo);
$catalogApi = new FeeCatalogApiController($k->catalogue);
$termApi = new AcademicTermApiController($k->terms, new BillingTermActivityReader($pdo), null);
$failed = false;
try {
    // ------------------------------------------------------------ static: no peek read before the lock remains
    foreach (['FeeScheduleVersionService.php', 'FeeCatalogService.php'] as $file) {
        $src = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/' . $file);
        d1(!preg_match('/\$peek\s*=\s*\$this->fetch/', $src), "$file: no '\$peek = \$this->fetch...' read inside a write closure");
        d1(str_contains($src, 'in_array($code, [1020, 1205, 1213], true)'), "$file: 1020 is translated like 1205/1213");
    }
    d1(str_contains((string) file_get_contents(ROOT_PATH . '/modules/payment/includes/AcademicTermService.php'), 'in_array($driverCode, [1020, 1205, 1213], true)'),
        'AcademicTermService: 1020 is translated like 1205/1213');

    // ------------------------------------------------------------ fixtures through the real services
    $ay = $k->year('2801-2802');
    $term = $k->term($ay, '1st', '1st Semester, AY 2801-2802', '2801-08-01', '2801-12-20');
    $k->open($term['academic_term_id']);
    $g = $k->group('D-1 group (synthetic)');
    $fee = $k->breakdown($g['fee_catalog_group_id'], 'D-1 fee');
    $draft = $k->post('create_draft', ['data' => ['academic_term_id' => $term['academic_term_id'], 'fee_catalog_group_id' => $g['fee_catalog_group_id'], 'reason' => 'D-1',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [],
        'lines' => [['fee_id' => $fee, 'amount' => '100.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]]]])['body']['data'];
    $outbox = static fn(): int => (int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();

    // ------------------------------------------------------------ Fee Schedule: 1020 at the group lock -> 409
    $before = $outbox();
    $pdo->failOn = '/FROM fee_catalog_groups WHERE fee_catalog_group_id = \? FOR UPDATE/';
    $r = $k->post('activate', ['fee_group_version_id' => $draft['fee_group_version_id'], 'data' => ['row_version' => $draft['row_version'], 'confirm' => true]]);
    d1($pdo->raised === 1, 'fault injected at the Fee Schedule group lock');
    d1($r['status'] === 409 && $r['body']['error'] === 'SCHEDULE_CONCURRENCY_CONFLICT' && str_contains($r['body']['message'], 'Reload'),
        'Fee Schedule: error 1020 -> 409 SCHEDULE_CONCURRENCY_CONFLICT with the reload message');
    d1($k->schedule->version($draft['fee_group_version_id'])['status'] === 'Draft' && $outbox() === $before, 'Fee Schedule: nothing saved, no audit row');
    $r = $k->post('activate', ['fee_group_version_id' => $draft['fee_group_version_id'], 'data' => ['row_version' => $draft['row_version'], 'confirm' => true]]);
    d1($r['status'] === 200 && $r['body']['data']['status'] === 'Active', 'Fee Schedule: the same request succeeds after reload/retry');

    // ------------------------------------------------------------ Fee Catalogue: 1020 at the group lock -> 409
    $before = $outbox();
    $pdo->failOn = '/FROM fee_catalog_groups WHERE fee_catalog_group_id = \? FOR UPDATE/';
    $r = $catalogApi->handle('POST', [], ['action' => 'update_breakdown', 'fee_id' => $fee, 'data' => ['fee_name' => 'D-1 renamed', 'reason' => 'Rename']], $k->ctx(['fee.view', 'fee.manage']));
    d1($pdo->raised === 2, 'fault injected at the Fee Catalogue group lock');
    d1($r['status'] === 409 && $r['body']['error'] === 'CATALOG_CONCURRENCY_CONFLICT' && str_contains($r['body']['message'], 'Reload'),
        'Fee Catalogue: error 1020 -> 409 CATALOG_CONCURRENCY_CONFLICT with the reload message');
    $name = $pdo->query('SELECT fee_name FROM fees WHERE fee_id = ' . (int) $fee)->fetchColumn();
    d1($name === 'D-1 fee' && $outbox() === $before, 'Fee Catalogue: nothing saved, no audit row');

    // ------------------------------------------------------------ Academic Term: 1020 at the term lock -> 409
    $before = $outbox();
    $t = $k->terms->term($term['academic_term_id']);
    $pdo->failOn = '/academic_term_id = \? FOR UPDATE/';
    $r = $termApi->handle('POST', [], ['action' => 'update_term', 'academic_term_id' => $term['academic_term_id'],
        'data' => ['row_version' => $t['row_version'], 'reason' => 'Rename', 'term_name' => 'D-1 renamed term']],
        ['authenticated' => true, 'csrf_valid' => true, 'correlation_id' => ScheduleKit::cid(), 'permissions' => ['academic_term.manage'], 'actor' => $k->admin]);
    d1($pdo->raised === 3, 'fault injected at the Academic Term row lock');
    d1($r['status'] === 409 && $r['body']['error'] === 'ACADEMIC_TERM_CONCURRENCY_CONFLICT' && str_contains($r['body']['message'], 'Reload'),
        'Academic Term: error 1020 -> 409 ACADEMIC_TERM_CONCURRENCY_CONFLICT with the reload message');
    d1($k->terms->term($term['academic_term_id'])['term_name'] === '1st Semester, AY 2801-2802' && $outbox() === $before, 'Academic Term: nothing saved, no audit row');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $failed = true;
} finally {
    try { $pdo->discardEverything(); } catch (Throwable) {}
}

// ------------------------------------------------------------ Part 2: activation race through the API, 10 rounds
$good = 0;
if (!$failed) {
    $writer = academicTestPdo();
    try {
        academicTestReset($writer);
        $w = new ScheduleKit($writer);
        $ay2 = $w->year('2901-2902');
        $t2 = $w->term($ay2, '1st', '1st Semester, AY 2901-2902', '2901-08-01', '2901-12-20');
        $w->open($t2['academic_term_id']);
        $g2 = $w->group('D-1 race group (synthetic)');
        $fee2 = $w->breakdown($g2['fee_catalog_group_id'], 'D-1 race fee');
        $worker = __DIR__ . '/helpers/fee-schedule-activate-api-worker.php';
        for ($i = 1; $i <= $rounds; $i++) {
            $d = $w->schedule->createDraft(ScheduleKit::cid(), ['academic_term_id' => $t2['academic_term_id'], 'fee_catalog_group_id' => $g2['fee_catalog_group_id'],
                'reason' => 'Race', 'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [],
                'lines' => [['fee_id' => $fee2, 'amount' => (string) (200 + $i) . '.00', 'behavior' => 'Standard']]], $w->admin)['result'];
            $at = microtime(true) + 0.6;
            $procs = $pipes = [];
            foreach ([1, 2] as $n) {
                $procs[$n] = proc_open([PHP_BINARY, $worker, (string) $d['fee_group_version_id'], (string) $d['row_version'], (string) $at],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$n], null, null, ['bypass_shell' => true]);
            }
            $outs = [];
            foreach ([1, 2] as $n) { $outs[] = json_decode(trim(stream_get_contents($pipes[$n][1]) . stream_get_contents($pipes[$n][2])), true); proc_close($procs[$n]); }
            $statuses = array_map(fn($o) => (int) ($o['status'] ?? 0), $outs);
            sort($statuses);
            $loser = array_values(array_filter($outs, fn($o) => (int) ($o['status'] ?? 0) === 409))[0] ?? [];
            $active = (int) $writer->query("SELECT COUNT(*) FROM fee_group_versions WHERE fee_catalog_group_id = {$g2['fee_catalog_group_id']} AND academic_term_id = {$t2['academic_term_id']} AND status = 'Active'")->fetchColumn();
            $audits = (int) $writer->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_SCHEDULE_ACTIVATE' AND entity_id = {$d['fee_group_version_id']}")->fetchColumn();
            if ($statuses === [200, 409] && in_array($loser['error'] ?? '', ['SCHEDULE_CONCURRENCY_CONFLICT', 'STALE_ROW_VERSION'], true) && $active === 1 && $audits === 1) $good++;
            else echo "  round $i: " . json_encode($outs) . " active=$active audits=$audits\n";
        }
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
        $failed = true;
    } finally {
        academicTestReset(academicTestPdo());
    }
    $checks++;
    if ($good !== $rounds) $failed = true;
    echo "activation race through the API: $good/$rounds rounds were exactly one 200 and one 409 (never a 500), one Active, one audit row\n";
}

if ($is116plus && !$snapOn) {
    echo "REFUSED: MariaDB {$identity['version']} with innodb_snapshot_isolation OFF. D-1 must be proven with it ON.\n";
    $failed = true;
}
$after = (int) $probe->query('SELECT (SELECT COUNT(*) FROM fee_group_versions) + (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM academic_years)')->fetchColumn();
$clean = $after === 0;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": schedule/catalogue/term rows $after\n";
if ($failed || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks snapshot-isolation conflict checks on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}.\n";
