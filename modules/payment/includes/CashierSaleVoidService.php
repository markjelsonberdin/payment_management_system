<?php
declare(strict_types=1);

final class CashierSaleVoidException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * Approval-controlled, School-Sales-only full-line cash refund workflow.
 * This service depends on the C4 cashier transaction schema and its immutable
 * cashier_sale_voids / cash_sale_line_reversals records.
 */
final class CashierSaleVoidService
{
    public function __construct(private readonly PDO $pdo, private readonly PaymentAuditOutboxService $outbox)
    {
    }

    public static function enabled(): bool
    {
        if (function_exists('paymentEnsureModuleEnvLoaded')) {
            paymentEnsureModuleEnvLoaded();
        }
        return strtolower(trim((string) (getenv('PAYMENT_SCHOOL_SALES_VOID_ENABLED') ?: 'false'))) === 'true';
    }

    /** @return list<array<string,mixed>> */
    public function availableLines(int $cashierId): array
    {
        if ($cashierId <= 0) throw new CashierSaleVoidException('CASHIER_INVALID', 'A valid cashier account is required.', 403);
        $sql = "SELECT csi.cash_sale_line_id, cs.cash_sale_id, cs.receipt_number,
                       cs.sold_at, cs.total_amount AS sale_total,
                       s.student_number, s.full_name,
                       csi.item_name_snapshot, csi.variant_name_snapshot, csi.quantity,
                       csi.unit_price_snapshot, csi.line_total
                FROM cash_sale_items csi
                JOIN cash_sales cs ON cs.cash_sale_id = csi.cash_sale_id
                JOIN students s ON s.student_id = cs.student_id
                JOIN cashier_transactions ct ON ct.cashier_transaction_id = cs.cashier_transaction_id
                LEFT JOIN cash_sale_line_reversals r ON r.original_cash_sale_line_id = csi.cash_sale_line_id
                LEFT JOIN cashier_sale_void_requests q
                  ON q.original_cash_sale_line_id = csi.cash_sale_line_id
                 AND q.status IN ('Pending','Approved','Executed')
                WHERE cs.cashier_id = ?
                  AND cs.sale_status = 'Completed'
                  AND ct.status = 'Completed'
                  AND ct.transaction_type = 'SCHOOL_SALE'
                  AND ct.cashier_user_id = ?
                  AND csi.quantity > 0 AND csi.unit_price_snapshot > 0
                  AND csi.line_total = ROUND(csi.quantity * csi.unit_price_snapshot, 2)
                  AND r.cash_sale_line_reversal_id IS NULL
                  AND q.request_id IS NULL
                ORDER BY cs.sold_at DESC, csi.cash_sale_line_id DESC
                LIMIT 200";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$cashierId, $cashierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed> */
    public function request(int $lineId, int $cashierId, string $reason, array $actorContext = []): array
    {
        $reason = trim($reason);
        if ($lineId <= 0 || $cashierId <= 0) throw new CashierSaleVoidException('VOID_REQUEST_INVALID', 'Select a valid school-sale line.', 422);
        if ($reason === '' || mb_strlen($reason) > 500) throw new CashierSaleVoidException('VOID_REASON_INVALID', 'Enter a reason of 1 to 500 characters.', 422);

        $this->pdo->beginTransaction();
        try {
            $line = $this->lockedSaleLine($lineId, $cashierId);
            if (!$line) throw new CashierSaleVoidException('SALE_LINE_NOT_FOUND', 'This completed School Sale line was not found under your cashier account.', 404);
            $this->assertLineCanBeVoided($line);

            $active = $this->pdo->prepare("SELECT request_id, status FROM cashier_sale_void_requests WHERE original_cash_sale_line_id = ? AND status IN ('Pending','Approved','Executed') ORDER BY request_id DESC LIMIT 1");
            $active->execute([$lineId]);
            $existing = $active->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ($existing['status'] === 'Pending' || $existing['status'] === 'Approved') {
                    $this->pdo->commit();
                    return $this->detail((int) $existing['request_id']) + ['duplicate_request' => true];
                }
                throw new CashierSaleVoidException('SALE_LINE_ALREADY_VOIDED', 'This sale line already has a completed refund reversal.', 409);
            }

            $correlation = self::uuid();
            $stmt = $this->pdo->prepare("INSERT INTO cashier_sale_void_requests
                (original_cash_sale_id, original_cash_sale_line_id, original_cashier_transaction_id,
                 requesting_cashier_user_id, quantity_snapshot, unit_price_snapshot, refund_total,
                 item_name_snapshot, variant_name_snapshot, reason, status, correlation_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)");
            $stmt->execute([
                (int) $line['cash_sale_id'],
                $lineId,
                (int) $line['cashier_transaction_id'],
                $cashierId,
                (int) $line['quantity'],
                self::moneyString($line['unit_price_snapshot']),
                self::moneyString($line['line_total']),
                (string) $line['item_name_snapshot'],
                $line['variant_name_snapshot'] !== null ? (string) $line['variant_name_snapshot'] : null,
                $reason,
                $correlation,
            ]);
            $requestId = (int) $this->pdo->lastInsertId();
            $result = $this->detail($requestId);
            $this->recordOutbox($correlation, [
                'action' => 'cashier_sale_void_requested',
                'entity_type' => 'cashier_sale_void_request',
                'entity_id' => $requestId,
                'detail' => 'Cashier requested a full-line School Sale cash refund.',
                'before_state' => null,
                'after_state' => ['status' => 'Pending', 'cash_sale_line_id' => $lineId, 'refund_total' => self::moneyString($line['line_total'])],
            ], ['cash_sale_line_id' => $lineId, 'cashier_user_id' => $cashierId, 'reason' => $reason], $result, $actorContext);
            $this->pdo->commit();
            $auditStatus = $this->outbox->deliver($correlation);
            return $result + ['audit_correlation_id' => $correlation, 'audit_status' => strtolower($auditStatus)];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof CashierSaleVoidException) throw $e;
            throw new CashierSaleVoidException('VOID_REQUEST_FAILED', 'The void request could not be saved.', 500, $e);
        }
    }

