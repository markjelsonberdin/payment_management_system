<?php
/**
 * SMS 2 - Sidebar Navigation
 * Expects: optional $activeModule (string), optional $activePage (string)
 */
if (!isset($MODULES)) {
    require_once __DIR__ . '/../config/config.php';
}
require_once __DIR__ . '/authentication.php';
require_once __DIR__ . '/module-controls.php';
require_once __DIR__ . '/nav-icons.php';

$activeModule = $activeModule ?? '';
$activePage   = $activePage ?? '';
$roleKey = getCurrentUserRoleKey();
$isStudentPortal = $activeModule === 'student_portal';
$visibleModules = getVisibleModules($MODULES);
$securitySettingsModule = '';
foreach ($visibleModules as $securityModuleKey => $_securityModule) {
    $securitySettingsModule = (string) $securityModuleKey;
    break;
}
$moduleHasSecuritySettingsPage = false;
if ($securitySettingsModule !== '' && isset($visibleModules[$securitySettingsModule]['pages'])) {
    foreach ((array) $visibleModules[$securitySettingsModule]['pages'] as $securityPage) {
        if (($securityPage['slug'] ?? '') === 'security-settings') {
            $moduleHasSecuritySettingsPage = true;
            break;
        }
    }
}

$studentNavGroups = [
    'Financial' => [
        ['slug' => 'account-balance',  'href' => BASE_URL . '/modules/student-portal/pages/account-balance.php',  'icon' => 'fa-wallet',  'label' => 'Account Balance',  'locked' => false],
        ['slug' => 'payment-history',  'href' => BASE_URL . '/modules/student-portal/pages/payment-history.php',  'icon' => 'fa-receipt', 'label' => 'Payment History',  'locked' => false],
        ['slug' => 'payment-concern',  'href' => BASE_URL . '/modules/student-portal/pages/student-concern-portal.php',  'icon' => 'fa-exclamation-circle', 'label' => 'Payment Concern',  'locked' => false],
    ],
    'System' => [
        ['slug' => 'security-settings', 'href' => BASE_URL . '/account/module-security.php?module=student_portal', 'icon' => 'fa-shield-alt', 'label' => 'Security Settings', 'locked' => false],
    ],
];

