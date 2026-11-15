<?php

declare(strict_types=1);

/*
 * FS-T8 Fee Schedule versions regression (pms_payment_db_test only), per FS-T1 Rev 4 section 8 (FS-T8 row).
 *
 * Part 1 drives FeeScheduleApiController exactly as the HTTP endpoint does, inside ONE outer transaction
 * that is rolled back (no manual deletes, synthetic data only). Part 2 is a real two-process race: two
 * requests activate the same Draft at the same moment; exactly one may win. Part 2 commits in the test DB
 * and uses the test DB reset helper before and after, like the FS-T4b races.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-fee-schedule-mariadb-regression.php [--races=10]
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/fee-schedule-test-kit.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$races = max(1, (int) (getopt('', ['races:'])['races'] ?? 10));

$checks = 0;
function sch(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$probe = academicTestPdo();
scheduleKitRefuseIfDirty($probe);
$identity = $probe->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
$billingBefore = (int) $probe->query('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)')->fetchColumn();
$outboxBefore = (int) $probe->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();

$pdo = scheduleKitConnect();
$k = new ScheduleKit($pdo);
$failed = false;

try {
    // ------------------------------------------------------------ fixtures (through the real services)
    $k->program('SYN1'); $k->program('SYN2');
    $ay1 = $k->year('2401-2402');
    $closed = $k->term($ay1, '1st', '1st Semester, AY 2401-2402', '2401-08-01', '2401-12-20');
    $open = $k->term($ay1, '2nd', '2nd Semester, AY 2401-2402', '2402-01-10', '2402-05-20');
    $k->open($closed['academic_term_id']); $k->close($closed['academic_term_id']); $k->open($open['academic_term_id']);
    $ay2 = $k->year('2402-2403');
    $upcoming = $k->term($ay2, '1st', '1st Semester, AY 2402-2403', '2402-08-01', '2402-12-20');
    $misc = $k->group('Misc (FS-T8 synthetic)');
    $other = $k->group('Other (FS-T8 synthetic)', 'ACADEMIC');
    $reg = $k->breakdown($misc['fee_catalog_group_id'], 'Registration');
    $lib = $k->breakdown($misc['fee_catalog_group_id'], 'Library');
    $nrg = $k->breakdown($misc['fee_catalog_group_id'], 'Energy');
    $old = $k->breakdown($misc['fee_catalog_group_id'], 'Old Fee');
    $foreign = $k->breakdown($other['fee_catalog_group_id'], 'Lab');
    $k->catalogue->archiveBreakdown($old, ScheduleKit::cid(), ['reason' => 'Fixture', 'confirm' => true], $k->admin);
    $gid = $misc['fee_catalog_group_id'];
    $line = static fn(int $fee, string $amount, string $behavior = 'Standard', ?array $progs = null, ?array $years = null): array =>
        ['fee_id' => $fee, 'amount' => $amount, 'behavior' => $behavior, 'programs' => $progs, 'year_levels' => $years];

    // ------------------------------------------------------------ A. authorization and transport
    sch($k->get(['action' => 'schedule', 'academic_term_id' => $open['academic_term_id']], $k->ctx([]))['status'] === 403, 'read without fee.view -> 403');
    $draftBody = ['data' => ['academic_term_id' => $upcoming['academic_term_id'], 'fee_catalog_group_id' => $gid, 'reason' => 'Prepare next term']];
    $r = $k->post('create_draft', $draftBody, $k->ctx(['fee.view', 'fee.manage'], false));
    sch($r['status'] === 403 && $r['body']['error'] === 'CSRF_INVALID', 'write without CSRF -> 403');
    $r = $k->post('create_draft', $draftBody, $k->ctx(['fee.view']));
    sch($r['status'] === 403, 'write without fee.manage -> 403');
    sch($k->count("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_SCHEDULE_DRAFT_CREATE_DENIED'") === 1, 'denied write audited');

    // ------------------------------------------------------------ B. Drafts only in Upcoming or Open terms (OR-15)
    $r = $k->post('create_draft', ['data' => ['academic_term_id' => $closed['academic_term_id'], 'fee_catalog_group_id' => $gid, 'reason' => 'x']]);
    sch($r['status'] === 422 && $r['body']['error'] === 'TERM_NOT_UPCOMING_OR_OPEN', 'Draft in a Closed term rejected');
    $r = $k->post('create_draft', $draftBody);
    sch($r['status'] === 200 && $r['body']['data']['status'] === 'Draft' && $r['body']['data']['all_programs'] === null, 'Draft created in an Upcoming term; applicability not chosen yet (FS-07)');
    $up = $r['body']['data'];
    $r = $k->post('create_draft', $draftBody);
    sch($r['status'] === 422 && $r['body']['error'] === 'DRAFT_ALREADY_EXISTS', 'one Draft per group per term (OD-3)');

    // ------------------------------------------------------------ C. Draft validation (server is authoritative)
    $upd = static fn(array $data, ?int $rv = null) => $k->post('update_draft', ['fee_group_version_id' => $up['fee_group_version_id'],
        'data' => $data + ['row_version' => $rv ?? $k->schedule->version($up['fee_group_version_id'])['row_version'], 'reason' => 'Edit']]);
    $base = ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []];
    $cases = [
        ['AMOUNT_MUST_BE_TEXT', ['lines' => [['fee_id' => $reg, 'amount' => 400.5, 'behavior' => 'Standard']]], 'amount sent as a JSON number (review fix #3)'],
        ['INVALID_AMOUNT', ['lines' => [$line($reg, '12.345')]], 'amount with 3 decimals'],
        ['AMOUNT_MUST_BE_MORE_THAN_ZERO', ['lines' => [$line($reg, '0.00')]], 'amount 0 (FS-04)'],
        ['INVALID_AMOUNT', ['lines' => [$line($reg, '-5')]], 'negative amount'],
        ['INVALID_BEHAVIOR', ['lines' => [$line($reg, '400.00', 'Optional')]], 'behavior Optional (J4)'],
        ['BREAKDOWN_IS_ARCHIVED', ['lines' => [$line($old, '80.00')]], 'archived breakdown cannot be added (FS-01)'],
        ['BREAKDOWN_NOT_IN_GROUP', ['lines' => [$line($foreign, '80.00')]], 'breakdown from another group'],
        ['DUPLICATE_BREAKDOWN', ['lines' => [$line($reg, '1.00'), $line($reg, '2.00')]], 'same breakdown twice'],
    ];
    foreach ($cases as [$code, $data, $label]) {
        $r = $upd($base + $data);
        sch($r['status'] === 422 && $r['body']['error'] === $code && $r['body']['message'] !== '', "$label -> $code");
    }
    $r = $upd(['all_programs' => false, 'programs' => ['NOPE'], 'all_year_levels' => true, 'year_levels' => [], 'lines' => []]);
    sch($r['body']['error'] === 'UNKNOWN_PROGRAM_CODE', 'program not in the admin list rejected');
    $r = $upd(['all_programs' => true, 'programs' => [], 'all_year_levels' => false, 'year_levels' => ['5'], 'lines' => []]);
    sch($r['body']['error'] === 'INVALID_YEAR_LEVEL', "year level outside '1'-'4' rejected");
    $r = $upd(['all_programs' => false, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => []]);
    sch($r['body']['error'] === 'CHOOSE_PROGRAMS', '"only these" with no program rejected');
    $r = $upd(['all_programs' => false, 'programs' => ['SYN1'], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($reg, '10.00', 'Standard', ['SYN2'])]]);
    sch($r['body']['error'] === 'LINE_WIDENS_GROUP_SCOPE', 'a line cannot widen the group scope (J2)');
    $r = $upd($base + ['lines' => []], 1 + 99);
    sch($r['status'] === 409 && $r['body']['error'] === 'STALE_ROW_VERSION', 'stale row_version -> 409');

    $r = $upd(['all_programs' => false, 'programs' => ['SYN1', 'SYN2'], 'all_year_levels' => true, 'year_levels' => [],
        'lines' => [$line($nrg, '1000.00'), $line($reg, '400.00', 'One-Time', ['SYN1']), $line($lib, '650.5', 'Standard', null, ['1', '2'])]]);
    $v = $r['body']['data'];
    sch($r['status'] === 200 && $v['total'] === '2050.50', 'group total is the exact DECIMAL sum (2050.50)');
    sch(array_column($v['lines'], 'fee_id') === [$nrg, $reg, $lib] && array_column($v['lines'], 'sort_order') === [1, 2, 3], 'line order replaced as a whole (review fix #4)');
    sch($v['lines'][1]['programs'] === ['SYN1'] && $v['lines'][2]['year_levels'] === ['1', '2'] && $v['lines'][0]['programs'] === null, 'line narrowing stored; others inherit');
    sch($v['lines'][2]['amount'] === '650.50', 'amount stored exactly, returned as text');

    // ------------------------------------------------------------ D. activation is Open-term only (OR-15)
    $r = $k->get(['action' => 'activation_readiness', 'fee_group_version_id' => $up['fee_group_version_id']]);
    $failedChecks = array_values(array_map(fn($c) => $c['check'], array_filter($r['body']['data']['checks'], fn($c) => !$c['passed'])));
    sch($r['body']['data']['ready'] === false && $failedChecks === ['TERM_IS_OPEN'], 'readiness: only the term check fails for an Upcoming term');
    $r = $k->post('activate', ['fee_group_version_id' => $up['fee_group_version_id'], 'data' => ['row_version' => $v['row_version'], 'confirm' => true]]);
    sch($r['status'] === 422 && $r['body']['error'] === 'ACTIVATION_BLOCKED', 'activate a Draft in an Upcoming term -> rejected');
    // A Draft in an Upcoming term does not lock the term's dates (OR-15).
    $ut = $k->terms->term($upcoming['academic_term_id']);
    $moved = $k->terms->updateTerm($upcoming['academic_term_id'], ScheduleKit::cid(), ['row_version' => $ut['row_version'], 'reason' => 'Move', 'end_date' => '2402-12-21'], $k->admin)['result'];
    sch($moved['end_date'] === '2402-12-21', 'Upcoming term dates still editable with a Draft present');

    // ------------------------------------------------------------ E. activation in the Open term
    $r = $k->post('create_draft', ['data' => ['academic_term_id' => $open['academic_term_id'], 'fee_catalog_group_id' => $gid, 'reason' => 'Term fees',
        'lines' => [$line($reg, '400.00'), $line($lib, '650.00')]]]);
    $d1 = $r['body']['data'];
    $r = $k->get(['action' => 'activation_readiness', 'fee_group_version_id' => $d1['fee_group_version_id']]);
    sch($r['body']['data']['ready'] === false && in_array('APPLICABILITY_CHOSEN', array_map(fn($c) => $c['passed'] ? '' : $c['check'], $r['body']['data']['checks']), true),
        'not activatable until applicability is chosen (FS-07)');
    $d1 = $k->post('update_draft', ['fee_group_version_id' => $d1['fee_group_version_id'], 'data' => ['row_version' => $d1['row_version'], 'reason' => 'Choose',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($reg, '400.00'), $line($lib, '650.00')]]])['body']['data'];
    $act = ['fee_group_version_id' => $d1['fee_group_version_id'], 'data' => ['row_version' => $d1['row_version'], 'confirm' => true]];
    $r = $k->post('activate', $act, $k->ctx(['fee.view', 'fee.manage']));
    sch($r['status'] === 403 && $r['body']['error'] === 'FEE_ACTIVATE_REQUIRED', 'activation without fee.activate -> 403');
    $r = $k->post('activate', ['fee_group_version_id' => $d1['fee_group_version_id'], 'data' => ['row_version' => $d1['row_version']]]);
    sch($r['body']['error'] === 'CONFIRMATION_REQUIRED', 'activation needs confirmation');
    $billing = $k->count('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)');
    $cid = ScheduleKit::cid();
    $first = $k->post('activate', $act, $k->ctx(cid: $cid));
    $again = $k->post('activate', $act, $k->ctx(cid: $cid));
    $a1 = $first['body']['data'];
    sch($first['status'] === 200 && $a1['status'] === 'Active' && $again['body']['meta']['idempotent_replay'] === true, 'activate; a repeated request replays the first result');
    sch($k->count('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)') === $billing, 'activation created no billing (FS-02 rule 6)');
    sch($k->count("SELECT COUNT(*) FROM fee_breakdown_lines WHERE fee_group_version_id = {$a1['fee_group_version_id']} AND breakdown_name_snapshot IS NULL") === 0
        && $k->count("SELECT COUNT(*) FROM fee_group_versions WHERE fee_group_version_id = {$a1['fee_group_version_id']} AND group_name_snapshot = 'Misc (FS-T8 synthetic)'") === 1,
        'activation fills every name snapshot (OD-9)');
    $r = $k->post('update_draft', ['fee_group_version_id' => $a1['fee_group_version_id'], 'data' => ['row_version' => $a1['row_version'], 'reason' => 'x', 'lines' => []]]);
    sch($r['body']['error'] === 'VERSION_NOT_EDITABLE', 'an Active version cannot be edited');

    // rename in the catalogue: the Draft follows, the Active keeps its snapshot (OD-9)
    $k->catalogue->updateBreakdown($reg, ScheduleKit::cid(), ['fee_name' => 'Registration Fee', 'reason' => 'Rename'], $k->admin);
    sch($k->schedule->version($a1['fee_group_version_id'])['lines'][0]['breakdown_name'] === 'Registration'
        && $k->schedule->version($up['fee_group_version_id'])['lines'][1]['breakdown_name'] === 'Registration Fee', 'rename shows in Drafts only (OD-9)');

    // ------------------------------------------------------------ F. duplicate and supersede
    $r = $k->post('duplicate', ['fee_group_version_id' => $a1['fee_group_version_id'], 'data' => ['reason' => 'Price change']]);
    $d2 = $r['body']['data'];
    sch($r['status'] === 200 && $d2['status'] === 'Draft' && $d2['source_kind'] === 'DUPLICATE' && $d2['total'] === '1050.00' && $d2['version_no'] === $a1['version_no'] + 1,
        'duplicate makes a new Draft with the same lines');
    $d2 = $k->post('update_draft', ['fee_group_version_id' => $d2['fee_group_version_id'], 'data' => ['row_version' => $d2['row_version'], 'reason' => 'New price',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($reg, '450.00'), $line($lib, '650.00')]]])['body']['data'];
    $a2 = $k->post('activate', ['fee_group_version_id' => $d2['fee_group_version_id'], 'data' => ['row_version' => $d2['row_version'], 'confirm' => true]])['body']['data'];
    $oldRow = $pdo->query("SELECT status, superseded_by_version_id FROM fee_group_versions WHERE fee_group_version_id = {$a1['fee_group_version_id']}")->fetch();
    sch($a2['status'] === 'Active' && $oldRow['status'] === 'Superseded' && (int) $oldRow['superseded_by_version_id'] === $a2['fee_group_version_id'], 'atomic supersede: old Active becomes Superseded');
    sch($k->count("SELECT COUNT(*) FROM fee_group_versions WHERE fee_catalog_group_id = $gid AND academic_term_id = {$open['academic_term_id']} AND status = 'Active'") === 1, 'exactly one Active per group per term');
    $r = $k->post('duplicate', ['fee_group_version_id' => $a1['fee_group_version_id'], 'data' => ['reason' => 'x']]);
    sch($r['body']['error'] === 'ONLY_ACTIVE_CAN_BE_DUPLICATED', 'a Superseded version cannot be duplicated');

    // ------------------------------------------------------------ G. archived breakdown blocks activation; archive a Draft
    $d3 = $k->post('duplicate', ['fee_group_version_id' => $a2['fee_group_version_id'], 'data' => ['reason' => 'Next change']])['body']['data'];
    $k->catalogue->archiveBreakdown($lib, ScheduleKit::cid(), ['reason' => 'Stopped', 'confirm' => true], $k->admin);
    $r = $k->get(['action' => 'activation_readiness', 'fee_group_version_id' => $d3['fee_group_version_id']]);
    $bad = array_values(array_filter($r['body']['data']['checks'], fn($c) => !$c['passed']));
    sch(count($bad) === 1 && $bad[0]['check'] === 'NO_ARCHIVED_BREAKDOWN' && $bad[0]['details']['breakdowns'] === ['Library'], 'Draft with an archived breakdown cannot be activated');
    $r = $k->post('update_draft', ['fee_group_version_id' => $d3['fee_group_version_id'], 'data' => ['row_version' => $d3['row_version'], 'reason' => 'Keep',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($reg, '450.00'), $line($lib, '650.00')]]]);
    sch($r['status'] === 200, 'an archived breakdown already on the Draft may stay while editing');
    $d3 = $r['body']['data'];
    $r = $k->post('archive_draft', ['fee_group_version_id' => $d3['fee_group_version_id'], 'data' => ['row_version' => $d3['row_version'], 'reason' => 'Not needed', 'confirm' => true]]);
    sch($r['status'] === 200 && $r['body']['data']['status'] === 'Archived', 'Draft archived');
    $r = $k->post('update_draft', ['fee_group_version_id' => $d3['fee_group_version_id'], 'data' => ['row_version' => $r['body']['data']['row_version'], 'reason' => 'x', 'lines' => []]]);
    sch($r['body']['error'] === 'VERSION_NOT_EDITABLE', 'an Archived version cannot be edited');

    // ------------------------------------------------------------ H. history, schedule read
    $r = $k->get(['action' => 'history', 'fee_catalog_group_id' => $gid]);
    sch(array_column($r['body']['data'], 'status') === ['Archived', 'Active', 'Superseded', 'Draft'] && $r['body']['data'][1]['activated_by_name'] === 'Synthetic Admin', 'history lists every version, newest first');
    $r = $k->get(['action' => 'schedule', 'academic_term_id' => $open['academic_term_id']]);
    $g = array_values(array_filter($r['body']['data']['groups'], fn($x) => $x['fee_catalog_group_id'] === $gid))[0];
    sch(count($g['versions']) === 1 && $g['versions'][0]['status'] === 'Active' && $g['versions'][0]['total'] === '1100.00', 'term schedule shows the Active version with its total');

    // ------------------------------------------------------------ I. Drafts of an unused Upcoming term are archived with it (OR-12, OR-15)
    $ut = $k->terms->term($upcoming['academic_term_id']);
    $k->terms->archiveTerm($upcoming['academic_term_id'], ScheduleKit::cid(), ['row_version' => $ut['row_version'], 'reason' => 'Not used', 'confirm' => true], $k->admin);
    sch($k->schedule->version($up['fee_group_version_id'])['status'] === 'Archived', 'archiving an unused Upcoming term archives its Draft');

    // ------------------------------------------------------------ J. a Draft in an Upcoming term stays a Draft when the term opens
    $ay3 = $k->year('2403-2404');
    $next = $k->term($ay3, '1st', '1st Semester, AY 2403-2404', '2403-08-01', '2403-12-20');
    $dn = $k->post('create_draft', ['data' => ['academic_term_id' => $next['academic_term_id'], 'fee_catalog_group_id' => $gid, 'reason' => 'Early',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($reg, '500.00')]]])['body']['data'];
    $k->close($open['academic_term_id']); $k->open($next['academic_term_id']);
    sch($k->schedule->version($dn['fee_group_version_id'])['status'] === 'Draft', 'Draft stays a Draft when its term opens (FS-02 rule 8)');
    $r = $k->post('activate', ['fee_group_version_id' => $dn['fee_group_version_id'], 'data' => ['row_version' => $dn['row_version'], 'confirm' => true]]);
    sch($r['status'] === 200 && $r['body']['data']['status'] === 'Active', 'and can be activated once the term is open');

    // ------------------------------------------------------------ K. no internal text in messages
    $r = $k->post('update_draft', ['fee_group_version_id' => 99999999, 'data' => ['row_version' => 1, 'reason' => 'x']]);
    sch($r['status'] === 404 && !preg_match('/SQLSTATE|PDO|Exception|fee_group_versions/', $r['body']['message']), 'unknown version -> 404 with a plain message');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $failed = true;
} finally {
    try { $pdo->discardEverything(); } catch (Throwable) {}
}

// ------------------------------------------------------------ Part 2: two requests activate the same Draft at once
$wins = 0;
if (!$failed) {
    $writer = academicTestPdo();
    try {
        $w = new ScheduleKit($writer);
        $ay = $w->year('2501-2502');
        $t = $w->term($ay, '1st', '1st Semester, AY 2501-2502', '2501-08-01', '2501-12-20');
        $w->open($t['academic_term_id']);
        $g = $w->group('Race group (synthetic)');
        $fee = $w->breakdown($g['fee_catalog_group_id'], 'Race fee');
        $worker = __DIR__ . '/helpers/fee-schedule-activate-worker.php';
        for ($i = 1; $i <= $races; $i++) {
            $draft = $w->schedule->createDraft(ScheduleKit::cid(), ['academic_term_id' => $t['academic_term_id'], 'fee_catalog_group_id' => $g['fee_catalog_group_id'],
                'reason' => 'Race', 'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [],
                'lines' => [['fee_id' => $fee, 'amount' => (string) (100 + $i) . '.00', 'behavior' => 'Standard']]], $w->admin)['result'];
            $at = microtime(true) + 0.6;
            $procs = $pipes = [];
            foreach ([1, 2] as $n) {
                $procs[$n] = proc_open([PHP_BINARY, $worker, (string) $draft['fee_group_version_id'], (string) $draft['row_version'], (string) $at],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$n], null, null, ['bypass_shell' => true]);
            }
            $outs = [];
            foreach ([1, 2] as $n) { $outs[] = trim(stream_get_contents($pipes[$n][1]) . stream_get_contents($pipes[$n][2])); proc_close($procs[$n]); }
            $ok = count(array_filter($outs, fn($o) => $o === 'OK'));
            $lost = count(array_filter($outs, fn($o) => (bool) preg_match('/STALE_ROW_VERSION|VERSION_NOT_DRAFT|SCHEDULE_CONCURRENCY_CONFLICT/', $o)));
            $active = (int) $writer->query("SELECT COUNT(*) FROM fee_group_versions WHERE fee_catalog_group_id = {$g['fee_catalog_group_id']} AND academic_term_id = {$t['academic_term_id']} AND status = 'Active'")->fetchColumn();
            $audits = (int) $writer->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_SCHEDULE_ACTIVATE' AND entity_id = {$draft['fee_group_version_id']}")->fetchColumn();
            if ($ok === 1 && $lost === 1 && $active === 1 && $audits === 1) $wins++;
            else echo "  race $i: " . implode(' | ', $outs) . " active=$active audits=$audits\n";
        }
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    } finally {
        academicTestReset(academicTestPdo());
    }
    $checks++;
    if ($wins !== $races) $failed = true;
    echo "parallel activation of one Draft: $wins/$races races had exactly one winner, one Active, one audit row\n";
}

$after = (int) $probe->query('SELECT (SELECT COUNT(*) FROM fee_group_versions) + (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM academic_years)')->fetchColumn();
$billingAfter = (int) $probe->query('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)')->fetchColumn();
$clean = $after === 0 && $billingAfter === $billingBefore;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": schedule/catalogue/term rows $after, billing rows unchanged ($billingAfter)\n";
if ($failed || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Fee Schedule checks on {$identity['db']} ({$identity['version']}), production sql_mode. Part 1 rolled back; race rows reset.\n";
