<?php
declare(strict_types=1);
/**
 * Phase 3A (SS-BR-01..SS-BR-12): Native MariaDB 11.8.8 regression verifying the rebuilt School Sales domain:
 * - Additive migration preflight -> forward -> validation -> empty rollback -> re-apply
 * - Append-only triggers on inventory movements, physical return inspections, and daily closing events
 * - Flexible non-hardcoded Category CRUD (SS-BR-01)
 * - Inventory initial stock, stock-in, manual adjustment, low-stock alerts, damage report (SS-BR-06)
 * - Cash-Only hard enforcement (PayMongo/online/partial blocked), exact centavos, atomic stock deduction (SS-BR-04,06,07,08,09)
 * - Physical return inspection: DAMAGED_NON_RESELLABLE (no restock) vs RESELLABLE (RETURN_RESTOCK) (SS-BR-10)
 * - Daily Cash Closing & Reconciliation (Expected = Opening + Sales - Refunds, Variance = Actual - Expected),
 *   independent Accounting Officer verification/escalation, and Accounting Manager resolution (SS-BR-11)
 * - Separated School Sales & Reconciliation reporting (SS-BR-12)
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
if (getenv('ACADEMIC_TERM_TEST_USER') === false) { echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n"; exit(77); }

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCategoryManagementService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesDailyClosingService.php';

putenv('APP_ENV=test');
$checks = 0;
function ss3aCheck(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException("Phase 3A FAILED: {$message}");
}
function ss3aSql(string $script, string $db): array {
    $client = (string)getenv('ACADEMIC_TERM_TEST_MYSQL');
    if ($client === '') throw new RuntimeException('Native mysql client required');
    $s = academicTestServer();
    $env = getenv();
    $env['MYSQL_PWD'] = $s['pass'];
    $p = proc_open([$client, '--no-defaults', '--host=' . $s['host'], '--port=' . $s['port'], '--user=' . $s['user'], '--batch', $db],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($p)) throw new RuntimeException('Cannot launch mysql client');
    @fwrite($pipes[0], (string)file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/school-sales-inventory-closing-' . $script . '.sql'));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
}
function ss3aRefuses(callable $fn, ?string $code = null): bool {
    try { $fn(); return false; }
    catch (SchoolSalesCategoryException | SchoolSalesInventoryException | SchoolSalesClosingException $e) {
        return $code === null || $e->errorCode === $code;
    }
    catch (InvalidArgumentException | RuntimeException | PDOException) {
        return $code === null;
    }
}

$db = 'school_sales_rebuild_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $db);

try {
    // 1. Additive migration preflight -> forward -> validation -> empty rollback -> re-apply!
    foreach (['preflight', 'migration', 'validation', 'rollback', 'preflight', 'migration', 'validation'] as $step) {
        $res = ss3aSql($step, $db);
        ss3aCheck($res['code'] === 0, "School Sales Phase 3A {$step} passes: " . $res['err']);
    }

    $admin = 990800;
    $officer = 990801;
    $manager = 990802;
    $cashier = 990805;

    // 2. SS-BR-01: Flexible non-hardcoded Category CRUD
    $catSvc = new SchoolSalesCategoryManagementService($pdo);
    $createdCat = $catSvc->createCategory('LAB_SAFETY', 'Laboratory Safety Gear', 50, $admin);
    $catId = (int)$createdCat['sale_category_id'];
    ss3aCheck($createdCat['category_code'] === 'LAB_SAFETY' && $createdCat['status'] === 'Active', 'Custom non-hardcoded category created');
    ss3aCheck(ss3aRefuses(fn() => $catSvc->createCategory('LAB_SAFETY', 'Duplicate', 51, $admin), 'CATEGORY_DUPLICATE'), 'Duplicate category code refused');
    $renamedCat = $catSvc->renameCategory($catId, 'Lab Safety Equipment', 45, $admin);
    ss3aCheck($renamedCat['category_name'] === 'Lab Safety Equipment' && (int)$renamedCat['sort_order'] === 45, 'Category renamed and reordered');

    // Seed item type, active item, variant (with flexible JSON attributes), active effective price (125.50), and student
    $pdo->exec("INSERT IGNORE INTO school_sale_item_types(type_code,type_name,metadata_profile,status,sort_order) VALUES('OTHER_MERCHANDISE','Other Merchandise','STANDARD_PRODUCT','Active',60)");
    $typeId = (int)$pdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code='OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO school_sale_items(sale_category_id,sale_item_type_id,item_code,item_name,applicability_mode,status,created_by) VALUES(?,?,'GOGGLE-PRO','Safety Goggles Pro','ALL','Active',?)")
        ->execute([$catId, $typeId, $admin]);
    $itemId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_item_variants(sale_item_id,variant_code,variant_name,sku,size_label,variant_metadata,status,created_by) VALUES(?,'CLEAR-STD','Clear Anti-Fog','SKU-GOG-01','Standard','{\"color\":\"Clear\",\"uv_protection\":true}','Active',?)")
        ->execute([$itemId, $admin]);
    $variantId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_variant_prices(sale_variant_id,amount,currency,effective_from,effective_to,status,created_by) VALUES(?,'125.50','PHP','2020-01-01 00:00:00',NULL,'Active',?)")
        ->execute([$variantId, $admin]);
    $pdo->exec("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(993101,'SS3A-001','School Sales Student','BSIT','1','Enrolled')");
    $studentId = (int)$pdo->lastInsertId();

    // 3. SS-BR-06: Inventory initial stock, stock-in, manual adjustment, negative guard, idempotency
    $invSvc = new SchoolSalesInventoryService($pdo);
    $init = $invSvc->configureInitialStock($variantId, 10, 3, $admin, 'Initial opening inventory count', 'init:goggle:1');
    ss3aCheck($init['inventory']['available_qty'] === 10 && $init['replayed'] === false, 'Initial stock configured at 10 (threshold 3)');
    $initReplay = $invSvc->configureInitialStock($variantId, 10, 3, $admin, 'Initial opening inventory count', 'init:goggle:1');
    ss3aCheck($initReplay['replayed'] === true && $initReplay['inventory']['available_qty'] === 10, 'Initial stock idempotent replay');

    $stockIn = $invSvc->recordStockIn($variantId, 5, $admin, 'Restock delivery batch #2', 'in:goggle:2');
    ss3aCheck($stockIn['inventory']['available_qty'] === 15, 'Stock-in adds +5 -> 15');
    $adj = $invSvc->recordManualAdjustment($variantId, -2, $admin, 'Audit count reconciliation', 'adj:goggle:3');
    ss3aCheck($adj['inventory']['available_qty'] === 13, 'Manual adjustment -2 -> 13');
    ss3aCheck(ss3aRefuses(fn() => $invSvc->recordManualAdjustment($variantId, -50, $admin, 'Negative test', 'adj:neg'), 'INSUFFICIENT_STOCK'), 'Negative stock adjustment blocked');

    // 4. SS-BR-04, SS-BR-06, SS-BR-07, SS-BR-08, SS-BR-09: Cash-Only Checkout + Exact Centavos + Atomic Stock Deduction
    $saleSvc = new CashSaleService($pdo);
    ss3aCheck(ss3aRefuses(fn() => $saleSvc->create($studentId, $cashier, [['sale_variant_id' => $variantId, 'quantity' => 1]], '125.50', '', 'key-paymongo-000001', 'PayMongo')), 'PayMongo/QRPh hard-blocked on School Sales');
    ss3aCheck(ss3aRefuses(fn() => $saleSvc->create($studentId, $cashier, [['sale_variant_id' => $variantId, 'quantity' => 1]], '100.00', '', 'key-partial-0000001', 'Cash')), 'Partial cash payment blocked');
    ss3aCheck(ss3aRefuses(fn() => $saleSvc->create($studentId, $cashier, [['sale_variant_id' => $variantId, 'quantity' => 20]], '5000.00', '', 'key-overstock-00001', 'Cash'), 'INSUFFICIENT_STOCK'), 'Checkout exceeding available stock blocked before OR consumption');
    ss3aCheck($invSvc->variantStock($variantId)['available_qty'] === 13, 'Blocked checkout left stock untouched at 13');

    // Valid Cash-Only sale: 11 x 125.50 = 1380.50; Cash received 1500.00 -> Change 119.50; Stock 13 -> 2 (Low Stock!)
    $sale = $saleSvc->create($studentId, $cashier, [['sale_variant_id' => $variantId, 'quantity' => 11]], '1500.00', 'Lab gear purchase', 'key-sale-valid-0001', 'Cash');
    ss3aCheck($sale['total'] === '1380.50' && $sale['change'] === '119.50' && $sale['payment_method'] === 'Cash' && $sale['duplicate'] === false, 'Exact-centavo Cash checkout completed (1380.50, change 119.50)');
    ss3aCheck($invSvc->variantStock($variantId)['available_qty'] === 2 && $invSvc->variantStock($variantId)['is_low_stock'] === true, 'Stock atomically deducted 13 -> 2 and flagged low-stock');
    ss3aCheck(count($invSvc->stockOverview(true)) === 1, 'Low-stock alerts list reports the variant');

    // Idempotent replay: zero second deduction!
    $saleReplay = $saleSvc->create($studentId, $cashier, [['sale_variant_id' => $variantId, 'quantity' => 11]], '1500.00', 'Lab gear purchase', 'key-sale-valid-0001', 'Cash');
    ss3aCheck($saleReplay['duplicate'] === true && $invSvc->variantStock($variantId)['available_qty'] === 2, 'Sale replay is idempotent with zero double stock deduction');

    // 5. SS-BR-10: Physical Return Inspection before optional resellable restock + approved cash refund record
    $cashSaleId = (int)$sale['cash_sale_id'];
    $origTxId = (int)$pdo->query("SELECT cashier_transaction_id FROM cash_sales WHERE cash_sale_id={$cashSaleId}")->fetchColumn();
    $pdo->prepare("INSERT INTO cashier_sale_voids(original_cashier_transaction_id,original_cash_sale_id,cashier_user_id,refund_slip_number,refund_total,cash_refunded,reason,idempotency_key,correlation_id,status) VALUES(?,?,?,'VOID-SS3A-1','125.50','125.50','Damaged goggles returned','void-idem-1','11111111-1111-4111-8111-111111111111','Completed')")
        ->execute([$origTxId, $cashSaleId, $cashier]);
    $voidDamagedId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO cashier_sale_voids(original_cashier_transaction_id,original_cash_sale_id,cashier_user_id,refund_slip_number,refund_total,cash_refunded,reason,idempotency_key,correlation_id,status) VALUES(?,?,?,'VOID-SS3A-2','125.50','125.50','Unopened goggles returned','void-idem-2','22222222-2222-4222-8222-222222222222','Completed')")
        ->execute([$origTxId, $cashSaleId, $cashier]);
    $voidResellableId = (int)$pdo->lastInsertId();

    $inspDamaged = $invSvc->inspectReturnAndMaybeRestock($voidDamagedId, $variantId, 1, 'DAMAGED_NON_RESELLABLE', 'Lens scratched during use', $cashier);
    ss3aCheck($inspDamaged['restocked'] === false && $invSvc->variantStock($variantId)['available_qty'] === 2, 'Damaged return recorded WITHOUT restoring stock');

    $inspResellable = $invSvc->inspectReturnAndMaybeRestock($voidResellableId, $variantId, 1, 'RESELLABLE', 'Factory sealed, intact packaging', $cashier);
    ss3aCheck($inspResellable['restocked'] === true && $invSvc->variantStock($variantId)['available_qty'] === 3, 'Resellable return restored stock 2 -> 3 via RETURN_RESTOCK');

    // Append-only triggers check
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec("UPDATE school_sales_inventory_movements SET reason='tamper'")), 'Inventory movements trigger blocks UPDATE');
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec('DELETE FROM school_sales_inventory_movements')), 'Inventory movements trigger blocks DELETE');
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec("UPDATE school_sales_return_inspections SET inspection_notes='tamper'")), 'Return inspections trigger blocks UPDATE');
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec('DELETE FROM school_sales_return_inspections')), 'Return inspections trigger blocks DELETE');

    // 6. SS-BR-11: Daily Cash Closing & Independent Reconciliation (Opening 1000.00 + Sales 1380.50 - Refunds 251.00 = 2129.50)
    $today = (string)$pdo->query('SELECT DATE(sold_at) FROM cash_sales WHERE cash_sale_id=' . $cashSaleId)->fetchColumn();
    $closeSvc = new SchoolSalesDailyClosingService($pdo);
    $shift = $closeSvc->openShift($today, $cashier, '1000.00');
    $closingId = (int)$shift['closing_id'];
    ss3aCheck($shift['status'] === 'OPEN' && $shift['opening_cash'] === '1000.00', 'Cashier shift opened with 1000.00');

    // Shortage (2100.00 vs 2129.50 = -29.50) requires mandatory remarks!
    ss3aCheck(ss3aRefuses(fn() => $closeSvc->submitClosing($closingId, $cashier, '2100.00', ''), 'VARIANCE_REMARKS_REQUIRED'), 'Variance requires documented cashier explanation');
    $submitted = $closeSvc->submitClosing($closingId, $cashier, '2100.00', 'Shortage of 29.50 during rush hour recount');
    ss3aCheck($submitted['status'] === 'SUBMITTED' && $submitted['cash_sales_total'] === '1380.50' && $submitted['approved_refunds_total'] === '251.00' && $submitted['expected_cash'] === '2129.50' && $submitted['variance_amount'] === '-29.50', 'Expected Cash (2129.50) and Variance (-29.50) exact in centavos');

    // Self-verification forbidden; Officer escalates discrepancy; Manager resolves!
    ss3aCheck(ss3aRefuses(fn() => $closeSvc->verifyClosing($closingId, $cashier, 'Self check', false), 'SELF_VERIFICATION_FORBIDDEN'), 'Cashier cannot self-verify daily closing');
    $escalated = $closeSvc->verifyClosing($closingId, $officer, 'Unresolved 29.50 shortage escalated to Accounting Manager', true);
    ss3aCheck($escalated['status'] === 'DISCREPANCY_ESCALATED' && (int)$escalated['escalated_by'] === $officer, 'Accounting Officer escalates unresolved discrepancy to Accounting Manager');
    $resolved = $closeSvc->resolveEscalatedDiscrepancy($closingId, $manager, 'Reviewed shortage memo and recorded variance incident #2026-09');
    ss3aCheck($resolved['status'] === 'RESOLVED' && (int)$resolved['resolved_by'] === $manager && count($resolved['events']) === 4, 'Accounting Manager resolves escalated discrepancy with full audit trail');

    // Closing events append-only triggers
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec("UPDATE school_sales_closing_events SET remarks='tamper'")), 'Closing events trigger blocks UPDATE');
    ss3aCheck(ss3aRefuses(fn() => $pdo->exec('DELETE FROM school_sales_closing_events')), 'Closing events trigger blocks DELETE');

    // 7. SS-BR-12: Separated School Sales & Reconciliation Report
    $report = $closeSvc->salesAndReconciliationReport($today, $today);
    ss3aCheck($report['revenue_stream'] === 'SCHOOL_SALES_ONLY' && $report['excludes_academic_tuition_and_fees'] === true, 'Report strictly separated from academic Tuition/Fees');
    ss3aCheck($report['summary']['gross_cash_sales'] === '1380.50' && $report['summary']['approved_cash_refunds'] === '251.00' && $report['summary']['net_school_sales_cash'] === '1129.50', 'Exact gross, refund, and net School Sales totals');
    ss3aCheck(count($report['cash_discrepancies']) === 1 && count($report['low_stock_alerts']) === 1, 'Report captures cash discrepancy and low-stock alert');

    // Deactivate category preserves historical sales
    $deact = $catSvc->setCategoryStatus($catId, 'Inactive', $admin);
    ss3aCheck($deact['status'] === 'Inactive' && (int)$pdo->query("SELECT COUNT(*) FROM cash_sales WHERE cash_sale_id={$cashSaleId}")->fetchColumn() === 1, 'Category deactivation preserves historical sales');

    // Rollback refuses now that data exists
    $rbRefused = ss3aSql('rollback', $db);
    ss3aCheck($rbRefused['code'] !== 0, 'Empty-table rollback refuses when inventory/closing history exists');

    echo "PASS: {$checks} Phase 3A School Sales rebuild MariaDB checks.\n";
} finally {
    pbDropTestDatabase($pdo, $db);
}
