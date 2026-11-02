<?php
/**
 * SMS 2 - Authentication & Authorization (Phase 2 – database-backed)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/security-workflow.php';
require_once __DIR__ . '/csrf.php';

smsEnforceSessionTimeout();
smsEnforceAccountState();

/**
 * Re-check the account on every request, so a deactivated account or changed role
 * cannot keep using an old session, and forced password changes cover APIs too.
 */
function smsEnforceAccountState(): void
{
    if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) {
        return;
    }
    $pdo = db();
    if (!$pdo) {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT status, role_key, must_change_password, password_changed_at FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int) $_SESSION['user_id']]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('SMS2: account state check failed: ' . $e->getMessage());
        return;
    }

    if (!$row || in_array((string) $row['status'], ['inactive', 'suspended'], true)
        || (string) $row['role_key'] !== (string) ($_SESSION['user_role_key'] ?? '')) {
        logActivity('session_revoked', 'Session ended: account status or role changed', 'System');
        logout();
        smsDenyRequest('SESSION_REVOKED', 401, BASE_URL . '/login/login.php?forced=1');
    }

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['logout.php', 'login.php', 'verify-2fa.php', 'captcha.php'], true)) {
        return;
    }

    $expiryDays = (int) smsSetting('password_expiry_days', '0');
    $changedAt = strtotime((string) ($row['password_changed_at'] ?? ''));
    $expired = $expiryDays > 0 && $changedAt !== false && $changedAt < time() - $expiryDays * 86400;
    $_SESSION['must_change_password'] = ((int) $row['must_change_password'] === 1 || $expired) ? 1 : 0;
    if ($_SESSION['must_change_password'] === 1) {
        if ($script !== 'change-password.php') {
            smsDenyRequest('PASSWORD_CHANGE_REQUIRED', 403, BASE_URL . '/login/change-password.php');
        }
        return;
    }

    if (in_array($script, ['change-password.php', 'module-security.php', 'passkey.php'], true)) {
        return;
    }
    $required = array_map('trim', explode(',', strtolower(smsSetting('mfa_required_roles', ''))));
    if (in_array(strtolower((string) $row['role_key']), $required, true) && !smsAccountHasSecondFactor((int) $_SESSION['user_id'])) {
        $module = smsPrimaryModuleForRole((string) $row['role_key']);
        smsDenyRequest('MFA_ENROLLMENT_REQUIRED', 403, BASE_URL . '/account/module-security.php?module=' . rawurlencode($module) . '&tab=account');
    }
}

function smsAccountHasSecondFactor(int $userId): bool
{
    require_once __DIR__ . '/totp.php';
    require_once __DIR__ . '/passkey.php';

    return smsAuthenticatorIsEnabled($userId) || smsPasskeyCount($userId) > 0;
}

/** Stop a request: JSON for API calls, a redirect for pages. */
function smsDenyRequest(string $code, int $status, string $location): void
{
    if (stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/api/')) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'success' => false, 'error' => $code]);
        exit;
    }
    header('Location: ' . $location);
    exit;
}

/**
 * Absolute URL for links sent outside the site. Never trusts the Host header in
 * production when a public URL is configured.
 */
function smsAbsoluteUrl(string $path): string
{
    if (preg_match('#^https?://#i', BASE_URL)) {
        return rtrim(BASE_URL, '/') . $path;
    }
    $public = (string) sms2_env('SMS2_PUBLIC_URL', '');
    if (preg_match('#^https?://#i', $public)) {
        return rtrim($public, '/') . BASE_URL . $path;
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) {
        $host = 'localhost';
    }
    return (smsRequestIsHttps() ? 'https' : 'http') . '://' . $host . BASE_URL . $path;
}

/**
 * True when the database has zero users (first-time setup required).
 */
