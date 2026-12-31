<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/PaymentReportingScope.php';
require_once __DIR__ . '/StudentCreditLedgerService.php';

final class BillingCorrectionWorkflowException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * OR-03 Controlled Posted-Financial Correction Workflow & Atomic Compensating Adjustment Poster.
 *
 * Governance (docs/or03-financial-adjustment-technical-specification.md & docs/sms2-billing-process.md §22):
 * - Zero PHP floating-point arithmetic: all values use PaymentMoney exact integer centavos.
 * - Mandatory evidence: supporting document reference, reference number, and explanation.
 * - Strict Maker-Checker: Officer/Staff submits (no mutation); distinct Accounting Manager approves/rejects (zero threshold).
 * - Approval (ApprovedPendingPosting) is separate from atomic posting (Posted).
 * - Posting appends immutable billing_adjustments (DEBIT/CREDIT) and, when a credit reduces effective billing
 *   below net allocated payment, atomically appends linked billing_allocation_reversals + student_credit_ledger deposits.
 * - Original billing, billing_items, payments, and payment_allocations rows are NEVER overwritten or deleted.
 */
final class BillingCorrectionRequestService
{
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

    public function __construct(private readonly PDO $pdo) {}

    public function submitAmountChange(
        int $billingItemId,
        int $actorId,
        string $actorName,
        string $requestedAmount,
        string $reason,
        string $evidenceReference,
        string $evidenceFileRef,
        string $sourceModule = 'BILLING',
        ?string $sourceReferenceId = null,
        ?string $evidenceContentHash = null
    ): array {
        $reason = trim($reason);
        $evidenceReference = trim($evidenceReference);
        $evidenceFileRef = trim($evidenceFileRef);
        $sourceModule = strtoupper(trim($sourceModule));

        if ($billingItemId <= 0 || $actorId <= 0) {
            throw new BillingCorrectionWorkflowException('CORRECTION_ACTOR_INVALID', 'A valid billing item and Accounting actor are required.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new BillingCorrectionWorkflowException('CORRECTION_REASON_REQUIRED', 'A correction explanation of 1 to 500 characters is required.');
        }
        if ($evidenceReference === '' || mb_strlen($evidenceReference) > 120) {
            throw new BillingCorrectionWorkflowException('CORRECTION_EVIDENCE_REFERENCE_REQUIRED', 'A supporting reference number is required for OR-03 corrections.');
        }
        if ($evidenceFileRef === '' || mb_strlen($evidenceFileRef) > 255) {
            throw new BillingCorrectionWorkflowException('CORRECTION_EVIDENCE_DOCUMENT_REQUIRED', 'A private supporting evidence document reference is required for OR-03 corrections.');
        }
        if (!in_array($sourceModule, ['BILLING', 'LEDGER', 'PAYMENT_CONCERN'], true)) {
            throw new BillingCorrectionWorkflowException('CORRECTION_SOURCE_INVALID', 'Invalid correction source module.');
        }
        if ($evidenceContentHash !== null && $evidenceContentHash !== '' && !preg_match('/^[a-f0-9]{64}$/i', $evidenceContentHash)) {
            throw new BillingCorrectionWorkflowException('CORRECTION_EVIDENCE_HASH_INVALID', 'Evidence content hash must be a valid SHA-256 hex digest.');
        }

        try {
            $requestedMoney = PaymentMoney::fromDecimalString(trim($requestedAmount), self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new BillingCorrectionWorkflowException('CORRECTION_AMOUNT_INVALID', 'Enter a non-negative amount with up to two decimal places.');
        }
        $requestedCentavos = $requestedMoney->toCentavos();
        $requestedDecimal = $requestedMoney->toDecimalString();

        $this->pdo->beginTransaction();
        try {
            $snapshot = $this->itemSnapshot($billingItemId, true);
            if (!$snapshot) {
                throw new BillingCorrectionWorkflowException('BILLING_ITEM_NOT_FOUND', 'Billing item was not found.', 404);
            }

            $currentEffective = (int)$snapshot['effective_amount_centavos'];
            $netAllocated = (int)$snapshot['net_allocated_centavos'];
            $creditApplied = (int)$snapshot['credit_applications_centavos'];

            if ($requestedCentavos === $currentEffective) {
                throw new BillingCorrectionWorkflowException('CORRECTION_NO_CHANGE', 'The proposed amount equals the current effective billing amount.');
            }
            if ($creditApplied > 0 && $requestedCentavos < $creditApplied) {
                throw new BillingCorrectionWorkflowException('CORRECTION_BELOW_APPLIED_CREDIT', 'Proposed amount cannot fall below already-applied student credit without reversing the credit application first.', 409);
            }

            $open = $this->pdo->prepare("SELECT correction_request_id FROM billing_correction_requests WHERE billing_item_id = ? AND status IN ('PendingManagerReview','ApprovedPendingPosting') LIMIT 1");
            $open->execute([$billingItemId]);
            if ($open->fetchColumn()) {
                throw new BillingCorrectionWorkflowException('CORRECTION_ALREADY_OPEN', 'This billing item already has an open or approved-pending-posting correction request.', 409);
            }

            $deltaCentavos = $requestedCentavos - $currentEffective;
            $deltaDecimal = ($deltaCentavos < 0 ? '-' : '') . PaymentMoney::fromCentavos(abs($deltaCentavos), self::MAX_CENTAVOS)->toDecimalString();
            $projectedCreditTransfer = max(0, $netAllocated - max(0, $requestedCentavos - $creditApplied));
            $projectedNetAllocated = $netAllocated - $projectedCreditTransfer;
            $projectedOutstanding = max(0, $requestedCentavos - $projectedNetAllocated - $creditApplied);

            $after = [
                'effective_amount_centavos' => $requestedCentavos,
                'effective_amount' => $requestedDecimal,
                'adjustment_type' => $deltaCentavos > 0 ? 'DEBIT' : 'CREDIT',
                'adjustment_amount_centavos' => abs($deltaCentavos),
                'adjustment_amount' => PaymentMoney::fromCentavos(abs($deltaCentavos), self::MAX_CENTAVOS)->toDecimalString(),
                'projected_allocation_reversal_centavos' => $projectedCreditTransfer,
                'projected_allocation_reversal' => PaymentMoney::fromCentavos($projectedCreditTransfer, self::MAX_CENTAVOS)->toDecimalString(),
                'projected_student_credit_deposit_centavos' => $projectedCreditTransfer,
                'projected_student_credit_deposit' => PaymentMoney::fromCentavos($projectedCreditTransfer, self::MAX_CENTAVOS)->toDecimalString(),
                'projected_outstanding_centavos' => $projectedOutstanding,
                'projected_outstanding' => PaymentMoney::fromCentavos($projectedOutstanding, self::MAX_CENTAVOS)->toDecimalString(),
            ];

            $correlationId = self::uuidV4();
            $correctionType = $sourceModule === 'PAYMENT_CONCERN' ? 'PAYMENT_CONCERN_POSTED_CORRECTION' : 'AMOUNT_CHANGE';
            $actorLabel = mb_substr(trim($actorName) ?: 'User #' . $actorId, 0, 255);

            $insert = $this->pdo->prepare(
                "INSERT INTO billing_correction_requests (
                    billing_item_id, billing_id, student_id, correction_type, source_module, source_reference_id,
                    fee_name_snapshot, original_amount, original_paid_amount, original_remaining_amount, original_item_status,
                    requested_amount, requested_delta, reason, evidence_reference, evidence_file_ref, evidence_content_hash,
                    before_snapshot, requested_after_snapshot, correlation_id, status, requested_by, requested_by_name
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PendingManagerReview', ?, ?)"
            );
            $insert->execute([
                $billingItemId,
                $snapshot['billing_id'],
                $snapshot['student_id'],
                $correctionType,
                $sourceModule,
                $sourceReferenceId !== null && trim($sourceReferenceId) !== '' ? trim($sourceReferenceId) : null,
                $snapshot['fee_name'],
                $snapshot['effective_amount'],
                $snapshot['net_allocated'],
                $snapshot['outstanding'],
                $snapshot['status'],
                $requestedDecimal,
                $deltaDecimal,
                $reason,
                $evidenceReference,
                $evidenceFileRef,
                $evidenceContentHash !== null && $evidenceContentHash !== '' ? strtolower($evidenceContentHash) : null,
                json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $correlationId,
                $actorId,
                $actorLabel,
            ]);
            $requestId = (int)$this->pdo->lastInsertId();
            $this->appendEvent(
                $requestId,
                'SUBMITTED',
                null,
                [
                    'status' => 'PendingManagerReview',
                    'requested_amount' => $requestedDecimal,
                    'requested_delta' => $deltaDecimal,
                    'evidence_reference' => $evidenceReference,
                    'source_module' => $sourceModule,
                ],
                $reason,
                $actorId,
                $actorLabel,
                $correlationId
            );
            $result = $this->detail($requestId);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof BillingCorrectionWorkflowException) throw $e;
            throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_FAILED', 'Correction request could not be saved. No financial record was changed.', 500, $e);
        }
    }

    /**
     * Independent Accounting Manager decision (zero monetary threshold; Maker != Checker).
     * Approval transitions PendingManagerReview -> ApprovedPendingPosting (decision only; zero balance mutation).
     */
    public function decide(int $requestId, int $managerId, string $managerName, string $decision, string $decisionReason): array
    {
        $decision = strtolower(trim($decision));
        $decisionReason = trim($decisionReason);
        if ($requestId <= 0 || $managerId <= 0) {
            throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_ACTOR_INVALID', 'A valid request and Accounting Manager are required.');
        }
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_INVALID', 'Choose approve or reject.');
        }
        if ($decisionReason === '' || mb_strlen($decisionReason) > 500) {
            throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_REASON_REQUIRED', 'A Manager decision reason of 1 to 500 characters is required.');
        }

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $q = $this->pdo->prepare('SELECT * FROM billing_correction_requests WHERE correction_request_id = ?' . $lock);
            $q->execute([$requestId]);
            $request = $q->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_FOUND', 'Correction request was not found.', 404);
            }
            if ((int)$request['requested_by'] === $managerId) {
                throw new BillingCorrectionWorkflowException('CORRECTION_MAKER_CANNOT_APPROVE', 'Maker-Checker violation: the requester cannot decide their own correction request.', 403);
            }
            if ($request['status'] !== 'PendingManagerReview') {
                throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_PENDING', 'Only a pending correction request can be decided.', 409);
            }

