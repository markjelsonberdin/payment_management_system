<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/PaymentMoney.php';

/**
 * Phase 3C: Bank Reconciliation Service
 * Handles AUB CSV imports (exact duplicate file rejection, concurrency-safe exact row skip,
 * near-duplicate detection & flagging, atomic rollback on invalid CSVs, and post-commit
 * candidate evaluation + Payment Concern match retries).
 *
 * Zero PHP floating-point arithmetic: exact centavo comparisons via PaymentMoney / amountInCents.
 * Rule B.1: HelloMoney references and AUB bank references are distinct identifiers. Never equate them.
 * OCR remains supporting evidence only and never confirms matches or mutates financial records.
 */
class BankReconciliationService
{
    private const MAX_CENTAVOS = 999999999999;

    /** @var PDO */
    private $pdo;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Imports an AUB CSV bank statement atomically.
     *
     * @return array<string,mixed>
     */
    public function importAUBStatement($filePath, $uploaderId, $originalFilename): array
    {
        if (!file_exists((string) $filePath)) {
            throw new Exception('File not found.');
        }

        $fileHash = hash_file('sha256', (string) $filePath);
        if (!is_string($fileHash) || $fileHash === '') {
            throw new Exception('Unable to compute statement file identity.');
        }

        // Fast pre-check for exact duplicate file
        $stmt = $this->pdo->prepare('SELECT id FROM bank_statements WHERE file_hash = ? LIMIT 1');
        $stmt->execute([$fileHash]);
        if ($stmt->fetch()) {
            throw new Exception('This bank statement has already been uploaded.');
        }

        $hasPhase3c = $this->hasPhase3cSchema();
        $handle = null;
        $insertedRowIds = [];
        $skippedExactDuplicates = 0;
        $flaggedNearDuplicates = 0;

        $this->pdo->beginTransaction();
        try {
            try {
                $stmtIns = $this->pdo->prepare("INSERT INTO bank_statements (source_bank, filename, file_hash, uploaded_by, status) VALUES ('AUB', ?, ?, ?, 'Pending')");
                $stmtIns->execute([(string) $originalFilename, $fileHash, (int) $uploaderId]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    throw new Exception('This bank statement has already been uploaded.');
                }
                throw $e;
            }
            $statementId = (int) $this->pdo->lastInsertId();

            $handle = fopen((string) $filePath, 'r');
            if ($handle === false) {
                throw new Exception('Could not read CSV file.');
            }

            // Supported five-column AUB CSV shape: Date, Time, Reference, Description, Amount.
            $header = fgetcsv($handle, 0, ',', '"', '\\');
            $columns = $header === false ? [] : array_map(static function ($value): string {
                return strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $value)));
            }, $header);
            if (array_slice($columns, 0, 5) !== ['date', 'time', 'reference', 'description', 'amount']) {
                throw new Exception('Unsupported AUB CSV columns. Expected Date, Time, Reference, Description, Amount. Import was rolled back.');
            }

            $rowCount = 0;

            if ($hasPhase3c) {
                $insertRow = $this->pdo->prepare(
                    "INSERT IGNORE INTO bank_statement_rows (
                        statement_id, transaction_date, transaction_time, reference_number, description, amount,
                        raw_row_data, row_fingerprint, is_near_duplicate, near_duplicate_of_row_id, near_duplicate_notes
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $checkFingerprint = $this->pdo->prepare(
                    'SELECT id FROM bank_statement_rows WHERE row_fingerprint = ? LIMIT 1'
                );
                $checkNearDup = $this->pdo->prepare(
                    "SELECT r.id, r.reference_number, r.transaction_time, r.description
                     FROM bank_statement_rows r
                     INNER JOIN bank_statements s ON s.id = r.statement_id
                     WHERE s.source_bank = 'AUB'
                       AND r.transaction_date = ?
                       AND r.amount = ?
                       AND r.row_fingerprint <> ?
                     ORDER BY r.id DESC
                     LIMIT 20"
                );
            } else {
                $insertRow = $this->pdo->prepare(
                    "INSERT INTO bank_statement_rows (statement_id, transaction_date, transaction_time, reference_number, description, amount, raw_row_data)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $checkLegacyRow = $this->pdo->prepare(
                    "SELECT 1 FROM bank_statement_rows bsr
                     JOIN bank_statements bs ON bsr.statement_id = bs.id
                     WHERE bs.source_bank = 'AUB'
                       AND bsr.reference_number = ?
                       AND bsr.transaction_date = ?
                       AND bsr.transaction_time = ?
                       AND bsr.amount = ?"
                );
            }

            while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $nonEmptyCells = count(array_filter($data, static fn($value): bool => trim((string) $value) !== ''));
                if ($nonEmptyCells === 0) {
                    continue;
                }
                if (count($data) < 5) {
                    throw new Exception('AUB CSV contains an incomplete transaction row. Import was rolled back.');
                }

                $dateTimestamp = strtotime(trim((string) $data[0]));
                $timeTimestamp = strtotime(trim((string) $data[1]));
                $ref = trim((string) $data[2]);
                $desc = trim((string) $data[3]);
                $amountRaw = trim(str_replace(',', '', (string) $data[4]));
                $amountCents = self::amountInCents($amountRaw);

                if ($dateTimestamp === false || $timeTimestamp === false || $ref === '' || $amountCents === null || $amountCents <= 0) {
                    throw new Exception('AUB CSV contains an invalid date, time, reference or amount. Import was rolled back.');
                }

                $date = date('Y-m-d', $dateTimestamp);
                $time = date('H:i:s', $timeTimestamp);
                $amountDecimal = PaymentMoney::fromCentavos($amountCents, self::MAX_CENTAVOS)->toDecimalString();

                if ($hasPhase3c) {
                    $fingerprint = self::computeRowFingerprint('AUB', $date, $time, $ref, $amountDecimal, $desc);
                    $checkFingerprint->execute([$fingerprint]);
                    if ($checkFingerprint->fetchColumn()) {
                        $skippedExactDuplicates++;
                        continue;
                    }

                    // Near-duplicate check: retain row and flag for Accounting review (Rule A.6)
                    $isNearDuplicate = 0;
                    $nearDupOfId = null;
                    $nearDupNotes = null;
                    $checkNearDup->execute([$date, $amountDecimal, $fingerprint]);
                    $sameDateAmountRows = $checkNearDup->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($sameDateAmountRows as $existing) {
                        $existingRef = strtoupper(trim((string) ($existing['reference_number'] ?? '')));
                        $existingDesc = strtoupper(trim((string) ($existing['description'] ?? '')));
                        $sameRef = ($existingRef !== '' && $existingRef === strtoupper($ref));
                        $sameTime = ((string) ($existing['transaction_time'] ?? '') === $time);
                        $sharedStudentToken = self::shareStudentNumberToken(strtoupper($desc), $existingDesc);
                        if ($sameRef || $sameTime || $sharedStudentToken) {
                            $isNearDuplicate = 1;
                            $nearDupOfId = (int) $existing['id'];
                            $reasons = [];
                            if ($sameRef) {
                                $reasons[] = 'same reference';
                            }
                            if ($sameTime) {
                                $reasons[] = 'same timestamp';
                            }
                            if ($sharedStudentToken) {
                                $reasons[] = 'same student identifier';
                            }
                            $nearDupNotes = 'Possible near-duplicate of Bank Row #' . $nearDupOfId
                                . ' (same date/amount + ' . implode(', ', $reasons) . ').';
                            break;
                        }
                    }

                    $insertRow->execute([
                        $statementId,
                        $date,
                        $time,
                        $ref,
                        $desc,
                        $amountDecimal,
                        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        $fingerprint,
                        $isNearDuplicate,
                        $nearDupOfId,
                        $nearDupNotes,
                    ]);
                    // INSERT IGNORE safely skips concurrent exact duplicate rows without throwing!
                    if ($insertRow->rowCount() === 0) {
                        $skippedExactDuplicates++;
                        continue;
                    }
                    $insertedRowIds[] = (int) $this->pdo->lastInsertId();
                    if ($isNearDuplicate === 1) {
                        $flaggedNearDuplicates++;
                    }
                    $rowCount++;
                } else {
                    $checkLegacyRow->execute([$ref, $date, $time, $amountDecimal]);
                    if ($checkLegacyRow->fetch()) {
                        $skippedExactDuplicates++;
                        continue;
                    }
                    $insertRow->execute([
                        $statementId,
                        $date,
                        $time,
                        $ref,
                        $desc,
                        $amountDecimal,
                        json_encode($data),
                    ]);
                    $insertedRowIds[] = (int) $this->pdo->lastInsertId();
                    $rowCount++;
                }
            }

            if ($rowCount === 0) {
                throw new Exception('No new AUB transactions were found in the CSV. Import was rolled back.');
            }

            if ($hasPhase3c) {
                $this->pdo->prepare(
                    "UPDATE bank_statements
                     SET status = 'In Progress',
                         row_count = ?,
                         skipped_duplicate_count = ?,
                         near_duplicate_count = ?
                     WHERE id = ?"
                )->execute([$rowCount, $skippedExactDuplicates, $flaggedNearDuplicates, $statementId]);

                $this->pdo->prepare(
                    "INSERT INTO bank_reconciliation_events (
                        statement_id, bank_row_id, exception_id, event_type, actor_user_id, actor_role,
                        previous_status, new_status, reason, summary, metadata_json
                     ) VALUES (?, NULL, NULL, 'STATEMENT_IMPORTED', ?, 'accounting_officer', 'Pending', 'In Progress', NULL, ?, ?)"
                )->execute([
                    $statementId,
                    (int) $uploaderId,
                    sprintf(
                        'Imported AUB CSV %s (%d new rows, %d exact duplicates skipped, %d near-duplicates flagged).',
                        (string) $originalFilename,
                        $rowCount,
                        $skippedExactDuplicates,
                        $flaggedNearDuplicates
                    ),
                    json_encode([
                        'filename' => (string) $originalFilename,
                        'file_hash' => $fileHash,
                        'rows_imported' => $rowCount,
                        'rows_skipped_exact_duplicate' => $skippedExactDuplicates,
                        'rows_flagged_near_duplicate' => $flaggedNearDuplicates,
                    ], JSON_UNESCAPED_SLASHES),
                ]);
            } else {
                $this->pdo->prepare("UPDATE bank_statements SET status = 'Processed', row_count = ? WHERE id = ?")
                    ->execute([$rowCount, $statementId]);
            }

            $this->pdo->commit();

            // Phase 3C: Run initial candidate matching & exception creation for all newly imported rows
            $matchingSummary = null;
            if ($hasPhase3c && $insertedRowIds !== []) {
                $wfFile = __DIR__ . '/BankReconciliationWorkflowService.php';
                if (is_file($wfFile)) {
                    require_once $wfFile;
                    $matchingSummary = (new BankReconciliationWorkflowService($this->pdo))
                        ->evaluateStatementRows($statementId, $insertedRowIds, (int) $uploaderId);
                }
            }

            // Phase 3B/3C: Automatically retry eligible pending Payment Concern matches against newly imported statement.
            // Never auto-resolves or auto-posts; alerts & notifies currently assigned staff only.
            $concernMatchRetries = null;
            $matcherFile = dirname(__DIR__) . '/PaymentConcernBankMatchingService.php';
            if (is_file($matcherFile)) {
                require_once $matcherFile;
                $concernMatchRetries = PaymentConcernBankMatchingService::retryIfWorkflowTablesExist($this->pdo, $statementId, (int) $uploaderId);
            }

            return [
                'success' => true,
                'statement_id' => $statementId,
                'rows_imported' => $rowCount,
                'rows_skipped_exact_duplicate' => $skippedExactDuplicates,
                'rows_flagged_near_duplicate' => $flaggedNearDuplicates,
                'matching_summary' => $matchingSummary,
                'concern_match_retries' => $concernMatchRetries,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Evaluates OCR supporting evidence against imported AUB bank statement rows.
     *
     * Rule B.1 & Section 4 compliance:
     * - OCR is strictly supporting evidence only and never auto-confirms a match, updates financial records,
     *   or resolves a Payment Concern.
     * - HelloMoney references and AUB bank transaction references are distinct identifiers; NEVER assume
     *   a HelloMoney receipt reference equals bank_statement_rows.reference_number.
     *
     * @return array<string,mixed>
     */
    public function reconcileConcern($ocrResultId, $lockRows = false): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT o.*, pc.verification_status, s.student_number AS expected_student_number
             FROM ocr_results o
             JOIN payment_concerns pc ON pc.concern_id = o.concern_id
             JOIN students s ON s.student_id = pc.student_id
             WHERE o.ocr_result_id = ?"
        );
        $stmt->execute([$ocrResultId]);
        $ocr = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$ocr) {
            return [
                'status' => 'OCR_PENDING',
                'message' => 'OCR result is not available yet.',
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'candidates' => [],
            ];
        }

        $reference = strtoupper(trim((string) ($ocr['reference_number'] ?? '')));
        $amount = $ocr['extracted_amount'];
        $date = $ocr['transaction_date'];
        if ($reference === '' || self::amountInCents($amount) === null || self::amountInCents($amount) <= 0 || !$date || $ocr['extraction_status'] !== 'COMPLETE') {
            return [
                'status' => 'OCR_INCOMPLETE',
                'message' => 'OCR evidence is incomplete or needs correction.',
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'candidates' => [],
            ];
        }

        $detectedBank = strtoupper(trim((string) ($ocr['bank_name'] ?? '')));
        $isHelloMoney = str_contains($detectedBank, 'HELLOMONEY') || str_contains($detectedBank, 'HELLO MONEY') || $detectedBank === 'HMA';
        if ($detectedBank !== '' && !$isHelloMoney && !str_contains($detectedBank, 'AUB') && !str_contains($detectedBank, 'ASIA UNITED BANK')) {
            return [
                'status' => 'SOURCE_UNSUPPORTED',
                'message' => 'This receipt channel is not supported by the AUB reconciliation workflow.',
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'candidates' => [],
            ];
        }

        $receiptStudentNumber = null;
        $normalizeStudentNumber = static function ($number): string {
            return (string) preg_replace('/^S(?=\d+$)/', '', strtoupper(trim((string) $number)));
        };

        if ($isHelloMoney) {
            $ocrText = json_decode((string) ($ocr['raw_json'] ?? ''), true)['text'] ?? '';
            if (preg_match('/\bStudent\s*(?:Number|No\.?|ID)\s*:?\s*(S?\d{7,12})\b/i', (string) $ocrText, $studentMatch)) {
                $receiptStudentNumber = strtoupper($studentMatch[1]);
            }
            if ($receiptStudentNumber === null) {
                return [
                    'status' => 'OCR_INCOMPLETE',
                    'message' => 'HelloMoney receipt student number was not extracted. Re-scan or investigate before review.',
                    'supporting_evidence_only' => true,
                    'auto_confirmed' => false,
                    'candidates' => [],
                ];
            }
            if ($normalizeStudentNumber($receiptStudentNumber) !== $normalizeStudentNumber($ocr['expected_student_number'])) {
                return [
                    'status' => 'MISMATCH',
                    'message' => 'HelloMoney receipt student number differs from the concern student. Do not credit this student.',
                    'receipt_student_number' => $receiptStudentNumber,
                    'expected_student_number' => $ocr['expected_student_number'],
                    'student_number_match' => false,
                    'supporting_evidence_only' => true,
                    'auto_confirmed' => false,
                    'candidates' => [],
                ];
            }

            // Rule B.1: Never assume HelloMoney reference equals AUB bank reference_number!
            // Search AUB statement rows by exact amount + date (and check description for HelloMoney ref / student number).
            $sql = "SELECT r.id, r.reference_number, r.amount, r.transaction_date, r.transaction_time,
                           r.status, r.matched_concern_id, r.matched_payment_id,
                           s.source_bank, s.filename, s.id AS statement_id
                    FROM bank_statement_rows r
                    JOIN bank_statements s ON s.id = r.statement_id
                    WHERE s.source_bank = 'AUB'
                      AND r.transaction_date = ?
                      AND r.amount = ?
                    ORDER BY r.id DESC LIMIT 21";
            if ($lockRows) {
                $sql .= ' FOR UPDATE';
            }
            $stmtBank = $this->pdo->prepare($sql);
            $stmtBank->execute([$date, $amount]);
            $rows = $stmtBank->fetchAll(PDO::FETCH_ASSOC);

            if (!$rows) {
                return [
                    'status' => 'NO_MATCH',
                    'message' => 'No AUB transaction matched the HelloMoney receipt date and amount. HelloMoney and AUB references are distinct; verify manually.',
                    'receipt_student_number' => $receiptStudentNumber,
                    'expected_student_number' => $ocr['expected_student_number'],
                    'student_number_match' => true,
                    'supporting_evidence_only' => true,
                    'auto_confirmed' => false,
                    'candidates' => [],
                ];
            }

            $candidates = [];
            foreach ($rows as $row) {
                $usedElsewhere = $row['matched_payment_id'] !== null;
                $candidates[] = [
                    'id' => (int) $row['id'],
                    'reference' => (string) $row['reference_number'],
                    'amount' => (string) $row['amount'],
                    'date' => (string) $row['transaction_date'],
                    'time' => (string) ($row['transaction_time'] ?? ''),
                    'source' => (string) $row['source_bank'],
                    'statement' => (string) $row['filename'],
                    'statement_id' => (int) $row['statement_id'],
                    'row_status' => (string) $row['status'],
                    'linked_payment_id' => $row['matched_payment_id'] !== null ? (int) $row['matched_payment_id'] : null,
                    'reference_assumed_equal' => false,
                    'amount_match' => true,
                    'date_match' => true,
                    'used_elsewhere' => $usedElsewhere,
                ];
            }

            $available = array_values(array_filter($candidates, static fn(array $c): bool => !$c['used_elsewhere']));
            if ($available === []) {
                return [
                    'status' => 'MISMATCH',
                    'message' => 'Matching AUB transaction(s) are already linked to a posted payment.',
                    'supporting_evidence_only' => true,
                    'auto_confirmed' => false,
                    'candidates' => $candidates,
                ];
            }

            // Never auto-confirm HelloMoney OCR match: always return SUGGESTED_CANDIDATE or MULTIPLE_CANDIDATES for staff review!
            $status = count($available) === 1 ? 'SUGGESTED_CANDIDATE' : 'POSSIBLE_MATCH';
            return [
                'status' => $status,
                'message' => count($available) === 1
                    ? 'One AUB candidate matched HelloMoney receipt date and amount (references kept distinct). Manual staff confirmation required.'
                    : 'Multiple AUB candidates matched HelloMoney receipt date and amount. Manual selection required.',
                'bank_row_id' => $available[0]['id'],
                'receipt_student_number' => $receiptStudentNumber,
                'expected_student_number' => $ocr['expected_student_number'],
                'student_number_match' => true,
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'matched_transaction' => $available[0],
                'candidates' => $candidates,
            ];
        }

        // Direct AUB receipt OCR supporting lookup
        $sql = "SELECT r.id, r.reference_number, r.amount, r.transaction_date, r.transaction_time,
                       r.status, r.matched_concern_id, r.matched_payment_id,
                       s.source_bank, s.filename, s.id AS statement_id
                FROM bank_statement_rows r
                JOIN bank_statements s ON s.id = r.statement_id
                WHERE s.source_bank = 'AUB' AND UPPER(TRIM(r.reference_number)) = ?
                ORDER BY r.transaction_date DESC, r.id DESC LIMIT 21";
        if ($lockRows) {
            $sql .= ' FOR UPDATE';
        }
        $stmtBank = $this->pdo->prepare($sql);
        $stmtBank->execute([$reference]);
        $rows = $stmtBank->fetchAll(PDO::FETCH_ASSOC);

        if (!$rows) {
            return [
                'status' => 'NO_MATCH',
                'message' => 'No matching AUB transaction reference was found in imported records.',
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'candidates' => [],
            ];
        }
        if (count($rows) > 20) {
            return [
                'status' => 'POSSIBLE_MATCH',
                'message' => 'More than 20 AUB records share this reference. Investigate manually.',
                'supporting_evidence_only' => true,
                'auto_confirmed' => false,
                'candidates' => [],
            ];
        }

        $candidates = [];
        foreach ($rows as $row) {
            $amountMatch = self::amountInCents($row['amount']) === self::amountInCents($amount);
            $dateMatch = $row['transaction_date'] === $date;
            $usedElsewhere = $row['matched_payment_id'] !== null;
            $candidate = [
                'id' => (int) $row['id'],
                'reference' => (string) $row['reference_number'],
                'amount' => (string) $row['amount'],
                'date' => (string) $row['transaction_date'],
                'time' => (string) ($row['transaction_time'] ?? ''),
                'source' => (string) $row['source_bank'],
                'statement' => (string) $row['filename'],
                'statement_id' => (int) $row['statement_id'],
                'row_status' => (string) $row['status'],
                'linked_concern_id' => $row['matched_concern_id'] !== null ? (int) $row['matched_concern_id'] : null,
                'linked_payment_id' => $row['matched_payment_id'] !== null ? (int) $row['matched_payment_id'] : null,
                'reference_match' => true,
                'amount_match' => $amountMatch,
                'date_match' => $dateMatch,
                'used_elsewhere' => $usedElsewhere,
            ];
            $candidate['score'] = ($amountMatch ? 2 : 0) + ($dateMatch ? 1 : 0);
            $candidates[] = $candidate;
        }
        usort($candidates, static function (array $a, array $b): int {
            return ($a['used_elsewhere'] <=> $b['used_elsewhere'])
                ?: ($b['score'] <=> $a['score'])
                ?: ($b['id'] <=> $a['id']);
        });
        $best = $candidates[0];
        $exactCount = count(array_filter($candidates, static fn(array $c): bool => $c['score'] === 3 && !$c['used_elsewhere']));
        $alreadyConsumed = count(array_filter($candidates, static fn(array $c): bool => $c['score'] === 3 && $c['used_elsewhere'])) > 0;

        if ($alreadyConsumed) {
            $status = 'MISMATCH';
            $message = 'An identical AUB transaction has already been linked to a posted payment.';
        } elseif ($best['used_elsewhere']) {
            $status = 'MISMATCH';
            $message = 'The closest AUB record is already linked to a posted payment.';
        } elseif ($best['score'] === 3 && $exactCount === 1) {
            $status = 'SUGGESTED_CANDIDATE';
            $message = 'Reference, amount, and date match one available AUB candidate. Manual Accounting review and confirmation required.';
        } elseif ($best['score'] === 3) {
            $status = 'POSSIBLE_MATCH';
            $message = 'Multiple exact AUB candidates exist. Manual selection is required.';
        } elseif ($best['amount_match']) {
            $status = 'POSSIBLE_MATCH';
            $message = 'Reference and amount agree, but transaction dates differ.';
        } else {
            $status = 'MISMATCH';
            $message = 'An AUB reference exists, but the amounts differ (amount discrepancy).';
        }

        return [
            'status' => $status,
            'message' => $message,
            'bank_row_id' => $best['id'],
            'reference' => ['receipt_value' => $ocr['reference_number'], 'bank_value' => $best['reference'], 'status' => 'MATCH'],
            'amount' => [
                'receipt_value' => $amount,
                'bank_value' => $best['amount'],
                'difference_cents' => self::amountInCents($amount) - self::amountInCents($best['amount']),
                'status' => $best['amount_match'] ? 'MATCH' : 'DIFFERENCE',
            ],
            'date' => ['receipt_value' => $date, 'bank_value' => $best['date'], 'status' => $best['date_match'] ? 'MATCH' : 'DIFFERENCE'],
            'supporting_evidence_only' => true,
            'auto_confirmed' => false,
            'matched_transaction' => $best,
            'candidates' => $candidates,
        ];
    }

    public static function computeRowFingerprint(
        string $sourceBank,
        string $date,
        string $time,
        string $reference,
        string $amountDecimal,
        string $description
    ): string {
        $canonical = implode('|', [
            strtoupper(trim($sourceBank)),
            trim($date),
            trim($time) !== '' ? trim($time) : '00:00:00',
            strtoupper(trim($reference)),
            trim($amountDecimal),
            strtoupper(trim($description)),
        ]);
        return hash('sha256', $canonical);
    }

    public static function amountInCents($amount): ?int
    {
        if ($amount === null || !preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', trim((string) $amount), $parts)) {
            return null;
        }
        $whole = (int) $parts[2];
        $fraction = (int) str_pad($parts[3] ?? '', 2, '0');
        $cents = $whole * 100 + $fraction;
        return $parts[1] === '-' ? -$cents : $cents;
    }

    private static function shareStudentNumberToken(string $descA, string $descB): bool
    {
        if ($descA === '' || $descB === '') {
            return false;
        }
        preg_match_all('/\b(?:20\d{2}-\d{4,8}|S?\d{7,12})\b/', $descA, $mA);
        preg_match_all('/\b(?:20\d{2}-\d{4,8}|S?\d{7,12})\b/', $descB, $mB);
        if (empty($mA[0]) || empty($mB[0])) {
            return false;
        }
        return count(array_intersect($mA[0], $mB[0])) > 0;
    }

    private function hasPhase3cSchema(): bool
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return false;
            }
            $col = $this->pdo->query("SHOW COLUMNS FROM bank_statement_rows LIKE 'row_fingerprint'");
            return $col !== false && (bool) $col->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
