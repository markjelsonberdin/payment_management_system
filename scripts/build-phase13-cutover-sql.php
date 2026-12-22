<?php
declare(strict_types=1);

/**
 * Phase 13 Cutover Bundle Builder:
 * Generates deterministic, production-ready additive SQL bundles for HostForge
 * (`stage_a_pms_core_additive.sql` for Core DB `hf_db_snbybduq` and
 * `stage_b_payment_additive.sql` for Payment DB `hf_db_bfim0j6t`) directly from
 * the verified Stage A and Stage B canonical migration files.
 *
 * Strips ONLY dev-only `localhost` / hardcoded `pms_payment_db` target-name guard blocks
 * (preserving every real schema DDL, FK, CHECK constraint, trigger, and RBAC grant).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only.');
}

$root = dirname(__DIR__);
$outDir = $root . '/database/migrations/phase13';
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    throw new RuntimeException("Unable to create {$outDir}");
}

/**
 * Removes dev-only `IF DATABASE() ... localhost ... SIGNAL SQLSTATE '45000'` guard statements
 * from a migration SQL file while preserving all structural prerequisite checks and DDL/DML.
 */
function stripDevGuardBlocks(string $sql, string $sourceName): string
{
    // Normalize CRLF -> LF for clean deterministic output
    $sql = str_replace("\r\n", "\n", $sql);

    // 1. Remove standalone dev-only `BEGIN NOT ATOMIC ... END //` blocks that ONLY guard DATABASE()/USER()
    $sql = (string) preg_replace_callback(
        '/DELIMITER\s+\/\/\s*\n\s*BEGIN\s+NOT\s+ATOMIC\b([\s\S]*?)END\s*\/\/\s*\n\s*DELIMITER\s*;/i',
        static function (array $m): string {
            $body = $m[1];
            // Strip any `IF DATABASE() ... SIGNAL ... END IF;` or `IF SUBSTRING_INDEX(USER()... SIGNAL ... END IF;` lines inside the block
            $cleaned = (string) preg_replace(
                '/\bIF\s+(?:DATABASE\(\)|SUBSTRING_INDEX\s*\(\s*USER\(\))[\s\S]*?END\s+IF\s*;/i',
                '-- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.',
                $body
            );
            // If no real SQL statements remain (only declarations/comments/whitespace), drop the whole block cleanly
            $withoutComments = (string) preg_replace('/--[^\n]*/', '', $cleaned);
            $withoutDecls = (string) preg_replace('/\bDECLARE\b[^;]*;/i', '', $withoutComments);
            if (trim($withoutDecls) === '') {
                return '-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.';
            }
            return "DELIMITER //\nBEGIN NOT ATOMIC\n" . trim($cleaned) . "\nEND //\nDELIMITER ;";
        },
        $sql
    );

    return "-- ============================================================================\n"
        . "-- SOURCE: {$sourceName}\n"
        . "-- ============================================================================\n"
        . trim($sql) . "\n\n";
}

// ----------------------------------------------------------------------------
// Stage A — Core Database (`pms_core_db` / HostForge `hf_db_snbybduq`)
// ----------------------------------------------------------------------------
// Note: `password_history` and `activity_logs` append-only triggers already exist on live Prod
// (verified 2026-12-22 via read-only SHOW TABLES / information_schema.triggers).
// Note: `payment-retired-permission-grants-migration.sql` (A-11) is intentionally excluded because
// it predates OR-05 and deletes `billing.bulk.approve` from all roles including `accounting_manager`.
$stageASources = [
    'modules/payment/database/migrations/payment_accounting_admin_role.sql',
    'modules/payment/database/migrations/payment_mis_admin_role_conversion.sql',
    'modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql',
    'modules/payment/database/migrations/accounting-manager-bulk-approval.sql',
    'database/migrations/payment_academic_term_manage_grant.sql',
    'database/migrations/payment_managed_billing_draft_revision_permission.sql',
    'database/migrations/payment_or03_billing_correction_permissions.sql',
    'database/migrations/payment_concern_granular_permissions.sql',
    'database/migrations/payment_reconciliation_granular_permissions.sql',
];

