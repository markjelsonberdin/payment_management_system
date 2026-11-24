<?php

declare(strict_types=1);

/*
 * Legacy FeeSetupService backend regression (test database only).
 *
 * FS-T10c changes (no assertion removed or loosened):
 *   - Re-runnable: the whole run happens inside ONE outer transaction that is always rolled back
 *     (ScheduleRollbackOnlyPdo: the service's own begin/commit/rollBack become savepoints), so the run leaves the
 *     database exactly as it found it. The end of the file proves that with before/after counts.
 *   - No float in the test: amounts go in as strings and stored amounts are compared as exact DECIMAL strings.
 *   - Session: production sql_mode and time_zone +08:00 per session through the shared helper; GLOBAL server
 *     settings are never touched.
 * Fixtures: run tests/seed-fee-setup-backend-test-db.php once on the test DB first (taxonomy + 2 legacy rows).
 */

require_once __DIR__ . '/../modules/payment/includes/FeeSetupService.php';
// Shared helpers: academicTestApplySession() and the rollback-only PDO used by the FS-T8/FS-T9 tests.
require_once __DIR__ . '/helpers/fee-schedule-test-kit.php';

$dsn = (string) getenv('FEE_SETUP_TEST_DSN');
if ($dsn === '') {
    echo "SKIP: FEE_SETUP_TEST_DSN is not set. No database access was attempted.\n";
    exit(77);
}
if (!preg_match('/dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_test')) {
    fwrite(STDERR, "Refusing to run: FEE_SETUP_TEST_DSN must target a database whose name ends in _test.\n");
    exit(2);
}

$pdo = new ScheduleRollbackOnlyPdo(
    $dsn,
    (string) (getenv('FEE_SETUP_TEST_USER') ?: 'root'),
    (string) (getenv('FEE_SETUP_TEST_PASS') ?: ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
// Second guard: the server must agree that this is a *_test database on localhost.
$who = $pdo->query('SELECT DATABASE() AS db, USER() AS session_user')->fetch();
$whoHost = substr((string) $who['session_user'], strrpos((string) $who['session_user'], '@') + 1);
if (!is_string($who['db']) || !str_ends_with($who['db'], '_test') || !in_array($whoHost, ['localhost', '127.0.0.1', '::1'], true)) {
    fwrite(STDERR, "Refusing to run: connected to " . var_export($who['db'], true) . " as {$who['session_user']}.\n");
    exit(2);
}
academicTestApplySession($pdo);
$session = $pdo->query('SELECT @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS tz, VERSION() AS version')->fetch();

/** Row counts that must be identical before and after a run (the run must leave no trace). */
function backendFootprint(PDO $pdo): array
{
    return $pdo->query(
        "SELECT (SELECT COUNT(*) FROM fees) AS fees, (SELECT COUNT(*) FROM fee_versions) AS versions,
                (SELECT COUNT(*) FROM fee_applicability) AS scopes,
                (SELECT COUNT(*) FROM fees WHERE fee_type_id IS NULL AND fee_code IS NULL AND identity_status IS NULL) AS legacy"
    )->fetch();
}
$footprintBefore = backendFootprint($pdo);

$checks = 0;
$auditEvents = [];
$service = new FeeSetupService($pdo, static function (string $action, string $detail) use (&$auditEvents): void {
    $auditEvents[] = [$action, $detail];
});

function check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException("Assertion failed: $message");
    }
}

function expectFeeError(string $code, callable $operation): void
{
    try {
        $operation();
    } catch (FeeSetupException $e) {
        check($e->errorCode === $code, "Expected $code, received {$e->errorCode}");
        return;
    }
    throw new RuntimeException("Expected FeeSetupException $code");
}

function scopeAll(): array
{
    return [[
        'course' => null,
        'year_level' => null,
        'applies_to_all_courses' => true,
        'applies_to_all_year_levels' => true,
    ]];
}

/** Amounts are strings (exact DECIMAL text), never float. */
function versionInput(string $year = '2098-2099', string $semester = '1st', string $amount = '1200.00'): array
{
    return [
        'academic_year' => $year,
        'semester' => $semester,
        'amount' => $amount,
        'behavior' => 'Standard',
        'is_required' => true,
        'description' => 'Isolated backend regression record.',
        'applicability' => scopeAll(),
    ];
}

