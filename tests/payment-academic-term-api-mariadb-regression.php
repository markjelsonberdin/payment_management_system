<?php

declare(strict_types=1);

/*
 * FS-T5b API regression for the Academic Terms tab (pms_payment_db_test only).
 *
 * Drives AcademicTermApiController exactly as the HTTP endpoint does, with the session facts
 * (authenticated, CSRF result, effective permissions, actor, correlation id) supplied by the test.
 * Covers FS-T1 section 8, FS-T5 row: positive flows, specific errors, CSRF missing -> 403,
 * non-admin -> 403 (reads and writes), a double-clicked Open sends one change, and the J5.16 /
 * OD-7 current-AY rule on Archive Academic Year.
 *
 * Everything runs inside ONE outer transaction that is rolled back at the end (savepoints stand in
 * for the service's own transactions). Negative controls therefore never need a manual delete.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-academic-term-api-mariadb-regression.php
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/AcademicTermApiController.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}

/** Every "commit" is a savepoint release inside one outer transaction that is always rolled back. */
final class ApiRollbackOnlyPdo extends PDO
{
    private int $depth = 0;

    public function __construct(string $dsn, ?string $user, ?string $pass, array $options)
    {
        parent::__construct($dsn, $user, $pass, $options);
        parent::beginTransaction();
    }

    public function beginTransaction(): bool
    {
        $this->depth++;
        $this->exec('SAVEPOINT fs_t5_sp' . $this->depth);
        return true;
    }

    public function commit(): bool
    {
        if ($this->depth < 1) throw new PDOException('commit without an open test transaction');
        $this->exec('RELEASE SAVEPOINT fs_t5_sp' . $this->depth);
        $this->depth--;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->depth < 1) throw new PDOException('rollBack without an open test transaction');
        $this->exec('ROLLBACK TO SAVEPOINT fs_t5_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT fs_t5_sp' . $this->depth);
        $this->depth--;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function discardEverything(): void
    {
        parent::rollBack();
    }
}

/** Close blockers under test control (the real reader is covered by the FS-T4 regression). */
final class ApiFakeCloseBlockers implements TermCloseBlockerReader
{
    /** @var list<array<string,mixed>> */
    public array $blockers = [];

    public function closeBlockers(array $term): array
    {
        return $this->blockers;
    }
}

$checks = 0;
function apiCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function apiCid(): string
{
    return CatalogCorrelationId::generate();
}

$server = academicTestServer();
$dsn = "mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4';
$probe = academicTestPdo();
$identity = $probe->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
$termRows = 'SELECT (SELECT COUNT(*) FROM academic_years) + (SELECT COUNT(*) FROM academic_terms) + (SELECT COUNT(*) FROM academic_term_status_history)';
if ((int) $probe->query($termRows)->fetchColumn() !== 0) {
    fwrite(STDERR, "REFUSED: term tables in the test DB are not empty.\n");
    exit(2);
}
$baselineOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();

$pdo = new ApiRollbackOnlyPdo($dsn, $server['user'], $server['pass'], academicTestPdoOptions());
academicTestAssertTarget($pdo);
academicTestApplySession($pdo);
$outbox = new PaymentAuditOutboxService($pdo, null);
$blockers = new ApiFakeCloseBlockers();
$activity = new BillingTermActivityReader($pdo);
$service = new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox, $activity, $blockers);
$names = static fn(array $ids): array => array_fill_keys($ids, 'Synthetic Admin');
$api = new AcademicTermApiController($service, $activity, $names);

$adminActor = ['user_id' => 990501, 'user_name' => 'FS-T5b Synthetic Admin', 'role_key' => 'accounting_admin',
    'ip_address' => '127.0.0.1', 'user_agent' => 'FS-T5b API regression'];

/** Session facts for an Accounting Admin holding the explicit grant. */
function adminCtx(array $actor, ?string $cid = null, bool $csrf = true): array
{
    return ['authenticated' => true, 'csrf_valid' => $csrf, 'correlation_id' => $cid ?? apiCid(),
        'permissions' => ['academic_term.manage'], 'actor' => $actor];
}

function rows(PDO $pdo, string $sql): int
{
    return (int) $pdo->query($sql)->fetchColumn();
}

