<?php

declare(strict_types=1);

/*
 * FS-T8/FS-T9 shared test kit (pms_payment_db_test only): a rollback-only PDO, the three services wired
 * together the way the HTTP entry points wire them, and fixture builders that go through the real
 * services (so every fixture row obeys the same rules as production data). Synthetic data only.
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeScheduleApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogService.php';

/** Every "commit" is a savepoint release inside one outer transaction that is always rolled back. */
final class ScheduleRollbackOnlyPdo extends PDO
{
    private int $depth = 0;
    public function __construct(string $dsn, ?string $user, ?string $pass, array $options)
    {
        parent::__construct($dsn, $user, $pass, $options);
        parent::beginTransaction();
    }
    public function beginTransaction(): bool { $this->depth++; $this->exec('SAVEPOINT fs_t8_sp' . $this->depth); return true; }
    public function commit(): bool { $this->exec('RELEASE SAVEPOINT fs_t8_sp' . $this->depth); $this->depth--; return true; }
    public function rollBack(): bool
    {
        $this->exec('ROLLBACK TO SAVEPOINT fs_t8_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT fs_t8_sp' . $this->depth);
        $this->depth--;
        return true;
    }
    public function inTransaction(): bool { return $this->depth > 0; }
    public function discardEverything(): void { parent::rollBack(); }
}

/** Close blockers under test control (the real reader is covered by the FS-T4 regression). */
final class ScheduleNoBlockers implements TermCloseBlockerReader
{
    public function closeBlockers(array $term): array { return []; }
}

final class ScheduleKit
{
    public FeeScheduleVersionService $schedule;
    public FeeCatalogService $catalogue;
    public AcademicTermService $terms;
    public FeeScheduleApiController $api;
    public array $admin = ['user_id' => 990801, 'user_name' => 'FS-T8 Synthetic Admin', 'role_key' => 'accounting_admin',
        'permissions' => ['fee.manage', 'fee.activate', 'academic_term.manage'], 'ip_address' => '127.0.0.1', 'user_agent' => 'FS-T8'];

    public function __construct(public readonly PDO $pdo)
    {
        $outbox = new PaymentAuditOutboxService($pdo, null);
        $mutation = new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox);
        $this->schedule = new FeeScheduleVersionService($pdo, $mutation, $outbox, new AdminProgramListScopeProvider($pdo));
        $this->catalogue = new FeeCatalogService($pdo, $mutation, $outbox);
        $this->terms = new AcademicTermService($pdo, $mutation, $outbox, new BillingTermActivityReader($pdo), new ScheduleNoBlockers(), $this->schedule);
        $this->api = new FeeScheduleApiController($this->schedule, static fn(array $ids): array => array_fill_keys($ids, 'Synthetic Admin'));
    }

    public static function cid(): string { return CatalogCorrelationId::generate(); }

    /** Session facts as the HTTP entry point builds them. */
    public function ctx(array $permissions = ['fee.view', 'fee.manage', 'fee.activate'], bool $csrf = true, ?string $cid = null): array
    {
        return ['authenticated' => true, 'csrf_valid' => $csrf, 'correlation_id' => $cid ?? self::cid(), 'permissions' => $permissions, 'actor' => $this->admin];
    }

    public function post(string $action, array $body, ?array $ctx = null): array
    {
        return $this->api->handle('POST', [], ['action' => $action] + $body, $ctx ?? $this->ctx());
    }

    public function get(array $query, ?array $ctx = null): array
    {
        return $this->api->handle('GET', $query, [], $ctx ?? $this->ctx());
    }

    public function year(string $code): int
    {
        [$a, $b] = explode('-', $code);
        return $this->terms->createYear(self::cid(), ['ay_code' => $code, 'start_date' => "$a-06-01", 'end_date' => "$b-05-31"], $this->admin)['result']['academic_year_id'];
    }

    public function term(int $yearId, string $sem, string $name, string $start, string $end): array
    {
        return $this->terms->createTerm(self::cid(), ['academic_year_id' => $yearId, 'semester_type' => $sem, 'term_name' => $name, 'start_date' => $start, 'end_date' => $end], $this->admin)['result'];
    }

    public function open(int $termId): array
    {
        $t = $this->terms->term($termId);
        return $this->terms->openTerm($termId, self::cid(), ['row_version' => $t['row_version'], 'confirm' => true], $this->admin)['result'];
    }

    public function close(int $termId): array
    {
        $t = $this->terms->term($termId);
        return $this->terms->closeTerm($termId, self::cid(), ['row_version' => $t['row_version'], 'reason' => 'Test close', 'confirm_all_enrolled_assessed' => true], $this->admin)['result'];
    }

    public function group(string $name, string $category = 'NON_ACADEMIC'): array
    {
        return $this->catalogue->createGroup(self::cid(), ['category_code' => $category, 'group_name' => $name, 'excluded_from_enrollment_priority' => false, 'reason' => 'Fixture'], $this->admin)['result'];
    }

    public function breakdown(int $groupId, string $name): int
    {
        return $this->catalogue->createBreakdown(self::cid(), ['fee_catalog_group_id' => $groupId, 'fee_name' => $name, 'reason' => 'Fixture'], $this->admin)['result']['fee_id'];
    }

    public function program(string $code): void
    {
        $this->catalogue->addProgramCode(self::cid(), ['program_code' => $code, 'program_name' => 'Synthetic ' . $code, 'reason' => 'Fixture'], $this->admin);
    }

    public function count(string $sql): int { return (int) $this->pdo->query($sql)->fetchColumn(); }
}

function scheduleKitConnect(): ScheduleRollbackOnlyPdo
{
    $server = academicTestServer();
    $pdo = new ScheduleRollbackOnlyPdo("mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4',
        $server['user'], $server['pass'], academicTestPdoOptions());
    academicTestAssertTarget($pdo);
    academicTestApplySession($pdo);
    return $pdo;
}

/** The test DB must start empty of term, catalogue, and schedule rows; otherwise refuse. */
function scheduleKitRefuseIfDirty(PDO $probe): void
{
    $n = (int) $probe->query('SELECT (SELECT COUNT(*) FROM academic_years) + (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM fee_group_versions)
                              + (SELECT COUNT(*) FROM fee_program_codes) + (SELECT COUNT(*) FROM fees WHERE fee_catalog_group_id IS NOT NULL)')->fetchColumn();
    if ($n !== 0) {
        fwrite(STDERR, "REFUSED: term, catalogue, or schedule tables in the test DB are not empty.\n");
        exit(2);
    }
}