$actorId = 990001;
$taxonomy = $service->taxonomy();
check(count($taxonomy) === 2, 'taxonomy contains exactly two groups');
check(array_sum(array_map(static fn(array $group): int => count($group['types']), $taxonomy)) === 8, 'taxonomy contains exactly eight types');

$typeIds = [];
foreach ($taxonomy as $group) {
    foreach ($group['types'] as $type) {
        $typeIds[$type['type_code']] = $type['fee_type_id'];
    }
}

$legacyCountBefore = count($service->legacyFees());
$catalogBefore = count($service->catalog());

$identity = $service->createIdentity([
    'fee_code' => ' test-backend-001 ',
    'fee_name' => 'Backend Test Fee',
    'fee_type_id' => $typeIds['MISCELLANEOUS'],
    'identity_status' => 'Active',
    'description' => 'Backend-only isolated test.',
], $actorId);
$feeId = $identity['fee_id'];
check($identity['fee_code'] === 'TEST-BACKEND-001', 'fee code is canonical uppercase');
check($identity['identity_status'] === 'Active', 'new identity starts Active');

$stored = $pdo->query("SELECT category_id, default_amount, is_required, status FROM fees WHERE fee_id=$feeId")->fetch();
check($stored['category_id'] === null, 'new identity has no legacy category');
check($stored['default_amount'] === '0.00', 'new identity has zero legacy default amount (exact DECIMAL 0.00)');
check((int) $stored['is_required'] === 0, 'new identity has false legacy required flag');
check($stored['status'] === 'Inactive', 'new identity is isolated from legacy billing');
check(count($service->catalog()) === $catalogBefore + 1, 'managed catalog includes the new identity');
check(count($service->legacyFees()) === $legacyCountBefore, 'managed identity is excluded from legacy list');

expectFeeError('FEE_CODE_EXISTS', static fn() => $service->createIdentity([
    'fee_code' => 'TEST-BACKEND-001',
    'fee_name' => 'Duplicate Test Fee',
    'fee_type_id' => $typeIds['TUITION'],
    'identity_status' => 'Active',
], $actorId));

expectFeeError('FEE_CODE_IMMUTABLE', static fn() => $service->updateIdentity($feeId, [
    'fee_code' => 'TEST-BACKEND-CHANGED',
], $actorId));

$updated = $service->updateIdentity($feeId, [
    'fee_name' => 'Backend Test Fee Corrected',
    'fee_type_id' => $typeIds['SUPPLEMENTARY'],
], $actorId);
check($updated['fee_name'] === 'Backend Test Fee Corrected', 'display name correction succeeds');
check($updated['fee_type_id'] === $typeIds['SUPPLEMENTARY'], 'type correction succeeds before versions exist');

$versionOne = $service->createDraftVersion($feeId, versionInput(), $actorId);
check($versionOne['version_no'] === 1, 'first version number is one');
check($versionOne['effective_status'] === 'Draft', 'new version starts Draft');
check((int) $versionOne['created_by'] === $actorId && (int) $versionOne['updated_by'] === $actorId, 'actor is stored on version creation');
check(count($versionOne['applicability']) === 1, 'draft applicability is created atomically');

expectFeeError('FEE_TYPE_LOCKED', static fn() => $service->updateIdentity($feeId, [
    'fee_type_id' => $typeIds['TUITION'],
], $actorId));

$editedDraft = $service->updateDraftVersion($versionOne['fee_version_id'], versionInput('2098-2099', '1st', '1350.50'), $actorId);
// The stored DECIMAL is compared as exact text. The legacy service still returns the amount as a PHP float
// (FS-T10c finding), so its returned value is compared through its string form, with no float arithmetic here.
$storedAmount = $pdo->query('SELECT amount FROM fee_versions WHERE fee_version_id=' . (int) $versionOne['fee_version_id'])->fetchColumn();
check($storedAmount === '1350.50', 'Draft financial fields are editable (stored amount is exactly 1350.50)');
check((string) $editedDraft['amount'] === '1350.5', 'Draft financial fields are editable (returned amount is 1350.5)');

expectFeeError('DUPLICATE_APPLICABILITY', static fn() => $service->replaceDraftApplicability(
    $versionOne['fee_version_id'],
    array_merge(scopeAll(), scopeAll()),
    $actorId
));

