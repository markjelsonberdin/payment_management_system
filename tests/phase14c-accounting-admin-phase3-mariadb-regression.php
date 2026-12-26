<?php
declare(strict_types=1);

/**
 * Phase 14C Live MariaDB 11.8.8 Regression Test — Accounting Admin Phase 3:
 * - Accounting Admin enabled in top-navbar bell notifications (`includes/notifications.php`)
 * - `PaymentNotificationService::notifyAccountingAdmins()` recipient targeting & idempotency
 * - Stateful anti-spam inventory alert machine (`OK` -> `LOW_STOCK` -> duplicate suppressed ->
 *   `OUT_OF_STOCK` escalation -> `OK` resolution on restock -> fresh `LOW_STOCK` cycle #2)
 * - Additive Production SQL idempotency (`stage_d_school_sales_inventory_alerts_additive.sql`)
 *
 * Runs strictly on disposable schemas `p14c_core_test` and `p14c_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryAlertService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php';

$pass = 0;
function p14cAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$coreDb = 'p14c_core_test';
$payDb = 'p14c_pay_test';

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
    foreach ([$coreDb, $payDb] as $db) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        $rootPdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');
    $additiveSql = ROOT_PATH . '/database/migrations/phase13/stage_d_school_sales_inventory_alerts_additive.sql';
    p14cAssert(is_file($additiveSql), 'Additive Production SQL stage_d_school_sales_inventory_alerts_additive.sql exists');
    $importSql($payDb, $additiveSql);

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    // Seed Core users: 2 active accounting_admin, 1 inactive accounting_admin, 1 active accounting_manager
    $corePdo->exec('DELETE FROM users');
    $hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
    $uStmt = $corePdo->prepare("INSERT INTO users (username, email, password_hash, full_name, role_key, status) VALUES (?, ?, ?, ?, ?, ?)");
    $uStmt->execute(['admin_one', 'a1@bcp.edu.ph', $hash, 'Admin One', 'accounting_admin', 'active']);
    $admin1 = (int) $corePdo->lastInsertId();
    $uStmt->execute(['admin_two', 'a2@bcp.edu.ph', $hash, 'Admin Two', 'accounting_admin', 'active']);
    $admin2 = (int) $corePdo->lastInsertId();
    $uStmt->execute(['admin_off', 'a3@bcp.edu.ph', $hash, 'Admin Inactive', 'accounting_admin', 'inactive']);
    $uStmt->execute(['mgr_one', 'm1@bcp.edu.ph', $hash, 'Manager One', 'accounting_manager', 'active']);

    // 1. includes/notifications.php enables accounting_admin
    $notifPhp = (string) file_get_contents(ROOT_PATH . '/includes/notifications.php');
    p14cAssert(str_contains($notifPhp, "'accounting_admin'"), 'includes/notifications.php enables bell notifications for accounting_admin');

    // 2. notifyAccountingAdmins targets ONLY the 2 active accounting_admin users & is idempotent
    $notifier = new PaymentNotificationService($payPdo);
    $sent = $notifier->notifyAccountingAdmins('test-admin-evt:1', 'Admin Alert', 'Test body', '/modules/payment/pages/accounting_admin/school-sales-catalog.php?tab=inventory', $corePdo);
    p14cAssert($sent === 2, 'notifyAccountingAdmins delivers to exactly 2 active accounting_admin users');
    $replay = $notifier->notifyAccountingAdmins('test-admin-evt:1', 'Admin Alert', 'Test body', '/modules/payment/pages/accounting_admin/school-sales-catalog.php?tab=inventory', $corePdo);
    p14cAssert($replay === 0, 'notifyAccountingAdmins replay with identical prefix delivers 0 duplicates');
    $payPdo->exec('DELETE FROM payment_notifications');

    // 3. Seed School Sales item & variant
    $payPdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['school_sales_inventory_alerts', 'school_sales_inventory_movements', 'school_sales_inventory', 'school_sale_item_variants', 'school_sale_items', 'school_sale_categories', 'school_sale_item_types'] as $t) {
        $payPdo->exec("DELETE FROM `{$t}`");
    }
    $payPdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $payPdo->exec("INSERT INTO school_sale_categories (sale_category_id, category_code, category_name, sort_order, status) VALUES (1, 'UNI', 'Uniforms', 1, 'Active')");
    $payPdo->exec("INSERT INTO school_sale_item_types (sale_item_type_id, type_code, type_name, metadata_profile, status) VALUES (1, 'APPAREL', 'Apparel', 'APPAREL', 'Active')");
    $payPdo->exec("INSERT INTO school_sale_items (sale_item_id, item_code, sale_category_id, sale_item_type_id, item_name, status) VALUES (1, 'PE-01', 1, 1, 'BCP PE Uniform', 'Active')");
    $payPdo->exec("INSERT INTO school_sale_item_variants (sale_variant_id, sale_item_id, variant_code, variant_name, status) VALUES (10, 1, 'PE-M', 'Medium (M)', 'Active')");

    $invSvc = new SchoolSalesInventoryService($payPdo, $corePdo);
    $alertSvc = new SchoolSalesInventoryAlertService($payPdo, $corePdo);

    // Step A: Configure initial stock 10, threshold 5 -> OK, 0 notifications
    $invSvc->configureInitialStock(10, 10, 5, $admin1, 'Initial opening stock', 'init-10');
    $cnt0 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    $st0 = $alertSvc->getAlertState(10);
    p14cAssert($cnt0 === 0 && ($st0['alert_state'] ?? '') === 'OK', 'Initial healthy stock (10 > 5) sets state OK with 0 alerts');

    // Step B: Sale #1 deducts 6 -> qty=4 (<= 5) -> OK -> LOW_STOCK (cycle 1), fires 2 notifications (1 per active admin)
    $payPdo->beginTransaction();
    $invSvc->deductForSaleInTx(10, 6, 1001, 900, '550e8400-e29b-41d4-a716-446655440001');
    $payPdo->commit();
    $cnt1 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    $st1 = $alertSvc->getAlertState(10);
    $firstNotif = $payPdo->query('SELECT title, target_url FROM payment_notifications ORDER BY notification_id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    p14cAssert(
        $cnt1 === 2
        && ($st1['alert_state'] ?? '') === 'LOW_STOCK'
        && (int) ($st1['alert_cycle_no'] ?? 0) === 1
        && str_contains((string) ($firstNotif['title'] ?? ''), 'Low Stock')
        && ($firstNotif['target_url'] ?? '') === '/modules/payment/pages/accounting_admin/school-sales-catalog.php?tab=inventory',
        'Crossing below threshold triggers exactly 1 Low Stock alert cycle targeting ?tab=inventory'
    );

    // Step C: Sale #2 deducts 2 -> qty=2 (still <= 5) -> LOW_STOCK -> LOW_STOCK: ZERO duplicate notifications!
    $payPdo->beginTransaction();
    $invSvc->deductForSaleInTx(10, 2, 1002, 900, '550e8400-e29b-41d4-a716-446655440002');
    $payPdo->commit();
    $cnt2 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    p14cAssert($cnt2 === 2, 'Subsequent sale while already LOW_STOCK suppresses duplicate notifications (zero spam)');

    // Step D: Sale #3 deducts 2 -> qty=0 -> LOW_STOCK -> OUT_OF_STOCK (same cycle 1): 1 urgent OOS escalation (total 4 rows)
    $payPdo->beginTransaction();
    $invSvc->deductForSaleInTx(10, 2, 1003, 900, '550e8400-e29b-41d4-a716-446655440003');
    $payPdo->commit();
    $cnt3 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    $st3 = $alertSvc->getAlertState(10);
    $oosNotif = $payPdo->query('SELECT title FROM payment_notifications ORDER BY notification_id DESC LIMIT 1')->fetchColumn();
    p14cAssert(
        $cnt3 === 4
        && ($st3['alert_state'] ?? '') === 'OUT_OF_STOCK'
        && (int) ($st3['alert_cycle_no'] ?? 0) === 1
        && str_contains((string) $oosNotif, 'Out of Stock'),
        'Depleting to qty=0 escalates once with Out of Stock notification'
    );

    // Step E: Stock-In +10 -> qty=10 (> 5) -> resolves to OK (resolved_at populated, 0 extra notifications)
    $invSvc->recordStockIn(10, 10, $admin1, 'Supplier delivery DR-2026-88', 'restock-10');
    $cnt4 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    $st4 = $alertSvc->getAlertState(10);
    p14cAssert(
        $cnt4 === 4
        && ($st4['alert_state'] ?? '') === 'OK'
        && !empty($st4['resolved_at']),
        'Replenishing stock above threshold resolves active alert to OK with resolved_at timestamp'
    );

    // Step F: Sale #4 deducts 7 with deferAlertSync=true (CashSaleService post-commit pattern) -> qty=3 (<= 5) -> OK -> LOW_STOCK (cycle 2!)
    $payPdo->beginTransaction();
    $invSvc->deductForSaleInTx(10, 7, 1004, 900, '550e8400-e29b-41d4-a716-446655440004', true);
    $payPdo->commit();
    $invSvc->syncAlertsAfterCommit([10]);
    $cnt5 = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    $st5 = $alertSvc->getAlertState(10);
    p14cAssert(
        $cnt5 === 6
        && ($st5['alert_state'] ?? '') === 'LOW_STOCK'
        && (int) ($st5['alert_cycle_no'] ?? 0) === 2
        && $st5['resolved_at'] === null,
        'Post-commit syncAlertsAfterCommit() starts alert cycle #2 and emits fresh notification outside the sale transaction'
    );

    // Step G: Pre-migration missing-table safety (SCHEMA_NOT_READY graceful no-op, never throws)
    $payPdo->exec('DROP TABLE school_sales_inventory_alerts');
    $freshAlertSvc = new SchoolSalesInventoryAlertService($payPdo, $corePdo);
    $missingRes = $freshAlertSvc->syncVariantAlertFromLiveStock(10);
    p14cAssert(
        ($missingRes['action'] ?? '') === 'SCHEMA_NOT_READY' && (int) ($missingRes['notifications_sent'] ?? -1) === 0,
        'Missing school_sales_inventory_alerts table degrades safely to SCHEMA_NOT_READY (non-fatal during pre-migration window)'
    );

    // Step H: Microservice isolation & D-4 least-privilege guardrails (Phase 5 review fixes C-1, I-1, I-2)
    $invSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php');
    $alertSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryAlertService.php');
    $ssDocker = (string) file_get_contents(ROOT_PATH . '/services/school-sales/Dockerfile');
    $d4Sql = (string) file_get_contents(ROOT_PATH . '/database/migrations/d4-ten-service-db-users.sql');
    p14cAssert(
        !str_contains($invSrc, "\nrequire_once __DIR__ . '/SchoolSalesInventoryAlertService.php';")
        && str_contains($invSrc, 'is_file($path)')
        && str_contains($ssDocker, 'SchoolSalesInventoryAlertService.php')
        && str_contains($ssDocker, 'PaymentNotificationService.php'),
        'SchoolSalesInventoryService lazy-loads alert service safely for svc-reporting while svc-school-sales Dockerfile bundles alert files'
    );
    p14cAssert(
        str_contains($alertSrc, 'ON DUPLICATE KEY UPDATE')
        && str_contains($d4Sql, "GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_cashier'@'%'")
        && str_contains($d4Sql, "GRANT SELECT ON `payment_db`.`fee_policy_config` TO 'svc_gateway'@'%'"),
        'Alert upsert uses atomic ON DUPLICATE KEY UPDATE and D-4 grants cover svc_cashier notifications + svc_gateway fee_policy_config'
    );

    echo "\nPhase 14C Accounting Admin Phase 3 Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
}
