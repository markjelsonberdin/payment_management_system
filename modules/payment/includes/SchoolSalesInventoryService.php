<?php
declare(strict_types=1);

final class SchoolSalesInventoryException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * SS-BR-06 & SS-BR-10: School Sales Inventory & Append-Only Movement Ledger Service.
 *
 * - Accounting Admin owns initial stock configuration, stock-in, and manual adjustments.
 * - Cashier checkout calls deductForSaleInTx() atomically inside the sale transaction.
 * - Cashier reports damaged/discrepancy stock and records physical return inspections;
 *   ONLY RESELLABLE inspected returns restore available stock via RETURN_RESTOCK.
 */
final class SchoolSalesInventoryService
{
    private ?array $tablePresence = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?PDO $corePdo = null
    ) {}

    public function configureInitialStock(int $variantId, int $initialQty, int $lowStockThreshold, int $adminId, string $reason, string $idempotencyKey): array
    {
        if ($variantId <= 0 || $adminId <= 0) throw new SchoolSalesInventoryException('VALIDATION_FAILED', 'Valid variant and Accounting Admin required.');
        if ($initialQty <= 0) throw new SchoolSalesInventoryException('STOCK_QTY_INVALID', 'Initial stock quantity must be positive.');
        if ($lowStockThreshold < 0 || $lowStockThreshold > 100000) throw new SchoolSalesInventoryException('THRESHOLD_INVALID', 'Invalid low-stock threshold.');
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        if ($reason === '' || mb_strlen($reason) > 500) throw new SchoolSalesInventoryException('STOCK_REASON_REQUIRED', 'A documented reason is required.');
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) throw new SchoolSalesInventoryException('IDEMPOTENCY_REQUIRED', 'An idempotency key is required.');

        $this->pdo->beginTransaction();
        try {
            if ($existing = $this->findMovementByKey($idempotencyKey)) {
                $this->pdo->commit();
                return ['inventory' => $this->variantStock($variantId), 'movement' => $existing, 'replayed' => true];
            }
            $this->assertVariantExists($variantId);
            $inv = $this->lockInventory($variantId);
            if ($inv !== null) {
                throw new SchoolSalesInventoryException('INITIAL_STOCK_ALREADY_CONFIGURED', 'Initial stock is already configured for this variant. Use Stock-In or Manual Adjustment.', 409);
            }
            $this->pdo->prepare('INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, ?, ?, ?)')
                ->execute([$variantId, $initialQty, $lowStockThreshold, $adminId]);
            $movement = $this->appendMovement($idempotencyKey, $variantId, 'INITIAL_STOCK', $initialQty, 0, $initialQty, 'CATALOG_VARIANT', $variantId, $reason, $adminId, self::uuidV4());
            $stock = $this->variantStock($variantId);
            $this->pdo->commit();
            $this->syncAlertFromLiveStockSafely($variantId);
            return ['inventory' => $stock, 'movement' => $movement, 'replayed' => false];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesInventoryException) throw $e;
            throw new SchoolSalesInventoryException('INVENTORY_CONFIG_FAILED', 'Could not configure initial stock.', 500, $e);
        }
    }

    public function recordStockIn(int $variantId, int $qty, int $adminId, string $reason, string $idempotencyKey, ?int $newLowThreshold = null): array
    {
        if ($qty <= 0) throw new SchoolSalesInventoryException('STOCK_QTY_INVALID', 'Stock-in quantity must be positive.');
        return $this->mutateStock($variantId, $qty, 'STOCK_IN', 'STOCK_IN', $variantId, $reason, $adminId, $idempotencyKey, $newLowThreshold);
    }

    public function recordManualAdjustment(int $variantId, int $delta, int $adminId, string $reason, string $idempotencyKey, ?int $newLowThreshold = null): array
    {
        if ($delta === 0) throw new SchoolSalesInventoryException('STOCK_QTY_INVALID', 'Manual adjustment delta cannot be zero.');
        return $this->mutateStock($variantId, $delta, 'MANUAL_ADJUSTMENT', 'MANUAL_ADJUSTMENT', $variantId, $reason, $adminId, $idempotencyKey, $newLowThreshold);
    }

    public function reportDamageOrDiscrepancy(int $variantId, int $damagedQty, int $cashierId, string $reason, string $idempotencyKey): array
    {
        if ($damagedQty <= 0) throw new SchoolSalesInventoryException('STOCK_QTY_INVALID', 'Damaged/discrepancy quantity must be positive.');
        return $this->mutateStock($variantId, -$damagedQty, 'DAMAGE_REPORT', 'CASHIER_REPORT', $variantId, $reason, $cashierId, $idempotencyKey, null);
    }

    /**
     * Invoked atomically INSIDE CashSaleService::create()'s active DB transaction.
     * Never opens or commits its own transaction.
     */
    public function deductForSaleInTx(int $variantId, int $quantity, int $cashSaleId, int $cashierId, string $correlationId, bool $deferAlertSync = false): array
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Sale stock deduction must execute inside the active sale transaction.');
        }
        if ($quantity <= 0) throw new SchoolSalesInventoryException('STOCK_QTY_INVALID', 'Sale quantity must be positive.');
        $inv = $this->lockInventory($variantId);
        if ($inv === null) {
            throw new SchoolSalesInventoryException('INVENTORY_NOT_CONFIGURED', 'Stock is not configured for a selected school item.', 409);
        }
        $before = (int)$inv['available_qty'];
        if ($before < $quantity) {
            throw new SchoolSalesInventoryException('INSUFFICIENT_STOCK', 'Insufficient available stock for a selected school item.', 409);
        }
        $after = $before - $quantity;
        $this->pdo->prepare('UPDATE school_sales_inventory SET available_qty = ?, updated_by = ? WHERE sale_variant_id = ?')
            ->execute([$after, $cashierId, $variantId]);
        $idem = "sale:{$cashSaleId}:variant:{$variantId}";
        $movement = $this->appendMovement($idem, $variantId, 'SALE_DEDUCTION', -$quantity, $before, $after, 'CASH_SALE', $cashSaleId, "Automatic stock deduction for Cash Sale #{$cashSaleId}", $cashierId, $correlationId);
        if (!$deferAlertSync) {
            $this->syncAlertSafely($variantId, $after, (int) $inv['low_stock_threshold']);
        }
        return $movement;
    }

    /**
     * Post-commit alert sync helper for callers (such as CashSaleService::create) that pass
     * $deferAlertSync = true to deductForSaleInTx() to avoid holding OR/sale locks across
     * notification queries.
     *
     * @param list<int> $variantIds
     */
    public function syncAlertsAfterCommit(array $variantIds): void
    {
        foreach (array_unique(array_map('intval', $variantIds)) as $variantId) {
            if ($variantId > 0) {
                $this->syncAlertFromLiveStockSafely($variantId);
            }
        }
    }

    /**
     * SS-BR-10: Mandatory physical inspection of returned products before any stock restoration.
     * Only RESELLABLE returned products are restored to available stock with an append-only RETURN_RESTOCK movement.
     * DAMAGED_NON_RESELLABLE returns are recorded with zero stock restoration.
     */
    public function inspectReturnAndMaybeRestock(
        int $cashierSaleVoidId,
        int $saleVariantId,
        int $returnedQuantity,
        string $inspectionResult,
        string $inspectionNotes,
        int $inspectorId,
        ?string $correlationId = null,
        bool $allowOversight = false
    ): array {
        if ($cashierSaleVoidId <= 0 || $saleVariantId <= 0 || $returnedQuantity <= 0 || $inspectorId <= 0) {
            throw new SchoolSalesInventoryException('INSPECTION_INVALID', 'Valid void ID, variant, quantity, and inspector are required.');
        }
        if (!in_array($inspectionResult, ['RESELLABLE', 'DAMAGED_NON_RESELLABLE'], true)) {
            throw new SchoolSalesInventoryException('INSPECTION_RESULT_INVALID', 'Inspection result must be RESELLABLE or DAMAGED_NON_RESELLABLE.');
        }
        $notes = trim($inspectionNotes);
        if ($notes === '' || mb_strlen($notes) > 500) {
            throw new SchoolSalesInventoryException('INSPECTION_NOTES_REQUIRED', 'Physical inspection notes (1 to 500 characters) are required.');
        }

        $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            if ($this->tableExists('cashier_sale_voids') && $this->tableExists('cash_sale_line_reversals')) {
                $voidSql = 'SELECT cashier_sale_void_id, cashier_user_id, status FROM cashier_sale_voids WHERE cashier_sale_void_id = ?';
                if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                    $voidSql .= ' FOR UPDATE';
                }
                $voidStmt = $this->pdo->prepare($voidSql);
                $voidStmt->execute([$cashierSaleVoidId]);
                $voidRow = $voidStmt->fetch(PDO::FETCH_ASSOC);
                if (!$voidRow) {
                    throw new SchoolSalesInventoryException('VOID_NOT_FOUND', 'Completed School Sale void record was not found.', 404);
                }
                if ((string) ($voidRow['status'] ?? '') !== 'Completed') {
                    throw new SchoolSalesInventoryException('VOID_NOT_COMPLETED', 'Return inspection requires a completed School Sale void.', 409);
                }
                if (!$allowOversight && (int) ($voidRow['cashier_user_id'] ?? 0) !== $inspectorId) {
                    throw new SchoolSalesInventoryException('VOID_OWNER_MISMATCH', 'Only the Cashier who executed this void (or authorized oversight) may inspect the return.', 403);
                }
                $revStmt = $this->pdo->prepare(
                    'SELECT COUNT(*) AS line_count, COALESCE(SUM(r.quantity_snapshot), 0) AS refunded_qty
                     FROM cash_sale_line_reversals r
                     JOIN cash_sale_items csi ON csi.cash_sale_line_id = r.original_cash_sale_line_id
                     WHERE r.cashier_sale_void_id = ? AND csi.sale_variant_id = ?'
                );
                $revStmt->execute([$cashierSaleVoidId, $saleVariantId]);
                $revRow = $revStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                if ((int) ($revRow['line_count'] ?? 0) <= 0) {
                    throw new SchoolSalesInventoryException('RETURN_VARIANT_MISMATCH', 'The selected variant does not match any reversed line on this void.', 422);
                }
                $refundedQty = (int) ($revRow['refunded_qty'] ?? 0);
                if ($returnedQuantity > $refundedQty) {
                    throw new SchoolSalesInventoryException('RETURN_QUANTITY_EXCEEDS_VOID', 'Returned quantity cannot exceed the refunded quantity on this void.', 422);
                }
            }

            $dup = $this->pdo->prepare('SELECT * FROM school_sales_return_inspections WHERE cashier_sale_void_id = ?');
            $dup->execute([$cashierSaleVoidId]);
            if ($existing = $dup->fetch(PDO::FETCH_ASSOC)) {
                $this->pdo->commit();
                return ['inspection' => $existing, 'restocked' => $existing['restock_movement_id'] !== null, 'replayed' => true];
            }

            $movementId = null;
            if ($inspectionResult === 'RESELLABLE') {
                $inv = $this->lockInventory($saleVariantId);
                if ($inv === null) {
                    $this->assertVariantExists($saleVariantId);
                    $this->pdo->prepare('INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, ?, 5, ?)')
                        ->execute([$saleVariantId, $returnedQuantity, $inspectorId]);
                    $before = 0;
                    $after = $returnedQuantity;
                } else {
                    $before = (int)$inv['available_qty'];
                    $after = $before + $returnedQuantity;
                    $this->pdo->prepare('UPDATE school_sales_inventory SET available_qty = ?, updated_by = ? WHERE sale_variant_id = ?')
                        ->execute([$after, $inspectorId, $saleVariantId]);
                }
                $mov = $this->appendMovement(
                    "return-restock:void:{$cashierSaleVoidId}:variant:{$saleVariantId}",
                    $saleVariantId,
                    'RETURN_RESTOCK',
                    $returnedQuantity,
                    $before,
                    $after,
                    'CASHIER_SALE_VOID',
                    $cashierSaleVoidId,
                    'Resellable returned product restocked after physical inspection: ' . $notes,
                    $inspectorId,
                    $cid
                );
                $movementId = (int)$mov['movement_id'];
            }

            $this->pdo->prepare(
                'INSERT INTO school_sales_return_inspections (
                    cashier_sale_void_id, sale_variant_id, returned_quantity, inspection_result,
                    inspection_notes, inspected_by, restock_movement_id, correlation_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$cashierSaleVoidId, $saleVariantId, $returnedQuantity, $inspectionResult, $notes, $inspectorId, $movementId, $cid]);
            $inspId = (int)$this->pdo->lastInsertId();
            $q = $this->pdo->prepare('SELECT * FROM school_sales_return_inspections WHERE inspection_id = ?');
            $q->execute([$inspId]);
            $inspection = $q->fetch(PDO::FETCH_ASSOC);
            $this->pdo->commit();
            if ($inspectionResult === 'RESELLABLE') {
                $this->syncAlertFromLiveStockSafely($saleVariantId);
            }
            return ['inspection' => $inspection, 'restocked' => $movementId !== null, 'replayed' => false];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesInventoryException) throw $e;
            throw new SchoolSalesInventoryException('RETURN_INSPECTION_FAILED', 'Could not record physical return inspection.', 500, $e);
        }
    }

    public function stockOverview(bool $lowStockOnly = false): array
    {
        $sql = "SELECT inv.sale_variant_id, inv.available_qty, inv.low_stock_threshold,
                       CASE WHEN inv.available_qty <= inv.low_stock_threshold THEN 1 ELSE 0 END AS is_low_stock,
                       inv.updated_at, v.variant_code, v.variant_name, v.sku, v.status AS variant_status,
                       i.sale_item_id, i.item_code, i.item_name, i.status AS item_status,
                       c.sale_category_id, c.category_code, c.category_name
                FROM school_sales_inventory inv
                JOIN school_sale_item_variants v ON v.sale_variant_id = inv.sale_variant_id
                JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
                JOIN school_sale_categories c ON c.sale_category_id = i.sale_category_id"
            . ($lowStockOnly ? ' WHERE inv.available_qty <= inv.low_stock_threshold' : '')
            . ' ORDER BY is_low_stock DESC, inv.available_qty ASC, c.category_name ASC, i.item_name ASC';
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['sale_variant_id'] = (int)$r['sale_variant_id'];
            $r['available_qty'] = (int)$r['available_qty'];
            $r['low_stock_threshold'] = (int)$r['low_stock_threshold'];
            $r['is_low_stock'] = (int)$r['is_low_stock'] === 1;
        }
        unset($r);
        return $rows;
    }

    public function movementHistory(int $variantId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $q = $this->pdo->prepare('SELECT * FROM school_sales_inventory_movements WHERE sale_variant_id = ? ORDER BY movement_id DESC LIMIT ?');
        $q->bindValue(1, $variantId, PDO::PARAM_INT);
        $q->bindValue(2, $limit, PDO::PARAM_INT);
        $q->execute();
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function variantStock(int $variantId): ?array
    {
        $q = $this->pdo->prepare('SELECT sale_variant_id, available_qty, low_stock_threshold, updated_by, updated_at FROM school_sales_inventory WHERE sale_variant_id = ?');
        $q->execute([$variantId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['sale_variant_id'] = (int)$row['sale_variant_id'];
        $row['available_qty'] = (int)$row['available_qty'];
        $row['low_stock_threshold'] = (int)$row['low_stock_threshold'];
        $row['is_low_stock'] = $row['available_qty'] <= $row['low_stock_threshold'];
        return $row;
    }

    public function inventoryTableInstalled(): bool
    {
        return $this->tableExists('school_sales_inventory');
    }

    private function tableExists(string $table): bool
    {
        if ($this->tablePresence === null) {
            $this->tablePresence = [];
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $rows = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $rows = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($rows as $name) {
                $this->tablePresence[strtolower((string) $name)] = true;
            }
        }
        return $this->tablePresence[strtolower($table)] ?? false;
    }

    private function mutateStock(int $variantId, int $delta, string $type, string $refType, int $refId, string $reason, int $actorId, string $idempotencyKey, ?int $newLowThreshold): array
    {
        if ($variantId <= 0 || $actorId <= 0) throw new SchoolSalesInventoryException('VALIDATION_FAILED', 'Valid variant and actor required.');
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        if ($reason === '' || mb_strlen($reason) > 500) throw new SchoolSalesInventoryException('STOCK_REASON_REQUIRED', 'A documented reason is required.');
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) throw new SchoolSalesInventoryException('IDEMPOTENCY_REQUIRED', 'An idempotency key is required.');

        $this->pdo->beginTransaction();
        try {
            if ($existing = $this->findMovementByKey($idempotencyKey)) {
                $this->pdo->commit();
                return ['inventory' => $this->variantStock($variantId), 'movement' => $existing, 'replayed' => true];
            }
            $inv = $this->lockInventory($variantId);
            if ($inv === null) {
                throw new SchoolSalesInventoryException('INVENTORY_NOT_CONFIGURED', 'Configure initial stock before recording stock movements.', 409);
            }
            $before = (int)$inv['available_qty'];
            $after = $before + $delta;
            if ($after < 0) {
                throw new SchoolSalesInventoryException('INSUFFICIENT_STOCK', 'Stock adjustment would result in negative available quantity.', 409);
            }
            $threshold = $newLowThreshold !== null ? $newLowThreshold : (int)$inv['low_stock_threshold'];
            $this->pdo->prepare('UPDATE school_sales_inventory SET available_qty = ?, low_stock_threshold = ?, updated_by = ? WHERE sale_variant_id = ?')
                ->execute([$after, $threshold, $actorId, $variantId]);
            $movement = $this->appendMovement($idempotencyKey, $variantId, $type, $delta, $before, $after, $refType, $refId, $reason, $actorId, self::uuidV4());
            $stock = $this->variantStock($variantId);
            $this->pdo->commit();
            $this->syncAlertFromLiveStockSafely($variantId);
            return ['inventory' => $stock, 'movement' => $movement, 'replayed' => false];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesInventoryException) throw $e;
            throw new SchoolSalesInventoryException('INVENTORY_MUTATION_FAILED', 'Could not record inventory movement.', 500, $e);
        }
    }

    private function lockInventory(int $variantId): ?array
    {
        $sql = 'SELECT sale_variant_id, available_qty, low_stock_threshold FROM school_sales_inventory WHERE sale_variant_id = ?';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $q = $this->pdo->prepare($sql);
        $q->execute([$variantId]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function assertVariantExists(int $variantId): void
    {
        $q = $this->pdo->prepare('SELECT sale_variant_id FROM school_sale_item_variants WHERE sale_variant_id = ?');
        $q->execute([$variantId]);
        if (!$q->fetchColumn()) throw new SchoolSalesInventoryException('VARIANT_NOT_FOUND', 'Catalog variant not found.', 404);
    }

    private function findMovementByKey(string $key): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM school_sales_inventory_movements WHERE idempotency_key = ?');
        $q->execute([$key]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function appendMovement(string $idemKey, int $variantId, string $type, int $delta, int $before, int $after, ?string $refType, ?int $refId, string $reason, int $actorId, string $cid): array
    {
        $this->pdo->prepare(
            'INSERT INTO school_sales_inventory_movements (
                idempotency_key, sale_variant_id, movement_type, quantity_delta, balance_before, balance_after,
                reference_type, reference_id, reason, actor_user_id, correlation_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$idemKey, $variantId, $type, $delta, $before, $after, $refType, $refId, $reason, $actorId, $cid]);
        $id = (int)$this->pdo->lastInsertId();
        $q = $this->pdo->prepare('SELECT * FROM school_sales_inventory_movements WHERE movement_id = ?');
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC);
    }

    private function loadAlertService(): ?SchoolSalesInventoryAlertService
    {
        if (!class_exists('SchoolSalesInventoryAlertService', false)) {
            $path = __DIR__ . '/SchoolSalesInventoryAlertService.php';
            if (!is_file($path)) {
                return null;
            }
            require_once $path;
        }
        return new SchoolSalesInventoryAlertService($this->pdo, $this->corePdo);
    }

    private function syncAlertFromLiveStockSafely(int $variantId): void
    {
        try {
            $svc = $this->loadAlertService();
            if ($svc !== null) {
                $svc->syncVariantAlertFromLiveStock($variantId);
            }
        } catch (Throwable $e) {
            error_log('School sales inventory live alert sync failed (non-fatal): ' . $e->getMessage());
        }
    }

    private function syncAlertSafely(int $variantId, int $availableQty, int $threshold): void
    {
        $wasInTx = $this->pdo->inTransaction();
        try {
            $svc = $this->loadAlertService();
            if ($svc !== null) {
                $svc->syncVariantAlert($variantId, $availableQty, $threshold);
            }
        } catch (Throwable $e) {
            if ($wasInTx && !$this->pdo->inTransaction()) {
                throw $e;
            }
            error_log('School sales inventory alert sync failed (non-fatal): ' . $e->getMessage());
        }
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