$specificScopes = [[
    'course' => 'BSIT',
    'year_level' => '2nd Year',
    'applies_to_all_courses' => false,
    'applies_to_all_year_levels' => false,
]];
$scoped = $service->replaceDraftApplicability($versionOne['fee_version_id'], $specificScopes, $actorId);
check($scoped['applicability'][0]['course'] === 'BSIT', 'specific applicability is persisted');

$active = $service->activateVersion($versionOne['fee_version_id'], $actorId);
check($active['effective_status'] === 'Active' && $active['activated_at'] !== null, 'Draft transitions to Active');
expectFeeError('VERSION_NOT_DRAFT', static fn() => $service->updateDraftVersion(
    $versionOne['fee_version_id'], versionInput('2098-2099', '1st', '1400.00'), $actorId
));

// FS-T10c: this block was written on 2026-09-26, before commit 0af6665 (2026-09-28) added the
// one-version-per-fee-per-term rule (service check assertVersionTermAvailable + unique key uq_fee_versions_term;
// FS-T1 gap analysis L5/L6). Under that rule a second version in the SAME term can no longer be created, so the old
// "activate v2 while v1 is Active -> ACTIVE_VERSION_EXISTS" path cannot be reached. The duplicate is now stopped one
// step earlier and at two layers; both are asserted here, and v2 is created in another term to keep the numbering check.
expectFeeError('VERSION_TERM_EXISTS', static fn() => $service->createDraftVersion($feeId, versionInput('2098-2099', '1st', '1500.00'), $actorId));
$versionTwo = $service->createDraftVersion($feeId, versionInput('2098-2099', '2nd', '1500.00'), $actorId);
check($versionTwo['version_no'] === 2, 'sequential numbering uses the next version number');
$termRefusedByDatabase = false;
try {
    // Bypass the service on purpose: the database itself must refuse a second version in v1's term.
    $pdo->exec("UPDATE fee_versions SET semester='1st' WHERE fee_version_id=" . (int) $versionTwo['fee_version_id']);
} catch (PDOException $e) {
    $termRefusedByDatabase = $e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_fee_versions_term');
}
check($termRefusedByDatabase, 'database unique key uq_fee_versions_term refuses a second version in the same term');
check($pdo->query('SELECT semester FROM fee_versions WHERE fee_version_id=' . (int) $versionTwo['fee_version_id'])->fetchColumn() === '2nd',
    'the refused change left version 2 untouched');

$archivedDraft = $service->archiveVersion($versionTwo['fee_version_id'], $actorId);
check($archivedDraft['effective_status'] === 'Archived', 'Draft transitions to Archived');
expectFeeError('VERSION_IMMUTABLE', static fn() => $service->archiveVersion($versionTwo['fee_version_id'], $actorId));

expectFeeError('IDENTITY_HAS_OPEN_VERSIONS', static fn() => $service->archiveIdentity($feeId, $actorId));
$archivedActive = $service->archiveVersion($versionOne['fee_version_id'], $actorId);
check($archivedActive['effective_status'] === 'Archived', 'Active transitions to Archived');
$archivedIdentity = $service->archiveIdentity($feeId, $actorId);
check($archivedIdentity['identity_status'] === 'Archived', 'identity archives after all versions archive');
expectFeeError('IDENTITY_ARCHIVED', static fn() => $service->createDraftVersion($feeId, versionInput('2099-2100'), $actorId));

$legacy = $service->legacyFees()[0] ?? null;
check(is_array($legacy), 'an unresolved legacy fee exists for classification tests');
$legacyId = (int) $legacy['fee_id'];
$legacyBefore = $pdo->query("SELECT category_id, default_amount, is_required, status FROM fees WHERE fee_id=$legacyId")->fetch();
$legacyVersionCountBefore = (int) $pdo->query("SELECT COUNT(*) FROM fee_versions WHERE fee_id=$legacyId")->fetchColumn();
$classification = [
    'fee_code' => 'LEGACY-BACKEND-TEST',
    'fee_type_id' => $typeIds['LABORATORY'],
    'identity_status' => 'Active',
    'version' => versionInput('2099-2100', '2nd', '777.77'),
    'applicability' => scopeAll(),
];
$classification['version']['applicability'] = null;
$preview = $service->previewLegacyClassification($legacyId, $classification);
check($preview['proposed']['identity_status'] === 'Active', 'classification preview requires Active identity');
check((int) $pdo->query("SELECT COUNT(*) FROM fee_versions WHERE fee_id=$legacyId")->fetchColumn() === $legacyVersionCountBefore, 'classification preview writes nothing');

