<?php
declare(strict_types=1);

/**
 * Server-side navigation and deep-link validator for the Accounting Admin portal.
 *
 * Prevents unauthorized tab activation or crafted/invalid `term_id` injection via
 * URL query parameters by enforcing strict allowlists, server-side capability checks,
 * and database existence validation.
 */
final class AccountingAdminNavigationValidator
{
    public const FEE_SETUP_TABS = ['terms', 'catalogue', 'schedule'];
    public const SCHOOL_SALES_TABS = ['categories', 'items', 'inventory'];

    /**
     * Validate `?tab=` and `?term_id=` for `modules/payment/pages/accounting/fee-setup.php`.
     *
     * Process-first default: Step 1 (`terms`) when the user has `academic_term.manage`,
     * falling back safely to `schedule` for read-only users without term-management rights.
     *
     * @param array<string,mixed> $query
     * @return array{initial_tab:string,initial_term_id:?int,tab_fallback_reason:?string}
     */
    public static function resolveFeeSetupContext(?PDO $pdo, array $query, bool $canManageTerms): array
    {
        $rawTab = isset($query['tab']) && is_string($query['tab']) ? strtolower(trim($query['tab'])) : '';
        $initialTab = $canManageTerms ? 'terms' : 'schedule';
        $fallbackReason = null;

        if ($rawTab !== '') {
            if (!in_array($rawTab, self::FEE_SETUP_TABS, true)) {
                $fallbackReason = 'INVALID_TAB';
            } elseif ($rawTab === 'terms' && !$canManageTerms) {
                $fallbackReason = 'UNAUTHORIZED_TAB';
            } else {
                $initialTab = $rawTab;
            }
        }

        $initialTermId = null;
        if (isset($query['term_id'])) {
            $rawTerm = is_string($query['term_id']) ? trim($query['term_id']) : $query['term_id'];
            $validated = filter_var($rawTerm, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validated !== false && $pdo instanceof PDO) {
                try {
                    $st = $pdo->prepare('SELECT academic_term_id FROM academic_terms WHERE academic_term_id = ? LIMIT 1');
                    $st->execute([(int) $validated]);
                    $found = $st->fetchColumn();
                    if ($found !== false) {
                        $initialTermId = (int) $found;
                    }
                } catch (Throwable) {
                    $initialTermId = null;
                }
            }
        }

        return [
            'initial_tab' => $initialTab,
            'initial_term_id' => $initialTermId,
            'tab_fallback_reason' => $fallbackReason,
        ];
    }

    /**
     * Validate `?tab=` for `modules/payment/pages/accounting_admin/school-sales-catalog.php`.
     * Process-first default: Step 1 (`categories`).
     *
     * @param array<string,mixed> $query
     */
    public static function resolveSchoolSalesTab(array $query): string
    {
        $rawTab = isset($query['tab']) && is_string($query['tab']) ? strtolower(trim($query['tab'])) : '';
        return in_array($rawTab, self::SCHOOL_SALES_TABS, true) ? $rawTab : 'categories';
    }
}
