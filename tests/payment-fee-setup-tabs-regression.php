<?php

declare(strict_types=1);

/*
 * FS-T5b static regression: RBAC for academic_term.manage, the feature flag, and the page rules
 * (no banners, pop-ups only, no Reopen/Restore, legacy page untouched). No database writes.
 * Usage: php tests/payment-fee-setup-tabs-regression.php
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
putenv('PAYMENT_FEE_SETUP_TABS_ENABLED='); // start with the flag explicitly empty (ignores local .env)
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

$checks = 0;
function tabsCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        echo "FAIL: $message\n";
        exit(1);
    }
}
function src(string $path): string
{
    $text = file_get_contents(ROOT_PATH . '/' . $path);
    if ($text === false) throw new RuntimeException("Missing $path");
    return $text;
}

// ---------------------------------------------------------------- RBAC (FS-T1 6.6, like fee.activate)
tabsCheck(paymentRoleAllowsPermission('accounting_admin', 'academic_term.manage'), 'accounting_admin bundle has academic_term.manage');
foreach (['accounting_officer', 'cashier', 'mis_admin', 'student'] as $role) {
    tabsCheck(!paymentRoleAllowsPermission($role, 'academic_term.manage'), "$role bundle lacks academic_term.manage (FS-08, ISS-25)");
    tabsCheck(!paymentPermissionDecision($role, 'academic_term.manage', true), "$role is denied even with a stray Core row (role ceiling)");
}
tabsCheck(!paymentPermissionDecision('accounting_admin', 'academic_term.manage', null), 'without a Core row the permission is denied (explicit grant)');
tabsCheck(paymentPermissionDecision('accounting_admin', 'academic_term.manage', true), 'with a granted Core row accounting_admin is allowed');
tabsCheck(!paymentPermissionDecision('accounting_admin', 'academic_term.manage', false), 'a revoked Core row denies');
tabsCheck(!paymentPermissionDecision('accounting_admin', 'fee.activate', null), 'fee.activate still needs its explicit grant');
tabsCheck(in_array('academic_term.manage', paymentPermissionCatalog(), true), 'MIS permission matrix lists academic_term.manage');
tabsCheck(paymentCapabilityImplemented('academic_term.manage'), 'academic_term.manage has an enforcement path');
// Q1-b merge: main deleted database/install.php (c2a1386); new core databases are created from
// database/pms_core_schema.sql, where the grant is seeded and marked DEV SETUP ONLY (production = Core owner, A-9).
$coreSchema = src('database/pms_core_schema.sql');
tabsCheck(str_contains($coreSchema, "('accounting_admin', 'academic_term.manage', 1)") && str_contains($coreSchema, 'DEV SETUP ONLY'),
    'fresh dev core databases seed the grant for accounting_admin, marked DEV SETUP ONLY');
$migration = src('database/migrations/payment_academic_term_manage_grant.sql');
tabsCheck(str_contains($migration, "('accounting_admin', 'academic_term.manage', 1)") && str_contains($migration, 'ON DUPLICATE KEY UPDATE module_key = VALUES(module_key)')
    && !preg_match('/^\s*USE\s/mi', $migration), 'grant migration inserts one row, keeps existing rows, has no USE');
tabsCheck(str_contains(src('database/migrations/payment_academic_term_manage_grant_rollback.sql'), "WHERE role_key = 'accounting_admin' AND module_key = 'academic_term.manage'"),
    'rollback removes only that row');

// ---------------------------------------------------------------- feature flag
tabsCheck(paymentFeeSetupTabsEnabled() === false, 'flag is off when unset');
foreach (['1', 'yes', 'TRUE ', 'on'] as $value) {
    putenv("PAYMENT_FEE_SETUP_TABS_ENABLED=$value");
    tabsCheck(paymentFeeSetupTabsEnabled() === ($value === 'TRUE '), "flag value '$value' " . ($value === 'TRUE ' ? 'turns it on (trimmed, case-insensitive)' : 'keeps it off'));
}
putenv('PAYMENT_FEE_SETUP_TABS_ENABLED=true');
tabsCheck(paymentFeeSetupTabsEnabled(), 'flag "true" turns it on');
putenv('PAYMENT_FEE_SETUP_TABS_ENABLED');
$config = src('config/config.php');
// The menu as config.php builds it, in a child process with the flag on and off.
$menu = static function (string $flag): array {
    $code = 'require "' . str_replace(chr(92), '/', ROOT_PATH) . '/config/config.php"; echo json_encode([$MODULES["payment"]["groups"]["ACCOUNTING ADMIN PORTAL"], array_column($MODULES["payment"]["pages"], "title", "slug")]);';
    $env = getenv();
    $env['PAYMENT_FEE_SETUP_TABS_ENABLED'] = $flag;
    $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
    return (array) json_decode($out, true);
};
[$offGroup, $offPages] = $menu('');
[$onGroup, $onPages] = $menu('true');
tabsCheck($offGroup === ['accounting_admin/payment-fee-policy', 'accounting/fee-setup-configuration', 'accounting_admin/school-sales-catalog']
    && isset($offPages['accounting/fee-setup-configuration']) && !isset($offPages['accounting/fee-setup']), 'flag off: menu unchanged (legacy Fee Setup)');
tabsCheck($onGroup === ['accounting_admin/payment-fee-policy', 'accounting/fee-setup', 'accounting_admin/school-sales-catalog']
    && ($onPages['accounting/fee-setup'] ?? '') === 'Fee Setup' && !isset($onPages['accounting/fee-setup-configuration']), 'flag on: one Fee Setup item opens the new page');
$page = src('modules/payment/pages/accounting/fee-setup.php');
$api = src('modules/payment/api/accounting/academic-terms.php');
tabsCheck(str_contains($page, 'if (!paymentFeeSetupTabsEnabled())') && str_contains($page, 'fee-setup-configuration.php'), 'page sends users to the legacy page when the flag is off');
tabsCheck(str_contains($api, 'if (!paymentFeeSetupTabsEnabled())') && str_contains($api, "'FEATURE_DISABLED'"), 'API refuses when the flag is off');

// ---------------------------------------------------------------- server-side checks in the entry points
tabsCheck(str_contains($page, "requirePaymentPermission('fee.view')") && str_contains($page, "paymentEffectivePermission(\$role, 'academic_term.manage')"), 'page checks fee.view and the term permission');
tabsCheck(str_contains($api, 'verifyCsrfToken($csrf)') && str_contains($api, "paymentEffectivePermission(\$role, 'fee.view')")
    && str_contains($api, 'paymentEffectivePermission($role, AcademicTermApiController::PERMISSION)'), 'API: CSRF and effective permissions computed on the server');

// ---------------------------------------------------------------- UI rules (owner rule 2026-11-13, UI-05)
// Every Fee Setup script (FS-T5b onward) is held to the same UI rules.
$js = implode("
", array_map('src', glob(ROOT_PATH . '/modules/payment/assets/js/fee-setup-*.js') ? array_map(fn($p) => substr($p, strlen(ROOT_PATH) + 1), glob(ROOT_PATH . '/modules/payment/assets/js/fee-setup-*.js')) : []));
$css = src('modules/payment/assets/css/fee-setup-tabs.css');
tabsCheck(!preg_match('/class="(?:[^"]*\s)?alert(?:\s[^"]*)?"/', $page) && !preg_match('/\balert-(danger|warning|success|info)\b/', $page . $js), 'no banner or inline alert markup');
tabsCheck(!preg_match('/(window\.)?\balert\s*\(|\bconfirm\s*\(/', preg_replace('/smsPopup\.(notify|confirm)/', '', $js)), 'no browser alert or confirm dialogs');
tabsCheck(substr_count($js, 'smsPopup.notify') >= 1 && str_contains($js, "function notify(type, title, message)"), 'messages go through smsPopup.notify');
tabsCheck(!preg_match('/data-action="(reopen|restore)[^"]*"|>\s*(Reopen|Restore)\s*</i', $page . $js), 'no Reopen or Restore control (J5.2, OR-03, J5.32)');
tabsCheck(str_contains($js, "'X-Correlation-Id': cid") && str_contains($js, "getAttribute('aria-busy') === 'true'"), 'one correlation id per action and a busy guard (double-click)');
tabsCheck(str_contains($page, 'id="ayArchiveModal"') && str_contains($js, "'archive_year'"), 'Archive Academic Year dialog is built (J5.16)');
// No new colours: every hex value in the page CSS must already exist in the shared kit
// (theme.css, app-redesign.css, sms-popup.css, payment-components.css). Comments are ignored.
$kitCss = strtolower(src('assets/css/theme.css') . src('assets/css/app-redesign.css') . src('assets/css/sms-popup.css')
    . src('modules/payment/assets/css/payment-components.css'));
preg_match_all('/#[0-9a-f]{3,6}\b/i', preg_replace('#/\*.*?\*/#s', '', $css), $pageColours);
$newColours = array_values(array_filter(array_unique(array_map('strtolower', $pageColours[0])), fn(string $c): bool => !str_contains($kitCss, $c)));
tabsCheck($newColours === [], 'no colours outside the shared kit' . ($newColours ? ': ' . implode(', ', $newColours) : ''));
// Every server value written through innerHTML (term_name, reason, message, description) is wrapped in esc().
$unescaped = [];
preg_match_all('/innerHTML\s*=\s*([^;]*);/s', $js, $statements);
foreach ($statements[1] as $statement) {
    // A ternary test such as "t.description ? esc(t.description) : ..." outputs nothing itself.
    // The prefix is taken before the whole property chain (p.source.term_name), not just the last step.
    preg_match_all('/(.{0,4})(?<![\w.])\w+(?:\.\w+)*\.(term_name|reason|message|description|group_name|fee_name|program_name|program_code|group_code|fee_code|archive_reason)\b(\s*\?)?/s', $statement, $uses, PREG_SET_ORDER);
    foreach ($uses as $use) if (!str_ends_with($use[1], 'esc(') && empty($use[3])) $unescaped[] = trim($use[0]);
}
tabsCheck($unescaped === [], 'server text is escaped before it reaches innerHTML' . ($unescaped ? ': ' . implode(', ', $unescaped) : ''));

// ---------------------------------------------------------------- legacy page kept, read-only since FS-T10
// (detailed checks: tests/payment-fee-setup-legacy-readonly-regression.php)
$legacy = src('modules/payment/pages/accounting/fee-setup-configuration.php');
tabsCheck(str_contains($legacy, "\$activePage = 'accounting/fee-setup-configuration';") && str_contains($legacy, "'read_only' => true"), 'legacy page still in place, read-only');

echo "PASS: $checks Fee Setup tabs checks (RBAC, flag, UI rules).\n";
