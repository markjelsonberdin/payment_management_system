<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentNotificationService.php';

/**
 * Stateful School Sales Inventory Alert Service (Accounting Admin Phase 3).
 *
 * State machine per variant (`school_sales_inventory_alerts`):
 * - OK            -> LOW_STOCK    : increments alert_cycle_no, notifies active Accounting Admins ONCE.
 * - OK            -> OUT_OF_STOCK : increments alert_cycle_no, notifies active Accounting Admins ONCE (urgent).
 * - LOW_STOCK     -> LOW_STOCK    : suppresses duplicate alerts (zero spam across repeated checkouts).
 * - LOW_STOCK     -> OUT_OF_STOCK : keeps alert_cycle_no, escalates ONCE with Out of Stock alert.
 * - OUT_OF_STOCK  -> OUT_OF_STOCK : suppresses duplicate alerts.
 * - LOW/OOS       -> OK           : resolves active alert (resolved_at = NOW()); next drop starts cycle + 1.
 * - OUT_OF_STOCK  -> LOW_STOCK    : updates state without emitting a duplicate low-stock alert.
 *
 * All errors are caught non-fatally by callers so Cashier sales or stock updates never roll back.
 */
final class SchoolSalesInventoryAlertService
{
    public const INVENTORY_TARGET_URL = '/modules/payment/pages/accounting_admin/school-sales-catalog.php?tab=inventory';

