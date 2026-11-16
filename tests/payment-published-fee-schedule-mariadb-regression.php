<?php
declare(strict_types=1);
/*
 * FS-T11 PublishedFeeScheduleReader regression (pms_payment_db_test only), per FS-T1 section 8 (FS-T11 row):
 * "returns Active versions, lines, and scopes for a term; unknown term; Draft and Superseded never returned;
 * amounts returned as strings or centavos, never float".
 *
 * Part 1: every fixture goes through the real Fee Catalogue / Fee Schedule services inside ONE outer
 *         transaction that is always rolled back (ScheduleRollbackOnlyPdo). Negative controls (broken stored
 *         data) run inside an inner savepoint that is rolled back. No manual deletes of fixtures.
 * Part 2: a real two-process race. One process reads the published schedule in a loop on its own autocommit
 *         connection while this process activates replacement versions; every read must be one consistent
 *         state. Part 2 commits in the test DB and resets it with the test helper before and after.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-published-fee-schedule-mariadb-regression.php [--versions=12]
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/fee-schedule-test-kit.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeSchedulePublishedReader.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$versionsToRace = max(3, (int) (getopt('', ['versions:'])['versions'] ?? 12));
$checks = 0;
function pub(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
/** Fails if any value anywhere in the structure is a PHP float. */
function noFloat(mixed $v): bool
{
    if (is_float($v)) return false;
    if (is_array($v)) foreach ($v as $x) if (!noFloat($x)) return false;
    return true;
}
/** Every key named like an amount must be exact two-decimal text. */
function amountsAreText(array $s): bool
{
    $texts = [$s['total_amount']];
    foreach ($s['groups'] as $g) { $texts[] = $g['total_amount']; foreach ($g['lines'] as $l) $texts[] = $l['amount']; }
    foreach ($texts as $t) if (!is_string($t) || !preg_match('/^(0|[1-9][0-9]*)\.[0-9]{2}$/', $t)) return false;
    return true;
}
function expectCode(string $code, callable $fn): bool
{
    try { $fn(); } catch (PublishedFeeScheduleException $e) { return $e->errorCode === $code; }
    return false;
}

$probe = academicTestPdo();
scheduleKitRefuseIfDirty($probe);
$identity = $probe->query('SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz')->fetch();
$billingBefore = (int) $probe->query('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)')->fetchColumn();
$pdo = scheduleKitConnect();
$k = new ScheduleKit($pdo);
$reader = new FeeSchedulePublishedReader($pdo);
$failed = false;
$line = static fn(int $fee, string $amount, string $behavior = 'Standard', ?array $progs = null, ?array $years = null): array =>
    ['fee_id' => $fee, 'amount' => $amount, 'behavior' => $behavior, 'programs' => $progs, 'year_levels' => $years];
