<?php
declare(strict_types=1);

/*
 * RBAC-EV layer 1 (owner decision RE-3 = A): every cell of SPEC-02 rev 5 §5 at function level.
 *
 * The expected matrix below is written from SPEC-02 §5 (TARGET column as approved: R-4 retires four Accounting Admin
 * permissions, RE-1 adds report.admin_dashboard.view). It is NOT derived from the code. Every cell is checked through
 * paymentPermissionDecision() and the real bundles, with no grant row (null), a granted = 1 row (true) and a
 * granted = 0 row (false):
 *   ✔  allowed without a row and with granted = 1; denied with granted = 0 ........ AC-02.01 (allow), AC-02.04
 *   ✔ᴱ denied without a row; allowed with granted = 1; denied with granted = 0 ...... AC-02.03, AC-02.04
 *   ✘  denied in all three cases (a row can never exceed the bundle) ................ AC-02.01
 *   ⊘  denied in all three cases, even with granted = 1 ............................. AC-02.02
 * Also: the four retired permissions and their alias are denied for every role (R-4); report.admin_dashboard.view is
 * the Accounting Admin's only (RE-1); Core superadmin, sms_admin, admin, finance and payment_admin get nothing
 * (AC-02.06, R-1); the code's permission catalog equals the SPEC-02 §5 permission list.
 * No database is used. Exit 0 = PASS, anything else = FAIL.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(2);
}

$checks = 0;
$byAc = [];
$failures = [];

function spec02Check(bool $ok, string $ac, string $message): void
{
    global $checks, $byAc, $failures;
    $checks++;
    $byAc[$ac] = ($byAc[$ac] ?? 0) + 1;
    if (!$ok) $failures[] = "[$ac] $message";
}

try {
    require_once __DIR__ . '/../config/config.php';
    require_once ROOT_PATH . '/includes/authentication.php';

    $roles = ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'];
    // SPEC-02 rev 5 §5. Order of each row: MIS, Accounting Admin, Accounting Officer, Cashier.
    // Y = ✔, E = ✔ᴱ, N = ✘, X = ⊘.
    $matrix = [
        // 5.1 Configuration
        'fee.view' => 'NYNN',
        'fee.manage' => 'NYNN',
        'fee.activate' => 'NENN',
        'academic_term.manage' => 'NENN',
        'school_sales.catalog.view' => 'NYNN',
        'school_sales.catalog.manage' => 'NYNN',
        'school_sales.catalog.activate' => 'NYNN',
        // 5.2 Billing and receivables
        'billing.individual.review' => 'NYYY',
        'billing.individual.process' => 'NNYN',
        'billing.bulk.create' => 'NNYN',
        'billing.bulk.preview' => 'NNYN',
        'billing.bulk.process' => 'NNYN',
        'billing.bulk.retry' => 'NNYN',
        'billing.bulk.view' => 'NYYN',
        'billing.bulk.resume' => 'NNXN',
        'ar.view' => 'NXXN',
        // 5.3 Collection and posting
        'payment.collection' => 'NNNY',
        'payment.school_sales' => 'NNNY',
        'payment.walkin_history' => 'NNNY',
        'payment.cashier_dashboard' => 'NNNY',
        'ledger.view' => 'NYYN',
        'ledger.export' => 'NEEN',
        // 5.4 Concerns and reconciliation
        'payment.concern.view' => 'NNYN',
        'payment.concern.evidence.review' => 'NNEN',
        'payment.concern.decision' => 'NNEN',
        'payment.concern.verify' => 'NNEN',
        'payment.reconciliation.view' => 'NNEN',
        'payment.reconciliation.import' => 'NNEN',
        'payment.reconciliation.process' => 'NNEN',
        'payment.reconciliation.complete' => 'NNEN',
        'payment.reconciliation.reopen' => 'NNEN',
        'payment.reconciliation.unlink' => 'NNEN',
        'payment.reconciliation.not_applicable' => 'NNEN',
        // 5.5 Reports
        'report.view' => 'NYYN',
        'report.admin_dashboard.view' => 'NYNN',
        'report.export' => 'NENN',
        // 5.6 Technical administration
        'payment.mis_overview' => 'YNNN',
        'payment.security.view' => 'YNNN',
        'payment.permissions.manage' => 'YNNN',
        'payment_users.view' => 'YNNN',
        'payment_users.create' => 'YNNN',
        'payment_users.update' => 'YNNN',
        'payment_users.activate' => 'YNNN',
        'payment_users.deactivate' => 'YNNN',
        'payment_users.unlock' => 'YNNN',
        'payment_users.password.reset' => 'YNNN',
        'payment_users.role.assign' => 'YNNN',
        'integration.paymongo.manage' => 'YNNN',
        'integration.ocr.manage' => 'YNNN',
    ];
    // Retired by R-4 (target "retire"; ✘ for every role) and their registered alias.
    $retired = ['billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve'];
    $retiredAliases = ['payment.managed_bulk_approve'];
    // SPEC-02 §5.2: payment.discount is in no bundle ("Core grant row exists"); a grant row must not enable it.
    $outsideBundles = ['payment.discount'];

    // ---------------------------------------------------------------- every §5 cell
    $cells = ['Y' => 0, 'E' => 0, 'N' => 0, 'X' => 0];
    foreach ($matrix as $permission => $row) {
        foreach ($roles as $i => $role) {
            $cell = $row[$i];
            $cells[$cell]++;
            $none = paymentPermissionDecision($role, $permission, null);
            $grant = paymentPermissionDecision($role, $permission, true);
            $revoke = paymentPermissionDecision($role, $permission, false);
            $at = "$role / $permission ($cell)";
            switch ($cell) {
                case 'Y':
                    spec02Check($none === true, 'AC-02.01', "$at must be allowed without a grant row");
                    spec02Check($grant === true, 'AC-02.01', "$at must be allowed with a granted = 1 row");
                    spec02Check($revoke === false, 'AC-02.04', "$at must be denied by a granted = 0 row");
                    break;
                case 'E':
                    spec02Check($none === false, 'AC-02.03', "$at must be denied without a granted = 1 row");
                    spec02Check($grant === true, 'AC-02.03', "$at must be allowed with a granted = 1 row");
                    spec02Check($revoke === false, 'AC-02.04', "$at must be denied by a granted = 0 row");
                    break;
                case 'N':
                    spec02Check(!$none && !$grant && !$revoke, 'AC-02.01', "$at must be denied, even with a granted = 1 row");
                    spec02Check(!paymentRoleAllowsPermission($role, $permission), 'AC-02.01', "$at must not be in the role bundle");
                    break;
                case 'X':
                    spec02Check(!$none && !$grant && !$revoke, 'AC-02.02', "$at must be denied even with a granted = 1 row");
                    spec02Check(!paymentCapabilityImplemented($permission), 'AC-02.02', "$at must be declared not implemented");
                    break;
            }
        }
    }

    // ---------------------------------------------------------------- R-4: retired permissions and alias
    foreach (array_merge($retired, $retiredAliases) as $permission) {
        foreach (array_merge($roles, ['student']) as $role) {
            foreach ([null, true, false] as $row) {
                spec02Check(!paymentPermissionDecision($role, $permission, $row), 'R-4',
                    "$role / $permission must be denied (row " . var_export($row, true) . ')');
            }
            spec02Check(!paymentRoleAllowsPermission($role, $permission), 'R-4', "$permission must be in no bundle ($role)");
        }
        spec02Check(!paymentCapabilityImplemented($permission), 'R-4', "$permission must stay declared not implemented");
    }
    spec02Check(paymentCanonicalPermission('payment.managed_bulk_approve') === 'billing.bulk.approve', 'R-4',
        'the alias payment.managed_bulk_approve stays registered (and always denies)');
    spec02Check(in_array('payment.managed_bulk_approve', paymentEquivalentPermissionKeys('billing.bulk.approve'), true), 'R-4',
        'the retired alias is still looked up with its canonical key');
    foreach ($outsideBundles as $permission) {
        foreach ($roles as $role) {
            spec02Check(!paymentPermissionDecision($role, $permission, true), 'AC-02.01', "$role / $permission must be denied even with a grant row");
        }
    }

    // ---------------------------------------------------------------- RE-1
    spec02Check(paymentPermissionDecision('accounting_admin', 'report.admin_dashboard.view', null), 'RE-1',
        'Accounting Admin opens the Admin dashboard without an explicit grant row');
    foreach (['accounting_officer', 'cashier', 'mis_admin', 'student'] as $role) {
        spec02Check(!paymentPermissionDecision($role, 'report.admin_dashboard.view', true), 'RE-1',
            "$role must be denied report.admin_dashboard.view, even with a grant row");
    }
    spec02Check(paymentPermissionDecision('accounting_officer', 'report.view', null), 'RE-1',
        'the Officer keeps report.view (so the dashboard needs its own permission)');

    // ---------------------------------------------------------------- AC-02.06 (R-1)
    $catalog = paymentPermissionCatalog();
    $everyPermission = array_values(array_unique(array_merge($catalog, array_keys($matrix), $retired, $retiredAliases, $outsideBundles)));
    foreach (['superadmin', 'sms_admin', 'admin', 'finance', 'payment_admin', 'Super Admin', 'SUPERADMIN'] as $role) {
        spec02Check(!smsCanUsePaymentSystem($role), 'AC-02.06', "$role must not be able to hold a Payment session");
        foreach ($everyPermission as $permission) {
            spec02Check(!paymentPermissionDecision($role, $permission, null) && !paymentPermissionDecision($role, $permission, true),
                'AC-02.06', "$role / $permission must be denied, even with a grant row");
        }
    }

    // ---------------------------------------------------------------- catalog = SPEC-02 §5
    $expected = array_keys($matrix);
    sort($expected, SORT_STRING);
    spec02Check($catalog === $expected, 'SPEC-02 §5',
        'the permission catalog must equal the SPEC-02 §5 list; extra: ' . implode(',', array_diff($catalog, $expected))
        . '; missing: ' . implode(',', array_diff($expected, $catalog)));
    foreach ($roles as $i => $role) {
        $bundle = paymentRolePermissionBundles()[$role];
        sort($bundle, SORT_STRING);
        $fromSpec = [];
        foreach ($matrix as $permission => $row) {
            if ($row[$i] !== 'N') $fromSpec[] = $permission;
        }
        sort($fromSpec, SORT_STRING);
        spec02Check($bundle === $fromSpec, 'SPEC-02 §5', "$role bundle must equal its SPEC-02 §5 column; extra: "
            . implode(',', array_diff($bundle, $fromSpec)) . '; missing: ' . implode(',', array_diff($fromSpec, $bundle)));
    }
} catch (Throwable $e) {
    $failures[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage();
}

if ($failures !== []) {
    foreach ($failures as $failure) echo "FAIL: $failure\n";
    echo 'FAIL: ' . count($failures) . " of $checks SPEC-02 matrix checks failed.\n";
    exit(1);
}
ksort($byAc);
foreach ($byAc as $ac => $n) echo "  $ac: $n checks\n";
printf("  cells: %d allowed, %d explicit-grant, %d not in bundle, %d not implemented\n", $cells['Y'], $cells['E'], $cells['N'], $cells['X']);
echo "PASS: $checks SPEC-02 §5 matrix checks (function level, AC-02.01..AC-02.04, AC-02.06, R-4, RE-1).\n";
exit(0);