function smsNeedsSetup(): bool
{
    $pdo = db();
    if (!$pdo) {
        return false;
    }
    try {
        $count = (int) $pdo->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'];
        return $count === 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Map UI / matrix role keys to session role keys.
 */
function smsNormalizeRoleKey(string $roleKey): string
{
    $roleKey = strtolower(trim($roleKey));
    $roleKey = preg_replace('/\s+/', '_', $roleKey) ?? $roleKey;
    if ($roleKey === 'admin') {
        return 'superadmin';
    }
    if (in_array($roleKey, ['accountingadmin', 'accounting_admin'], true)) {
        return 'accounting_admin';
    }
    if (in_array($roleKey, ['accountingofficer', 'accounting_officer'], true)) {
        return 'accounting_officer';
    }
    if (in_array($roleKey, ['misadmin', 'mis_admin'], true)) {
        return 'mis_admin';
    }
    if ($roleKey === 'crad') {
        return 'crad_officer';
    }
    if ($roleKey === 'admissionoffice' || $roleKey === 'admission_office') {
        return 'admission';
    }
    return $roleKey;
}

/**
 * Role keys to consult in role_permissions (session key + matrix aliases).
 *
 * @return list<string>
 */
function smsRolePermissionLookupKeys(string $roleKey): array
{
    $normalized = smsNormalizeRoleKey($roleKey);
    $keys = [$normalized];
    $matrixKey = smsMatrixRoleKey($normalized);
    if ($matrixKey !== $normalized) {
        $keys[] = $matrixKey;
    }

    return array_values(array_unique($keys));
}

/**
 * Operational Admin (sms_admin) or Super Admin — not a substitute for module access.
 */
function smsIsGrantedAdminRole(string $roleKey): bool
{
    $normalized = smsNormalizeRoleKey($roleKey);

    return in_array($normalized, ['superadmin', 'sms_admin'], true);
}

/**
 * DB-granted module access for Admin / Super Admin roles (replaces legacy admin checks).
 */
function smsHasGrantedModuleAdminAccess(string $moduleKey): bool
{
    if ($moduleKey === '' || $moduleKey === 'dashboard') {
        return smsIsGrantedAdminRole(getCurrentUserRoleKey());
    }

    return smsIsGrantedAdminRole(getCurrentUserRoleKey())
        && userCanAccessModule($moduleKey);
}

/**
 * True when the session role is listed or has DB-granted Admin module access.
 */
function smsRoleAllowedForModule(array $allowedRoles, string $moduleKey): bool
{
    $roleKey = getCurrentUserRoleKey();
    $normalized = smsNormalizeRoleKey($roleKey);
    if (in_array($roleKey, $allowedRoles, true) || in_array($normalized, $allowedRoles, true)) {
        return true;
    }

    return smsHasGrantedModuleAdminAccess($moduleKey);
}

/**
 * Bypass maintenance / force-logout for system operators and User Management staff.
 */
function smsCanBypassSystemControls(?string $roleKey = null): bool
{
    $roleKey = $roleKey ?? getCurrentUserRoleKey();
    if (smsIsGrantedAdminRole($roleKey)) {
        return true;
    }

    return in_array('user-management', smsAllowedModuleKeysForRole($roleKey), true);
}

/**
 * Map session role key to permission-matrix key.
 */
function smsMatrixRoleKey(string $roleKey): string
{
    return $roleKey === 'crad_officer' ? 'crad' : $roleKey;
}

function isAuthenticated(): bool
{
    return !empty($_SESSION['user_id']);
}

function requireAuth(): void
{
    if (!isAuthenticated()) {
        require_once __DIR__ . '/module-controls.php';
        if (function_exists('smsIsSystemInMaintenance') && smsIsSystemInMaintenance()) {
            header('Location: ' . BASE_URL . '/account/maintenance.php');
            exit;
        }
        header('Location: ' . BASE_URL . '/login/login.php');
        exit;
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store, private');
    }
    // Mark online first so status stays accurate even if we redirect next
    smsTouchUserPresence();
    require_once __DIR__ . '/module-controls.php';
    smsEnforceSystemMaintenance();
    smsEnforceModuleForceLogout();
    smsEnforcePrimaryModuleMaintenance();
}

function getCurrentUserName(): string
{
    return $_SESSION['user_name'] ?? 'User';
}

function getCurrentUserRole(): string
{
    return $_SESSION['user_role'] ?? 'User';
}

function getCurrentUserRoleKey(): string
{
    return $_SESSION['user_role_key'] ?? '';
}

function getCurrentUserId(): ?int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

/**
 * Default module access when DB permissions are empty (fallback).
 */
function smsDefaultModulesForRole(string $roleKey): array
{
    $roleKey = smsNormalizeRoleKey($roleKey);
    $defaults = [
        'superadmin'       => ['user-management'],
        'sms_admin'        => ['enrollment', 'registrar', 'curriculum', 'accreditation', 'payment', 'faculty', 'scheduling', 'cocurricular', 'lms', 'crad'],
        'admin'            => ['user-management'],
        'admission'        => ['enrollment'],
        'student'      => ['student_portal'],
        'registrar'    => ['registrar', 'curriculum', 'scheduling'],
        'crad_officer' => ['crad'],
        'research_coordinator' => ['crad'],
        'department_chair' => ['crad'],
        'research_office' => ['crad'],
        'research_grant' => ['crad_grant'],
        'review_committee' => ['crad_grant'],
        'mis_admin'          => ['payment'],
        'accounting_officer' => ['payment'],
        'accounting_admin'   => ['payment'],
        'hr'           => ['faculty'],
        'adviser'      => ['faculty'],
        'panel'        => ['faculty'],
        'research_director' => ['faculty'],
        'grammarian'   => ['faculty'],
        'it_office'    => ['lms'],
        'osa'          => ['cocurricular'],
        'qa'           => ['accreditation'],
        'vpaa'         => ['accreditation'],
    ];

    return $defaults[$roleKey] ?? [];
}

/**
 * Load granted modules for a role from DB (+ JSON file legacy overrides).
 */
function smsAllowedModuleKeysForRole(string $roleKey): array
{
    $roleKey = smsNormalizeRoleKey($roleKey);

    $allowed = [];

    $pdo = db();
    if ($pdo) {
        try {
            $lookupKeys = smsRolePermissionLookupKeys($roleKey);
            $placeholders = implode(',', array_fill(0, count($lookupKeys), '?'));
            $stmt = $pdo->prepare(
                "SELECT module_key, granted FROM role_permissions WHERE role_key IN ($placeholders)"
            );
            $stmt->execute($lookupKeys);
            $rows = $stmt->fetchAll();

            if ($rows) {
                foreach ($rows as $row) {
                    if ((int) $row['granted'] === 1) {
                        $allowed[] = (string) $row['module_key'];
                    }
                }
                $allowed = array_values(array_unique($allowed));
            } else {
                $allowed = smsDefaultModulesForRole($roleKey);
            }
        } catch (Throwable $e) {
            $allowed = smsDefaultModulesForRole($roleKey);
        }
    } else {
        $allowed = smsDefaultModulesForRole($roleKey);
    }

    // Legacy JSON overrides (migrate gradually)
    $matrixRoleKey = smsMatrixRoleKey($roleKey);
    $permFile = ROOT_PATH . '/config/perm_overrides.json';
    if (is_readable($permFile)) {
        $overrides = json_decode((string) file_get_contents($permFile), true);
        if (is_array($overrides) && !empty($overrides[$matrixRoleKey])) {
            foreach ($overrides[$matrixRoleKey] as $module => $granted) {
                if ($granted) {
                    if (!in_array($module, $allowed, true)) {
                        $allowed[] = $module;
                    }
                } else {
                    $allowed = array_values(array_filter(
                        $allowed,
                        static fn($m) => $m !== $module
                    ));
                }
            }
        }
    }

    if ($roleKey === 'student') {
        $allowed = ['student_portal'];
    } else {
        $allowed = array_values(array_filter(
            $allowed,
            static fn($moduleKey) => $moduleKey !== 'student_portal'
        ));
    }

    return $allowed;
}

/**
 * Load granted modules for the current session role.
 */
function getAllowedModuleKeys(): array
{
    $keys = smsAllowedModuleKeysForRole(getCurrentUserRoleKey());
    
    // Automatically infer parent module visibility for granular permissions
    // so that the sidebar and routing can see the module container.
    $finalKeys = $keys;
    foreach ($keys as $key) {
        if (strpos($key, '.') !== false) {
            $parent = explode('.', $key)[0];
            if (!in_array($parent, $finalKeys, true)) {
                $finalKeys[] = $parent;
            }
        }
    }
    
    return $finalKeys;
}

function userCanAccessModule(string $moduleKey): bool
{
    if ($moduleKey === '' || $moduleKey === 'dashboard') {
        return true;
    }
    if (str_starts_with($moduleKey, 'payment.')
        || preg_match('/^(billing|fee|ledger|ar|report|payment_users|integration|school_sales)\./', $moduleKey)) {
        return paymentEffectivePermission(getCurrentUserRoleKey(), $moduleKey);
    }
    // Student portal alias
    if ($moduleKey === 'student-portal' || $moduleKey === 'student_portal') {
        $moduleKey = 'student_portal';
        $roleKey = smsNormalizeRoleKey(getCurrentUserRoleKey());
        if ($roleKey === 'student') {
            return true;
        }
        return in_array($moduleKey, getAllowedModuleKeys(), true);
    }

    $allowedModules = getAllowedModuleKeys();
    return in_array($moduleKey, $allowedModules, true);
}

/**
 * Resolve a Payment operation through both authorization layers.
 *
 * The role bundle is the ceiling. An exact role_permissions row is an
 * optional per-operation grant and, when present, is authoritative. Missing
 * granular rows retain the bundle result while older deployments migrate.
 * A parent payment grant never proves authorization for a child operation.
 */
function paymentEffectivePermission(string $role, string $permission): bool
{
    $role = smsNormalizeRoleKey($role);
    $permission = paymentCanonicalPermission($permission);
    $pdo = db();
    if (!$pdo) {
        return false;
    }

    try {
        $lookupKeys = smsRolePermissionLookupKeys($role);
        $rolePlaceholders = implode(',', array_fill(0, count($lookupKeys), '?'));
        $permissionKeys = paymentEquivalentPermissionKeys($permission);
        $permissionPlaceholders = implode(',', array_fill(0, count($permissionKeys), '?'));
        $stmt = $pdo->prepare(
            "SELECT granted FROM role_permissions
             WHERE role_key IN ($rolePlaceholders)
               AND module_key IN ($permissionPlaceholders)
             ORDER BY granted ASC LIMIT 1"
        );
        $stmt->execute([...$lookupKeys, ...$permissionKeys]);
        $grant = $stmt->fetchColumn();
        return paymentPermissionDecision($role, $permission, $grant === false ? null : (int) $grant === 1);
    } catch (Throwable $e) {
        return false;
    }
}
function paymentPermissionDecision(string $role, string $permission, ?bool $explicitGrant): bool
{
    $permission = paymentCanonicalPermission($permission);
    if (!paymentCapabilityImplemented($permission)) return false;
    if (!paymentRoleAllowsPermission($role, $permission)) return false;

    $requiresExplicitGrant = in_array($permission, [
        'payment.reconciliation.view',
        'payment.reconciliation.process',
        'payment.reconciliation.import',
        'payment.reconciliation.exception.approve',
        'payment.concern.evidence.review',
        'payment.concern.decision',
        'payment.concern.verify',
        'ledger.export',
        'fee.activate',
        'report.export',
    ], true);
    if ($explicitGrant === null && $requiresExplicitGrant) return false;
    return $explicitGrant ?? true;
}

function requireSuperAdmin(): void
{
    if (!userCanAccessModule('user-management')) {
        header('Location: ' . BASE_URL . '/dashboard/index.php');
        exit;
    }
}

/**
 * Admin personal account settings (profile + login security).
 * Available to Super Admin and operational Admin (sms_admin) — not tied to user-management module.
 */
function requireAdminAccountSettings(): void
{
    requireAuth();
    if (!smsIsGrantedAdminRole(getCurrentUserRoleKey())) {
        header('Location: ' . BASE_URL . '/dashboard/index.php');
        exit;
    }
}

function getVisibleModules(array $modules): array
{
    $allowedModules = getAllowedModuleKeys();
    $visible = array_intersect_key($modules, array_flip($allowedModules));

    // Payment operations belong to Finance, Accounting, and Cashier. Super
    // Admin creates accounts from User Management and does not need a Payment
    // Overview in the sidebar.
    if (smsNormalizeRoleKey(getCurrentUserRoleKey()) === 'superadmin'
        && isset($visible['payment'])
    ) {
        unset($visible['payment']);
    }

    if (smsNormalizeRoleKey(getCurrentUserRoleKey()) === 'mis_admin' && isset($visible['payment'])) {
        $visible['payment']['label'] = 'MIS Admin';
    }

    if (getCurrentUserRoleKey() === 'research_coordinator' && isset($visible['crad'])) {
        $visible['crad'] = smsResearchCoordinatorCradModule();
    }

    if (getCurrentUserRoleKey() === 'department_chair' && isset($visible['crad'])) {
        unset($visible['crad']);
    }

    if (getCurrentUserRoleKey() === 'review_committee' && isset($visible['crad_grant'])) {
        $visible['crad_grant'] = smsReviewCommitteeGrantModule();
    }

    if (in_array('student_portal', $allowedModules, true) && !isset($visible['student_portal'])) {
        $visible['student_portal'] = [
            'label' => 'Student Portal',
            'icon'  => 'fa-user-graduate',
            'groups' => [
                'Overview' => ['dashboard'],
                'Student Information' => ['my-profile', 'student-id'],
                'Financial' => ['account-balance', 'payment-history'],
                'Academics' => ['class-schedule', 'academic-records', 'subjects-professors', 'grades-portal'],
                'Research' => ['research-proposal-submission'],
                'Document Submission' => ['submit-chapters', 'my-submissions', 'submission-status', 'submission-history'],
            ],
            'pages' => [
                ['slug' => 'dashboard', 'title' => 'Dashboard'],
                ['slug' => 'my-profile', 'title' => 'My Profile'],
                ['slug' => 'student-id', 'title' => 'Student ID'],
                ['slug' => 'account-balance', 'title' => 'Account Balance'],
                ['slug' => 'payment-history', 'title' => 'Payment History'],
                ['slug' => 'class-schedule', 'title' => 'Class Schedule'],
                ['slug' => 'academic-records', 'title' => 'Academic Records'],
                ['slug' => 'subjects-professors', 'title' => 'Subject & Professors'],
                ['slug' => 'grades-portal', 'title' => 'Grades Portal'],
                ['slug' => 'research-proposal-submission', 'title' => 'Research Proposal'],
                ['slug' => 'submit-chapters', 'title' => 'Submit Chapter 1-3'],
                ['slug' => 'my-submissions', 'title' => 'My Submissions'],
                ['slug' => 'submission-status', 'title' => 'Submission Status'],
                ['slug' => 'submission-history', 'title' => 'Submission History'],
            ],
        ];
    }

    if (isset($visible['reports-analytics'])) {
        require_once __DIR__ . '/reports-catalog.php';
        $roleReports = smsReportsForRole();
        $visible['reports-analytics']['pages'] = array_map(
            static fn(array $report): array => [
                'slug'  => $report['slug'],
                'title' => $report['title'],
            ],
            $roleReports
        );
    }

    return $visible;
}

function smsResearchCoordinatorCradModule(): array
{
    return [
        'label' => 'Research Coordinator',
        'icon'  => 'fa-microscope',
        'groups' => [
            'Approved Research' => [
                'approved-research',
            ],
            'A. Adviser Assignment' => [
                'retrieve-approved-research',
                'find-contact-adviser',
                'adviser-availability',
                'assign-research-adviser',
            ],
            'B. Panel Assignment' => [
                'retrieve-defense-ready-research',
                'select-panel-members',
                'check-panel-availability',
                'assign-panel-members',
            ],
            'Coordination' => [
                'manage-assignments',
            ],
            'System' => [
                'security-settings',
            ],
        ],
        'pages' => [
            ['slug' => 'approved-research', 'title' => 'View Approved Research'],
            ['slug' => 'retrieve-approved-research', 'title' => 'Retrieve Approved Research'],
            ['slug' => 'find-contact-adviser', 'title' => 'Find/Contact Adviser'],
            ['slug' => 'adviser-availability', 'title' => 'Check Adviser Availability'],
            ['slug' => 'assign-research-adviser', 'title' => 'Assign Research Adviser'],
            ['slug' => 'retrieve-defense-ready-research', 'title' => 'Retrieve Defense-Ready Research'],
            ['slug' => 'select-panel-members', 'title' => 'Select Panel Members'],
            ['slug' => 'check-panel-availability', 'title' => 'Check Panel Availability'],
            ['slug' => 'assign-panel-members', 'title' => 'Assign Panel Members'],
            ['slug' => 'manage-assignments', 'title' => 'View/Manage Assignments'],
            ['slug' => 'security-settings', 'title' => 'Security Settings'],
        ],
    ];
}

function smsReviewCommitteeGrantModule(): array
{
    return [
        'label' => 'Research Grant',
        'icon'  => 'fa-hand-holding-usd',
        'hide_overview' => true,
        'groups' => [
            'Review & Workflow' => [
                'reviewer-evaluation',
            ],
            'System' => [
                'security-settings',
            ],
        ],
        'pages' => [
            ['slug' => 'reviewer-evaluation', 'title' => 'Reviewer Evaluation'],
            ['slug' => 'security-settings', 'title' => 'Security Settings'],
        ],
    ];
}

function smsPostLoginRedirectUrl(): string
{
    // The generic dashboard owns the canonical role landing routes.
    return BASE_URL . '/dashboard/index.php';
}

function requireModuleAccess(string $moduleKey): void
{
    // student-portal folder uses hyphen
    $key = $moduleKey === 'student-portal' ? 'student_portal' : $moduleKey;
    if ($key === '') {
        return;
    }

    require_once __DIR__ . '/module-controls.php';

    // Per-module maintenance: staff/students see maintenance page; Super Admin still allowed
    // Only the maintenance page + logout are allowed (no escape into the module)
    $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $isMaintEscape = str_ends_with($scriptPath, '/account/module-unavailable.php')
        || str_ends_with($scriptPath, '/login/logout.php');

    if (
        smsIsModuleInMaintenance($key)
        && !smsCanBypassSystemControls()
        && $key !== 'user-management'
        && !$isMaintEscape
    ) {
        header('Location: ' . BASE_URL . '/account/module-unavailable.php?module=' . rawurlencode($key));
        exit;
    }

    if ($key === 'crad' && getCurrentUserRoleKey() === 'research_coordinator') {
        $allowedCoordinatorPages = [
            '/account/module-security.php',
            '/account/security.php',
            '/modules/crad/index.php',
            '/modules/crad/pages/approved-research.php',
            '/modules/crad/pages/final-manuscript-review.php',
            '/modules/crad/pages/final-manuscript-approval.php',
            '/modules/crad/pages/revision-compliance.php',
            '/modules/crad/pages/publication-create.php',
            '/modules/crad/pages/documentation-publication-management.php',
            '/modules/crad/pages/research-analytics-reporting.php',
            '/modules/crad/pages/research-repository.php',
            '/modules/crad/pages/research-collaboration-portal.php',
            '/modules/crad/pages/adviser-panel-assignment.php',
            '/modules/crad/pages/retrieve-approved-research.php',
            '/modules/crad/pages/find-contact-adviser.php',
            '/modules/crad/pages/adviser-availability.php',
            '/modules/crad/pages/assign-research-adviser.php',
            '/modules/crad/pages/retrieve-defense-ready-research.php',
            '/modules/crad/pages/select-panel-members.php',
            '/modules/crad/pages/check-panel-availability.php',
            '/modules/crad/pages/assign-panel-members.php',
            '/modules/crad/pages/send-notifications.php',
            '/modules/crad/pages/manage-assignments.php',
            '/modules/crad/pages/reviewer-evaluation.php',
            '/modules/crad/pages/approval-workflows.php',
            '/modules/crad/grant-proposal-file.php',
        ];
        $isAllowedCoordinatorPage = false;
        foreach ($allowedCoordinatorPages as $allowedPath) {
            if (str_ends_with($scriptPath, $allowedPath)) {
                $isAllowedCoordinatorPage = true;
                break;
            }
        }
        if (!$isAllowedCoordinatorPage) {
            header('Location: ' . BASE_URL . '/modules/crad/index.php');
            exit;
        }
    }

    if ($key === 'student_portal') {
        if (userCanAccessModule('student_portal')) {
            return;
        }
        header('Location: ' . BASE_URL . '/dashboard/index.php');
        exit;
    }

    if (!userCanAccessModule($key) && !userCanAccessModule($moduleKey)) {
        $grantResearcherPages = [
            '/modules/crad/pages/grant-opportunities.php',
            '/modules/crad/pages/proposals-applications.php',
            '/modules/crad/pages/revisions-requested.php',
            '/modules/crad/pages/revise-proposal.php',
            '/modules/crad/pages/approved-funded.php',
            '/modules/crad/pages/funded-research.php',
            '/modules/crad/pages/budget-disbursement.php',
            '/modules/crad/pages/project-milestones.php',
            '/modules/crad/pages/publications-ip.php',
            '/modules/crad/pages/document-repository.php',
            '/modules/crad/grant-funded-research-file.php',
            '/modules/crad/grant-final-output-file.php',
            '/modules/crad/grant-document-repository-file.php',
            '/modules/crad/grant-milestone-file.php',
        ];
        $grantReviewerPages = [
            '/modules/crad/pages/reviewer-evaluation.php',
            '/modules/faculty/pages/reviewer-evaluation.php',
            '/modules/accreditation/pages/reviewer-evaluation.php',
            '/modules/payment/pages/reviewer-evaluation.php',
            '/modules/crad/grant-proposal-file.php',
        ];
        $roleKey = getCurrentUserRoleKey();
        if (in_array($roleKey, ['student', 'adviser'], true)) {
            foreach ($grantResearcherPages as $allowedPath) {
                if (str_ends_with($scriptPath, $allowedPath)) {
                    return;
                }
            }
        }
        if (in_array($roleKey, ['review_committee', 'adviser'], true)) {
            foreach ($grantReviewerPages as $allowedPath) {
                if (str_ends_with($scriptPath, $allowedPath)) {
                    return;
                }
            }
        }
        $grantApproverRoles = ['research_coordinator', 'department_chair', 'hr', 'crad_officer', 'research_office', 'finance', 'qa', 'vpaa'];
        if (in_array($roleKey, $grantApproverRoles, true)) {
            $grantApproverPages = [
                '/modules/crad/pages/approval-workflows.php',
                '/modules/faculty/pages/approval-workflows.php',
                '/modules/accreditation/pages/approval-workflows.php',
                '/modules/payment/pages/approval-workflows.php',
            ];
            if ($roleKey === 'finance') {
                $grantApproverPages[] = '/modules/payment/pages/reviewer-evaluation.php';
                $grantApproverPages[] = '/modules/crad/pages/budget-disbursement.php';
                $grantApproverPages[] = '/modules/crad/pages/project-milestones.php';
                $grantApproverPages[] = '/modules/crad/pages/approved-funded.php';
            } elseif (!in_array($roleKey, ['crad_officer'], true)) {
                $grantApproverPages = array_merge($grantReviewerPages, $grantApproverPages);
            }
            foreach ($grantApproverPages as $allowedPath) {
                if (str_ends_with($scriptPath, $allowedPath)) {
                    return;
                }
            }
        }

        header('Location: ' . BASE_URL . '/dashboard/index.php');
        exit;
    }
}

/**
 * Resolve login identifier to a user row.
 */
function smsFindUserByLogin(string $input): ?array
{
    $pdo = db();
    $input = strtolower(trim($input));
    if ($input === '') {
        return null;
    }

    $username = $input;

    if (str_ends_with($input, '@bestlink.edu.ph')) {
        $username = substr($input, 0, (int) strpos($input, '@bestlink.edu.ph'));
    }

    if ($pdo) {
        $row = smsFetchUserByLoginFromPdo($pdo, $input, $username);
        if ($row) {
            return $row;
        }
    }

    return null;
}

function smsFetchUserByLoginFromPdo(PDO $pdo, string $input, string $username): ?array
{
    try {
        if (str_contains($input, '@')) {
            $stmt = $pdo->prepare(
                'SELECT u.*, r.label AS role_label
                 FROM users u
                 INNER JOIN roles r ON r.role_key = u.role_key
                 WHERE LOWER(u.email) = ? OR LOWER(u.username) = ?
                 LIMIT 1'
            );
            $stmt->execute([$input, $username]);
        } else {
            // Allow bare username (staff) or student ID
            $stmt = $pdo->prepare(
                'SELECT u.*, r.label AS role_label
                 FROM users u
                 INNER JOIN roles r ON r.role_key = u.role_key
                 WHERE LOWER(u.username) = ?
                    OR LOWER(u.student_id) = ?
                    OR LOWER(u.email) = ?
                 LIMIT 1'
            );
            $emailGuess = $username . '@bestlink.edu.ph';
            $stmt->execute([$username, $username, $emailGuess]);
        }

        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('SMS2 find user failed: ' . $e->getMessage());
        return null;
    }
}

function smsIsAccountLocked(array $user): bool
{
    if (!empty($user['locked_until'])) {
        $until = strtotime((string) $user['locked_until']);
        if ($until !== false && $until > time()) {
            return true;
        }
        // Expired cooldown — do not keep locking forever on status alone
        return false;
    }

    // Locked with no cooldown timestamp (manual / legacy)
    return ($user['status'] ?? '') === 'locked';
}

function smsClearLockIfExpired(array $user): void
{
    if (empty($user['locked_until'])) {
        return;
    }

    $until = strtotime((string) $user['locked_until']);
    if ($until === false || $until > time()) {
        return;
    }

    $pdo = db();
    if (!$pdo) {
        return;
    }

    $pdo->prepare(
        'UPDATE users SET locked_until = NULL, failed_login_attempts = 0,
         status = CASE WHEN status = \'locked\' THEN \'active\' ELSE status END
         WHERE id = ?'
    )->execute([(int) $user['id']]);
}

function smsLockoutSeconds(): int
{
    $unit = strtolower(trim(smsSetting('lockout_unit', '')));
    $value = (int) smsSetting('lockout_value', '0');
    if ($value > 0 && in_array($unit, ['minute', 'minutes', 'hour', 'hours', 'second', 'seconds'], true)) {
        $multiplier = match ($unit) {
            'minute', 'minutes' => 60,
            'hour', 'hours' => 3600,
            default => 1,
        };
        return max(1, $value * $multiplier);
    }

    // Prefer the canonical minutes setting when present. Older versions used
    // lockout_seconds as a compatibility field and could leave it stale.
    $minutes = (int) smsSetting('lockout_minutes', '0');
    if ($minutes > 0) {
        return $minutes * 60;
    }
    return max(1, (int) smsSetting('lockout_seconds', '300'));
}

function smsFormatDuration(int $seconds): string
{
    $seconds = max(0, $seconds);
    if ($seconds < 60) {
        return $seconds . ' second' . ($seconds === 1 ? '' : 's');
    }
    $mins = (int) floor($seconds / 60);
    $secs = $seconds % 60;
    if ($secs === 0) {
        return $mins . ' minute' . ($mins === 1 ? '' : 's');
    }
    return $mins . ' min ' . $secs . ' sec';
}

function smsLockRemainingMinutes(array $user): int
{
    if (empty($user['locked_until'])) {
        return 0;
    }
    $until = strtotime((string) $user['locked_until']);
    if ($until === false || $until <= time()) {
        return 0;
    }
    return max(1, (int) ceil(($until - time()) / 60));
}

function smsLockRemainingSeconds(array $user): int
{
    if (empty($user['locked_until'])) {
        return 0;
    }
    $until = strtotime((string) $user['locked_until']);
    if ($until === false || $until <= time()) {
        return 0;
    }
    return max(1, $until - time());
}

function smsLoginThrottleKey(string $loginInput = ''): string
{
    $ip = smsClientIp();
    $norm = strtolower(trim($loginInput));
    // IP-wide key (anti-spam for random emails) — primary gate
    if ($norm === '') {
        return hash('sha256', 'ip|' . $ip);
    }
    // Failed-attempt limits follow the account/login identifier across IPs;
    // the separate empty-input key remains IP-wide for anonymous spam control.
    return hash('sha256', 'login|' . $norm);
}

function smsEnsureLoginThrottleTables(): void
{
    if (function_exists('smsEnsureSecurityTables')) {
        smsEnsureSecurityTables();
    }
}

/**
 * @return array{attempts:int,max:int,remaining:?int,locked:bool,lock_seconds:int,locked_until:?string}
 */
function smsGetLoginThrottle(string $loginInput = ''): array
{
    smsEnsureLoginThrottleTables();
    $pdo = db();
    $maxFails = max(0, (int) smsSetting('max_failed_logins', '3'));
    $lockSeconds = smsLockoutSeconds();
    $empty = [
        'attempts' => 0,
        'max' => $maxFails,
        'remaining' => $maxFails > 0 ? $maxFails : null,
        'locked' => false,
        'lock_seconds' => $lockSeconds,
        'locked_until' => null,
    ];
    if (!$pdo) {
        return $empty;
    }

    $key = smsLoginThrottleKey($loginInput);
    $stmt = $pdo->prepare('SELECT attempts, locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row) {
        return $empty;
    }

    $lockedUntil = $row['locked_until'] ?? null;
    if ($lockedUntil) {
        $untilTs = strtotime((string) $lockedUntil);
        if ($untilTs !== false && $untilTs <= time()) {
            $pdo->prepare('UPDATE login_throttles SET attempts = 0, locked_until = NULL WHERE throttle_key = ?')
                ->execute([$key]);
            return $empty;
        }
        if ($untilTs !== false && $untilTs > time()) {
            return [
                'attempts' => (int) $row['attempts'],
                'max' => $maxFails,
                'remaining' => 0,
                'locked' => true,
                'lock_seconds' => $lockSeconds,
                'locked_until' => (string) $lockedUntil,
            ];
        }
    }

    $attempts = (int) $row['attempts'];
    return [
        'attempts' => $attempts,
        'max' => $maxFails,
        'remaining' => $maxFails > 0 ? max(0, $maxFails - $attempts) : null,
        'locked' => false,
        'lock_seconds' => $lockSeconds,
        'locked_until' => null,
    ];
}

/**
 * @return array{attempts:int,max:int,remaining:?int,locked:bool,lock_seconds:int,locked_until:?string}
 */
function smsRegisterLoginThrottleFailure(string $loginInput = ''): array
{
    smsEnsureLoginThrottleTables();
    $pdo = db();
    $maxFails = max(0, (int) smsSetting('max_failed_logins', '3'));
    $lockSeconds = smsLockoutSeconds();
    $key = smsLoginThrottleKey($loginInput);
    $ip = smsClientIp();

    $result = [
        'attempts' => 1,
        'max' => $maxFails,
        'remaining' => $maxFails > 0 ? max(0, $maxFails - 1) : null,
        'locked' => false,
        'lock_seconds' => $lockSeconds,
        'locked_until' => null,
    ];

    if (!$pdo) {
        return $result;
    }

    $current = smsGetLoginThrottle($loginInput);
    if (!empty($current['locked'])) {
        return $current;
    }

    // Atomic increment — prevents spam/race from skipping the lock threshold
    try {
        $pdo->prepare(
            'INSERT INTO login_throttles (throttle_key, ip_address, attempts, locked_until)
             VALUES (?, ?, 1, NULL)
             ON DUPLICATE KEY UPDATE
                attempts = attempts + 1,
                ip_address = VALUES(ip_address),
                locked_until = IF(locked_until IS NOT NULL AND locked_until > NOW(), locked_until, NULL)'
        )->execute([$key, $ip]);
    } catch (PDOException $e) {
        error_log('Login throttle could not record a failure: ' . $e->getMessage());
        return $result;
    }

    $stmt = $pdo->prepare('SELECT attempts, locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch() ?: [];
    $attempts = max(1, (int) ($row['attempts'] ?? 1));
    $lockedUntil = null;
    $locked = false;

    if ($maxFails > 0 && $attempts >= $maxFails) {
        $locked = true;
        $pdo->prepare(
            'UPDATE login_throttles
             SET locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND)
             WHERE throttle_key = ?'
        )->execute([$lockSeconds, $key]);
        $fresh = $pdo->prepare('SELECT locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1');
        $fresh->execute([$key]);
        $lockedUntil = $fresh->fetchColumn() ?: null;
        if (is_string($lockedUntil) && $lockedUntil !== '') {
            $lockedUntil = (string) $lockedUntil;
        } else {
            $lockedUntil = null;
        }
    }

    return [
        'attempts' => $attempts,
        'max' => $maxFails,
        'remaining' => $maxFails > 0 ? max(0, $maxFails - $attempts) : null,
        'locked' => $locked,
        'lock_seconds' => $lockSeconds,
        'locked_until' => $lockedUntil,
    ];
}

function smsClearLoginThrottle(string $loginInput = ''): void
{
    $pdo = db();
    if (!$pdo) {
        return;
    }
    smsEnsureLoginThrottleTables();
    $pdo->prepare('DELETE FROM login_throttles WHERE throttle_key = ?')
        ->execute([smsLoginThrottleKey($loginInput)]);
}

/**
 * Force IP throttle into locked state (no extra attempt increment).
 */
function smsForceLoginThrottleLock(string $loginInput = '', ?int $lockSeconds = null, ?int $minAttempts = null): ?string
{
    smsEnsureLoginThrottleTables();
    $pdo = db();
    if (!$pdo) {
        return null;
    }
    $seconds = max(1, $lockSeconds ?? smsLockoutSeconds());
    $attempts = max(1, $minAttempts ?? max(1, (int) smsSetting('max_failed_logins', '3')));
    $key = smsLoginThrottleKey($loginInput);
    try {
        $pdo->prepare(
            'INSERT INTO login_throttles (throttle_key, ip_address, attempts, locked_until)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE
                attempts = GREATEST(attempts, VALUES(attempts)),
                locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND),
                ip_address = VALUES(ip_address)'
        )->execute([$key, smsClientIp(), $attempts, $seconds, $seconds]);
    } catch (PDOException $e) {
        error_log('Login throttle could not record a lock: ' . $e->getMessage());
        return null;
    }

    $stmt = $pdo->prepare('SELECT locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $until = $stmt->fetchColumn();
    return $until ? (string) $until : null;
}

function smsLoginGateSet(?string $lockedUntil, string $message, string $alert = 'warning', ?int $lockSeconds = null): void
{
    // Always anchor the UI gate to PHP time so countdown/lock cannot
    // disappear immediately due to MySQL/PHP timezone skew.
    $seconds = max(1, $lockSeconds ?? smsLockoutSeconds());
    $untilTs = time() + $seconds;
    if ($lockedUntil) {
        $parsed = (int) strtotime($lockedUntil);
        if ($parsed > time()) {
            $untilTs = max($untilTs, $parsed);
        }
    }
    $_SESSION['login_gate'] = [
        'until' => $untilTs,
        'message' => $message,
        'alert' => $alert,
    ];
}

function smsLoginGateClear(): void
{
    unset($_SESSION['login_gate']);
}

/**
 * @return array{active:bool,message:string,alert:string,remaining_minutes:int,until:int}|null
 */
function smsLoginGateStatus(): ?array
{
    $gate = $_SESSION['login_gate'] ?? null;
    if (!is_array($gate) || empty($gate['until'])) {
        return null;
    }
    $until = (int) $gate['until'];
    if ($until <= time()) {
        smsLoginGateClear();
        return null;
    }
    $mins = max(1, (int) ceil(($until - time()) / 60));
    $message = (string) ($gate['message'] ?? '');
    if ($message === '') {
        $message = 'Login is temporarily locked. Please wait ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . ' before trying again.';
    }
    return [
        'active' => true,
        'message' => $message,
        'alert' => (string) ($gate['alert'] ?? 'warning'),
        'remaining_minutes' => $mins,
        'until' => $until,
    ];
}

function smsFailMessageFromThrottle(array $info, bool $unknownUser = false): array
{
    $lockSeconds = (int) ($info['lock_seconds'] ?? smsLockoutSeconds());
    $lockLabel = smsFormatDuration($lockSeconds);
    if (!empty($info['locked'])) {
        $msg = 'Login is temporarily locked after too many failed attempts. Please wait '
            . $lockLabel
            . ' before trying again. Sign-in is disabled until the cooldown ends.';
        return ['code' => 'locked', 'message' => $msg, 'alert' => 'warning', 'show_reset' => true];
    }

    $remaining = $info['remaining'] ?? null;
    $max = (int) ($info['max'] ?? 0);
    // The same words for unknown and known accounts, so replies do not reveal which exist.
    $prefix = 'Invalid username or password.';

    if ($max > 0 && $remaining === 1) {
        return [
            'code' => 'last_attempt',
            'message' => $prefix . ' Warning: this is your last attempt. One more failure will lock this login for '
                . $lockLabel . '. If you forgot your password, reset it now.',
            'alert' => 'warning',
            'show_reset' => true,
        ];
    }

    if ($max > 0 && $remaining !== null) {
        return [
            'code' => $unknownUser ? 'unknown' : 'bad_password',
            'message' => $prefix . ' ' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining.'
                . ' If you forgot your password, use Forgot password to reset it.',
            'alert' => 'danger',
            'show_reset' => true,
        ];
    }

    return [
        'code' => $unknownUser ? 'unknown' : 'bad_password',
        'message' => $prefix . ' If you forgot your password, use Forgot password to reset it.',
        'alert' => 'danger',
        'show_reset' => true,
    ];
}

function smsRegisterFailedLogin(array $user): array
{
    $pdo = db();
    $maxFails = max(0, (int) smsSetting('max_failed_logins', '3'));
    $lockSeconds = smsLockoutSeconds();
    $result = [
        'attempts' => ((int) $user['failed_login_attempts']) + 1,
        'max' => $maxFails,
        'remaining' => null,
        'locked' => false,
        'lock_seconds' => $lockSeconds,
        'locked_until' => null,
    ];

    if (!$pdo) {
        $attempts = (int) $result['attempts'];
        $result['remaining'] = $maxFails > 0 ? max(0, $maxFails - $attempts) : null;
        return $result;
    }

    // Atomic increment — rapid spam clicks must still hit the lock threshold
    $pdo->prepare(
        'UPDATE users SET failed_login_attempts = failed_login_attempts + 1 WHERE id = ?'
    )->execute([(int) $user['id']]);

    $fresh = $pdo->prepare(
        'SELECT failed_login_attempts, locked_until, status FROM users WHERE id = ? LIMIT 1'
    );
    $fresh->execute([(int) $user['id']]);
    $row = $fresh->fetch() ?: [];
    $attempts = max(1, (int) ($row['failed_login_attempts'] ?? 1));
    $result['attempts'] = $attempts;
    $result['remaining'] = $maxFails > 0 ? max(0, $maxFails - $attempts) : null;

    if ($maxFails > 0 && $attempts >= $maxFails) {
        $pdo->prepare(
            'UPDATE users
             SET locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND), status = \'locked\'
             WHERE id = ?'
        )->execute([$lockSeconds, (int) $user['id']]);

        $result['locked'] = true;
        $result['remaining'] = 0;
        $untilStmt = $pdo->prepare('SELECT locked_until FROM users WHERE id = ? LIMIT 1');
        $untilStmt->execute([(int) $user['id']]);
        $result['locked_until'] = $untilStmt->fetchColumn() ?: null;

        logActivity(
            'lockout',
            'Login locked after failed attempts',
            'System',
            (int) $user['id'],
            (string) $user['full_name'],
            (string) $user['role_key'],
            false
        );
    }

    return $result;
}

function smsRegisterSuccessfulLogin(array $user): void
{
    $pdo = db();
    if (!$pdo) {
        return;
    }

    $pdo->prepare(
        'UPDATE users
         SET failed_login_attempts = 0, locked_until = NULL,
             last_login_at = NOW(), last_login_ip = ?,
             status = CASE WHEN status = \'locked\' THEN \'active\' ELSE status END
         WHERE id = ?'
    )->execute([smsClientIp(), (int) $user['id']]);
}

/**
 * Database-backed login with detailed result for UI messaging.
 *
 * @return array{ok:bool,code:string,message:string,alert:string,show_reset:bool,locked:bool,locked_until:?string}
 */
function smsLoginAttempt(string $username, string $password): array
{
    $pack = static function (
        string $code,
        string $message,
        string $alert = 'danger',
        bool $showReset = false,
        bool $locked = false,
        ?string $lockedUntil = null
    ): array {
        return [
            'ok' => false,
            'code' => $code,
            'message' => $message,
            'alert' => $alert,
            'show_reset' => $showReset,
            'locked' => $locked,
            'locked_until' => $lockedUntil,
        ];
    };

    if (trim($username) === '' || trim($password) === '') {
        return $pack('empty', 'Please enter your email and password.');
    }

    if (smsLoginIpBlocked()) {
        return $pack('locked', 'Too many failed sign-ins from this network. Please try again later.', 'warning', false, true, null);
    }

    // IP / login gate first (covers random spam emails too)
    $throttle = smsGetLoginThrottle($username);
    if (!empty($throttle['locked'])) {
        $secs = 0;
        if (!empty($throttle['locked_until'])) {
            $untilTs = strtotime((string) $throttle['locked_until']);
            if ($untilTs !== false && $untilTs > time()) {
                $secs = max(1, $untilTs - time());
            }
        }
        if ($secs <= 0) {
            $secs = (int) ($throttle['lock_seconds'] ?? smsLockoutSeconds());
        }
        $msg = 'Login is temporarily locked after too many failed attempts. Please wait '
            . smsFormatDuration($secs)
            . ' before trying again. Sign-in is disabled until the cooldown ends.';
        return $pack('locked', $msg, 'warning', false, true, $throttle['locked_until'] ?? null);
    }

    $user = smsFindUserByLogin($username);
    if (!$user) {
        // Same bcrypt work as a real account, so timing does not reveal which exist.
        password_hash($password, PASSWORD_DEFAULT);
        smsRegisterLoginIpFailure();
        $failInfo = smsRegisterLoginThrottleFailure($username);
        logActivity(
            'login_failed',
            'Invalid login attempt (unknown credentials)',
            'System',
            null,
            'Unknown',
            null,
            false
        );
        $msg = smsFailMessageFromThrottle($failInfo, true);
        return $pack(
            $msg['code'],
            $msg['message'],
            $msg['alert'],
            $msg['show_reset'],
            !empty($failInfo['locked']),
            $failInfo['locked_until'] ?? null
        );
    }

    smsClearLockIfExpired($user);
    $fresh = smsFindUserByLogin($username);
    if ($fresh) {
        $user = $fresh;
    }

    if (smsIsAccountLocked($user)) {
        $secs = smsLockRemainingSeconds($user);
        if ($secs <= 0) {
            $secs = smsLockoutSeconds();
        }
        logActivity(
            'login_failed',
            'Login blocked — login locked',
            'System',
            (int) $user['id'],
            (string) $user['full_name'],
            (string) $user['role_key'],
            false
        );
        $msg = 'Login is temporarily locked after too many failed attempts. Please wait '
            . smsFormatDuration($secs)
            . ' before trying again. Sign-in is disabled until the cooldown ends.';
        $until = (string) ($user['locked_until'] ?? '');
        smsForceLoginThrottleLock($username, $secs > 0 ? $secs : null);
        return $pack('locked', $msg, 'warning', false, true, $until !== '' ? $until : null);
    }

    $passwordOk = password_verify($password, (string) $user['password_hash']);

    // Deactivated accounts answer like any other until the password is right, and
    // never touch the lock columns: an expired lock would turn them active again.
    if (in_array($user['status'], ['inactive', 'suspended'], true)) {
        logActivity(
            'login_failed',
            'Login blocked — account status: ' . $user['status'],
            'System',
            (int) $user['id'],
            (string) $user['full_name'],
            (string) $user['role_key'],
            false
        );
        if ($passwordOk) {
            return $pack('inactive', 'This login cannot be used right now. Contact your administrator.');
        }
        smsRegisterLoginIpFailure();
        $failInfo = smsRegisterLoginThrottleFailure($username);
        $msg = smsFailMessageFromThrottle($failInfo, false);
        return $pack($msg['code'], $msg['message'], $msg['alert'], $msg['show_reset'], !empty($failInfo['locked']), $failInfo['locked_until'] ?? null);
    }

    if (!$passwordOk) {
        smsRegisterLoginIpFailure();
        $userFail = smsRegisterFailedLogin($user);
        $ipFail = smsRegisterLoginThrottleFailure($username);
        // Use the stricter of the two
        $failInfo = $userFail;
        if (!empty($ipFail['locked']) && empty($userFail['locked'])) {
            $failInfo = $ipFail;
        } elseif (!empty($ipFail['locked']) && !empty($userFail['locked'])) {
            $failInfo = $userFail;
            if (empty($failInfo['locked_until']) && !empty($ipFail['locked_until'])) {
                $failInfo['locked_until'] = $ipFail['locked_until'];
            }
        } elseif (
            isset($ipFail['remaining'], $userFail['remaining'])
            && $ipFail['remaining'] !== null
            && $userFail['remaining'] !== null
            && $ipFail['remaining'] < $userFail['remaining']
        ) {
            $failInfo = $ipFail;
        }

        logActivity(
            'login_failed',
            'Invalid password',
            'System',
            (int) $user['id'],
            (string) $user['full_name'],
            (string) $user['role_key'],
            false
        );

        $msg = smsFailMessageFromThrottle($failInfo, false);
        $isLocked = !empty($failInfo['locked']);
        if ($isLocked) {
            logActivity('account_locked', 'Login locked after repeated failures', 'System',
                (int) $user['id'], (string) $user['full_name'], (string) $user['role_key'], false);
            $until = smsForceLoginThrottleLock(
                $username,
                (int) ($failInfo['lock_seconds'] ?? smsLockoutSeconds()),
                (int) ($failInfo['attempts'] ?? 0)
            );
            if ($until && empty($failInfo['locked_until'])) {
                $failInfo['locked_until'] = $until;
            }
        }
        return $pack(
            $msg['code'],
            $msg['message'],
            $msg['alert'],
            $msg['show_reset'],
            $isLocked,
            $failInfo['locked_until'] ?? null
        );
    }

    // Rehash if algorithm upgraded
    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        $pdo = db();
        if ($pdo) {
            $pdo->prepare('UPDATE users SET password_hash = ?, password_changed_at = password_changed_at WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
        }
    }

    require_once __DIR__ . '/totp.php';
    if (smsAuthenticatorIsEnabled((int) $user['id'])) {
        // Password OK — require Authenticator / email OTP before full session
        session_regenerate_id(true);
        $_SESSION['pending_2fa'] = [
            'user_id' => (int) $user['id'],
            'username' => $username,
            'at' => time(),
            'method' => 'authenticator',
        ];
        smsClearLoginThrottle($username);
        return [
            'ok' => false,
            'code' => 'needs_2fa',
            'message' => 'Enter your Authenticator code or email OTP to finish signing in.',
            'alert' => 'info',
            'show_reset' => false,
            'locked' => false,
            'locked_until' => null,
            'needs_2fa' => true,
        ];
    }

    return smsCompleteLoginSession($user, $username);
}

/**
 * Credential-stuffing limit across usernames from one address. Off until
 * TRUSTED_PROXY_CIDRS is set: without it every user shares the proxy's address.
 */
function smsLoginIpLimitActive(): bool
{
    return trim((string) getenv('TRUSTED_PROXY_CIDRS')) !== '';
}

function smsLoginIpBlocked(): bool
{
    $pdo = db();
    if (!$pdo || !smsLoginIpLimitActive()) {
        return false;
    }
    try {
        smsEnsureLoginThrottleTables();
        $stmt = $pdo->prepare('SELECT locked_until > NOW() FROM login_throttles WHERE throttle_key = ? LIMIT 1');
        $stmt->execute([hash('sha256', 'ip-fail|' . smsClientIp())]);
        return (int) $stmt->fetchColumn() === 1;
    } catch (Throwable $e) {
        error_log('SMS2: IP login limit read failed: ' . $e->getMessage());
        return false;
    }
}

function smsRegisterLoginIpFailure(): void
{
    $pdo = db();
    if (!$pdo || !smsLoginIpLimitActive()) {
        return;
    }
    try {
        $max = max(10, (int) smsSetting('login_ip_max_failures', '30'));
        $pdo->prepare(
            'INSERT INTO login_throttles (throttle_key, ip_address, attempts, locked_until)
             VALUES (?, ?, 1, NULL)
             ON DUPLICATE KEY UPDATE
                locked_until = IF(updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), NULL,
                    IF(attempts + 1 >= ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE), locked_until)),
                attempts = IF(updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, attempts + 1)'
        )->execute([hash('sha256', 'ip-fail|' . smsClientIp()), smsClientIp(), $max]);
    } catch (Throwable $e) {
        error_log('SMS2: IP login limit write failed: ' . $e->getMessage());
    }
}