            $current = $this->itemSnapshot((int)$request['billing_item_id'], true);
            $original = json_decode((string)$request['before_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $managerLabel = mb_substr(trim($managerName) ?: 'User #' . $managerId, 0, 255);

            if (!$current || !$this->sameFinancialSnapshot($original, $current)) {
                $this->pdo->prepare("UPDATE billing_correction_requests SET status='Stale', approved_by=?, approved_by_name=?, decision_reason=?, decided_at=CURRENT_TIMESTAMP WHERE correction_request_id=? AND status='PendingManagerReview'")
                    ->execute([$managerId, $managerLabel, $decisionReason, $requestId]);
                $this->appendEvent($requestId, 'STALE', ['status' => 'PendingManagerReview'], ['status' => 'Stale'], $decisionReason, $managerId, $managerLabel, self::uuidV4());
                $result = $this->detail($requestId);
                $this->pdo->commit();
                return $result;
            }

            if ($decision === 'approve') {
                $intent = $this->pdo->prepare(
                    "INSERT INTO billing_adjustment_intents (
                        correction_request_id, billing_item_id, billing_id, student_id,
                        original_amount, requested_amount, adjustment_delta, posting_status, posting_block_reason
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, 'AwaitingLedgerIntegration', ?)"
                );
                $intent->execute([
                    $requestId,
                    $request['billing_item_id'],
                    $request['billing_id'],
                    $request['student_id'],
                    $request['original_amount'],
                    $request['requested_amount'],
                    $request['requested_delta'],
                    'Approved by Accounting Manager; ready for atomic compensating adjustment posting.',
                ]);
                $status = 'ApprovedPendingPosting';
                $event = 'APPROVED_PENDING_POSTING';
            } else {
                $status = 'Rejected';
                $event = 'REJECTED';
            }

            $update = $this->pdo->prepare("UPDATE billing_correction_requests SET status=?, approved_by=?, approved_by_name=?, decision_reason=?, decided_at=CURRENT_TIMESTAMP WHERE correction_request_id=? AND status='PendingManagerReview'");
            $update->execute([$status, $managerId, $managerLabel, $decisionReason, $requestId]);
            if ($update->rowCount() !== 1) {
                throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_CONFLICT', 'The request changed before the decision was saved.', 409);
            }
            $this->appendEvent($requestId, $event, ['status' => 'PendingManagerReview'], ['status' => $status], $decisionReason, $managerId, $managerLabel, self::uuidV4());
            $result = $this->detail($requestId);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof BillingCorrectionWorkflowException) throw $e;
            throw new BillingCorrectionWorkflowException('CORRECTION_DECISION_FAILED', 'Manager decision could not be saved.', 500, $e);
        }
    }

    /**
     * OR-03 §6.3 Atomic, Idempotent Compensating Adjustment Posting.
     *
     * Appends immutable billing_adjustments (DEBIT or CREDIT) and, when a CREDIT reduces effective billing
     * below net valid allocated payment, atomically appends linked billing_allocation_reversals +
     * student_credit_ledger CREDIT_DEPOSIT rows in the exact same transaction.
     * Original billing_items and payment_allocations rows are NEVER modified.
     */
    public function postApprovedAdjustment(int $requestId, int $posterId, string $posterName): array
    {
        if ($requestId <= 0 || $posterId <= 0) {
            throw new BillingCorrectionWorkflowException('CORRECTION_POST_ACTOR_INVALID', 'A valid request and actor are required to post.');
        }

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $q = $this->pdo->prepare('SELECT * FROM billing_correction_requests WHERE correction_request_id = ?' . $lock);
            $q->execute([$requestId]);
            $request = $q->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_FOUND', 'Correction request was not found.', 404);
            }

            // Idempotent replay: already Posted returns the committed adjustment with zero duplicate entries.
            if ($request['status'] === 'Posted') {
                $detail = $this->detail($requestId);
                $this->pdo->commit();
                $detail['replayed'] = true;
                return $detail;
            }
            if ($request['status'] !== 'ApprovedPendingPosting') {
                throw new BillingCorrectionWorkflowException('CORRECTION_NOT_APPROVED', 'Only an ApprovedPendingPosting request can be posted.', 409);
            }
            if ($request['approved_by'] === null || (int)$request['approved_by'] <= 0 || (int)$request['approved_by'] === (int)$request['requested_by']) {
                throw new BillingCorrectionWorkflowException('CORRECTION_MAKER_CANNOT_APPROVE', 'Independent Accounting Manager approval is required before posting.', 403);
            }

            $iq = $this->pdo->prepare('SELECT * FROM billing_adjustment_intents WHERE correction_request_id = ?' . $lock);
            $iq->execute([$requestId]);
            $intent = $iq->fetch(PDO::FETCH_ASSOC);
            if (!$intent) {
                throw new BillingCorrectionWorkflowException('CORRECTION_INTENT_MISSING', 'Adjustment intent record is missing.', 409);
            }

            $current = $this->itemSnapshot((int)$request['billing_item_id'], true);
            $original = json_decode((string)$request['before_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $posterLabel = mb_substr(trim($posterName) ?: 'User #' . $posterId, 0, 255);

            if (!$current || !$this->sameFinancialSnapshot($original, $current)) {
                $this->pdo->prepare("UPDATE billing_correction_requests SET status='PostingFailed' WHERE correction_request_id=?")->execute([$requestId]);
                $this->pdo->prepare("UPDATE billing_adjustment_intents SET posting_status='PostingFailed', posting_block_reason=? WHERE correction_request_id=?")
                    ->execute(['Target financial snapshot changed after Manager approval; submit a fresh request.', $requestId]);
                $this->appendEvent($requestId, 'POSTING_FAILED', ['status' => 'ApprovedPendingPosting'], ['status' => 'PostingFailed'], 'Target snapshot changed prior to posting.', $posterId, $posterLabel, self::uuidV4());
                $this->pdo->commit();
                throw new BillingCorrectionWorkflowException('CORRECTION_POSTING_STALE', 'Target billing item or allocation changed after approval. No adjustment was posted.', 409);
            }

            $currentEffective = (int)$current['effective_amount_centavos'];
            $netAllocated = (int)$current['net_allocated_centavos'];
            $creditApplied = (int)$current['credit_applications_centavos'];
            $requestedCentavos = PaymentMoney::fromDecimalString((string)$request['requested_amount'], self::MAX_CENTAVOS)->toCentavos();
            $deltaCentavos = $requestedCentavos - $currentEffective;

            if ($deltaCentavos === 0) {
                throw new BillingCorrectionWorkflowException('CORRECTION_NO_CHANGE', 'No financial delta to post.', 409);
            }

            $adjustmentType = $deltaCentavos > 0 ? 'DEBIT' : 'CREDIT';
            $adjAmountCentavos = abs($deltaCentavos);
            $adjAmountDecimal = PaymentMoney::fromCentavos($adjAmountCentavos, self::MAX_CENTAVOS)->toDecimalString();
            $postingGroupKey = hash('sha256', "or03:req:{$requestId}:item:{$request['billing_item_id']}:eff:{$currentEffective}:target:{$requestedCentavos}");
            $businessRef = 'OR03-ADJ-' . $requestId;
            $cid = self::uuidV4();

            // Insert immutable compensating adjustment (NEVER updates billing_items.amount).
            $insAdj = $this->pdo->prepare(
                'INSERT INTO billing_adjustments (
                    posting_group_key, correction_request_id, billing_item_id, billing_id, student_id,
                    adjustment_type, amount, business_reference, evidence_reference, reason,
                    requested_by, approved_by, posted_by, correlation_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insAdj->execute([
                $postingGroupKey,
                $requestId,
                $request['billing_item_id'],
                $request['billing_id'],
                $request['student_id'],
                $adjustmentType,
                $adjAmountDecimal,
                $businessRef,
                (string)$request['evidence_reference'],
                (string)$request['reason'],
                (int)$request['requested_by'],
                (int)$request['approved_by'],
                $posterId,
                $cid,
            ]);
            $adjustmentId = (int)$this->pdo->lastInsertId();

            // If a CREDIT adjustment reduces effective billing below net valid allocated payment,
            // atomically transfer the exact excess via linked allocation reversal + Student Credit deposit.
            $creditTransferredCentavos = 0;
            if ($adjustmentType === 'CREDIT') {
                $allowedPaidAfter = max(0, $requestedCentavos - $creditApplied);
                if ($netAllocated > $allowedPaidAfter) {
                    $creditTransferredCentavos = $netAllocated - $allowedPaidAfter;
                    $transferDecimal = PaymentMoney::fromCentavos($creditTransferredCentavos, self::MAX_CENTAVOS)->toDecimalString();
                    $revReason = "OR-03 excess payment transfer to Student Credit ({$businessRef}): " . (string)$request['reason'];
                    $revReason = mb_substr($revReason, 0, 500);

                    $this->pdo->prepare(
                        'INSERT INTO billing_allocation_reversals (
                            posting_group_key, adjustment_id, billing_item_id, billing_id, student_id,
                            payment_allocation_id, reversed_amount, reason, correlation_id
                        ) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?)'
                    )->execute([
                        $postingGroupKey,
                        $adjustmentId,
                        $request['billing_item_id'],
                        $request['billing_id'],
                        $request['student_id'],
                        $transferDecimal,
                        $revReason,
                        $cid,
                    ]);

                    $creditService = new StudentCreditLedgerService($this->pdo);
                    $creditService->recordDeposit(
                        (int)$request['student_id'],
                        $creditTransferredCentavos,
                        'OR03_ADJUSTMENT',
                        $businessRef,
                        $revReason,
                        $posterId,
                        'or03-credit:' . $postingGroupKey,
                        [
                            'source_billing_id' => (int)$request['billing_id'],
                            'source_billing_item_id' => (int)$request['billing_item_id'],
                            'source_adjustment_id' => $adjustmentId,
                            'approved_by' => (int)$request['approved_by'],
                        ],
                        $cid
                    );
                }
            }

            $this->pdo->prepare(
                "UPDATE billing_adjustment_intents
                 SET posting_status='Posted', posting_block_reason='Posted atomically to compensating adjustment ledger.', posting_group_key=?, posted_at=CURRENT_TIMESTAMP
                 WHERE correction_request_id=?"
            )->execute([$postingGroupKey, $requestId]);

            $this->pdo->prepare(
                "UPDATE billing_correction_requests SET status='Posted', posted_at=CURRENT_TIMESTAMP WHERE correction_request_id=? AND status='ApprovedPendingPosting'"
            )->execute([$requestId]);

            $this->appendEvent(
                $requestId,
                'POSTED',
                ['status' => 'ApprovedPendingPosting'],
                [
                    'status' => 'Posted',
                    'adjustment_id' => $adjustmentId,
                    'adjustment_type' => $adjustmentType,
                    'amount' => $adjAmountDecimal,
                    'posting_group_key' => $postingGroupKey,
                    'student_credit_transferred' => PaymentMoney::fromCentavos($creditTransferredCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                ],
                'Atomic OR-03 compensating adjustment posted.',
                $posterId,
                $posterLabel,
                $cid
            );

            $detail = $this->detail($requestId);
            $this->pdo->commit();
            $detail['replayed'] = false;
            return $detail;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof BillingCorrectionWorkflowException) throw $e;
            throw new BillingCorrectionWorkflowException('CORRECTION_POST_FAILED', 'Compensating adjustment could not be posted. No financial changes were committed.', 500, $e);
        }
    }

    /** Convenience method for Manager UI: approve (-> ApprovedPendingPosting) and immediately post atomically (-> Posted). */
    public function decideAndPost(int $requestId, int $managerId, string $managerName, string $decision, string $decisionReason): array
    {
        $decided = $this->decide($requestId, $managerId, $managerName, $decision, $decisionReason);
        if ($decided['status'] === 'ApprovedPendingPosting') {
            return $this->postApprovedAdjustment($requestId, $managerId, $managerName);
        }
        return $decided;
    }

    public function listPending(int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $q = $this->pdo->query(
            "SELECT r.*, s.student_number, s.full_name
             FROM billing_correction_requests r
             JOIN students s ON s.student_id = r.student_id
             WHERE r.status IN ('PendingManagerReview','ApprovedPendingPosting')
             ORDER BY r.created_at, r.correction_request_id
             LIMIT " . $limit
        );
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listRecentDecisions(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $q = $this->pdo->query(
            "SELECT r.*, s.student_number, s.full_name
             FROM billing_correction_requests r
             JOIN students s ON s.student_id = r.student_id
             WHERE r.status IN ('ApprovedPendingPosting','Posted','Rejected')
             ORDER BY COALESCE(r.decided_at, r.created_at) DESC, r.correction_request_id DESC
             LIMIT " . $limit
        );
        return $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public function detail(int $requestId): array
    {
        $q = $this->pdo->prepare('SELECT * FROM billing_correction_requests WHERE correction_request_id = ?');
        $q->execute([$requestId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new BillingCorrectionWorkflowException('CORRECTION_REQUEST_NOT_FOUND', 'Correction request was not found.', 404);
        }
        $intent = $this->pdo->prepare('SELECT * FROM billing_adjustment_intents WHERE correction_request_id = ?');
        $intent->execute([$requestId]);
        $row['adjustment_intent'] = $intent->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($this->tableExists('billing_adjustments')) {
            $adj = $this->pdo->prepare('SELECT * FROM billing_adjustments WHERE correction_request_id = ? ORDER BY adjustment_id ASC');
            $adj->execute([$requestId]);
            $row['posted_adjustments'] = $adj->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $row['posted_adjustments'] = [];
        }
        return $row;
    }

    /**
     * Exact integer-centavo snapshot of target billing item, including prior posted adjustments & allocation reversals.
     */
    private function itemSnapshot(int $billingItemId, bool $lock): ?array
    {
        if ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            // Canonical global lock order: students -> billing -> billing_items (ORDER BY billing_item_id)
            // Eliminates inverted-order deadlocks with PaymentAllocationService and StudentCreditRequestService.
            $lookup = $this->pdo->prepare(
                'SELECT bi.billing_id, b.student_id
                 FROM billing_items bi
                 JOIN billing b ON b.billing_id = bi.billing_id
                 WHERE bi.billing_item_id = ?
                 LIMIT 1'
            );
            $lookup->execute([$billingItemId]);
            $ids = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$ids) {
                return null;
            }
            $sLock = $this->pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
            $sLock->execute([(int) $ids['student_id']]);
            $bLock = $this->pdo->prepare('SELECT billing_id FROM billing WHERE billing_id = ? FOR UPDATE');
            $bLock->execute([(int) $ids['billing_id']]);
            $iLock = $this->pdo->prepare('SELECT billing_item_id FROM billing_items WHERE billing_id = ? ORDER BY billing_item_id ASC FOR UPDATE');
            $iLock->execute([(int) $ids['billing_id']]);
            $iLock->fetchAll(PDO::FETCH_COLUMN);
        }

        $sql = 'SELECT bi.billing_item_id, bi.billing_id, b.student_id, bi.fee_name, bi.amount, bi.paid_amount, bi.remaining_amount, bi.status, b.academic_year, b.semester
                FROM billing_items bi
                JOIN billing b ON b.billing_id = bi.billing_id
                WHERE bi.billing_item_id = ?';
        $q = $this->pdo->prepare($sql);
        $q->execute([$billingItemId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $origCentavos = PaymentMoney::fromDecimalString((string)$row['amount'], self::MAX_CENTAVOS)->toCentavos();
        if ($origCentavos <= 0) {
            throw new BillingCorrectionWorkflowException('CORRECTION_TARGET_INCONSISTENT', 'Original billing item amount must be positive.', 409);
        }

        // Compute prior posted Debit/Credit adjustments on this item.
        $debitCentavos = 0;
        $creditCentavos = 0;
        if ($this->tableExists('billing_adjustments')) {
            $aq = $this->pdo->prepare('SELECT adjustment_type, amount FROM billing_adjustments WHERE billing_item_id = ?');
            $aq->execute([$billingItemId]);
            foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $c = PaymentMoney::fromDecimalString((string)$a['amount'], self::MAX_CENTAVOS)->toCentavos();
                if ($a['adjustment_type'] === 'DEBIT') $debitCentavos += $c;
                else $creditCentavos += $c;
            }
        }
        $effectiveCentavos = max(0, $origCentavos + $debitCentavos - $creditCentavos);

        // Compute valid official allocated payments minus posted allocation reversals.
        $validAllocCentavos = 0;
        if ($this->tableExists('payment_allocations') && $this->tableExists('payments')) {
            $official = PaymentReportingScope::officialCondition('p');
            $pq = $this->pdo->prepare("SELECT pa.allocated_amount FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE pa.billing_item_id = ? AND {$official}");
            $pq->execute([$billingItemId]);
            foreach ($pq->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                $validAllocCentavos += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
            }
        } else {
            // Fallback for minimal SQLite unit schemas without payment_allocations table.
            $validAllocCentavos = PaymentMoney::fromDecimalString((string)$row['paid_amount'], self::MAX_CENTAVOS)->toCentavos();
        }

        $reversedCentavos = 0;
        if ($this->tableExists('billing_allocation_reversals')) {
            $rq = $this->pdo->prepare('SELECT reversed_amount FROM billing_allocation_reversals WHERE billing_item_id = ?');
            $rq->execute([$billingItemId]);
            foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                $reversedCentavos += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
            }
        }
        $netAllocatedCentavos = max(0, $validAllocCentavos - $reversedCentavos);

        $creditAppliedCentavos = 0;
        if ($this->tableExists('student_credit_ledger')) {
            $cq = $this->pdo->prepare("SELECT amount FROM student_credit_ledger WHERE entry_type = 'CREDIT_APPLICATION' AND applied_billing_item_id = ?");
            $cq->execute([$billingItemId]);
            foreach ($cq->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                $creditAppliedCentavos += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
            }
        }

        $outstandingCentavos = max(0, $effectiveCentavos - $netAllocatedCentavos - $creditAppliedCentavos);
        $status = $outstandingCentavos === 0 ? 'Paid' : (($netAllocatedCentavos + $creditAppliedCentavos) > 0 ? 'Partial' : 'Unpaid');

        return [
            'billing_item_id' => (int)$row['billing_item_id'],
            'billing_id' => (int)$row['billing_id'],
            'student_id' => (int)$row['student_id'],
            'fee_name' => (string)$row['fee_name'],
            'academic_year' => (string)$row['academic_year'],
            'semester' => (string)$row['semester'],
            'original_amount_centavos' => $origCentavos,
            'original_amount' => PaymentMoney::fromCentavos($origCentavos, self::MAX_CENTAVOS)->toDecimalString(),
            'debit_adjustments_centavos' => $debitCentavos,
            'credit_adjustments_centavos' => $creditCentavos,
            'effective_amount_centavos' => $effectiveCentavos,
            'effective_amount' => PaymentMoney::fromCentavos($effectiveCentavos, self::MAX_CENTAVOS)->toDecimalString(),
            'net_allocated_centavos' => $netAllocatedCentavos,
            'net_allocated' => PaymentMoney::fromCentavos($netAllocatedCentavos, self::MAX_CENTAVOS)->toDecimalString(),
            'credit_applications_centavos' => $creditAppliedCentavos,
            'outstanding_centavos' => $outstandingCentavos,
            'outstanding' => PaymentMoney::fromCentavos($outstandingCentavos, self::MAX_CENTAVOS)->toDecimalString(),
            'status' => $status,
        ];
    }

    private function sameFinancialSnapshot(array $before, array $current): bool
    {
        foreach ([
            'billing_item_id', 'billing_id', 'student_id', 'fee_name', 'academic_year', 'semester',
            'original_amount_centavos', 'debit_adjustments_centavos', 'credit_adjustments_centavos',
            'effective_amount_centavos', 'net_allocated_centavos', 'credit_applications_centavos', 'status',
        ] as $key) {
            if (!array_key_exists($key, $before) || !array_key_exists($key, $current)) return false;
            if ((string)$before[$key] !== (string)$current[$key]) return false;
        }
        return true;
    }

    private function tableExists(string $table): bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $q = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $q->execute([$table]);
            return (bool)$q->fetchColumn();
        }
        $q = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $q->execute([$table]);
        return (bool)$q->fetchColumn();
    }

    private function appendEvent(int $requestId, string $eventType, ?array $before, array $after, string $reason, int $actorId, string $actorName, string $correlationId): void
    {
        $q = $this->pdo->prepare('INSERT INTO billing_correction_request_events (correction_request_id, event_type, before_state, after_state, reason, actor_user_id, actor_user_name, correlation_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([
            $requestId,
            $eventType,
            $before ? json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $reason,
            $actorId,
            mb_substr(trim($actorName) ?: 'User #' . $actorId, 0, 255),
            $correlationId,
        ]);
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
