<?php

declare(strict_types=1);

/*
 * FS-T4: AcademicTermService regression against the local dev Payment DB.
 *
 * Owner authorization (2026-11-13): local `pms_payment_db` only, same conditions as FS-T3.
 * Nothing is left behind: every test runs inside ONE outer transaction that is rolled back
 * at the end. The service's own transactions become savepoints inside it (RollbackOnlyPdo),
 * so business rows, status history, and payment_audit_outbox rows are all discarded.
 * The run refuses unless the connection is to pms_payment_db from localhost and the term
 * tables are empty. It aborts if the outer transaction is ever lost.
 *
 * Run:  ACADEMIC_TERM_DEV_DSN="mysql:host=127.0.0.1;port=3307;dbname=pms_payment_db_test;charset=utf8mb4"   (or dbname=pms_payment_db)
 *       ACADEMIC_TERM_DEV_USER=... ACADEMIC_TERM_DEV_PASS=... php tests/payment-academic-term-service-mariadb-regression.php
 */

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/modules/payment/includes/AcademicTermService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingTermActivityReader.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentTermCloseBlockerReader.php';
require_once __DIR__ . '/helpers/academic-term-test-db.php'; // sql_mode helper only (production session mode by default)

const ALLOWED_DBS = ['pms_payment_db', 'pms_payment_db_test']; // local dev DB, or the isolated FS-T4b test DB

/** PDO whose transactions are savepoints inside one outer transaction that is never committed. */
final class RollbackOnlyPdo extends PDO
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
        $this->exec('SAVEPOINT fs_t4_sp' . $this->depth);
        return true;
    }

    public function commit(): bool
    {
        if ($this->depth < 1) throw new PDOException('commit without an open test transaction');
        $this->exec('RELEASE SAVEPOINT fs_t4_sp' . $this->depth);
        $this->depth--;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->depth < 1) throw new PDOException('rollBack without an open test transaction');
        $this->exec('ROLLBACK TO SAVEPOINT fs_t4_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT fs_t4_sp' . $this->depth);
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

final class FakeCloseBlockers implements TermCloseBlockerReader
{
    /** @var list<array{code:string,count:int,message:string}> */
    public array $items = [];

    public function closeBlockers(array $term): array
    {
        return $this->items;
    }
}

// ---------------------------------------------------------------- guards
$dsn = (string) getenv('ACADEMIC_TERM_DEV_DSN');
if ($dsn === '') {
    echo "SKIP: ACADEMIC_TERM_DEV_DSN is not set. No database access was attempted.\n";
    exit(77);
}
if (!preg_match('/dbname=([^;]+)/i', $dsn, $m) || !in_array($m[1], ALLOWED_DBS, true)) {
    fwrite(STDERR, 'REFUSED: DSN must name dbname=' . implode(' or ', ALLOWED_DBS) . ".\n");
    exit(2);
}
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$user = (string) (getenv('ACADEMIC_TERM_DEV_USER') ?: 'root');
$pass = (string) (getenv('ACADEMIC_TERM_DEV_PASS') ?: '');

$probe = new PDO($dsn, $user, $pass, $options);
academicTestApplySession($probe);
$identity = $probe->query('SELECT DATABASE() AS db, USER() AS session_user, VERSION() AS version')->fetch();
$host = substr((string) $identity['session_user'], strrpos((string) $identity['session_user'], '@') + 1);
if (!in_array($identity['db'], ALLOWED_DBS, true) || $identity['db'] !== $m[1] || !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    fwrite(STDERR, "REFUSED: connected to {$identity['db']} as {$identity['session_user']}; only " . implode(' or ', ALLOWED_DBS) . " from localhost is allowed.\n");
    exit(2);
}
$preRows = (int) $probe->query('SELECT (SELECT COUNT(*) FROM academic_years) + (SELECT COUNT(*) FROM academic_terms) + (SELECT COUNT(*) FROM academic_term_status_history)')->fetchColumn();
if ($preRows !== 0) {
    fwrite(STDERR, "REFUSED: term tables already hold $preRows rows. This test runs only against an empty term module.\n");
    exit(2);
}
$baselineOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
$baselineLock = (int) $probe->query('SELECT COUNT(*) FROM academic_calendar_lock')->fetchColumn();

// ---------------------------------------------------------------- helpers
$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException("FAILED: $message");
}

function expectFail(callable $fn, string $class, string $code, string $message): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        check($e instanceof $class && $e->getMessage() === $code,
            "$message (expected $class $code, got " . get_class($e) . ': ' . $e->getMessage() . ')');
        return $e;
    }
    check(false, "$message (no exception)");
    return null;
}

function cid(): string
{
    return CatalogCorrelationId::generate();
}

function assertOuterTransaction(PDO $pdo): void
{
    if ((int) $pdo->query('SELECT @@in_transaction')->fetchColumn() !== 1) {
        throw new RuntimeException('ABORT: the outer test transaction was lost; check the database for leftover rows.');
    }
}

function outboxCount(PDO $pdo, ?string $action = null): int
{
    if ($action === null) return (int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM payment_audit_outbox WHERE action = ?');
    $stmt->execute([$action]);
    return (int) $stmt->fetchColumn();
}

/** @return array<string,mixed>|null */
function outboxRow(PDO $pdo, string $correlationId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM payment_audit_outbox WHERE correlation_id = ?');
    $stmt->execute([$correlationId]);
    return $stmt->fetch() ?: null;
}

function makeService(PDO $pdo, TermCloseBlockerReader $blockers): AcademicTermService
{
    $outbox = new PaymentAuditOutboxService($pdo, null);
    return new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox,
        new BillingTermActivityReader($pdo), $blockers);
}

$admin = ['user_id' => 990101, 'user_name' => 'FS-T4 Test Admin', 'role_key' => 'accounting_admin',
    'permissions' => ['fee.view', 'fee.manage', 'fee.activate', 'academic_term.manage'],
    'ip_address' => '127.0.0.1', 'user_agent' => 'FS-T4 regression'];
// Current permission bundles (PERMISSION_CATALOG.md). None has academic_term.manage.
$denied = [
    'accounting_admin without explicit grant' => ['user_id' => 990102, 'role_key' => 'accounting_admin',
        'permissions' => ['fee.view', 'fee.manage', 'fee.activate', 'report.view', 'report.admin_dashboard.view']],
    'accounting_officer' => ['user_id' => 990103, 'role_key' => 'accounting_officer',
        'permissions' => ['billing.individual.process', 'billing.bulk.create', 'ar.view', 'payment.reconciliation.process']],
    'cashier' => ['user_id' => 990104, 'role_key' => 'cashier', 'permissions' => ['payment.collection', 'payment.school_sales']],
    'mis_admin' => ['user_id' => 990105, 'role_key' => 'mis_admin', 'permissions' => ['payment.permissions.manage', 'payment_users.view']],
    'student' => ['user_id' => 990106, 'role_key' => 'student', 'permissions' => []],
];