$testFailed = false;
try {
    // ------------------------------------------------------------ A. transport rules
    $r = $api->handle('GET', ['action' => 'overview'], [], ['authenticated' => false]);
    apiCheck($r['status'] === 401 && $r['body']['error'] === 'AUTHENTICATION_REQUIRED', 'signed-out request -> 401');
    $r = $api->handle('PUT', [], [], adminCtx($adminActor));
    apiCheck($r['status'] === 405, 'PUT -> 405');
    $r = $api->handle('POST', [], ['action' => 'drop_everything'], adminCtx($adminActor));
    apiCheck($r['status'] === 404 && $r['body']['error'] === 'UNKNOWN_ACTION', 'unknown write action -> 404');
    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => []], adminCtx($adminActor, 'not-a-uuid'));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'INVALID_CORRELATION_ID', 'write without a valid request id -> 422');
    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => ['2027-2028']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'INVALID_REQUEST', 'data that is a list -> 422');

    // ------------------------------------------------------------ B. CSRF (FS-T1 section 8: missing CSRF -> 403)
    $before = rows($pdo, 'SELECT COUNT(*) FROM payment_audit_outbox') + rows($pdo, $termRows);
    $yearInput = ['action' => 'create_year', 'data' => ['ay_code' => '2301-2302', 'start_date' => '2301-06-01', 'end_date' => '2302-05-31']];
    $r = $api->handle('POST', [], $yearInput, adminCtx($adminActor, null, false));
    apiCheck($r['status'] === 403 && $r['body']['error'] === 'CSRF_INVALID', 'write with a missing or wrong CSRF token -> 403');
    apiCheck(rows($pdo, 'SELECT COUNT(*) FROM payment_audit_outbox') + rows($pdo, $termRows) === $before, 'a CSRF failure writes nothing');

    // ------------------------------------------------------------ C. non-admin -> 403 on reads and writes (FS-08)
    $denied = 0;
    foreach (['accounting_admin without the explicit grant', 'accounting_officer', 'cashier', 'mis_admin', 'student'] as $who) {
        $ctx = ['authenticated' => true, 'csrf_valid' => true, 'correlation_id' => apiCid(), 'permissions' => [],
            // A forged permission list from the browser must be ignored.
            'actor' => ['user_id' => 990502, 'role_key' => $who, 'permissions' => ['academic_term.manage']]];
        $r = $api->handle('GET', ['action' => 'overview'], [], $ctx);
        apiCheck($r['status'] === 403 && $r['body']['error'] === 'ACADEMIC_TERM_MANAGE_REQUIRED', "$who: read -> 403");
        $r = $api->handle('POST', [], $yearInput, $ctx);
        apiCheck($r['status'] === 403 && $r['body']['error'] === 'ACADEMIC_TERM_MANAGE_REQUIRED', "$who: write -> 403 even with a forged permission list");
        $denied++;
    }
    apiCheck(rows($pdo, $termRows) === 0, 'denied writes created no academic rows');
    apiCheck(rows($pdo, "SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'ACADEMIC_YEAR_CREATE_DENIED'") === $denied,
        'every denied write is audited (J5.44, D.9)');

    // ------------------------------------------------------------ D. empty overview, then create a year
    $r = $api->handle('GET', ['action' => 'overview'], [], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['years'] === [] && $r['body']['data']['current_academic_year_id'] === null, 'empty overview');

    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => ['ay_code' => '2301', 'start_date' => '2301-06-01', 'end_date' => '2302-05-31']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'INVALID_AY_CODE' && str_contains($r['body']['message'], 'YYYY-YYYY'), 'bad AY label -> 422 with a plain message');
    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => ['ay_code' => '2301-2302', 'start_date' => '2302-05-31', 'end_date' => '2301-06-01']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'END_DATE_MUST_BE_AFTER_START_DATE', 'end before start -> 422');

    $yearCid = apiCid();
    $r = $api->handle('POST', [], $yearInput, adminCtx($adminActor, $yearCid));
    apiCheck($r['status'] === 200 && $r['body']['ok'] && $r['body']['meta']['idempotent_replay'] === false, 'create year -> 200');
    $ay1 = $r['body']['data'];
    $r = $api->handle('POST', [], $yearInput, adminCtx($adminActor, $yearCid));
    apiCheck($r['status'] === 200 && $r['body']['meta']['idempotent_replay'] === true && $r['body']['data']['academic_year_id'] === $ay1['academic_year_id'],
        'the same request id again returns the first result (retry-safe)');
    apiCheck(rows($pdo, 'SELECT COUNT(*) FROM academic_years') === 1, 'a repeated create made one year');
    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => ['ay_code' => '2303-2304', 'start_date' => '2303-06-01', 'end_date' => '2304-05-31']],
        adminCtx($adminActor, $yearCid));
    apiCheck($r['status'] === 409 && $r['body']['error'] === 'CORRELATION_ID_CONFLICT', 'same request id with a different body -> 409');
    $r = $api->handle('POST', [], $yearInput, adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'ACADEMIC_YEAR_ALREADY_EXISTS', 'duplicate AY label -> 422');

    // ------------------------------------------------------------ E. terms
    $termInput = static fn(int $ayId, string $sem, string $name, string $s, string $e): array => ['action' => 'create_term',
        'data' => ['academic_year_id' => $ayId, 'semester_type' => $sem, 'term_name' => $name, 'start_date' => $s, 'end_date' => $e]];
    $r = $api->handle('POST', [], $termInput($ay1['academic_year_id'], '1st', 'First, AY 2301-2302', '2301-06-01', '2301-10-31'), adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['status'] === 'UPCOMING', 'create term -> Upcoming');
    $t1 = $r['body']['data'];
    $r = $api->handle('POST', [], $termInput($ay1['academic_year_id'], '2nd', 'Overlapping', '2301-10-01', '2302-03-31'), adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'TERM_DATES_OVERLAP'
        && ($r['body']['details']['conflicting_terms'][0]['academic_term_id'] ?? null) === $t1['academic_term_id'], 'overlap -> 422 naming the other term');
    $r = $api->handle('POST', [], $termInput($ay1['academic_year_id'], '2nd', 'Second, AY 2301-2302', '2301-11-01', '2302-03-31'), adminCtx($adminActor));
    $t2 = $r['body']['data'];
    apiCheck($r['status'] === 200, 'second term created');

    $r = $api->handle('GET', ['action' => 'overview'], [], adminCtx($adminActor));
    $o = $r['body']['data'];
    apiCheck(count($o['terms']) === 2 && $o['terms'][0]['has_financial_activity'] === false, 'overview lists terms with the billing flag');
    apiCheck($o['years'][0]['status'] === 'UPCOMING' && $o['years'][0]['can_archive'] === false && $o['years'][0]['is_current'] === false, 'overview year flags');

    // ------------------------------------------------------------ F. open: summary, one change on a double-click
    $r = $api->handle('GET', ['action' => 'opening_readiness', 'academic_term_id' => $t1['academic_term_id']], [], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['ready'] === true && count($r['body']['data']['checks']) === 5, 'opening summary shows five passed checks (J5.43)');
    $r = $api->handle('POST', [], ['action' => 'open_term', 'academic_term_id' => $t1['academic_term_id'], 'data' => ['row_version' => $t1['row_version']]], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'OPEN_CONFIRMATION_REQUIRED', 'open without confirmation -> 422');

    $openCid = apiCid();
    $openInput = ['action' => 'open_term', 'academic_term_id' => $t1['academic_term_id'], 'data' => ['row_version' => $t1['row_version'], 'confirm' => true]];
    $first = $api->handle('POST', [], $openInput, adminCtx($adminActor, $openCid));
    $second = $api->handle('POST', [], $openInput, adminCtx($adminActor, $openCid)); // the double-click
    apiCheck($first['status'] === 200 && $first['body']['data']['status'] === 'OPEN', 'open term -> Open');
    apiCheck($second['status'] === 200 && $second['body']['meta']['idempotent_replay'] === true, 'double-clicked Open replays the first result');
    apiCheck(rows($pdo, "SELECT COUNT(*) FROM academic_term_status_history WHERE to_status = 'OPEN'") === 1
        && rows($pdo, "SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'ACADEMIC_TERM_OPEN'") === 1, 'double-clicked Open made one change and one audit row');
    $t1 = $first['body']['data'];

    $r = $api->handle('POST', [], ['action' => 'update_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'] - 1, 'reason' => 'Stale edit', 'term_name' => 'Renamed']], adminCtx($adminActor));
    apiCheck($r['status'] === 409 && $r['body']['error'] === 'STALE_ROW_VERSION' && str_contains($r['body']['message'], 'Reload'), 'stale edit -> 409');
    $r = $api->handle('POST', [], ['action' => 'update_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'], 'reason' => 'Fix', 'semester_type' => 'Summer']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'TERM_SEMESTER_LOCKED_AFTER_OPEN', 'semester locked once Open (D.2)');
    $r = $api->handle('POST', [], ['action' => 'update_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'], 'reason' => 'Clearer name', 'term_name' => '1st Semester, AY 2301-2302']], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['term_name'] === '1st Semester, AY 2301-2302', 'Open term name editable with a reason');
    $t1 = $r['body']['data'];

    $r = $api->handle('POST', [], ['action' => 'open_term', 'academic_term_id' => $t2['academic_term_id'],
        'data' => ['row_version' => $t2['row_version'], 'confirm' => true]], adminCtx($adminActor));
    $failedChecks = array_values(array_filter($r['body']['details']['checks'] ?? [], fn(array $c): bool => !$c['passed']));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'TERM_OPEN_BLOCKED' && count($failedChecks) === 1
        && $failedChecks[0]['check'] === 'NO_OTHER_OPEN_TERM', 'second Open is refused and names the failed check (J5.44)');

    // ------------------------------------------------------------ G. close
    $blockers->blockers = [['code' => 'PENDING_PAYMENT_VERIFICATION', 'count' => 1, 'message' => 'Synthetic blocker.',
        'items' => [['payment_id' => 990001, 'payment_status' => 'Pending']], 'items_truncated' => false]];
    $r = $api->handle('GET', ['action' => 'closing_readiness', 'academic_term_id' => $t1['academic_term_id']], [], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['ready'] === false && count($r['body']['data']['blockers']) === 1, 'closing summary lists blockers');
    $closeInput = ['action' => 'close_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'], 'reason' => 'Term finished', 'confirm_all_enrolled_assessed' => true]];
    $r = $api->handle('POST', [], $closeInput, adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'TERM_CLOSE_BLOCKED' && ($r['body']['details']['blockers'][0]['code'] ?? '') === 'PENDING_PAYMENT_VERIFICATION',
        'close with a blocker -> 422 with the blocker list');
    $blockers->blockers = [];
    $r = $api->handle('POST', [], ['action' => 'close_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'], 'reason' => 'Term finished']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'ASSESSMENT_CONFIRMATION_REQUIRED', 'close without the assessed confirmation -> 422 (OR-07)');
    $r = $api->handle('POST', [], $closeInput, adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['status'] === 'CLOSED', 'close -> Closed');
    $t1 = $r['body']['data'];
    $r = $api->handle('POST', [], ['action' => 'open_term', 'academic_term_id' => $t1['academic_term_id'],
        'data' => ['row_version' => $t1['row_version'], 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'TERM_REOPEN_NOT_ALLOWED', 'a Closed term cannot be reopened (J5.2)');

    // ------------------------------------------------------------ H. archive term, then the AY (J5.16 + OD-7)
    $r = $api->handle('POST', [], ['action' => 'archive_term', 'academic_term_id' => $t2['academic_term_id'],
        'data' => ['row_version' => $t2['row_version'], 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'REASON_REQUIRED', 'archive without a reason -> 422');
    $r = $api->handle('POST', [], ['action' => 'archive_term', 'academic_term_id' => $t2['academic_term_id'],
        'data' => ['row_version' => $t2['row_version'], 'reason' => 'Not needed', 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['status'] === 'ARCHIVED', 'never-opened term archived (OR-12)');

    $o = $api->handle('GET', ['action' => 'overview'], [], adminCtx($adminActor))['body']['data'];
    apiCheck($o['years'][0]['status'] === 'COMPLETED' && $o['years'][0]['is_current'] === true && $o['years'][0]['can_archive'] === false,
        'Completed year holding the last opened term is current and not archivable');
    $ay1 = $o['years'][0];
    $r = $api->handle('POST', [], ['action' => 'archive_year', 'academic_year_id' => $ay1['academic_year_id'],
        'data' => ['row_version' => $ay1['row_version'], 'reason' => 'Year finished', 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'ACADEMIC_YEAR_IS_CURRENT', 'archiving the current AY -> 422 (J5.16, OD-7)');

    $r = $api->handle('POST', [], ['action' => 'create_year', 'data' => ['ay_code' => '2303-2304', 'start_date' => '2303-06-01', 'end_date' => '2304-05-31']], adminCtx($adminActor));
    $ay2 = $r['body']['data'];
    $r = $api->handle('POST', [], $termInput($ay2['academic_year_id'], '1st', 'First, AY 2303-2304', '2303-06-01', '2303-10-31'), adminCtx($adminActor));
    $t3 = $r['body']['data'];
    $r = $api->handle('POST', [], ['action' => 'open_term', 'academic_term_id' => $t3['academic_term_id'],
        'data' => ['row_version' => $t3['row_version'], 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 200, 'a term in the next year opens');
    $o = $api->handle('GET', ['action' => 'overview'], [], adminCtx($adminActor))['body']['data'];
    $byId = array_column($o['years'], null, 'academic_year_id');
    apiCheck($o['current_academic_year_id'] === $ay2['academic_year_id'] && $byId[$ay1['academic_year_id']]['can_archive'] === true,
        'the earlier Completed year becomes archivable');
    $r = $api->handle('POST', [], ['action' => 'archive_year', 'academic_year_id' => $ay1['academic_year_id'],
        'data' => ['row_version' => $ay1['row_version'], 'reason' => 'Year finished', 'confirm' => true]], adminCtx($adminActor));
    apiCheck($r['status'] === 200 && $r['body']['data']['status'] === 'ARCHIVED', 'archive academic year -> Archived');
    $r = $api->handle('POST', [], ['action' => 'update_year', 'academic_year_id' => $ay1['academic_year_id'],
        'data' => ['row_version' => $r['body']['data']['row_version'], 'reason' => 'x', 'description' => 'x']], adminCtx($adminActor));
    apiCheck($r['status'] === 422 && $r['body']['error'] === 'ACADEMIC_YEAR_READ_ONLY', 'archived year is view-only');

    // ------------------------------------------------------------ I. details and history
    $r = $api->handle('GET', ['action' => 'term', 'academic_term_id' => $t1['academic_term_id']], [], adminCtx($adminActor));
    $h = $r['body']['data']['history'] ?? [];
    apiCheck($r['status'] === 200 && count($h) === 3 && $h[2]['to_status'] === 'CLOSED' && $h[2]['reason'] === 'Term finished'
        && $h[0]['actor_name'] === 'Synthetic Admin', 'details show the permanent status history with names (J5.33)');
    $noNames = new AcademicTermApiController($service, $activity, null);
    $r = $noNames->handle('GET', ['action' => 'term', 'academic_term_id' => $t1['academic_term_id']], [], adminCtx($adminActor));
    apiCheck(($r['body']['data']['history'][0]['actor_name'] ?? '') === 'User #990501', 'history falls back to the user id without a name source');
    $r = $api->handle('GET', ['action' => 'term', 'academic_term_id' => 99999999], [], adminCtx($adminActor));
    apiCheck($r['status'] === 404 && $r['body']['error'] === 'ACADEMIC_TERM_NOT_FOUND', 'unknown term -> 404');
    $r = $api->handle('GET', ['action' => 'term', 'academic_term_id' => 'abc'], [], adminCtx($adminActor));
    apiCheck($r['status'] === 422, 'non-numeric id -> 422');

    // ------------------------------------------------------------ J. no internal text leaks into messages
    foreach ([$yearInput, ['action' => 'archive_term', 'academic_term_id' => 99999999, 'data' => ['row_version' => 1, 'reason' => 'x', 'confirm' => true]]] as $input) {
        $r = $api->handle('POST', [], $input, adminCtx($adminActor));
        apiCheck($r['body']['ok'] === false && $r['body']['message'] !== '' && !preg_match('/SQLSTATE|PDO|academic_terms|Exception/', $r['body']['message']),
            'error message is plain text: ' . $r['body']['error']);
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $testFailed = true;
} finally {
    try {
        $pdo->discardEverything();
    } catch (Throwable) {
    }
}

$afterRows = (int) $probe->query($termRows)->fetchColumn();
$afterOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
$clean = $afterRows === 0 && $afterOutbox === $baselineOutbox;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": term rows $afterRows, outbox $afterOutbox (baseline $baselineOutbox)\n";
if ($testFailed || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Academic Terms API checks on {$identity['db']} ({$identity['version']}), sql_mode "
    . $probe->query('SELECT @@SESSION.sql_mode')->fetchColumn() . ". Everything was rolled back.\n";