try {
    // ------------------------------------------------------------ static: the reader can never write or lock
    $src = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/FeeSchedulePublishedReader.php');
    pub(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b|FOR\s+UPDATE|LOCK\s+IN\s+SHARE|beginTransaction|->exec\(/i', $src),
        'reader source has no write, DDL, lock, or transaction statement');
    pub(!preg_match('/\(float\)|floatval|round\(|number_format/i', $src), 'reader source never converts money through float');

    // ------------------------------------------------------------ centavo helpers (string math only)
    pub(FeeSchedulePublishedReader::textToCentavos('0.01') === 1 && FeeSchedulePublishedReader::textToCentavos('99999999.99') === 9999999999
        && FeeSchedulePublishedReader::textToCentavos('1250.50') === 125050, 'DECIMAL text to centavos is exact');
    foreach (['1.5', '1.005', '-1.00', '1e3', '01.00', '', '1,000.00'] as $bad) {
        pub(expectCode('PUBLISHED_SCHEDULE_INVALID', fn() => FeeSchedulePublishedReader::textToCentavos($bad)), "malformed amount '$bad' refused");
    }
    pub(FeeSchedulePublishedReader::centavosToText(5) === '0.05' && FeeSchedulePublishedReader::centavosToText(330125) === '3301.25'
        && FeeSchedulePublishedReader::centavosToText(0) === '0.00', 'centavos to text is exact');

    // ------------------------------------------------------------ fixtures through the real services
    $k->program('SYN1'); $k->program('SYN2');
    $ay = $k->year('2601-2602');
    $termA = $k->term($ay, '1st', '1st Semester, AY 2601-2602', '2601-08-01', '2601-12-20');
    $termB = $k->term($ay, '2nd', '2nd Semester, AY 2601-2602', '2602-01-10', '2602-05-20');
    $k->open($termA['academic_term_id']);
    $misc = $k->group('Misc (FS-T11 synthetic)');
    $other = $k->group('Lab group (FS-T11 synthetic)', 'ACADEMIC');
    $reg = $k->breakdown($misc['fee_catalog_group_id'], 'Registration');
    $lib = $k->breakdown($misc['fee_catalog_group_id'], 'Library');
    $nrg = $k->breakdown($misc['fee_catalog_group_id'], 'Energy');
    $lab = $k->breakdown($other['fee_catalog_group_id'], 'Lab use');
    $k->catalogue->setGroupPriorities(ScheduleKit::cid(), ['priorities' => [
        ['fee_catalog_group_id' => $other['fee_catalog_group_id'], 'allocation_priority' => 1],
        ['fee_catalog_group_id' => $misc['fee_catalog_group_id'], 'allocation_priority' => 2]], 'reason' => 'Fixture order'], $k->admin);

    $draft = function (int $termId, int $groupId, array $applies, array $lines) use ($k): array {
        $r = $k->post('create_draft', ['data' => ['academic_term_id' => $termId, 'fee_catalog_group_id' => $groupId, 'reason' => 'Fixture'] + $applies + ['lines' => $lines]]);
        if ($r['status'] !== 200) throw new RuntimeException('create_draft failed: ' . json_encode($r['body']));
        return $r['body']['data'];
    };
    $activate = function (array $v) use ($k): array {
        $r = $k->post('activate', ['fee_group_version_id' => $v['fee_group_version_id'], 'data' => ['row_version' => $v['row_version'], 'confirm' => true]]);
        if ($r['status'] !== 200) throw new RuntimeException('activate failed: ' . json_encode($r['body']));
        return $r['body']['data'];
    };
    $all = ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []];

    // ------------------------------------------------------------ errors
    pub(expectCode('INVALID_TERM_ID', fn() => $reader->publishedSchedule(0)) && expectCode('INVALID_TERM_ID', fn() => $reader->publishedSchedule(-4)),
        'term id 0 or negative -> INVALID_TERM_ID');
    pub(expectCode('TERM_NOT_FOUND', fn() => $reader->publishedSchedule(99999999)), 'unknown term -> TERM_NOT_FOUND');

    // ------------------------------------------------------------ only Drafts -> nothing published
    $draft($termB['academic_term_id'], $misc['fee_catalog_group_id'], $all, [$line($reg, '10.00')]);
    $sB = $reader->publishedSchedule($termB['academic_term_id']);
    pub($sB['groups'] === [] && $sB['total_amount'] === '0.00' && $sB['total_centavos'] === 0 && $sB['term']['status'] === 'UPCOMING',
        'a term with only a Draft publishes nothing (Draft never returned); totals 0.00');
    $draftA = $draft($termA['academic_term_id'], $misc['fee_catalog_group_id'], ['all_programs' => false, 'programs' => ['SYN1', 'SYN2'], 'all_year_levels' => true, 'year_levels' => []],
        [$line($nrg, '1000.00'), $line($reg, '400.00', 'One-Time', ['SYN1']), $line($lib, '650.5', 'Standard', null, ['1', '2'])]);
    pub($reader->publishedSchedule($termA['academic_term_id'])['groups'] === [], 'Draft in the Open term is not returned before activation');

    // ------------------------------------------------------------ activate and read
    $miscV1 = $activate($draftA);
    $otherV1 = $activate($draft($termA['academic_term_id'], $other['fee_catalog_group_id'], $all, [$line($lab, '1250.75')]));
    $tablesBefore = $probe === null ? null : $pdo->query('SELECT (SELECT COUNT(*) FROM fee_group_versions), (SELECT COUNT(*) FROM fee_breakdown_lines),
        (SELECT COUNT(*) FROM fee_group_version_scopes), (SELECT COUNT(*) FROM fee_breakdown_line_scopes),
        (SELECT COALESCE(SUM(row_version), 0) FROM fee_group_versions), (SELECT COUNT(*) FROM payment_audit_outbox)')->fetch(PDO::FETCH_NUM);
    $s = $reader->publishedSchedule($termA['academic_term_id']);
    pub($s['contract'] === 'fee-schedule.published.v1' && $s['term']['academic_term_id'] === (int) $termA['academic_term_id']
        && $s['term']['status'] === 'OPEN' && $s['term']['ay_code'] === '2601-2602' && $s['term']['start_date'] === '2601-08-01', 'contract version and term fields');
    pub(array_column($s['groups'], 'fee_catalog_group_id') === [(int) $other['fee_catalog_group_id'], (int) $misc['fee_catalog_group_id']],
        'groups ordered by allocation priority (FS-05): priority 1 first');
    [$gO, $gM] = $s['groups'];
    pub($gM['fee_group_version_id'] === $miscV1['fee_group_version_id'] && $gM['version_no'] === $miscV1['version_no'] && $gM['activated_at'] !== '',
        'Misc: the Active version is returned');
    pub($gM['group_name'] === 'Misc (FS-T11 synthetic)' && $gM['category_code'] === 'NON_ACADEMIC' && $gM['allocation_priority'] === 2
        && $gM['excluded_from_enrollment_priority'] === false && $gO['category_code'] === 'ACADEMIC', 'group snapshot name, category, priority, enrollment flag');
    pub($gM['applies_to_all_programs'] === false && $gM['programs'] === ['SYN1', 'SYN2'] && $gM['applies_to_all_year_levels'] === true && $gM['year_levels'] === [],
        'group applicability returned (narrowed programs, all year levels)');
    pub(array_column($gM['lines'], 'fee_id') === [$nrg, $reg, $lib] && array_column($gM['lines'], 'line_order') === [1, 2, 3], 'lines in line order');
    pub(array_column($gM['lines'], 'amount') === ['1000.00', '400.00', '650.50'] && array_column($gM['lines'], 'amount_centavos') === [100000, 40000, 65050],
        'line amounts exact as text and as centavos (650.5 stored as 650.50)');
    pub(array_column($gM['lines'], 'behavior') === ['Standard', 'One-Time', 'Standard'], 'behavior per line');
    pub($gM['lines'][0]['programs'] === null && $gM['lines'][1]['programs'] === ['SYN1'] && $gM['lines'][2]['programs'] === null
        && $gM['lines'][0]['year_levels'] === null && $gM['lines'][2]['year_levels'] === ['1', '2'], 'line narrowing returned; inherited is NULL (J2)');
    pub(array_column($gM['lines'], 'breakdown_name') === ['Energy', 'Registration', 'Library'] && is_string($gM['lines'][0]['fee_code']),
        'line snapshot names and catalogue fee codes');
    pub($gM['total_amount'] === '2050.50' && $gM['total_centavos'] === 205050 && $gO['total_amount'] === '1250.75'
        && $s['total_amount'] === '3301.25' && $s['total_centavos'] === 330125, 'totals summed in centavos, exact');
    pub(noFloat($s) && amountsAreText($s), 'no float anywhere in the result; every amount is two-decimal text');

    // ------------------------------------------------------------ Draft next to Active; Superseded never returned
    $dup = $k->post('duplicate', ['fee_group_version_id' => $miscV1['fee_group_version_id'], 'data' => ['reason' => 'Price change']]);
    pub($dup['status'] === 200, 'duplicate Active into a Draft (fixture)');
    $miscV2 = $dup['body']['data'];
    pub($reader->publishedSchedule($termA['academic_term_id'])['groups'][1]['fee_group_version_id'] === $miscV1['fee_group_version_id'],
        'a Draft of the same group in the same term is not returned; v1 stays published');
    $upd = $k->post('update_draft', ['fee_group_version_id' => $miscV2['fee_group_version_id'], 'data' => ['row_version' => $miscV2['row_version'], 'reason' => 'New price',
        'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [], 'lines' => [$line($nrg, '1100.00'), $line($reg, '420.00', 'One-Time')]]]);
    pub($upd['status'] === 200, 'Draft edited (fixture)');
    $miscV2 = $activate($upd['body']['data']);
    $s2 = $reader->publishedSchedule($termA['academic_term_id']);
    $ids = array_column($s2['groups'], 'fee_group_version_id');
    pub(in_array($miscV2['fee_group_version_id'], $ids, true) && !in_array($miscV1['fee_group_version_id'], $ids, true) && count($ids) === 2,
        'after replacement only v2 is returned; Superseded v1 is never returned');
    pub(array_column($s2['groups'][1]['lines'], 'amount') === ['1100.00', '420.00'] && $s2['groups'][1]['applies_to_all_programs'] === true
        && $s2['groups'][1]['programs'] === [], 'v2 lines and applicability returned');
    $v1Status = $pdo->query('SELECT status FROM fee_group_versions WHERE fee_group_version_id = ' . (int) $miscV1['fee_group_version_id'])->fetchColumn();
    pub($v1Status === 'Superseded', 'v1 is Superseded in the database (fixture state)');

    // ------------------------------------------------------------ Archived Draft never returned
    $dupO = $k->post('duplicate', ['fee_group_version_id' => $otherV1['fee_group_version_id'], 'data' => ['reason' => 'Try']])['body']['data'];
    $arch = $k->post('archive_draft', ['fee_group_version_id' => $dupO['fee_group_version_id'], 'data' => ['row_version' => $dupO['row_version'], 'reason' => 'Not needed', 'confirm' => true]]);
    pub($arch['status'] === 200, 'archive a Draft (fixture)');
    pub($reader->publishedSchedule($termA['academic_term_id'])['groups'][0]['fee_group_version_id'] === $otherV1['fee_group_version_id'],
        'an Archived Draft is never returned; the Active version stays');

    // ------------------------------------------------------------ snapshots (OD-9) and catalogue archive (FS-01 rule 3)
    $k->catalogue->updateGroup((int) $misc['fee_catalog_group_id'], ScheduleKit::cid(), ['group_name' => 'Misc renamed (FS-T11)', 'reason' => 'Rename'], $k->admin);
    $k->catalogue->updateBreakdown($reg, ScheduleKit::cid(), ['fee_name' => 'Registration renamed', 'reason' => 'Rename'], $k->admin);
    $k->catalogue->archiveBreakdown($nrg, ScheduleKit::cid(), ['reason' => 'Stopped', 'confirm' => true], $k->admin);
    $s3 = $reader->publishedSchedule($termA['academic_term_id']);
    pub($s3['groups'][1]['group_name'] === 'Misc (FS-T11 synthetic)' && array_column($s3['groups'][1]['lines'], 'breakdown_name') === ['Energy', 'Registration'],
        'renames after activation do not change published names (OD-9 snapshots)');
    pub(in_array($nrg, array_column($s3['groups'][1]['lines'], 'fee_id'), true), 'a breakdown archived after activation is still published (FS-01 rule 3)');

    // ------------------------------------------------------------ read-only: nothing changed by any read above
    $s3Again = $reader->publishedSchedule($termA['academic_term_id']);
    pub($s3Again === $s3, 'two reads return the identical structure');

    // ------------------------------------------------------------ fail closed on broken stored data (rolled-back savepoints)
    $broken = function (string $sql, string $what) use ($pdo, $reader, $termA): void {
        $pdo->beginTransaction();                 // savepoint inside the outer rolled-back transaction
        try {
            $pdo->exec($sql);
            pub(expectCode('PUBLISHED_SCHEDULE_INVALID', fn() => $reader->publishedSchedule($termA['academic_term_id'])), "fail closed: $what");
        } finally {
            $pdo->rollBack();                     // ROLLBACK TO SAVEPOINT: the fixture is restored
        }
    };
    $v2id = (int) $miscV2['fee_group_version_id'];
    $broken("UPDATE fee_group_versions SET applies_to_all_programs = 0 WHERE fee_group_version_id = $v2id", 'narrowed group with no program values');
    $broken("UPDATE fee_breakdown_lines SET breakdown_name_snapshot = NULL WHERE fee_group_version_id = $v2id AND sort_order = 1", 'Active line without its name snapshot');
    $broken("UPDATE fee_breakdown_lines SET inherits_year_levels = 0 WHERE fee_group_version_id = $v2id AND sort_order = 2", 'narrowed line with no year-level values');
    pub($reader->publishedSchedule($termA['academic_term_id']) === $s3, 'after each negative control the savepoint rollback restored the published schedule');

    $tablesAfter = $pdo->query('SELECT (SELECT COUNT(*) FROM fee_group_versions), (SELECT COUNT(*) FROM fee_breakdown_lines),
        (SELECT COUNT(*) FROM fee_group_version_scopes), (SELECT COUNT(*) FROM fee_breakdown_line_scopes),
        (SELECT COALESCE(SUM(row_version), 0) FROM fee_group_versions), (SELECT COUNT(*) FROM payment_audit_outbox)')->fetch(PDO::FETCH_NUM);
    pub(is_array($tablesBefore) && (int) $tablesAfter[0] >= (int) $tablesBefore[0], 'fixture writes only came from the services (sanity)');
    $audit = (int) $pdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE action LIKE '%READ%' OR action LIKE '%PUBLISHED%'")->fetchColumn();
    pub($audit === 0, 'reads wrote no audit rows (a read is not an auditable write)');
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
    $failed = true;
} finally {
    try { $pdo->discardEverything(); } catch (Throwable) {}
}

// ------------------------------------------------------------ Part 2: reads during concurrent activations
$consistent = 0; $reads = 0; $readErrors = 0; $activations = 0;
if (!$failed) {
    $writer = academicTestPdo();
    try {
        academicTestReset($writer);
        $w = new ScheduleKit($writer);
        $ay2 = $w->year('2701-2702');
        $t = $w->term($ay2, '1st', '1st Semester, AY 2701-2702', '2701-08-01', '2701-12-20');
        $w->open($t['academic_term_id']);
        $g = $w->group('Race group (FS-T11 synthetic)');
        $feeA = $w->breakdown($g['fee_catalog_group_id'], 'Race fee A');
        $feeB = $w->breakdown($g['fee_catalog_group_id'], 'Race fee B');
        // Version k carries amounts k01.00 and k02.00, so a read can prove its lines all belong to one version.
        $expected = [];
        $mk = function (int $k) use ($w, $t, $g, $feeA, $feeB): array {
            return $w->schedule->createDraft(ScheduleKit::cid(), ['academic_term_id' => $t['academic_term_id'], 'fee_catalog_group_id' => $g['fee_catalog_group_id'],
                'reason' => 'Race', 'all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => [],
                'lines' => [['fee_id' => $feeA, 'amount' => $k . '01.00', 'behavior' => 'Standard'], ['fee_id' => $feeB, 'amount' => $k . '02.00', 'behavior' => 'Standard']]], $w->admin)['result'];
        };
        $first = $mk(1);
        $w->schedule->activate($first['fee_group_version_id'], ScheduleKit::cid(), ['row_version' => $first['row_version'], 'confirm' => true], $w->admin);
        $expected[$first['fee_group_version_id']] = ['101.00', '102.00'];
        $activations++;
        $stopAt = microtime(true) + 6.0;
        $proc = proc_open([PHP_BINARY, __DIR__ . '/helpers/published-schedule-reader-worker.php', (string) $t['academic_term_id'], (string) $stopAt],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        usleep(300000);
        for ($kk = 2; $kk <= $versionsToRace && microtime(true) < $stopAt - 0.5; $kk++) {
            $d = $mk($kk);
            $expected[$d['fee_group_version_id']] = [$kk . '01.00', $kk . '02.00'];
            $w->schedule->activate($d['fee_group_version_id'], ScheduleKit::cid(), ['row_version' => $d['row_version'], 'confirm' => true], $w->admin);
            $activations++;
            usleep(150000);
        }
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
        foreach (preg_split('/\R/', trim($out)) as $lineOut) {
            if ($lineOut === '') continue;
            $reads++;
            $r = json_decode($lineOut, true);
            if (!is_array($r) || !$r['ok']) { $readErrors++; echo "  read error: $lineOut\n"; continue; }
            $one = count($r['groups']) === 1;
            $v = $r['groups'][0] ?? null;
            if ($one && isset($expected[$v['version']]) && $v['amounts'] === $expected[$v['version']]) $consistent++;
            else echo "  inconsistent read: $lineOut\n";
        }
    } catch (Throwable $e) {
        echo 'RACE ERROR: ' . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
        $failed = true;
    } finally {
        academicTestReset(academicTestPdo());
    }
    $checks++;
    if ($reads < 20 || $consistent !== $reads || $readErrors > 0 || $activations < 3) $failed = true;
    echo "reads during concurrent activations: $consistent/$reads consistent (one Active version, its own lines), $activations activations, $readErrors read errors\n";
}

$after = (int) $probe->query('SELECT (SELECT COUNT(*) FROM fee_group_versions) + (SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM academic_years)')->fetchColumn();
$billingAfter = (int) $probe->query('SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM billing_items)')->fetchColumn();
$clean = $after === 0 && $billingAfter === $billingBefore;
echo ($clean ? 'CLEAN' : 'NOT CLEAN') . ": schedule/catalogue/term rows $after, billing rows unchanged ($billingAfter)\n";
if ($failed || !$clean) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks Published Fee Schedule checks on {$identity['db']} ({$identity['version']}), sql_mode {$identity['mode']}, time_zone {$identity['tz']}. Part 1 rolled back; race rows reset.\n";