$pdo = new RollbackOnlyPdo($dsn, $user, $pass, $options);
academicTestApplySession($pdo);
$blockers = new FakeCloseBlockers();
$svc = makeService($pdo, $blockers);
$report = [];

try {
    // ------------------------------------------------------------ A. authorization (server-side, every write)
    $writes = [
        'createYear' => fn(array $a) => $svc->createYear(cid(), ['ay_code' => '2080-2081', 'start_date' => '2080-06-01', 'end_date' => '2081-05-31'], $a),
        'updateYear' => fn(array $a) => $svc->updateYear(1, cid(), ['row_version' => 1, 'reason' => 'x', 'description' => 'x'], $a),
        'archiveYear' => fn(array $a) => $svc->archiveYear(1, cid(), ['row_version' => 1, 'reason' => 'x', 'confirm' => true], $a),
        'createTerm' => fn(array $a) => $svc->createTerm(cid(), ['academic_year_id' => 1, 'semester_type' => '1st', 'term_name' => 'x', 'start_date' => '2080-06-01', 'end_date' => '2080-10-31'], $a),
        'updateTerm' => fn(array $a) => $svc->updateTerm(1, cid(), ['row_version' => 1, 'reason' => 'x', 'term_name' => 'y'], $a),
        'openTerm' => fn(array $a) => $svc->openTerm(1, cid(), ['row_version' => 1, 'confirm' => true], $a),
        'closeTerm' => fn(array $a) => $svc->closeTerm(1, cid(), ['row_version' => 1, 'reason' => 'x', 'confirm_all_enrolled_assessed' => true], $a),
        'archiveTerm' => fn(array $a) => $svc->archiveTerm(1, cid(), ['row_version' => 1, 'reason' => 'x', 'confirm' => true], $a),
    ];
    $before = outboxCount($pdo);
    foreach ($denied as $label => $actor) {
        foreach ($writes as $method => $call) {
            expectFail(fn() => $call($actor), AcademicTermAuthorizationException::class, 'ACADEMIC_TERM_MANAGE_REQUIRED', "$label denied on $method");
        }
    }
    $noId = $admin;
    unset($noId['user_id']);
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2080-2081', 'start_date' => '2080-06-01', 'end_date' => '2081-05-31'], $noId),
        AcademicTermAuthorizationException::class, 'VALID_ACTOR_REQUIRED', 'actor without a valid user id is denied');
    $deniedAttempts = count($denied) * count($writes) + 1;
    check(outboxCount($pdo) - $before === $deniedAttempts, "every denied attempt is audited ($deniedAttempts rows)");
    check(outboxCount($pdo, 'ACADEMIC_TERM_OPEN_DENIED') === count($denied), 'denied open attempts carry the _DENIED action');
    check((int) $pdo->query('SELECT COUNT(*) FROM academic_years')->fetchColumn() === 0, 'denied attempts change nothing');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ B. academic years
    $c = cid();
    $res = $svc->createYear($c, ['ay_code' => '2091-2092', 'start_date' => '2091-06-01', 'end_date' => '2092-05-31', 'description' => 'FS-T4 fixture'], $admin);
    $ay1 = $res['result'];
    check($ay1['status'] === 'UPCOMING' && $ay1['row_version'] === 1 && $ay1['term_count'] === 0, 'new AY is Upcoming with no terms (J5.13, OR-04)');
    $row = outboxRow($pdo, $c);
    check($row !== null && $row['action'] === 'ACADEMIC_YEAR_CREATE' && (int) $row['entity_id'] === $ay1['academic_year_id'], 'AY create writes one audit row in the same transaction');
    check($row['delivery_status'] === 'Pending' && $res['audit_status'] === 'pending', 'audit stays Pending without a Core writer');
    $replay = $svc->createYear($c, ['ay_code' => '2091-2092', 'start_date' => '2091-06-01', 'end_date' => '2092-05-31', 'description' => 'FS-T4 fixture'], $admin);
    check($replay['idempotent_replay'] === true && (int) $pdo->query("SELECT COUNT(*) FROM academic_years WHERE ay_code = '2091-2092'")->fetchColumn() === 1, 'same correlation id and request replays without a second row');
    expectFail(fn() => $svc->createYear($c, ['ay_code' => '2095-2096', 'start_date' => '2095-06-01', 'end_date' => '2096-05-31'], $admin),
        CatalogCorrelationConflictException::class, 'CORRELATION_ID_CONFLICT', 'same correlation id with a different request conflicts');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2091-2092', 'start_date' => '2093-06-01', 'end_date' => '2094-05-31'], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_ALREADY_EXISTS', 'duplicate AY code rejected (J5.13)');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2092-2093', 'start_date' => '2092-05-31', 'end_date' => '2093-05-31'], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_DATES_OVERLAP', 'AY same-day overlap rejected (J5.19, OR-08)');
    $ay2 = $svc->createYear(cid(), ['ay_code' => '2092-2093', 'start_date' => '2092-06-01', 'end_date' => '2093-05-31'], $admin)['result'];
    check($ay2['status'] === 'UPCOMING', 'adjacent next-day AY accepted (OR-08)');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2097-2098', 'start_date' => '2097-06-01', 'end_date' => '2097-06-01'], $admin),
        AcademicTermValidationException::class, 'END_DATE_MUST_BE_AFTER_START_DATE', 'AY end equal to start rejected (J5.19)');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2097-2098', 'start_date' => '2097-02-30', 'end_date' => '2098-05-31'], $admin),
        AcademicTermValidationException::class, 'INVALID_START_DATE', 'impossible calendar date rejected');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2097/2098', 'start_date' => '2097-06-01', 'end_date' => '2098-05-31'], $admin),
        AcademicTermValidationException::class, 'INVALID_AY_CODE', 'AY code format enforced');
    expectFail(fn() => $svc->createYear(cid(), ['ay_code' => '2097-2098', 'start_date' => '2097-06-01', 'end_date' => '2098-05-31', 'archived_at' => '2000-01-01'], $admin),
        AcademicTermValidationException::class, 'UNKNOWN_FIELDS', 'client cannot set server-controlled fields');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ C. term creation
    $c = cid();
    $t1 = $svc->createTerm($c, ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => '1st', 'term_name' => '1st Semester 2091-2092',
        'start_date' => '2091-06-01', 'end_date' => '2091-10-31'], $admin)['result'];
    check($t1['status'] === 'UPCOMING' && $t1['row_version'] === 1, 'new term starts Upcoming (OR-01)');
    $hist = $svc->statusHistory($t1['academic_term_id']);
    check(count($hist) === 1 && $hist[0]['from_status'] === null && $hist[0]['to_status'] === 'UPCOMING' && $hist[0]['correlation_id'] === $c, 'creation recorded in status history with the request correlation id (J5.33)');
    $t2 = $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => '2nd', 'term_name' => '2nd Semester 2091-2092',
        'start_date' => '2091-11-01', 'end_date' => '2092-03-31'], $admin)['result'];
    check($t2['status'] === 'UPCOMING', 'second Upcoming term allowed; next-day start is adjacent (OR-01, OR-08)');
    $e = expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => 'Summer', 'term_name' => 'Summer',
        'start_date' => '2092-03-31', 'end_date' => '2092-05-31'], $admin), AcademicTermValidationException::class, 'TERM_DATES_OVERLAP', 'same-day overlap rejected (J5.38, OR-08)');
    check(($e->details['conflicting_terms'][0]['academic_term_id'] ?? null) === $t2['academic_term_id'], 'overlap error names the conflicting term (J5.44)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => 'Summer', 'term_name' => 'Summer',
        'start_date' => '2092-04-01', 'end_date' => '2092-06-15'], $admin), AcademicTermValidationException::class, 'TERM_OUTSIDE_ACADEMIC_YEAR', 'term outside its AY rejected (J5.20)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => 'Summer', 'term_name' => 'One day',
        'start_date' => '2092-04-01', 'end_date' => '2092-04-01'], $admin), AcademicTermValidationException::class, 'END_DATE_MUST_BE_AFTER_START_DATE', 'term end equal to start rejected (J5.20)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Again',
        'start_date' => '2092-04-01', 'end_date' => '2092-05-31'], $admin), AcademicTermValidationException::class, 'TERM_ALREADY_EXISTS', 'duplicate AY + semester rejected (J5.9)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => 999999999, 'semester_type' => 'Summer', 'term_name' => 'x',
        'start_date' => '2092-04-01', 'end_date' => '2092-05-31'], $admin), AcademicTermNotFoundException::class, 'ACADEMIC_YEAR_NOT_FOUND', 'missing AY rejected');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => '3rd', 'term_name' => 'x',
        'start_date' => '2092-04-01', 'end_date' => '2092-05-31'], $admin), AcademicTermValidationException::class, 'INVALID_SEMESTER_TYPE', 'semester type limited to 1st, 2nd, Summer (J5.12)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => 'Summer', 'term_name' => '   ',
        'start_date' => '2092-04-01', 'end_date' => '2092-05-31'], $admin), AcademicTermValidationException::class, 'INVALID_TERM_NAME', 'Term Name required (OR-10c)');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ D. editing Upcoming terms and years
    $t1 = $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Use the official name', 'term_name' => 'First Semester 2091-2092'], $admin)['result'];
    check($t1['term_name'] === 'First Semester 2091-2092' && $t1['row_version'] === 2, 'Upcoming term name edited; row_version increments');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => 2, 'term_name' => 'No reason'], $admin),
        AcademicTermValidationException::class, 'REASON_REQUIRED', 'edit without a reason rejected (J5.21, J5.37)');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'term_name' => 'Stale'], $admin),
        AcademicTermConflictException::class, 'STALE_ROW_VERSION', 'stale row_version rejected');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => 2, 'reason' => 'x', 'term_name' => 'First Semester 2091-2092'], $admin),
        AcademicTermValidationException::class, 'NO_CHANGES', 'edit with no change rejected');
    expectFail(fn() => $svc->updateTerm($t2['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'semester_type' => '1st'], $admin),
        AcademicTermValidationException::class, 'TERM_ALREADY_EXISTS', 'semester correction rechecks uniqueness (OR-14)');
    $t2 = $svc->updateTerm($t2['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Created with the wrong type', 'semester_type' => 'Summer'], $admin)['result'];
    check($t2['semester_type'] === 'Summer', 'semester type corrected while Upcoming (OR-14)');
    $t4 = $svc->createTerm(cid(), ['academic_year_id' => $ay2['academic_year_id'], 'semester_type' => '2nd', 'term_name' => 'Misfiled 2nd Semester',
        'start_date' => '2092-11-01', 'end_date' => '2093-03-31'], $admin)['result'];
    expectFail(fn() => $svc->updateTerm($t4['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'academic_year_id' => $ay1['academic_year_id']], $admin),
        AcademicTermValidationException::class, 'TERM_OUTSIDE_ACADEMIC_YEAR', 'AY change with dates outside the new AY rejected (OR-05, J5.20)');
    $t4 = $svc->updateTerm($t4['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Belongs to the earlier AY', 'academic_year_id' => $ay1['academic_year_id'],
        'start_date' => '2092-04-01', 'end_date' => '2092-05-31'], $admin)['result'];
    check($t4['academic_year_id'] === $ay1['academic_year_id'] && $t4['ay_code'] === '2091-2092', 'AY association corrected while Upcoming (OR-05)');
    $audit = outboxRow($pdo, (string) $pdo->query("SELECT correlation_id FROM payment_audit_outbox WHERE action = 'ACADEMIC_TERM_UPDATE' ORDER BY audit_outbox_id DESC LIMIT 1")->fetchColumn());
    $beforeState = json_decode((string) $audit['before_state'], true);
    $afterState = json_decode((string) $audit['after_state'], true);
    check((int) $beforeState['academic_year_id'] === $ay2['academic_year_id'] && (int) $afterState['academic_year_id'] === $ay1['academic_year_id']
        && $afterState['reason'] === 'Belongs to the earlier AY', 'edit audit keeps previous and new values and the reason (D.9)');
    expectFail(fn() => $svc->updateYear($ay1['academic_year_id'], cid(), ['row_version' => 1, 'reason' => 'Shorten', 'end_date' => '2092-04-30'], $admin),
        AcademicTermValidationException::class, 'TERM_OUTSIDE_ACADEMIC_YEAR', 'AY date edit that would leave a term outside is rejected (J5.19)');
    $ay2 = $svc->updateYear($ay2['academic_year_id'], cid(), ['row_version' => 1, 'reason' => 'Typo in label', 'ay_code' => '2093-2094',
        'start_date' => '2093-06-01', 'end_date' => '2094-05-31'], $admin)['result'];
    check($ay2['ay_code'] === '2093-2094' && $ay2['row_version'] === 2, 'Upcoming AY label and dates editable (OR-04)');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ E. opening
    $rejectedBefore = outboxCount($pdo, 'ACADEMIC_TERM_OPEN_REJECTED');
    expectFail(fn() => $svc->openTerm($t1['academic_term_id'], cid(), ['row_version' => 2], $admin),
        AcademicTermValidationException::class, 'OPEN_CONFIRMATION_REQUIRED', 'open needs explicit confirmation (J5.43)');
    $readiness = $svc->openingReadiness($t1['academic_term_id']);
    check($readiness['ready'] === true && count($readiness['checks']) === 5, 'opening summary lists every check and is ready (J5.43, D.8)');
    $c = cid();
    $t1 = $svc->openTerm($t1['academic_term_id'], $c, ['row_version' => 2, 'confirm' => true], $admin)['result'];
    check($t1['status'] === 'OPEN' && $t1['opened_by'] === 990101 && $t1['opened_at'] !== null, 'term opened by Accounting Admin (J5.41)');
    // One clock (owner decision 2026-11-13): the Payment session runs at +08:00, and opened_at
    // (DATETIME, written with NOW()) agrees with created_at (TIMESTAMP default) and with NOW().
    check($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() === '+08:00', 'test session runs at time_zone +08:00');
    $clock = $pdo->query('SELECT TIMESTAMPDIFF(SECOND, created_at, opened_at) AS since_created,
                                 ABS(TIMESTAMPDIFF(SECOND, opened_at, NOW())) AS from_now
                          FROM academic_terms WHERE academic_term_id = ' . (int) $t1['academic_term_id'])->fetch();
    check((int) $clock['since_created'] >= 0 && (int) $clock['since_created'] < 600 && (int) $clock['from_now'] < 600,
        "opened_at uses the same Manila clock as created_at and NOW() (gap {$clock['since_created']}s)");
    check($svc->year($ay1['academic_year_id'])['status'] === 'ACTIVE', 'AY becomes Active once a term opens (OR-13)');
    $hist = $svc->statusHistory($t1['academic_term_id']);
    check(end($hist)['from_status'] === 'UPCOMING' && end($hist)['to_status'] === 'OPEN' && end($hist)['correlation_id'] === $c, 'open recorded in status history');
    $t4Before = $svc->term($t4['academic_term_id']);
    $e = expectFail(fn() => $svc->openTerm($t4['academic_term_id'], cid(), ['row_version' => $t4Before['row_version'], 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_OPEN_BLOCKED', 'second Open term rejected (J5.7, J5.41)');
    $failedChecks = array_values(array_filter($e->details['checks'], fn($c) => !$c['passed']));
    check(count($failedChecks) === 1 && $failedChecks[0]['check'] === 'NO_OTHER_OPEN_TERM'
        && $failedChecks[0]['details']['open_terms'][0]['academic_term_id'] === $t1['academic_term_id'], 'blocked open names the term that is already Open (J5.44)');
    $t4After = $svc->term($t4['academic_term_id']);
    check($t4After['status'] === 'UPCOMING' && $t4After['row_version'] === $t4Before['row_version'], 'failed open makes no partial change (J5.44)');
    check(outboxCount($pdo, 'ACADEMIC_TERM_OPEN_REJECTED') - $rejectedBefore === 2, 'failed open attempts are audited (D.9)');
    expectFail(fn() => $svc->openTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_ALREADY_OPEN', 'opening an Open term rejected');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ F. editing an Open term and an Active AY
    $t1 = $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'Clarify', 'description' => 'Regular semester'], $admin)['result'];
    check($t1['description'] === 'Regular semester', 'Open term description editable (J5.37, J5.40)');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x', 'academic_year_id' => $ay2['academic_year_id']], $admin),
        AcademicTermValidationException::class, 'TERM_ACADEMIC_YEAR_LOCKED_AFTER_OPEN', 'AY of an Open term cannot change (OR-05)');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x', 'semester_type' => 'Summer'], $admin),
        AcademicTermValidationException::class, 'TERM_SEMESTER_LOCKED_AFTER_OPEN', 'semester of an Open term cannot change (OR-14)');
    $t1 = $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'Calendar moved', 'end_date' => '2091-10-30'], $admin)['result'];
    check($t1['end_date'] === '2091-10-30', 'Open term dates editable while no billing exists (J5.39)');
    $ay1 = $svc->year($ay1['academic_year_id']);
    expectFail(fn() => $svc->updateYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'x', 'ay_code' => '2090-2091'], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_LABEL_LOCKED', 'Active AY label locked (OR-04)');
    $ay1 = $svc->updateYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'School calendar', 'end_date' => '2092-05-31', 'start_date' => '2091-05-25'], $admin)['result'];
    check($ay1['start_date'] === '2091-05-25', 'Active AY dates editable while every term stays inside (OR-04)');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ G. financial date lock against real billing (read only)
    $realActivity = (new BillingTermActivityReader($pdo))->hasFinancialActivity('2026-2027', '1st');
    $report[] = 'BillingTermActivityReader(2026-2027, 1st) = ' . ($realActivity ? 'true' : 'false');
    check((new BillingTermActivityReader($pdo))->hasFinancialActivity('2091-2092', '1st') === false, 'no billing for a future AY means no activity');
    if ($realActivity) {
        $ayReal = $svc->createYear(cid(), ['ay_code' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-05-31'], $admin)['result'];
        $tReal = $svc->createTerm(cid(), ['academic_year_id' => $ayReal['academic_year_id'], 'semester_type' => '1st', 'term_name' => '1st Semester 2026-2027',
            'start_date' => '2026-06-01', 'end_date' => '2026-10-31'], $admin)['result'];
        expectFail(fn() => $svc->updateTerm($tReal['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'end_date' => '2026-10-30'], $admin),
            AcademicTermValidationException::class, 'TERM_DATES_LOCKED_BY_FINANCIAL_ACTIVITY', 'existing billing locks term dates (J5.39, OR-09)');
        expectFail(fn() => $svc->updateTerm($tReal['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'semester_type' => '2nd'], $admin),
            AcademicTermValidationException::class, 'TERM_KEY_LOCKED_BY_FINANCIAL_ACTIVITY', 'existing billing locks the AY/semester association');
        expectFail(fn() => $svc->updateYear($ayReal['academic_year_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'ay_code' => '2025-2026'], $admin),
            AcademicTermValidationException::class, 'ACADEMIC_YEAR_LABEL_LOCKED_BY_FINANCIAL_ACTIVITY', 'existing billing locks the AY label');
        $tReal = $svc->updateTerm($tReal['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Display label', 'term_name' => 'First Semester 2026-2027'], $admin)['result'];
        check($tReal['term_name'] === 'First Semester 2026-2027', 'billing does not lock the Term Name (D.7)');
        $realBlockers = (new PaymentTermCloseBlockerReader($pdo))->closeBlockers($tReal);
        foreach ($realBlockers as $b) {
            check(isset($b['code'], $b['count'], $b['message'], $b['items']) && $b['count'] > 0
                && count($b['items']) === min($b['count'], PaymentTermCloseBlockerReader::ITEM_LIMIT)
                && $b['items_truncated'] === ($b['count'] > PaymentTermCloseBlockerReader::ITEM_LIMIT), "real blocker {$b['code']} names its records");
        }
        $report[] = 'PaymentTermCloseBlockerReader(2026-2027 1st, 2026-06-01..2026-10-31) = '
            . ($realBlockers === [] ? 'no blockers' : implode(', ', array_map(fn($b) => $b['code'] . ':' . $b['count'], $realBlockers)));
    } else {
        $report[] = 'Real-billing date-lock checks SKIPPED: no billing row for 2026-2027 1st.';
    }
    // I2: concerns that cannot be placed in any term (no payment, missing payment, or payment without billing)
    // block every term, and each one is named. Independent query, read only.
    $unplacedRows = $pdo->query(
        "SELECT c.concern_id, c.verification_status FROM payment_concerns c
         LEFT JOIN payments p ON p.payment_id = c.payment_id
         LEFT JOIN billing b ON b.billing_id = p.billing_id
         WHERE b.billing_id IS NULL
           AND (c.verification_status IN ('Pending', 'On Hold')
                OR (c.verification_status = 'Rejected' AND (c.remarks IS NULL OR c.remarks NOT LIKE '%[Review]%')))
         ORDER BY c.concern_id"
    )->fetchAll();
    $futureBlockers = (new PaymentTermCloseBlockerReader($pdo))->closeBlockers($t1 + ['ay_code' => '2091-2092']);
    if ($unplacedRows === []) {
        check($futureBlockers === [], 'a future term has no blockers when every concern is placed');
    } else {
        check(count($futureBlockers) === 1 && $futureBlockers[0]['code'] === 'UNPLACED_PAYMENT_CONCERNS'
            && $futureBlockers[0]['count'] === count($unplacedRows), 'a future term is blocked only by unplaced concerns (I2)');
        check(array_column($futureBlockers[0]['items'], 'concern_id') === array_map('intval', array_column($unplacedRows, 'concern_id')),
            'the blocker names each unplaced concern (I2)');
        foreach ($futureBlockers[0]['items'] as $item) {
            check(in_array($item['link_problem'], ['NO_PAYMENT', 'PAYMENT_NOT_FOUND', 'PAYMENT_WITHOUT_BILLING'], true)
                && $item['issue'] === ($item['verification_status'] === 'Rejected' ? 'REJECTED_WITHOUT_REASON' : 'AWAITING_DECISION'),
                "concern {$item['concern_id']} states why it blocks (I2, J5.26)");
        }
    }
    $report[] = 'Unplaced payment concerns (block every term): ' . count($unplacedRows) . ' — ids '
        . implode(', ', array_column($unplacedRows, 'concern_id')) . '; statuses '
        . implode(', ', array_column($unplacedRows, 'verification_status'));
    // FS-06 boundary: the term service itself never queries billing, payment, concern, or reconciliation tables.
    $serviceSource = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/AcademicTermService.php');
    check(preg_match('/\b(FROM|JOIN|INTO|UPDATE)\s+(payments|payment_concerns|bank_statement_rows|bank_statements|billing|billing_items|payment_allocations)\b/i', $serviceSource) === 0,
        'AcademicTermService has no SQL on billing, payment, concern, or reconciliation tables (FS-06)');
    check(!class_exists('AcademicTermServiceProbe') && !str_contains($serviceSource, 'PaymentTermCloseBlockerReader')
        && !str_contains($serviceSource, 'BillingTermActivityReader'), 'AcademicTermService depends only on the reader interfaces');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ G2. synthetic Payment fixtures (isolated test DB only)
    // Exercises I1, I2, I4 and J5.26 with known rows. The TEST inserts these rows, never the service,
    // and they are rolled back with everything else. Skipped on pms_payment_db.
    if ($identity['db'] === 'pms_payment_db_test') {
        $ins = function (string $sql, array $params) use ($pdo): int {
            $pdo->prepare($sql)->execute($params);
            return (int) $pdo->lastInsertId();
        };
        $student = $ins("INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990301, 'TEST-FS-T4-0001', 'Synthetic Test Student', 'TEST', '1')", []);
        $bill = $ins("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, 'Assessment', '2201-2202', '1st', 100.00)", [$student]);
        $payment = "INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, payment_status, payment_date)
                    VALUES (?, ?, 'Walk-in', 'Walk-in', 10.00, 'Cash', ?, '2201-07-01')";
        $p1 = $ins($payment, [$student, $bill, 'Pending']);
        $p2 = $ins($payment, [$student, $bill, 'Verified']);
        $concern = "INSERT INTO payment_concerns (student_id, payment_id, receipt_path, verification_status, remarks) VALUES (?, ?, 'test/receipt.png', ?, ?)";
        $c1 = $ins($concern, [$student, $p1, 'Pending', '[Test] awaiting']);
        $ins($concern, [$student, $p2, 'Rejected', "[Test] x\n[Review] Amount does not match"]);
        $c3 = $ins($concern, [$student, $p2, 'Rejected', '[Test] no review reason']);
        $c4 = $ins($concern, [$student, null, 'Pending', '[Test] no payment']);
        $c5 = $ins($concern, [$student, null, 'Rejected', null]);
        $ins($concern, [$student, null, 'Verified', '[Test] done']);
        $statement = "INSERT INTO bank_statements (source_bank, filename, file_hash, uploaded_by, status) VALUES ('TEST', ?, ?, 990301, ?)";
        $s1 = $ins($statement, ['processed.csv', str_repeat('a', 64), 'Processed']);
        $s2 = $ins($statement, ['pending.csv', str_repeat('b', 64), 'Pending']);
        $row = 'INSERT INTO bank_statement_rows (statement_id, transaction_date, amount, status) VALUES (?, ?, 10.00, ?)';
        $r1 = $ins($row, [$s1, '2201-07-01', 'Unmatched']);
        $ins($row, [$s1, '2201-07-02', 'Matched']);
        $ins($row, [$s1, '2202-07-01', 'Unmatched']);
        $r4 = $ins($row, [$s2, '2201-08-01', 'Matched']);

        $realSvc = new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, new PaymentAuditOutboxService($pdo, null)),
            new PaymentAuditOutboxService($pdo, null), new BillingTermActivityReader($pdo), new PaymentTermCloseBlockerReader($pdo));
        $fy = $realSvc->createYear(cid(), ['ay_code' => '2201-2202', 'start_date' => '2201-06-01', 'end_date' => '2202-05-31'], $admin)['result'];
        $ft = $realSvc->createTerm(cid(), ['academic_year_id' => $fy['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Fixture term',
            'start_date' => '2201-06-01', 'end_date' => '2201-10-31'], $admin)['result'];

        $byCode = [];
        foreach ($realSvc->closingReadiness($ft['academic_term_id'])['blockers'] as $b) $byCode[$b['code']] = $b;
        check(array_keys($byCode) === ['PENDING_PAYMENT_VERIFICATION', 'UNRESOLVED_PAYMENT_CONCERNS', 'UNPLACED_PAYMENT_CONCERNS', 'UNFINISHED_RECONCILIATION'],
            'fixture term has exactly the four expected blocker types');
        check(array_column($byCode['PENDING_PAYMENT_VERIFICATION']['items'], 'payment_id') === [$p1], 'pending verification names the pending payment only (J5.25)');
        check(array_map(fn($i) => [$i['concern_id'], $i['issue']], $byCode['UNRESOLVED_PAYMENT_CONCERNS']['items'])
            === [[$c1, 'AWAITING_DECISION'], [$c3, 'REJECTED_WITHOUT_REASON']], 'term concerns: awaiting decision and rejected without reason; reasoned rejection excluded (J5.26)');
        check(array_map(fn($i) => [$i['concern_id'], $i['issue'], $i['link_problem']], $byCode['UNPLACED_PAYMENT_CONCERNS']['items'])
            === [[$c4, 'AWAITING_DECISION', 'NO_PAYMENT'], [$c5, 'REJECTED_WITHOUT_REASON', 'NO_PAYMENT']], 'unplaced concerns are each named; Verified excluded (I2)');
        check(array_map(fn($i) => [$i['bank_row_id'], $i['issue']], $byCode['UNFINISHED_RECONCILIATION']['items'])
            === [[$r1, 'UNMATCHED'], [$r4, 'STATEMENT_PENDING']], 'reconciliation: unmatched row in term and row of a Pending statement; matched and out-of-term rows excluded (I1)');

        $oy = $realSvc->createYear(cid(), ['ay_code' => '2203-2204', 'start_date' => '2203-06-01', 'end_date' => '2204-05-31'], $admin)['result'];
        $ot = $realSvc->createTerm(cid(), ['academic_year_id' => $oy['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Other term',
            'start_date' => '2203-06-01', 'end_date' => '2203-10-31'], $admin)['result'];
        $other = $realSvc->closingReadiness($ot['academic_term_id'])['blockers'];
        check(count($other) === 1 && $other[0]['code'] === 'UNPLACED_PAYMENT_CONCERNS' && array_column($other[0]['items'], 'concern_id') === [$c4, $c5],
            'an unrelated term is blocked only by the unplaced concerns; no term is inferred from dates (I2)');

        expectFail(fn() => $realSvc->updateTerm($ft['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'end_date' => '2201-10-30'], $admin),
            AcademicTermValidationException::class, 'TERM_DATES_LOCKED_BY_FINANCIAL_ACTIVITY', 'fixture billing locks term dates (I4)');
        expectFail(fn() => $realSvc->updateTerm($ft['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'semester_type' => '2nd'], $admin),
            AcademicTermValidationException::class, 'TERM_KEY_LOCKED_BY_FINANCIAL_ACTIVITY', 'fixture billing locks the semester (I4)');
        expectFail(fn() => $realSvc->updateTerm($ft['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'academic_year_id' => $oy['academic_year_id'],
            'start_date' => '2203-11-01', 'end_date' => '2204-03-31'], $admin), AcademicTermValidationException::class, 'TERM_DATES_LOCKED_BY_FINANCIAL_ACTIVITY', 'fixture billing locks the AY association (I4)');
        expectFail(fn() => $realSvc->updateYear($fy['academic_year_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'ay_code' => '2200-2201',
            'start_date' => '2200-06-01', 'end_date' => '2201-05-31'], $admin), AcademicTermValidationException::class, 'ACADEMIC_YEAR_LABEL_LOCKED_BY_FINANCIAL_ACTIVITY', 'fixture billing locks the AY label (I4)');
        $renamed = $realSvc->updateTerm($ft['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Label', 'term_name' => 'Fixture term renamed'], $admin)['result'];
        check($renamed['term_name'] === 'Fixture term renamed', 'Term Name stays editable with billing (D.7)');
        $report[] = 'Synthetic Payment fixtures (test DB, rolled back): blockers and I4 locks verified';
        assertOuterTransaction($pdo);
    }

    // ------------------------------------------------------------ H. closing
    expectFail(fn() => $svc->closeTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'End of term'], $admin),
        AcademicTermValidationException::class, 'ASSESSMENT_CONFIRMATION_REQUIRED', 'close needs the OR-07 assessment confirmation');
    expectFail(fn() => $svc->closeTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'confirm_all_enrolled_assessed' => true], $admin),
        AcademicTermValidationException::class, 'REASON_REQUIRED', 'close needs a reason (J5.24)');
    expectFail(fn() => $svc->closeTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x', 'confirm_all_enrolled_assessed' => 'yes'], $admin),
        AcademicTermValidationException::class, 'ASSESSMENT_CONFIRMATION_REQUIRED', 'confirmation must be boolean true');
    $closeRejected = outboxCount($pdo, 'ACADEMIC_TERM_CLOSE_REJECTED');
    $blockers->items = [['code' => 'PENDING_PAYMENT_VERIFICATION', 'count' => 2, 'message' => 'Some payments for this term are still waiting for verification.', 'items' => [['payment_id' => 1], ['payment_id' => 2]], 'items_truncated' => false]];
    $e = expectFail(fn() => $svc->closeTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'End of term', 'confirm_all_enrolled_assessed' => true], $admin),
        AcademicTermValidationException::class, 'TERM_CLOSE_BLOCKED', 'critical blocker prevents closing (J5.25, J5.26)');
    check($e->details['blockers'][0]['code'] === 'PENDING_PAYMENT_VERIFICATION', 'blocked close names the blocker');
    check($svc->term($t1['academic_term_id'])['status'] === 'OPEN', 'blocked close changes nothing');
    check(outboxCount($pdo, 'ACADEMIC_TERM_CLOSE_REJECTED') - $closeRejected === 1, 'blocked close is audited (D.9)');
    $blockers->items = [];
    $c = cid();
    $t1 = $svc->closeTerm($t1['academic_term_id'], $c, ['row_version' => $t1['row_version'], 'reason' => 'End of term', 'confirm_all_enrolled_assessed' => true], $admin)['result'];
    check($t1['status'] === 'CLOSED' && $t1['close_reason'] === 'End of term' && $t1['not_assessed_confirmed'] === 1, 'term closed with reason and the OR-07 confirmation stored');
    $hist = $svc->statusHistory($t1['academic_term_id']);
    check(end($hist)['to_status'] === 'CLOSED' && end($hist)['reason'] === 'End of term', 'close recorded in status history with reason');
    $after = json_decode((string) outboxRow($pdo, $c)['after_state'], true);
    check($after['all_enrolled_assessed_confirmed'] === true, 'assessment confirmation is in the audit row (OR-07)');
    expectFail(fn() => $svc->openTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_REOPEN_NOT_ALLOWED', 'reopen rejected (J5.2, J5.31)');
    expectFail(fn() => $svc->updateTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x', 'term_name' => 'x'], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_TERM_READ_ONLY', 'Closed term is View-Only (J5.32)');
    $t4 = $svc->term($t4['academic_term_id']);
    expectFail(fn() => $svc->closeTerm($t4['academic_term_id'], cid(), ['row_version' => $t4['row_version'], 'reason' => 'x', 'confirm_all_enrolled_assessed' => true], $admin),
        AcademicTermValidationException::class, 'TERM_NOT_OPEN', 'closing an Upcoming term rejected');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ I. archiving terms
    $t4 = $svc->openTerm($t4['academic_term_id'], cid(), ['row_version' => $t4['row_version'], 'confirm' => true], $admin)['result'];
    check($t4['status'] === 'OPEN', 'next term opens once the previous one is closed');
    expectFail(fn() => $svc->archiveTerm($t4['academic_term_id'], cid(), ['row_version' => $t4['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_MUST_BE_CLOSED_BEFORE_ARCHIVE', 'Open term cannot be archived (J5.28)');
    expectFail(fn() => $svc->archiveTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x'], $admin),
        AcademicTermValidationException::class, 'CONFIRMATION_REQUIRED', 'archive needs confirmation');
    $t1 = $svc->archiveTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'Term finished', 'confirm' => true], $admin)['result'];
    check($t1['status'] === 'ARCHIVED' && $t1['archive_reason'] === 'Term finished' && $t1['closed_at'] !== null, 'Closed term archived; close data preserved (J5.28, J5.31)');
    expectFail(fn() => $svc->archiveTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_ALREADY_ARCHIVED', 'archiving twice rejected');
    expectFail(fn() => $svc->openTerm($t1['academic_term_id'], cid(), ['row_version' => $t1['row_version'], 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'TERM_RESTORE_NOT_ALLOWED', 'restore of an Archived term rejected (J5.29)');
    $t2 = $svc->term($t2['academic_term_id']);
    $t2 = $svc->archiveTerm($t2['academic_term_id'], cid(), ['row_version' => $t2['row_version'], 'reason' => 'Created by mistake', 'confirm' => true], $admin)['result'];
    check($t2['status'] === 'ARCHIVED' && $t2['opened_at'] === null, 'never-opened Upcoming term archived (OR-12)');
    $hist = $svc->statusHistory($t2['academic_term_id']);
    check(end($hist)['from_status'] === 'UPCOMING' && end($hist)['to_status'] === 'ARCHIVED', 'Upcoming to Archived recorded in history');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Reuse slot',
        'start_date' => '2091-05-25', 'end_date' => '2091-05-31'], $admin), AcademicTermValidationException::class, 'TERM_ALREADY_EXISTS', 'AY + semester of an Archived term is never reused (J5.9)');
    $t4 = $svc->term($t4['academic_term_id']);
    $e = expectFail(fn() => $svc->updateTerm($t4['academic_term_id'], cid(), ['row_version' => $t4['row_version'], 'reason' => 'x', 'start_date' => '2092-03-31'], $admin),
        AcademicTermValidationException::class, 'TERM_DATES_OVERLAP', 'overlap is checked against Archived terms too (J5.38)');
    check(($e->details['conflicting_terms'][0]['status'] ?? null) === 'ARCHIVED', 'overlap names the Archived term');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ J. academic year completion and archiving
    $ay1 = $svc->year($ay1['academic_year_id']);
    $yearRejected = outboxCount($pdo, 'ACADEMIC_YEAR_ARCHIVE_REJECTED');
    $e = expectFail(fn() => $svc->archiveYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_HAS_UNFINISHED_TERMS', 'AY with an Open term cannot be archived (J5.16)');
    check(($e->details['terms'][0]['academic_term_id'] ?? null) === $t4['academic_term_id'], 'blocked AY archive names the unfinished term');
    check(outboxCount($pdo, 'ACADEMIC_YEAR_ARCHIVE_REJECTED') - $yearRejected === 1, 'blocked AY archive is audited');
    $t4 = $svc->closeTerm($t4['academic_term_id'], cid(), ['row_version' => $t4['row_version'], 'reason' => 'End of term', 'confirm_all_enrolled_assessed' => true], $admin)['result'];
    $ay1 = $svc->year($ay1['academic_year_id']);
    check($ay1['status'] === 'COMPLETED', 'AY is Completed when every term is Closed or Archived (OR-04)');
    expectFail(fn() => $svc->createTerm(cid(), ['academic_year_id' => $ay1['academic_year_id'], 'semester_type' => 'Summer', 'term_name' => 'Late',
        'start_date' => '2091-05-25', 'end_date' => '2091-05-31'], $admin), AcademicTermValidationException::class, 'ACADEMIC_YEAR_CLOSED_FOR_NEW_TERMS', 'Completed AY accepts no new term (OR-04)');
    expectFail(fn() => $svc->updateYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'x', 'description' => 'x'], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_READ_ONLY', 'Completed AY is View-Only (OR-04)');
    expectFail(fn() => $svc->archiveYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'REASON_REQUIRED', 'AY archive needs a reason (J5.14)');
    // J5.16 + OD-7 (added FS-T5b): no term is Open and ay1 holds the most recently opened term, so ay1 is
    // the current operational AY and cannot be archived yet.
    check($svc->currentAcademicYearId() === $ay1['academic_year_id'], 'with no Open term, the AY of the most recently opened term is current (OD-7)');
    $currentRejected = outboxCount($pdo, 'ACADEMIC_YEAR_ARCHIVE_REJECTED');
    expectFail(fn() => $svc->archiveYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_IS_CURRENT', 'the current AY cannot be archived even when Completed (J5.16)');
    check(outboxCount($pdo, 'ACADEMIC_YEAR_ARCHIVE_REJECTED') - $currentRejected === 1, 'blocked current-AY archive is audited');
    check($svc->year($ay1['academic_year_id'])['archived_at'] === null, 'blocked current-AY archive changes nothing');
    // Opening a term in another AY makes that AY current; ay1 can then be archived.
    $ayNext = $svc->createYear(cid(), ['ay_code' => '2105-2106', 'start_date' => '2105-06-01', 'end_date' => '2106-05-31'], $admin)['result'];
    $tNext = $svc->createTerm(cid(), ['academic_year_id' => $ayNext['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Next year term',
        'start_date' => '2105-06-01', 'end_date' => '2105-10-31'], $admin)['result'];
    $svc->openTerm($tNext['academic_term_id'], cid(), ['row_version' => $tNext['row_version'], 'confirm' => true], $admin);
    check($svc->currentAcademicYearId() === $ayNext['academic_year_id'], 'the AY of the Open term is current (OD-7)');
    $ay1 = $svc->archiveYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'Year finished', 'confirm' => true], $admin)['result'];
    check($ay1['status'] === 'ARCHIVED' && $ay1['archive_reason'] === 'Year finished', 'Completed AY archived with reason');
    expectFail(fn() => $svc->archiveYear($ay1['academic_year_id'], cid(), ['row_version' => $ay1['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_ALREADY_ARCHIVED', 'AY archive is permanent (OR-03)');
    expectFail(fn() => $svc->archiveYear($ay2['academic_year_id'], cid(), ['row_version' => $ay2['row_version'], 'reason' => 'x', 'confirm' => true], $admin),
        AcademicTermValidationException::class, 'ACADEMIC_YEAR_HAS_NO_TERMS', 'AY with no terms cannot be archived (OR-04)');
    $ay3 = $svc->createYear(cid(), ['ay_code' => '2095-2096', 'start_date' => '2095-06-01', 'end_date' => '2096-05-31'], $admin)['result'];
    $t5 = $svc->createTerm(cid(), ['academic_year_id' => $ay3['academic_year_id'], 'semester_type' => '1st', 'term_name' => 'Unused',
        'start_date' => '2095-06-01', 'end_date' => '2095-10-31'], $admin)['result'];
    $svc->archiveTerm($t5['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'Not needed', 'confirm' => true], $admin);
    check($svc->year($ay3['academic_year_id'])['status'] === 'COMPLETED', 'an archived never-opened term counts toward AY completion (OR-12)');
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ K. no delete, reopen, or restore operations exist
    foreach (['deleteTerm', 'deleteYear', 'reopenTerm', 'restoreTerm', 'restoreYear', 'unarchiveTerm'] as $method) {
        check(!method_exists($svc, $method), "service has no $method (J5.4, J5.14, J5.29, J5.36)");
    }

    // ------------------------------------------------------------ L. audit integrity
    $lifecycle = (int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox
        WHERE action IN ('ACADEMIC_TERM_CREATE', 'ACADEMIC_TERM_OPEN', 'ACADEMIC_TERM_CLOSE', 'ACADEMIC_TERM_ARCHIVE')")->fetchColumn();
    $historyRows = (int) $pdo->query('SELECT COUNT(*) FROM academic_term_status_history')->fetchColumn();
    $matched = (int) $pdo->query('SELECT COUNT(*) FROM academic_term_status_history h JOIN payment_audit_outbox o ON o.correlation_id = h.correlation_id COLLATE utf8mb4_unicode_ci')->fetchColumn();
    check($historyRows > 0 && $historyRows === $lifecycle && $matched === $historyRows, "every status change has exactly one matching audit row ($historyRows)");
    $newRows = (int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE entity_type IN ('academic_year', 'academic_term')")->fetchColumn();
    $pendingRows = (int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE entity_type IN ('academic_year', 'academic_term') AND delivery_status = 'Pending'")->fetchColumn();
    check($newRows === outboxCount($pdo) - $baselineOutbox && $pendingRows === $newRows, "all $newRows audit rows from this run are Pending; none delivered to Core");
    $report[] = "Audit rows written inside the test transaction: $newRows (all discarded at the end)";
    assertOuterTransaction($pdo);

    // ------------------------------------------------------------ M. concurrency with a second connection
    $pdo2 = new PDO($dsn, $user, $pass, $options);
    academicTestApplySession($pdo2);
    $pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $svc2 = makeService($pdo2, new PaymentTermCloseBlockerReader($pdo2));
    $c2 = cid();
    $start = microtime(true);
    expectFail(fn() => $svc2->createYear($c2, ['ay_code' => '2099-2100', 'start_date' => '2099-06-01', 'end_date' => '2100-05-31'], $admin),
        AcademicTermConflictException::class, 'ACADEMIC_TERM_CONCURRENCY_CONFLICT', 'a second admin waits for the calendar lock and fails safely');
    check(microtime(true) - $start >= 0.9, 'the second request actually waited on the lock');
    $c3 = cid();
    expectFail(fn() => $svc2->openTerm($t4['academic_term_id'], $c3, ['row_version' => 1, 'confirm' => true], $admin),
        AcademicTermConflictException::class, 'ACADEMIC_TERM_CONCURRENCY_CONFLICT', 'parallel open is serialized and fails safely');
    expectFail(fn() => $svc2->updateTerm($t4['academic_term_id'], cid(), ['row_version' => 1, 'reason' => 'x', 'end_date' => '2092-05-30'], $admin),
        AcademicTermConflictException::class, 'ACADEMIC_TERM_CONCURRENCY_CONFLICT', 'parallel date edit is serialized and fails safely');
    $q = $pdo2->prepare('SELECT COUNT(*) FROM payment_audit_outbox WHERE correlation_id IN (?, ?)');
    $q->execute([$c2, $c3]);
    check((int) $q->fetchColumn() === 0, 'timed-out requests leave no audit or partial rows');
    check(!$pdo2->inTransaction(), 'second connection is not left inside a transaction');
    $pdo2 = null;
    assertOuterTransaction($pdo);

    $pdo->discardEverything();
} catch (Throwable $e) {
    try {
        $pdo->discardEverything();
    } catch (Throwable) {
    }
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $testFailed = true;
}

// ---------------------------------------------------------------- nothing left behind
$afterRows = (int) $probe->query('SELECT (SELECT COUNT(*) FROM academic_years) + (SELECT COUNT(*) FROM academic_terms) + (SELECT COUNT(*) FROM academic_term_status_history)')->fetchColumn();
$afterOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
$afterLock = (int) $probe->query('SELECT COUNT(*) FROM academic_calendar_lock')->fetchColumn();
$clean = $afterRows === 0 && $afterOutbox === $baselineOutbox && $afterLock === $baselineLock;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": term rows $afterRows, outbox $afterOutbox (baseline $baselineOutbox), lock rows $afterLock\n";
foreach ($report as $line) echo "INFO: $line\n";
if (!empty($testFailed) || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks AcademicTermService checks on {$identity['db']} ({$identity['version']}), sql_mode "
    . $probe->query('SELECT @@SESSION.sql_mode')->fetchColumn() . ". All test rows were rolled back.\n";
