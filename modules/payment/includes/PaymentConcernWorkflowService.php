<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/PaymentAllocationService.php';
require_once __DIR__ . '/PaymentNotificationService.php';
require_once __DIR__ . '/BillingCorrectionRequestService.php';
require_once __DIR__ . '/PaymentConcernAvailabilityService.php';
require_once __DIR__ . '/PaymentConcernBankMatchingService.php';
require_once __DIR__ . '/ledger/InProcessPaymentLedger.php';

/**
 * Phase 3B: Authoritative Payment Concern Workflow Service.
 *
 * Implements docs/sms2-payment-concern-specification.md (v1.1):
 * - Exact 7 concern categories & 7 workflow statuses with server-side transition enforcement.
 * - Distinct HelloMoney vs optional AUB bank references; strict separation of student-claimed
 *   vs Accounting-verified fields.
 * - Manual Scan Only OCR (zero auto-scan on upload; OCR never populates verified fields).
 * - Allow + Flag duplicate HelloMoney reference linking.
 * - Workload-based automatic assignment & Unassigned Queue FIFO wakeup.
 * - 3-business-day SLA clock with pause/resume on Waiting for Student & Waiting for Bank Verification.
 * - Option A Approval Boundary:
 *   - Apply to Billing (unposted bank-verified payment) posts via InProcessPaymentLedger (CONCERN, key concern:{id})
 *     without requiring second-person approval.
 *   - Financial Correction on already-posted records delegates to OR-03 BillingCorrectionRequestService
 *     requiring independent Accounting Manager approval (zero threshold, no self-approval).
 * - Append-only chronological timeline, resolution guards, and controlled reopening preserving prior resolution.
 */
final class PaymentConcernWorkflowException extends RuntimeException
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

final class PaymentConcernWorkflowService
{
    private const MAX_CENTAVOS = 999999999999;

    /** @var list<string> */
    public const CATEGORIES = [
        'Payment Not Reflected',
        'Incorrect Payment Amount',
        'Duplicate Payment',
        'Incorrect Payment Allocation',
        'Missing or Invalid Payment Reference',
        'Bank Transfer Verification',
        'Other Payment-Related Concerns',
    ];

    /**
     * Categories where a student may not possess a HelloMoney / online payment reference
     * at submission time (e.g., lost reference slip, allocation inquiry, general inquiry).
     *
     * @var list<string>
     */
    public const OPTIONAL_REF_CATEGORIES = [
        'Missing or Invalid Payment Reference',
        'Incorrect Payment Allocation',
        'Other Payment-Related Concerns',
    ];

    /** @var list<string> */
    public const STATUSES = [
        'Submitted',
        'Under Review',
        'Waiting for Student',
        'Waiting for Bank Verification',
        'Needs Manual Verification',
        'Resolved',
        'Rejected',
    ];

    private readonly PaymentConcernAvailabilityService $availabilityService;
    private readonly PaymentConcernBankMatchingService $bankMatchingService;

    public function __construct(private readonly PDO $pdo)
    {
        $this->availabilityService = new PaymentConcernAvailabilityService($pdo);
        $this->bankMatchingService = new PaymentConcernBankMatchingService($pdo);
    }

    /**
     * Student submission of a Payment Concern.
     * Student number is sourced from the authenticated student record (never client-editable).
     * OCR is strictly Manual Scan Only (initial ocr_status = 'Not Scanned').
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function submitConcern(
        int $studentId,
        string $authenticatedStudentNumber,
        array $payload,
        ?string $nowIso = null
    ): array {
        if ($studentId <= 0 || trim($authenticatedStudentNumber) === '') {
            throw new PaymentConcernWorkflowException('INVALID_STUDENT_CONTEXT', 'Authenticated student account context is required.', 400);
        }

        $category = trim((string) ($payload['concern_category'] ?? ''));
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new PaymentConcernWorkflowException('INVALID_CATEGORY', 'Select one of the 7 supported payment concern categories.');
        }

        $hmRef = strtoupper(trim((string) ($payload['hellomoney_reference'] ?? '')));
        $refIsOptional = in_array($category, self::OPTIONAL_REF_CATEGORIES, true);
        if ((!$refIsOptional && $hmRef === '') || mb_strlen($hmRef) > 120) {
            throw new PaymentConcernWorkflowException(
                'HELLOMONEY_REF_REQUIRED',
                $hmRef === ''
                    ? 'HelloMoney reference number is required for this concern category (max 120 characters).'
                    : 'HelloMoney reference number must not exceed 120 characters.'
            );
        }

        $claimedAubRef = strtoupper(trim((string) ($payload['aub_reference'] ?? '')));
        if ($claimedAubRef === '') {
            $claimedAubRef = null;
        } elseif (mb_strlen($claimedAubRef) > 120) {
            throw new PaymentConcernWorkflowException('AUB_REF_TOO_LONG', 'Optional AUB bank reference must not exceed 120 characters.');
        }

        $claimedDate = trim((string) ($payload['payment_date'] ?? ''));
        if (!preg_match('/^20\d{2}-\d{2}-\d{2}$/', $claimedDate)) {
            throw new PaymentConcernWorkflowException('INVALID_PAYMENT_DATE', 'A valid claimed payment date (YYYY-MM-DD) is required.');
        }

        $claimedAmountInput = trim((string) ($payload['claimed_amount'] ?? ''));
        try {
            $claimedMoney = PaymentMoney::fromDecimalString($claimedAmountInput, self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new PaymentConcernWorkflowException('INVALID_CLAIMED_AMOUNT', 'Enter a valid claimed payment amount with up to two decimal places.');
        }
        if ($claimedMoney->toCentavos() <= 0) {
            throw new PaymentConcernWorkflowException('INVALID_CLAIMED_AMOUNT', 'Claimed payment amount must be greater than zero.');
        }

        $description = trim((string) ($payload['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 2000) {
            throw new PaymentConcernWorkflowException('DESCRIPTION_REQUIRED', 'Concern description is required (1-2000 characters).');
        }

        $receiptPath = trim((string) ($payload['receipt_path'] ?? ''));
        $hasProof = $receiptPath !== '' ? 1 : 0;
        $requiresBankVerification = array_key_exists('requires_bank_verification', $payload)
            ? ((bool) $payload['requires_bank_verification'] ? 1 : 0)
            : 1;
        $requiresFinancialAction = !empty($payload['requires_financial_action']) ? 1 : 0;

        $nowDt = $this->parseManilaDateTime($nowIso);
        $nowStr = $nowDt->format('Y-m-d H:i:s');
        $slaDueStr = self::addBusinessDays($nowDt, 3)->format('Y-m-d H:i:s');

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $sStmt = $this->pdo->prepare('SELECT student_id, student_number FROM students WHERE student_id = ? LIMIT 1');
            $sStmt->execute([$studentId]);
            $student = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$student) {
                throw new PaymentConcernWorkflowException('STUDENT_NOT_FOUND', 'Student record was not found.', 404);
            }
            $canonicalStudentNumber = trim((string) $student['student_number']);

            // Base payment_concerns row: strictly Manual Scan Only (ocr_status = 'Not Scanned')
            $baseRemarks = '[' . $category . '] ' . $description;
            $this->pdo->prepare(
                "INSERT INTO payment_concerns (student_id, payment_id, receipt_path, verification_status, ocr_status, remarks)
                 VALUES (?, NULL, ?, 'Pending', 'Not Scanned', ?)"
            )->execute([$studentId, $receiptPath, $baseRemarks]);
            $concernId = (int) $this->pdo->lastInsertId();

            // Duplicate HelloMoney reference detection (Allow + Flag; skip when reference is blank on optional-ref categories)
            $existingDupIds = [];
            $isDuplicateFlagged = 0;
            if ($hmRef !== '') {
                $dupStmt = $this->pdo->prepare(
                    "SELECT concern_id
                     FROM payment_concern_workflows
                     WHERE UPPER(TRIM(hellomoney_reference)) = ?
                     ORDER BY concern_id ASC"
                );
                $dupStmt->execute([$hmRef]);
                $existingDupIds = array_map('intval', $dupStmt->fetchAll(PDO::FETCH_COLUMN));
                $isDuplicateFlagged = count($existingDupIds) > 0 ? 1 : 0;
            }

            // Workload-based automatic assignment
            $assignee = $this->availabilityService->pickAutomaticAssignee();
            $assignedStaffId = $assignee !== null ? $assignee['staff_user_id'] : null;
            $initialStatus = $assignee !== null ? 'Under Review' : 'Submitted';
            $queuedAt = $assignee === null ? $nowStr : null;

            $this->pdo->prepare(
                "INSERT INTO payment_concern_workflows (
                    concern_id, student_number_snapshot, concern_category,
                    hellomoney_reference, claimed_aub_reference, claimed_payment_date, claimed_amount,
                    concern_description, has_proof_attachment,
                    workflow_status, assigned_staff_id, queued_at, is_duplicate_flagged,
                    requires_bank_verification, requires_financial_action
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $concernId,
                $canonicalStudentNumber,
                $category,
                $hmRef,
                $claimedAubRef,
                $claimedDate,
                $claimedMoney->toDecimalString(),
                $description,
                $hasProof,
                $initialStatus,
                $assignedStaffId,
                $queuedAt,
                $isDuplicateFlagged,
                $requiresBankVerification,
                $requiresFinancialAction,
            ]);

            // Link duplicate HelloMoney reference concerns without rejecting or deleting either
            if ($isDuplicateFlagged === 1) {
                $linkStmt = $this->pdo->prepare(
                    "INSERT IGNORE INTO payment_concern_duplicate_links (concern_id, related_concern_id, shared_hellomoney_reference)
                     VALUES (?, ?, ?)"
                );
                $flagExisting = $this->pdo->prepare('UPDATE payment_concern_workflows SET is_duplicate_flagged = 1 WHERE concern_id = ?');
                foreach ($existingDupIds as $relatedId) {
                    $linkStmt->execute([$concernId, $relatedId, $hmRef]);
                    $linkStmt->execute([$relatedId, $concernId, $hmRef]);
                    $flagExisting->execute([$relatedId]);
                }
            }

            // 3-business-day SLA clock initialization
            $this->pdo->prepare(
                "INSERT INTO payment_concern_sla_tracking (
                    concern_id, target_business_days, started_at, sla_due_at
                 ) VALUES (?, 3, ?, ?)"
            )->execute([$concernId, $nowStr, $slaDueStr]);

            // Append-only assignment record
            $assignmentType = $assignee !== null ? $assignee['assignment_type'] : 'QUEUED_UNASSIGNED';
            $this->pdo->prepare(
                "INSERT INTO payment_concern_assignments (
                    concern_id, previous_handler_id, new_handler_id, assignment_type, assigned_by, reason
                 ) VALUES (?, NULL, ?, ?, NULL, ?)"
            )->execute([
                $concernId,
                $assignedStaffId,
                $assignmentType,
                $assignee !== null
                    ? 'Automatic workload assignment (' . $assignmentType . '; active workload=' . $assignee['active_workload'] . ')'
                    : 'No Accounting Staff currently Available; placed in Unassigned Queue (FIFO)',
            ]);

            // Append-only timeline: submission
            $this->appendTimeline(
                $concernId,
                'CONCERN_SUBMITTED',
                null,
                'student',
                null,
                'Submitted',
                'Student ' . $canonicalStudentNumber . ' submitted concern (' . $category . ') claiming PHP ' . $claimedMoney->toDecimalString() . '. OCR status: Not Scanned (Manual Scan Only).',
                [
                    'category' => $category,
                    'hellomoney_reference' => $hmRef,
                    'claimed_aub_reference' => $claimedAubRef,
                    'claimed_amount' => $claimedMoney->toDecimalString(),
                    'claimed_payment_date' => $claimedDate,
                    'ocr_status' => 'Not Scanned',
                ]
            );

            if ($isDuplicateFlagged === 1) {
                $this->appendTimeline(
                    $concernId,
                    'DUPLICATE_REFERENCE_FLAGGED',
                    null,
                    'system',
                    'Submitted',
                    $initialStatus,
                    'Possible duplicate HelloMoney reference (' . $hmRef . ') detected and linked to concern(s): #' . implode(', #', $existingDupIds) . '.',
                    ['related_concern_ids' => $existingDupIds, 'hellomoney_reference' => $hmRef]
                );
            }

            if ($assignee !== null) {
                $this->appendTimeline(
                    $concernId,
                    'AUTO_ASSIGNED',
                    null,
                    'system',
                    'Submitted',
                    'Under Review',
                    'Automatically assigned to ' . $assignee['staff_name'] . ' (#' . $assignedStaffId . ') via ' . $assignmentType . '.',
                    $assignee
                );
            } else {
                $this->appendTimeline(
                    $concernId,
                    'QUEUED_UNASSIGNED',
                    null,
                    'system',
                    'Submitted',
                    'Submitted',
                    'Placed in Unassigned Queue (FIFO) because no Accounting Staff are currently Available.',
                    ['queued_at' => $queuedAt]
                );
            }

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'concern_id' => $concernId,
                'student_number' => $canonicalStudentNumber,
                'concern_category' => $category,
                'workflow_status' => $initialStatus,
                'ocr_status' => 'Not Scanned',
                'assigned_staff_id' => $assignedStaffId,
                'assignment_type' => $assignmentType,
                'queued_at' => $queuedAt,
                'is_duplicate_flagged' => $isDuplicateFlagged === 1,
                'related_duplicate_concern_ids' => $existingDupIds,
                'sla_due_at' => $slaDueStr,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Records a manual OCR scan or rerun event in the timeline.
     * STRICT GUARD: Never modifies Accounting-verified fields or workflow status!
     *
     * @param array<string,mixed> $ocrResult
     */
    public function recordManualOcrScan(int $concernId, int $actorId, string $actorRole, array $ocrResult, bool $isRerun = false): void
    {
        $exists = $this->pdo->prepare('SELECT workflow_status, ocr_manual_scan_count FROM payment_concern_workflows WHERE concern_id = ? LIMIT 1');
        $exists->execute([$concernId]);
        $row = $exists->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $nowStr = $this->parseManilaDateTime(null)->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            "UPDATE payment_concern_workflows
             SET ocr_manual_scan_count = ocr_manual_scan_count + 1,
                 ocr_last_scanned_at = ?
             WHERE concern_id = ?"
        )->execute([$nowStr, $concernId]);