    private ?bool $tableReadyCache = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?PDO $corePdo = null
    ) {}

    public function isAlertTableReady(): bool
    {
        if ($this->tableReadyCache !== null) {
            return $this->tableReadyCache;
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->tableReadyCache = (bool) $this->pdo->query(
                    "SELECT 1 FROM sqlite_master WHERE type='table' AND name='school_sales_inventory_alerts'"
                )->fetchColumn();
            } else {
                $this->tableReadyCache = (bool) $this->pdo->query(
                    "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'school_sales_inventory_alerts'"
                )->fetchColumn();
            }
        } catch (Throwable) {
            $this->tableReadyCache = false;
        }
        return $this->tableReadyCache;
    }

    /** @return array<string,mixed>|null */
    public function getAlertState(int $variantId): ?array
    {
        if (!$this->isAlertTableReady() || $variantId <= 0) {
            return null;
        }
        $q = $this->pdo->prepare('SELECT * FROM school_sales_inventory_alerts WHERE sale_variant_id = ? LIMIT 1');
        $q->execute([$variantId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Evaluate current stock vs threshold for a variant and apply stateful notification rules.
     *
     * @return array{action:string,state:string,cycle:int,notifications_sent:int}
     */
    public function syncVariantAlert(int $variantId, int $availableQty, int $lowStockThreshold): array
    {
        if (!$this->isAlertTableReady() || $variantId <= 0) {
            return ['action' => 'SCHEMA_NOT_READY', 'state' => 'OK', 'cycle' => 0, 'notifications_sent' => 0];
        }

        $targetState = $availableQty <= 0
            ? 'OUT_OF_STOCK'
            : ($availableQty <= $lowStockThreshold ? 'LOW_STOCK' : 'OK');

        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = 'SELECT alert_state, alert_cycle_no FROM school_sales_inventory_alerts WHERE sale_variant_id = ?';
        if (!$isSqlite && $this->pdo->inTransaction()) {
            $sql .= ' FOR UPDATE';
        }
        $st = $this->pdo->prepare($sql);
        $st->execute([$variantId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);

        $prevState = $existing ? (string) $existing['alert_state'] : 'OK';
        $cycle = $existing ? (int) $existing['alert_cycle_no'] : 0;

        $shouldNotify = false;
        $notifyKind = null; // 'low' | 'oos'
        $action = 'NO_CHANGE';

        if ($targetState === 'OK') {
            if ($prevState !== 'OK') {
                $action = 'RESOLVED';
                $this->upsertState($variantId, 'OK', $cycle, $availableQty, $lowStockThreshold, false, true, $isSqlite);
            } else {
                $this->upsertState($variantId, 'OK', $cycle, $availableQty, $lowStockThreshold, false, false, $isSqlite);
            }
            return ['action' => $action, 'state' => 'OK', 'cycle' => $cycle, 'notifications_sent' => 0];
        }

        if ($prevState === 'OK') {
            // Fresh alert cycle
            $cycle++;
            $shouldNotify = true;
            $notifyKind = $targetState === 'OUT_OF_STOCK' ? 'oos' : 'low';
            $action = $targetState === 'OUT_OF_STOCK' ? 'TRIGGERED_OUT_OF_STOCK' : 'TRIGGERED_LOW_STOCK';
            $this->upsertState($variantId, $targetState, $cycle, $availableQty, $lowStockThreshold, true, false, $isSqlite);
        } elseif ($prevState === 'LOW_STOCK' && $targetState === 'OUT_OF_STOCK') {
            // Escalate once within the active cycle
            $shouldNotify = true;
            $notifyKind = 'oos';
            $action = 'ESCALATED_OUT_OF_STOCK';
            $this->upsertState($variantId, 'OUT_OF_STOCK', $cycle, $availableQty, $lowStockThreshold, true, false, $isSqlite);
        } elseif ($prevState === $targetState) {
            // Already alerted in this state -> suppress duplicate spam
            $action = 'SUPPRESSED_DUPLICATE';
            $this->upsertState($variantId, $targetState, $cycle, $availableQty, $lowStockThreshold, false, false, $isSqlite);
        } else {
            // OUT_OF_STOCK -> LOW_STOCK (partial restock still below threshold)
            $action = 'STATE_UPDATED_NO_SPAM';
            $this->upsertState($variantId, $targetState, $cycle, $availableQty, $lowStockThreshold, false, false, $isSqlite);
        }

        $sent = 0;
        if ($shouldNotify && $notifyKind !== null) {
            $meta = $this->loadVariantLabel($variantId);
            $label = $meta['item_name'] . ($meta['variant_name'] !== '' ? ' (' . $meta['variant_name'] . ')' : '');
            $eventPrefix = sprintf('ss-inv-alert:%d:c%d:%s', $variantId, $cycle, $notifyKind);
            if ($notifyKind === 'oos') {
                $title = 'Out of Stock — ' . $label;
                $body = sprintf(
                    '%s is now OUT OF STOCK (0 units remaining; threshold: %d). Replenish inventory in School Item Configuration.',
                    $label,
                    $lowStockThreshold
                );
            } else {
                $title = 'Low Stock Alert — ' . $label;
                $body = sprintf(
                    '%s dropped to %d unit(s) remaining (alert threshold: %d). Review stock levels in School Item Configuration.',
                    $label,
                    $availableQty,
                    $lowStockThreshold
                );
            }
            $notifier = new PaymentNotificationService($this->pdo);
            $sent = $notifier->notifyAccountingAdmins($eventPrefix, $title, $body, self::INVENTORY_TARGET_URL, $this->corePdo);
        }

        return [
            'action' => $action,
            'state' => $targetState,
            'cycle' => $cycle,
            'notifications_sent' => $sent,
        ];
    }

    private function upsertState(
        int $variantId,
        string $state,
        int $cycle,
        int $qty,
        int $threshold,
        bool $markTriggered,
        bool $markResolved,
        bool $isSqlite
    ): void {
        $nowExpr = $isSqlite ? "datetime('now')" : 'NOW()';
        $exists = $this->pdo->prepare('SELECT 1 FROM school_sales_inventory_alerts WHERE sale_variant_id = ? LIMIT 1');
        $exists->execute([$variantId]);
        if ($exists->fetchColumn()) {
            $sets = ['alert_state = ?', 'alert_cycle_no = ?', 'last_qty = ?', 'last_threshold = ?'];
            $params = [$state, $cycle, $qty, $threshold];
            if ($markTriggered) {
                $sets[] = "triggered_at = {$nowExpr}";
                $sets[] = 'resolved_at = NULL';
            } elseif ($markResolved) {
                $sets[] = "resolved_at = {$nowExpr}";
            }
            $params[] = $variantId;
            $this->pdo->prepare('UPDATE school_sales_inventory_alerts SET ' . implode(', ', $sets) . ' WHERE sale_variant_id = ?')
                ->execute($params);
            return;
        }

        $trigSql = $markTriggered ? $nowExpr : 'NULL';
        $resSql = $markResolved ? $nowExpr : 'NULL';
        $this->pdo->prepare(
            "INSERT INTO school_sales_inventory_alerts (
                sale_variant_id, alert_state, alert_cycle_no, last_qty, last_threshold, triggered_at, resolved_at
            ) VALUES (?, ?, ?, ?, ?, {$trigSql}, {$resSql})"
        )->execute([$variantId, $state, $cycle, $qty, $threshold]);
    }

    /** @return array{item_name:string,variant_name:string} */
    private function loadVariantLabel(int $variantId): array
    {
        try {
            $q = $this->pdo->prepare(
                'SELECT i.item_name, v.variant_name
                 FROM school_sale_item_variants v
                 INNER JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
                 WHERE v.sale_variant_id = ? LIMIT 1'
            );
            $q->execute([$variantId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'item_name' => (string) ($row['item_name'] ?? ('Item #' . $variantId)),
                    'variant_name' => (string) ($row['variant_name'] ?? ''),
                ];
            }
        } catch (Throwable) {
            // Non-fatal fallback
        }
        return ['item_name' => 'School Item #' . $variantId, 'variant_name' => ''];
    }
}