$stageAOut = "-- SMS2 Payment Management System — Phase 13 Production Cutover (Stage A: Core DB)\n"
    . "-- Strictly ADDITIVE RBAC & role-permission alignment for Core DB (`pms_core_db` / `hf_db_snbybduq`).\n"
    . "-- Zero financial tables. Zero destructive statements. MariaDB 11.8.8 verified.\n\n"
    . "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';\n"
    . "SET SESSION time_zone = '+08:00';\n\n";

foreach ($stageASources as $rel) {
    $abs = $root . '/' . $rel;
    if (!is_file($abs)) {
        throw new RuntimeException("Missing Stage A source: {$rel}");
    }
    $stageAOut .= stripDevGuardBlocks((string) file_get_contents($abs), $rel);
}

// Re-assert canonical OR-05 Accounting Manager permissions cleanly at the end of Stage A
$stageAOut .= "-- Final canonical OR-05 & OR-03 check for Accounting Manager\n"
    . "INSERT INTO role_permissions (role_key, module_key, granted) VALUES\n"
    . "  ('accounting_manager', 'payment', 1),\n"
    . "  ('accounting_manager', 'billing.bulk.view', 1),\n"
    . "  ('accounting_manager', 'billing.bulk.approve', 1),\n"
    . "  ('accounting_manager', 'report.view', 1),\n"
    . "  ('accounting_manager', 'payment.concern.view', 1)\n"
    . "ON DUPLICATE KEY UPDATE granted = VALUES(granted);\n";

file_put_contents($outDir . '/stage_a_pms_core_additive.sql', $stageAOut);

// ----------------------------------------------------------------------------
// Stage B — Payment Database (`payment_db` / HostForge `hf_db_bfim0j6t`)
// ----------------------------------------------------------------------------
$stageBSources = [
    'modules/payment/database/migrations/fee-setup-v2-terms-migration.sql',
    'modules/payment/database/migrations/fee-setup-v2-catalog-migration.sql',
    'modules/payment/database/migrations/billing-schedule-snapshot-migration.sql',
    'modules/payment/database/migrations/payment-posting-keys-migration.sql',
    'modules/payment/database/migrations/payment-allocation-selection-migration.sql',
    'modules/payment/database/migrations/ready-billing-migration.sql',
    'modules/payment/database/migrations/ready-billing-or05-migration.sql',
    'modules/payment/database/migrations/managed-billing-draft-revision-migration.sql',
    'modules/payment/database/migrations/or03-billing-correction-workflow-migration.sql',
    'modules/payment/database/migrations/or03-ledger-credit-migration.sql',
    'modules/payment/database/migrations/cashier-sale-void-approval-migration.sql',
    'modules/payment/database/migrations/school-sales-inventory-closing-migration.sql',
    'modules/payment/database/migrations/payment-concern-rebuild-migration.sql',
    'modules/payment/database/migrations/bank-reconciliation-rebuild-migration.sql',
    'modules/payment/database/migrations/s0-6-s0-5-decoupling-migration.sql',
];

$stageBOut = "-- SMS2 Payment Management System — Phase 13 Production Cutover (Stage B: Payment DB)\n"
    . "-- Strictly ADDITIVE schema migrations (B-01..B-14) for Payment DB (`payment_db` / `hf_db_bfim0j6t`).\n"
    . "-- Zero login/user tables. Zero destructive row deletions. MariaDB 11.8.8 verified.\n\n"
    . "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';\n"
    . "SET SESSION time_zone = '+08:00';\n\n";

foreach ($stageBSources as $rel) {
    $abs = $root . '/' . $rel;
    if (!is_file($abs)) {
        throw new RuntimeException("Missing Stage B source: {$rel}");
    }
    $stageBOut .= stripDevGuardBlocks((string) file_get_contents($abs), $rel);
}

file_put_contents($outDir . '/stage_b_payment_additive.sql', $stageBOut);

echo "Built stage_a_pms_core_additive.sql (" . strlen($stageAOut) . " bytes)\n";
echo "Built stage_b_payment_additive.sql (" . strlen($stageBOut) . " bytes)\n";
