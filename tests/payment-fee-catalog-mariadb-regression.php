<?php

declare(strict_types=1);

/*
 * FS-T7 Fee Catalogue regression (pms_payment_db_test only), per FS-T1 section 8 (FS-T7 row):
 * positive (create, rename, archive, restore groups and breakdowns with reason; priority and order;
 * program codes), negative (duplicate names, restore onto a duplicate, rename without reason, moving a
 * breakdown, bad program codes), authorization (403 / denied and audited), idempotency (replay), and a
 * real two-process race (parallel rename to the same name: exactly one wins).
 *
 * Part 1 runs inside ONE outer transaction that is rolled back (savepoints stand in for the service's
 * transactions), so negative controls never need a manual delete. Part 2 (the race) needs committed
 * rows in two processes; it uses the test DB's reset helper before and after, like FS-T4b.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-fee-catalog-mariadb-regression.php [--races=10]
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogApiController.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$races = max(1, (int) (getopt('', ['races:'])['races'] ?? 10));

final class CatalogRollbackOnlyPdo extends PDO
{
    private int $depth = 0;
    public function __construct(string $dsn, ?string $user, ?string $pass, array $options)
    {
        parent::__construct($dsn, $user, $pass, $options);
        parent::beginTransaction();
    }
    public function beginTransaction(): bool { $this->depth++; $this->exec('SAVEPOINT fs_t7_sp' . $this->depth); return true; }
    public function commit(): bool { $this->exec('RELEASE SAVEPOINT fs_t7_sp' . $this->depth); $this->depth--; return true; }
    public function rollBack(): bool
    {
        $this->exec('ROLLBACK TO SAVEPOINT fs_t7_sp' . $this->depth);
        $this->exec('RELEASE SAVEPOINT fs_t7_sp' . $this->depth);
        $this->depth--;
        return true;
    }
    public function inTransaction(): bool { return $this->depth > 0; }
    public function discardEverything(): void { parent::rollBack(); }
}

$checks = 0;
function cat(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$server = academicTestServer();
$dsn = "mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4';
$probe = academicTestPdo();
$identity = $probe->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
$catalogueRows = 'SELECT (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM fee_program_codes)
                  + (SELECT COUNT(*) FROM fees WHERE fee_catalog_group_id IS NOT NULL)';
if ((int) $probe->query($catalogueRows)->fetchColumn() !== 0 || (int) $probe->query('SELECT COUNT(*) FROM academic_terms')->fetchColumn() !== 0) {
    fwrite(STDERR, "REFUSED: catalogue or term tables in the test DB are not empty.\n");
    exit(2);
}
$legacyFees = $probe->query('SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT_WS("|", fee_id, fee_name, default_amount, COALESCE(identity_status, "~")))), 0) AS c FROM fees')->fetch();
$baselineOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();

$admin = ['user_id' => 990601, 'user_name' => 'FS-T7 Synthetic Admin', 'role_key' => 'accounting_admin', 'ip_address' => '127.0.0.1', 'user_agent' => 'FS-T7'];
$ctx = static fn(?string $cid = null, bool $csrf = true, array $perm = ['fee.view', 'fee.manage']): array => ['authenticated' => true,
    'csrf_valid' => $csrf, 'correlation_id' => $cid ?? CatalogCorrelationId::generate(), 'permissions' => $perm, 'actor' => $admin];

$failed = false;
$pdo = new CatalogRollbackOnlyPdo($dsn, $server['user'], $server['pass'], academicTestPdoOptions());
academicTestAssertTarget($pdo);
academicTestApplySession($pdo);
$outbox = new PaymentAuditOutboxService($pdo, null);
$svc = new FeeCatalogService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox);
$api = new FeeCatalogApiController($svc);
$post = static fn(string $action, array $body, ?array $context = null): array => $api->handle('POST', [], ['action' => $action] + $body, $context ?? $ctx());

try {
    // ------------------------------------------------------------ authorization and transport
    $r = $api->handle('GET', ['action' => 'catalogue'], [], $ctx(null, true, []));
    cat($r['status'] === 403, 'read without fee.view -> 403');
    $r = $post('create_group', ['data' => ['category_code' => 'NON_ACADEMIC', 'group_name' => 'X', 'excluded_from_enrollment_priority' => false, 'reason' => 'r']], $ctx(null, false));
    cat($r['status'] === 403 && $r['body']['error'] === 'CSRF_INVALID', 'write without CSRF -> 403');
    foreach (['accounting_officer' => ['fee.view'], 'cashier' => [], 'mis_admin' => []] as $role => $perm) {
        $r = $post('create_group', ['data' => ['category_code' => 'NON_ACADEMIC', 'group_name' => 'X', 'excluded_from_enrollment_priority' => false, 'reason' => 'r']],
            ['authenticated' => true, 'csrf_valid' => true, 'correlation_id' => CatalogCorrelationId::generate(), 'permissions' => $perm,
             'actor' => ['user_id' => 990602, 'role_key' => $role, 'permissions' => ['fee.manage']]]);
        cat($r['status'] === 403, "$role write -> 403 even with a forged permission list");
    }
    cat((int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_GROUP_CREATE_DENIED'")->fetchColumn() === 3, 'denied writes are audited');
    cat((int) $pdo->query('SELECT COUNT(*) FROM fee_catalog_groups')->fetchColumn() === 0, 'denied writes created nothing');

    // ------------------------------------------------------------ groups
    $groupInput = ['category_code' => 'NON_ACADEMIC', 'group_name' => 'Miscellaneous (synthetic)', 'description' => 'FS-T7 test', 'reason' => 'Set up the catalogue'];
    $r = $post('create_group', ['data' => $groupInput]);
    cat($r['status'] === 422 && $r['body']['error'] === 'ENROLLMENT_PRIORITY_CHOICE_REQUIRED', 'group needs an explicit enrollment-priority choice (FS-09 rule 10)');
    $r = $post('create_group', ['data' => ['excluded_from_enrollment_priority' => false] + array_diff_key($groupInput, ['reason' => 1])]);
    cat($r['status'] === 422 && $r['body']['error'] === 'REASON_REQUIRED', 'group create needs a reason (FS-01 rule 1)');
    $r = $post('create_group', ['data' => ['category_code' => 'TUITION', 'excluded_from_enrollment_priority' => true] + $groupInput]);
    cat($r['status'] === 422 && $r['body']['error'] === 'INVALID_CATEGORY', 'only the two fixed categories (J1)');
    $cid = CatalogCorrelationId::generate();
    $first = $post('create_group', ['data' => ['excluded_from_enrollment_priority' => false] + $groupInput], $ctx($cid));
    $again = $post('create_group', ['data' => ['excluded_from_enrollment_priority' => false] + $groupInput], $ctx($cid));
    cat($first['status'] === 200 && $again['body']['meta']['idempotent_replay'] === true
        && $again['body']['data']['fee_catalog_group_id'] === $first['body']['data']['fee_catalog_group_id'], 'repeated create replays the first result');
    $g1 = $first['body']['data'];
    cat(str_starts_with($g1['group_code'], 'GRP-') && $g1['excluded_from_enrollment_priority'] === false, 'system-generated code; flag stored');
    $r = $post('create_group', ['data' => ['excluded_from_enrollment_priority' => false, 'group_name' => 'MISCELLANEOUS (SYNTHETIC)'] + $groupInput]);
    cat($r['status'] === 422 && $r['body']['error'] === 'GROUP_NAME_IN_USE', 'duplicate active group name, any case (OD-8)');
    $tuition = $post('create_group', ['data' => ['category_code' => 'ACADEMIC', 'group_name' => 'Tuition (synthetic)', 'excluded_from_enrollment_priority' => true, 'reason' => 'Tuition group']])['body']['data'];
    cat($tuition['excluded_from_enrollment_priority'] === true && $tuition['category_code'] === 'ACADEMIC', 'Tuition group flagged out of enrollment priority');

    $r = $post('update_group', ['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'data' => ['group_name' => 'Misc Fees (synthetic)']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'REASON_REQUIRED', 'rename without a reason rejected');
    $r = $post('update_group', ['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'data' => ['group_name' => 'Misc Fees (synthetic)', 'reason' => 'Clearer name']]);
    cat($r['status'] === 200 && $r['body']['data']['group_name'] === 'Misc Fees (synthetic)', 'rename with a reason');
    $r = $post('update_group', ['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'data' => ['category_code' => 'ACADEMIC', 'reason' => 'x']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'UNKNOWN_FIELDS', 'category cannot change after creation');

    // ------------------------------------------------------------ breakdowns
    $mk = static fn(int $groupId, string $name) => $post('create_breakdown', ['data' => ['fee_catalog_group_id' => $groupId, 'fee_name' => $name, 'reason' => 'Add item']]);
    $b1 = $mk($g1['fee_catalog_group_id'], 'Registration (synthetic)')['body']['data'];
    $b2 = $mk($g1['fee_catalog_group_id'], 'Library (synthetic)')['body']['data'];
    $b3 = $mk($g1['fee_catalog_group_id'], 'Energy (synthetic)')['body']['data'];
    cat([$b1['catalog_sort_order'], $b2['catalog_sort_order'], $b3['catalog_sort_order']] === [1, 2, 3] && str_starts_with($b1['fee_code'], 'BRK-'), 'breakdowns placed in order 1..3');
    $r = $mk($g1['fee_catalog_group_id'], 'library (SYNTHETIC)');
    cat($r['status'] === 422 && $r['body']['error'] === 'BREAKDOWN_NAME_IN_USE', 'duplicate breakdown name in one group');
    cat($mk($tuition['fee_catalog_group_id'], 'Library (synthetic)')['status'] === 200, 'same breakdown name in another group is allowed');
    $r = $post('update_breakdown', ['fee_id' => $b1['fee_id'], 'data' => ['fee_catalog_group_id' => $tuition['fee_catalog_group_id'], 'reason' => 'move']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'BREAKDOWN_GROUP_FIXED', 'a breakdown cannot move to another group (FS-01)');
    $r = $post('update_breakdown', ['fee_id' => $b1['fee_id'], 'data' => ['fee_name' => 'Registration Fee (synthetic)', 'reason' => 'Rename']]);
    cat($r['status'] === 200 && $r['body']['data']['fee_name'] === 'Registration Fee (synthetic)', 'breakdown renamed with a reason');
    $legacyId = (int) $pdo->query('SELECT fee_id FROM fees WHERE fee_catalog_group_id IS NULL LIMIT 1')->fetchColumn();
    if ($legacyId > 0) {
        $r = $post('update_breakdown', ['fee_id' => $legacyId, 'data' => ['fee_name' => 'Hijack', 'reason' => 'x']]);
        cat($r['status'] === 404, 'a legacy fee is not a catalogue breakdown (OD-1 frozen)');
    }

    // order (FS-05, replaced as a whole)
    $r = $post('set_breakdown_order', ['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'data' => ['fee_ids' => [$b3['fee_id'], $b1['fee_id']], 'reason' => 'Order']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'ORDER_LIST_MUST_MATCH_ACTIVE_BREAKDOWNS', 'order must list every active breakdown');
    $r = $post('set_breakdown_order', ['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'data' => ['fee_ids' => [$b3['fee_id'], $b1['fee_id'], $b2['fee_id']], 'reason' => 'Accounting order']]);
    $order = array_column(array_filter($svc->catalogue(), fn($g) => $g['fee_catalog_group_id'] === $g1['fee_catalog_group_id'])[0]['breakdowns'] ?? [], 'fee_id');
    $orderRows = $pdo->query('SELECT fee_id FROM fees WHERE fee_catalog_group_id = ' . $g1['fee_catalog_group_id'] . ' ORDER BY catalog_sort_order')->fetchAll(PDO::FETCH_COLUMN);
    cat($r['status'] === 200 && array_map('intval', $orderRows) === [$b3['fee_id'], $b1['fee_id'], $b2['fee_id']], 'order replaced as a whole');

    // priority (FS-05)
    $r = $post('set_group_priorities', ['data' => ['priorities' => [['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'allocation_priority' => 1],
        ['fee_catalog_group_id' => $tuition['fee_catalog_group_id'], 'allocation_priority' => 1]], 'reason' => 'x']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'DUPLICATE_PRIORITY_VALUE', 'two groups cannot share a priority');
    $r = $post('set_group_priorities', ['data' => ['priorities' => [['fee_catalog_group_id' => $g1['fee_catalog_group_id'], 'allocation_priority' => 1],
        ['fee_catalog_group_id' => $tuition['fee_catalog_group_id'], 'allocation_priority' => 2]], 'reason' => 'Accounting priority']]);
    cat($r['status'] === 200 && $svc->group($g1['fee_catalog_group_id'])['allocation_priority'] === 1, 'priorities set');

    // archive and restore (FS-01 rules 3-5)
    $r = $post('archive_breakdown', ['fee_id' => $b2['fee_id'], 'data' => ['reason' => 'Not charged any more']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'CONFIRMATION_REQUIRED', 'archive needs confirmation');
    $r = $post('archive_breakdown', ['fee_id' => $b2['fee_id'], 'data' => ['reason' => 'Not charged any more', 'confirm' => true]]);
    cat($r['status'] === 200 && $r['body']['data']['status'] === 'Archived', 'breakdown archived');
    $replacement = $mk($g1['fee_catalog_group_id'], 'Library (synthetic)');
    cat($replacement['status'] === 200, 'an archived name can be used again');
    $r = $post('restore_breakdown', ['fee_id' => $b2['fee_id'], 'data' => ['reason' => 'Back']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'BREAKDOWN_NAME_IN_USE', 'restore onto an active duplicate name rejected (FS-01 rule 5)');
    $r = $post('archive_group', ['fee_catalog_group_id' => $tuition['fee_catalog_group_id'], 'data' => ['reason' => 'Test', 'confirm' => true]]);
    cat($r['status'] === 200 && $r['body']['data']['status'] === 'Archived', 'group archived');
    cat($mk($tuition['fee_catalog_group_id'], 'New item')['body']['error'] === 'GROUP_IS_ARCHIVED', 'no new breakdown in an archived group');
    $post('create_group', ['data' => ['category_code' => 'ACADEMIC', 'group_name' => 'Tuition (synthetic)', 'excluded_from_enrollment_priority' => true, 'reason' => 'Replacement']]);
    $r = $post('restore_group', ['fee_catalog_group_id' => $tuition['fee_catalog_group_id'], 'data' => ['reason' => 'Back']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'GROUP_NAME_IN_USE', 'group restore onto an active duplicate name rejected (OD-8)');
    $g3 = $post('create_group', ['data' => ['category_code' => 'ACADEMIC', 'group_name' => 'Departmental (synthetic)', 'excluded_from_enrollment_priority' => false, 'reason' => 'x']])['body']['data'];
    $post('archive_group', ['fee_catalog_group_id' => $g3['fee_catalog_group_id'], 'data' => ['reason' => 'x', 'confirm' => true]]);
    $r = $post('restore_group', ['fee_catalog_group_id' => $g3['fee_catalog_group_id'], 'data' => ['reason' => 'Needed again']]);
    cat($r['status'] === 200 && $r['body']['data']['status'] === 'Active' && $r['body']['data']['archive_reason'] === null, 'group restored');

    // ------------------------------------------------------------ program codes (OD-2, OD-11)
    foreach (['bsit' => 'lowercase', ' BSIT' => 'leading space', 'BS IT' => 'inner space', '' => 'empty'] as $bad => $why) {
        $r = $post('add_program_code', ['data' => ['program_code' => $bad, 'program_name' => 'X', 'reason' => 'x']]);
        cat($r['status'] === 422 && $r['body']['error'] === 'INVALID_PROGRAM_CODE', "program code rejected: $why");
    }
    cat($post('add_program_code', ['data' => ['program_code' => 'SYNTH1', 'program_name' => 'Synthetic Program', 'reason' => 'Admin list']])['status'] === 200, 'program code added');
    $r = $post('add_program_code', ['data' => ['program_code' => 'SYNTH1', 'program_name' => 'Again', 'reason' => 'x']]);
    cat($r['status'] === 422 && $r['body']['error'] === 'PROGRAM_CODE_EXISTS', 'duplicate program code');
    $provider = new AdminProgramListScopeProvider($pdo);
    cat($provider->isCanonicalProgram('SYNTH1') && !$provider->isCanonicalProgram('synth1') && !$provider->isCanonicalProgram('NOPE'), 'scope provider accepts only listed canonical codes');
    cat($provider->isCanonicalYearLevel('4') && !$provider->isCanonicalYearLevel('5') && !$provider->isCanonicalYearLevel(' 1'), "year levels '1'-'4' only");
    cat($post('archive_program_code', ['data' => ['program_code' => 'SYNTH1', 'reason' => 'Closed program', 'confirm' => true]])['status'] === 200
        && !$provider->isCanonicalProgram('SYNTH1'), 'archived program code no longer valid for new scopes');

    // ------------------------------------------------------------ catalogue read and audit
    $r = $api->handle('GET', ['action' => 'catalogue'], [], $ctx(null, true, ['fee.view']));
    cat($r['status'] === 200 && count($r['body']['data']['categories']) === 2 && count($r['body']['data']['groups']) === 4, 'catalogue read with fee.view (4 groups incl. archived)');
    $audits = (int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE entity_type IN ('fee_catalog_group', 'fee_breakdown', 'fee_program_code') AND action NOT LIKE '%_DENIED'")->fetchColumn();
    cat($audits === 19, "each of the 19 successful changes has exactly one audit row ($audits); the replay added none");
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $failed = true;
} finally {
    try { $pdo->discardEverything(); } catch (Throwable) {}
}

// ------------------------------------------------------------ Part 2: real two-process rename race
$raceWins = 0;
if (!$failed) {
    try {
        $writer = academicTestPdo();
        $worker = __DIR__ . '/helpers/fee-catalog-rename-worker.php';
        for ($i = 1; $i <= $races; $i++) {
            $writer->exec("INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES
                ('ACADEMIC', 'RACE-A-$i', 'Race A $i', 1), ('ACADEMIC', 'RACE-B-$i', 'Race B $i', 1)");
            $ids = $writer->query("SELECT fee_catalog_group_id FROM fee_catalog_groups WHERE group_code IN ('RACE-A-$i', 'RACE-B-$i') ORDER BY group_code")->fetchAll(PDO::FETCH_COLUMN);
            $startAt = microtime(true) + 0.6;
            $procs = [];
            foreach ($ids as $id) {
                $procs[] = proc_open([PHP_BINARY, $worker, (string) $id, "Race Winner $i", (string) $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$id], null, null, ['bypass_shell' => true]);
            }
            $outs = [];
            foreach ($ids as $k => $id) {
                $outs[] = trim(stream_get_contents($pipes[$id][1]) . stream_get_contents($pipes[$id][2]));
                proc_close($procs[$k]);
            }
            $ok = count(array_filter($outs, fn($o) => $o === 'OK'));
            // The loser fails on the unique name key, or, when both reach the key at the same instant, as an
            // InnoDB deadlock (409, try again). Either way nothing of the loser is kept.
            $lost = count(array_filter($outs, fn($o) => str_ends_with($o, 'GROUP_NAME_IN_USE') || str_ends_with($o, 'CATALOG_CONCURRENCY_CONFLICT')));
            $rows = (int) $writer->query("SELECT COUNT(*) FROM fee_catalog_groups WHERE group_name = 'Race Winner $i' AND status = 'Active'")->fetchColumn();
            $audits = (int) $writer->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_GROUP_UPDATE'")->fetchColumn();
            if ($ok === 1 && $lost === 1 && $rows === 1 && $audits === $i) $raceWins++;
            else echo "  race $i: " . implode(' | ', $outs) . " rows=$rows\n";
        }
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . "\n";
    } finally {
        academicTestReset(academicTestPdo());   // test DB only; restores the empty baseline
    }
    $checks++;
    if ($raceWins !== $races) $failed = true;
    echo "parallel rename to the same name: $raceWins/$races races had exactly one winner\n";
}

$afterRows = (int) $probe->query($catalogueRows)->fetchColumn();
$afterOutbox = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
$afterFees = $probe->query('SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT_WS("|", fee_id, fee_name, default_amount, COALESCE(identity_status, "~")))), 0) AS c FROM fees')->fetch();
$clean = $afterRows === 0 && $afterOutbox === 0 && $afterFees == $legacyFees;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": catalogue rows $afterRows, outbox $afterOutbox (baseline $baselineOutbox), legacy fees {$afterFees['n']} unchanged\n";
if ($failed || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Fee Catalogue checks on {$identity['db']} ({$identity['version']}), production sql_mode. Part 1 rolled back; race rows reset.\n";
