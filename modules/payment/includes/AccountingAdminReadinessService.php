<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceSettingsRepository.php';

/**
 * Read-only Term Readiness, Fee Catalogue, and School Sales Low-Stock aggregator
 * for the Accounting Admin Dashboard.
 *
 * Uses exact integer counts and verified `school_sales_inventory.available_qty`
 * (zero floating-point arithmetic, zero mutations).
 */
final class AccountingAdminReadinessService
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,mixed> */
    public function load(?int $requestedTermId = null, int $lowStockPreviewLimit = 5): array
    {
        $previewLimit = max(1, min(20, $lowStockPreviewLimit));
        $terms = [];
        $selectedTerm = null;
        $readinessRows = [];
        $activeProgramCodes = [];
        $missingBreakdownNames = [];
        $lowStockItems = [];
        $feePolicy = 'absorb_by_school';
        $loadError = null;

        $kpis = [
            'total_terms' => 0,
            'open_terms' => 0,
            'upcoming_terms' => 0,
            'closed_terms' => 0,
            'active_fee_groups' => 0,
            'archived_fee_groups' => 0,
            'missing_active_schedule' => 0,
            'draft_schedules' => 0,
            'low_stock_count' => 0,
            'out_of_stock_count' => 0,
        ];

        try {
            $repo = new ServiceSettingsRepository($this->pdo);
            $feePolicy = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school') ?? 'absorb_by_school';

            if ($this->tableExists('academic_terms') && $this->tableExists('academic_years')) {
                $terms = $this->pdo->query(
                    "SELECT t.academic_term_id, t.semester_type, t.term_name, t.status, y.ay_code
                     FROM academic_terms t
                     INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                     WHERE t.status <> 'ARCHIVED'
                     ORDER BY FIELD(t.status, 'OPEN', 'UPCOMING', 'CLOSED'), y.ay_code DESC, FIELD(t.semester_type, '1st', '2nd', 'Summer')"
                )->fetchAll(PDO::FETCH_ASSOC);

                foreach ($terms as $t) {
                    $kpis['total_terms']++;
                    $st = strtoupper((string) ($t['status'] ?? ''));
                    if ($st === 'OPEN') {
                        $kpis['open_terms']++;
                    } elseif ($st === 'UPCOMING') {
                        $kpis['upcoming_terms']++;
                    } elseif ($st === 'CLOSED') {
                        $kpis['closed_terms']++;
                    }
                }

                if ($requestedTermId !== null && $requestedTermId > 0) {
                    foreach ($terms as $t) {
                        if ((int) $t['academic_term_id'] === $requestedTermId) {
                            $selectedTerm = $t;
                            break;
                        }
                    }
                }
                if ($selectedTerm === null && !empty($terms)) {
                    $selectedTerm = $terms[0];
                }
            }

            if ($this->tableExists('fee_catalog_groups')) {
                $groups = $this->pdo->query(
                    "SELECT fee_catalog_group_id, category_code, group_code, group_name, status
                     FROM fee_catalog_groups
                     ORDER BY FIELD(status, 'Active', 'Archived'), group_name ASC"
                )->fetchAll(PDO::FETCH_ASSOC);

                $versionsByGroup = [];
                $hasVersions = $this->tableExists('fee_group_versions');
                $hasLines = $this->tableExists('fee_breakdown_lines');

                if ($selectedTerm !== null && $hasVersions) {
                    $termId = (int) $selectedTerm['academic_term_id'];
                    $vSql = $hasLines
                        ? "SELECT v.fee_catalog_group_id, v.fee_group_version_id, v.status, COUNT(l.fee_breakdown_line_id) AS line_count
                           FROM fee_group_versions v
                           LEFT JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id
                           WHERE v.academic_term_id = ? AND v.status IN ('Active', 'Draft')
                           GROUP BY v.fee_group_version_id, v.fee_catalog_group_id, v.status"
                        : "SELECT v.fee_catalog_group_id, v.fee_group_version_id, v.status, 0 AS line_count
                           FROM fee_group_versions v
                           WHERE v.academic_term_id = ? AND v.status IN ('Active', 'Draft')";
                    $vStmt = $this->pdo->prepare($vSql);
                    $vStmt->execute([$termId]);
                    foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $vRow) {
                        $gid = (int) $vRow['fee_catalog_group_id'];
                        $vStatus = (string) $vRow['status'];
                        if ($vStatus === 'Draft') {
                            $kpis['draft_schedules']++;
                        }
                        if (!isset($versionsByGroup[$gid])) {
                            $versionsByGroup[$gid] = ['active' => null, 'draft' => null];
                        }
                        if ($vStatus === 'Active') {
                            $versionsByGroup[$gid]['active'] = (int) $vRow['line_count'];
                        } elseif ($vStatus === 'Draft') {
                            $versionsByGroup[$gid]['draft'] = (int) $vRow['line_count'];
                        }
                    }
                }

                foreach ($groups as $g) {
                    $gid = (int) $g['fee_catalog_group_id'];
                    $catStatus = (string) $g['status'];
                    $isActiveCat = ($catStatus === 'Active');

                    if ($isActiveCat) {
                        $kpis['active_fee_groups']++;
                    } else {
                        $kpis['archived_fee_groups']++;
                    }

                    $vInfo = $versionsByGroup[$gid] ?? ['active' => null, 'draft' => null];
                    if ($vInfo['active'] !== null) {
                        $scheduleStatus = 'Active';
                        $breakdowns = (int) $vInfo['active'];
                    } elseif ($vInfo['draft'] !== null) {
                        $scheduleStatus = 'Draft';
                        $breakdowns = (int) $vInfo['draft'];
                        if ($isActiveCat && $selectedTerm !== null) {
                            $kpis['missing_active_schedule']++;
                        }
                    } else {
                        $scheduleStatus = 'Missing';
                        $breakdowns = 0;
                        if ($isActiveCat && $selectedTerm !== null) {
                            $kpis['missing_active_schedule']++;
                        }
                    }

                    if ($isActiveCat && $selectedTerm !== null && ($scheduleStatus !== 'Active' || $breakdowns === 0)) {
                        $missingBreakdownNames[] = (string) $g['group_name'];
                    }

                    $readinessRows[] = [
                        'group_id' => $gid,
                        'group_name' => (string) $g['group_name'],
                        'category_code' => (string) $g['category_code'],
                        'catalogue_status' => $catStatus,
                        'schedule_status' => $scheduleStatus,
                        'active_breakdowns' => $breakdowns,
                    ];
                }
            }

            if ($this->tableExists('fee_program_codes')) {
                $activeProgramCodes = $this->pdo->query(
                    "SELECT program_code FROM fee_program_codes WHERE status = 'Active' ORDER BY program_code ASC LIMIT 24"
                )->fetchAll(PDO::FETCH_COLUMN);
            }

            if (
                $this->tableExists('school_sales_inventory')
                && $this->tableExists('school_sale_item_variants')
                && $this->tableExists('school_sale_items')
            ) {
                $countRow = $this->pdo->query(
                    "SELECT
                        COUNT(*) AS low_stock_count,
                        COALESCE(SUM(CASE WHEN inv.available_qty = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count
                     FROM school_sales_inventory inv
                     INNER JOIN school_sale_item_variants v ON v.sale_variant_id = inv.sale_variant_id
                     INNER JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
                     WHERE v.status = 'Active' AND i.status = 'Active'
                       AND inv.available_qty <= inv.low_stock_threshold"
                )->fetch(PDO::FETCH_ASSOC);

                $kpis['low_stock_count'] = (int) ($countRow['low_stock_count'] ?? 0);
                $kpis['out_of_stock_count'] = (int) ($countRow['out_of_stock_count'] ?? 0);

                $lowStockItems = $this->pdo->query(
                    "SELECT i.sale_item_id, v.sale_variant_id, i.item_name, v.variant_name, inv.available_qty, inv.low_stock_threshold
                     FROM school_sales_inventory inv
                     INNER JOIN school_sale_item_variants v ON v.sale_variant_id = inv.sale_variant_id
                     INNER JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
                     WHERE v.status = 'Active' AND i.status = 'Active'
                       AND inv.available_qty <= inv.low_stock_threshold
                     ORDER BY inv.available_qty ASC, i.item_name ASC, v.variant_name ASC
                     LIMIT {$previewLimit}"
                )->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            error_log('Accounting Admin Term Readiness service error: ' . $e->getMessage());
            $loadError = 'Unable to load some term readiness metrics right now. Please refresh or open Fee Setup directly.';
        }

        return [
            'terms' => $terms,
            'selected_term' => $selectedTerm,
            'kpis' => $kpis,
            'readiness_rows' => $readinessRows,
            'active_program_codes' => $activeProgramCodes,
            'missing_breakdown_groups' => $missingBreakdownNames,
            'low_stock_items' => $lowStockItems,
            'fee_policy' => $feePolicy,
            'load_error' => $loadError,
        ];
    }

    private function tableExists(string $table): bool
    {
        try {
            $st = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $st->execute([$table]);
            return (bool) $st->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