$classified = $service->commitLegacyClassification($legacyId, $classification, $actorId);
check($classified['identity_status'] === 'Active', 'classification creates an Active managed identity');
check(count($classified['versions']) === 1 && $classified['versions'][0]['effective_status'] === 'Draft', 'classification creates one initial Draft');
$legacyAfter = $pdo->query("SELECT category_id, default_amount, is_required, status FROM fees WHERE fee_id=$legacyId")->fetch();
check($legacyAfter === $legacyBefore, 'classification preserves all legacy compatibility fields');
expectFeeError('LEGACY_FEE_ALREADY_CLASSIFIED', static fn() => $service->commitLegacyClassification(
    $legacyId, $classification, $actorId
));

$otherLegacy = $service->legacyFees()[0] ?? null;
check(is_array($otherLegacy), 'another unresolved legacy fee exists for rollback test');
$otherLegacyId = (int) $otherLegacy['fee_id'];
$beforeConflict = $pdo->query("SELECT fee_code,fee_type_id,identity_status FROM fees WHERE fee_id=$otherLegacyId")->fetch();
expectFeeError('FEE_CODE_EXISTS', static fn() => $service->commitLegacyClassification(
    $otherLegacyId, $classification, $actorId
));
$afterConflict = $pdo->query("SELECT fee_code,fee_type_id,identity_status FROM fees WHERE fee_id=$otherLegacyId")->fetch();
check($afterConflict === $beforeConflict, 'failed classification rolls back identity changes');
check((int) $pdo->query("SELECT COUNT(*) FROM fee_versions WHERE fee_id=$otherLegacyId")->fetchColumn() === 0, 'failed classification creates no version');

$failingAuditService = new FeeSetupService($pdo, static function (): void {
    throw new RuntimeException('Simulated Core audit outage.');
});
$auditFailureIdentity = $failingAuditService->createIdentity([
    'fee_code' => 'TEST-AUDIT-FAILURE',
    'fee_name' => 'Audit Failure Test',
    'fee_type_id' => $typeIds['MISCELLANEOUS'],
    'identity_status' => 'Active',
], $actorId);
check($auditFailureIdentity['fee_id'] > 0, 'audit failure does not roll back committed Payment data');
check(count($auditEvents) >= 8, 'successful mutations emitted audit events');

$apiSource = (string) file_get_contents(__DIR__ . '/../modules/payment/api/accounting/fee-setup.php');
check(str_contains($apiSource, 'requireAuth()'), 'API requires authentication');
// FS-T10c: the single 'payment.fee_setup' permission was split on 2026-10-03 (commit 5d6b6cd) into fee.view for reads
// and fee.manage / fee.activate for writes. The check now asserts all three instead of the retired name.
check(str_contains($apiSource, "requirePaymentPermission('fee.view')"), 'API requires the Fee Setup view permission for every request');
check(str_contains($apiSource, "requirePaymentPermission(\$action === 'activate_version' ? 'fee.activate' : 'fee.manage')"),
    'API requires fee.manage for writes and fee.activate for activation');
check(str_contains($apiSource, "throw new FeeSetupException('LEGACY_FEE_SETUP_READ_ONLY'"), 'API refuses every write since FS-T10 (legacy screen is view-only)');
check(str_contains($apiSource, 'verifyCsrfToken'), 'API validates CSRF on POST');

// Re-runnable: throw away everything this run wrote, then prove the database is exactly as before.
// (If an assertion fails earlier, the script exits and the server rolls the open transaction back on disconnect.)
$pdo->discardEverything();
$footprintAfter = backendFootprint($pdo);
check($footprintAfter == $footprintBefore, 'run left no trace (fees, versions, scopes, legacy rows unchanged: '
    . json_encode($footprintBefore) . ' -> ' . json_encode($footprintAfter) . ')');
check((int) $footprintAfter['legacy'] >= 2, 'both test-only legacy fixtures are still unclassified for the next run');

echo "Fee Setup backend regression passed: $checks checks on {$who['db']} ({$session['version']}), "
    . "sql_mode {$session['mode']}, time_zone {$session['tz']}. Everything was rolled back.\n";