/**
 * Finalize login session after password (+ optional 2FA) succeeds.
 *
 * @param array<string,mixed> $user
 * @return array{ok:bool,code:string,message:string,alert:string,show_reset:bool,locked:bool,locked_until:?string}
 */
function smsCompleteLoginSession(array $user, string $username = ''): array
{
    smsRegisterSuccessfulLogin($user);
    if ($username !== '') {
        smsClearLoginThrottle($username);
    }
    smsLoginGateClear();
    unset($_SESSION['pending_2fa']);

    session_regenerate_id(true);
    // Any token issued before sign-in dies with the anonymous session.
    unset($_SESSION['csrf_token']);

    $_SESSION['user_id']       = (int) $user['id'];
    $_SESSION['user_name']     = (string) $user['full_name'];
    $_SESSION['user_role']     = (string) ($user['role_label'] ?? $user['role_key']);
    $_SESSION['user_role_key'] = (string) $user['role_key'];
    $_SESSION['user_email']    = (string) $user['email'];
    $_SESSION['must_change_password'] = (int) ($user['must_change_password'] ?? 0);
    $_SESSION['last_activity'] = time();
    $_SESSION['login_at'] = time();
    require_once __DIR__ . '/module-controls.php';
    $_SESSION['user_kick_epoch'] = smsUserKickEpoch((int) $user['id']);
    unset($_SESSION['presence_touched_at']);
    smsTouchUserPresence((int) $user['id']);

    if (!empty($user['student_id'])) {
        $_SESSION['student_id'] = (string) $user['student_id'];
    } else {
        unset($_SESSION['student_id']);
    }

    $primaryModule = smsPrimaryModuleForRole((string) $user['role_key']);

    logActivity(
        'login',
        'Logged in successfully',
        $primaryModule,
        (int) $user['id'],
        (string) $user['full_name'],
        (string) $user['role_key'],
        false
    );

    return [
        'ok' => true,
        'code' => 'ok',
        'message' => '',
        'alert' => 'success',
        'show_reset' => false,
        'locked' => false,
        'locked_until' => null,
    ];
}