?>
<aside class="sms-sidebar" id="smsSidebar" aria-label="Main navigation">
    <nav class="sidebar-nav" id="smsSidebarAccordion">
        <ul class="nav flex-column">
            <?php if ($isStudentPortal): ?>
                <?php foreach ($studentNavGroups as $groupLabel => $groupItems): ?>
                    <li class="nav-item sidebar-group-label">
                        <span class="nav-link sidebar-group-heading"><?= htmlspecialchars($groupLabel) ?></span>
                    </li>
                    <?php foreach ($groupItems as $item): ?>
                        <?php
                        $isLocked  = !empty($item['locked']);
                        $linkClass = ($activeModule === 'student_portal' && $activePage === $item['slug']) ? 'active' : '';
                        if ($isLocked) { $linkClass .= ' nav-link-locked'; }
                        ?>
                        <li class="nav-item">
                            <?php if ($isLocked): ?>
                                <span class="nav-link sidebar-sub <?= $linkClass ?>"
                                      data-title="<?= htmlspecialchars($item['label']) ?> (Locked)"
                                      title="<?= htmlspecialchars($item['label']) ?> — Pay Research Forum to unlock"
                                      style="cursor:not-allowed;opacity:0.5;">
                                    <i class="fas fa-lock me-1" aria-hidden="true" style="font-size:0.75rem;"></i>
                                    <i class="fas <?= htmlspecialchars($item['icon']) ?>" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars($item['label']) ?></span>
                                </span>
                            <?php else: ?>
                                <a class="nav-link sidebar-sub <?= $linkClass ?>"
                                   href="<?= htmlspecialchars($item['href']) ?>"
                                   data-title="<?= htmlspecialchars($item['label']) ?>"
                                   title="<?= htmlspecialchars($item['label']) ?>">
                                    <i class="fas <?= htmlspecialchars($item['icon']) ?>" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars($item['label']) ?></span>
                                </a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                <?php endforeach; ?>

            <?php else: ?>
                <?php
                $paymentRoleKey = smsNormalizeRoleKey($roleKey);
                $paymentGroupLabelsByRole = [
                    'accounting_manager' => [
                        'ACCOUNTING MANAGER PORTAL' => 'FINANCIAL OVERSIGHT',
                    ],
                    'accounting_admin' => [
                        'ACCOUNTING ADMIN PORTAL' => 'CONFIGURATIONS',
                    ],
                    'accounting_officer' => [
                        'ACCOUNTING PORTAL' => 'ACCOUNTING PORTAL',
                    ],
                    'cashier' => [
                        'CASHIER PORTAL' => 'CASHIER PORTAL',
                    ],
                ];
                $paymentAllowedGroupsByRole = [
                    'accounting_manager' => ['ACCOUNTING MANAGER PORTAL'],
                    'accounting_admin'   => ['ACCOUNTING ADMIN PORTAL'],
                    'accounting_officer' => ['ACCOUNTING PORTAL'],
                    'cashier'            => ['CASHIER PORTAL'],
                    'mis_admin'          => ['Users', 'Integrations', 'Security'],
                ];
                ?>
                <li class="nav-item sidebar-group-label">
                    <span class="nav-link sidebar-group-heading">Dashboard</span>
                </li>
                <li class="nav-item">
                    <?php
                    $isPaymentDashboardPage = $activeModule === 'payment' && in_array((string) $activePage, ['accounting/dashboard', 'accounting_manager/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true);
                    $dashboardOverviewUrl = BASE_URL . '/dashboard/index.php';
                    if ($paymentRoleKey === 'accounting_officer') {
                        $dashboardOverviewUrl = BASE_URL . '/modules/payment/pages/accounting/dashboard.php';
                    } elseif ($paymentRoleKey === 'accounting_manager') {
                        $dashboardOverviewUrl = BASE_URL . '/modules/payment/pages/accounting_manager/dashboard.php';
                    } elseif ($paymentRoleKey === 'accounting_admin') {
                        $dashboardOverviewUrl = BASE_URL . '/modules/payment/pages/accounting_admin/dashboard.php';
                    }
                    ?>
                    <?php $dashboardLabel = in_array($paymentRoleKey, ['accounting_officer', 'accounting_manager', 'accounting_admin', 'cashier', 'mis_admin'], true) ? 'Dashboard' : 'Overview'; ?>
                    <a class="nav-link sidebar-sub <?= ($activeModule === 'dashboard' || $isPaymentDashboardPage) ? 'active' : '' ?>"
                       href="<?= htmlspecialchars($dashboardOverviewUrl) ?>"
                       data-title="<?= htmlspecialchars($dashboardLabel) ?>"
                       title="<?= htmlspecialchars($dashboardLabel) ?>">
                        <i class="fas fa-th-large" aria-hidden="true"></i>
                        <span><?= htmlspecialchars($dashboardLabel) ?></span>
                    </a>
                </li>

                <?php foreach ($visibleModules as $navModuleKey => $module): ?>
                    <?php
                    $isModuleActive = ($activeModule === $navModuleKey);
                    $moduleFolder = $navModuleKey === 'student_portal' ? 'student-portal' : $navModuleKey;
                    $overviewUrl = BASE_URL . '/modules/' . $moduleFolder . '/index.php';
                    $isMisOverview = $navModuleKey === 'payment' && smsNormalizeRoleKey($roleKey) === 'mis_admin';
                    if ($isMisOverview) {
                        $overviewUrl = BASE_URL . '/modules/payment/pages/mis_admin/overview.php';
                    }
                    $moduleLabel = ($navModuleKey === 'payment' && $paymentRoleKey === 'accounting_manager')
                        ? 'Accounting Manager'
                        : (($navModuleKey === 'payment' && $paymentRoleKey === 'accounting_admin')
                        ? 'Accounting Admin'
                        : (string) ($module['label'] ?? ''));
                    $moduleInMaint = smsIsModuleInMaintenance((string) $navModuleKey);
                    ?>
                    <?php if (!$isMisOverview || $paymentRoleKey === 'mis_admin'): ?>
                    <li class="nav-item sidebar-group-label">
                        <span class="nav-link sidebar-group-heading">
                            <?= htmlspecialchars($moduleLabel) ?>
                            <?php if ($moduleInMaint): ?>
                                <span class="badge text-bg-warning ms-1" style="font-size:0.62rem;">Maint</span>
                            <?php endif; ?>
                        </span>
                    </li>
                    <?php endif; ?>
                    <?php $hasCanonicalPaymentDashboard = $navModuleKey === 'payment' && in_array(smsNormalizeRoleKey($roleKey), ['accounting_officer', 'accounting_admin', 'mis_admin', 'cashier'], true); ?>
                    <?php $showModuleOverview = true; ?>
                    <?php if (!empty($module['overview_group_label'])): ?>
                        <li class="nav-item sidebar-group-label">
                            <span class="nav-link sidebar-group-heading"><?= htmlspecialchars((string) $module['overview_group_label']) ?></span>
                        </li>
                    <?php endif; ?>
                    <?php if ($showModuleOverview && (!$hasCanonicalPaymentDashboard || $navModuleKey === 'payment')): ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-sub overview-link <?= ($isModuleActive && ($activePage === '' || ($isMisOverview && $activePage === 'mis_admin/overview'))) ? 'active' : '' ?>"
                               href="<?= htmlspecialchars($overviewUrl) ?>">
                                <i class="fas fa-compass" aria-hidden="true"></i>
                                <span>Overview</span>
                            </a>
                        </li>
                    <?php endif; ?>
                    <?php
                    // Check if module has grouped sidebar sections
                    $hasGroups = !empty($module['groups']) && is_array($module['groups']);
                    if ($hasGroups):
                        // Build a lookup map from slug to page title & permission
                        $pageTitles = [];
                        $pagePerms = [];
                        foreach ($module['pages'] as $p) {
                            $pageTitles[$p['slug']] = $p['title'];
                            if (isset($p['permission'])) {
                                $pagePerms[$p['slug']] = $p['permission'];
                            }
                        }
                        $renderedSlugs = [];
                        foreach ($module['groups'] as $groupLabel => $groupSlugs):
                            if ($navModuleKey === 'payment' && isset($paymentAllowedGroupsByRole[$paymentRoleKey]) && !in_array($groupLabel, $paymentAllowedGroupsByRole[$paymentRoleKey], true)) {
                                continue;
                            }
                            $displayGroupLabel = $navModuleKey === 'payment'
                                ? ($paymentGroupLabelsByRole[$paymentRoleKey][$groupLabel] ?? $groupLabel)
                                : $groupLabel;
                            // Filter slugs by strict server-side role ceiling + effective permission, and deduplicate
                            $allowedSlugs = [];
                            foreach ($groupSlugs as $slug) {
                                if ($navModuleKey === 'payment' && in_array($slug, ['accounting/dashboard', 'accounting_manager/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true)) { continue; }
                                if (isset($renderedSlugs[$slug])) { continue; }
                                if (!isset($pageTitles[$slug])) { continue; }
                                if (isset($pagePerms[$slug])) {
                                    if ($navModuleKey === 'payment') {
                                        if (!paymentRoleAllowsPermission($paymentRoleKey, $pagePerms[$slug]) || !paymentEffectivePermission($paymentRoleKey, $pagePerms[$slug])) { continue; }
                                    } elseif (!userCanAccessModule($pagePerms[$slug])) {
                                        continue;
                                    }
                                }
                                $renderedSlugs[$slug] = true;
                                $allowedSlugs[] = $slug;
                            }
                            if (empty($allowedSlugs)) { continue; }
                    ?>
                        <li class="nav-item sidebar-group-label">
                            <span class="nav-link sidebar-group-heading"><?= htmlspecialchars($displayGroupLabel) ?></span>
                        </li>
                        <?php foreach ($allowedSlugs as $slug): ?>
                            <?php
                            $isPageActive = ($isModuleActive && $activePage === $slug);
                            $pageHref = BASE_URL . '/modules/' . $moduleFolder . '/pages/' . $slug . '.php';
                            if ($slug === 'security-settings') {
                                $pageHref = BASE_URL . '/account/module-security.php?module=' . urlencode((string) $navModuleKey);
                            }
                            ?>
                            <li class="nav-item">
                                <a class="nav-link sidebar-sub <?= $isPageActive ? 'active' : '' ?>"
                                   href="<?= htmlspecialchars($pageHref) ?>">
                                    <i class="fas <?= htmlspecialchars(smsNavPageIcon($slug)) ?>" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars($pageTitles[$slug]) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php else: ?>
                        <?php foreach ($module['pages'] as $page): ?>
                            <?php
                            if ($navModuleKey === 'payment' && in_array($page['slug'], ['accounting/dashboard', 'accounting_manager/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true)) { continue; }
                            if (isset($page['permission']) && !userCanAccessModule($page['permission'])) { continue; }
                            $isPageActive = ($isModuleActive && $activePage === $page['slug']);
                            $pageHref = BASE_URL . '/modules/' . $moduleFolder . '/pages/' . $page['slug'] . '.php';
                            ?>
                            <li class="nav-item">
                                <a class="nav-link sidebar-sub <?= $isPageActive ? 'active' : '' ?>"
                                   href="<?= htmlspecialchars($pageHref) ?>">
                                    <i class="fas <?= htmlspecialchars(smsNavPageIcon($page['slug'])) ?>" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars($page['title']) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($paymentRoleKey !== 'accounting_admin' && $securitySettingsModule !== '' && !$moduleHasSecuritySettingsPage): ?>
                    <li class="nav-item sidebar-group-label">
                        <span class="nav-link sidebar-group-heading">System</span>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link sidebar-sub <?= ($activePage === 'security-settings') ? 'active' : '' ?>"
                           href="<?= BASE_URL ?>/account/module-security.php?module=<?= urlencode($securitySettingsModule) ?>">
                            <i class="fas fa-lock" aria-hidden="true"></i>
                            <span>Security Settings</span>
                        </a>
                    </li>
                <?php endif; ?>
                <?php unset($navModuleKey, $module, $page, $isModuleActive, $overviewUrl, $pageHref, $isPageActive); ?>
            <?php endif; ?>
        </ul>
    </nav>
</aside>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script>
/* Restore sidebar scroll position immediately to prevent visible jump */
(function () {
    try {
        var sb = document.getElementById('smsSidebar');
        var saved = sessionStorage.getItem('sidebarScrollTop');
        if (sb && saved !== null) {
            sb.scrollTop = parseInt(saved, 10) || 0;
        }
    } catch (e) {}
})();
</script>
