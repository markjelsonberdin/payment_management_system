<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/PaymentMoney.php';

/**
 * Phase 3C: Bank Reconciliation Matching, Exception Lifecycle, Statement Completion & Reopening Service.
 *
 * Strictly enforces all finalized SMS2 Bank Reconciliation business rules:
 * - Zero PHP floating-point arithmetic (PaymentMoney integer centavos only).
 * - Multi-attribute matching against BOTH official SMS2 payments (Verified) and pending submissions (Pending).
 * - HelloMoney references and AUB bank references are distinct identifiers (never assumed equal).
 * - Unique candidate is SUGGESTED (never auto-confirmed); authorized Accounting Staff must review & confirm.
 * - Multiple candidates are returned for manual selection.
 * - No candidate / amount discrepancy / near-duplicate creates a structured Reconciliation Exception.
 * - Confirming a match on a Pending payment NEVER posts, approves, allocates, or mutates payments.
 * - Unmatched transactions NEVER auto-create a Payment Concern; staff may explicitly link/create concerns.
 * - One shared canonical bank_statement_rows record may be linked to multiple Payment Concerns via
 *   bank_statement_row_concerns, while keeping 1-to-1 official/pending payment matching (uq_bank_row_payment).
 * - Statement completion is blocked while any row is unmatched/suggested/exception/discrepancy.
 * - Reopening requires a mandatory reason and preserves prior completion + full append-only audit history.
 * - No second-person approval is required.
 */
final class BankReconciliationWorkflowException extends RuntimeException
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

final class BankReconciliationWorkflowService
{
    private const MAX_CENTAVOS = 999999999999;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Runs initial candidate matching & exception creation for a batch of newly imported rows.
     *
     * @param list<int> $bankRowIds
     * @return array{rows_evaluated:int,suggested:int,exceptions_created:int,discrepancies:int,near_duplicates:int}
     */
    public function evaluateStatementRows(int $statementId, array $bankRowIds, int $actorId): array
    {
        $summary = [
            'rows_evaluated' => 0,
            'suggested' => 0,
            'exceptions_created' => 0,
            'discrepancies' => 0,
            'near_duplicates' => 0,
        ];
        foreach ($bankRowIds as $rowId) {
            $res = $this->evaluateRowCandidates((int) $rowId, true, $actorId);
            $summary['rows_evaluated']++;
            if ($res['outcome'] === 'UNIQUE_SUGGESTION') {
                $summary['suggested']++;
            } elseif ($res['outcome'] === 'AMOUNT_DISCREPANCY') {
                $summary['discrepancies']++;
                $summary['exceptions_created']++;
            } elseif ($res['outcome'] === 'NEAR_DUPLICATE_REVIEW') {
                $summary['near_duplicates']++;
                $summary['exceptions_created']++;
            } elseif (in_array($res['outcome'], ['NO_CANDIDATE', 'MULTIPLE_CANDIDATES'], true)) {
                $summary['exceptions_created']++;
            }
        }
        return $summary;
    }

    /**
     * Multi-attribute candidate matcher against official SMS2 payments (Verified) and pending submissions (Pending).
     * Never auto-confirms, never posts, never allocates, never auto-creates a Payment Concern.
     *
     * @return array<string,mixed>
     */
    public function evaluateRowCandidates(int $bankRowId, bool $persistState = true, ?int $actorId = null): array
    {
        $row = $this->loadBankRow($bankRowId);
        if (!$row) {
            throw new BankReconciliationWorkflowException('BANK_ROW_NOT_FOUND', 'Bank transaction row not found.', 404);
        }

        $bankCentavos = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toCentavos();
        $bankDate = (string) $row['transaction_date'];
        $bankRef = strtoupper(trim((string) ($row['reference_number'] ?? '')));
        $bankDesc = strtoupper(trim((string) ($row['description'] ?? '')));
        $isNearDup = (int) $row['is_near_duplicate'] === 1;

        // Fetch eligible official (Verified) and pending (Pending) payments not already matched to another bank row
        $dateFrom = (new DateTimeImmutable($bankDate))->modify('-2 days')->format('Y-m-d');
        $dateTo = (new DateTimeImmutable($bankDate))->modify('+2 days')->format('Y-m-d');

        $pStmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.student_id, p.billing_id, p.amount, p.payment_date,
                    p.payment_status, p.payment_method, p.payment_channel, p.transaction_type,
                    p.reference_number, p.receipt_number,
                    s.student_number, s.full_name
             FROM payments p
             INNER JOIN students s ON s.student_id = p.student_id
             LEFT JOIN bank_statement_rows bsr ON bsr.matched_payment_id = p.payment_id
             WHERE p.payment_status IN ('Verified', 'Pending')
               AND (bsr.id IS NULL OR bsr.id = ?)
               AND (
                   p.payment_date BETWEEN ? AND ?
                   OR UPPER(TRIM(COALESCE(p.reference_number, ''))) = ?
                   OR p.amount = ?
               )
             ORDER BY p.payment_id DESC
             LIMIT 250"
        );
        $pStmt->execute([
            $bankRowId,
            $dateFrom,
            $dateTo,
            $bankRef,
            PaymentMoney::fromCentavos($bankCentavos, self::MAX_CENTAVOS)->toDecimalString(),
        ]);
        $payments = $pStmt->fetchAll(PDO::FETCH_ASSOC);