/**
 * Database-backed login.
 */
function attemptLogin(string $username, string $password): bool
{
    return smsLoginAttempt($username, $password)['ok'];
}

/**
 * Create a password-reset token. Returns raw token (for link) or null.
 */
function smsCreatePasswordResetToken(int $userId): ?string
{
    $pdo = db();
    if (!$pdo) {
        return null;
    }

    $recent = $pdo->prepare(
        'SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
    );
    $recent->execute([$userId]);
    if ((int) $recent->fetchColumn() >= 3) {
        return null;
    }

    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);

    // Invalidate previous unused tokens
    $pdo->prepare(
        'UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL'
    )->execute([$userId]);

    $pdo->prepare(
        'INSERT INTO password_resets (user_id, token_hash, expires_at, created_ip)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), ?)'
    )->execute([$userId, $hash, smsClientIp()]);

    return $raw;
}

/**
 * Consume reset token and set new password.
 */
function smsResetPasswordWithToken(string $rawToken, string $newPassword): bool
{
    $pdo = db();
    if (!$pdo) {
        return false;
    }

    $hash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare(
        'SELECT r.id, r.user_id, u.status, u.username, u.email FROM password_resets r
         INNER JOIN users u ON u.id = r.user_id
         WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    if (!$row || !in_array((string) $row['status'], ['active', 'locked'], true)) {
        return false;
    }
    if (empty(smsValidatePasswordForAccount($newPassword, (string) $row['username'], (string) $row['email'])['ok'])) {
        return false;
    }

    $userId = (int) $row['user_id'];
    $pdo->beginTransaction();
    try {
        // Claim the token first: of two requests at once, only one can win.
        $claim = $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ? AND used_at IS NULL');
        $claim->execute([(int) $row['id']]);
        if ($claim->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $pdo->prepare(
            'UPDATE users
             SET password_hash = ?, must_change_password = 0, password_changed_at = NOW(),
                 failed_login_attempts = 0, locked_until = NULL,
                 status = CASE WHEN status = \'locked\' THEN \'active\' ELSE status END
             WHERE id = ?'
        )->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);

        require_once __DIR__ . '/module-controls.php';
        smsBumpUserKickEpoch($pdo, $userId);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return false;
    }

    logActivity('password_reset', 'Password reset via token', 'System', $userId);
    smsNotifyPasswordChanged($userId);
    return true;
}

/**
 * Admin / self password update.
 */
/** The person changing their own password stays signed in, under a new session ID. */
function smsKeepCurrentSessionAfterRevoke(int $userId, int $generation): void
{
    if ((int) ($_SESSION['user_id'] ?? 0) !== $userId) {
        return;
    }
    $_SESSION['user_kick_epoch'] = $generation;
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

function smsSetUserPassword(int $userId, string $newPassword, bool $forceChange = false): bool
{
    $pdo = db();
    if (!$pdo || $userId <= 0) {
        return false;
    }

    $accountStmt = $pdo->prepare('SELECT username, email FROM users WHERE id = ? LIMIT 1');
    $accountStmt->execute([$userId]);
    $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        return false;
    }
    $validation = smsValidatePasswordForAccount(
        $newPassword,
        (string) ($account['username'] ?? ''),
        (string) ($account['email'] ?? '')
    );
    if (!$validation['ok']) {
        return false;
    }

    $ownsTransaction = !$pdo->inTransaction();
    try {
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        $updated = $pdo->prepare(
            'UPDATE users
             SET password_hash = ?, must_change_password = ?, password_changed_at = NOW()
             WHERE id = ?'
        );
        $updated->execute([
            password_hash($newPassword, PASSWORD_DEFAULT),
            $forceChange ? 1 : 0,
            $userId,
        ]);
        if ($updated->rowCount() < 1) {
            throw new RuntimeException('Password update did not affect an account.');
        }
        // Every password change ends the account's other sessions.
        require_once __DIR__ . '/module-controls.php';
        $generation = smsBumpUserKickEpoch($pdo, $userId);
        smsKeepCurrentSessionAfterRevoke($userId, $generation);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function logout(): void
{
    $uid = isAuthenticated() ? getCurrentUserId() : null;
    if (isAuthenticated()) {
        $mod = smsPrimaryModuleForRole(getCurrentUserRoleKey());
        logActivity('logout', 'Logged out', $mod);
    }

    if ($uid) {
        smsMarkUserOffline((int) $uid);
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'] ?? '',
            (bool) ($params['secure'] ?? false),
            (bool) ($params['httponly'] ?? true)
        );
    }

    session_destroy();
}

/**
 * Ensure users.last_seen_at exists for online/offline presence.
 */
function smsEnsureUserPresenceColumn(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    if (!$pdo) {
        return;
    }
    try {
        $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'last_seen_at'")->fetch();
        if (!$col) {
            $pdo->exec(
                'ALTER TABLE users
                 ADD COLUMN last_seen_at DATETIME NULL AFTER last_login_at,
                 ADD KEY idx_users_last_seen (last_seen_at)'
            );
        }
    } catch (Throwable $e) {
        // Column may already exist under race — ignore
    }
}

/**
 * Heartbeat: mark the signed-in user as online (throttled).
 * Uses PHP clock (not MySQL NOW) so Online status matches app timezone.
 */
function smsTouchUserPresence(?int $userId = null): void
{
    $userId = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return;
    }

    $now = time();
    $lastTouch = (int) ($_SESSION['presence_touched_at'] ?? 0);
    if ($lastTouch > 0 && ($now - $lastTouch) < 45) {
        return;
    }

    smsEnsureUserPresenceColumn();
    $pdo = db();
    if (!$pdo) {
        return;
    }
    try {
        $stmt = $pdo->prepare('UPDATE users SET last_seen_at = ? WHERE id = ? LIMIT 1');
        $stmt->execute([date('Y-m-d H:i:s', $now), $userId]);
        $_SESSION['presence_touched_at'] = $now;
    } catch (Throwable $e) {
        // ignore
    }
}

function smsMarkUserOffline(int $userId): void
{
    if ($userId <= 0) {
        return;
    }
    smsEnsureUserPresenceColumn();
    $pdo = db();
    if (!$pdo) {
        return;
    }
    try {
        $stmt = $pdo->prepare('UPDATE users SET last_seen_at = NULL WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
    } catch (Throwable $e) {
        // ignore
    }
}

/** True when last_seen_at is within the online window (default 5 minutes). */
function smsUserIsOnline(?string $lastSeenAt, int $onlineSeconds = 300): bool
{
    $lastSeenAt = trim((string) $lastSeenAt);
    if ($lastSeenAt === '' || $lastSeenAt === '0000-00-00 00:00:00') {
        return false;
    }
    $ts = strtotime($lastSeenAt);
    if ($ts === false) {
        return false;
    }
    return (time() - $ts) <= max(60, $onlineSeconds);
}

/** @return array<string,string> Legacy Payment capability key => canonical key. */
function paymentPermissionAliases(): array
{
    return [
        'payment.billing' => 'billing.individual.process', 'payment.fee_setup' => 'fee.manage',
        'payment.ledger' => 'ledger.view', 'payment.concern.review' => 'payment.concern.view', 'payment.concern_review' => 'payment.concern.view',
        'payment.managed_bulk_operate' => 'billing.bulk.process', 'payment.managed_bulk_detail' => 'billing.bulk.view',
        'payment.managed_bulk_approve' => 'billing.bulk.approve', 'payment.analytics' => 'report.view',
        'payment.collection_analytics_view' => 'report.view', 'payment.online_payment_config' => 'integration.paymongo.manage',
        'payment.accounting_users_view' => 'payment_users.view', 'payment.accounting_users_manage' => 'payment_users.update',
        'payment_users.reset_password' => 'payment_users.password.reset',
    ];
}
function paymentCanonicalPermission(string $permission): string { return paymentPermissionAliases()[$permission] ?? $permission; }
/** Capabilities exposed in the matrix must have a complete enforcement path. */
function paymentCapabilityImplemented(string $permission): bool
{
    return !in_array(paymentCanonicalPermission($permission), [
        'ar.view',
        'ar.manage',
        'payment.verify',
        'billing.bulk.resume',
        'payment.reconciliation.process',
        'payment.reconciliation.exception.approve',
    ], true);
}
/** @return list<string> Canonical capability followed by every registered legacy alias. */
function paymentEquivalentPermissionKeys(string $permission): array
{
    $canonical = paymentCanonicalPermission($permission);
    $keys = [$canonical];
    foreach (paymentPermissionAliases() as $alias => $target) {
        if ($target === $canonical) $keys[] = $alias;
    }
    return array_values(array_unique($keys));
}
/** @return array<string,list<string>> */
function paymentRolePermissionBundles(): array
{
    return [
        'accounting_officer' => ['billing.individual.process','billing.bulk.create','billing.bulk.preview','billing.bulk.process','billing.bulk.retry','billing.bulk.resume','billing.bulk.view','billing.individual.review','ar.view','payment.discount','ledger.view','ledger.export','payment.concern.view','payment.concern.evidence.review','payment.concern.decision','payment.concern.verify','payment.reconciliation.view','payment.reconciliation.process','payment.reconciliation.import','report.view'],
        'accounting_admin' => ['fee.view','fee.manage','fee.activate','billing.individual.review','billing.bulk.view','billing.bulk.approve','payment.verify','ledger.view','ledger.export','ar.view','ar.manage','payment.reconciliation.exception.approve','report.view','report.export','school_sales.catalog.view','school_sales.catalog.manage','school_sales.catalog.activate'],
        'cashier' => ['payment.collection','payment.walkin_history','payment.school_sales','payment.cashier_dashboard','billing.individual.review'],
        'mis_admin' => ['payment.mis_overview','payment.permissions.manage','payment.security.view','payment_users.view','payment_users.create','payment_users.update','payment_users.role.assign','payment_users.activate','payment_users.deactivate','payment_users.unlock','payment_users.password.reset','integration.paymongo.manage','integration.ocr.manage'],
    ];
}
/** @return list<string> */
function paymentPermissionCatalog(): array
{
    $permissions=[];foreach(paymentRolePermissionBundles() as $bundle)$permissions=array_merge($permissions,$bundle);
    $permissions=array_values(array_unique($permissions));sort($permissions,SORT_STRING);return $permissions;
}
function paymentRoleAllowsPermission(string $role,string $permission): bool
{
    $role=smsNormalizeRoleKey($role);$permission=paymentCanonicalPermission($permission);$bundles=paymentRolePermissionBundles();
    return in_array($permission,$bundles[$role]??[],true);
}
function requirePaymentPermission(string $permission): void
{
    if (!paymentEffectivePermission(getCurrentUserRoleKey(), $permission)) {
        http_response_code(403);
        die('403 Forbidden: You do not have the required permission ('. htmlspecialchars($permission) .') to access this module.');
    }
}
