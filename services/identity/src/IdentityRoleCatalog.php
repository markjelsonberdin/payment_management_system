<?php
declare(strict_types=1);

/**
 * Phase 2 (ADR-001 Service #1): Canonical 6-Role SMS2 Identity & RBAC Policy Catalog.
 *
 * Pure, side-effect-free policy definition mirroring `includes/authentication.php`
 * byte-for-byte with zero legacy superadmin/sms_admin bypasses and strict fail-closed
 * enforcement on retired capabilities.
 */
final class IdentityRoleCatalog
{
    /** @var list<string> Exact 6 canonical SMS2 roles */
    public const CANONICAL_ROLES = [
        'mis_admin',
        'accounting_admin',
        'accounting_manager',
        'accounting_officer',
        'cashier',
        'student',
    ];

    /** @var list<string> Capabilities permanently retired or unimplemented (fail-closed even if DB row has granted=1) */
    private const BLOCKED_CAPABILITIES = [
        'ar.view',
        'billing.bulk.resume',
        'ar.manage',
        'payment.verify',
        'payment.reconciliation.exception.approve',
    ];

    public static function normalizeRole(string $role): string
    {
        return strtolower(trim($role));
    }

    public static function isCanonicalRole(string $role): bool
    {
        return in_array(self::normalizeRole($role), self::CANONICAL_ROLES, true);
    }

    /** @return array<string,string> Legacy alias => canonical permission key */
    public static function permissionAliases(): array
    {
        return [
            'payment.billing' => 'billing.individual.process',
            'payment.fee_setup' => 'fee.manage',
            'payment.ledger' => 'ledger.view',
            'payment.concern.review' => 'payment.concern.view',
            'payment.concern_review' => 'payment.concern.view',
            'payment.managed_bulk_operate' => 'billing.bulk.process',
            'payment.managed_bulk_detail' => 'billing.bulk.view',
            'payment.managed_bulk_approve' => 'billing.bulk.approve',
            'payment.analytics' => 'report.view',
            'payment.collection_analytics_view' => 'report.view',
            'payment.online_payment_config' => 'integration.paymongo.manage',
            'payment.accounting_users_view' => 'payment_users.view',
            'payment.accounting_users_manage' => 'payment_users.update',
            'payment_users.reset_password' => 'payment_users.password.reset',
        ];
    }

    public static function canonicalPermission(string $permission): string
    {
        $clean = trim($permission);
        return self::permissionAliases()[$clean] ?? $clean;
    }

    /** @return list<string> Canonical key followed by every registered legacy alias */
    public static function equivalentPermissionKeys(string $permission): array
    {
        $canonical = self::canonicalPermission($permission);
        $keys = [$canonical];
        foreach (self::permissionAliases() as $alias => $target) {
            if ($target === $canonical) {
                $keys[] = $alias;
            }
        }
        return array_values(array_unique($keys));
    }

    public static function isImplemented(string $permission): bool
    {
        return !in_array(self::canonicalPermission($permission), self::BLOCKED_CAPABILITIES, true);
    }

    /** @return array<string,list<string>> Authoritative role permission ceilings */
    public static function roleBundles(): array
    {
        return [
            'accounting_officer' => ['billing.individual.process','billing.bulk.create','billing.bulk.revise','billing.correction.request','billing.bulk.preview','billing.bulk.process','billing.bulk.retry','billing.bulk.resume','billing.bulk.view','billing.individual.review','ar.view','ledger.view','ledger.export','payment.concern.view','payment.concern.evidence.review','payment.concern.decision','payment.concern.verify','payment_concern.view','payment_concern.review','payment_concern.verify','payment_concern.request_information','payment_concern.resolve','payment_concern.reject','payment_concern.reassign','payment_concern.escalate','payment_concern.financial_correction','payment_concern.bank_link','payment.reconciliation.view','payment.reconciliation.process','payment.reconciliation.import','payment.reconciliation.complete','payment.reconciliation.reopen','payment.reconciliation.unlink','payment.reconciliation.not_applicable','report.view'],
            'accounting_manager' => ['billing.bulk.view','billing.bulk.approve','billing.correction.view','billing.correction.approve','payment.concern.view','payment_concern.view','cashier.void.approve','report.view','report.export','ledger.view','ledger.export','ar.view'],
            'accounting_admin' => ['fee.view','fee.manage','fee.activate','academic_term.manage','billing.individual.review','billing.bulk.view','ledger.view','ledger.export','ar.view','report.view','report.admin_dashboard.view','report.export','school_sales.catalog.view','school_sales.catalog.manage','school_sales.catalog.activate','payment_concern.availability.override'],
            'cashier' => ['payment.collection','payment.walkin_history','payment.school_sales','payment.cashier_dashboard','billing.individual.review','cashier.void.request','cashier.void.execute'],
            'mis_admin' => ['payment.mis_overview','payment.permissions.manage','payment.security.view','payment_users.view','payment_users.create','payment_users.update','payment_users.role.assign','payment_users.activate','payment_users.deactivate','payment_users.unlock','payment_users.password.reset','integration.paymongo.manage','integration.ocr.manage'],
        ];
    }

    public static function roleAllows(string $role, string $permission): bool
    {
        $normRole = self::normalizeRole($role);
        $canonical = self::canonicalPermission($permission);
        $bundles = self::roleBundles();
        return in_array($canonical, $bundles[$normRole] ?? [], true);
    }
}
