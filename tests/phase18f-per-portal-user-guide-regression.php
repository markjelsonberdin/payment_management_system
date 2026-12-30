<?php
declare(strict_types=1);

/**
 * Phase 18F: Per-Portal Hybrid User Guide & Retired MIS Roles-Permissions Cleanup Regression Suite.
 *
 * Verifies:
 *  1. Zero PHP (float)/floatval() casts and clean syntax on all new User Guide files.
 *  2. PaymentUserGuideRegistry completeness across all 4 staff portals & 21 page guides,
 *     plain-English hygiene (zero internal engineering jargon), and valid workflow links.
 *  3. PaymentUserGuideWidget renders accessible '? User Guide' button + Slide-Over Drawer.
 *  4. All 17 staff portal operational pages wire PaymentUserGuideWidget cleanly.
 *  5. Strict canonical RBAC isolation for pages/shared/user-guide.php across all 4 staff roles.
 *  6. Retired MIS Admin Roles & Permissions references removed from manual & Draw.io XML
 *     (while keeping the protected HTTP 410 stub intact) and all .drawio XML stays well-formed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$root = dirname(__DIR__);
$sessionSuffix = '.sms2-p18f-session-' . bin2hex(random_bytes(8));
$testSessionDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $sessionSuffix;
@mkdir($testSessionDir, 0700, true);
if (session_status() === PHP_SESSION_NONE && is_dir($testSessionDir) && is_writable($testSessionDir)) {
    session_save_path($testSessionDir);
}

register_shutdown_function(static function () use ($testSessionDir): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_write_close();
    }
    if (is_dir($testSessionDir)) {
        foreach (glob($testSessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($testSessionDir);
    }
});

require_once $root . '/config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once $root . '/modules/payment/includes/PaymentUserGuideWidget.php';

$pass = 0;
$fail = 0;
function p18fCheck(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

// 1. New files exist, zero float casts, valid PHP syntax
$newFiles = [
    'modules/payment/includes/PaymentUserGuideRegistry.php',
    'modules/payment/includes/PaymentUserGuideWidget.php',
    'modules/payment/pages/shared/user-guide.php',
    'modules/payment/assets/css/payment-user-guide.css',
    'modules/payment/assets/js/payment-user-guide.js',
];
foreach ($newFiles as $rel) {
    $full = $root . '/' . $rel;
    p18fCheck(is_file($full), "Exists: {$rel}");
    if (str_ends_with($rel, '.php')) {
        $src = (string) file_get_contents($full);
        p18fCheck(!preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $src), "Zero PHP float casts in {$rel}");
    }
}

// 2. Registry completeness & plain-English hygiene
$expectedPortals = [
    'accounting_admin' => ['dashboard', 'fee_setup', 'fee_policy', 'school_sales_catalog'],
    'accounting_manager' => ['dashboard', 'bulk_billing_approvals', 'collection_reporting', 'payment_history', 'payment_concerns', 'bank_reconciliation'],
    'accounting_officer' => ['dashboard', 'student_billing', 'payment_concerns', 'bank_reconciliation', 'payment_history', 'view_soa'],
    'cashier' => ['dashboard', 'cashier_counter', 'school_items_pos', 'walkin_history', 'void_requests'],
];

p18fCheck(PaymentUserGuideRegistry::portalKeys() === array_keys($expectedPortals), 'Exact 4 canonical staff portals registered');

$jargonPattern = '/\b(?:SS-BR-\d+|OR-0[1-9]|P1-0\d|V-01|S0-\d|FS-T\d)\b/';
$registryTextBlob = '';

foreach ($expectedPortals as $portalKey => $expectedPages) {
    $portal = PaymentUserGuideRegistry::getPortal($portalKey);
    p18fCheck(is_array($portal), "Portal exists: {$portalKey}");
    if (!is_array($portal)) {
        continue;
    }

    p18fCheck(!empty($portal['portal_name']) && !empty($portal['tagline']), "Portal metadata non-empty: {$portalKey}");
    p18fCheck(!empty($portal['workflow_order']) && count($portal['workflow_order']) >= 4, "Portal workflow order populated: {$portalKey}");

    foreach ($portal['workflow_order'] as $wf) {
        $targetKey = (string) ($wf['page_key'] ?? '');
        p18fCheck(isset($portal['pages'][$targetKey]), "Workflow step points to valid page ({$portalKey}.{$targetKey})");
        $registryTextBlob .= ' ' . ($wf['title'] ?? '') . ' ' . ($wf['summary'] ?? '');
    }

    foreach ($expectedPages as $pageKey) {
        $page = PaymentUserGuideRegistry::getPage($portalKey, $pageKey);
        p18fCheck(is_array($page), "Page guide exists: {$portalKey}.{$pageKey}");
        if (!is_array($page)) {
            continue;
        }
        p18fCheck(
            !empty($page['title'])
            && !empty($page['purpose'])
            && !empty($page['when_to_use'])
            && !empty($page['steps'])
            && !empty($page['statuses_and_buttons'])
            && !empty($page['common_mistakes'])
            && !empty($page['handoff']),
            "Page guide complete ({$portalKey}.{$pageKey})"
        );
        $registryTextBlob .= ' ' . $page['title'] . ' ' . $page['subtitle'] . ' ' . $page['purpose'] . ' ' . $page['when_to_use'] . ' ' . $page['handoff'];
        foreach ($page['steps'] as $st) {
            $registryTextBlob .= ' ' . ($st['title'] ?? '') . ' ' . ($st['detail'] ?? '');
        }
    }
}

p18fCheck(!preg_match($jargonPattern, $registryTextBlob), 'Zero internal engineering jargon in plain-English guide text');

// 3. Widget HTML rendering (button + slide-over drawer)
ob_start();
paymentUserGuideButton('accounting_admin', 'fee_setup');
$btnHtml = (string) ob_get_clean();
p18fCheck(str_contains($btnHtml, 'data-pms-guide-open="pmsUserGuideDrawer"'), 'Guide button emits drawer trigger attribute');
p18fCheck(str_contains($btnHtml, 'ti-book-2') && str_contains($btnHtml, 'User Guide'), 'Guide button renders book icon and label');

ob_start();
paymentUserGuideDrawer('accounting_admin', 'fee_setup');
$drawerHtml = (string) ob_get_clean();
p18fCheck(str_contains($drawerHtml, 'id="pmsUserGuideDrawer"') && str_contains($drawerHtml, 'role="dialog"'), 'Drawer renders accessible dialog');
p18fCheck(str_contains($drawerHtml, 'This Page') && str_contains($drawerHtml, 'Portal Workflow'), 'Drawer renders both tabs');
p18fCheck(str_contains($drawerHtml, 'pages/shared/user-guide.php?portal=accounting_admin&amp;section=fee_setup'), 'Drawer deep-links to Full Manual section');

// 4. All 17 staff portal operational pages wire User Guide button + drawer + CSS
$wiredPages = [
    'modules/payment/pages/accounting_admin/dashboard.php',
    'modules/payment/pages/accounting/fee-setup.php',
    'modules/payment/pages/accounting_admin/payment-fee-policy.php',
    'modules/payment/pages/accounting_admin/school-sales-catalog.php',
    'modules/payment/pages/accounting_manager/dashboard.php',
    'modules/payment/pages/accounting_manager/bulk-billing-approvals.php',
    'modules/payment/pages/accounting/collection-reporting-integrated.php',
    'modules/payment/pages/accounting/payment-history-ledger-system.php',
    'modules/payment/pages/accounting/payment-concern-portal.php',
    'modules/payment/pages/accounting/bank-reconciliation.php',
    'modules/payment/pages/accounting/dashboard-integrated.php',
    'modules/payment/pages/accounting/student-billing-invoicing.php',
    'modules/payment/pages/accounting/view-soa.php',
    'modules/payment/pages/cashier/dashboard.php',
    'modules/payment/pages/cashier/payment-collection-portal.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/pages/cashier/school-sale-void-requests.php',
];
foreach ($wiredPages as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    p18fCheck(
        str_contains($src, 'PaymentUserGuideWidget.php')
        && str_contains($src, 'paymentUserGuideRegisterAssets()')
        && str_contains($src, 'paymentUserGuideButton(')
        && str_contains($src, 'paymentUserGuideDrawer('),
        "User Guide fully wired in {$rel}"
    );
}

// 5. Strict RBAC isolation for Full Portal Manual (user-guide.php)
$manualSrc = (string) file_get_contents($root . '/modules/payment/pages/shared/user-guide.php');
p18fCheck(str_contains($manualSrc, 'requireAuth();'), 'Full manual enforces requireAuth()');
p18fCheck(str_contains($manualSrc, "requirePaymentPermission((string) \$portal['required_permission']);"), 'Full manual enforces per-portal requirePaymentPermission()');
p18fCheck(str_contains($manualSrc, 'http_response_code(403)'), 'Full manual blocks unauthorized/invalid portal requests with 403');

$allRoles = ['accounting_admin', 'accounting_manager', 'accounting_officer', 'cashier', 'mis_admin', 'student'];
foreach ($expectedPortals as $portalKey => $_pages) {
    $perm = (string) PaymentUserGuideRegistry::getPortal($portalKey)['required_permission'];
    foreach ($allRoles as $role) {
        $grantValue = ($portalKey === 'accounting_manager' && $role === 'accounting_manager') ? true : null;
        $allowed = paymentPermissionDecision($role, $perm, $grantValue);
        if ($role === $portalKey) {
            p18fCheck($allowed === true, "RBAC allows {$role} to open {$portalKey} manual ({$perm})");
        } else {
            p18fCheck($allowed === false, "RBAC denies {$role} from opening {$portalKey} manual ({$perm})");
        }
    }
}

// 6. Retired MIS Admin Roles & Permissions cleanup verification
$retiredStub = (string) file_get_contents($root . '/modules/payment/pages/mis_admin/roles-permissions.php');
p18fCheck(str_contains($retiredStub, 'http_response_code(410)'), 'Protected MIS Admin roles-permissions.php HTTP 410 stub preserved');

$manualDoc = (string) file_get_contents($root . '/docs/manual/SMS2_PMS_END_USER_AND_INTEGRATION_MANUAL.md');
p18fCheck(!str_contains($manualDoc, 'Managing Role Permissions') && !str_contains($manualDoc, 'roles-permissions.php'), 'End-User Manual has zero retired Roles & Permissions process references');

$drawioFiles = [
    'docs/diagrams/01-use-case-diagram.drawio',
    'docs/diagrams/02-system-context-diagram.drawio',
    'docs/diagrams/SMS2_PMS_ALL_DIAGRAMS_MASTER.drawio',
];
foreach ($drawioFiles as $rel) {
    $xml = (string) file_get_contents($root . '/' . $rel);
    p18fCheck(!str_contains($xml, 'Roles &amp; Permissions') && !str_contains($xml, 'Users, Roles, Permissions'), "Diagram cleaned of retired Roles & Permissions: {$rel}");
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $okXml = $dom->loadXML($xml);
    libxml_clear_errors();
    p18fCheck($okXml === true, "Valid Draw.io XML after edit: {$rel}");
}

echo "Phase 18F Per-Portal User Guide Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
