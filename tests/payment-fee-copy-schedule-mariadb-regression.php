<?php

declare(strict_types=1);

/*
 * FS-T9 Copy Schedule regression (pms_payment_db_test only), per FS-T1 Rev 4 section 8 (FS-T9 row) and
 * FS-02 Copy Schedule rules 1-7. Everything runs inside ONE outer transaction that is rolled back.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-fee-copy-schedule-mariadb-regression.php
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/fee-schedule-test-kit.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}

$checks = 0;
function cp(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$probe = academicTestPdo();
scheduleKitRefuseIfDirty($probe);
$identity = $probe->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
$pdo = scheduleKitConnect();
$k = new ScheduleKit($pdo);
$failed = false;

try {
    // Fixtures: a Closed source term with three Active schedules, an Open and an Upcoming target.
    $k->program('CPY1');
    $ay1 = $k->year('2601-2602');
    $src = $k->term($ay1, '2nd', '2nd Semester, AY 2601-2602', '2602-01-10', '2602-05-20');
    $ay2 = $k->year('2602-2603');
    $open = $k->term($ay2, '1st', '1st Semester, AY 2602-2603', '2602-08-01', '2602-12-20');
    $next = $k->term($ay2, '2nd', '2nd Semester, AY 2602-2603', '2603-01-10', '2603-05-20');
    $misc = $k->group('Misc (FS-T9 synthetic)');
    $supp = $k->group('Supp (FS-T9 synthetic)');
    $lab = $k->group('Lab (FS-T9 synthetic)', 'ACADEMIC');
    $reg = $k->breakdown($misc['fee_catalog_group_id'], 'Registration');
    $old = $k->breakdown($misc['fee_catalog_group_id'], 'Old Fee');
    $rfid = $k->breakdown($supp['fee_catalog_group_id'], 'RFID');
    $pc = $k->breakdown($lab['fee_catalog_group_id'], 'PC Lab');
    $L = static fn(int $fee, string $amt, string $b = 'Standard', ?array $p = null): array => ['fee_id' => $fee, 'amount' => $amt, 'behavior' => $b, 'programs' => $p, 'year_levels' => null];
    $make = function (array $t, array $g, array $applies, array $lines) use ($k): array {
        $d = $k->schedule->createDraft(ScheduleKit::cid(), ['academic_term_id' => $t['academic_term_id'], 'fee_catalog_group_id' => $g['fee_catalog_group_id'], 'reason' => 'Fixture'] + $applies + ['lines' => $lines], $k->admin)['result'];
        return $k->schedule->activate($d['fee_group_version_id'], ScheduleKit::cid(), ['row_version' => $d['row_version'], 'confirm' => true], $k->admin)['result'];
    };
    $k->open($src['academic_term_id']);
    $all = ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []];
    $mv = $make($src, $misc, $all, [$L($reg, '350.00'), $L($old, '80.00')]);
    $make($src, $supp, $all, [$L($rfid, '150.00', 'One-Time')]);
    $make($src, $lab, ['all_programs' => false, 'programs' => ['CPY1'], 'all_year_levels' => true, 'year_levels' => []], [$L($pc, '450.00', 'Standard', ['CPY1'])]);
    $k->close($src['academic_term_id']);
    $k->open($open['academic_term_id']);
    // Lab already has a schedule in the Open target; Old Fee is archived after the source closed.
    $make($open, $lab, $all, [$L($pc, '500.00')]);
    $k->catalogue->archiveBreakdown($old, ScheduleKit::cid(), ['reason' => 'Stopped', 'confirm' => true], $k->admin);
    $srcChecksum = fn(): string => (string) $pdo->query("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', v.fee_group_version_id, v.status, v.row_version, l.fee_id, l.amount, l.behavior))), 0))
        FROM fee_group_versions v JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id WHERE v.academic_term_id = {$src['academic_term_id']}")->fetchColumn();
    $before = $srcChecksum();
    // A fresh request id for every write (one correlation id per user action).
    $ctxManage = fn(): array => $k->ctx(['fee.view', 'fee.manage']);

    // ------------------------------------------------------------ preview and authorization
    $r = $k->get(['action' => 'copy_preview', 'source_term_id' => $src['academic_term_id'], 'target_term_id' => $open['academic_term_id']]);
    $p = $r['body']['data'];
    cp($r['status'] === 200 && array_column($p['will_copy'], 'group_name') === ['Misc (FS-T9 synthetic)', 'Supp (FS-T9 synthetic)'], 'preview lists the groups to copy');
    cp(array_column($p['skipped_groups'], 'why') === ['HAS_VERSION_IN_TARGET'] && $p['skipped_breakdowns'][0]['breakdown_name'] === 'Old Fee', 'preview lists skips: group with a schedule, archived breakdown');
    cp($p['will_copy'][0]['lines'] === 1 && $p['will_copy'][0]['total'] === '350.00', 'preview totals exclude archived breakdowns');
    $body = ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $open['academic_term_id'], 'reason' => 'Reuse last year']];
    cp($k->post('copy_schedule', $body, $k->ctx(['fee.view']))['status'] === 403, 'copy without fee.manage -> 403');
    cp($k->post('copy_schedule', $body, $k->ctx(['fee.view', 'fee.manage'], false))['status'] === 403, 'copy without CSRF -> 403');
    cp($k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $open['academic_term_id']]], $ctxManage())['body']['error'] === 'REASON_REQUIRED', 'copy needs a reason');

    // ------------------------------------------------------------ source and target rules
    $r = $k->post('copy_schedule', ['data' => ['source_term_id' => $open['academic_term_id'], 'target_term_id' => $next['academic_term_id'], 'reason' => 'x']], $ctxManage());
    cp($r['status'] === 422 && $r['body']['error'] === 'COPY_SOURCE_MUST_BE_CLOSED_OR_ARCHIVED', 'source that is Open -> rejected');
    $r = $k->post('copy_schedule', ['data' => ['source_term_id' => $next['academic_term_id'], 'target_term_id' => $open['academic_term_id'], 'reason' => 'x']], $ctxManage());
    cp($r['body']['error'] === 'COPY_SOURCE_MUST_BE_CLOSED_OR_ARCHIVED', 'source that is Upcoming -> rejected');
    $r = $k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $src['academic_term_id'], 'reason' => 'x']], $ctxManage());
    cp($r['body']['error'] === 'COPY_SAME_TERM', 'same term twice -> rejected');

    // ------------------------------------------------------------ copy into the Open term
    $billing = $k->count('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)');
    $r = $k->post('copy_schedule', $body, $ctxManage());
    $res = $r['body']['data'];
    cp($r['status'] === 200 && count($res['created_version_ids']) === 2, 'two Drafts created in the Open target');
    $copies = array_map(fn(int $id) => $k->schedule->version($id), $res['created_version_ids']);
    cp(array_unique(array_column($copies, 'status')) === ['Draft'], 'nothing is activated automatically (FS-02 Copy rule 4)');
    cp($copies[0]['source_kind'] === 'COPY_SCHEDULE' && $copies[0]['source_version_id'] === $mv['fee_group_version_id'], 'copy remembers its source version');
    cp(array_column($copies[0]['lines'], 'fee_id') === [$reg] && $copies[0]['total'] === '350.00', 'archived breakdown skipped; amounts copied');
    cp($copies[1]['lines'][0]['behavior'] === 'One-Time' && $copies[1]['all_programs'] === true, 'behaviour and applicability copied (FS-07 rule 5)');
    cp($srcChecksum() === $before, 'source term unchanged (FS-02 Copy rule 7)');
    cp($k->count('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)') === $billing, 'copy created no billing');
    cp($k->count("SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'FEE_SCHEDULE_COPY'") === 1, 'copy audited once');

    // ------------------------------------------------------------ idempotency: replay and re-run
    $cid = ScheduleKit::cid();
    $r1 = $k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $next['academic_term_id'], 'reason' => 'Upcoming']], $k->ctx(['fee.view', 'fee.manage'], true, $cid));
    $r2 = $k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $next['academic_term_id'], 'reason' => 'Upcoming']], $k->ctx(['fee.view', 'fee.manage'], true, $cid));
    cp(count($r1['body']['data']['created_version_ids']) === 3 && $r2['body']['meta']['idempotent_replay'] === true, 'copy into the Upcoming term (all three groups); replay returns the same result');
    $rerun = $k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $next['academic_term_id'], 'reason' => 'Again']], $ctxManage())['body']['data'];
    cp($rerun['created_version_ids'] === [] && count($rerun['skipped_groups']) === 3, 're-run creates nothing; every group skipped (skip rule)');
    cp($k->count("SELECT COUNT(*) FROM fee_group_versions WHERE academic_term_id = {$next['academic_term_id']}") === 3, 'still exactly three versions in the Upcoming target');

    // ------------------------------------------------------------ target must be Upcoming or Open
    $k->close($open['academic_term_id']);
    $r = $k->post('copy_schedule', ['data' => ['source_term_id' => $src['academic_term_id'], 'target_term_id' => $open['academic_term_id'], 'reason' => 'x']], $ctxManage());
    cp($r['status'] === 422 && $r['body']['error'] === 'COPY_TARGET_MUST_BE_UPCOMING_OR_OPEN', 'target that is Closed -> rejected');
    // An archived source is allowed.
    $st = $k->terms->term($src['academic_term_id']);
    $k->terms->archiveTerm($src['academic_term_id'], ScheduleKit::cid(), ['row_version' => $st['row_version'], 'reason' => 'Old', 'confirm' => true], $k->admin);
    $r = $k->get(['action' => 'copy_preview', 'source_term_id' => $src['academic_term_id'], 'target_term_id' => $next['academic_term_id']]);
    cp($r['status'] === 200, 'an Archived term can be the source');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $failed = true;
} finally {
    try { $pdo->discardEverything(); } catch (Throwable) {}
}

$after = (int) $probe->query('SELECT (SELECT COUNT(*) FROM fee_group_versions) + (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM academic_years)')->fetchColumn();
echo ($after === 0 ? 'CLEAN' : 'NOT CLEAN') . ": schedule/catalogue/term rows $after\n";
if ($failed || $after !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Copy Schedule checks on {$identity['db']} ({$identity['version']}), production sql_mode. Everything was rolled back.\n";
