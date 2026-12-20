<?php
declare(strict_types=1);

final class BillingCorrectionWorkflowException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    { parent::__construct($message, 0, $previous); }
}

/**
 * OR-03 controlled correction request and Manager decision workflow.
 *
 * This service never mutates billing, billing_items, payments, or allocations.
 * Manager approval creates an auditable adjustment intent that remains
 * AwaitingLedgerIntegration until a ledger-aware posting engine is deployed.
 */
final class BillingCorrectionRequestService
{
    public function __construct(private readonly PDO $pdo) {}

    public function submitAmountChange(int $billingItemId, int $actorId, string $actorName, string $requestedAmount, string $reason): array
    {
        $reason = trim($reason);
        if ($billingItemId <= 0 || $actorId <= 0) throw new BillingCorrectionWorkflowException('CORRECTION_ACTOR_INVALID', 'A valid billing item and Accounting Officer are required.');
        if ($reason === '' || mb_strlen($reason) > 500) throw new BillingCorrectionWorkflowException('CORRECTION_REASON_REQUIRED', 'A correction reason of 1 to 500 characters is required.');
        $requestedAmount = trim($requestedAmount);
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $requestedAmount) || (float)$requestedAmount <= 0) {
            throw new BillingCorrectionWorkflowException('CORRECTION_AMOUNT_INVALID', 'Enter a positive amount with up to two decimal places.');
        }
        $requestedAmount = number_format((float)$requestedAmount, 2, '.', '');

        $this->pdo->beginTransaction();
        try {
            $snapshot = $this->itemSnapshot($billingItemId, true);
            if (!$snapshot) throw new BillingCorrectionWorkflowException('BILLING_ITEM_NOT_FOUND', 'Billing item was not found.', 404);
            if ((float)$snapshot['amount'] <= 0 || (float)$snapshot['paid_amount'] < 0 || (float)$snapshot['remaining_amount'] < 0 ||
                !in_array((string)$snapshot['status'], ['Unpaid','Partial','Paid'], true) ||
                abs(((float)$snapshot['amount'] - (float)$snapshot['paid_amount']) - (float)$snapshot['remaining_amount']) > 0.01) {
                throw new BillingCorrectionWorkflowException('CORRECTION_TARGET_INCONSISTENT', 'The current billing item has inconsistent amount, paid, remaining, or status values. Resolve the source record before requesting a correction.', 409);
            }
            if (abs((float)$requestedAmount - (float)$snapshot['amount']) < 0.001) {
                throw new BillingCorrectionWorkflowException('CORRECTION_NO_CHANGE', 'The proposed amount is the same as the current amount.');
            }
            if ((float)$requestedAmount < (float)$snapshot['paid_amount']) {
                throw new BillingCorrectionWorkflowException('CORRECTION_BELOW_PAID_AMOUNT', 'The proposed amount cannot be lower than the amount already paid.');
            }
            $open = $this->pdo->prepare("SELECT correction_request_id FROM billing_correction_requests WHERE billing_item_id = ? AND status IN ('PendingManagerReview','ApprovedPendingPosting') LIMIT 1");
            $open->execute([$billingItemId]);
            if ($open->fetchColumn()) throw new BillingCorrectionWorkflowException('CORRECTION_ALREADY_OPEN', 'This billing item already has a pending or approved correction request.', 409);

            $correlationId = $this->uuidV4();
            $after = $snapshot;
            $after['amount'] = (float)$requestedAmount;
            $after['remaining_amount'] = round((float)$requestedAmount - (float)$snapshot['paid_amount'], 2);
            $after['status'] = $after['remaining_amount'] <= 0 ? 'Paid' : ((float)$snapshot['paid_amount'] > 0 ? 'Partial' : 'Unpaid');

            $insert = $this->pdo->prepare("INSERT INTO billing_correction_requests
                (billing_item_id,billing_id,student_id,correction_type,fee_name_snapshot,original_amount,original_paid_amount,original_remaining_amount,original_item_status,requested_amount,requested_delta,reason,before_snapshot,requested_after_snapshot,correlation_id,status,requested_by,requested_by_name)
                VALUES (?,?,?,'AMOUNT_CHANGE',?,?,?,?,?,?,?,?,?,?,?,'PendingManagerReview',?,?)");
            $insert->execute([
                $billingItemId, $snapshot['billing_id'], $snapshot['student_id'], $snapshot['fee_name'],
                $snapshot['amount'], $snapshot['paid_amount'], $snapshot['remaining_amount'], $snapshot['status'],
                $requestedAmount, round((float)$requestedAmount - (float)$snapshot['amount'], 2), $reason,
                json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $correlationId, $actorId, mb_substr(trim($actorName) ?: 'User #'.$actorId, 0, 255),
            ]);
            $requestId = (int)$this->pdo->lastInsertId();
            $this->appendEvent($requestId, 'SUBMITTED', null, ['status'=>'PendingManagerReview','requested_amount'=>(float)$requestedAmount], $reason, $actorId, $actorName, $correlationId);
            $result = $this->detail($requestId);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof BillingCorrectionWorkflowException) throw $e;
            throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_FAILED', 'Correction request could not be saved. No financial record was changed.', 500, $e);
        }
    }

    public function decide(int $requestId, int $managerId, string $managerName, string $decision, string $decisionReason): array
    {
        $decision = strtolower(trim($decision));
        $decisionReason = trim($decisionReason);
        if ($requestId <= 0 || $managerId <= 0) throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_ACTOR_INVALID', 'A valid request and Accounting Manager are required.');
        if (!in_array($decision, ['approve','reject'], true)) throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_INVALID', 'Choose approve or reject.');
        if ($decisionReason === '' || mb_strlen($decisionReason) > 500) throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_REASON_REQUIRED', 'A Manager decision reason of 1 to 500 characters is required.');

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $q = $this->pdo->prepare('SELECT * FROM billing_correction_requests WHERE correction_request_id = ?'.$lock);
            $q->execute([$requestId]);
            $request = $q->fetch(PDO::FETCH_ASSOC);
            if (!$request) throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_FOUND', 'Correction request was not found.', 404);
            if ((int)$request['requested_by'] === $managerId) throw new BillingCorrectionWorkflowException('CORRECTION_MAKER_CANNOT_APPROVE', 'The Accounting Officer who submitted the request cannot decide it.', 403);
            if ($request['status'] !== 'PendingManagerReview') throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_PENDING', 'Only a pending correction request can be decided.', 409);

            $current = $this->itemSnapshot((int)$request['billing_item_id'], true);
            $original = json_decode((string)$request['before_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            if (!$current || !$this->sameFinancialSnapshot($original, $current)) {
                $before = ['status'=>'PendingManagerReview'];
                $after = ['status'=>'Stale'];
                $this->pdo->prepare("UPDATE billing_correction_requests SET status='Stale',approved_by=?,approved_by_name=?,decision_reason=?,decided_at=CURRENT_TIMESTAMP WHERE correction_request_id=? AND status='PendingManagerReview'")
                    ->execute([$managerId, mb_substr(trim($managerName) ?: 'User #'.$managerId,0,255), $decisionReason, $requestId]);
                $this->appendEvent($requestId, 'STALE', $before, $after, $decisionReason, $managerId, $managerName, $this->uuidV4());
                $result = $this->detail($requestId);
                $this->pdo->commit();
                return $result;
            }

            if ((float)$request['requested_amount'] < (float)$current['paid_amount']) {
                throw new BillingCorrectionWorkflowException('CORRECTION_BELOW_PAID_AMOUNT', 'The proposed amount is now below the amount already paid.', 409);
            }

            if ($decision === 'approve') {
                $intent = $this->pdo->prepare("INSERT INTO billing_adjustment_intents
                    (correction_request_id,billing_item_id,billing_id,student_id,original_amount,requested_amount,adjustment_delta,posting_status,posting_block_reason)
                    VALUES (?,?,?,?,?,?,?,'AwaitingLedgerIntegration',?)");
                $intent->execute([
                    $requestId, $request['billing_item_id'], $request['billing_id'], $request['student_id'],
                    $request['original_amount'], $request['requested_amount'], $request['requested_delta'],
                    'No ledger-aware compensating adjustment writer is deployed. The original billing item and all balances remain unchanged.',
                ]);
                $status = 'ApprovedPendingPosting';
                $event = 'APPROVED_PENDING_POSTING';
            } else {
                $status = 'Rejected';
                $event = 'REJECTED';
            }
            $update = $this->pdo->prepare("UPDATE billing_correction_requests SET status=?,approved_by=?,approved_by_name=?,decision_reason=?,decided_at=CURRENT_TIMESTAMP WHERE correction_request_id=? AND status='PendingManagerReview'");
            $update->execute([$status, $managerId, mb_substr(trim($managerName) ?: 'User #'.$managerId,0,255), $decisionReason, $requestId]);
            if ($update->rowCount() !== 1) throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_CONFLICT', 'The request changed before the decision was saved.', 409);
            $this->appendEvent($requestId, $event, ['status'=>'PendingManagerReview'], ['status'=>$status], $decisionReason, $managerId, $managerName, $this->uuidV4());
            $result = $this->detail($requestId);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof BillingCorrectionWorkflowException) throw $e;
            throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_FAILED', 'Manager decision could not be saved.', 500, $e);
        }
    }

    public function listPending(int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $q = $this->pdo->query("SELECT r.*, s.student_number, s.full_name
            FROM billing_correction_requests r
            JOIN students s ON s.student_id = r.student_id
            WHERE r.status = 'PendingManagerReview'
            ORDER BY r.created_at, r.correction_request_id
            LIMIT ".$limit);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function detail(int $requestId): array
    {
        $q = $this->pdo->prepare('SELECT * FROM billing_correction_requests WHERE correction_request_id = ?');
        $q->execute([$requestId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_FOUND', 'Correction request was not found.', 404);
        $intent = $this->pdo->prepare('SELECT * FROM billing_adjustment_intents WHERE correction_request_id = ?');
        $intent->execute([$requestId]);
        $row['adjustment_intent'] = $intent->fetch(PDO::FETCH_ASSOC) ?: null;
        return $row;
    }

    private function itemSnapshot(int $billingItemId, bool $lock): ?array
    {
        $sql = 'SELECT bi.billing_item_id, bi.billing_id, b.student_id, bi.fee_name, bi.amount, bi.paid_amount, bi.remaining_amount, bi.status, b.academic_year, b.semester FROM billing_items bi JOIN billing b ON b.billing_id=bi.billing_id WHERE bi.billing_item_id=?';
        if ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $q = $this->pdo->prepare($sql);
        $q->execute([$billingItemId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        foreach (['billing_item_id','billing_id','student_id'] as $key) $row[$key] = (int)$row[$key];
        foreach (['amount','paid_amount','remaining_amount'] as $key) $row[$key] = round((float)$row[$key], 2);
        return $row;
    }

    private function sameFinancialSnapshot(array $before, array $current): bool
    {
        foreach (['billing_item_id','billing_id','student_id','fee_name','amount','paid_amount','remaining_amount','status','academic_year','semester'] as $key) {
            if (!array_key_exists($key,$before) || !array_key_exists($key,$current)) return false;
            if (in_array($key,['amount','paid_amount','remaining_amount'],true)) {
                if (abs((float)$before[$key]-(float)$current[$key]) > 0.001) return false;
            } elseif ((string)$before[$key] !== (string)$current[$key]) return false;
        }
        return true;
    }

    private function appendEvent(int $requestId, string $eventType, ?array $before, array $after, string $reason, int $actorId, string $actorName, string $correlationId): void
    {
        $q = $this->pdo->prepare('INSERT INTO billing_correction_request_events (correction_request_id,event_type,before_state,after_state,reason,actor_user_id,actor_user_name,correlation_id) VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$requestId,$eventType,$before ? json_encode($before,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE) : null,json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$reason,$actorId,mb_substr(trim($actorName) ?: 'User #'.$actorId,0,255),$correlationId]);
    }

    private function uuidV4(): string
    {
        $bytes=random_bytes(16); $bytes[6]=chr((ord($bytes[6])&0x0f)|0x40); $bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
    }
}
