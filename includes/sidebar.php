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
if (!in_array($roleKey, ['superadmin', 'admin'], true)) {
    foreach ($visibleModules as $securityModuleKey => $_securityModule) {
        if ($securityModuleKey !== 'user-management') {
            $securitySettingsModule = (string) $securityModuleKey;
            break;
        }
    }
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

$facultyAccountNavGroups = [
    'Dashboard' => [
        ['slug' => '', 'href' => BASE_URL . '/modules/faculty/index.php', 'icon' => 'fa-th-large', 'label' => 'Overview'],
    ],
    'Approved Research' => [
        ['slug' => 'approved-research', 'href' => BASE_URL . '/modules/faculty/pages/approved-research.php', 'icon' => 'fa-check-square', 'label' => 'View Approved Research'],
    ],
    'My Research' => [
        ['slug' => 'assigned-research', 'href' => BASE_URL . '/modules/faculty/pages/assigned-research.php', 'icon' => 'fa-flask', 'label' => 'Assigned Research'],
        ['slug' => 'research-details', 'href' => BASE_URL . '/modules/faculty/pages/research-details.php', 'icon' => 'fa-file-alt', 'label' => 'Research Details'],
        ['slug' => 'research-progress', 'href' => BASE_URL . '/modules/faculty/pages/research-progress.php', 'icon' => 'fa-tasks', 'label' => 'Research Progress'],
        ['slug' => 'research-documents', 'href' => BASE_URL . '/modules/faculty/pages/research-documents.php', 'icon' => 'fa-folder-open', 'label' => 'Research Documents'],
    ],
];

// ── Add Research Monitoring section (DUPLICATE PREVENTION: Check if not already present) ──
if (!isset($facultyAccountNavGroups['Research Monitoring'])) {
    $facultyAccountNavGroups['Research Monitoring'] = [
        ['slug' => 'my-research-groups', 'href' => BASE_URL . '/modules/faculty/pages/my-research-groups.php', 'icon' => 'fa-users', 'label' => 'My Research Groups'],
        ['slug' => 'research-progress-monitoring', 'href' => BASE_URL . '/modules/faculty/pages/research-progress-monitoring.php', 'icon' => 'fa-chart-line', 'label' => 'Research Progress'],
        ['slug' => 'milestones-overview', 'href' => BASE_URL . '/modules/faculty/pages/milestones-overview.php', 'icon' => 'fa-tasks', 'label' => 'Milestones'],
        ['slug' => 'revision-monitoring', 'href' => BASE_URL . '/modules/faculty/pages/revision-monitoring.php', 'icon' => 'fa-redo', 'label' => 'Revision Monitoring'],
        ['slug' => 'submitted-updates', 'href' => BASE_URL . '/modules/faculty/pages/submitted-updates.php', 'icon' => 'fa-inbox', 'label' => 'Submitted Updates'],
        ['slug' => 'adviser-feedback-history', 'href' => BASE_URL . '/modules/faculty/pages/adviser-feedback-history.php', 'icon' => 'fa-comments', 'label' => 'Adviser Feedback'],
    ];
}

// Continue with existing sections
$facultyAccountNavGroups += [
    'Grades Portal' => [
        ['slug' => 'grade-entry', 'href' => BASE_URL . '/modules/faculty/pages/grade-entry.php', 'icon' => 'fa-pen', 'label' => 'Grade Entry'],
        ['slug' => 'grade-records', 'href' => BASE_URL . '/modules/faculty/pages/grade-records.php', 'icon' => 'fa-list-alt', 'label' => 'Grade Records'],
        ['slug' => 'grade-summary', 'href' => BASE_URL . '/modules/faculty/pages/grade-summary.php', 'icon' => 'fa-chart-pie', 'label' => 'Grade Summary'],
    ],
    'Schedule' => [
        ['slug' => 'my-schedule', 'href' => BASE_URL . '/modules/faculty/pages/my-schedule.php', 'icon' => 'fa-calendar', 'label' => 'My Schedule'],
        ['slug' => 'defense-schedule', 'href' => BASE_URL . '/modules/faculty/pages/defense-schedule.php', 'icon' => 'fa-calendar-check', 'label' => 'Defense Schedule'],
    ],
    'Profile' => [
        ['slug' => 'my-profile', 'href' => BASE_URL . '/modules/faculty/pages/my-profile.php', 'icon' => 'fa-user', 'label' => 'My Profile'],
        ['slug' => 'expertise', 'href' => BASE_URL . '/modules/faculty/pages/expertise.php', 'icon' => 'fa-brain', 'label' => 'Expertise'],
        ['slug' => 'availability', 'href' => BASE_URL . '/modules/faculty/pages/availability.php', 'icon' => 'fa-user-check', 'label' => 'Availability'],
    ],
    'System' => [
        ['slug' => 'security-settings', 'href' => BASE_URL . '/account/module-security.php?module=faculty', 'icon' => 'fa-shield-alt', 'label' => 'Security Settings'],
    ],
];

// ── Adviser visibility-only: hide the entire "MY RESEARCH" sidebar section.
//    This affects ONLY the Adviser account. Backend pages/APIs/tables are NOT
//    deleted; their navigation entries are suppressed for the Adviser role only.
if ($roleKey === 'adviser' && isset($facultyAccountNavGroups['My Research'])) {
    unset($facultyAccountNavGroups['My Research']);
}

$grammarianNavGroups = [
    'Evaluation' => [
        ['slug' => 'for-evaluation', 'href' => BASE_URL . '/modules/faculty/pages/for-evaluation.php', 'icon' => 'fa-clipboard-check', 'label' => 'For Evaluation'],
        ['slug' => 'evaluation-scoring', 'href' => BASE_URL . '/modules/faculty/pages/evaluation-scoring.php', 'icon' => 'fa-star-half-alt', 'label' => 'Evaluation & Scoring'],
        ['slug' => 'evaluation-history', 'href' => BASE_URL . '/modules/faculty/pages/evaluation-history.php', 'icon' => 'fa-history', 'label' => 'Evaluation History'],
    ],
    'System' => [
        ['slug' => 'security-settings', 'href' => BASE_URL . '/account/module-security.php?module=faculty', 'icon' => 'fa-shield-alt', 'label' => 'Security Settings'],
    ],
];

$panelNavGroups = [
    'DEFENSE' => [
        ['slug' => 'assigned-defenses', 'href' => BASE_URL . '/modules/faculty/pages/assigned-defenses.php', 'icon' => 'fa-clipboard-list', 'label' => 'Assigned Defenses'],
        ['slug' => 'defense-details', 'href' => BASE_URL . '/modules/faculty/pages/defense-details.php', 'icon' => 'fa-file-alt', 'label' => 'Defense Details'],
        ['slug' => 'panel-evaluation-scoring', 'href' => BASE_URL . '/modules/faculty/pages/panel-evaluation-scoring.php', 'icon' => 'fa-star-half-alt', 'label' => 'Evaluation & Scoring'],
        ['slug' => 'panel-evaluation-history', 'href' => BASE_URL . '/modules/faculty/pages/panel-evaluation-history.php', 'icon' => 'fa-history', 'label' => 'Evaluation History'],
    ],
    'PROFILE' => [
        ['slug' => 'my-profile', 'href' => BASE_URL . '/modules/faculty/pages/my-profile.php', 'icon' => 'fa-user', 'label' => 'My Profile'],
        ['slug' => 'availability', 'href' => BASE_URL . '/modules/faculty/pages/availability.php', 'icon' => 'fa-user-check', 'label' => 'Availability'],
    ],
    'System' => [
        ['slug' => 'security-settings', 'href' => BASE_URL . '/account/module-security.php?module=faculty', 'icon' => 'fa-shield-alt', 'label' => 'Security Setting'],
    ],
];

$researchDirectorBaseUrl = BASE_URL . '/modules/faculty/pages/research-director.php?view=';
$researchDirectorNavGroups = [
    'PRE-ORAL DEFENSE' => [
        ['slug' => 'defense-scheduling-queue', 'href' => $researchDirectorBaseUrl . 'defense-scheduling-queue', 'icon' => 'fa-list-alt', 'label' => 'Ready for Scheduling'],
        ['slug' => 'manual-scheduling-optimizer', 'href' => $researchDirectorBaseUrl . 'manual-scheduling-optimizer', 'icon' => 'fa-calendar-check', 'label' => 'Manual Scheduling Optimizer'],
        ['slug' => 'proposed-schedules', 'href' => $researchDirectorBaseUrl . 'proposed-schedules', 'icon' => 'fa-calendar-plus', 'label' => 'Proposed Schedules'],
        ['slug' => 'alternative-time-slots', 'href' => $researchDirectorBaseUrl . 'alternative-time-slots', 'icon' => 'fa-clock', 'label' => 'Alternative Time Slots'],
        ['slug' => 'calendar', 'href' => $researchDirectorBaseUrl . 'calendar', 'icon' => 'fa-calendar-alt', 'label' => 'Calendar'],
        ['slug' => 'venues', 'href' => $researchDirectorBaseUrl . 'venues', 'icon' => 'fa-map-marker-alt', 'label' => 'Venues'],
        ['slug' => 'finalize-defense-schedule', 'href' => $researchDirectorBaseUrl . 'finalize-defense-schedule', 'icon' => 'fa-clipboard-check', 'label' => 'Finalize Schedule'],
    ],
    'SYSTEM' => [
        ['slug' => 'security-settings', 'href' => BASE_URL . '/account/module-security.php?module=faculty', 'icon' => 'fa-shield-alt', 'label' => 'Security Settings'],
    ],
];
?>
<aside class="sms-sidebar <?= ($roleKey === 'research_director' && $activeModule === 'faculty') ? 'research-director-sidebar' : '' ?>" id="smsSidebar" aria-label="Main navigation">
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

            <?php elseif (in_array($roleKey, ['adviser', 'research_director', 'grammarian', 'panel'], true) && $activeModule === 'faculty'): ?>
                <?php
                $accountNavGroups = $facultyAccountNavGroups;
                if ($roleKey === 'research_director') {
                    $accountNavGroups = $researchDirectorNavGroups;
                } elseif ($roleKey === 'grammarian') {
                    $accountNavGroups = $grammarianNavGroups;
                } elseif ($roleKey === 'panel') {
                    $accountNavGroups = $panelNavGroups;
                }
                ?>
                <?php foreach ($accountNavGroups as $groupLabel => $groupItems): ?>
                    <li class="nav-item sidebar-group-label">
                        <span class="nav-link sidebar-group-heading"><?= htmlspecialchars($groupLabel) ?></span>
                    </li>
                    <?php foreach ($groupItems as $item): ?>
                        <?php $linkClass = ($activeModule === 'faculty' && $activePage === $item['slug']) ? 'active' : ''; ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-sub <?= $linkClass ?>"
                               href="<?= htmlspecialchars($item['href']) ?>"
                               data-title="<?= htmlspecialchars($item['label']) ?>"
                               title="<?= htmlspecialchars($item['label']) ?>">
                                <i class="fas <?= htmlspecialchars($item['icon']) ?>" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($item['label']) ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                <?php endforeach; ?>

            <?php else: ?>
                <?php
                $paymentRoleKey = smsNormalizeRoleKey($roleKey);
                $paymentGroupLabelsByRole = [
                    'accounting_admin' => [
                        'ACCOUNTING PORTAL' => 'TRANSACTIONS',
                        'ACCOUNTING ADMIN PORTAL' => 'CONFIGURATIONS',
                    ],
                    'accounting_officer' => [
                        'ACCOUNTING PORTAL' => 'ACCOUNTING PORTAL',
                    ],
                ];
                ?>
                <li class="nav-item sidebar-group-label">
                    <span class="nav-link sidebar-group-heading">Dashboard</span>
                </li>
                <li class="nav-item">
                    <?php
                    $isPaymentDashboardPage = $activeModule === 'payment' && in_array((string) $activePage, ['accounting/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true);
                    $dashboardOverviewUrl = BASE_URL . '/dashboard/index.php';
                    if ($paymentRoleKey === 'accounting_officer') {
                        $dashboardOverviewUrl = BASE_URL . '/modules/payment/pages/accounting/dashboard.php';
                    } elseif ($paymentRoleKey === 'accounting_admin') {
                        $dashboardOverviewUrl = BASE_URL . '/modules/payment/pages/accounting_admin/dashboard.php';
                    }
                    ?>
                    <?php $dashboardLabel = in_array($paymentRoleKey, ['accounting_officer', 'accounting_admin', 'cashier', 'mis_admin'], true) ? 'Dashboard' : 'Overview'; ?>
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
                    $moduleLabel = ($navModuleKey === 'payment' && $paymentRoleKey === 'accounting_admin')
                        ? 'Accounting Admin'
                        : (string) ($module['label'] ?? '');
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
                        foreach ($module['groups'] as $groupLabel => $groupSlugs):
                            $displayGroupLabel = $navModuleKey === 'payment'
                                ? ($paymentGroupLabelsByRole[$paymentRoleKey][$groupLabel] ?? $groupLabel)
                                : $groupLabel;
                            // Filter slugs by permission
                            $allowedSlugs = [];
                            foreach ($groupSlugs as $slug) {
                                if ($navModuleKey === 'payment' && in_array($slug, ['accounting/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true)) { continue; }
                                if (!isset($pageTitles[$slug])) { continue; }
                                if ($roleKey === 'crad_officer' && $slug === 'research-defense-scheduling') { continue; }
                                if (isset($pagePerms[$slug]) && !userCanAccessModule($pagePerms[$slug])) { continue; }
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
                            if ($navModuleKey === 'payment' && in_array($page['slug'], ['accounting/dashboard', 'accounting_admin/dashboard', 'mis_admin/dashboard', 'cashier/dashboard'], true)) { continue; }
                            if (isset($page['permission']) && !userCanAccessModule($page['permission'])) { continue; }
                            $isPageActive = ($isModuleActive && $activePage === $page['slug']);
                            $pageHref = BASE_URL . '/modules/' . $moduleFolder . '/pages/' . $page['slug'] . '.php';
                            // Module Security: keep CRAD/etc. focus when already inside a module.
                            if ($navModuleKey === 'user-management' && $page['slug'] === 'module-security') {
                                $secFocus = (string) ($_SESSION['um_sec_focus'] ?? '');
                                if ($secFocus !== '' && ($activePage ?? '') === 'module-security' && empty($_GET['picker'])) {
                                    $pageHref .= '?focus=' . rawurlencode($secFocus);
                                } else {
                                    $pageHref .= '?picker=1';
                                }
                            }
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
                <?php unset($navModuleKey, $module, $page, $isModuleActive, $overviewUrl, $pageHref, $isPageActive, $secFocus); ?>            <?php endif; ?>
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
