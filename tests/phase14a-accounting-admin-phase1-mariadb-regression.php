<?php
declare(strict_types=1);

/**
 * Phase 14A Live MariaDB 11.8.8 Regression Test — Accounting Admin Phase 1:
 * - Accurate School Sales low-stock / out-of-stock aggregation using real column `available_qty` (NOT `stock_on_hand`)
 *   and exact COUNT(*) (> 10 low-stock items must NOT be truncated at 10)
 * - Exact Selected-Term Readiness aggregation across OPEN / UPCOMING terms and Active / Draft / Missing / Archived groups
 * - End-to-end Fee Policy persistence via ServiceSettingsRepository::OWNER_FEE_POLICY + create-qr-payment.php alignment
 * - Actionable Accounting Admin dashboard deep-link URLs (`?tab=schedule&term_id=`, `?tab=inventory`)
 *
 * Runs strictly on disposable schema `p14a_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/ServiceSettingsRepository.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentFeePolicyService.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingAdminReadinessService.php';

$pass = 0;
function p14aAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$payDb = 'p14a_pay_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg($srv['port']),
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    // Clear seeded demo rows if any exist in these tables so counts are 100% deterministic
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['fee_breakdown_lines', 'fee_group_versions', 'fee_catalog_groups', 'academic_terms', 'academic_years', 'school_sales_inventory', 'school_sale_item_variants', 'school_sale_items', 'school_sale_categories', 'school_sale_item_types'] as $tbl) {
        $pdo->exec("DELETE FROM `{$tbl}`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    // 1. Seed 1 Academic Year + 2 Terms (1 OPEN, 1 UPCOMING)
    $pdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (1, '2026-2027', '2026-08-01', '2027-06-30', 1)");
    $pdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES (10, 1, '1st', '1st Semester 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', NOW(), 1, 1)");
    $pdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, created_by) VALUES (11, 1, '2nd', '2nd Semester 2026-2027', '2027-01-10', '2027-05-30', 'UPCOMING', 1)");

    // 2. Seed 4 Fee Catalog Groups (3 Active, 1 Archived)
    $pdo->exec("INSERT INTO fee_catalog_groups (fee_catalog_group_id, category_code, group_code, group_name, status, archived_at, archived_by, archive_reason, created_by) VALUES
        (101, 'ACADEMIC', 'LAB', 'Laboratory Fee', 'Active', NULL, NULL, NULL, 1),
        (102, 'NON_ACADEMIC', 'RFID', 'RFID Fee', 'Active', NULL, NULL, NULL, 1),
        (103, 'NON_ACADEMIC', 'MISC', 'Miscellaneous Fee', 'Active', NULL, NULL, NULL, 1),
        (104, 'NON_ACADEMIC', 'OLD', 'Legacy Fee Group', 'Archived', NOW(), 1, 'Retired group', 1)
    ");
    // Seed fees for breakdown lines
    $pdo->exec("INSERT INTO fees (fee_id, fee_name, default_amount, is_required, status) VALUES
        (501, 'Comp Lab', 1500.00, 1, 'Active'),
        (502, 'Chem Lab', 1200.00, 1, 'Active'),
        (503, 'RFID Card', 250.00, 1, 'Active')
    ");
    // Term 10 (OPEN): Group 101 has Active (2 lines), Group 102 has Draft (1 line), Group 103 has Missing, Group 104 Archived
    $pdo->exec("INSERT INTO fee_group_versions (fee_group_version_id, fee_catalog_group_id, academic_term_id, version_no, status, category_code_snapshot, group_name_snapshot, applies_to_all_programs, applies_to_all_year_levels, activated_at, activated_by, created_by) VALUES
        (201, 101, 10, 1, 'Active', 'ACADEMIC', 'Laboratory Fee', 1, 1, NOW(), 1, 1),
        (202, 102, 10, 1, 'Draft', 'NON_ACADEMIC', NULL, NULL, NULL, NULL, NULL, 1)
    ");
    $pdo->exec("INSERT INTO fee_breakdown_lines (fee_breakdown_line_id, fee_group_version_id, fee_id, amount, behavior, sort_order) VALUES
        (301, 201, 501, 1500.00, 'Standard', 1),
        (302, 201, 502, 1200.00, 'Standard', 2),
        (303, 202, 503, 250.00, 'One-Time', 1)
    ");

    // 3. Seed 14 School Sales Variants: 3 Out-of-Stock (available_qty = 0), 9 Low-Stock (1..5 <= threshold 5), 2 Healthy (> 5)
    $pdo->exec("INSERT INTO school_sale_categories (sale_category_id, category_code, category_name, sort_order, status) VALUES (1, 'UNI', 'Uniforms', 1, 'Active')");
    $pdo->exec("INSERT INTO school_sale_item_types (sale_item_type_id, type_code, type_name, metadata_profile, status) VALUES (1, 'APPAREL', 'Apparel', 'APPAREL', 'Active')");
    $pdo->exec("INSERT INTO school_sale_items (sale_item_id, item_code, sale_category_id, sale_item_type_id, item_name, status) VALUES (1, 'PE-01', 1, 1, 'PE Uniform', 'Active')");
    for ($i = 1; $i <= 14; $i++) {
        $pdo->exec("INSERT INTO school_sale_item_variants (sale_variant_id, sale_item_id, variant_code, variant_name, status) VALUES ({$i}, 1, 'VAR-{$i}', 'Size {$i}', 'Active')");
        $qty = $i <= 3 ? 0 : ($i <= 12 ? ($i - 3) : 25);
        $threshold = $i <= 12 ? 10 : 5;
        $pdo->exec("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold) VALUES ({$i}, {$qty}, {$threshold})");
    }

    // 4. Update Fee Policy via PaymentFeePolicyService and verify ServiceSettingsRepository parity
    $policySvc = new PaymentFeePolicyService(
        $pdo,
        new SchoolSalesCatalogMutationInfrastructure($pdo, new PaymentAuditOutboxService($pdo, null))
    );
    $policySvc->update('pass_to_student', '550e8400-e29b-41d4-a716-446655440014', ['id' => 1, 'name' => 'Admin Test', 'role' => 'accounting_admin']);

    // 5. Load readiness via AccountingAdminReadinessService (default selects OPEN term 10)
    $svc = new AccountingAdminReadinessService($pdo);
    $data = $svc->load(null, 5);

    p14aAssert($data['load_error'] === null, 'AccountingAdminReadinessService loads without SQL errors (fixed available_qty column)');
    p14aAssert((int) ($data['selected_term']['academic_term_id'] ?? 0) === 10, 'Default selected term prioritizes OPEN term #10');
    p14aAssert(
        $data['kpis']['total_terms'] === 2
        && $data['kpis']['open_terms'] === 1
        && $data['kpis']['upcoming_terms'] === 1
        && $data['kpis']['active_fee_groups'] === 3
        && $data['kpis']['archived_fee_groups'] === 1
        && $data['kpis']['missing_active_schedule'] === 2
        && $data['kpis']['draft_schedules'] === 1,
        'Term and Fee Group readiness KPIs aggregate exact counts (3 active, 1 archived, 2 missing active, 1 draft)'
    );
    p14aAssert(
        $data['kpis']['low_stock_count'] === 12
        && $data['kpis']['out_of_stock_count'] === 3
        && count($data['low_stock_items']) === 5
        && (int) $data['low_stock_items'][0]['available_qty'] === 0,
        'Low-stock count returns exact 12 (> 10, never truncated), out_of_stock_count = 3, and top-5 preview sorted by available_qty ASC'
    );
    p14aAssert(
        $data['fee_policy'] === 'pass_to_student'
        && (new ServiceSettingsRepository($pdo))->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy') === 'pass_to_student',
        'Fee policy persists and reads consistently through ServiceSettingsRepository::OWNER_FEE_POLICY'
    );

    // Select UPCOMING term 11 explicitly -> all 3 active groups missing active schedule
    $dataTerm11 = $svc->load(11, 5);
    p14aAssert(
        (int) ($dataTerm11['selected_term']['academic_term_id'] ?? 0) === 11
        && $dataTerm11['kpis']['missing_active_schedule'] === 3
        && $dataTerm11['kpis']['draft_schedules'] === 0,
        'Explicit term_id=11 selection switches readiness metrics to UPCOMING term accurately'
    );

    // 6. Static contract checks: zero stock_on_hand, actionable links on dashboard, ServiceSettingsRepository in create-qr-payment.php
    $dashSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_admin/dashboard.php');
    $svcSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/AccountingAdminReadinessService.php');
    $qrSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/paymongo/create-qr-payment.php');

    p14aAssert(
        !str_contains($dashSrc, 'stock_on_hand')
        && !str_contains($svcSrc, 'stock_on_hand')
        && str_contains($svcSrc, 'inv.available_qty'),
        'Zero references to non-existent inv.stock_on_hand remain; AccountingAdminReadinessService queries inv.available_qty'
    );
    p14aAssert(
        str_contains($dashSrc, 'AccountingAdminReadinessService')
        && str_contains($dashSrc, 'tab=inventory')
        && str_contains($dashSrc, 'term_id=')
        && str_contains($dashSrc, 'out_of_stock_count')
        && !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $dashSrc)
        && !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $svcSrc),
        'accounting_admin/dashboard.php delegates to AccountingAdminReadinessService, wires actionable ?term_id= and ?tab=inventory links, and uses zero floats'
    );
    p14aAssert(
        str_contains($qrSrc, 'ServiceSettingsRepository::OWNER_FEE_POLICY')
        && !str_contains($qrSrc, "FROM payment_gateway_settings WHERE setting_key = 'fee_policy'"),
        'create-qr-payment.php reads fee_policy through ServiceSettingsRepository::OWNER_FEE_POLICY instead of raw payment_gateway_settings SQL'
    );

    echo "\nPhase 14A Accounting Admin Phase 1 Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}
