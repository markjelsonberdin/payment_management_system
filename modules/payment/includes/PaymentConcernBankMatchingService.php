<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/PaymentNotificationService.php';

/**
 * Phase 3B: AUB Bank Transaction Matching & Stable Cross-Module Linking Service.
 *
 * Implements docs/sms2-payment-concern-specification.md Sections 9 & 19:
 * - Bank Reconciliation owns AUB CSV imports and bank_statement_rows records.
 * - Cross-module references use the stable internal bank_statement_rows.id.
 * - Zero PHP floating-point arithmetic: exact centavo comparisons via PaymentMoney.
 * - Unique match -> display candidate for staff confirmation (NEVER auto-resolves or auto-posts).
 * - Multiple / ambiguous matches -> sets status to Needs Manual Verification (NEVER auto-selects).
 * - No match -> keeps concern under investigation / Waiting for Bank Verification.
 * - Newly imported AUB CSV -> retries eligible open concerns and alerts assigned staff.
 */
final class PaymentConcernBankMatchException extends RuntimeException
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

final class PaymentConcernBankMatchingService
{
    private const MAX_CENTAVOS = 999999999999;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Evaluates AUB bank statement rows for a Payment Concern using exact centavos,
     * date, student number, HelloMoney reference, and optional AUB reference.
     *
     * @return array<string,mixed>
     */
    public function evaluateMatchesForConcern(
        int $concernId,
        bool $applyStatusTransition = true,
        ?int $actorId = null,
        ?int $restrictStatementId = null
    ): array {
        $concern = $this->loadConcernContext($concernId);
        if (!$concern) {
            throw new PaymentConcernBankMatchException('CONCERN_NOT_FOUND', 'Payment concern workflow record not found.', 404);
        }

        $claimedCentavos = PaymentMoney::fromDecimalString((string) $concern['claimed_amount'], self::MAX_CENTAVOS)->toCentavos();
        $claimedDate = (string) $concern['claimed_payment_date'];
        $hmRef = strtoupper(trim((string) $concern['hellomoney_reference']));
        $aubRef = strtoupper(trim((string) ($concern['claimed_aub_reference'] ?? '')));
        $studentNumNorm = self::normalizeStudentNumber((string) $concern['student_number_snapshot']);

        $hasManyToOneTable = $this->hasManyToOneConcernLinkTable();
        $params = [];
        $sql = "SELECT r.id AS bank_row_id,
                       r.statement_id,
                       r.transaction_date,
                       r.transaction_time,
                       r.reference_number,
                       r.description,
                       r.amount,
                       r.status,
                       r.matched_concern_id,
                       r.matched_payment_id,
                       s.filename,
                       s.source_bank
                FROM bank_statement_rows r
                INNER JOIN bank_statements s ON s.id = r.statement_id
                WHERE s.source_bank = 'AUB'
                  AND r.matched_payment_id IS NULL";
        if (!$hasManyToOneTable) {
            $sql .= ' AND (r.matched_concern_id IS NULL OR r.matched_concern_id = ?)';
            $params[] = $concernId;
        }
        if ($restrictStatementId !== null && $restrictStatementId > 0) {
            $sql .= ' AND r.statement_id = ?';
            $params[] = $restrictStatementId;
        }
        $sql .= ' ORDER BY r.transaction_date DESC, r.id DESC LIMIT 250';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $candidates = [];
        foreach ($rows as $row) {
            try {
                $rowCentavos = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toCentavos();
            } catch (Throwable) {
                continue;
            }
            $rowRef = strtoupper(trim((string) $row['reference_number']));
            $rowDesc = strtoupper(trim((string) ($row['description'] ?? '')));
            $rowDate = (string) $row['transaction_date'];

            $amountMatch = ($rowCentavos === $claimedCentavos);
            $dateMatch = ($rowDate === $claimedDate);
            $aubRefMatch = ($aubRef !== '' && ($rowRef === $aubRef || str_contains($rowDesc, $aubRef)));
            $hmRefMatch = ($hmRef !== '' && ($rowRef === $hmRef || str_contains($rowDesc, $hmRef)));
            $studentMatch = ($studentNumNorm !== '' && $this->descriptionContainsStudentNumber($rowDesc, $studentNumNorm));

            $score = 0;
            $matchedAttributes = [];
            if ($aubRefMatch) {
                $score += 40;
                $matchedAttributes[] = 'aub_reference';
            }
            if ($hmRefMatch) {
                $score += 35;
                $matchedAttributes[] = 'hellomoney_reference';
            }
            if ($studentMatch) {
                $score += 25;
                $matchedAttributes[] = 'student_number';
            }
            if ($amountMatch) {
                $score += 25;
                $matchedAttributes[] = 'amount';
            }
            if ($dateMatch) {
                $score += 15;
                $matchedAttributes[] = 'payment_date';
            }

            // Require meaningful evidence: either reference match OR (exact amount + date/student)
            $isEligibleCandidate = ($aubRefMatch || $hmRefMatch)
                || ($amountMatch && ($dateMatch || $studentMatch));

            if (!$isEligibleCandidate) {
                continue;
            }

            $candidates[] = [
                'bank_row_id' => (int) $row['bank_row_id'],
                'statement_id' => (int) $row['statement_id'],
                'statement_filename' => (string) $row['filename'],
                'source_bank' => (string) $row['source_bank'],
                'reference_number' => (string) $row['reference_number'],
                'description' => (string) ($row['description'] ?? ''),
                'amount' => PaymentMoney::fromCentavos($rowCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                'amount_centavos' => $rowCentavos,
                'transaction_date' => $rowDate,
                'transaction_time' => (string) ($row['transaction_time'] ?? ''),
                'row_status' => (string) $row['status'],
                'matched_attributes' => $matchedAttributes,
                'score' => $score,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            return ($b['score'] <=> $a['score']) ?: ($b['bank_row_id'] <=> $a['bank_row_id']);
        });

        // Consider top-tier candidates when determining uniqueness vs ambiguity
        $outcome = 'NO_MATCH';
        $message = 'No matching AUB bank transaction was found in imported statements.';
        $topCandidates = [];

        if (count($candidates) === 1) {
            $outcome = 'UNIQUE_MATCH';
            $topCandidates = $candidates;
            $message = 'One matching AUB bank transaction was found. Review and confirm manually before linking or applying.';
        } elseif (count($candidates) > 1) {
            $topScore = $candidates[0]['score'];
            $tiedTop = array_values(array_filter($candidates, static fn(array $c): bool => $c['score'] === $topScore));
            // If exact AUB ref + amount + date uniquely outscores weaker matches by >= 25 points, still check tie
            if (count($tiedTop) === 1 && ($topScore - $candidates[1]['score']) >= 25 && in_array('aub_reference', $tiedTop[0]['matched_attributes'], true) && in_array('amount', $tiedTop[0]['matched_attributes'], true)) {
                $outcome = 'UNIQUE_MATCH';
                $topCandidates = [$tiedTop[0]];
                $message = 'One unique AUB bank transaction matched exact reference and amount. Review and confirm manually.';
            } else {
                $outcome = 'AMBIGUOUS_MATCH';
                $topCandidates = $candidates;
                $message = 'Multiple possible AUB bank transactions match this concern. Status moved to Needs Manual Verification; staff must manually select the correct transaction.';
            }
        }

        $previousStatus = (string) $concern['workflow_status'];
        $newStatus = $previousStatus;

        if ($applyStatusTransition && $outcome === 'AMBIGUOUS_MATCH' && in_array($previousStatus, ['Submitted', 'Under Review', 'Waiting for Bank Verification'], true)) {
            $ownsTx = !$this->pdo->inTransaction();
            if ($ownsTx) {
                $this->pdo->beginTransaction();
            }
            try {
                $this->pdo->prepare(
                    "UPDATE payment_concern_workflows
                     SET workflow_status = 'Needs Manual Verification'
                     WHERE concern_id = ?"
                )->execute([$concernId]);
                $newStatus = 'Needs Manual Verification';
                $this->appendTimelineEvent(
                    $concernId,
                    'BANK_MATCH_AMBIGUOUS',
                    $actorId,
                    $actorId ? 'accounting_officer' : 'system',
                    $previousStatus,
                    $newStatus,
                    'Multiple AUB bank candidates (' . count($topCandidates) . ') found; flagged for Needs Manual Verification.',
                    ['candidate_bank_row_ids' => array_column($topCandidates, 'bank_row_id')]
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
        } elseif ($applyStatusTransition && $outcome === 'UNIQUE_MATCH') {
            $this->appendTimelineEvent(
                $concernId,
                'BANK_MATCH_CANDIDATE_FOUND',
                $actorId,
                $actorId ? 'accounting_officer' : 'system',
                $previousStatus,
                $previousStatus,
                'Unique AUB bank candidate (Internal Bank Row #' . $topCandidates[0]['bank_row_id'] . ') found for manual staff confirmation.',
                ['bank_row_id' => $topCandidates[0]['bank_row_id'], 'reference' => $topCandidates[0]['reference_number']]
            );
        }

        return [
            'concern_id' => $concernId,
            'outcome' => $outcome,
            'message' => $message,
            'previous_status' => $previousStatus,
            'workflow_status' => $newStatus,
            'candidate_count' => count($topCandidates),
            'candidates' => $topCandidates,
            'auto_resolved' => false,
            'auto_posted' => false,
        ];
    }

    /**
     * Manual search over authoritative AUB imported bank transactions.
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public function searchBankTransactions(array $filters): array
    {
        $sql = "SELECT r.id AS bank_row_id,
                       r.statement_id,
                       r.transaction_date,
                       r.transaction_time,
                       r.reference_number,
                       r.description,
                       r.amount,
                       r.status,
                       r.matched_concern_id,
                       r.matched_payment_id,
                       s.filename
                FROM bank_statement_rows r
                INNER JOIN bank_statements s ON s.id = r.statement_id
                WHERE s.source_bank = 'AUB'";
        $params = [];

        $query = trim((string) ($filters['query'] ?? ''));
        if ($query !== '') {
            $sql .= ' AND (r.reference_number LIKE ? OR r.description LIKE ?)';
            $like = '%' . $query . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $amountFilter = trim((string) ($filters['amount'] ?? ''));
        if ($amountFilter !== '') {
            $money = PaymentMoney::fromDecimalString($amountFilter, self::MAX_CENTAVOS);
            $sql .= ' AND r.amount = ?';
            $params[] = $money->toDecimalString();
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^20\d{2}-\d{2}-\d{2}$/', $dateFrom)) {
            $sql .= ' AND r.transaction_date >= ?';
            $params[] = $dateFrom;
        }
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^20\d{2}-\d{2}-\d{2}$/', $dateTo)) {
            $sql .= ' AND r.transaction_date <= ?';
            $params[] = $dateTo;
        }
        if (($filters['only_unmatched'] ?? true) === true) {
            $sql .= " AND r.status = 'Unmatched' AND r.matched_concern_id IS NULL AND r.matched_payment_id IS NULL";
        }
        $sql .= ' ORDER BY r.transaction_date DESC, r.id DESC LIMIT 100';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $money = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS);
            return [
                'bank_row_id' => (int) $row['bank_row_id'],
                'statement_id' => (int) $row['statement_id'],
                'statement_filename' => (string) $row['filename'],
                'transaction_date' => (string) $row['transaction_date'],
                'transaction_time' => (string) ($row['transaction_time'] ?? ''),
                'reference_number' => (string) $row['reference_number'],
                'description' => (string) ($row['description'] ?? ''),
                'amount' => $money->toDecimalString(),
                'amount_centavos' => $money->toCentavos(),
                'status' => (string) $row['status'],
                'matched_concern_id' => $row['matched_concern_id'] !== null ? (int) $row['matched_concern_id'] : null,
                'matched_payment_id' => $row['matched_payment_id'] !== null ? (int) $row['matched_payment_id'] : null,
            ];
        }, $rows);
    }

    /**
     * Manually links an authoritative AUB bank_statement_rows record (by stable internal ID)
     * to a Payment Concern. Never auto-resolves or auto-posts payment.
     *
     * @return array<string,mixed>
     */
    public function manualLinkBankTransaction(
        int $concernId,
        int $bankRowId,
        int $actorId,
        string $actorRole,
        string $notes = ''
    ): array {
        if ($concernId <= 0 || $bankRowId <= 0 || $actorId <= 0) {
            throw new PaymentConcernBankMatchException('INVALID_LINK_INPUT', 'Valid concern ID, internal bank transaction ID, and actor are required.', 400);
        }

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $cStmt = $this->pdo->prepare(
                "SELECT concern_id, workflow_status, linked_bank_row_id
                 FROM payment_concern_workflows
                 WHERE concern_id = ?
                 FOR UPDATE"
            );
            $cStmt->execute([$concernId]);
            $concern = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$concern) {
                throw new PaymentConcernBankMatchException('CONCERN_NOT_FOUND', 'Payment concern workflow record not found.', 404);
            }
            if (in_array((string) $concern['workflow_status'], ['Resolved', 'Rejected'], true)) {
                throw new PaymentConcernBankMatchException('CONCERN_CLOSED', 'Cannot link a bank transaction to a closed concern.', 409);
            }

            $bStmt = $this->pdo->prepare(
                "SELECT r.id, r.statement_id, r.reference_number, r.amount, r.transaction_date, r.transaction_time,
                        r.description, r.status, r.matched_concern_id, r.matched_payment_id, s.source_bank
                 FROM bank_statement_rows r
                 INNER JOIN bank_statements s ON s.id = r.statement_id
                 WHERE r.id = ?
                 FOR UPDATE"
            );
            $bStmt->execute([$bankRowId]);
            $bankRow = $bStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bankRow || (string) $bankRow['source_bank'] !== 'AUB') {
                throw new PaymentConcernBankMatchException('BANK_ROW_NOT_FOUND', 'Authoritative AUB bank transaction record not found.', 404);
            }
            $hasManyToOneTable = $this->hasManyToOneConcernLinkTable();
            if (!$hasManyToOneTable && $bankRow['matched_concern_id'] !== null && (int) $bankRow['matched_concern_id'] !== $concernId) {
                throw new PaymentConcernBankMatchException('BANK_ROW_ALREADY_LINKED', 'This AUB bank transaction is already linked to another payment concern.', 409);
            }
            if ($bankRow['matched_payment_id'] !== null) {
                throw new PaymentConcernBankMatchException('BANK_ROW_ALREADY_CONSUMED', 'This AUB bank transaction is already linked to a posted payment.', 409);
            }

            // Release any previously linked bank row for this concern if re-linking before posting
            $previousBankRowId = $concern['linked_bank_row_id'] !== null ? (int) $concern['linked_bank_row_id'] : null;
            if ($hasManyToOneTable) {
                if ($previousBankRowId !== null && $previousBankRowId !== $bankRowId) {
                    $this->pdo->prepare('DELETE FROM bank_statement_row_concerns WHERE bank_row_id = ? AND concern_id = ?')
                        ->execute([$previousBankRowId, $concernId]);
                }
                // Rule D.7: One canonical shared bank transaction may be linked to multiple Payment Concerns!
                $this->pdo->prepare(
                    "INSERT INTO bank_statement_row_concerns (bank_row_id, concern_id, linked_by, link_source, notes)
                     VALUES (?, ?, ?, 'MANUAL_CONCERN', ?)
                     ON DUPLICATE KEY UPDATE linked_by = VALUES(linked_by), notes = VALUES(notes)"
                )->execute([$bankRowId, $concernId, $actorId, $notes !== '' ? mb_substr($notes, 0, 500) : null]);
            } else {
                if ($previousBankRowId !== null && $previousBankRowId !== $bankRowId) {
                    $this->pdo->prepare(
                        "UPDATE bank_statement_rows
                         SET matched_concern_id = NULL, status = 'Unmatched', matched_by = NULL, matched_at = NULL
                         WHERE id = ? AND matched_concern_id = ? AND matched_payment_id IS NULL"
                    )->execute([$previousBankRowId, $concernId]);
                }
                $this->pdo->prepare(
                    "UPDATE bank_statement_rows
                     SET matched_concern_id = ?,
                         status = 'Matched',
                         matched_by = ?,
                         matched_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$concernId, $actorId, $bankRowId]);
            }

            $prevStatus = (string) $concern['workflow_status'];
            $nextStatus = in_array($prevStatus, ['Submitted', 'Needs Manual Verification', 'Waiting for Bank Verification'], true)
                ? 'Under Review'
                : $prevStatus;

            $this->pdo->prepare(
                "UPDATE payment_concern_workflows
                 SET linked_bank_row_id = ?,
                     workflow_status = ?
                 WHERE concern_id = ?"
            )->execute([$bankRowId, $nextStatus, $concernId]);

            $this->appendTimelineEvent(
                $concernId,
                'BANK_TRANSACTION_LINKED',
                $actorId,
                $actorRole,
                $prevStatus,
                $nextStatus,
                'Linked authoritative AUB bank transaction #' . $bankRowId . ' (Ref: ' . $bankRow['reference_number'] . ').' . ($notes !== '' ? ' Notes: ' . mb_substr($notes, 0, 200) : ''),
                [
                    'linked_bank_row_id' => $bankRowId,
                    'previous_bank_row_id' => $previousBankRowId,
                    'aub_reference' => (string) $bankRow['reference_number'],
                    'bank_amount' => (string) $bankRow['amount'],
                    'bank_date' => (string) $bankRow['transaction_date'],
                ]
            );

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'concern_id' => $concernId,
                'linked_bank_row_id' => $bankRowId,
                'aub_reference' => (string) $bankRow['reference_number'],
                'bank_amount' => PaymentMoney::fromDecimalString((string) $bankRow['amount'], self::MAX_CENTAVOS)->toDecimalString(),
                'bank_date' => (string) $bankRow['transaction_date'],
                'workflow_status' => $nextStatus,
                'auto_resolved' => false,
                'auto_posted' => false,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Automatically retries eligible pending Payment Concern matches whenever a new AUB CSV is imported.
     * Creates append-only alerts and notifies assigned staff — NEVER auto-resolves or auto-posts!
     *
     * @return array{statement_id:int,concerns_evaluated:int,matches_found:int,alerts_created:int,results:list<array<string,mixed>>}
     */
    public function retryPendingMatchesForStatement(int $statementId, int $actorId): array
    {
        $stmt = $this->pdo->query(
            "SELECT concern_id, assigned_staff_id, workflow_status
             FROM payment_concern_workflows
             WHERE linked_bank_row_id IS NULL
               AND workflow_status IN ('Submitted','Under Review','Waiting for Bank Verification','Needs Manual Verification')
             ORDER BY concern_id ASC"
        );
        $openConcerns = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        $matchesFound = 0;
        $alertsCreated = 0;

        foreach ($openConcerns as $open) {
            $concernId = (int) $open['concern_id'];
            $eval = $this->evaluateMatchesForConcern($concernId, true, $actorId, null);
            $candidateIds = array_column($eval['candidates'], 'bank_row_id');
            $involvesStatement = false;
            foreach ($eval['candidates'] as $candidate) {
                if ((int) $candidate['statement_id'] === $statementId) {
                    $involvesStatement = true;
                    break;
                }
            }
            if (!$involvesStatement || $eval['outcome'] === 'NO_MATCH') {
                continue;
            }

            $matchesFound++;
            $assignedStaffId = $open['assigned_staff_id'] !== null ? (int) $open['assigned_staff_id'] : null;
            $alertMsg = $eval['outcome'] === 'UNIQUE_MATCH'
                ? 'New AUB statement #' . $statementId . ' contains a matching bank transaction (Internal Row #' . $candidateIds[0] . ') for Concern #' . $concernId . '. Manual staff review required.'
                : 'New AUB statement #' . $statementId . ' produced ' . count($candidateIds) . ' possible matches for Concern #' . $concernId . '. Moved to Needs Manual Verification.';

            $this->pdo->prepare(
                "INSERT INTO payment_concern_bank_match_alerts (
                    concern_id, statement_id, match_outcome, candidate_count,
                    candidate_bank_row_ids_json, notified_staff_id, message
                 ) VALUES (?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $concernId,
                $statementId,
                $eval['outcome'],
                count($candidateIds),
                json_encode($candidateIds, JSON_UNESCAPED_SLASHES),
                $assignedStaffId,
                $alertMsg,
            ]);
            $alertsCreated++;

            $this->appendTimelineEvent(
                $concernId,
                'BANK_IMPORT_RETRY_MATCH',
                $actorId,
                'system',
                (string) $eval['previous_status'],
                (string) $eval['workflow_status'],
                $alertMsg,
                [
                    'statement_id' => $statementId,
                    'outcome' => $eval['outcome'],
                    'candidate_bank_row_ids' => $candidateIds,
                    'notified_staff_id' => $assignedStaffId,
                ]
            );

            // Rule D.4 & D.5: If unique match found and many-to-one link table exists, link the existing shared
            // bank transaction to the concern (without resolving, posting, or changing assignment) and notify
            // the currently assigned staff member via payment_notifications!
            if ($eval['outcome'] === 'UNIQUE_MATCH' && $this->hasManyToOneConcernLinkTable()) {
                $matchedRowId = (int) $candidateIds[0];
                $this->pdo->prepare(
                    "INSERT IGNORE INTO bank_statement_row_concerns (bank_row_id, concern_id, linked_by, link_source, notes)
                     VALUES (?, ?, ?, 'AUTO_IMPORT_RETRY', ?)"
                )->execute([$matchedRowId, $concernId, $actorId, 'Linked during AUB statement #' . $statementId . ' import retry']);
                $this->pdo->prepare('UPDATE payment_concern_workflows SET linked_bank_row_id = COALESCE(linked_bank_row_id, ?) WHERE concern_id = ?')
                    ->execute([$matchedRowId, $concernId]);
            }

            if ($assignedStaffId !== null && $assignedStaffId > 0) {
                (new PaymentNotificationService($this->pdo))->notifyStaffBankMatchFound(
                    $assignedStaffId,
                    $concernId,
                    $statementId,
                    $alertMsg
                );
            }

            $results[] = [
                'concern_id' => $concernId,
                'outcome' => $eval['outcome'],
                'candidate_bank_row_ids' => $candidateIds,
                'notified_staff_id' => $assignedStaffId,
                'workflow_status' => $eval['workflow_status'],
            ];
        }

        return [
            'statement_id' => $statementId,
            'concerns_evaluated' => count($openConcerns),
            'matches_found' => $matchesFound,
            'alerts_created' => $alertsCreated,
            'results' => $results,
        ];
    }

    /**
     * Safe hook invoked by BankReconciliationService::importAUBStatement after commit.
     *
     * @return array<string,mixed>|null
     */
    public static function retryIfWorkflowTablesExist(PDO $pdo, int $statementId, int $actorId): ?array
    {
        try {
            $check = $pdo->query("SHOW TABLES LIKE 'payment_concern_workflows'");
            if (!$check || !$check->fetchColumn()) {
                return null;
            }
            return (new self($pdo))->retryPendingMatchesForStatement($statementId, $actorId);
        } catch (Throwable $e) {
            error_log('PaymentConcernBankMatchingService retry failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadConcernContext(int $concernId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pcw.*, pc.student_id
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             WHERE pcw.concern_id = ?
             LIMIT 1"
        );
        $stmt->execute([$concernId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function appendTimelineEvent(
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

    private function hasManyToOneConcernLinkTable(): bool
    {
        try {
            $check = $this->pdo->query("SHOW TABLES LIKE 'bank_statement_row_concerns'");
            return $check !== false && (bool) $check->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