        $status = (string) $row['workflow_status'];
        $success = !empty($ocrResult['success']);
        $this->appendTimeline(
            $concernId,
            $isRerun ? 'MANUAL_OCR_RERUN' : 'MANUAL_OCR_SCAN',
            $actorId,
            $actorRole,
            $status,
            $status,
            ($isRerun ? 'Manual Google Vision OCR rerun ' : 'Manual Google Vision OCR scan ')
                . ($success ? 'completed (supporting evidence only; verified fields unchanged).' : 'did not complete (manual review available).'),
            [
                'request_id' => $ocrResult['request_id'] ?? null,
                'success' => $success,
                'is_rerun' => $isRerun,
                'review_indicators' => $ocrResult['review_indicators'] ?? [],
                'verified_fields_mutated' => false,
            ]
        );
    }

    public static function recordManualOcrScanIfExists(PDO $pdo, int $concernId, int $actorId, string $actorRole, array $ocrResult, bool $isRerun = false): void
    {
        try {
            $check = $pdo->query("SHOW TABLES LIKE 'payment_concern_workflows'");
            if (!$check || !$check->fetchColumn()) {
                return;
            }
            (new self($pdo))->recordManualOcrScan($concernId, $actorId, $actorRole, $ocrResult, $isRerun);
        } catch (Throwable) {
            // Non-blocking audit hook.
        }
    }

    /**
     * Request additional information or clearer proof from student.
     * Transitions to Waiting for Student and pauses the 3-business-day SLA clock.
     *
     * @return array<string,mixed>
     */
    public function requestInformation(int $concernId, int $actorId, string $actorRole, string $messageToStudent, ?string $nowIso = null): array
    {
        $message = trim($messageToStudent);
        if ($message === '' || mb_strlen($message) > 1000) {
            throw new PaymentConcernWorkflowException('REQUEST_INFO_MESSAGE_REQUIRED', 'A mandatory message to the student (1-1000 characters) is required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $message, $nowDt): array {
            $wf = $this->lockWorkflow($concernId);
            $prev = (string) $wf['workflow_status'];
            $this->assertAllowedTransition($prev, ['Under Review', 'Needs Manual Verification', 'Waiting for Bank Verification'], 'Waiting for Student');

            if ($prev === 'Waiting for Bank Verification') {
                $this->resumeSlaInTx($concernId, $nowDt);
            }
            $this->pauseSlaInTx($concernId, 'WAITING_STUDENT', $nowDt);

            $this->pdo->prepare("UPDATE payment_concern_workflows SET workflow_status = 'Waiting for Student' WHERE concern_id = ?")
                ->execute([$concernId]);
            $this->pdo->prepare("UPDATE payment_concerns SET verification_status = 'On Hold', hold_reason = ?, held_by = ?, held_at = CURRENT_TIMESTAMP WHERE concern_id = ?")
                ->execute(['Waiting for Student: ' . $message, $actorId, $concernId]);

            $this->appendTimeline(
                $concernId,
                'INFORMATION_REQUESTED',
                $actorId,
                $actorRole,
                $prev,
                'Waiting for Student',
                'Requested additional information from student (SLA paused): ' . mb_substr($message, 0, 350),
                ['message_to_student' => $message, 'sla_paused' => true]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prev,
                'workflow_status' => 'Waiting for Student',
                'sla_paused' => true,
                'pause_reason' => 'WAITING_STUDENT',
            ];
        });
    }

    /**
     * Records a student reply while in Waiting for Student, resuming the SLA clock and returning to Under Review.
     *
     * @return array<string,mixed>
     */
    public function recordStudentResponse(int $concernId, int $studentId, string $responseText, ?string $newReceiptPath = null, ?string $nowIso = null): array
    {
        $responseText = trim($responseText);
        if ($responseText === '' || mb_strlen($responseText) > 2000) {
            throw new PaymentConcernWorkflowException('STUDENT_RESPONSE_REQUIRED', 'A student response message is required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        return $this->runInTransaction(function () use ($concernId, $studentId, $responseText, $newReceiptPath, $nowDt): array {
            $wf = $this->lockWorkflow($concernId);
            if ((int) $wf['student_id'] !== $studentId) {
                throw new PaymentConcernWorkflowException('STUDENT_SCOPE_DENIED', 'You can only respond to your own payment concern.', 403);
            }
            $prev = (string) $wf['workflow_status'];
            $this->assertAllowedTransition($prev, ['Waiting for Student'], 'Under Review');

            $slaResumed = $this->resumeSlaInTx($concernId, $nowDt);

            $this->pdo->prepare("UPDATE payment_concern_workflows SET workflow_status = 'Under Review' WHERE concern_id = ?")
                ->execute([$concernId]);
            if ($newReceiptPath !== null && trim($newReceiptPath) !== '') {
                $this->pdo->prepare("UPDATE payment_concerns SET receipt_path = ?, ocr_status = 'Not Scanned' WHERE concern_id = ?")
                    ->execute([trim($newReceiptPath), $concernId]);
                $this->pdo->prepare('UPDATE payment_concern_workflows SET has_proof_attachment = 1 WHERE concern_id = ?')
                    ->execute([$concernId]);
            }

            $this->appendTimeline(
                $concernId,
                'STUDENT_RESPONDED',
                null,
                'student',
                $prev,
                'Under Review',
                'Student responded (SLA resumed): ' . mb_substr($responseText, 0, 350),
                [
                    'response' => $responseText,
                    'updated_receipt' => $newReceiptPath !== null && trim($newReceiptPath) !== '',
                    'paused_seconds_added' => $slaResumed['paused_seconds_added'],
                ]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prev,
                'workflow_status' => 'Under Review',
                'sla' => $slaResumed,
            ];
        });
    }

    /**
     * Marks concern as Waiting for Bank Verification and pauses the SLA clock.
     *
     * @return array<string,mixed>
     */
    public function markWaitingForBankVerification(int $concernId, int $actorId, string $actorRole, string $notes, ?string $nowIso = null): array
    {
        $notes = trim($notes);
        if ($notes === '' || mb_strlen($notes) > 1000) {
            throw new PaymentConcernWorkflowException('BANK_WAIT_NOTES_REQUIRED', 'Notes explaining why bank verification is pending are required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $notes, $nowDt): array {
            $wf = $this->lockWorkflow($concernId);
            $prev = (string) $wf['workflow_status'];
            $this->assertAllowedTransition($prev, ['Submitted', 'Under Review', 'Needs Manual Verification'], 'Waiting for Bank Verification');

            $this->pauseSlaInTx($concernId, 'WAITING_BANK', $nowDt);

            $this->pdo->prepare("UPDATE payment_concern_workflows SET workflow_status = 'Waiting for Bank Verification' WHERE concern_id = ?")
                ->execute([$concernId]);
            $this->pdo->prepare("UPDATE payment_concerns SET verification_status = 'On Hold', hold_reason = ?, held_by = ?, held_at = CURRENT_TIMESTAMP WHERE concern_id = ?")
                ->execute(['Waiting for Bank Verification: ' . $notes, $actorId, $concernId]);

            $this->appendTimeline(
                $concernId,
                'WAITING_FOR_BANK_VERIFICATION',
                $actorId,
                $actorRole,
                $prev,
                'Waiting for Bank Verification',
                'Moved to Waiting for Bank Verification (SLA paused): ' . mb_substr($notes, 0, 350),
                ['notes' => $notes, 'sla_paused' => true]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prev,
                'workflow_status' => 'Waiting for Bank Verification',
                'sla_paused' => true,
                'pause_reason' => 'WAITING_BANK',
            ];
        });
    }

    /**
     * Rule D.8: When the relevant imported AUB statement has been checked and no matching transaction
     * is found, authorized staff confirm the check and the concern transitions from
     * `Waiting for Bank Verification` -> `Needs Manual Verification` (resuming bank-wait SLA).
     *
     * @return array<string,mixed>
     */
    public function confirmBankStatementCheckedNoMatch(
        int $concernId,
        int $statementId,
        int $actorId,
        string $actorRole,
        string $notes,
        ?string $nowIso = null
    ): array {
        $notes = trim($notes);
        if ($statementId <= 0) {
            throw new PaymentConcernWorkflowException('INVALID_STATEMENT_ID', 'A valid checked bank statement ID is required.', 400);
        }
        if ($notes === '' || mb_strlen($notes) > 1000) {
            throw new PaymentConcernWorkflowException('BANK_CHECK_NOTES_REQUIRED', 'Notes confirming the statement check result are required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        return $this->runInTransaction(function () use ($concernId, $statementId, $actorId, $actorRole, $notes, $nowDt): array {
            $wf = $this->lockWorkflow($concernId);
            $prev = (string) $wf['workflow_status'];
            $this->assertAllowedTransition($prev, ['Waiting for Bank Verification', 'Under Review'], 'Needs Manual Verification');

            $sStmt = $this->pdo->prepare('SELECT id, filename FROM bank_statements WHERE id = ? LIMIT 1');
            $sStmt->execute([$statementId]);
            $stmtRow = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$stmtRow) {
                throw new PaymentConcernWorkflowException('STATEMENT_NOT_FOUND', 'Checked bank statement #' . $statementId . ' was not found.', 404);
            }

            $slaInfo = $this->resumeSlaInTx($concernId, $nowDt);

            $this->pdo->prepare("UPDATE payment_concern_workflows SET workflow_status = 'Needs Manual Verification' WHERE concern_id = ?")
                ->execute([$concernId]);

            $this->appendTimeline(
                $concernId,
                'BANK_STATEMENT_CHECKED_NO_MATCH',
                $actorId,
                $actorRole,
                $prev,
                'Needs Manual Verification',
                'Confirmed AUB Statement #' . $statementId . ' (' . $stmtRow['filename'] . ') checked with no matching transaction; moved to Needs Manual Verification. Notes: ' . mb_substr($notes, 0, 250),
                [
                    'checked_statement_id' => $statementId,
                    'checked_statement_filename' => (string) $stmtRow['filename'],
                    'notes' => $notes,
                    'sla_resumed' => $slaInfo['resumed'],
                ]
            );

            return [
                'concern_id' => $concernId,
                'checked_statement_id' => $statementId,
                'previous_status' => $prev,
                'workflow_status' => 'Needs Manual Verification',
                'sla' => $slaInfo,
            ];
        });
    }

    /**
     * Audited manual reassignment with mandatory reason preserving previous handler history.
     *
     * @return array<string,mixed>
     */
    public function manualReassign(int $concernId, int $newStaffUserId, int $actorId, string $actorRole, string $reason): array
    {
        $reason = trim($reason);
        if ($newStaffUserId <= 0 || $actorId <= 0) {
            throw new PaymentConcernWorkflowException('INVALID_REASSIGN_INPUT', 'Valid target staff member and actor are required.', 400);
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new PaymentConcernWorkflowException('REASSIGN_REASON_REQUIRED', 'A mandatory reassignment reason (1-500 characters) is required.');
        }

        return $this->runInTransaction(function () use ($concernId, $newStaffUserId, $actorId, $actorRole, $reason): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            if (in_array($prevStatus, ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernWorkflowException('CONCERN_CLOSED', 'Cannot reassign a closed concern.', 409);
            }
            $previousHandlerId = $wf['assigned_staff_id'] !== null ? (int) $wf['assigned_staff_id'] : null;
            $nextStatus = $prevStatus === 'Submitted' ? 'Under Review' : $prevStatus;

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET assigned_staff_id = ?, workflow_status = ?, queued_at = NULL
                 WHERE concern_id = ?"
            )->execute([$newStaffUserId, $nextStatus, $concernId]);

            $this->pdo->prepare(
                "INSERT INTO payment_concern_assignments (
                    concern_id, previous_handler_id, new_handler_id, assignment_type, assigned_by, reason
                 ) VALUES (?, ?, ?, 'MANUAL_REASSIGN', ?, ?)"
            )->execute([$concernId, $previousHandlerId, $newStaffUserId, $actorId, $reason]);

            $this->appendTimeline(
                $concernId,
                'MANUAL_REASSIGNED',
                $actorId,
                $actorRole,
                $prevStatus,
                $nextStatus,
                'Manually reassigned from ' . ($previousHandlerId ? 'Staff #' . $previousHandlerId : 'Unassigned Queue')
                    . ' to Staff #' . $newStaffUserId . '. Reason: ' . mb_substr($reason, 0, 300),
                [
                    'previous_handler_id' => $previousHandlerId,
                    'new_handler_id' => $newStaffUserId,
                    'reason' => $reason,
                ]
            );

            return [
                'concern_id' => $concernId,
                'previous_handler_id' => $previousHandlerId,
                'new_handler_id' => $newStaffUserId,
                'workflow_status' => $nextStatus,
                'reason' => $reason,
            ];
        });
    }

    /**
     * Controlled Escalation action with mandatory reason (recorded in timeline; does not invent a non-standard status).
     *
     * @return array<string,mixed>
     */
    public function escalate(int $concernId, int $actorId, string $actorRole, string $reason, ?string $nowIso = null): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new PaymentConcernWorkflowException('ESCALATION_REASON_REQUIRED', 'A mandatory escalation reason is required.');
        }

        $nowStr = $this->parseManilaDateTime($nowIso)->format('Y-m-d H:i:s');
        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $reason, $nowStr): array {
            $wf = $this->lockWorkflow($concernId);
            $status = (string) $wf['workflow_status'];
            if (in_array($status, ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernWorkflowException('CONCERN_CLOSED', 'Cannot escalate a closed concern.', 409);
            }

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET is_escalated = 1, escalated_by = ?, escalated_at = ?, escalation_reason = ?
                 WHERE concern_id = ?"
            )->execute([$actorId, $nowStr, $reason, $concernId]);

            $this->appendTimeline(
                $concernId,
                'CONCERN_ESCALATED',
                $actorId,
                $actorRole,
                $status,
                $status,
                'Concern escalated by Staff #' . $actorId . '. Reason: ' . mb_substr($reason, 0, 350),
                ['escalation_reason' => $reason, 'escalated_at' => $nowStr]
            );

            return [
                'concern_id' => $concernId,
                'workflow_status' => $status,
                'is_escalated' => true,
                'escalated_at' => $nowStr,
            ];
        });
    }

    /**
     * Records Accounting-verified payment fields strictly separated from student-submitted claims & OCR.
     *
     * @param array<string,mixed> $verified
     * @return array<string,mixed>
     */
    public function recordVerifiedDetails(int $concernId, int $actorId, string $actorRole, array $verified, ?string $nowIso = null): array
    {
        try {
            $verifiedMoney = PaymentMoney::fromDecimalString(trim((string) ($verified['verified_amount'] ?? '')), self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new PaymentConcernWorkflowException('INVALID_VERIFIED_AMOUNT', 'Enter a valid Accounting-verified amount with up to two decimal places.');
        }
        if ($verifiedMoney->toCentavos() <= 0) {
            throw new PaymentConcernWorkflowException('INVALID_VERIFIED_AMOUNT', 'Accounting-verified amount must be greater than zero.');
        }

        $verifiedDate = trim((string) ($verified['verified_payment_date'] ?? ''));
        if (!preg_match('/^20\d{2}-\d{2}-\d{2}$/', $verifiedDate)) {
            throw new PaymentConcernWorkflowException('INVALID_VERIFIED_DATE', 'A valid verified payment date (YYYY-MM-DD) is required.');
        }
        $nowDt = $this->parseManilaDateTime($nowIso);
        if ($verifiedDate > $nowDt->modify('+1 day')->format('Y-m-d')) {
            throw new PaymentConcernWorkflowException('FUTURE_VERIFIED_DATE', 'Verified payment date cannot be in the future.');
        }

        $verifiedAubRef = strtoupper(trim((string) ($verified['verified_aub_reference'] ?? '')));
        if ($verifiedAubRef === '' || mb_strlen($verifiedAubRef) > 120) {
            throw new PaymentConcernWorkflowException('VERIFIED_REF_REQUIRED', 'Authoritative AUB bank reference number is required.');
        }

        $channel = trim((string) ($verified['verified_payment_channel'] ?? 'Bank Transfer'));
        if ($channel !== ConcernEvidence::CHANNEL_BANK_TRANSFER) {
            throw new PaymentConcernWorkflowException('UNSUPPORTED_CHANNEL', ConcernEvidence::UNSUPPORTED_CHANNEL_MESSAGE);
        }

        $notes = trim((string) ($verified['verification_notes'] ?? ''));
        if ($notes === '' || mb_strlen($notes) > 1000) {
            throw new PaymentConcernWorkflowException('VERIFICATION_NOTES_REQUIRED', 'Bank verification notes are required.');
        }

        $linkedBankRowId = isset($verified['linked_bank_row_id']) && $verified['linked_bank_row_id'] !== ''
            ? (int) $verified['linked_bank_row_id']
            : null;
        $nowStr = $nowDt->format('Y-m-d H:i:s');

        return $this->runInTransaction(function () use (
            $concernId,
            $actorId,
            $actorRole,
            $verifiedMoney,
            $verifiedDate,
            $verifiedAubRef,
            $channel,
            $notes,
            $linkedBankRowId,
            $nowDt,
            $nowStr
        ): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            if (in_array($prevStatus, ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernWorkflowException('CONCERN_CLOSED', 'Cannot modify verified details on a closed concern.', 409);
            }

            $effectiveBankRowId = $linkedBankRowId ?? ($wf['linked_bank_row_id'] !== null ? (int) $wf['linked_bank_row_id'] : null);
            if ($effectiveBankRowId !== null) {
                $this->bankMatchingService->manualLinkBankTransaction($concernId, $effectiveBankRowId, $actorId, $actorRole, 'Verified during Accounting review');
            }

            $slaInfo = null;
            if ($prevStatus === 'Waiting for Bank Verification') {
                $slaInfo = $this->resumeSlaInTx($concernId, $nowDt);
            }
            $nextStatus = in_array($prevStatus, ['Submitted', 'Waiting for Bank Verification', 'Needs Manual Verification'], true)
                ? 'Under Review'
                : $prevStatus;

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET verified_amount = ?,
                     verified_payment_date = ?,
                     verified_aub_reference = ?,
                     linked_bank_row_id = ?,
                     verified_payment_channel = ?,
                     verification_notes = ?,
                     verified_by = ?,
                     verified_at = ?,
                     workflow_status = ?
                 WHERE concern_id = ?"
            )->execute([
                $verifiedMoney->toDecimalString(),
                $verifiedDate,
                $verifiedAubRef,
                $effectiveBankRowId,
                $channel,
                $notes,
                $actorId,
                $nowStr,
                $nextStatus,
                $concernId,
            ]);

            $this->appendTimeline(
                $concernId,
                'VERIFIED_DETAILS_RECORDED',
                $actorId,
                $actorRole,
                $prevStatus,
                $nextStatus,
                'Recorded Accounting-verified details: PHP ' . $verifiedMoney->toDecimalString() . ', Ref ' . $verifiedAubRef . ', Date ' . $verifiedDate
                    . ($effectiveBankRowId !== null ? ', Internal Bank Row #' . $effectiveBankRowId : '') . '.',
                [
                    'verified_amount' => $verifiedMoney->toDecimalString(),
                    'verified_payment_date' => $verifiedDate,
                    'verified_aub_reference' => $verifiedAubRef,
                    'linked_bank_row_id' => $effectiveBankRowId,
                    'verified_payment_channel' => $channel,
                    'claimed_amount_preserved' => (string) $wf['claimed_amount'],
                ]
            );

            return [
                'concern_id' => $concernId,
                'workflow_status' => $nextStatus,
                'verified_amount' => $verifiedMoney->toDecimalString(),
                'verified_payment_date' => $verifiedDate,
                'verified_aub_reference' => $verifiedAubRef,
                'linked_bank_row_id' => $effectiveBankRowId,
                'verified_payment_channel' => $channel,
                'verified_at' => $nowStr,
                'sla' => $slaInfo,
            ];
        });
    }

    /**
     * Billing selection preview for Section 11 (Apply to Billing).
     *
     * @return array<string,mixed>
     */
    public function getBillingSelectionPreview(int $concernId): array
    {
        $wfStmt = $this->pdo->prepare(
            "SELECT pcw.concern_id, pc.student_id, pcw.verified_amount, pcw.applied_payment_id
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             WHERE pcw.concern_id = ? LIMIT 1"
        );
        $wfStmt->execute([$concernId]);
        $wf = $wfStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wf) {
            throw new PaymentConcernWorkflowException('CONCERN_NOT_FOUND', 'Payment concern not found.', 404);
        }
        $studentId = (int) $wf['student_id'];

        $bStmt = $this->pdo->prepare(
            "SELECT billing_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status, created_at
             FROM billing
             WHERE student_id = ?
             ORDER BY billing_id DESC"
        );
        $bStmt->execute([$studentId]);
        $billings = [];
        foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $bid = (int) $b['billing_id'];
            $iStmt = $this->pdo->prepare(
                "SELECT billing_item_id, fee_name, amount, paid_amount, remaining_amount, status
                 FROM billing_items
                 WHERE billing_id = ?
                 ORDER BY billing_item_id ASC"
            );
            $iStmt->execute([$bid]);
            $items = $iStmt->fetchAll(PDO::FETCH_ASSOC);

            $pStmt = $this->pdo->prepare(
                "SELECT payment_id, amount, payment_method, payment_channel, reference_number, payment_status, payment_date
                 FROM payments
                 WHERE billing_id = ?
                 ORDER BY payment_id DESC
                 LIMIT 20"
            );
            $pStmt->execute([$bid]);
            $payments = $pStmt->fetchAll(PDO::FETCH_ASSOC);

            $aStmt = $this->pdo->prepare(
                "SELECT pa.allocation_id, pa.payment_id, pa.billing_item_id, bi.fee_name, pa.allocated_amount, pa.allocated_at
                 FROM payment_allocations pa
                 INNER JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
                 WHERE bi.billing_id = ?
                 ORDER BY pa.allocation_id DESC
                 LIMIT 50"
            );
            $aStmt->execute([$bid]);
            $allocations = $aStmt->fetchAll(PDO::FETCH_ASSOC);

            $billings[] = [
                'billing_id' => $bid,
                'academic_year' => (string) $b['academic_year'],
                'semester' => (string) $b['semester'],
                'billing_type' => (string) ($b['billing_type'] ?? ''),
                'total_amount' => (string) $b['total_amount'],
                'remaining_balance' => (string) $b['remaining_balance'],
                'billing_status' => (string) $b['billing_status'],
                'items' => $items,
                'existing_allocations' => $allocations,
                'payment_history' => $payments,
            ];
        }

        return [
            'concern_id' => $concernId,
            'student_id' => $studentId,
            'verified_amount' => $wf['verified_amount'] !== null ? (string) $wf['verified_amount'] : null,
            'already_applied_payment_id' => $wf['applied_payment_id'] !== null ? (int) $wf['applied_payment_id'] : null,
            'billings' => $billings,
        ];
    }

    /**
     * Section 11 & Option A: Apply an UNPOSTED, bank-verified payment to a selected student billing.
     * Posts atomically via InProcessPaymentLedger::postPayment(CONCERN, key "concern:{id}").
     * Requires NO second-person approval.
     *
     * @return array<string,mixed>
     */
    public function applyToBilling(
        int $concernId,
        int $billingId,
        int $actorId,
        string $actorRole,
        bool $reviewConfirmed,
        string $notes = ''
    ): array {
        if (!$reviewConfirmed) {
            throw new PaymentConcernWorkflowException('REVIEW_CONFIRMATION_REQUIRED', 'Confirm that the original receipt and authoritative bank record were reviewed before applying to billing.');
        }
        if ($billingId <= 0 || $actorId <= 0) {
            throw new PaymentConcernWorkflowException('INVALID_BILLING_SELECTION', 'Select a valid student billing record before applying.');
        }

        $result = $this->runInTransaction(function () use ($concernId, $billingId, $actorId, $actorRole, $notes): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            if (in_array($prevStatus, ['Resolved', 'Rejected', 'Needs Manual Verification'], true)) {
                throw new PaymentConcernWorkflowException('INVALID_STATE_FOR_APPLY', 'Concern status (' . $prevStatus . ') does not allow Apply to Billing.', 409);
            }
            if ($wf['applied_payment_id'] !== null || $wf['payment_id'] !== null) {
                throw new PaymentConcernWorkflowException(
                    'ALREADY_POSTED_USE_OR03',
                    'This concern is already linked to a posted payment. Use Financial Correction (OR-03 Accounting Manager approval) for adjustments to posted records.',
                    409
                );
            }
            if ($wf['verified_at'] === null || $wf['verified_amount'] === null || $wf['verified_aub_reference'] === null || $wf['verified_payment_date'] === null) {
                throw new PaymentConcernWorkflowException('VERIFICATION_REQUIRED', 'Record Accounting-verified bank details before applying to billing.');
            }
            if ((int) $wf['requires_bank_verification'] === 1 && $wf['linked_bank_row_id'] === null) {
                throw new PaymentConcernWorkflowException('BANK_LINK_REQUIRED', 'Link the authoritative AUB bank transaction before applying to billing.');
            }

            $studentId = (int) $wf['student_id'];
            $amountCentavos = PaymentMoney::fromDecimalString((string) $wf['verified_amount'], self::MAX_CENTAVOS)->toCentavos();
            $reference = strtoupper(trim((string) $wf['verified_aub_reference']));
            $date = (string) $wf['verified_payment_date'];
            $channel = (string) ($wf['verified_payment_channel'] ?? ConcernEvidence::CHANNEL_BANK_TRANSFER);

            $dupPay = $this->pdo->prepare("SELECT payment_id FROM payments WHERE UPPER(TRIM(reference_number)) = ? AND payment_status = 'Verified' LIMIT 1 FOR UPDATE");
            $dupPay->execute([$reference]);
            if ($dupPay->fetchColumn()) {
                throw new PaymentConcernWorkflowException('DUPLICATE_VERIFIED_REFERENCE', 'A verified payment already uses this bank reference. Investigate before posting another.', 409);
            }

            $lockedBilling = (new PaymentAllocationService($this->pdo))->lockBillingForPosting($billingId);
            if (!$lockedBilling || (int) $lockedBilling['student_id'] !== $studentId) {
                throw new PaymentConcernWorkflowException('BILLING_OWNERSHIP_INVALID', 'Selected billing does not belong to the concern student.', 403);
            }
            $remainingCentavos = PaymentMoney::fromDecimalString((string) $lockedBilling['remaining_balance'], self::MAX_CENTAVOS)->toCentavos();
            if ($amountCentavos > $remainingCentavos) {
                throw new PaymentConcernWorkflowException('EXCEEDS_BILLING_BALANCE', 'Verified payment amount exceeds the selected billing remaining balance.');
            }

            $posting = (new InProcessPaymentLedger($this->pdo))->postPayment(new PostPaymentCommand(
                source: PostPaymentCommand::SOURCE_CONCERN,
                idempotencyKey: 'concern:' . $concernId,
                studentId: $studentId,
                billingId: $billingId,
                amount: LedgerMoney::fromCentavos($amountCentavos),
                actorUserId: $actorId,
                selection: AllocationSelection::allOutstanding(),
                concern: new ConcernEvidence($concernId, $reference, $date, $channel)
            ));

            $paymentId = $posting->paymentId;

            if ($wf['linked_bank_row_id'] !== null) {
                $this->pdo->prepare(
                    "UPDATE bank_statement_rows
                     SET matched_payment_id = ?, matched_concern_id = ?, status = 'Matched', matched_by = ?, matched_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$paymentId, $concernId, $actorId, (int) $wf['linked_bank_row_id']]);
            }

            $this->pdo->prepare(
                "UPDATE payment_concerns
                 SET payment_id = ?, verification_status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                     hold_reason = NULL, held_by = NULL, held_at = NULL
                 WHERE concern_id = ?"
            )->execute([$paymentId, $actorId, $concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET applied_billing_id = ?, applied_payment_id = ?, workflow_status = 'Under Review'
                 WHERE concern_id = ?"
            )->execute([$billingId, $paymentId, $concernId]);

            $this->appendTimeline(
                $concernId,
                'APPLIED_TO_BILLING',
                $actorId,
                $actorRole,
                $prevStatus,
                'Under Review',
                'Applied unposted bank-verified payment #' . $paymentId . ' (PHP ' . LedgerMoney::formatCentavos($amountCentavos) . ', Ref: ' . $reference . ') to Billing #' . $billingId . '.'
                    . ($notes !== '' ? ' Notes: ' . mb_substr($notes, 0, 200) : ''),
                [
                    'payment_id' => $paymentId,
                    'billing_id' => $billingId,
                    'idempotency_key' => 'concern:' . $concernId,
                    'amount' => PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                    'linked_bank_row_id' => $wf['linked_bank_row_id'] !== null ? (int) $wf['linked_bank_row_id'] : null,
                    'second_person_approval_required' => false,
                ]
            );

            return [
                'concern_id' => $concernId,
                'student_id' => $studentId,
                'billing_id' => $billingId,
                'payment_id' => $paymentId,
                'idempotency_key' => 'concern:' . $concernId,
                'amount' => PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                'reference_number' => $reference,
                'second_person_approval_required' => false,
            ];
        });

        try {
            (new PaymentNotificationService($this->pdo))->notifyVerifiedPayment(
                (int) $result['student_id'],
                (int) $result['payment_id'],
                LedgerMoney::fromCentavos(PaymentMoney::fromDecimalString((string) $result['amount'], self::MAX_CENTAVOS)->toCentavos()),
                'Verified payment concern (Bank Transfer)',
                (string) $result['reference_number']
            );
        } catch (Throwable) {
            // Notification delivery failure must not roll back posted payment.
        }

        return $result;
    }

    /**
     * Section 13 & Owner-Approved Option A:
     * Initiates a Financial Correction touching an ALREADY-POSTED financial record from a Payment Concern.
     * Always routes through OR-03 BillingCorrectionRequestService (source_module = PAYMENT_CONCERN),
     * requiring independent Accounting Manager approval (zero threshold, no self-approval) and preserving
     * original transactions via append-only compensating adjustments.
     *
     * @return array<string,mixed>
     */
    public function initiatePostedFinancialCorrection(
        int $concernId,
        int $billingItemId,
        int $actorId,
        string $actorName,
        string $actorRole,
        string $requestedAmount,
        string $reason,
        string $evidenceReference,
        string $evidenceFileRef
    ): array {
        $wfCheck = $this->pdo->prepare(
            "SELECT pcw.concern_id, pcw.workflow_status, pcw.correction_request_id, pcw.linked_bank_row_id,
                    pc.student_id, bcr.status AS existing_correction_status
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             LEFT JOIN billing_correction_requests bcr ON bcr.correction_request_id = pcw.correction_request_id
             WHERE pcw.concern_id = ?
             LIMIT 1"
        );
        $wfCheck->execute([$concernId]);
        $wf = $wfCheck->fetch(PDO::FETCH_ASSOC);
        if (!$wf) {
            throw new PaymentConcernWorkflowException('CONCERN_NOT_FOUND', 'Payment concern workflow record not found.', 404);
        }
        if (in_array((string) $wf['workflow_status'], ['Resolved', 'Rejected'], true)) {
            throw new PaymentConcernWorkflowException('CONCERN_CLOSED', 'Cannot initiate a financial correction on a closed concern.', 409);
        }
        if ($wf['correction_request_id'] !== null && in_array((string) $wf['existing_correction_status'], ['PendingManagerReview', 'ApprovedPendingPosting', 'Posted'], true)) {
            throw new PaymentConcernWorkflowException(
                'CORRECTION_ALREADY_LINKED',
                'This concern already has a linked OR-03 financial correction (#' . (int) $wf['correction_request_id'] . ', status: ' . $wf['existing_correction_status'] . '). Duplicate corrections are blocked.',
                409
            );
        }

        // Verify billing item belongs to the concern's student
        $itemCheck = $this->pdo->prepare(
            "SELECT b.student_id FROM billing_items bi INNER JOIN billing b ON b.billing_id = bi.billing_id WHERE bi.billing_item_id = ? LIMIT 1"
        );
        $itemCheck->execute([$billingItemId]);
        $itemStudentId = $itemCheck->fetchColumn();
        if ($itemStudentId === false || (int) $itemStudentId !== (int) $wf['student_id']) {
            throw new PaymentConcernWorkflowException('BILLING_ITEM_OWNERSHIP_INVALID', 'Selected billing item does not belong to the concern student.', 403);
        }

        $or03Service = new BillingCorrectionRequestService($this->pdo);
        $submitted = $or03Service->submitAmountChange(
            billingItemId: $billingItemId,
            actorId: $actorId,
            actorName: $actorName,
            requestedAmount: $requestedAmount,
            reason: $reason,
            evidenceReference: $evidenceReference,
            evidenceFileRef: $evidenceFileRef,
            sourceModule: 'PAYMENT_CONCERN',
            sourceReferenceId: 'concern:' . $concernId
        );

        $correctionRequestId = (int) $submitted['correction_request_id'];
        $this->pdo->prepare(
            "UPDATE payment_concern_workflows
             SET correction_request_id = ?, requires_financial_action = 1
             WHERE concern_id = ?"
        )->execute([$correctionRequestId, $concernId]);

        $this->appendTimeline(
            $concernId,
            'OR03_CORRECTION_REQUESTED',
            $actorId,
            $actorRole,
            (string) $wf['workflow_status'],
            (string) $wf['workflow_status'],
            'Initiated OR-03 posted financial correction #' . $correctionRequestId . ' (Pending Accounting Manager approval). Reason: ' . mb_substr(trim($reason), 0, 300),
            [
                'correction_request_id' => $correctionRequestId,
                'billing_item_id' => $billingItemId,
                'requested_amount' => $submitted['requested_amount'] ?? $requestedAmount,
                'linked_bank_row_id' => $wf['linked_bank_row_id'] !== null ? (int) $wf['linked_bank_row_id'] : null,
                'requires_manager_approval' => true,
            ]
        );

        return [
            'concern_id' => $concernId,
            'correction_request_id' => $correctionRequestId,
            'correction_status' => (string) ($submitted['status'] ?? 'PendingManagerReview'),
            'requires_manager_approval' => true,
            'or03_request' => $submitted,
        ];
    }

    /**
     * Section 17: Resolves a Payment Concern only after all required investigation,
     * bank verification, and billing application / approved OR-03 correction checks pass.
     *
     * @return array<string,mixed>
     */
    public function resolveConcern(int $concernId, int $actorId, string $actorRole, string $resolutionSummary, ?string $nowIso = null): array
    {
        $summary = trim($resolutionSummary);
        if ($summary === '' || mb_strlen($summary) > 1000) {
            throw new PaymentConcernWorkflowException('RESOLUTION_SUMMARY_REQUIRED', 'A mandatory resolution summary (1-1000 characters) is required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        $nowStr = $nowDt->format('Y-m-d H:i:s');

        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $summary, $nowDt, $nowStr): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            if (in_array($prevStatus, ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernWorkflowException('ALREADY_CLOSED', 'This concern is already closed (' . $prevStatus . ').', 409);
            }
            if ($prevStatus === 'Needs Manual Verification') {
                throw new PaymentConcernWorkflowException('AMBIGUOUS_BANK_MATCH_UNRESOLVED', 'Resolve the ambiguous bank match by manually linking the authoritative transaction before resolving.', 409);
            }
            if ((int) $wf['requires_bank_verification'] === 1 && $wf['verified_at'] === null) {
                throw new PaymentConcernWorkflowException('BANK_VERIFICATION_INCOMPLETE', 'Required AUB bank verification must be recorded before resolving this concern.', 409);
            }
            if ($wf['correction_request_id'] !== null) {
                $crStmt = $this->pdo->prepare('SELECT status FROM billing_correction_requests WHERE correction_request_id = ? LIMIT 1');
                $crStmt->execute([(int) $wf['correction_request_id']]);
                $crStatus = (string) $crStmt->fetchColumn();
                if ($crStatus !== 'Posted') {
                    throw new PaymentConcernWorkflowException(
                        'OR03_CORRECTION_PENDING',
                        'Linked OR-03 financial correction #' . (int) $wf['correction_request_id'] . ' must be approved and posted by Accounting Manager before resolving (current status: ' . ($crStatus ?: 'Unknown') . ').',
                        409
                    );
                }
            } elseif ((int) $wf['requires_financial_action'] === 1 && $wf['applied_payment_id'] === null) {
                throw new PaymentConcernWorkflowException('FINANCIAL_ACTION_INCOMPLETE', 'Required Apply to Billing posting must be completed before resolving this concern.', 409);
            }

            $this->resumeSlaInTx($concernId, $nowDt);
            $this->pdo->prepare('UPDATE payment_concern_sla_tracking SET completed_at = ? WHERE concern_id = ?')
                ->execute([$nowStr, $concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET workflow_status = 'Resolved',
                     resolution_summary = ?,
                     resolved_by = ?,
                     resolved_at = ?,
                     last_resolution_summary = ?,
                     last_resolved_at = ?
                 WHERE concern_id = ?"
            )->execute([$summary, $actorId, $nowStr, $summary, $nowStr, $concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concerns
                 SET verification_status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                     hold_reason = NULL, held_by = NULL, held_at = NULL
                 WHERE concern_id = ?"
            )->execute([$actorId, $concernId]);

            $this->appendTimeline(
                $concernId,
                'CONCERN_RESOLVED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Resolved',
                'Concern resolved: ' . mb_substr($summary, 0, 350),
                [
                    'resolution_summary' => $summary,
                    'applied_payment_id' => $wf['applied_payment_id'] !== null ? (int) $wf['applied_payment_id'] : null,
                    'correction_request_id' => $wf['correction_request_id'] !== null ? (int) $wf['correction_request_id'] : null,
                ]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prevStatus,
                'workflow_status' => 'Resolved',
                'resolved_at' => $nowStr,
                'resolution_summary' => $summary,
            ];
        });
    }

    /**
     * Rejects a Payment Concern with a mandatory reason. Never reverses an existing posted payment.
     *
     * @return array<string,mixed>
     */
    public function rejectConcern(int $concernId, int $actorId, string $actorRole, string $rejectionReason, ?string $nowIso = null): array
    {
        $reason = trim($rejectionReason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new PaymentConcernWorkflowException('REJECTION_REASON_REQUIRED', 'A mandatory rejection reason (1-1000 characters) is required.');
        }

        $nowDt = $this->parseManilaDateTime($nowIso);
        $nowStr = $nowDt->format('Y-m-d H:i:s');

        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $reason, $nowDt, $nowStr): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            if (in_array($prevStatus, ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernWorkflowException('ALREADY_CLOSED', 'This concern is already closed (' . $prevStatus . ').', 409);
            }

            $this->resumeSlaInTx($concernId, $nowDt);
            $this->pdo->prepare('UPDATE payment_concern_sla_tracking SET completed_at = ? WHERE concern_id = ?')
                ->execute([$nowStr, $concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET workflow_status = 'Rejected',
                     rejection_reason = ?,
                     rejected_by = ?,
                     rejected_at = ?
                 WHERE concern_id = ?"
            )->execute([$reason, $actorId, $nowStr, $concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concerns
                 SET verification_status = 'Rejected', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                     hold_reason = NULL, held_by = NULL, held_at = NULL
                 WHERE concern_id = ?"
            )->execute([$actorId, $concernId]);

            $this->appendTimeline(
                $concernId,
                'CONCERN_REJECTED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Rejected',
                'Concern rejected: ' . mb_substr($reason, 0, 350),
                ['rejection_reason' => $reason]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prevStatus,
                'workflow_status' => 'Rejected',
                'rejected_at' => $nowStr,
                'rejection_reason' => $reason,
            ];
        });
    }

    /**
     * Section 17: Controlled reopening preserving prior resolution and full timeline.
     *
     * @return array<string,mixed>
     */
    public function reopenConcern(int $concernId, int $actorId, string $actorRole, string $reopenReason, ?string $nowIso = null): array
    {
        $reason = trim($reopenReason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new PaymentConcernWorkflowException('REOPEN_REASON_REQUIRED', 'A mandatory reopening reason is required.');
        }

        $nowStr = $this->parseManilaDateTime($nowIso)->format('Y-m-d H:i:s');

        return $this->runInTransaction(function () use ($concernId, $actorId, $actorRole, $reason, $nowStr): array {
            $wf = $this->lockWorkflow($concernId);
            $prevStatus = (string) $wf['workflow_status'];
            $this->assertAllowedTransition($prevStatus, ['Resolved', 'Rejected'], 'Under Review');

            // Preserve last_resolution_summary and last_resolved_at intact!
            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET workflow_status = 'Under Review',
                     reopen_count = reopen_count + 1
                 WHERE concern_id = ?"
            )->execute([$concernId]);

            $this->pdo->prepare(
                "UPDATE payment_concerns
                 SET verification_status = 'On Hold', hold_reason = ?, held_by = ?, held_at = CURRENT_TIMESTAMP
                 WHERE concern_id = ?"
            )->execute(['Reopened: ' . $reason, $actorId, $concernId]);

            $this->pdo->prepare('UPDATE payment_concern_sla_tracking SET completed_at = NULL WHERE concern_id = ?')
                ->execute([$concernId]);

            $this->appendTimeline(
                $concernId,
                'CONCERN_REOPENED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Under Review',
                'Concern reopened (#' . ((int) $wf['reopen_count'] + 1) . '): ' . mb_substr($reason, 0, 350),
                [
                    'reopen_reason' => $reason,
                    'preserved_resolution_summary' => $wf['last_resolution_summary'],
                    'preserved_resolved_at' => $wf['last_resolved_at'],
                    'reopened_at' => $nowStr,
                ]
            );

            return [
                'concern_id' => $concernId,
                'previous_status' => $prevStatus,
                'workflow_status' => 'Under Review',
                'reopen_count' => (int) $wf['reopen_count'] + 1,
                'preserved_resolution_summary' => $wf['last_resolution_summary'],
                'preserved_resolved_at' => $wf['last_resolved_at'],
            ];
        });
    }

    /**
     * Returns full Split Review Workspace detail payload for a Payment Concern.
     * Note: Returns scoped student contact/identity info only (never full academic profile).
     *
     * @return array<string,mixed>
     */
    public function getWorkspaceDetail(int $concernId, ?string $nowIso = null): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pcw.*,
                    pc.student_id, pc.payment_id, pc.receipt_path, pc.verification_status, pc.ocr_status, pc.submitted_at,
                    s.student_number, s.full_name,
                    o.ocr_result_id, o.extracted_amount, o.bank_name, o.confidence_score, o.reference_number AS ocr_ref,
                    o.transaction_date AS ocr_date, o.transaction_time AS ocr_time, o.extraction_status,
                    sla.target_business_days, sla.started_at AS sla_started_at, sla.sla_due_at,
                    sla.is_paused AS sla_is_paused, sla.pause_reason AS sla_pause_reason, sla.paused_at AS sla_paused_at,
                    sla.waiting_student_seconds, sla.waiting_bank_seconds, sla.total_paused_seconds, sla.completed_at AS sla_completed_at,
                    bcr.status AS correction_status, bcr.requested_amount AS correction_requested_amount,
                    bcr.reason AS correction_reason, bcr.approved_by_name AS correction_reviewer_name, bcr.decided_at AS correction_posted_at,
                    bsr.reference_number AS linked_bank_reference, bsr.amount AS linked_bank_amount,
                    bsr.transaction_date AS linked_bank_date, bsr.transaction_time AS linked_bank_time, bsr.description AS linked_bank_description
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             INNER JOIN students s ON s.student_id = pc.student_id
             LEFT JOIN ocr_results o ON o.concern_id = pc.concern_id
             LEFT JOIN payment_concern_sla_tracking sla ON sla.concern_id = pc.concern_id
             LEFT JOIN billing_correction_requests bcr ON bcr.correction_request_id = pcw.correction_request_id
             LEFT JOIN bank_statement_rows bsr ON bsr.id = pcw.linked_bank_row_id
             WHERE pcw.concern_id = ?
             LIMIT 1"
        );
        $stmt->execute([$concernId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new PaymentConcernWorkflowException('CONCERN_NOT_FOUND', 'Payment concern workflow record not found.', 404);
        }

        $dupStmt = $this->pdo->prepare(
            "SELECT related_concern_id, shared_hellomoney_reference, created_at
             FROM payment_concern_duplicate_links
             WHERE concern_id = ?
             ORDER BY related_concern_id ASC"
        );
        $dupStmt->execute([$concernId]);
        $duplicates = $dupStmt->fetchAll(PDO::FETCH_ASSOC);

        $assignStmt = $this->pdo->prepare(
            "SELECT assignment_id, previous_handler_id, new_handler_id, assignment_type, assigned_by, reason, created_at
             FROM payment_concern_assignments
             WHERE concern_id = ?
             ORDER BY assignment_id ASC"
        );
        $assignStmt->execute([$concernId]);
        $assignments = $assignStmt->fetchAll(PDO::FETCH_ASSOC);

        $timeStmt = $this->pdo->prepare(
            "SELECT event_id, event_type, actor_user_id, actor_role, previous_status, new_status, summary, metadata_json, created_at
             FROM payment_concern_timeline_events
             WHERE concern_id = ?
             ORDER BY event_id ASC"
        );
        $timeStmt->execute([$concernId]);
        $timeline = $timeStmt->fetchAll(PDO::FETCH_ASSOC);

        $alertStmt = $this->pdo->prepare(
            "SELECT alert_id, statement_id, match_outcome, candidate_count, candidate_bank_row_ids_json, notified_staff_id, message, created_at
             FROM payment_concern_bank_match_alerts
             WHERE concern_id = ?
             ORDER BY alert_id DESC"
        );
        $alertStmt->execute([$concernId]);
        $bankAlerts = $alertStmt->fetchAll(PDO::FETCH_ASSOC);

        $nowDt = $this->parseManilaDateTime($nowIso);
        $slaDueDt = $row['sla_due_at'] ? new DateTimeImmutable((string) $row['sla_due_at'], new DateTimeZone('Asia/Manila')) : null;
        $isOverdue = $row['sla_completed_at'] === null
            && (int) ($row['sla_is_paused'] ?? 0) === 0
            && $slaDueDt !== null
            && $nowDt > $slaDueDt;

        return [
            'concern_id' => $concernId,
            'workflow_status' => (string) $row['workflow_status'],
            'assigned_staff_id' => $row['assigned_staff_id'] !== null ? (int) $row['assigned_staff_id'] : null,
            'queued_at' => $row['queued_at'],
            'is_duplicate_flagged' => (int) $row['is_duplicate_flagged'] === 1,
            'is_escalated' => (int) $row['is_escalated'] === 1,
            'escalation_reason' => $row['escalation_reason'],
            'reopen_count' => (int) $row['reopen_count'],
            'student_contact' => [
                'student_id' => (int) $row['student_id'],
                'student_number' => (string) $row['student_number_snapshot'],
                'full_name' => (string) $row['full_name'],
            ],
            'student_submitted' => [
                'concern_category' => (string) $row['concern_category'],
                'hellomoney_reference' => (string) $row['hellomoney_reference'],
                'claimed_aub_reference' => $row['claimed_aub_reference'],
                'claimed_payment_date' => (string) $row['claimed_payment_date'],
                'claimed_amount' => (string) $row['claimed_amount'],
                'description' => (string) $row['concern_description'],
                'has_proof_attachment' => (int) $row['has_proof_attachment'] === 1,
                'submitted_at' => (string) $row['submitted_at'],
            ],
            'ocr_evidence' => [
                'ocr_status' => (string) $row['ocr_status'],
                'manual_scan_count' => (int) $row['ocr_manual_scan_count'],
                'last_scanned_at' => $row['ocr_last_scanned_at'],
                'extracted_amount' => $row['extracted_amount'],
                'reference_number' => $row['ocr_ref'],
                'bank_name' => $row['bank_name'],
                'transaction_date' => $row['ocr_date'],
                'transaction_time' => $row['ocr_time'],
                'confidence_score' => $row['confidence_score'],
                'extraction_status' => $row['extraction_status'],
            ],
            'accounting_verified' => [
                'verified_amount' => $row['verified_amount'],
                'verified_payment_date' => $row['verified_payment_date'],
                'verified_aub_reference' => $row['verified_aub_reference'],
                'linked_bank_row_id' => $row['linked_bank_row_id'] !== null ? (int) $row['linked_bank_row_id'] : null,
                'linked_bank_transaction' => $row['linked_bank_row_id'] !== null ? [
                    'bank_row_id' => (int) $row['linked_bank_row_id'],
                    'reference_number' => $row['linked_bank_reference'],
                    'amount' => $row['linked_bank_amount'],
                    'transaction_date' => $row['linked_bank_date'],
                    'transaction_time' => $row['linked_bank_time'],
                    'description' => $row['linked_bank_description'],
                ] : null,
                'verified_payment_channel' => $row['verified_payment_channel'],
                'verification_notes' => $row['verification_notes'],
                'verified_by' => $row['verified_by'] !== null ? (int) $row['verified_by'] : null,
                'verified_at' => $row['verified_at'],
            ],
            'financial_outcome' => [
                'applied_billing_id' => $row['applied_billing_id'] !== null ? (int) $row['applied_billing_id'] : null,
                'applied_payment_id' => $row['applied_payment_id'] !== null ? (int) $row['applied_payment_id'] : null,
                'correction_request_id' => $row['correction_request_id'] !== null ? (int) $row['correction_request_id'] : null,
                'correction_status' => $row['correction_status'],
                'correction_requested_amount' => $row['correction_requested_amount'],
                'correction_reviewer_name' => $row['correction_reviewer_name'],
                'correction_posted_at' => $row['correction_posted_at'],
            ],
            'resolution' => [
                'resolution_summary' => $row['resolution_summary'],
                'resolved_at' => $row['resolved_at'],
                'last_resolution_summary' => $row['last_resolution_summary'],
                'last_resolved_at' => $row['last_resolved_at'],
                'rejection_reason' => $row['rejection_reason'],
                'rejected_at' => $row['rejected_at'],
            ],
            'sla' => [
                'target_business_days' => (int) ($row['target_business_days'] ?? 3),
                'started_at' => $row['sla_started_at'],
                'sla_due_at' => $row['sla_due_at'],
                'is_paused' => (int) ($row['sla_is_paused'] ?? 0) === 1,
                'pause_reason' => $row['sla_pause_reason'],
                'paused_at' => $row['sla_paused_at'],
                'waiting_student_seconds' => (int) ($row['waiting_student_seconds'] ?? 0),
                'waiting_bank_seconds' => (int) ($row['waiting_bank_seconds'] ?? 0),
                'total_paused_seconds' => (int) ($row['total_paused_seconds'] ?? 0),
                'completed_at' => $row['sla_completed_at'],
                'is_overdue' => $isOverdue,
            ],
            'duplicate_links' => $duplicates,
            'assignment_history' => $assignments,
            'timeline' => $timeline,
            'bank_match_alerts' => $bankAlerts,
        ];
    }

    /**
     * Lists overview queue with unassigned FIFO count, SLA status, and availability summary.
     *
     * @return array<string,mixed>
     */
    public function getQueueOverview(?int $assignedStaffId = null, ?string $statusFilter = null): array
    {
        $sql = "SELECT pcw.concern_id, pcw.student_number_snapshot, s.full_name, pcw.concern_category,
                       pcw.hellomoney_reference, pcw.claimed_amount, pcw.claimed_payment_date,
                       pcw.workflow_status, pcw.assigned_staff_id, pcw.queued_at,
                       pcw.is_duplicate_flagged, pcw.is_escalated, pcw.verified_amount,
                       pcw.linked_bank_row_id, pcw.applied_payment_id, pcw.correction_request_id,
                       pc.ocr_status, pc.submitted_at,
                       sla.sla_due_at, sla.is_paused AS sla_is_paused, sla.pause_reason AS sla_pause_reason
                FROM payment_concern_workflows pcw
                INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
                INNER JOIN students s ON s.student_id = pc.student_id
                LEFT JOIN payment_concern_sla_tracking sla ON sla.concern_id = pcw.concern_id
                WHERE 1=1";
        $params = [];
        if ($assignedStaffId !== null && $assignedStaffId > 0) {
            $sql .= ' AND pcw.assigned_staff_id = ?';
            $params[] = $assignedStaffId;
        }
        if ($statusFilter !== null && in_array($statusFilter, self::STATUSES, true)) {
            $sql .= ' AND pcw.workflow_status = ?';
            $params[] = $statusFilter;
        }
        $sql .= ' ORDER BY pcw.is_escalated DESC, pcw.concern_id DESC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $unassignedCount = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM payment_concern_workflows WHERE assigned_staff_id IS NULL AND workflow_status = 'Submitted'"
        )->fetchColumn();

        return [
            'items' => $items,
            'unassigned_queue_count' => $unassignedCount,
            'staff_availability' => $this->availabilityService->listStaffAvailability(),
            'categories' => self::CATEGORIES,
            'statuses' => self::STATUSES,
        ];
    }

    /**
     * Adds N business days (skipping Saturday and Sunday) in Asia/Manila.
     */
    public static function addBusinessDays(DateTimeImmutable $start, int $businessDays): DateTimeImmutable
    {
        $cursor = $start;
        $added = 0;
        while ($added < $businessDays) {
            $cursor = $cursor->modify('+1 day');
            $dow = (int) $cursor->format('N'); // 1=Mon .. 7=Sun
            if ($dow <= 5) {
                $added++;
            }
        }
        return $cursor;
    }

    /**
     * @return array<string,mixed>
     */
    private function lockWorkflow(int $concernId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pcw.*, pc.student_id, pc.payment_id, pc.verification_status, pc.ocr_status
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             WHERE pcw.concern_id = ?
             FOR UPDATE"
        );
        $stmt->execute([$concernId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new PaymentConcernWorkflowException('CONCERN_NOT_FOUND', 'Payment concern workflow record not found.', 404);
        }
        return $row;
    }

    /**
     * @param list<string> $allowedFrom
     */
    private function assertAllowedTransition(string $currentStatus, array $allowedFrom, string $targetStatus): void
    {
        if (!in_array($currentStatus, $allowedFrom, true)) {
            throw new PaymentConcernWorkflowException(
                'INVALID_STATUS_TRANSITION',
                "Cannot transition Payment Concern from '{$currentStatus}' to '{$targetStatus}'.",
                409
            );
        }
    }

    private function pauseSlaInTx(int $concernId, string $pauseReason, DateTimeImmutable $nowDt): void
    {
        $stmt = $this->pdo->prepare('SELECT is_paused FROM payment_concern_sla_tracking WHERE concern_id = ? FOR UPDATE');
        $stmt->execute([$concernId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['is_paused'] === 1) {
            return;
        }
        $this->pdo->prepare(
            "UPDATE payment_concern_sla_tracking
             SET is_paused = 1, pause_reason = ?, paused_at = ?
             WHERE concern_id = ?"
        )->execute([$pauseReason, $nowDt->format('Y-m-d H:i:s'), $concernId]);
    }

    /**
     * @return array{resumed:bool,paused_seconds_added:int,waiting_student_seconds:int,waiting_bank_seconds:int,total_paused_seconds:int,sla_due_at:string}
     */
    private function resumeSlaInTx(int $concernId, DateTimeImmutable $nowDt): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT is_paused, pause_reason, paused_at, sla_due_at,
                    waiting_student_seconds, waiting_bank_seconds, total_paused_seconds
             FROM payment_concern_sla_tracking
             WHERE concern_id = ?
             FOR UPDATE"
        );
        $stmt->execute([$concernId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'resumed' => false,
                'paused_seconds_added' => 0,
                'waiting_student_seconds' => 0,
                'waiting_bank_seconds' => 0,
                'total_paused_seconds' => 0,
                'sla_due_at' => $nowDt->format('Y-m-d H:i:s'),
            ];
        }
        $waitStudent = (int) $row['waiting_student_seconds'];
        $waitBank = (int) $row['waiting_bank_seconds'];
        $totalPaused = (int) $row['total_paused_seconds'];
        $dueStr = (string) $row['sla_due_at'];

        if ((int) $row['is_paused'] !== 1 || empty($row['paused_at'])) {
            return [
                'resumed' => false,
                'paused_seconds_added' => 0,
                'waiting_student_seconds' => $waitStudent,
                'waiting_bank_seconds' => $waitBank,
                'total_paused_seconds' => $totalPaused,
                'sla_due_at' => $dueStr,
            ];
        }

        $tz = new DateTimeZone('Asia/Manila');
        $pausedAt = new DateTimeImmutable((string) $row['paused_at'], $tz);
        $deltaSeconds = max(0, $nowDt->getTimestamp() - $pausedAt->getTimestamp());

        if ((string) $row['pause_reason'] === 'WAITING_STUDENT') {
            $waitStudent += $deltaSeconds;
        } elseif ((string) $row['pause_reason'] === 'WAITING_BANK') {
            $waitBank += $deltaSeconds;
        }
        $totalPaused += $deltaSeconds;

        $dueDt = new DateTimeImmutable($dueStr, $tz);
        $newDueStr = $dueDt->modify('+' . $deltaSeconds . ' seconds')->format('Y-m-d H:i:s');

        $this->pdo->prepare(
            "UPDATE payment_concern_sla_tracking
             SET is_paused = 0,
                 pause_reason = NULL,
                 paused_at = NULL,
                 waiting_student_seconds = ?,
                 waiting_bank_seconds = ?,
                 total_paused_seconds = ?,
                 sla_due_at = ?
             WHERE concern_id = ?"
        )->execute([$waitStudent, $waitBank, $totalPaused, $newDueStr, $concernId]);

        return [
            'resumed' => true,
            'paused_seconds_added' => $deltaSeconds,
            'waiting_student_seconds' => $waitStudent,
            'waiting_bank_seconds' => $waitBank,
            'total_paused_seconds' => $totalPaused,
            'sla_due_at' => $newDueStr,
        ];
    }

    private function appendTimeline(
        int $concernId,
        string $eventType,
        ?int $actorId,
        string $actorRole,
        ?string $previousStatus,
        ?string $newStatus,
        string $summary,
        array $metadata = []
    ): void {
        $this->pdo->prepare(
            "INSERT INTO payment_concern_timeline_events (
                concern_id, event_type, actor_user_id, actor_role, previous_status, new_status, summary, metadata_json
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $concernId,
            $eventType,
            $actorId,
            $actorRole,
            $previousStatus,
            $newStatus,
            mb_substr($summary, 0, 500),
            $metadata !== [] ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    private function parseManilaDateTime(?string $iso): DateTimeImmutable
    {
        $tz = new DateTimeZone('Asia/Manila');
        if ($iso !== null && trim($iso) !== '') {
            return new DateTimeImmutable($iso, $tz);
        }
        return new DateTimeImmutable('now', $tz);
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function runInTransaction(callable $fn): mixed
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $fn();
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
