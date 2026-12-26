<?php

declare(strict_types=1);

require_once __DIR__ . '/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/AcademicTermContracts.php';

/**
 * Academic Year & Term module of the Fee Catalogue & Policy service (FS-06, FS-T4).
 *
 * Rules: J5 Master Register Rev 4 (J5.1-J5.44, OR-01 to OR-15). Tables: migration A
 * (fee-setup-v2-terms). Every write runs inside the shared idempotency/outbox envelope,
 * takes the single calendar lock first (this serializes every AY and term write, so row locks
 * taken afterwards cannot deadlock each other), and writes its audit row in the same transaction.
 * Rejected lifecycle attempts and authorization failures are audited separately after the
 * rollback (J5.44, D.9).
 *
 * Clock (owner decision 2026-11-13): every time this service stores comes from the database clock,
 * NOW(), on the Payment connection, which runs at time_zone '+08:00' (Asia/Manila, no DST). The
 * service never formats times in PHP, so there is one clock source.
 *
 * Boundary (FS-06): this service reads and writes only the academic_* tables and the shared
 * audit outbox. Billing activity and close blockers come only through the read-only
 * TermActivityReader and TermCloseBlockerReader interfaces, implemented on the Billing and
 * Payment side. It never queries or writes billing, payment, concern, or reconciliation tables.
 *
 * Not in scope here (recorded so they are not forgotten):
 * - OR-06 / ISS-06 non-critical pending activities before archiving: list deferred by the owner.
 * - OR-15 archiving a never-opened term's Draft Fee Group Versions: those tables arrive in FS-T6/FS-T8.
 * - Granting `academic_term.manage`: done in FS-T5b (accounting_admin bundle + explicit grant, like fee.activate).
 */

final class AcademicTermValidationException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(string $code, public readonly array $details = [], ?Throwable $previous = null)
    {
        parent::__construct($code, 0, $previous);
    }
}

final class AcademicTermAuthorizationException extends RuntimeException
{
}

final class AcademicTermNotFoundException extends RuntimeException
{
}

final class AcademicTermConflictException extends RuntimeException
{
}

final class AcademicTermService
{
    public const PERMISSION_MANAGE = 'academic_term.manage';

    private const SEMESTERS = ['1st', '2nd', 'Summer'];
    private const YEAR_FIELDS = ['ay_code', 'start_date', 'end_date', 'description'];
    private const TERM_FIELDS = ['academic_year_id', 'semester_type', 'term_name', 'start_date', 'end_date', 'description'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SchoolSalesCatalogMutationInfrastructure $mutation,
        private readonly PaymentAuditOutboxService $outbox,
        private readonly TermActivityReader $activityReader,
        private readonly TermCloseBlockerReader $closeBlockerReader,
        // FS-T8: archives the Drafts of an unused Upcoming term together with the term (OR-12, OR-15).
        // Optional so older callers keep working; production entry points pass it.
        private readonly ?TermDraftArchiver $draftArchiver = null
    ) {
    }

    // ------------------------------------------------------------------ reads