    /** @return list<array<string,mixed>> */
    public function requests(int $actorId, bool $manager, string $status = ''): array
    {
        if ($actorId <= 0) throw new CashierSaleVoidException('ACTOR_INVALID', 'A valid staff account is required.', 403);
        $where = [];
        $params = [];
        if (!$manager) {
            $where[] = 'q.requesting_cashier_user_id = ?';
            $params[] = $actorId;
        }
        $allowedStatuses = ['Pending','Approved','Rejected','Executed'];
        if ($status !== '' && in_array($status, $allowedStatuses, true)) {
            $where[] = 'q.status = ?';
            $params[] = $status;
        }
        $sql = "SELECT q.request_id, q.original_cash_sale_id, q.original_cash_sale_line_id,
                       q.requesting_cashier_user_id, q.quantity_snapshot, q.unit_price_snapshot,
                       q.refund_total, q.item_name_snapshot, q.reason, q.status,
                       q.approved_by, q.approved_at, q.rejected_by, q.rejected_at,
                       q.decision_note, q.executed_by, q.cashier_sale_void_id, q.executed_at,
                       q.created_at, cs.receipt_number, cs.sold_at, v.refund_slip_number,
                       s.student_number, s.full_name
                FROM cashier_sale_void_requests q
                JOIN cash_sales cs ON cs.cash_sale_id = q.original_cash_sale_id
                JOIN students s ON s.student_id = cs.student_id
                LEFT JOIN cashier_sale_voids v ON v.cashier_sale_void_id = q.cashier_sale_void_id";
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY CASE q.status WHEN \'Pending\' THEN 0 WHEN \'Approved\' THEN 1 ELSE 2 END, q.created_at DESC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public function listRecentDecisions(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $sql = "SELECT q.request_id, q.original_cash_sale_id, q.original_cash_sale_line_id,
                       q.requesting_cashier_user_id, q.quantity_snapshot, q.unit_price_snapshot,
                       q.refund_total, q.item_name_snapshot, q.variant_name_snapshot, q.reason, q.status,
                       q.approved_by, q.approved_at, q.rejected_by, q.rejected_at,
                       q.decision_note, q.executed_by, q.cashier_sale_void_id, q.executed_at,
                       q.created_at, cs.receipt_number, cs.sold_at, v.refund_slip_number,
                       s.student_number, s.full_name,
                       COALESCE(q.executed_at, q.approved_at, q.rejected_at, q.created_at) AS decided_at
                FROM cashier_sale_void_requests q
                JOIN cash_sales cs ON cs.cash_sale_id = q.original_cash_sale_id
                JOIN students s ON s.student_id = cs.student_id
                LEFT JOIN cashier_sale_voids v ON v.cashier_sale_void_id = q.cashier_sale_void_id
                WHERE q.status IN ('Approved','Rejected','Executed')
                ORDER BY COALESCE(q.executed_at, q.approved_at, q.rejected_at, q.created_at) DESC, q.request_id DESC
                LIMIT " . $limit;
        $stmt = $this->pdo->query($sql);
        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    /** @return array<string,mixed> */
    public function decide(int $requestId, int $managerId, bool $approve, string $note = '', array $actorContext = []): array
    {
        if ($requestId <= 0 || $managerId <= 0) throw new CashierSaleVoidException('VOID_DECISION_INVALID', 'A valid request and Manager account are required.', 422);
        $note = trim($note);
        if (!$approve && ($note === '' || mb_strlen($note) > 500)) {
            throw new CashierSaleVoidException('REJECTION_NOTE_REQUIRED', 'A rejection reason of 1 to 500 characters is required.', 422);
        }
        if ($approve && mb_strlen($note) > 500) throw new CashierSaleVoidException('DECISION_NOTE_INVALID', 'The Manager note must not exceed 500 characters.', 422);

        $correlation = self::uuid();
        $this->pdo->beginTransaction();
        try {
            $lock = $this->lockSuffix();
            $stmt = $this->pdo->prepare('SELECT request_id, requesting_cashier_user_id, status FROM cashier_sale_void_requests WHERE request_id = ?' . $lock);
            $stmt->execute([$requestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$request) throw new CashierSaleVoidException('VOID_REQUEST_NOT_FOUND', 'The void request was not found.', 404);
            if ((int) $request['requesting_cashier_user_id'] === $managerId) throw new CashierSaleVoidException('MAKER_CANNOT_APPROVE', 'The requester cannot approve or reject their own void request.', 403);
            if ($request['status'] !== 'Pending') throw new CashierSaleVoidException('VOID_REQUEST_ALREADY_DECIDED', 'Only a Pending void request can be decided.', 409);

            if ($approve) {
                $update = $this->pdo->prepare("UPDATE cashier_sale_void_requests SET status='Approved', approved_by=?, approved_at=CURRENT_TIMESTAMP, decision_note=?, decision_correlation_id=? WHERE request_id=? AND status='Pending'");
            } else {
                $update = $this->pdo->prepare("UPDATE cashier_sale_void_requests SET status='Rejected', rejected_by=?, rejected_at=CURRENT_TIMESTAMP, decision_note=?, decision_correlation_id=? WHERE request_id=? AND status='Pending'");
            }
            $update->execute([$managerId, $note !== '' ? $note : null, $correlation, $requestId]);
            if ($update->rowCount() !== 1) throw new CashierSaleVoidException('VOID_DECISION_CONFLICT', 'The request changed while the decision was being saved.', 409);
            $result = $this->detail($requestId);
            $decision = $approve ? 'Approved' : 'Rejected';
            $this->recordOutbox($correlation, [
                'action' => $approve ? 'cashier_sale_void_approved' : 'cashier_sale_void_rejected',
                'entity_type' => 'cashier_sale_void_request',
                'entity_id' => $requestId,
                'detail' => 'Accounting Manager ' . strtolower($decision) . ' a School Sale cash-refund request.',
                'before_state' => ['status' => 'Pending'],
                'after_state' => ['status' => $decision, 'decision_note' => $note],
            ], ['request_id' => $requestId, 'manager_user_id' => $managerId, 'decision' => $decision, 'note' => $note], $result, $actorContext);
            $this->pdo->commit();
            $auditStatus = $this->outbox->deliver($correlation);
            return $result + ['audit_correlation_id' => $correlation, 'audit_status' => strtolower($auditStatus)];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof CashierSaleVoidException) throw $e;
            throw new CashierSaleVoidException('VOID_DECISION_FAILED', 'The Manager decision could not be saved.', 500, $e);
        }
    }

    /** @return array<string,mixed> */
    public function execute(int $requestId, int $cashierId, array $actorContext = []): array
    {
        if ($requestId <= 0 || $cashierId <= 0) throw new CashierSaleVoidException('VOID_EXECUTION_INVALID', 'A valid approved request and cashier account are required.', 422);
        $this->pdo->beginTransaction();
        try {
            $lock = $this->lockSuffix();
            $stmt = $this->pdo->prepare('SELECT * FROM cashier_sale_void_requests WHERE request_id = ?' . $lock);
            $stmt->execute([$requestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$request) throw new CashierSaleVoidException('VOID_REQUEST_NOT_FOUND', 'The void request was not found.', 404);
            if ((int) $request['requesting_cashier_user_id'] !== $cashierId) throw new CashierSaleVoidException('VOID_EXECUTOR_MISMATCH', 'Only the requesting Cashier may execute or view this request.', 403);
            if ($request['status'] === 'Executed') {
                $this->pdo->commit();
                return $this->detail($requestId) + ['duplicate_execution' => true];
            }
            if ($request['status'] !== 'Approved') throw new CashierSaleVoidException('VOID_APPROVAL_REQUIRED', 'A Manager-approved request is required before the Cashier can issue the refund.', 409);

            $line = $this->lockedSaleLine((int) $request['original_cash_sale_line_id'], $cashierId);
            if (!$line) throw new CashierSaleVoidException('SALE_LINE_NOT_FOUND', 'The original School Sale line is no longer available.', 404);
            $this->assertLineCanBeVoided($line);
            if ((int) $line['cash_sale_id'] !== (int) $request['original_cash_sale_id']
                || (int) $line['cashier_transaction_id'] !== (int) $request['original_cashier_transaction_id']
                || (int) $line['quantity'] !== (int) $request['quantity_snapshot']
                || self::moneyString($line['unit_price_snapshot']) !== self::moneyString($request['unit_price_snapshot'])
                || self::moneyString($line['line_total']) !== self::moneyString($request['refund_total'])
                || (string) ($line['variant_name_snapshot'] ?? '') !== (string) ($request['variant_name_snapshot'] ?? '')) {
                throw new CashierSaleVoidException('SALE_LINE_SNAPSHOT_MISMATCH', 'The original sale line changed after the request; refund execution is blocked.', 409);
            }

            $refundSlip = 'VOID-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $correlation = self::uuid();
            $idempotency = 'VOID-REQUEST-' . $requestId;
            $header = $this->pdo->prepare("INSERT INTO cashier_sale_voids
                (original_cashier_transaction_id, original_cash_sale_id, cashier_user_id,
                 refund_slip_number, refund_total, cash_refunded, reason, idempotency_key,
                 correlation_id, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Completed')");
            $header->execute([
                (int) $request['original_cashier_transaction_id'],
                (int) $request['original_cash_sale_id'],
                $cashierId,
                $refundSlip,
                self::moneyString($request['refund_total']),
                self::moneyString($request['refund_total']),
                (string) $request['reason'],
                $idempotency,
                $correlation,
            ]);
            $voidId = (int) $this->pdo->lastInsertId();

            $reversal = $this->pdo->prepare("INSERT INTO cash_sale_line_reversals
                (cashier_sale_void_id, original_cash_sale_line_id, original_cash_sale_id,
                 quantity_snapshot, unit_price_snapshot, refunded_line_total,
                 item_name_snapshot, variant_name_snapshot)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $reversal->execute([
                $voidId,
                (int) $request['original_cash_sale_line_id'],
                (int) $request['original_cash_sale_id'],
                (int) $request['quantity_snapshot'],
                self::moneyString($request['unit_price_snapshot']),
                self::moneyString($request['refund_total']),
                (string) $request['item_name_snapshot'],
                $request['variant_name_snapshot'] !== null ? (string) $request['variant_name_snapshot'] : null,
            ]);

            $update = $this->pdo->prepare("UPDATE cashier_sale_void_requests SET status='Executed', executed_by=?, cashier_sale_void_id=?, executed_at=CURRENT_TIMESTAMP, execution_correlation_id=? WHERE request_id=? AND status='Approved'");
            $update->execute([$cashierId, $voidId, $correlation, $requestId]);
            if ($update->rowCount() !== 1) throw new CashierSaleVoidException('VOID_EXECUTION_CONFLICT', 'The request changed while the refund was being recorded.', 409);
            $result = $this->detail($requestId);
            $this->recordOutbox($correlation, [
                'action' => 'cashier_sale_void_executed',
                'entity_type' => 'cashier_sale_void',
                'entity_id' => $voidId,
                'detail' => 'Cashier executed a Manager-approved full-line School Sale cash refund.',
                'before_state' => ['request_status' => 'Approved'],
                'after_state' => ['request_status' => 'Executed', 'refund_slip_number' => $refundSlip, 'refund_total' => self::moneyString($request['refund_total'])],
            ], ['request_id' => $requestId, 'cashier_user_id' => $cashierId, 'refund_total' => self::moneyString($request['refund_total'])], $result, $actorContext);
            $this->pdo->commit();
            $auditStatus = $this->outbox->deliver($correlation);
            return $result + ['audit_correlation_id' => $correlation, 'audit_status' => strtolower($auditStatus)];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof CashierSaleVoidException) throw $e;
            throw new CashierSaleVoidException('VOID_EXECUTION_FAILED', 'The approved School Sale refund could not be recorded.', 500, $e);
        }
    }

    /** @return array<string,mixed> */
    public function detail(int $requestId): array
    {
        $stmt = $this->pdo->prepare("SELECT q.*, cs.receipt_number, cs.sold_at, v.refund_slip_number,
                    s.student_number, s.full_name
                FROM cashier_sale_void_requests q
                JOIN cash_sales cs ON cs.cash_sale_id=q.original_cash_sale_id
                JOIN students s ON s.student_id=cs.student_id
                LEFT JOIN cashier_sale_voids v ON v.cashier_sale_void_id=q.cashier_sale_void_id
                WHERE q.request_id=? LIMIT 1");
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new CashierSaleVoidException('VOID_REQUEST_NOT_FOUND', 'The void request was not found.', 404);
        return $row;
    }

    /** @return array<string,mixed>|false */
    private function lockedSaleLine(int $lineId, int $cashierId): array|false
    {
        $sql = "SELECT csi.cash_sale_line_id, csi.cash_sale_id, csi.item_name_snapshot,
                       csi.quantity, csi.unit_price_snapshot, csi.line_total, csi.variant_name_snapshot,
                       cs.cashier_id, cs.cashier_transaction_id, cs.sale_status,
                       ct.transaction_type, ct.status AS transaction_status, ct.cashier_user_id,
                       ROUND(csi.quantity * csi.unit_price_snapshot, 2) AS calculated_line_total
                FROM cash_sale_items csi
                JOIN cash_sales cs ON cs.cash_sale_id=csi.cash_sale_id
                JOIN cashier_transactions ct ON ct.cashier_transaction_id=cs.cashier_transaction_id
                WHERE csi.cash_sale_line_id=? AND cs.cashier_id=? AND ct.cashier_user_id=?
                LIMIT 1" . $this->lockSuffix();
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$lineId, $cashierId, $cashierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $line */
    private function assertLineCanBeVoided(array $line): void
    {
        if (($line['sale_status'] ?? '') !== 'Completed'
            || ($line['transaction_status'] ?? '') !== 'Completed'
            || ($line['transaction_type'] ?? '') !== 'SCHOOL_SALE') {
            throw new CashierSaleVoidException('SALE_NOT_VOIDABLE', 'Only a completed School-Sales-only cash transaction can be refunded.', 409);
        }
        $quantity = (int) ($line['quantity'] ?? 0);
        $unit = self::moneyString($line['unit_price_snapshot'] ?? null);
        $total = self::moneyString($line['line_total'] ?? null);
        $calculated = self::moneyString($line['calculated_line_total'] ?? null);
        if ($quantity <= 0 || $unit === '0.00' || $total === '0.00' || $calculated !== $total) {
            throw new CashierSaleVoidException('SALE_LINE_AMOUNT_INVALID', 'The original line amount is invalid; refund execution is blocked.', 409);
        }
        $reversed = $this->pdo->prepare('SELECT 1 FROM cash_sale_line_reversals WHERE original_cash_sale_line_id=? LIMIT 1');
        $reversed->execute([(int) $line['cash_sale_line_id']]);
        if ($reversed->fetchColumn()) throw new CashierSaleVoidException('SALE_LINE_ALREADY_VOIDED', 'This sale line has already been refunded.', 409);
    }

    /** @param array<string,mixed> $event @param array<string,mixed> $request @param array<string,mixed> $result @param array<string,mixed> $actorContext */
    private function recordOutbox(string $correlationId, array $event, array $request, array $result, array $actorContext): void
    {
        CatalogCorrelationId::assertValid($correlationId);
        $this->outbox->insertPending(
            $correlationId,
            CatalogCanonicalJson::fingerprint($request),
            [
                'action' => $event['action'],
                'module_key' => 'payment',
                'entity_type' => $event['entity_type'],
                'entity_id' => $event['entity_id'],
                'detail' => $event['detail'],
                'before_state' => $event['before_state'],
                'after_state' => $event['after_state'],
                'actor_user_id' => $actorContext['user_id'] ?? null,
                'actor_user_name' => $actorContext['user_name'] ?? null,
                'actor_role_key' => $actorContext['role_key'] ?? null,
                'actor_ip_address' => $actorContext['ip_address'] ?? null,
                'actor_user_agent' => $actorContext['user_agent'] ?? null,
            ],
            $result
        );
    }

    private function lockSuffix(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    private static function uuid(): string
    {
        return CatalogCorrelationId::generate();
    }

    private static function moneyString(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
            throw new CashierSaleVoidException('SALE_AMOUNT_INVALID', 'A stored School Sale amount is invalid.', 409);
        }
        // PDO MySQL returns DECIMAL as a string; PDO SQLite may return a numeric
        // scalar in regression fixtures. Convert its scalar representation only;
        // all monetary comparisons and writes remain canonical decimal strings.
        $raw = (string) $value;
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $raw, $matches)) {
            throw new CashierSaleVoidException('SALE_AMOUNT_INVALID', 'A stored School Sale amount is invalid.', 409);
        }
        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        return $whole . '.' . $fraction;
    }
}