        $candidates = [];
        foreach ($payments as $p) {
            try {
                $payCentavos = PaymentMoney::fromDecimalString((string) $p['amount'], self::MAX_CENTAVOS)->toCentavos();
            } catch (Throwable) {
                continue;
            }
            $payRef = strtoupper(trim((string) ($p['reference_number'] ?? '')));
            $payDate = (string) $p['payment_date'];
            $studentNum = self::normalizeStudentNumber((string) $p['student_number']);

            $refDirectMatch = ($bankRef !== '' && $payRef !== '' && $payRef === $bankRef);
            $refInDescMatch = ($payRef !== '' && $bankDesc !== '' && str_contains($bankDesc, $payRef));
            $studentInDescMatch = ($studentNum !== '' && $this->descriptionContainsStudentNumber($bankDesc, $studentNum));
            $amountExactMatch = ($payCentavos === $bankCentavos);
            $dateExactMatch = ($payDate === $bankDate);
            $dateNearMatch = ($payDate >= $dateFrom && $payDate <= $dateTo);

            // Must have meaningful multi-attribute overlap
            $isCandidate = $refDirectMatch
                || $refInDescMatch
                || ($studentInDescMatch && ($amountExactMatch || $dateExactMatch))
                || ($amountExactMatch && $dateExactMatch);

            if (!$isCandidate) {
                continue;
            }

            $score = 0;
            $matchedFields = [];
            if ($refDirectMatch) {
                $score += 45;
                $matchedFields[] = 'aub_reference';
            }
            if ($refInDescMatch && !$refDirectMatch) {
                $score += 35;
                $matchedFields[] = 'payment_reference_in_description';
            }
            if ($studentInDescMatch) {
                $score += 25;
                $matchedFields[] = 'student_number';
            }
            if ($amountExactMatch) {
                $score += 25;
                $matchedFields[] = 'amount';
            }
            if ($dateExactMatch) {
                $score += 15;
                $matchedFields[] = 'transaction_date';
            } elseif ($dateNearMatch) {
                $score += 5;
                $matchedFields[] = 'near_date';
            }

            $diffCentavos = $bankCentavos - $payCentavos;
            $diffDecimal = ($diffCentavos < 0 ? '-' : '')
                . PaymentMoney::fromCentavos(abs($diffCentavos), self::MAX_CENTAVOS)->toDecimalString();

            $candidates[] = [
                'payment_id' => (int) $p['payment_id'],
                'student_id' => (int) $p['student_id'],
                'billing_id' => (int) $p['billing_id'],
                'student_number' => (string) $p['student_number'],
                'student_name' => (string) $p['full_name'],
                'target_type' => (string) $p['payment_status'] === 'Verified' ? 'OFFICIAL_PAYMENT' : 'PENDING_PAYMENT',
                'payment_status' => (string) $p['payment_status'],
                'payment_channel' => (string) $p['payment_channel'],
                'reference_number' => (string) ($p['reference_number'] ?? ''),
                'amount' => PaymentMoney::fromCentavos($payCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                'amount_centavos' => $payCentavos,
                'payment_date' => $payDate,
                'amount_match' => $amountExactMatch,
                'has_amount_discrepancy' => !$amountExactMatch,
                'discrepancy_centavos' => $diffCentavos,
                'discrepancy_amount' => $diffDecimal,
                'matched_attributes' => $matchedFields,
                'score' => $score,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            return ($b['score'] <=> $a['score'])
                ?: ($b['amount_match'] <=> $a['amount_match'])
                ?: ($b['payment_id'] <=> $a['payment_id']);
        });

        $outcome = 'NO_CANDIDATE';
        $rowStatus = 'Exception';
        $exceptionType = 'UNMATCHED';
        $discrepancyCandidate = null;
        $message = 'No matching SMS2 payment record found; Reconciliation Exception created.';

        if ($isNearDup) {
            $outcome = 'NEAR_DUPLICATE_REVIEW';
            $rowStatus = 'Exception';
            $exceptionType = 'NEAR_DUPLICATE';
            $message = 'Flagged as possible near-duplicate transaction. Manual investigation required.';
        } elseif (count($candidates) === 0) {
            $outcome = 'NO_CANDIDATE';
            $rowStatus = 'Exception';
            $exceptionType = 'UNMATCHED';
        } else {
            $exactCandidates = array_values(array_filter($candidates, static fn(array $c): bool => $c['amount_match'] === true));
            $strongDiscrepancyCandidates = array_values(array_filter($candidates, static function (array $c): bool {
                if ($c['has_amount_discrepancy'] !== true) {
                    return false;
                }
                return in_array('aub_reference', $c['matched_attributes'], true)
                    || in_array('payment_reference_in_description', $c['matched_attributes'], true);
            }));

            if (count($exactCandidates) === 1) {
                $outcome = 'UNIQUE_SUGGESTION';
                $rowStatus = 'Suggested';
                $exceptionType = null;
                $candidates = $exactCandidates;
                $message = 'One candidate payment found (' . $exactCandidates[0]['target_type'] . ' #' . $exactCandidates[0]['payment_id'] . '). Staff review and manual confirmation required.';
            } elseif (count($exactCandidates) > 1) {
                $directRefExact = array_values(array_filter($exactCandidates, static fn(array $c): bool => in_array('aub_reference', $c['matched_attributes'], true)));
                if (count($directRefExact) === 1) {
                    $outcome = 'UNIQUE_SUGGESTION';
                    $rowStatus = 'Suggested';
                    $exceptionType = null;
                    $candidates = $directRefExact;
                    $message = 'One exact AUB reference and amount candidate found (' . $directRefExact[0]['target_type'] . ' #' . $directRefExact[0]['payment_id'] . '). Staff review and manual confirmation required.';
                } else {
                    $outcome = 'MULTIPLE_CANDIDATES';
                    $rowStatus = 'Exception';
                    $exceptionType = 'MULTIPLE_CANDIDATES';
                    $candidates = $exactCandidates;
                    $message = count($exactCandidates) . ' exact-amount candidate payments found. Manual staff selection required.';
                }
            } elseif (count($strongDiscrepancyCandidates) >= 1) {
                $outcome = 'AMOUNT_DISCREPANCY';
                $rowStatus = 'Discrepancy';
                $exceptionType = 'AMOUNT_DISCREPANCY';
                $discrepancyCandidate = $strongDiscrepancyCandidates[0];
                $candidates = $strongDiscrepancyCandidates;
                $message = 'Amount discrepancy detected against Payment #' . $discrepancyCandidate['payment_id'] . ' (Diff: PHP ' . $discrepancyCandidate['discrepancy_amount'] . '). Flagged for investigation.';
            } else {
                // Only weak non-exact student+date rows (different amount & different ref) -> treat as Unmatched Exception
                $outcome = 'NO_CANDIDATE';
                $rowStatus = 'Exception';
                $exceptionType = 'UNMATCHED';
                $candidates = [];
                $message = 'No matching SMS2 payment record found; Reconciliation Exception created.';
            }
        }

        // Persist only if the row is not already finalized (Matched or Not Applicable)
        $currentStatus = (string) $row['status'];
        if ($persistState && !in_array($currentStatus, ['Matched', 'Not Applicable'], true)) {
            $ownsTx = !$this->pdo->inTransaction();
            if ($ownsTx) {
                $this->pdo->beginTransaction();
            }
            try {
                $hasDisc = $outcome === 'AMOUNT_DISCREPANCY' ? 1 : 0;
                $discAmt = $discrepancyCandidate !== null ? $discrepancyCandidate['discrepancy_amount'] : null;

                $this->pdo->prepare(
                    "UPDATE bank_statement_rows
                     SET status = ?,
                         has_amount_discrepancy = ?,
                         discrepancy_amount = ?
                     WHERE id = ?"
                )->execute([$rowStatus, $hasDisc, $discAmt, $bankRowId]);

                if ($exceptionType !== null) {
                    $this->upsertExceptionInTx(
                        $bankRowId,
                        (int) $row['statement_id'],
                        $exceptionType,
                        $discrepancyCandidate !== null ? (int) $discrepancyCandidate['payment_id'] : null,
                        $discrepancyCandidate !== null ? (string) $discrepancyCandidate['amount'] : null,
                        PaymentMoney::fromCentavos($bankCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                        $discAmt,
                        $isNearDup ? (string) ($row['near_duplicate_notes'] ?? $message) : $message
                    );
                }

                $this->appendEvent(
                    (int) $row['statement_id'],
                    $bankRowId,
                    null,
                    'CANDIDATE_EVALUATION_' . $outcome,
                    $actorId,
                    $actorId ? 'accounting_officer' : 'system',
                    $currentStatus,
                    $rowStatus,
                    null,
                    $message,
                    [
                        'candidate_count' => count($candidates),
                        'candidate_payment_ids' => array_column($candidates, 'payment_id'),
                        'auto_confirmed' => false,
                    ]
                );

                if ($ownsTx) {
                    $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($ownsTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return [
            'bank_row_id' => $bankRowId,
            'statement_id' => (int) $row['statement_id'],
            'outcome' => $outcome,
            'row_status' => in_array($currentStatus, ['Matched', 'Not Applicable'], true) ? $currentStatus : $rowStatus,
            'message' => $message,
            'candidate_count' => count($candidates),
            'candidates' => $candidates,
            'auto_confirmed' => false,
            'auto_posted' => false,
            'concern_auto_created' => false,
        ];
    }

    /**
     * Search official (Verified) and pending (Pending) payments during exception investigation.
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public function searchCandidatePayments(array $filters): array
    {
        $sql = "SELECT p.payment_id, p.student_id, p.billing_id, p.amount, p.payment_date,
                       p.payment_status, p.payment_method, p.payment_channel, p.reference_number,
                       s.student_number, s.full_name, bsr.id AS matched_bank_row_id
                FROM payments p
                INNER JOIN students s ON s.student_id = p.student_id
                LEFT JOIN bank_statement_rows bsr ON bsr.matched_payment_id = p.payment_id
                WHERE p.payment_status IN ('Verified', 'Pending')";
        $params = [];

        $query = trim((string) ($filters['query'] ?? ''));
        if ($query !== '') {
            $like = '%' . $query . '%';
            $sql .= ' AND (s.student_number LIKE ? OR s.full_name LIKE ? OR p.reference_number LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $amountFilter = trim((string) ($filters['amount'] ?? ''));
        if ($amountFilter !== '') {
            $money = PaymentMoney::fromDecimalString($amountFilter, self::MAX_CENTAVOS);
            $sql .= ' AND p.amount = ?';
            $params[] = $money->toDecimalString();
        }
        $statusFilter = trim((string) ($filters['payment_status'] ?? ''));
        if (in_array($statusFilter, ['Verified', 'Pending'], true)) {
            $sql .= ' AND p.payment_status = ?';
            $params[] = $statusFilter;
        }
        if (($filters['only_unmatched'] ?? true) === true) {
            $sql .= ' AND bsr.id IS NULL';
        }
        $sql .= ' ORDER BY p.payment_id DESC LIMIT 100';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $p): array {
            $money = PaymentMoney::fromDecimalString((string) $p['amount'], self::MAX_CENTAVOS);
            return [
                'payment_id' => (int) $p['payment_id'],
                'student_id' => (int) $p['student_id'],
                'billing_id' => (int) $p['billing_id'],
                'student_number' => (string) $p['student_number'],
                'student_name' => (string) $p['full_name'],
                'target_type' => (string) $p['payment_status'] === 'Verified' ? 'OFFICIAL_PAYMENT' : 'PENDING_PAYMENT',
                'payment_status' => (string) $p['payment_status'],
                'payment_channel' => (string) $p['payment_channel'],
                'reference_number' => (string) ($p['reference_number'] ?? ''),
                'amount' => $money->toDecimalString(),
                'payment_date' => (string) $p['payment_date'],
                'already_matched_bank_row_id' => $p['matched_bank_row_id'] !== null ? (int) $p['matched_bank_row_id'] : null,
            ];
        }, $rows);
    }

    /**
     * Manual confirmation of a bank transaction match against an official (Verified) or pending (Pending) payment.
     *
     * STRICT INVARIANTS:
     * - Never modifies `payments`, `billing`, `billing_items`, or `payment_allocations`!
     * - Matching a `Pending` payment NEVER auto-posts, approves, or allocates it!
     * - Enforces 1-to-1 official/pending payment match (`uq_bank_row_payment`).
     * - If an amount discrepancy exists, requires explicit documented resolution (`discrepancyResolved = true` + notes)
     *   before closing the discrepancy; otherwise flags `Discrepancy` and keeps the exception OPEN.
     *
     * @return array<string,mixed>
     */
    public function confirmMatch(
        int $bankRowId,
        int $paymentId,
        int $actorId,
        string $actorRole,
        string $notes = '',
        bool $discrepancyResolved = false
    ): array {
        if ($bankRowId <= 0 || $paymentId <= 0 || $actorId <= 0) {
            throw new BankReconciliationWorkflowException('INVALID_MATCH_INPUT', 'Valid bank transaction ID, payment ID, and actor are required.', 400);
        }
        $notes = trim($notes);

        return $this->runInTransaction(function () use ($bankRowId, $paymentId, $actorId, $actorRole, $notes, $discrepancyResolved): array {
            $row = $this->lockBankRow($bankRowId);
            $statementId = (int) $row['statement_id'];
            $this->assertStatementMutable($statementId);

            if ((string) $row['status'] === 'Not Applicable') {
                throw new BankReconciliationWorkflowException('ROW_NOT_APPLICABLE', 'Transaction is marked Not Applicable. Unmark or reopen investigation before matching.', 409);
            }
            if ($row['matched_payment_id'] !== null && (int) $row['matched_payment_id'] !== $paymentId) {
                throw new BankReconciliationWorkflowException('ROW_ALREADY_MATCHED', 'This bank transaction is already confirmed against Payment #' . (int) $row['matched_payment_id'] . '. Unlink first with a mandatory reason.', 409);
            }

            // Lock target payment read-only check (NEVER mutate payments!)
            $pStmt = $this->pdo->prepare(
                "SELECT payment_id, student_id, amount, payment_status, reference_number, payment_date
                 FROM payments
                 WHERE payment_id = ?
                 FOR UPDATE"
            );
            $pStmt->execute([$paymentId]);
            $payment = $pStmt->fetch(PDO::FETCH_ASSOC);
            if (!$payment) {
                throw new BankReconciliationWorkflowException('PAYMENT_NOT_FOUND', 'Target SMS2 payment record not found.', 404);
            }
            if (!in_array((string) $payment['payment_status'], ['Verified', 'Pending'], true)) {
                throw new BankReconciliationWorkflowException('PAYMENT_STATUS_INELIGIBLE', 'Only Verified or Pending payment records can be matched (status: ' . $payment['payment_status'] . ').', 409);
            }

            // Check 1-to-1 constraint (payment not already linked to another bank row)
            $otherStmt = $this->pdo->prepare('SELECT id FROM bank_statement_rows WHERE matched_payment_id = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $otherStmt->execute([$paymentId, $bankRowId]);
            $otherRowId = $otherStmt->fetchColumn();
            if ($otherRowId !== false) {
                throw new BankReconciliationWorkflowException('PAYMENT_ALREADY_MATCHED', 'Payment #' . $paymentId . ' is already matched to Bank Row #' . (int) $otherRowId . '.', 409);
            }

            $bankCentavos = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toCentavos();
            $payCentavos = PaymentMoney::fromDecimalString((string) $payment['amount'], self::MAX_CENTAVOS)->toCentavos();
            $diffCentavos = $bankCentavos - $payCentavos;
            $hasDiscrepancy = ($diffCentavos !== 0);
            $diffDecimal = ($diffCentavos < 0 ? '-' : '')
                . PaymentMoney::fromCentavos(abs($diffCentavos), self::MAX_CENTAVOS)->toDecimalString();
            $targetType = (string) $payment['payment_status'] === 'Verified' ? 'OFFICIAL_PAYMENT' : 'PENDING_PAYMENT';
            $prevStatus = (string) $row['status'];

            // Amount discrepancy handling (Rule B.6 & C.6):
            // If amounts differ and discrepancy is NOT documented as verified/resolved, keep open as Discrepancy!
            if ($hasDiscrepancy && (!$discrepancyResolved || $notes === '')) {
                $this->pdo->prepare(
                    "UPDATE bank_statement_rows
                     SET status = 'Discrepancy',
                         has_amount_discrepancy = 1,
                         discrepancy_amount = ?,
                         discrepancy_resolved_at = NULL
                     WHERE id = ?"
                )->execute([$diffDecimal, $bankRowId]);

                $excId = $this->upsertExceptionInTx(
                    $bankRowId,
                    $statementId,
                    'AMOUNT_DISCREPANCY',
                    $paymentId,
                    PaymentMoney::fromCentavos($payCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                    PaymentMoney::fromCentavos($bankCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                    $diffDecimal,
                    $notes !== '' ? $notes : 'Amount discrepancy requires documented investigation and verification before resolution.'
                );

                $this->appendEvent(
                    $statementId,
                    $bankRowId,
                    $excId,
                    'AMOUNT_DISCREPANCY_FLAGGED',
                    $actorId,
                    $actorRole,
                    $prevStatus,
                    'Discrepancy',
                    $notes !== '' ? $notes : null,
                    'Amount discrepancy flagged between Bank Row #' . $bankRowId . ' and Payment #' . $paymentId . ' (Diff: PHP ' . $diffDecimal . '). Remains open until verified.',
                    [
                        'payment_id' => $paymentId,
                        'bank_amount' => PaymentMoney::fromCentavos($bankCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                        'payment_amount' => PaymentMoney::fromCentavos($payCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                        'discrepancy_amount' => $diffDecimal,
                    ]
                );

                return [
                    'bank_row_id' => $bankRowId,
                    'statement_id' => $statementId,
                    'status' => 'Discrepancy',
                    'matched_payment_id' => null,
                    'has_amount_discrepancy' => true,
                    'discrepancy_amount' => $diffDecimal,
                    'discrepancy_resolved' => false,
                    'exception_id' => $excId,
                    'payment_auto_posted' => false,
                    'payment_auto_allocated' => false,
                ];
            }

            $nowStr = $this->nowManila();
            $this->pdo->prepare(
                "UPDATE bank_statement_rows
                 SET status = 'Matched',
                     matched_payment_id = ?,
                     match_target_type = ?,
                     matched_by = ?,
                     matched_at = ?,
                     has_amount_discrepancy = ?,
                     discrepancy_amount = ?,
                     discrepancy_resolved_at = ?
                 WHERE id = ?"
            )->execute([
                $paymentId,
                $targetType,
                $actorId,
                $nowStr,
                $hasDiscrepancy ? 1 : 0,
                $hasDiscrepancy ? $diffDecimal : null,
                $hasDiscrepancy ? $nowStr : null,
                $bankRowId,
            ]);

            // Resolve any open exception on this row
            $this->pdo->prepare(
                "UPDATE bank_reconciliation_exceptions
                 SET status = 'Resolved',
                     related_payment_id = ?,
                     resolution_notes = ?,
                     resolved_by = ?,
                     resolved_at = ?
                 WHERE bank_row_id = ?"
            )->execute([
                $paymentId,
                $notes !== '' ? $notes : 'Matched and confirmed against ' . $targetType . ' #' . $paymentId,
                $actorId,
                $nowStr,
                $bankRowId,
            ]);

            $this->appendEvent(
                $statementId,
                $bankRowId,
                null,
                $hasDiscrepancy ? 'DISCREPANCY_RESOLVED_AND_MATCHED' : 'MATCH_CONFIRMED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Matched',
                $notes !== '' ? $notes : null,
                'Confirmed match: Bank Row #' . $bankRowId . ' <-> ' . $targetType . ' #' . $paymentId
                    . ($hasDiscrepancy ? ' (Discrepancy PHP ' . $diffDecimal . ' documented & resolved)' : '') . '.',
                [
                    'payment_id' => $paymentId,
                    'target_type' => $targetType,
                    'payment_status_unchanged' => (string) $payment['payment_status'],
                    'has_amount_discrepancy' => $hasDiscrepancy,
                    'discrepancy_amount' => $hasDiscrepancy ? $diffDecimal : null,
                    'payment_auto_posted' => false,
                    'payment_auto_allocated' => false,
                ]
            );

            return [
                'bank_row_id' => $bankRowId,
                'statement_id' => $statementId,
                'status' => 'Matched',
                'matched_payment_id' => $paymentId,
                'match_target_type' => $targetType,
                'payment_status_unchanged' => (string) $payment['payment_status'],
                'has_amount_discrepancy' => $hasDiscrepancy,
                'discrepancy_amount' => $hasDiscrepancy ? $diffDecimal : null,
                'discrepancy_resolved' => $hasDiscrepancy,
                'payment_auto_posted' => false,
                'payment_auto_allocated' => false,
            ];
        });
    }

    /**
     * Unlinks/corrects a confirmed bank-to-payment match with a mandatory recorded reason.
     *
     * @return array<string,mixed>
     */
    public function unlinkMatch(int $bankRowId, int $actorId, string $actorRole, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new BankReconciliationWorkflowException('UNLINK_REASON_REQUIRED', 'A mandatory reason (1-500 characters) is required to unlink a confirmed match.');
        }

        return $this->runInTransaction(function () use ($bankRowId, $actorId, $actorRole, $reason): array {
            $row = $this->lockBankRow($bankRowId);
            $statementId = (int) $row['statement_id'];
            $this->assertStatementMutable($statementId);

            if ($row['matched_payment_id'] === null) {
                throw new BankReconciliationWorkflowException('ROW_NOT_MATCHED', 'This bank transaction does not have a confirmed payment match to unlink.', 409);
            }
            $prevPaymentId = (int) $row['matched_payment_id'];
            $prevStatus = (string) $row['status'];

            $this->pdo->prepare(
                "UPDATE bank_statement_rows
                 SET status = 'Exception',
                     matched_payment_id = NULL,
                     match_target_type = NULL,
                     matched_by = NULL,
                     matched_at = NULL,
                     has_amount_discrepancy = 0,
                     discrepancy_amount = NULL,
                     discrepancy_resolved_at = NULL
                 WHERE id = ?"
            )->execute([$bankRowId]);

            $bankDecimal = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toDecimalString();
            $excId = $this->upsertExceptionInTx($bankRowId, $statementId, 'UNMATCHED', null, null, $bankDecimal, null, 'Match unlinked: ' . $reason);

            $this->appendEvent(
                $statementId,
                $bankRowId,
                $excId,
                'MATCH_UNLINKED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Exception',
                $reason,
                'Unlinked Bank Row #' . $bankRowId . ' from Payment #' . $prevPaymentId . '. Reason: ' . mb_substr($reason, 0, 300),
                ['previous_payment_id' => $prevPaymentId, 'reason' => $reason]
            );

            return [
                'bank_row_id' => $bankRowId,
                'statement_id' => $statementId,
                'previous_payment_id' => $prevPaymentId,
                'status' => 'Exception',
                'exception_id' => $excId,
                'reason' => $reason,
            ];
        });
    }

    /**
     * Records investigation notes on an open Reconciliation Exception.
     *
     * @return array<string,mixed>
     */
    public function investigateException(int $bankRowId, int $actorId, string $actorRole, string $notes): array
    {
        $notes = trim($notes);
        if ($notes === '' || mb_strlen($notes) > 2000) {
            throw new BankReconciliationWorkflowException('INVESTIGATION_NOTES_REQUIRED', 'Investigation notes (1-2000 characters) are required.');
        }

        return $this->runInTransaction(function () use ($bankRowId, $actorId, $actorRole, $notes): array {
            $row = $this->lockBankRow($bankRowId);
            $statementId = (int) $row['statement_id'];
            $this->assertStatementMutable($statementId);

            $eStmt = $this->pdo->prepare('SELECT * FROM bank_reconciliation_exceptions WHERE bank_row_id = ? FOR UPDATE');
            $eStmt->execute([$bankRowId]);
            $exc = $eStmt->fetch(PDO::FETCH_ASSOC);
            if (!$exc) {
                $bankDecimal = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toDecimalString();
                $excId = $this->upsertExceptionInTx($bankRowId, $statementId, 'UNMATCHED', null, null, $bankDecimal, null, $notes);
                $prevExcStatus = 'Open';
            } else {
                $excId = (int) $exc['exception_id'];
                $prevExcStatus = (string) $exc['status'];
            }

            $this->pdo->prepare(
                "UPDATE bank_reconciliation_exceptions
                 SET status = 'Investigating',
                     investigation_notes = ?
                 WHERE exception_id = ?"
            )->execute([$notes, $excId]);

            $this->appendEvent(
                $statementId,
                $bankRowId,
                $excId,
                'EXCEPTION_INVESTIGATED',
                $actorId,
                $actorRole,
                $prevExcStatus,
                'Investigating',
                null,
                'Recorded investigation notes on Exception #' . $excId . ': ' . mb_substr($notes, 0, 300),
                ['notes' => $notes]
            );

            return [
                'exception_id' => $excId,
                'bank_row_id' => $bankRowId,
                'status' => 'Investigating',
                'investigation_notes' => $notes,
            ];
        });
    }

    /**
     * Marks a bank transaction unrelated to student payments as Not Applicable with a mandatory reason.
     *
     * @return array<string,mixed>
     */
    public function markNotApplicable(int $bankRowId, int $actorId, string $actorRole, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new BankReconciliationWorkflowException('NA_REASON_REQUIRED', 'A mandatory reason (1-500 characters) is required to mark a transaction Not Applicable.');
        }

        return $this->runInTransaction(function () use ($bankRowId, $actorId, $actorRole, $reason): array {
            $row = $this->lockBankRow($bankRowId);
            $statementId = (int) $row['statement_id'];
            $this->assertStatementMutable($statementId);

            if ($row['matched_payment_id'] !== null) {
                throw new BankReconciliationWorkflowException('ROW_ALREADY_MATCHED', 'Unlink the confirmed payment match before marking this transaction Not Applicable.', 409);
            }

            $prevStatus = (string) $row['status'];
            $nowStr = $this->nowManila();

            $this->pdo->prepare(
                "UPDATE bank_statement_rows
                 SET status = 'Not Applicable',
                     not_applicable_reason = ?,
                     not_applicable_by = ?,
                     not_applicable_at = ?,
                     has_amount_discrepancy = 0,
                     discrepancy_amount = NULL,
                     discrepancy_resolved_at = NULL
                 WHERE id = ?"
            )->execute([$reason, $actorId, $nowStr, $bankRowId]);

            $this->pdo->prepare(
                "UPDATE bank_reconciliation_exceptions
                 SET status = 'Not Applicable',
                     resolution_notes = ?,
                     resolved_by = ?,
                     resolved_at = ?
                 WHERE bank_row_id = ?"
            )->execute([$reason, $actorId, $nowStr, $bankRowId]);

            $this->appendEvent(
                $statementId,
                $bankRowId,
                null,
                'MARKED_NOT_APPLICABLE',
                $actorId,
                $actorRole,
                $prevStatus,
                'Not Applicable',
                $reason,
                'Marked Bank Row #' . $bankRowId . ' as Not Applicable. Reason: ' . mb_substr($reason, 0, 300),
                ['reason' => $reason]
            );

            return [
                'bank_row_id' => $bankRowId,
                'statement_id' => $statementId,
                'status' => 'Not Applicable',
                'not_applicable_reason' => $reason,
                'not_applicable_at' => $nowStr,
            ];
        });
    }

    /**
     * Explicitly links an existing Payment Concern to a canonical shared bank transaction (Rule C.8 & D.7).
     * Supports linking MULTIPLE Payment Concerns to ONE shared bank_statement_rows record!
     *
     * @return array<string,mixed>
     */
    public function linkConcernToBankRow(int $bankRowId, int $concernId, int $actorId, string $actorRole, string $notes = ''): array
    {
        if ($bankRowId <= 0 || $concernId <= 0 || $actorId <= 0) {
            throw new BankReconciliationWorkflowException('INVALID_CONCERN_LINK', 'Valid bank row ID, concern ID, and actor are required.', 400);
        }

        return $this->runInTransaction(function () use ($bankRowId, $concernId, $actorId, $actorRole, $notes): array {
            $row = $this->lockBankRow($bankRowId);
            $statementId = (int) $row['statement_id'];

            $cStmt = $this->pdo->prepare('SELECT concern_id FROM payment_concerns WHERE concern_id = ? LIMIT 1');
            $cStmt->execute([$concernId]);
            if (!$cStmt->fetchColumn()) {
                throw new BankReconciliationWorkflowException('CONCERN_NOT_FOUND', 'Payment concern #' . $concernId . ' not found.', 404);
            }

            $this->pdo->prepare(
                "INSERT INTO bank_statement_row_concerns (bank_row_id, concern_id, linked_by, link_source, notes)
                 VALUES (?, ?, ?, 'MANUAL_RECON', ?)
                 ON DUPLICATE KEY UPDATE notes = VALUES(notes), linked_by = VALUES(linked_by)"
            )->execute([$bankRowId, $concernId, $actorId, $notes !== '' ? mb_substr($notes, 0, 500) : null]);

            // Update Payment Concern workflow linked_bank_row_id if workflow table exists (never auto-resolves or reassigns!)
            $wfCheck = $this->pdo->query("SHOW TABLES LIKE 'payment_concern_workflows'");
            if ($wfCheck && $wfCheck->fetchColumn()) {
                $this->pdo->prepare(
                    'UPDATE payment_concern_workflows SET linked_bank_row_id = ? WHERE concern_id = ?'
                )->execute([$bankRowId, $concernId]);
            }

            $this->appendEvent(
                $statementId,
                $bankRowId,
                null,
                'CONCERN_LINKED',
                $actorId,
                $actorRole,
                (string) $row['status'],
                (string) $row['status'],
                $notes !== '' ? $notes : null,
                'Explicitly linked shared Bank Row #' . $bankRowId . ' to Payment Concern #' . $concernId . '.',
                ['concern_id' => $concernId]
            );

            $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM bank_statement_row_concerns WHERE bank_row_id = ?');
            $countStmt->execute([$bankRowId]);

            return [
                'bank_row_id' => $bankRowId,
                'concern_id' => $concernId,
                'total_linked_concerns' => (int) $countStmt->fetchColumn(),
                'concern_auto_resolved' => false,
            ];
        });
    }

    /**
     * Completes a Bank Statement reconciliation ONLY when all transactions are accounted for
     * (Matched & confirmed OR Exception investigated & resolved OR Not Applicable with reason)
     * and zero open exceptions or unresolved amount discrepancies remain (Rules E.1-E.5).
     *
     * @return array<string,mixed>
     */
    public function completeStatement(int $statementId, int $actorId, string $actorRole): array
    {
        return $this->runInTransaction(function () use ($statementId, $actorId, $actorRole): array {
            $sStmt = $this->pdo->prepare('SELECT * FROM bank_statements WHERE id = ? FOR UPDATE');
            $sStmt->execute([$statementId]);
            $statement = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$statement) {
                throw new BankReconciliationWorkflowException('STATEMENT_NOT_FOUND', 'Bank statement not found.', 404);
            }
            $prevStatus = (string) $statement['status'];
            if ($prevStatus === 'Completed') {
                throw new BankReconciliationWorkflowException('STATEMENT_ALREADY_COMPLETED', 'This bank statement is already Completed.', 409);
            }
            if ($prevStatus === 'Failed') {
                throw new BankReconciliationWorkflowException('STATEMENT_FAILED', 'A failed bank statement import cannot be completed.', 409);
            }

            // Lock all rows belonging to this statement
            $rStmt = $this->pdo->prepare(
                "SELECT id, status, has_amount_discrepancy, discrepancy_resolved_at, not_applicable_reason
                 FROM bank_statement_rows
                 WHERE statement_id = ?
                 FOR UPDATE"
            );
            $rStmt->execute([$statementId]);
            $rows = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                throw new BankReconciliationWorkflowException('STATEMENT_EMPTY', 'Cannot complete a bank statement with zero imported transactions.', 409);
            }

            $unaccounted = 0;
            $unresolvedDiscrepancies = 0;
            $missingNaReason = 0;
            foreach ($rows as $r) {
                $st = (string) $r['status'];
                if (!in_array($st, ['Matched', 'Not Applicable'], true)) {
                    $unaccounted++;
                }
                if ((int) $r['has_amount_discrepancy'] === 1 && empty($r['discrepancy_resolved_at'])) {
                    $unresolvedDiscrepancies++;
                }
                if ($st === 'Not Applicable' && trim((string) ($r['not_applicable_reason'] ?? '')) === '') {
                    $missingNaReason++;
                }
            }

            $eStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bank_reconciliation_exceptions
                 WHERE statement_id = ? AND status IN ('Open', 'Investigating')"
            );
            $eStmt->execute([$statementId]);
            $openExceptions = (int) $eStmt->fetchColumn();

            if ($unresolvedDiscrepancies > 0) {
                throw new BankReconciliationWorkflowException(
                    'UNRESOLVED_DISCREPANCIES_BLOCK_COMPLETION',
                    "Cannot complete statement #{$statementId}: {$unresolvedDiscrepancies} unresolved amount discrepancy(ies) remain.",
                    409
                );
            }
            if ($openExceptions > 0) {
                throw new BankReconciliationWorkflowException(
                    'OPEN_EXCEPTIONS_BLOCK_COMPLETION',
                    "Cannot complete statement #{$statementId}: {$openExceptions} unresolved reconciliation exception(s) remain.",
                    409
                );
            }
            if ($unaccounted > 0) {
                throw new BankReconciliationWorkflowException(
                    'UNACCOUNTED_TRANSACTIONS_BLOCK_COMPLETION',
                    "Cannot complete statement #{$statementId}: {$unaccounted} transaction(s) are not yet matched or marked Not Applicable.",
                    409
                );
            }
            if ($missingNaReason > 0) {
                throw new BankReconciliationWorkflowException(
                    'MISSING_NA_REASON_BLOCKS_COMPLETION',
                    "Cannot complete statement #{$statementId}: {$missingNaReason} Not Applicable transaction(s) lack a documented reason.",
                    409
                );
            }

            $nowStr = $this->nowManila();
            $this->pdo->prepare(
                "UPDATE bank_statements
                 SET status = 'Completed', completed_by = ?, completed_at = ?
                 WHERE id = ?"
            )->execute([$actorId, $nowStr, $statementId]);

            $this->appendEvent(
                $statementId,
                null,
                null,
                'STATEMENT_COMPLETED',
                $actorId,
                $actorRole,
                $prevStatus,
                'Completed',
                null,
                'Completed Bank Statement #' . $statementId . ' (' . count($rows) . ' transactions accounted for).',
                ['total_transactions' => count($rows), 'completed_at' => $nowStr]
            );

            return [
                'statement_id' => $statementId,
                'previous_status' => $prevStatus,
                'status' => 'Completed',
                'completed_by' => $actorId,
                'completed_at' => $nowStr,
                'total_transactions' => count($rows),
            ];
        });
    }

    /**
     * Reopens a Completed Bank Statement reconciliation with a mandatory reason, preserving prior history (Rules E.4-E.5).
     *
     * @return array<string,mixed>
     */
    public function reopenStatement(int $statementId, int $actorId, string $actorRole, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new BankReconciliationWorkflowException('REOPEN_REASON_REQUIRED', 'A mandatory reason (1-500 characters) is required to reopen a completed reconciliation.');
        }

        return $this->runInTransaction(function () use ($statementId, $actorId, $actorRole, $reason): array {
            $sStmt = $this->pdo->prepare('SELECT * FROM bank_statements WHERE id = ? FOR UPDATE');
            $sStmt->execute([$statementId]);
            $statement = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$statement) {
                throw new BankReconciliationWorkflowException('STATEMENT_NOT_FOUND', 'Bank statement not found.', 404);
            }
            if ((string) $statement['status'] !== 'Completed') {
                throw new BankReconciliationWorkflowException('STATEMENT_NOT_COMPLETED', 'Only a Completed bank statement can be reopened.', 409);
            }

            $nowStr = $this->nowManila();
            $newCount = (int) $statement['reopen_count'] + 1;

            // Preserve completed_by & completed_at intact!
            $this->pdo->prepare(
                "UPDATE bank_statements
                 SET status = 'Reopened',
                     reopened_by = ?,
                     reopened_at = ?,
                     reopen_count = ?
                 WHERE id = ?"
            )->execute([$actorId, $nowStr, $newCount, $statementId]);

            $this->appendEvent(
                $statementId,
                null,
                null,
                'STATEMENT_REOPENED',
                $actorId,
                $actorRole,
                'Completed',
                'Reopened',
                $reason,
                'Reopened Bank Statement #' . $statementId . ' (#' . $newCount . '). Reason: ' . mb_substr($reason, 0, 300),
                [
                    'preserved_completed_by' => $statement['completed_by'] !== null ? (int) $statement['completed_by'] : null,
                    'preserved_completed_at' => $statement['completed_at'],
                    'reopen_count' => $newCount,
                ]
            );

            return [
                'statement_id' => $statementId,
                'previous_status' => 'Completed',
                'status' => 'Reopened',
                'reopen_count' => $newCount,
                'preserved_completed_at' => $statement['completed_at'],
                'reopened_at' => $nowStr,
                'reason' => $reason,
            ];
        });
    }

    /**
     * Returns statement overview with exact transaction and exception counts.
     *
     * @return array<string,mixed>
     */
    public function getStatementOverview(int $statementId): array
    {
        $sStmt = $this->pdo->prepare('SELECT * FROM bank_statements WHERE id = ? LIMIT 1');
        $sStmt->execute([$statementId]);
        $statement = $sStmt->fetch(PDO::FETCH_ASSOC);
        if (!$statement) {
            throw new BankReconciliationWorkflowException('STATEMENT_NOT_FOUND', 'Bank statement not found.', 404);
        }

        $countsStmt = $this->pdo->prepare(
            "SELECT
                COUNT(*) AS total_rows,
                SUM(CASE WHEN status = 'Matched' THEN 1 ELSE 0 END) AS matched_count,
                SUM(CASE WHEN status = 'Suggested' THEN 1 ELSE 0 END) AS suggested_count,
                SUM(CASE WHEN status = 'Exception' THEN 1 ELSE 0 END) AS exception_count,
                SUM(CASE WHEN status = 'Discrepancy' THEN 1 ELSE 0 END) AS discrepancy_count,
                SUM(CASE WHEN status = 'Not Applicable' THEN 1 ELSE 0 END) AS not_applicable_count,
                SUM(CASE WHEN status = 'Unmatched' THEN 1 ELSE 0 END) AS unmatched_count,
                SUM(CASE WHEN is_near_duplicate = 1 THEN 1 ELSE 0 END) AS near_duplicate_count,
                SUM(CASE WHEN has_amount_discrepancy = 1 AND discrepancy_resolved_at IS NULL THEN 1 ELSE 0 END) AS unresolved_discrepancy_count
             FROM bank_statement_rows
             WHERE statement_id = ?"
        );
        $countsStmt->execute([$statementId]);
        $counts = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $openExcStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM bank_reconciliation_exceptions WHERE statement_id = ? AND status IN ('Open','Investigating')"
        );
        $openExcStmt->execute([$statementId]);
        $openExceptions = (int) $openExcStmt->fetchColumn();

        $total = (int) ($counts['total_rows'] ?? 0);
        $matched = (int) ($counts['matched_count'] ?? 0);
        $na = (int) ($counts['not_applicable_count'] ?? 0);
        $unresolvedDisc = (int) ($counts['unresolved_discrepancy_count'] ?? 0);

        return [
            'statement' => $statement,
            'counts' => [
                'total' => $total,
                'matched' => $matched,
                'suggested' => (int) ($counts['suggested_count'] ?? 0),
                'exception' => (int) ($counts['exception_count'] ?? 0),
                'discrepancy' => (int) ($counts['discrepancy_count'] ?? 0),
                'not_applicable' => $na,
                'unmatched' => (int) ($counts['unmatched_count'] ?? 0),
                'near_duplicate' => (int) ($counts['near_duplicate_count'] ?? 0),
                'open_exceptions' => $openExceptions,
                'unresolved_discrepancies' => $unresolvedDisc,
            ],
            'can_complete' => $total > 0
                && ($matched + $na) === $total
                && $openExceptions === 0
                && $unresolvedDisc === 0
                && (string) $statement['status'] !== 'Completed',
        ];
    }

    /**
     * Paginated transaction listing with search & filters.
     *
     * @param array<string,mixed> $filters
     * @return array{items:list<array<string,mixed>>,total:int,page:int,page_size:int}
     */
    public function listTransactions(array $filters): array
    {
        $where = ["s.source_bank = 'AUB'"];
        $params = [];

        if (!empty($filters['statement_id'])) {
            $where[] = 'r.statement_id = ?';
            $params[] = (int) $filters['statement_id'];
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, ['Unmatched', 'Suggested', 'Matched', 'Exception', 'Discrepancy', 'Not Applicable'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if (!empty($filters['near_duplicate_only'])) {
            $where[] = 'r.is_near_duplicate = 1';
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(r.reference_number LIKE ? OR r.description LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = max(10, min(100, (int) ($filters['page_size'] ?? 25)));
        $offset = ($page - 1) * $pageSize;

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM bank_statement_rows r INNER JOIN bank_statements s ON s.id = r.statement_id WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT r.id, r.statement_id, s.filename, r.transaction_date, r.transaction_time,
                       r.reference_number, r.description, r.amount, r.status,
                       r.is_near_duplicate, r.near_duplicate_of_row_id, r.near_duplicate_notes,
                       r.matched_payment_id, r.match_target_type, r.matched_by, r.matched_at,
                       r.has_amount_discrepancy, r.discrepancy_amount, r.discrepancy_resolved_at,
                       r.not_applicable_reason,
                       bre.exception_id, bre.exception_type, bre.status AS exception_status,
                       (SELECT COUNT(*) FROM bank_statement_row_concerns c WHERE c.bank_row_id = r.id) AS linked_concern_count
                FROM bank_statement_rows r
                INNER JOIN bank_statements s ON s.id = r.statement_id
                LEFT JOIN bank_reconciliation_exceptions bre ON bre.bank_row_id = r.id
                WHERE {$whereSql}
                ORDER BY r.id DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * Returns full row detail including original raw data, candidates, linked concerns, exception, and audit events.
     *
     * @return array<string,mixed>
     */
    public function getRowDetail(int $bankRowId): array
    {
        $row = $this->loadBankRow($bankRowId);
        if (!$row) {
            throw new BankReconciliationWorkflowException('BANK_ROW_NOT_FOUND', 'Bank transaction row not found.', 404);
        }

        $eval = $this->evaluateRowCandidates($bankRowId, false, null);

        $cStmt = $this->pdo->prepare(
            "SELECT bsrc.link_id, bsrc.concern_id, bsrc.link_source, bsrc.notes, bsrc.linked_at,
                    pc.verification_status
             FROM bank_statement_row_concerns bsrc
             INNER JOIN payment_concerns pc ON pc.concern_id = bsrc.concern_id
             WHERE bsrc.bank_row_id = ?
             ORDER BY bsrc.link_id ASC"
        );
        $cStmt->execute([$bankRowId]);
        $linkedConcerns = $cStmt->fetchAll(PDO::FETCH_ASSOC);

        $eStmt = $this->pdo->prepare('SELECT * FROM bank_reconciliation_exceptions WHERE bank_row_id = ? LIMIT 1');
        $eStmt->execute([$bankRowId]);
        $exception = $eStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        return [
            'row' => $row,
            'candidate_evaluation' => $eval,
            'linked_concerns' => $linkedConcerns,
            'exception' => $exception,
            'audit_events' => $this->getAuditHistory(null, $bankRowId),
        ];
    }

    /**
     * Returns append-only audit trail for a statement and/or specific bank row.
     *
     * @return list<array<string,mixed>>
     */
    public function getAuditHistory(?int $statementId = null, ?int $bankRowId = null): array
    {
        $where = ['1=1'];
        $params = [];
        if ($statementId !== null && $statementId > 0) {
            $where[] = 'statement_id = ?';
            $params[] = $statementId;
        }
        if ($bankRowId !== null && $bankRowId > 0) {
            $where[] = 'bank_row_id = ?';
            $params[] = $bankRowId;
        }
        $sql = 'SELECT * FROM bank_reconciliation_events WHERE ' . implode(' AND ', $where) . ' ORDER BY event_id DESC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadBankRow(int $bankRowId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, s.source_bank, s.filename, s.status AS statement_status
             FROM bank_statement_rows r
             INNER JOIN bank_statements s ON s.id = r.statement_id
             WHERE r.id = ?
             LIMIT 1"
        );
        $stmt->execute([$bankRowId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array<string,mixed>
     */
    private function lockBankRow(int $bankRowId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, s.source_bank, s.filename, s.status AS statement_status
             FROM bank_statement_rows r
             INNER JOIN bank_statements s ON s.id = r.statement_id
             WHERE r.id = ?
             FOR UPDATE"
        );
        $stmt->execute([$bankRowId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new BankReconciliationWorkflowException('BANK_ROW_NOT_FOUND', 'Bank transaction row not found.', 404);
        }
        return $row;
    }

    private function assertStatementMutable(int $statementId): void
    {
        $stmt = $this->pdo->prepare('SELECT status FROM bank_statements WHERE id = ? FOR UPDATE');
        $stmt->execute([$statementId]);
        $status = (string) $stmt->fetchColumn();
        if ($status === 'Completed') {
            throw new BankReconciliationWorkflowException('STATEMENT_COMPLETED_READONLY', 'This bank statement is Completed. Reopen the statement with a mandatory reason before modifying matches or exceptions.', 409);
        }
    }

    private function upsertExceptionInTx(
        int $bankRowId,
        int $statementId,
        string $exceptionType,
        ?int $relatedPaymentId,
        ?string $expectedAmount,
        string $bankAmount,
        ?string $discrepancyAmount,
        string $notes
    ): int {
        $sql = "INSERT INTO bank_reconciliation_exceptions (
                    bank_row_id, statement_id, exception_type, status,
                    related_payment_id, expected_amount, bank_amount, discrepancy_amount, investigation_notes
                ) VALUES (?, ?, ?, 'Open', ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    exception_type = VALUES(exception_type),
                    status = 'Open',
                    related_payment_id = VALUES(related_payment_id),
                    expected_amount = VALUES(expected_amount),
                    discrepancy_amount = VALUES(discrepancy_amount),
                    investigation_notes = VALUES(investigation_notes),
                    resolved_by = NULL,
                    resolved_at = NULL";
        $this->pdo->prepare($sql)->execute([
            $bankRowId,
            $statementId,
            $exceptionType,
            $relatedPaymentId,
            $expectedAmount,
            $bankAmount,
            $discrepancyAmount,
            $notes,
        ]);
        $idStmt = $this->pdo->prepare('SELECT exception_id FROM bank_reconciliation_exceptions WHERE bank_row_id = ? LIMIT 1');
        $idStmt->execute([$bankRowId]);
        return (int) $idStmt->fetchColumn();
    }

    private function appendEvent(
        ?int $statementId,
        ?int $bankRowId,
        ?int $exceptionId,
        string $eventType,
        ?int $actorId,
        string $actorRole,
        ?string $previousStatus,
        ?string $newStatus,
        ?string $reason,
        string $summary,
        array $metadata = []
    ): void {
        $this->pdo->prepare(
            "INSERT INTO bank_reconciliation_events (
                statement_id, bank_row_id, exception_id, event_type, actor_user_id, actor_role,
                previous_status, new_status, reason, summary, metadata_json
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $statementId,
            $bankRowId,
            $exceptionId,
            $eventType,
            $actorId,
            $actorRole,
            $previousStatus,
            $newStatus,
            $reason !== null ? mb_substr($reason, 0, 500) : null,
            mb_substr($summary, 0, 500),
            $metadata !== [] ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    private function nowManila(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    }

    private static function normalizeStudentNumber(string $studentNumber): string
    {
        $clean = strtoupper(trim($studentNumber));
        return preg_replace('/^S(?=\d+$)/', '', $clean) ?? $clean;
    }

    private function descriptionContainsStudentNumber(string $upperDescription, string $normalizedStudentNumber): bool
    {
        if ($normalizedStudentNumber === '' || $upperDescription === '') {
            return false;
        }
        return str_contains($upperDescription, $normalizedStudentNumber)
            || str_contains($upperDescription, 'S' . $normalizedStudentNumber);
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