    /** @return list<array<string,mixed>> */
    public function years(): array
    {
        $rows = $this->pdo->query($this->yearSelect() . ' ORDER BY y.start_date DESC, y.academic_year_id DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $row): array => $this->yearRow($row), $rows);
    }

    /** @return array<string,mixed> */
    public function year(int $academicYearId): array
    {
        $stmt = $this->pdo->prepare($this->yearSelect() . ' WHERE y.academic_year_id = ?');
        $stmt->execute([$academicYearId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new AcademicTermNotFoundException('ACADEMIC_YEAR_NOT_FOUND');
        return $this->yearRow($row);
    }

    /** @return list<array<string,mixed>> */
    public function terms(?int $academicYearId = null, ?string $status = null): array
    {
        $sql = $this->termSelect() . ' WHERE 1 = 1';
        $params = [];
        if ($academicYearId !== null) {
            $sql .= ' AND t.academic_year_id = ?';
            $params[] = $academicYearId;
        }
        if ($status !== null) {
            $status = strtoupper(trim($status));
            if (!in_array($status, ['UPCOMING', 'OPEN', 'CLOSED', 'ARCHIVED'], true)) {
                throw new AcademicTermValidationException('INVALID_TERM_STATUS_FILTER');
            }
            $sql .= ' AND t.status = ?';
            $params[] = $status;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY t.start_date DESC, t.academic_term_id DESC');
        $stmt->execute($params);
        return array_map(fn(array $row): array => $this->termRow($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    public function term(int $academicTermId): array
    {
        return $this->termRow($this->fetchTerm($academicTermId, false));
    }

    /** @return list<array<string,mixed>> */
    public function statusHistory(int $academicTermId): array
    {
        $this->fetchTerm($academicTermId, false);
        $stmt = $this->pdo->prepare(
            'SELECT status_history_id, from_status, to_status, reason, actor_user_id, correlation_id, created_at
             FROM academic_term_status_history
             WHERE academic_term_id = ?
             ORDER BY created_at, status_history_id'
        );
        $stmt->execute([$academicTermId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The current operational academic year (J5.16, OD-7 answered 2026-11-13): the AY of the Open
     * term; if no term is Open, the AY of the most recently opened term (by opened_at). Null when no
     * term has ever been opened. Archiving the current AY is refused. Changes nothing.
     */
    public function currentAcademicYearId(): ?int
    {
        $open = $this->pdo->query("SELECT academic_year_id FROM academic_terms WHERE status = 'OPEN' LIMIT 1")->fetchColumn();
        if ($open !== false) return (int) $open;
        $last = $this->pdo->query('SELECT academic_year_id FROM academic_terms WHERE opened_at IS NOT NULL
                                   ORDER BY opened_at DESC, academic_term_id DESC LIMIT 1')->fetchColumn();
        return $last === false ? null : (int) $last;
    }

    /** Opening summary for the confirmation screen (J5.43). Changes nothing. @return array<string,mixed> */
    public function openingReadiness(int $academicTermId): array
    {
        $term = $this->fetchTerm($academicTermId, false);
        $checks = $this->openingChecks($term);
        return [
            'term' => $this->termRow($term),
            'ready' => $term['status'] === 'UPCOMING' && $this->allPassed($checks),
            'checks' => $checks,
        ];
    }

    /** Closing summary (J5.24-J5.26, OR-07). Changes nothing. @return array<string,mixed> */
    public function closingReadiness(int $academicTermId): array
    {
        $term = $this->fetchTerm($academicTermId, false);
        $blockers = $this->closeBlockerReader->closeBlockers($term);
        return [
            'term' => $this->termRow($term),
            'ready' => $term['status'] === 'OPEN' && $blockers === [],
            'blockers' => $blockers,
            'requires_assessment_confirmation' => true,
        ];
    }

    // ------------------------------------------------------------------ academic year writes

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function createYear(string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_YEAR_CREATE', 'academic_year', null, $correlationId, $input, $actor, false,
            function () use ($input, $actor): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, self::YEAR_FIELDS);
                $code = $this->ayCode($input['ay_code'] ?? null);
                [$start, $end] = $this->dateRange($input['start_date'] ?? null, $input['end_date'] ?? null);
                $description = $this->optionalText($input['description'] ?? null, 500, 'INVALID_DESCRIPTION');

                $this->assertYearCodeFree($code, null);
                $this->assertNoYearOverlap($start, $end, null);

                $stmt = $this->pdo->prepare(
                    'INSERT INTO academic_years (ay_code, start_date, end_date, description, created_by)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([$code, $start, $end, $description, $this->actorId($actor)]);
                $year = $this->year((int) $this->pdo->lastInsertId());
                return new CatalogMutationOutcome($year, [
                    'entity_id' => $year['academic_year_id'],
                    'detail' => 'Academic year ' . $code . ' created.',
                    'after_state' => $year,
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function updateYear(int $academicYearId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_YEAR_UPDATE', 'academic_year', $academicYearId, $correlationId, $input, $actor, false,
            function () use ($academicYearId, $input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, array_merge(self::YEAR_FIELDS, ['row_version', 'reason']));
                $reason = $this->reason($input['reason'] ?? null);
                $before = $this->lockYear($academicYearId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                $status = $before['status'];
                if (in_array($status, ['COMPLETED', 'ARCHIVED'], true)) {
                    throw new AcademicTermValidationException('ACADEMIC_YEAR_READ_ONLY', ['status' => $status]);
                }

                $code = array_key_exists('ay_code', $input) ? $this->ayCode($input['ay_code']) : $before['ay_code'];
                $start = array_key_exists('start_date', $input) ? $this->date($input['start_date'], 'INVALID_START_DATE') : $before['start_date'];
                $end = array_key_exists('end_date', $input) ? $this->date($input['end_date'], 'INVALID_END_DATE') : $before['end_date'];
                $description = array_key_exists('description', $input)
                    ? $this->optionalText($input['description'], 500, 'INVALID_DESCRIPTION') : $before['description'];

                $changes = $this->changes($before, ['ay_code' => $code, 'start_date' => $start, 'end_date' => $end, 'description' => $description]);
                if ($changes === []) throw new AcademicTermValidationException('NO_CHANGES');

                if (isset($changes['ay_code'])) {
                    // OR-04: the label is editable only while the AY is Upcoming.
                    if ($status !== 'UPCOMING') throw new AcademicTermValidationException('ACADEMIC_YEAR_LABEL_LOCKED', ['status' => $status]);
                    $this->assertYearCodeFree($code, $academicYearId);
                    foreach ($this->termsOfYear($academicYearId) as $term) {
                        if ($this->activityReader->hasFinancialActivity((string) $before['ay_code'], (string) $term['semester_type'])) {
                            throw new AcademicTermValidationException('ACADEMIC_YEAR_LABEL_LOCKED_BY_FINANCIAL_ACTIVITY',
                                ['term_id' => (int) $term['academic_term_id']]);
                        }
                    }
                }
                if (isset($changes['start_date']) || isset($changes['end_date'])) {
                    $this->assertEndAfterStart($start, $end);
                    $this->assertNoYearOverlap($start, $end, $academicYearId);
                    $outside = array_values(array_filter(
                        $this->termsOfYear($academicYearId),
                        fn(array $t): bool => $t['start_date'] < $start || $t['end_date'] > $end
                    ));
                    if ($outside !== []) {
                        throw new AcademicTermValidationException('TERM_OUTSIDE_ACADEMIC_YEAR', ['terms' => $this->termRefs($outside)]);
                    }
                }

                $stmt = $this->pdo->prepare(
                    'UPDATE academic_years
                     SET ay_code = ?, start_date = ?, end_date = ?, description = ?, row_version = row_version + 1
                     WHERE academic_year_id = ?'
                );
                $stmt->execute([$code, $start, $end, $description, $academicYearId]);
                $after = $this->year($academicYearId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic year ' . $after['ay_code'] . ' changed. Reason: ' . $this->clip($reason, 300),
                    'before_state' => $this->pick($before, array_keys($changes)),
                    'after_state' => $this->pick($after, array_keys($changes)) + ['reason' => $reason],
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function archiveYear(int $academicYearId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_YEAR_ARCHIVE', 'academic_year', $academicYearId, $correlationId, $input, $actor, true,
            function () use ($academicYearId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['row_version', 'reason', 'confirm']);
                $reason = $this->reason($input['reason'] ?? null);
                $this->requireConfirmation($input['confirm'] ?? null, 'CONFIRMATION_REQUIRED');
                $before = $this->lockYear($academicYearId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                if ($before['status'] === 'ARCHIVED') throw new AcademicTermValidationException('ACADEMIC_YEAR_ALREADY_ARCHIVED');
                $terms = $this->termsOfYear($academicYearId);
                // J5.16 + OR-04: at least one term, and every term Closed or Archived.
                if ($terms === []) throw new AcademicTermValidationException('ACADEMIC_YEAR_HAS_NO_TERMS');
                $unfinished = array_values(array_filter($terms, fn(array $t): bool => !in_array($t['status'], ['CLOSED', 'ARCHIVED'], true)));
                if ($unfinished !== []) {
                    throw new AcademicTermValidationException('ACADEMIC_YEAR_HAS_UNFINISHED_TERMS', ['terms' => $this->termRefs($unfinished)]);
                }
                // J5.16: the current operational AY cannot be archived (OD-7 defines "current"). Read under
                // the calendar lock, so no term can be opened or closed between this check and the update.
                // Added in FS-T5b: the FS-T4 service checked only the term statuses (docs win over code).
                if ($this->currentAcademicYearId() === $academicYearId) {
                    throw new AcademicTermValidationException('ACADEMIC_YEAR_IS_CURRENT');
                }
                $stmt = $this->pdo->prepare(
                    'UPDATE academic_years
                     SET archived_at = NOW(), archived_by = ?, archive_reason = ?, row_version = row_version + 1
                     WHERE academic_year_id = ?'
                );
                $stmt->execute([$this->actorId($actor), $reason, $academicYearId]);
                $after = $this->year($academicYearId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic year ' . $after['ay_code'] . ' archived. Reason: ' . $this->clip($reason, 300),
                    'before_state' => ['status' => $before['status']],
                    'after_state' => ['status' => $after['status'], 'reason' => $reason],
                ]);
            });
    }

    // ------------------------------------------------------------------ term writes

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function createTerm(string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_TERM_CREATE', 'academic_term', null, $correlationId, $input, $actor, false,
            function () use ($input, $actor, $correlationId): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, self::TERM_FIELDS);
                $yearId = $this->positiveId($input['academic_year_id'] ?? null, 'INVALID_ACADEMIC_YEAR_ID');
                $semester = $this->semester($input['semester_type'] ?? null);
                $name = $this->requiredText($input['term_name'] ?? null, 100, 'INVALID_TERM_NAME');
                [$start, $end] = $this->dateRange($input['start_date'] ?? null, $input['end_date'] ?? null);
                $description = $this->optionalText($input['description'] ?? null, 500, 'INVALID_DESCRIPTION');

                $year = $this->lockYear($yearId);
                $this->assertYearAcceptsTerms($year);
                $this->assertSemesterFree($yearId, $semester, null);
                $this->assertInsideYear($year, $start, $end);
                $this->assertNoTermOverlap($start, $end, null);

                $stmt = $this->pdo->prepare(
                    'INSERT INTO academic_terms (academic_year_id, semester_type, term_name, description, start_date, end_date, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$yearId, $semester, $name, $description, $start, $end, $this->actorId($actor)]);
                $termId = (int) $this->pdo->lastInsertId();
                $this->history($termId, null, 'UPCOMING', null, $actor, $correlationId);
                $term = $this->term($termId);
                return new CatalogMutationOutcome($term, [
                    'entity_id' => $termId,
                    'detail' => 'Academic term ' . $name . ' created as Upcoming.',
                    'after_state' => $term,
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function updateTerm(int $academicTermId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_TERM_UPDATE', 'academic_term', $academicTermId, $correlationId, $input, $actor, false,
            function () use ($academicTermId, $input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, array_merge(self::TERM_FIELDS, ['row_version', 'reason']));
                $reason = $this->reason($input['reason'] ?? null);
                $before = $this->lockTerm($academicTermId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                $status = $before['status'];
                if (in_array($status, ['CLOSED', 'ARCHIVED'], true)) {
                    throw new AcademicTermValidationException('ACADEMIC_TERM_READ_ONLY', ['status' => $status]);
                }

                $new = [
                    'academic_year_id' => array_key_exists('academic_year_id', $input)
                        ? $this->positiveId($input['academic_year_id'], 'INVALID_ACADEMIC_YEAR_ID') : (int) $before['academic_year_id'],
                    'semester_type' => array_key_exists('semester_type', $input) ? $this->semester($input['semester_type']) : $before['semester_type'],
                    'term_name' => array_key_exists('term_name', $input)
                        ? $this->requiredText($input['term_name'], 100, 'INVALID_TERM_NAME') : $before['term_name'],
                    'start_date' => array_key_exists('start_date', $input) ? $this->date($input['start_date'], 'INVALID_START_DATE') : $before['start_date'],
                    'end_date' => array_key_exists('end_date', $input) ? $this->date($input['end_date'], 'INVALID_END_DATE') : $before['end_date'],
                    'description' => array_key_exists('description', $input)
                        ? $this->optionalText($input['description'], 500, 'INVALID_DESCRIPTION') : $before['description'],
                ];
                $changes = $this->changes($before, $new);
                if ($changes === []) throw new AcademicTermValidationException('NO_CHANGES');

                $keyChanged = isset($changes['academic_year_id']) || isset($changes['semester_type']);
                $datesChanged = isset($changes['start_date']) || isset($changes['end_date']);

                // OR-05, OR-14: AY and semester type can change only while Upcoming.
                if ($status === 'OPEN' && isset($changes['academic_year_id'])) throw new AcademicTermValidationException('TERM_ACADEMIC_YEAR_LOCKED_AFTER_OPEN');
                if ($status === 'OPEN' && isset($changes['semester_type'])) throw new AcademicTermValidationException('TERM_SEMESTER_LOCKED_AFTER_OPEN');

                // J5.39, OR-09: dates (and the AY/semester association) lock once any financial record exists.
                if (($keyChanged || $datesChanged)
                    && $this->activityReader->hasFinancialActivity((string) $before['ay_code'], (string) $before['semester_type'])) {
                    throw new AcademicTermValidationException($datesChanged ? 'TERM_DATES_LOCKED_BY_FINANCIAL_ACTIVITY' : 'TERM_KEY_LOCKED_BY_FINANCIAL_ACTIVITY');
                }

                $year = $new['academic_year_id'] === (int) $before['academic_year_id']
                    ? $this->lockYear((int) $before['academic_year_id'])
                    : $this->lockYear($new['academic_year_id']);
                if (isset($changes['academic_year_id'])) $this->assertYearAcceptsTerms($year);
                if ($keyChanged) $this->assertSemesterFree($new['academic_year_id'], $new['semester_type'], $academicTermId);
                if ($keyChanged || $datesChanged) {
                    $this->assertEndAfterStart($new['start_date'], $new['end_date']);
                    $this->assertInsideYear($year, $new['start_date'], $new['end_date']);
                    $this->assertNoTermOverlap($new['start_date'], $new['end_date'], $academicTermId);
                }

                $stmt = $this->pdo->prepare(
                    'UPDATE academic_terms
                     SET academic_year_id = ?, semester_type = ?, term_name = ?, start_date = ?, end_date = ?,
                         description = ?, row_version = row_version + 1
                     WHERE academic_term_id = ?'
                );
                $stmt->execute([$new['academic_year_id'], $new['semester_type'], $new['term_name'],
                    $new['start_date'], $new['end_date'], $new['description'], $academicTermId]);
                $after = $this->term($academicTermId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic term ' . $after['term_name'] . ' changed. Reason: ' . $this->clip($reason, 300),
                    'before_state' => $this->pick($before, array_keys($changes)),
                    'after_state' => $this->pick($after, array_keys($changes)) + ['reason' => $reason],
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function openTerm(int $academicTermId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_TERM_OPEN', 'academic_term', $academicTermId, $correlationId, $input, $actor, true,
            function () use ($academicTermId, $input, $actor, $correlationId): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['row_version', 'confirm']);
                $this->requireConfirmation($input['confirm'] ?? null, 'OPEN_CONFIRMATION_REQUIRED');
                $before = $this->lockTerm($academicTermId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                $this->assertTransition($before['status'], 'OPEN');
                $this->lockYear((int) $before['academic_year_id']);

                $checks = $this->openingChecks($before);
                if (!$this->allPassed($checks)) {
                    throw new AcademicTermValidationException('TERM_OPEN_BLOCKED', ['checks' => $checks]);
                }

                $stmt = $this->pdo->prepare(
                    "UPDATE academic_terms
                     SET status = 'OPEN', opened_at = NOW(), opened_by = ?, row_version = row_version + 1
                     WHERE academic_term_id = ? AND status = 'UPCOMING'"
                );
                $stmt->execute([$this->actorId($actor), $academicTermId]);
                if ($stmt->rowCount() !== 1) throw new AcademicTermConflictException('ACADEMIC_TERM_CONCURRENCY_CONFLICT');
                $this->history($academicTermId, 'UPCOMING', 'OPEN', null, $actor, $correlationId);
                $after = $this->term($academicTermId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic term ' . $after['term_name'] . ' opened.',
                    'before_state' => ['status' => 'UPCOMING'],
                    'after_state' => ['status' => 'OPEN', 'checks' => $checks],
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function closeTerm(int $academicTermId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_TERM_CLOSE', 'academic_term', $academicTermId, $correlationId, $input, $actor, true,
            function () use ($academicTermId, $input, $actor, $correlationId): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['row_version', 'reason', 'confirm_all_enrolled_assessed']);
                $reason = $this->reason($input['reason'] ?? null);
                // OR-07: until Registrar data exists, the closer confirms that every enrolled student was assessed.
                $this->requireConfirmation($input['confirm_all_enrolled_assessed'] ?? null, 'ASSESSMENT_CONFIRMATION_REQUIRED');
                $before = $this->lockTerm($academicTermId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                $this->assertTransition($before['status'], 'CLOSED');

                $blockers = $this->closeBlockerReader->closeBlockers($before);
                if ($blockers !== []) {
                    throw new AcademicTermValidationException('TERM_CLOSE_BLOCKED', ['blockers' => $blockers]);
                }

                $stmt = $this->pdo->prepare(
                    "UPDATE academic_terms
                     SET status = 'CLOSED', closed_at = NOW(), closed_by = ?, close_reason = ?, not_assessed_confirmed = 1,
                         row_version = row_version + 1
                     WHERE academic_term_id = ? AND status = 'OPEN'"
                );
                $stmt->execute([$this->actorId($actor), $reason, $academicTermId]);
                if ($stmt->rowCount() !== 1) throw new AcademicTermConflictException('ACADEMIC_TERM_CONCURRENCY_CONFLICT');
                $this->history($academicTermId, 'OPEN', 'CLOSED', $reason, $actor, $correlationId);
                $after = $this->term($academicTermId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic term ' . $after['term_name'] . ' closed. Reason: ' . $this->clip($reason, 300),
                    'before_state' => ['status' => 'OPEN'],
                    'after_state' => ['status' => 'CLOSED', 'reason' => $reason, 'all_enrolled_assessed_confirmed' => true],
                ]);
            });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function archiveTerm(int $academicTermId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('ACADEMIC_TERM_ARCHIVE', 'academic_term', $academicTermId, $correlationId, $input, $actor, true,
            function () use ($academicTermId, $input, $actor, $correlationId): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['row_version', 'reason', 'confirm']);
                $reason = $this->reason($input['reason'] ?? null);
                $this->requireConfirmation($input['confirm'] ?? null, 'CONFIRMATION_REQUIRED');
                $before = $this->lockTerm($academicTermId);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                $this->assertTransition($before['status'], 'ARCHIVED');
                // OR-12: an Upcoming term may be archived only if it was never opened.
                if ($before['status'] === 'UPCOMING' && $before['opened_at'] !== null) {
                    throw new AcademicTermValidationException('TERM_WAS_OPENED');
                }
                // OR-06 readiness (non-critical pending activities) is not checked: the list is deferred (ISS-06).

                $stmt = $this->pdo->prepare(
                    "UPDATE academic_terms
                     SET status = 'ARCHIVED', archived_at = NOW(), archived_by = ?, archive_reason = ?, row_version = row_version + 1
                     WHERE academic_term_id = ? AND status = ?"
                );
                $stmt->execute([$this->actorId($actor), $reason, $academicTermId, $before['status']]);
                if ($stmt->rowCount() !== 1) throw new AcademicTermConflictException('ACADEMIC_TERM_CONCURRENCY_CONFLICT');
                $this->history($academicTermId, $before['status'], 'ARCHIVED', $reason, $actor, $correlationId);
                // OR-12 + OR-15: Drafts prepared for a never-opened term are archived with it, in this transaction.
                $draftsArchived = ($before['status'] === 'UPCOMING' && $this->draftArchiver !== null)
                    ? $this->draftArchiver->archiveDraftsOfTerm($academicTermId, $this->actorId($actor), 'Term archived unused: ' . $reason)
                    : 0;
                $after = $this->term($academicTermId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Academic term ' . $after['term_name'] . ' archived. Reason: ' . $this->clip($reason, 300)
                        . ($draftsArchived > 0 ? ' Draft fee schedules archived with it: ' . $draftsArchived . '.' : ''),
                    'before_state' => ['status' => $before['status']],
                    'after_state' => ['status' => 'ARCHIVED', 'reason' => $reason, 'drafts_archived' => $draftsArchived],
                ]);
            });
    }

    // ------------------------------------------------------------------ write envelope

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @param callable():CatalogMutationOutcome $mutation
     * @return array<string,mixed>
     */
    private function write(string $action, string $entityType, ?int $entityId, string $correlationId, array $input,
                           array $actor, bool $auditRejections, callable $mutation): array
    {
        try {
            $this->requireManage($actor);
        } catch (AcademicTermAuthorizationException $e) {
            $this->recordRejection($action . '_DENIED', $entityType, $entityId, $input, $actor, $e->getMessage(), [], $correlationId);
            throw $e;
        }

        $request = ['action' => $action, 'entity_id' => $entityId, 'input' => $input];
        $audit = $this->auditBase($action, $entityType, $entityId, $actor);
        try {
            // The calendar lock is taken first, before the envelope's outbox lookup (lock order:
            // calendar -> outbox -> AY/term rows). Taking it later caused deadlocks under real
            // parallel requests (FS-T4b).
            return $this->mutation->execute($correlationId, $request, $audit,
                fn(): CatalogMutationOutcome => $mutation(),
                function (PDO $pdo): void {
                    $lock = $pdo->query('SELECT lock_id FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
                    if ($lock === false) throw new LogicException('ACADEMIC_CALENDAR_LOCK_ROW_MISSING');
                });
        } catch (AcademicTermValidationException $e) {
            if ($auditRejections) {
                $this->recordRejection($action . '_REJECTED', $entityType, $entityId, $input, $actor, $e->getMessage(), $e->details, $correlationId);
            }
            throw $e;
        } catch (PDOException $e) {
            $translated = $this->translate($e);
            if ($auditRejections && $translated instanceof AcademicTermValidationException) {
                $this->recordRejection($action . '_REJECTED', $entityType, $entityId, $input, $actor, $translated->getMessage(), [], $correlationId);
            }
            throw $translated;
        }
    }

    private function translate(PDOException $e): Throwable
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = $e->getMessage();
        // 1020 = "Record has changed since last read" (MariaDB 11.6+ snapshot isolation). Every write here takes the
        // calendar lock first and then locks its AY/term rows before any plain read (D-1), so 1020 is not expected;
        // if it happens it means the same as a lock wait timeout or deadlock: nothing saved, reload (409).
        if (in_array($driverCode, [1020, 1205, 1213], true)) {
            return new AcademicTermConflictException('ACADEMIC_TERM_CONCURRENCY_CONFLICT', 0, $e);
        }
        if ($driverCode === 1062) {
            if (str_contains($message, 'uq_academic_terms_single_open')) return new AcademicTermValidationException('ANOTHER_TERM_IS_OPEN', [], $e);
            if (str_contains($message, 'uq_academic_terms_year_semester')) return new AcademicTermValidationException('TERM_ALREADY_EXISTS', [], $e);
            if (str_contains($message, 'uq_academic_years_code')) return new AcademicTermValidationException('ACADEMIC_YEAR_ALREADY_EXISTS', [], $e);
        }
        if ($driverCode === 4025) {
            return new AcademicTermValidationException('ACADEMIC_TERM_CONSTRAINT_FAILED', [], $e);
        }
        return $e;
    }

    /**
     * Audit a rejected or denied attempt in its own transaction, after the business rollback.
     * It uses a fresh correlation id, so the caller's id stays free for a corrected retry.
     *
     * @param array<string,mixed> $input @param array<string,mixed> $actor @param array<string,mixed> $details
     */
    private function recordRejection(string $action, string $entityType, ?int $entityId, array $input, array $actor,
                                     string $code, array $details, string $attemptCorrelationId): void
    {
        $auditCorrelationId = CatalogCorrelationId::generate();
        try {
            $event = $this->auditBase($action, $entityType, $entityId, $actor);
            $event['detail'] = $this->clip('Rejected: ' . $code . '.', 500);
            $event['after_state'] = ['code' => $code, 'details' => $details];
            $result = ['outcome' => 'rejected', 'code' => $code, 'attempt_correlation_id' => $attemptCorrelationId];
            $this->pdo->beginTransaction();
            $this->outbox->insertPending($auditCorrelationId, CatalogCanonicalJson::fingerprint(['rejected' => $action, 'input' => $input]), $event, $result);
            $this->pdo->commit();
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log('Academic term rejection audit could not be written: ' . $t->getMessage());
            return;
        }
        $this->outbox->deliver($auditCorrelationId);
    }

    // ------------------------------------------------------------------ rules

    /** @param array<string,mixed> $term @return list<array{check:string,passed:bool,details:array<string,mixed>}> */
    private function openingChecks(array $term): array
    {
        $checks = [];
        $required = [];
        foreach (['academic_year_id', 'semester_type', 'term_name', 'start_date', 'end_date'] as $field) {
            if (trim((string) ($term[$field] ?? '')) === '') $required[] = $field;
        }
        $checks[] = ['check' => 'REQUIRED_FIELDS_COMPLETE', 'passed' => $required === [], 'details' => ['missing' => $required]];

        $year = $this->year((int) $term['academic_year_id']);
        $yearOk = in_array($year['status'], ['UPCOMING', 'ACTIVE'], true);
        $checks[] = ['check' => 'ACADEMIC_YEAR_ACCEPTS_TERMS', 'passed' => $yearOk, 'details' => ['academic_year_status' => $year['status']]];

        $inside = $term['start_date'] >= $year['start_date'] && $term['end_date'] <= $year['end_date'] && $term['end_date'] > $term['start_date'];
        $checks[] = ['check' => 'DATES_VALID_INSIDE_ACADEMIC_YEAR', 'passed' => $inside,
            'details' => ['academic_year_start' => $year['start_date'], 'academic_year_end' => $year['end_date']]];

        $overlaps = $this->overlappingTerms((string) $term['start_date'], (string) $term['end_date'], (int) $term['academic_term_id']);
        $checks[] = ['check' => 'NO_DATE_OVERLAP', 'passed' => $overlaps === [], 'details' => ['conflicting_terms' => $this->termRefs($overlaps)]];

        $stmt = $this->pdo->prepare("SELECT t.*, y.ay_code FROM academic_terms t JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                                     WHERE t.status = 'OPEN' AND t.academic_term_id <> ?");
        $stmt->execute([(int) $term['academic_term_id']]);
        $open = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $checks[] = ['check' => 'NO_OTHER_OPEN_TERM', 'passed' => $open === [], 'details' => ['open_terms' => $this->termRefs($open)]];
        return $checks;
    }

    /** @param list<array{passed:bool}> $checks */
    private function allPassed(array $checks): bool
    {
        foreach ($checks as $check) if (!$check['passed']) return false;
        return true;
    }

    /** Forward-only lifecycle (OR-01, D.1). No reopen, restore, or delete. */
    private function assertTransition(string $from, string $to): void
    {
        $allowed = ['UPCOMING' => ['OPEN', 'ARCHIVED'], 'OPEN' => ['CLOSED'], 'CLOSED' => ['ARCHIVED'], 'ARCHIVED' => []];
        if (in_array($to, $allowed[$from] ?? [], true)) return;
        $code = match (true) {
            $from === $to => 'TERM_ALREADY_' . $to,
            $from === 'CLOSED' && $to === 'OPEN' => 'TERM_REOPEN_NOT_ALLOWED',
            $from === 'ARCHIVED' => 'TERM_RESTORE_NOT_ALLOWED',
            $from === 'OPEN' && $to === 'ARCHIVED' => 'TERM_MUST_BE_CLOSED_BEFORE_ARCHIVE',
            $from === 'UPCOMING' && $to === 'CLOSED' => 'TERM_NOT_OPEN',
            default => 'TERM_TRANSITION_NOT_ALLOWED',
        };
        throw new AcademicTermValidationException($code, ['from' => $from, 'to' => $to]);
    }

    /** @param array<string,mixed> $year */
    private function assertYearAcceptsTerms(array $year): void
    {
        // OR-04: Completed and Archived AYs are View-Only and accept no new terms.
        if (!in_array($year['status'], ['UPCOMING', 'ACTIVE'], true)) {
            throw new AcademicTermValidationException('ACADEMIC_YEAR_CLOSED_FOR_NEW_TERMS', ['academic_year_status' => $year['status']]);
        }
    }

    private function assertSemesterFree(int $yearId, string $semester, ?int $exceptTermId): void
    {
        // J5.9: AY + semester is unique in every status, also when the AY or semester is corrected (OR-05, OR-14).
        $stmt = $this->pdo->prepare(
            'SELECT academic_term_id FROM academic_terms WHERE academic_year_id = ? AND semester_type = ? AND academic_term_id <> ?'
        );
        $stmt->execute([$yearId, $semester, $exceptTermId ?? 0]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            throw new AcademicTermValidationException('TERM_ALREADY_EXISTS', ['academic_term_id' => (int) $existing]);
        }
    }

    /** @param array<string,mixed> $year */
    private function assertInsideYear(array $year, string $start, string $end): void
    {
        if ($start < $year['start_date'] || $end > $year['end_date']) {
            throw new AcademicTermValidationException('TERM_OUTSIDE_ACADEMIC_YEAR', [
                'academic_year_start' => $year['start_date'], 'academic_year_end' => $year['end_date'],
            ]);
        }
    }

    private function assertNoTermOverlap(string $start, string $end, ?int $exceptTermId): void
    {
        $overlaps = $this->overlappingTerms($start, $end, $exceptTermId ?? 0);
        if ($overlaps !== []) {
            throw new AcademicTermValidationException('TERM_DATES_OVERLAP', ['conflicting_terms' => $this->termRefs($overlaps)]);
        }
    }

    /**
     * J5.38 + OR-08: inclusive calendar dates; overlap when each starts on or before the other's end.
     * Every term in every status counts. A next-day start is adjacent, not an overlap.
     *
     * @return list<array<string,mixed>>
     */
    private function overlappingTerms(string $start, string $end, int $exceptTermId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.academic_term_id, t.term_name, t.semester_type, t.status, t.start_date, t.end_date, y.ay_code
             FROM academic_terms t JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE t.start_date <= ? AND t.end_date >= ? AND t.academic_term_id <> ?
             ORDER BY t.start_date'
        );
        $stmt->execute([$end, $start, $exceptTermId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertNoYearOverlap(string $start, string $end, ?int $exceptYearId): void
    {
        // J5.19 + OR-08: AY ranges cannot overlap, inclusive.
        $stmt = $this->pdo->prepare(
            'SELECT academic_year_id, ay_code, start_date, end_date FROM academic_years
             WHERE start_date <= ? AND end_date >= ? AND academic_year_id <> ?'
        );
        $stmt->execute([$end, $start, $exceptYearId ?? 0]);
        $overlaps = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($overlaps !== []) {
            throw new AcademicTermValidationException('ACADEMIC_YEAR_DATES_OVERLAP', ['conflicting_years' => $overlaps]);
        }
    }

    private function assertYearCodeFree(string $code, ?int $exceptYearId): void
    {
        $stmt = $this->pdo->prepare('SELECT academic_year_id FROM academic_years WHERE ay_code = ? AND academic_year_id <> ?');
        $stmt->execute([$code, $exceptYearId ?? 0]);
        if ($stmt->fetchColumn() !== false) throw new AcademicTermValidationException('ACADEMIC_YEAR_ALREADY_EXISTS');
    }

    /** @param array<string,mixed> $row */
    private function assertRowVersion(array $row, mixed $expected): void
    {
        $version = $this->positiveId($expected, 'ROW_VERSION_REQUIRED');
        if ($version !== (int) $row['row_version']) {
            throw new AcademicTermConflictException('STALE_ROW_VERSION');
        }
    }

    private function assertEndAfterStart(string $start, string $end): void
    {
        // J5.19, J5.20: End must be later than Start. The table CHECKs enforce the same rule (migration A, D7).
        if ($end <= $start) throw new AcademicTermValidationException('END_DATE_MUST_BE_AFTER_START_DATE');
    }

    private function requireConfirmation(mixed $value, string $code): void
    {
        if ($value !== true) throw new AcademicTermValidationException($code);
    }

    // ------------------------------------------------------------------ data access

    /** @return array<string,mixed> */
    private function lockYear(int $academicYearId): array
    {
        $stmt = $this->pdo->prepare('SELECT academic_year_id FROM academic_years WHERE academic_year_id = ? FOR UPDATE');
        $stmt->execute([$academicYearId]);
        if ($stmt->fetchColumn() === false) throw new AcademicTermNotFoundException('ACADEMIC_YEAR_NOT_FOUND');
        return $this->year($academicYearId);
    }

    /** @return array<string,mixed> */
    private function lockTerm(int $academicTermId): array
    {
        return $this->fetchTerm($academicTermId, true);
    }

    /** @return array<string,mixed> */
    private function fetchTerm(int $academicTermId, bool $lock): array
    {
        $stmt = $this->pdo->prepare($this->termSelect() . ' WHERE t.academic_term_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$academicTermId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new AcademicTermNotFoundException('ACADEMIC_TERM_NOT_FOUND');
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function termsOfYear(int $academicYearId): array
    {
        $stmt = $this->pdo->prepare($this->termSelect() . ' WHERE t.academic_year_id = ? ORDER BY t.start_date');
        $stmt->execute([$academicYearId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $actor */
    private function history(int $termId, ?string $from, string $to, ?string $reason, array $actor, string $correlationId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO academic_term_status_history (academic_term_id, from_status, to_status, reason, actor_user_id, correlation_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$termId, $from, $to, $reason, $this->actorId($actor), $correlationId]);
    }

    private function yearSelect(): string
    {
        // Subqueries instead of GROUP BY y.*: MariaDB rejects that under ONLY_FULL_GROUP_BY.
        return 'SELECT y.*,
                       (SELECT COUNT(*) FROM academic_terms t WHERE t.academic_year_id = y.academic_year_id) AS term_count,
                       (SELECT COUNT(*) FROM academic_terms t WHERE t.academic_year_id = y.academic_year_id
                           AND t.status IN (\'CLOSED\', \'ARCHIVED\')) AS finished_term_count,
                       (SELECT COUNT(*) FROM academic_terms t WHERE t.academic_year_id = y.academic_year_id
                           AND t.opened_at IS NOT NULL) AS opened_term_count
                FROM academic_years y';
    }

    private function termSelect(): string
    {
        return 'SELECT t.academic_term_id, t.academic_year_id, y.ay_code, t.semester_type, t.term_name, t.description,
                       t.start_date, t.end_date, t.status, t.opened_at, t.opened_by, t.closed_at, t.closed_by,
                       t.close_reason, t.not_assessed_confirmed, t.archived_at, t.archived_by, t.archive_reason,
                       t.row_version, t.created_by, t.created_at, t.updated_at
                FROM academic_terms t
                JOIN academic_years y ON y.academic_year_id = t.academic_year_id';
    }

    /** J5.18, OR-04, OR-13: AY status is derived; only Archived is stored. @param array<string,mixed> $row @return array<string,mixed> */
    private function yearRow(array $row): array
    {
        $terms = (int) $row['term_count'];
        $status = match (true) {
            $row['archived_at'] !== null => 'ARCHIVED',
            $terms > 0 && (int) $row['finished_term_count'] === $terms => 'COMPLETED',
            (int) $row['opened_term_count'] > 0 => 'ACTIVE',
            default => 'UPCOMING',
        };
        return [
            'academic_year_id' => (int) $row['academic_year_id'],
            'ay_code' => (string) $row['ay_code'],
            'start_date' => (string) $row['start_date'],
            'end_date' => (string) $row['end_date'],
            'description' => $row['description'],
            'status' => $status,
            'term_count' => $terms,
            'archived_at' => $row['archived_at'],
            'archived_by' => $row['archived_by'] === null ? null : (int) $row['archived_by'],
            'archive_reason' => $row['archive_reason'],
            'row_version' => (int) $row['row_version'],
            'created_by' => (int) $row['created_by'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function termRow(array $row): array
    {
        $out = $row;
        foreach (['academic_term_id', 'academic_year_id', 'row_version', 'created_by'] as $key) $out[$key] = (int) $row[$key];
        foreach (['opened_by', 'closed_by', 'archived_by', 'not_assessed_confirmed'] as $key) {
            $out[$key] = $row[$key] === null ? null : (int) $row[$key];
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $terms @return list<array<string,mixed>> */
    private function termRefs(array $terms): array
    {
        return array_map(fn(array $t): array => [
            'academic_term_id' => (int) $t['academic_term_id'],
            'ay_code' => $t['ay_code'] ?? null,
            'term_name' => $t['term_name'] ?? null,
            'status' => $t['status'] ?? null,
            'start_date' => $t['start_date'] ?? null,
            'end_date' => $t['end_date'] ?? null,
        ], $terms);
    }

    // ------------------------------------------------------------------ input helpers

    /** @param array<string,mixed> $input @param list<string> $allowed */
    private function rejectUnknownFields(array $input, array $allowed): void
    {
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) throw new AcademicTermValidationException('UNKNOWN_FIELDS', ['fields' => $unknown]);
    }

    private function ayCode(mixed $value): string
    {
        $code = is_string($value) ? trim($value) : '';
        if (!preg_match('/^([0-9]{4})-([0-9]{4})$/', $code, $m) || (int) $m[2] !== (int) $m[1] + 1) {
            throw new AcademicTermValidationException('INVALID_AY_CODE');
        }
        return $code;
    }

    private function semester(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::SEMESTERS, true)) {
            throw new AcademicTermValidationException('INVALID_SEMESTER_TYPE');
        }
        return $value;
    }

    /** @return array{0:string,1:string} */
    private function dateRange(mixed $start, mixed $end): array
    {
        $s = $this->date($start, 'INVALID_START_DATE');
        $e = $this->date($end, 'INVALID_END_DATE');
        $this->assertEndAfterStart($s, $e);
        return [$s, $e];
    }

    /** OR-08: calendar date without time, YYYY-MM-DD. */
    private function date(mixed $value, string $code): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) throw new AcademicTermValidationException($code);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
        if ($date === false || $date->format('Y-m-d') !== $value) throw new AcademicTermValidationException($code);
        return $value;
    }

    private function reason(mixed $value): string
    {
        return $this->requiredText($value, 500, 'REASON_REQUIRED');
    }

    private function requiredText(mixed $value, int $max, string $code): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > $max) throw new AcademicTermValidationException($code);
        return $text;
    }

    private function optionalText(mixed $value, int $max, string $code): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new AcademicTermValidationException($code);
        $text = trim($value);
        if (mb_strlen($text) > $max) throw new AcademicTermValidationException($code);
        return $text === '' ? null : $text;
    }

    private function positiveId(mixed $value, string $code): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value)) throw new AcademicTermValidationException($code);
        return (int) $id;
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after @return array<string,array{0:mixed,1:mixed}> */
    private function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;
            $same = ($old === null || $value === null) ? $old === $value : (string) $old === (string) $value;
            if (!$same) $changes[$key] = [$old, $value];
        }
        return $changes;
    }

    /** @param array<string,mixed> $row @param list<string> $keys @return array<string,mixed> */
    private function pick(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) $out[$key] = $row[$key] ?? null;
        return $out;
    }

    private function clip(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 3) . '...' : $text;
    }

    // ------------------------------------------------------------------ actor and audit

    /** @param array<string,mixed> $actor */
    private function requireManage(array $actor): void
    {
        $permissions = $actor['permissions'] ?? [];
        if (!is_array($permissions) || !in_array(self::PERMISSION_MANAGE, $permissions, true)) {
            throw new AcademicTermAuthorizationException('ACADEMIC_TERM_MANAGE_REQUIRED');
        }
        $this->actorId($actor);
    }

    /** @param array<string,mixed> $actor */
    private function actorId(array $actor): int
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new AcademicTermAuthorizationException('VALID_ACTOR_REQUIRED');
        return (int) $id;
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function auditBase(string $action, string $entityType, ?int $entityId, array $actor): array
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return [
            'action' => $action, 'module_key' => 'payment', 'entity_type' => $entityType, 'entity_id' => $entityId,
            'detail' => $action, 'actor_user_id' => $id === false ? null : (int) $id,
            'actor_user_name' => $this->limited($actor['user_name'] ?? null, 150),
            'actor_role_key' => $this->limited($actor['role_key'] ?? null, 40),
            'actor_ip_address' => $this->limited($actor['ip_address'] ?? null, 45),
            'actor_user_agent' => $this->limited($actor['user_agent'] ?? null, 255),
        ];
    }

    private function limited(mixed $value, int $max): ?string
    {
        if (!is_string($value) || trim($value) === '') return null;
        return mb_substr(trim($value), 0, $max);
    }

}
