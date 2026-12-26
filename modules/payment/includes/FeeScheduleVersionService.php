<?php

declare(strict_types=1);

require_once __DIR__ . '/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/FeeApplicabilityScopeProvider.php';
require_once __DIR__ . '/AcademicTermContracts.php';

/**
 * Fee Schedule Versions module of the Fee Catalogue & Policy service (FS-06, FS-T8, FS-T9).
 *
 * Owns fee_group_versions, fee_breakdown_lines, and the two scope tables (migration B, FS-T6).
 * Reads the catalogue (groups, breakdowns) and the term status; never writes them.
 *
 * Rules (FS-T1 Rev 4):
 * - FS-02 + OR-15: Drafts are created and edited while their term is Upcoming or Open; activation only
 *   while the term is Open. Active, Superseded, and Archived versions never change. Changing an Active
 *   version = duplicate it into a new Draft, then activate; the previous Active becomes Superseded in the
 *   same transaction. One Draft and one Active per group per term (database keys, OD-3).
 * - FS-02 rule 6: activation never creates or changes billing.
 * - J3 + FS-04 + review fix #3: one amount per breakdown line, > 0, at most 2 decimals, sent as a string
 *   and never handled as a float. The group total is computed by MariaDB in DECIMAL.
 * - J4: behaviour Standard or One-Time only.
 * - FS-07 + J2: applicability per dimension (programs, year levels), chosen explicitly: "all", or a list.
 *   Nothing chosen = not activatable. A line may inherit or narrow, never widen. Values come from
 *   FeeApplicabilityScopeProvider (admin program list; year levels '1'-'4').
 * - OD-9: Drafts show the catalogue's current names; names are copied into snapshots at activation.
 * - Review fix #4: a Draft's lines are replaced as a whole in one transaction (sort_order 1..n).
 * - FS-01: archived breakdowns cannot be added to a Draft, and a Draft containing one cannot be activated.
 * - OR-12 + OR-15: Drafts of an Upcoming term archived unused are archived with it (TermDraftArchiver).
 * - FS-08: writes need fee.manage; activation needs fee.activate (explicit grant). Checked here.
 *
 * Every write runs in the shared idempotency/outbox envelope (one correlation id per user action; audit
 * row in the same transaction; a replay returns the first result).
 * Lock order (FS-T1 6.2): term row (shared), then group row, then version row. The term service takes the
 * calendar lock and the term row first, then calls archiveDraftsOfTerm, which takes group and version rows.
 */

final class FeeScheduleValidationException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(string $code, public readonly array $details = [], ?Throwable $previous = null)
    {
        parent::__construct($code, 0, $previous);
    }
}

final class FeeScheduleAuthorizationException extends RuntimeException
{
}

final class FeeScheduleNotFoundException extends RuntimeException
{
}

final class FeeScheduleConflictException extends RuntimeException
{
}

final class FeeScheduleVersionService implements TermDraftArchiver
{
    public const PERMISSION_MANAGE = 'fee.manage';
    public const PERMISSION_ACTIVATE = 'fee.activate';
    private const AMOUNT_PATTERN = '/^(0|[1-9][0-9]{0,7})(\.[0-9]{1,2})?$/';

    public function __construct(
        private readonly PDO $pdo,
        private readonly SchoolSalesCatalogMutationInfrastructure $mutation,
        private readonly PaymentAuditOutboxService $outbox,
        private readonly FeeApplicabilityScopeProvider $scopes
    ) {
    }

    // ------------------------------------------------------------------ reads

    /** Terms for the term bar, newest first. @return list<array<string,mixed>> */
    public function terms(): array
    {
        return array_map(fn(array $t): array => ['academic_term_id' => (int) $t['academic_term_id'], 'ay_code' => $t['ay_code'],
            'semester_type' => $t['semester_type'], 'term_name' => $t['term_name'], 'status' => $t['status']],
            $this->pdo->query('SELECT t.academic_term_id, y.ay_code, t.semester_type, t.term_name, t.status
                               FROM academic_terms t JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                               ORDER BY t.start_date DESC, t.academic_term_id DESC')->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The schedule of one term: every group that is Active in the catalogue or has a version in the term,
     * with its Draft and Active versions (Superseded and Archived are in the group history).
     * @return array<string,mixed>
     */
    public function schedule(int $termId): array
    {
        $term = $this->fetchTerm($termId, false);
        $groups = $this->pdo->query('SELECT fee_catalog_group_id, category_code, group_code, group_name, allocation_priority,
                                            excluded_from_enrollment_priority, billing_basis, status
                                     FROM fee_catalog_groups ORDER BY allocation_priority IS NULL, allocation_priority, group_name')->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $this->pdo->prepare("SELECT fee_group_version_id FROM fee_group_versions WHERE academic_term_id = ? AND status IN ('Draft', 'Active')
                                     ORDER BY fee_group_version_id");
        $stmt->execute([$termId]);
        $byGroup = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $v = $this->version((int) $id);
            $byGroup[$v['fee_catalog_group_id']][] = $v;
        }
        $active = $this->pdo->query("SELECT fee_catalog_group_id, COUNT(*) AS n FROM fees WHERE fee_catalog_group_id IS NOT NULL AND identity_status = 'Active'
                                     GROUP BY fee_catalog_group_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $out = [];
        foreach ($groups as $g) {
            $gid = (int) $g['fee_catalog_group_id'];
            if ($g['status'] !== 'Active' && !isset($byGroup[$gid])) continue;
            $out[] = [
                'fee_catalog_group_id' => $gid, 'category_code' => $g['category_code'], 'group_code' => $g['group_code'],
                'group_name' => $g['group_name'], 'allocation_priority' => $g['allocation_priority'] === null ? null : (int) $g['allocation_priority'],
                'excluded_from_enrollment_priority' => (int) $g['excluded_from_enrollment_priority'] === 1,
                'billing_basis' => (string) ($g['billing_basis'] ?? 'FIXED'), 'status' => $g['status'],
                'active_breakdowns' => (int) ($active[$gid] ?? 0), 'versions' => $byGroup[$gid] ?? [],
            ];
        }
        return ['term' => $this->termRow($term), 'groups' => $out];
    }

    /** One version with its lines, scopes, and computed total. @return array<string,mixed> */
    public function version(int $versionId): array
    {
        $v = $this->fetchVersion($versionId, false);
        $draft = $v['status'] === 'Draft';
        $lines = $this->pdo->prepare(
            "SELECT l.fee_breakdown_line_id, l.fee_id, l.amount, l.behavior, l.sort_order, l.inherits_programs, l.inherits_year_levels,
                    l.breakdown_name_snapshot, f.fee_name, f.fee_code, f.identity_status
             FROM fee_breakdown_lines l JOIN fees f ON f.fee_id = l.fee_id
             WHERE l.fee_group_version_id = ? ORDER BY l.sort_order"
        );
        $lines->execute([$versionId]);
        $lineScopes = $this->lineScopes($versionId);
        $rows = array_map(function (array $l) use ($draft, $lineScopes): array {
            $id = (int) $l['fee_breakdown_line_id'];
            return [
                'fee_breakdown_line_id' => $id, 'fee_id' => (int) $l['fee_id'], 'fee_code' => $l['fee_code'],
                // OD-9: a Draft follows the catalogue name; activated versions keep their snapshot.
                'breakdown_name' => $draft ? $l['fee_name'] : ($l['breakdown_name_snapshot'] ?? $l['fee_name']),
                'breakdown_archived' => $l['identity_status'] !== 'Active',
                'amount' => (string) $l['amount'], 'behavior' => $l['behavior'], 'sort_order' => (int) $l['sort_order'],
                'programs' => (int) $l['inherits_programs'] === 1 ? null : ($lineScopes[$id]['PROGRAM'] ?? []),
                'year_levels' => (int) $l['inherits_year_levels'] === 1 ? null : ($lineScopes[$id]['YEAR_LEVEL'] ?? []),
            ];
        }, $lines->fetchAll(PDO::FETCH_ASSOC));
        $total = $this->pdo->prepare('SELECT COALESCE(SUM(amount), 0.00) FROM fee_breakdown_lines WHERE fee_group_version_id = ?');
        $total->execute([$versionId]);
        $groupScopes = $this->versionScopes($versionId);
        $group = $this->pdo->prepare('SELECT group_name FROM fee_catalog_groups WHERE fee_catalog_group_id = ?');
        $group->execute([(int) $v['fee_catalog_group_id']]);
        return [
            'fee_group_version_id' => (int) $v['fee_group_version_id'], 'fee_catalog_group_id' => (int) $v['fee_catalog_group_id'],
            'academic_term_id' => (int) $v['academic_term_id'], 'version_no' => (int) $v['version_no'], 'status' => $v['status'],
            'group_name' => $draft ? (string) $group->fetchColumn() : ($v['group_name_snapshot'] ?? (string) $group->fetchColumn()),
            'all_programs' => $v['applies_to_all_programs'] === null ? null : (int) $v['applies_to_all_programs'] === 1,
            'programs' => $groupScopes['PROGRAM'] ?? [],
            'all_year_levels' => $v['applies_to_all_year_levels'] === null ? null : (int) $v['applies_to_all_year_levels'] === 1,
            'year_levels' => $groupScopes['YEAR_LEVEL'] ?? [],
            'total' => (string) $total->fetchColumn(), 'lines' => $rows,
            'source_kind' => $v['source_kind'], 'source_version_id' => $v['source_version_id'] === null ? null : (int) $v['source_version_id'],
            'activated_at' => $v['activated_at'], 'activated_by' => $v['activated_by'] === null ? null : (int) $v['activated_by'],
            'superseded_at' => $v['superseded_at'], 'archived_at' => $v['archived_at'], 'archive_reason' => $v['archive_reason'],
            'row_version' => (int) $v['row_version'], 'updated_at' => $v['updated_at'],
        ];
    }

    /** Every version of one group, newest first. @return list<array<string,mixed>> */
    public function history(int $groupId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT v.fee_group_version_id, v.version_no, v.status, v.activated_at, v.activated_by, v.superseded_at, v.archived_at, v.archive_reason,
                    y.ay_code, t.semester_type, t.term_name,
                    (SELECT COALESCE(SUM(l.amount), 0.00) FROM fee_breakdown_lines l WHERE l.fee_group_version_id = v.fee_group_version_id) AS total
             FROM fee_group_versions v
             JOIN academic_terms t ON t.academic_term_id = v.academic_term_id
             JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE v.fee_catalog_group_id = ? ORDER BY v.version_no DESC'
        );
        $stmt->execute([$groupId]);
        return array_map(fn(array $r): array => [
            'fee_group_version_id' => (int) $r['fee_group_version_id'], 'version_no' => (int) $r['version_no'], 'status' => $r['status'],
            'term_name' => $r['term_name'], 'ay_code' => $r['ay_code'], 'semester_type' => $r['semester_type'],
            'activated_at' => $r['activated_at'], 'activated_by' => $r['activated_by'] === null ? null : (int) $r['activated_by'],
            'superseded_at' => $r['superseded_at'], 'archived_at' => $r['archived_at'], 'archive_reason' => $r['archive_reason'],
            'total' => (string) $r['total'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Checks shown before activation; changes nothing. @return array{ready:bool,checks:list<array<string,mixed>>,version:array<string,mixed>} */
    public function activationReadiness(int $versionId): array
    {
        $v = $this->fetchVersion($versionId, false);
        $term = $this->fetchTerm((int) $v['academic_term_id'], false);
        $group = $this->fetchGroup((int) $v['fee_catalog_group_id'], false);
        $checks = $this->activationChecks($v, $term, $group);
        return ['ready' => $v['status'] === 'Draft' && $this->allPassed($checks), 'checks' => $checks, 'version' => $this->version($versionId),
            'current_active_version_no' => $this->currentActiveNo((int) $v['fee_catalog_group_id'], (int) $v['academic_term_id'])];
    }

    // ------------------------------------------------------------------ writes

    /**
     * New Draft for a group in a term (OR-15: term Upcoming or Open). The body may already carry the
     * applicability and lines; both can also be set later with updateDraft.
     */
    public function createDraft(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_DRAFT_CREATE', null, $correlationId, $input, $actor, self::PERMISSION_MANAGE,
            function () use ($input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['academic_term_id', 'fee_catalog_group_id', 'all_programs', 'programs', 'all_year_levels', 'year_levels', 'lines', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $termId = $this->positiveId($input['academic_term_id'] ?? null, 'INVALID_TERM_ID');
                $groupId = $this->positiveId($input['fee_catalog_group_id'] ?? null, 'INVALID_GROUP_ID');
                $term = $this->fetchTerm($termId, true);
                $this->assertDraftTerm($term);
                $group = $this->lockGroup($groupId);
                if ($group['status'] !== 'Active') throw new FeeScheduleValidationException('GROUP_IS_ARCHIVED');
                $this->assertNoDraft($groupId, $termId);
                $applies = $this->appliesInput($input);
                $lines = $this->linesInput($input['lines'] ?? [], $groupId, $applies, []);
                $no = $this->nextVersionNo($groupId);
                $this->pdo->prepare('INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot,
                                         applies_to_all_programs, applies_to_all_year_levels, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$groupId, $termId, $no, $group['category_code'], $this->flag($applies['all_programs']), $this->flag($applies['all_year_levels']), $this->actorId($actor)]);
                $id = (int) $this->pdo->lastInsertId();
                $this->writeScopes($id, $applies);
                $this->writeLines($id, $lines);
                $v = $this->version($id);
                return new CatalogMutationOutcome($v, ['entity_id' => $id,
                    'detail' => 'Draft v' . $no . ' of ' . $group['group_name'] . ' created for ' . $term['term_name'] . '. Reason: ' . $this->clip($reason),
                    'after_state' => $this->auditState($v) + ['reason' => $reason]]);
            });
    }

    /** FS-02 rule 3: copy an Active version into a new Draft in the same term (only if no Draft exists). */
    public function duplicateAsDraft(int $versionId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_DRAFT_DUPLICATE', $versionId, $correlationId, $input, $actor, self::PERMISSION_MANAGE,
            function (array $hint) use ($versionId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['reason']);
                $reason = $this->reason($input['reason'] ?? null);
                // Locks first (term, group, version); $hint was read before the transaction (D-1).
                $term = $this->fetchTerm((int) $hint['academic_term_id'], true);
                $this->assertDraftTerm($term);
                $group = $this->lockGroup((int) $hint['fee_catalog_group_id']);
                if ($group['status'] !== 'Active') throw new FeeScheduleValidationException('GROUP_IS_ARCHIVED');
                $src = $this->fetchVersion($versionId, true);
                $this->assertSameParents($hint, $src);
                if ($src['status'] !== 'Active') throw new FeeScheduleValidationException('ONLY_ACTIVE_CAN_BE_DUPLICATED');
                $this->assertNoDraft((int) $src['fee_catalog_group_id'], (int) $src['academic_term_id']);
                $id = $this->copyVersion($src, (int) $src['academic_term_id'], 'DUPLICATE', $this->actorId($actor), false)['id'];
                $v = $this->version($id);
                return new CatalogMutationOutcome($v, ['entity_id' => $id,
                    'detail' => 'Draft v' . $v['version_no'] . ' of ' . $group['group_name'] . ' made from active v' . $src['version_no'] . '. Reason: ' . $this->clip($reason),
                    'after_state' => $this->auditState($v) + ['source_version_no' => (int) $src['version_no'], 'reason' => $reason]]);
            }, fn(): array => $this->fetchVersion($versionId, false));
    }

    /** Edit a Draft: applicability and the whole line list (review fix #4). Stale row_version → 409. */
    public function updateDraft(int $versionId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_DRAFT_UPDATE', $versionId, $correlationId, $input, $actor, self::PERMISSION_MANAGE,
            function (array $hint) use ($versionId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['row_version', 'all_programs', 'programs', 'all_year_levels', 'year_levels', 'lines', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                // Locks first (term, group, version); $hint was read before the transaction (D-1).
                $term = $this->fetchTerm((int) $hint['academic_term_id'], true);
                $group = $this->lockGroup((int) $hint['fee_catalog_group_id']);
                $before = $this->fetchVersion($versionId, true);
                $this->assertSameParents($hint, $before);
                $this->assertRowVersion($before, $input['row_version'] ?? null);
                if ($before['status'] !== 'Draft') throw new FeeScheduleValidationException('VERSION_NOT_EDITABLE', ['status' => $before['status']]);
                if ($group['status'] !== 'Active') throw new FeeScheduleValidationException('GROUP_IS_ARCHIVED');
                $this->assertDraftTerm($term);
                $beforeView = $this->version($versionId);
                $existing = array_map(fn(array $l): int => $l['fee_id'], $beforeView['lines']);
                $applies = $this->appliesInput($input);
                $lines = $this->linesInput($input['lines'] ?? [], (int) $before['fee_catalog_group_id'], $applies, $existing);
                $this->pdo->prepare('UPDATE fee_group_versions SET applies_to_all_programs = ?, applies_to_all_year_levels = ?, updated_by = ?, row_version = row_version + 1
                                     WHERE fee_group_version_id = ?')
                    ->execute([$this->flag($applies['all_programs']), $this->flag($applies['all_year_levels']), $this->actorId($actor), $versionId]);
                // Replace scopes and lines as a whole (children first; every FK is RESTRICT).
                $this->pdo->prepare('DELETE s FROM fee_breakdown_line_scopes s JOIN fee_breakdown_lines l ON l.fee_breakdown_line_id = s.fee_breakdown_line_id
                                     WHERE l.fee_group_version_id = ?')->execute([$versionId]);
                $this->pdo->prepare('DELETE FROM fee_breakdown_lines WHERE fee_group_version_id = ?')->execute([$versionId]);
                $this->pdo->prepare('DELETE FROM fee_group_version_scopes WHERE fee_group_version_id = ?')->execute([$versionId]);
                $this->writeScopes($versionId, $applies);
                $this->writeLines($versionId, $lines);
                $after = $this->version($versionId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Draft v' . $after['version_no'] . ' of ' . $after['group_name'] . ' changed. Reason: ' . $this->clip($reason),
                    'before_state' => $this->auditState($beforeView), 'after_state' => $this->auditState($after) + ['reason' => $reason]]);
            }, fn(): array => $this->fetchVersion($versionId, false));
    }

    /**
     * FS-02: activate a Draft in the Open term. Atomic supersede: lock the group, set the current Active to
     * Superseded first (this frees the one-Active key), then the Draft to Active with name snapshots.
     * Creates and changes no billing (FS-02 rule 6).
     */
    public function activate(int $versionId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_ACTIVATE', $versionId, $correlationId, $input, $actor, self::PERMISSION_ACTIVATE,
            function (array $hint) use ($versionId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['row_version', 'confirm']);
                if (($input['confirm'] ?? null) !== true) throw new FeeScheduleValidationException('CONFIRMATION_REQUIRED');
                // Locks first (term, group, version); $hint was read before the transaction (D-1).
                $term = $this->fetchTerm((int) $hint['academic_term_id'], true);
                $group = $this->lockGroup((int) $hint['fee_catalog_group_id']);
                $v = $this->fetchVersion($versionId, true);
                $this->assertSameParents($hint, $v);
                $this->assertRowVersion($v, $input['row_version'] ?? null);
                if ($v['status'] !== 'Draft') throw new FeeScheduleValidationException('VERSION_NOT_DRAFT', ['status' => $v['status']]);
                $checks = $this->activationChecks($v, $term, $group);
                if (!$this->allPassed($checks)) throw new FeeScheduleValidationException('ACTIVATION_BLOCKED', ['checks' => $checks]);
                $actorId = $this->actorId($actor);
                $cur = $this->pdo->prepare("SELECT fee_group_version_id, version_no FROM fee_group_versions
                                            WHERE fee_catalog_group_id = ? AND academic_term_id = ? AND status = 'Active' FOR UPDATE");
                $cur->execute([(int) $v['fee_catalog_group_id'], (int) $v['academic_term_id']]);
                $old = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($old !== null) {
                    $this->pdo->prepare("UPDATE fee_group_versions SET status = 'Superseded', superseded_at = NOW(), superseded_by_version_id = ?, row_version = row_version + 1
                                         WHERE fee_group_version_id = ? AND status = 'Active'")->execute([$versionId, (int) $old['fee_group_version_id']]);
                }
                // OD-9: freeze the names shown on this version from now on.
                $this->pdo->prepare('UPDATE fee_breakdown_lines l JOIN fees f ON f.fee_id = l.fee_id SET l.breakdown_name_snapshot = f.fee_name
                                     WHERE l.fee_group_version_id = ?')->execute([$versionId]);
                $done = $this->pdo->prepare("UPDATE fee_group_versions SET status = 'Active', activated_at = NOW(), activated_by = ?, group_name_snapshot = ?,
                                                    row_version = row_version + 1 WHERE fee_group_version_id = ? AND status = 'Draft'");
                $done->execute([$actorId, $group['group_name'], $versionId]);
                if ($done->rowCount() !== 1) throw new FeeScheduleConflictException('SCHEDULE_CONCURRENCY_CONFLICT');
                $after = $this->version($versionId);
                return new CatalogMutationOutcome($after, [
                    'detail' => $group['group_name'] . ' v' . $after['version_no'] . ' activated for ' . $term['term_name']
                        . ($old ? '; v' . $old['version_no'] . ' superseded.' : '.') . ' No billing was created.',
                    'before_state' => ['status' => 'Draft', 'superseded_version_no' => $old ? (int) $old['version_no'] : null],
                    'after_state' => $this->auditState($after) + ['checks' => $checks]]);
            }, fn(): array => $this->fetchVersion($versionId, false));
    }

    /** Archive a Draft (permanent). Active versions are replaced through supersede, not archived. */
    public function archiveDraft(int $versionId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_DRAFT_ARCHIVE', $versionId, $correlationId, $input, $actor, self::PERMISSION_MANAGE,
            function (array $hint) use ($versionId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['row_version', 'reason', 'confirm']);
                $reason = $this->reason($input['reason'] ?? null);
                if (($input['confirm'] ?? null) !== true) throw new FeeScheduleValidationException('CONFIRMATION_REQUIRED');
                // Locks first (term, group, version); $hint was read before the transaction (D-1).
                $this->fetchTerm((int) $hint['academic_term_id'], true);
                $this->lockGroup((int) $hint['fee_catalog_group_id']);
                $v = $this->fetchVersion($versionId, true);
                $this->assertSameParents($hint, $v);
                $this->assertRowVersion($v, $input['row_version'] ?? null);
                if ($v['status'] !== 'Draft') throw new FeeScheduleValidationException('VERSION_NOT_DRAFT', ['status' => $v['status']]);
                $this->pdo->prepare("UPDATE fee_group_versions SET status = 'Archived', archived_at = NOW(), archived_by = ?, archive_reason = ?, row_version = row_version + 1
                                     WHERE fee_group_version_id = ? AND status = 'Draft'")->execute([$this->actorId($actor), $reason, $versionId]);
                $after = $this->version($versionId);
                return new CatalogMutationOutcome($after, ['detail' => 'Draft v' . $after['version_no'] . ' of ' . $after['group_name'] . ' archived. Reason: ' . $this->clip($reason),
                    'before_state' => ['status' => 'Draft'], 'after_state' => ['status' => 'Archived', 'reason' => $reason]]);
            }, fn(): array => $this->fetchVersion($versionId, false));
    }

    /**
     * OR-12 + OR-15 (TermDraftArchiver): runs inside the term service's transaction; never commits.
     *
     * D-1: the Drafts are found with a LOCKING read (no snapshot is opened before the group locks). Locking the
     * Draft rows before their groups is safe here: the term service already holds this term FOR UPDATE, and every
     * schedule writer must take the term lock first, so no other request can be waiting on these Drafts.
     */
    public function archiveDraftsOfTerm(int $academicTermId, int $actorUserId, string $reason): int
    {
        $stmt = $this->pdo->prepare("SELECT fee_group_version_id, fee_catalog_group_id FROM fee_group_versions
                                     WHERE academic_term_id = ? AND status = 'Draft' ORDER BY fee_catalog_group_id, fee_group_version_id FOR UPDATE");
        $stmt->execute([$academicTermId]);
        $groups = array_values(array_unique(array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'fee_catalog_group_id'))));
        foreach ($groups as $g) $this->lockGroup($g);
        $upd = $this->pdo->prepare("UPDATE fee_group_versions SET status = 'Archived', archived_at = NOW(), archived_by = ?, archive_reason = ?, row_version = row_version + 1
                                    WHERE academic_term_id = ? AND status = 'Draft'");
        $upd->execute([$actorUserId, mb_substr($reason, 0, 500), $academicTermId]);
        return $upd->rowCount();
    }

    // ------------------------------------------------------------------ copy schedule (FS-T9)

    /** What Copy Schedule would do; changes nothing. @return array<string,mixed> */
    public function copyPreview(int $sourceTermId, int $targetTermId): array
    {
        $source = $this->fetchTerm($sourceTermId, false);
        $target = $this->fetchTerm($targetTermId, false);
        return ['source' => $this->termRow($source), 'target' => $this->termRow($target)] + $this->copyPlan($source, $target);
    }

    /**
     * FS-02 Copy Schedule: the Active versions of a Closed or Archived source term are copied as Drafts into an
     * Upcoming or Open target term. Groups that already have an active or draft version in the target are skipped
     * (so a re-run creates nothing); archived breakdowns and archived groups are skipped with a warning. Nothing is
     * activated; the source is never changed.
     */
    public function copySchedule(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_SCHEDULE_COPY', null, $correlationId, $input, $actor, self::PERMISSION_MANAGE,
            function (?array $hintGroups) use ($input, $actor): CatalogMutationOutcome {
                $this->rejectUnknown($input, ['source_term_id', 'target_term_id', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $sourceId = $this->positiveId($input['source_term_id'] ?? null, 'INVALID_TERM_ID');
                $targetId = $this->positiveId($input['target_term_id'] ?? null, 'INVALID_TERM_ID');
                if ($sourceId === $targetId) throw new FeeScheduleValidationException('COPY_SAME_TERM');
                // D-1: every lock before any plain read. Both term rows (shared, id order), then every group that has
                // an Active version in the source (id order). The group list was read before the transaction; the
                // plan below is re-read under the locks and must not need a group that was not locked.
                $first = $this->fetchTerm(min($sourceId, $targetId), true);
                $second = $this->fetchTerm(max($sourceId, $targetId), true);
                [$source, $target] = $sourceId < $targetId ? [$first, $second] : [$second, $first];
                $locked = $hintGroups ?? [];
                foreach ($locked as $gid) $this->lockGroup($gid);
                $plan = $this->copyPlan($source, $target);
                $made = [];
                foreach ($plan['will_copy'] as $item) {
                    if (!in_array((int) $item['fee_catalog_group_id'], $locked, true)) throw new FeeScheduleConflictException('SCHEDULE_CONCURRENCY_CONFLICT');
                    $src = $this->fetchVersion($item['source_version_id'], false);
                    $this->assertNoDraft($item['fee_catalog_group_id'], (int) $target['academic_term_id']);
                    $made[] = $this->copyVersion($src, (int) $target['academic_term_id'], 'COPY_SCHEDULE', $this->actorId($actor), true)['id'];
                }
                $result = ['source' => $this->termRow($source), 'target' => $this->termRow($target), 'created_version_ids' => $made,
                    'will_copy' => $plan['will_copy'], 'skipped_groups' => $plan['skipped_groups'], 'skipped_breakdowns' => $plan['skipped_breakdowns']];
                return new CatalogMutationOutcome($result, ['entity_id' => (int) $target['academic_term_id'],
                    'detail' => 'Copied ' . count($made) . ' schedule(s) as drafts from ' . $source['term_name'] . ' into ' . $target['term_name']
                        . '; skipped ' . count($plan['skipped_groups']) . ' group(s) and ' . count($plan['skipped_breakdowns']) . ' archived breakdown(s). Reason: ' . $this->clip($reason),
                    'after_state' => $result + ['reason' => $reason]]);
            }, function () use ($input): ?array {
                // Before the transaction (D-1): the groups that have an Active version in the source term, ascending.
                $sourceId = $input['source_term_id'] ?? null;
                if (!is_int($sourceId) && !(is_string($sourceId) && ctype_digit($sourceId))) return null;   // the mutation reports the input error
                $stmt = $this->pdo->prepare("SELECT DISTINCT fee_catalog_group_id FROM fee_group_versions
                                             WHERE academic_term_id = ? AND status = 'Active' ORDER BY fee_catalog_group_id");
                $stmt->execute([(int) $sourceId]);
                return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            });
    }

    /**
     * D-1: the version's term and group never change after creation, so the pre-transaction hint and the locked
     * row must agree. If they ever do not, nothing is saved and the caller gets the normal conflict (409).
     */
    private function assertSameParents(array $hint, array $locked): void
    {
        if ((int) $hint['academic_term_id'] !== (int) $locked['academic_term_id']
            || (int) $hint['fee_catalog_group_id'] !== (int) $locked['fee_catalog_group_id']) {
            throw new FeeScheduleConflictException('SCHEDULE_CONCURRENCY_CONFLICT');
        }
    }

    /** @return array{will_copy:list<array<string,mixed>>,skipped_groups:list<array<string,mixed>>,skipped_breakdowns:list<array<string,mixed>>} */
    private function copyPlan(array $source, array $target): array
    {
        if (!in_array($source['status'], ['CLOSED', 'ARCHIVED'], true)) throw new FeeScheduleValidationException('COPY_SOURCE_MUST_BE_CLOSED_OR_ARCHIVED', ['status' => $source['status']]);
        if (!in_array($target['status'], ['UPCOMING', 'OPEN'], true)) throw new FeeScheduleValidationException('COPY_TARGET_MUST_BE_UPCOMING_OR_OPEN', ['status' => $target['status']]);
        $stmt = $this->pdo->prepare("SELECT v.fee_group_version_id, v.fee_catalog_group_id, g.group_name, g.status AS group_status,
                                            (SELECT COUNT(*) FROM fee_group_versions x WHERE x.fee_catalog_group_id = v.fee_catalog_group_id AND x.academic_term_id = ? AND x.status IN ('Draft', 'Active')) AS in_target
                                     FROM fee_group_versions v JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
                                     WHERE v.academic_term_id = ? AND v.status = 'Active' ORDER BY g.allocation_priority IS NULL, g.allocation_priority, g.group_name");
        $stmt->execute([(int) $target['academic_term_id'], (int) $source['academic_term_id']]);
        $will = $skipG = $skipB = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $gid = (int) $r['fee_catalog_group_id'];
            if ((int) $r['in_target'] > 0) { $skipG[] = ['fee_catalog_group_id' => $gid, 'group_name' => $r['group_name'], 'why' => 'HAS_VERSION_IN_TARGET']; continue; }
            if ($r['group_status'] !== 'Active') { $skipG[] = ['fee_catalog_group_id' => $gid, 'group_name' => $r['group_name'], 'why' => 'GROUP_ARCHIVED']; continue; }
            $v = $this->version((int) $r['fee_group_version_id']);
            $kept = [];
            foreach ($v['lines'] as $l) {
                if ($l['breakdown_archived']) $skipB[] = ['fee_id' => $l['fee_id'], 'breakdown_name' => $l['breakdown_name'], 'group_name' => $r['group_name']];
                else $kept[] = $l;
            }
            $total = '0.00';
            if ($kept !== []) {
                $sum = $this->pdo->prepare('SELECT COALESCE(SUM(l.amount), 0.00) FROM fee_breakdown_lines l JOIN fees f ON f.fee_id = l.fee_id
                                            WHERE l.fee_group_version_id = ? AND f.identity_status = \'Active\'');
                $sum->execute([(int) $r['fee_group_version_id']]);
                $total = (string) $sum->fetchColumn();
            }
            $will[] = ['fee_catalog_group_id' => $gid, 'group_name' => $r['group_name'], 'source_version_id' => (int) $r['fee_group_version_id'],
                'source_version_no' => $v['version_no'], 'lines' => count($kept), 'total' => $total];
        }
        return ['will_copy' => $will, 'skipped_groups' => $skipG, 'skipped_breakdowns' => $skipB];
    }

    // ------------------------------------------------------------------ internals

    /** Copy lines, scopes, and applicability of $src into a new Draft. @return array{id:int} */
    private function copyVersion(array $src, int $termId, string $kind, int $actorId, bool $skipArchived): array
    {
        $gid = (int) $src['fee_catalog_group_id'];
        $group = $this->pdo->prepare('SELECT category_code FROM fee_catalog_groups WHERE fee_catalog_group_id = ?');
        $group->execute([$gid]);
        $no = $this->nextVersionNo($gid);
        $this->pdo->prepare('INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot, applies_to_all_programs,
                                 applies_to_all_year_levels, source_kind, source_version_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$gid, $termId, $no, (string) $group->fetchColumn(), $src['applies_to_all_programs'], $src['applies_to_all_year_levels'], $kind,
                (int) $src['fee_group_version_id'], $actorId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO fee_group_version_scopes (fee_group_version_id, dimension, scope_value)
                             SELECT ?, dimension, scope_value FROM fee_group_version_scopes WHERE fee_group_version_id = ?')->execute([$id, (int) $src['fee_group_version_id']]);
        $lines = $this->pdo->prepare('SELECT l.* FROM fee_breakdown_lines l JOIN fees f ON f.fee_id = l.fee_id WHERE l.fee_group_version_id = ?'
            . ($skipArchived ? " AND f.identity_status = 'Active'" : '') . ' ORDER BY l.sort_order');
        $lines->execute([(int) $src['fee_group_version_id']]);
        $ins = $this->pdo->prepare('INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, behavior, sort_order, inherits_programs, inherits_year_levels)
                                    VALUES (?, ?, ?, ?, ?, ?, ?)');
        $scopeCopy = $this->pdo->prepare('INSERT INTO fee_breakdown_line_scopes (fee_breakdown_line_id, dimension, scope_value)
                                          SELECT ?, dimension, scope_value FROM fee_breakdown_line_scopes WHERE fee_breakdown_line_id = ?');
        $order = 0;
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $ins->execute([$id, (int) $l['fee_id'], (string) $l['amount'], $l['behavior'], ++$order, (int) $l['inherits_programs'], (int) $l['inherits_year_levels']]);
            $scopeCopy->execute([(int) $this->pdo->lastInsertId(), (int) $l['fee_breakdown_line_id']]);
        }
        return ['id' => $id];
    }

    /** @return list<array{check:string,passed:bool,details:array<string,mixed>}> */
    private function activationChecks(array $v, array $term, array $group): array
    {
        $vid = (int) $v['fee_group_version_id'];
        $view = $this->version($vid);
        $checks = [];
        $checks[] = ['check' => 'TERM_IS_OPEN', 'passed' => $term['status'] === 'OPEN', 'details' => ['term_status' => $term['status']]];
        $checks[] = ['check' => 'GROUP_IS_ACTIVE', 'passed' => $group['status'] === 'Active', 'details' => ['group_status' => $group['status']]];
        $checks[] = ['check' => 'HAS_LINES', 'passed' => $view['lines'] !== [], 'details' => ['lines' => count($view['lines'])]];
        $chosen = $view['all_programs'] !== null && $view['all_year_levels'] !== null
            && ($view['all_programs'] || $view['programs'] !== []) && ($view['all_year_levels'] || $view['year_levels'] !== []);
        $checks[] = ['check' => 'APPLICABILITY_CHOSEN', 'passed' => $chosen, 'details' => []];
        $archived = array_values(array_map(fn(array $l): string => $l['breakdown_name'], array_filter($view['lines'], fn(array $l): bool => $l['breakdown_archived'])));
        $checks[] = ['check' => 'NO_ARCHIVED_BREAKDOWN', 'passed' => $archived === [], 'details' => ['breakdowns' => $archived]];
        // Scope values must still be valid (a program code may have been archived since the Draft was saved).
        $bad = [];
        foreach ($view['programs'] as $p) if (!$this->scopes->isCanonicalProgram($p)) $bad[] = $p;
        foreach ($view['lines'] as $l) foreach ($l['programs'] ?? [] as $p) if (!$this->scopes->isCanonicalProgram($p)) $bad[] = $p;
        $checks[] = ['check' => 'SCOPE_VALUES_VALID', 'passed' => $bad === [], 'details' => ['invalid_programs' => array_values(array_unique($bad))]];
        return $checks;
    }

    private function allPassed(array $checks): bool
    {
        foreach ($checks as $c) if (!$c['passed']) return false;
        return true;
    }

    /** @return array{all_programs:?bool,programs:list<string>,all_year_levels:?bool,year_levels:list<string>} */
    private function appliesInput(array $input): array
    {
        $out = [];
        foreach ([['all_programs', 'programs', 'PROGRAM'], ['all_year_levels', 'year_levels', 'YEAR_LEVEL']] as [$flagKey, $listKey, $dim]) {
            $flag = $input[$flagKey] ?? null;
            if ($flag !== null && !is_bool($flag)) throw new FeeScheduleValidationException('INVALID_APPLICABILITY');
            $list = $input[$listKey] ?? [];
            if (!is_array($list) || !array_is_list($list)) throw new FeeScheduleValidationException('INVALID_APPLICABILITY');
            $list = $this->scopeList($list, $dim);
            // "All" means no list; a list means "only these"; nothing chosen stays NULL (FS-07: blank is never All).
            if ($flag === null && $list !== []) throw new FeeScheduleValidationException('INVALID_APPLICABILITY');
            if ($flag === true && $list !== []) throw new FeeScheduleValidationException('INVALID_APPLICABILITY');
            if ($flag === false && $list === []) throw new FeeScheduleValidationException($dim === 'PROGRAM' ? 'CHOOSE_PROGRAMS' : 'CHOOSE_YEAR_LEVELS');
            $out[$flagKey] = $flag;
            $out[$listKey] = $list;
        }
        return $out;
    }

    /** @return list<string> */
    private function scopeList(array $values, string $dim): array
    {
        $out = [];
        foreach ($values as $v) {
            if (!is_string($v)) throw new FeeScheduleValidationException('INVALID_SCOPE_VALUE');
            $ok = $dim === 'PROGRAM' ? $this->scopes->isCanonicalProgram($v) : $this->scopes->isCanonicalYearLevel($v);
            if (!$ok) throw new FeeScheduleValidationException($dim === 'PROGRAM' ? 'UNKNOWN_PROGRAM_CODE' : 'INVALID_YEAR_LEVEL', ['value' => $v]);
            if (in_array($v, $out, true)) throw new FeeScheduleValidationException('DUPLICATE_SCOPE_VALUE', ['value' => $v]);
            $out[] = $v;
        }
        return $out;
    }

    /** @param list<int> $existing fee ids already on the Draft @return list<array<string,mixed>> */
    private function linesInput(mixed $lines, int $groupId, array $applies, array $existing): array
    {
        if (!is_array($lines) || ($lines !== [] && !array_is_list($lines))) throw new FeeScheduleValidationException('INVALID_LINES');
        $stmt = $this->pdo->prepare('SELECT fee_id, identity_status FROM fees WHERE fee_catalog_group_id = ?');
        $stmt->execute([$groupId]);
        $catalogue = array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $out = [];
        $seen = [];
        foreach ($lines as $i => $l) {
            if (!is_array($l)) throw new FeeScheduleValidationException('INVALID_LINES');
            $unknown = array_diff(array_keys($l), ['fee_id', 'amount', 'behavior', 'programs', 'year_levels']);
            if ($unknown !== []) throw new FeeScheduleValidationException('UNKNOWN_FIELDS', ['fields' => array_values($unknown)]);
            $feeId = $this->positiveId($l['fee_id'] ?? null, 'INVALID_BREAKDOWN');
            if (!isset($catalogue[$feeId])) throw new FeeScheduleValidationException('BREAKDOWN_NOT_IN_GROUP', ['line' => $i + 1]);
            // FS-01: archived breakdowns are not offered to Drafts; one already on this Draft may stay (activation blocks it).
            if ($catalogue[$feeId] !== 'Active' && !in_array($feeId, $existing, true)) throw new FeeScheduleValidationException('BREAKDOWN_IS_ARCHIVED', ['line' => $i + 1]);
            if (isset($seen[$feeId])) throw new FeeScheduleValidationException('DUPLICATE_BREAKDOWN', ['line' => $i + 1]);
            $seen[$feeId] = true;
            $amount = $this->amount($l['amount'] ?? null, $i + 1);
            $behavior = $l['behavior'] ?? null;
            if (!in_array($behavior, ['Standard', 'One-Time'], true)) throw new FeeScheduleValidationException('INVALID_BEHAVIOR', ['line' => $i + 1]);
            $narrow = [];
            foreach ([['programs', 'PROGRAM', 'all_programs'], ['year_levels', 'YEAR_LEVEL', 'all_year_levels']] as [$key, $dim, $groupFlag]) {
                $val = $l[$key] ?? null;
                if ($val === null) { $narrow[$key] = null; continue; }   // inherits the group's choice
                if (!is_array($val) || !array_is_list($val) || $val === []) throw new FeeScheduleValidationException('INVALID_LINE_SCOPE', ['line' => $i + 1]);
                $vals = $this->scopeList($val, $dim);
                // J2: a line may narrow, never widen. If the group lists values, the line's values must be among them.
                if ($applies[$groupFlag] === false) {
                    $outside = array_values(array_diff($vals, $applies[$key]));
                    if ($outside !== []) throw new FeeScheduleValidationException('LINE_WIDENS_GROUP_SCOPE', ['line' => $i + 1, 'values' => $outside]);
                }
                $narrow[$key] = $vals;
            }
            $out[] = ['fee_id' => $feeId, 'amount' => $amount, 'behavior' => $behavior] + $narrow;
        }
        return $out;
    }

    /** Review fix #3: text only, pattern-checked, > 0, at most 2 decimals. Never converted to float. */
    private function amount(mixed $value, int $line): string
    {
        if (!is_string($value)) throw new FeeScheduleValidationException('AMOUNT_MUST_BE_TEXT', ['line' => $line]);
        $v = trim($value);
        if (!preg_match(self::AMOUNT_PATTERN, $v)) throw new FeeScheduleValidationException('INVALID_AMOUNT', ['line' => $line]);
        if (preg_match('/^0(\.0{1,2})?$/', $v)) throw new FeeScheduleValidationException('AMOUNT_MUST_BE_MORE_THAN_ZERO', ['line' => $line]);
        return $v;
    }

    private function writeScopes(int $versionId, array $applies): void
    {
        $ins = $this->pdo->prepare('INSERT INTO fee_group_version_scopes (fee_group_version_id, dimension, scope_value) VALUES (?, ?, ?)');
        foreach ($applies['programs'] as $p) $ins->execute([$versionId, 'PROGRAM', $p]);
        foreach ($applies['year_levels'] as $y) $ins->execute([$versionId, 'YEAR_LEVEL', $y]);
    }

    private function writeLines(int $versionId, array $lines): void
    {
        $ins = $this->pdo->prepare('INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, behavior, sort_order, inherits_programs, inherits_year_levels)
                                    VALUES (?, ?, ?, ?, ?, ?, ?)');
        $scope = $this->pdo->prepare('INSERT INTO fee_breakdown_line_scopes (fee_breakdown_line_id, dimension, scope_value) VALUES (?, ?, ?)');
        foreach ($lines as $i => $l) {
            // The amount goes to MariaDB as text; DECIMAL(10,2) stores it exactly.
            $ins->execute([$versionId, $l['fee_id'], $l['amount'], $l['behavior'], $i + 1, $l['programs'] === null ? 1 : 0, $l['year_levels'] === null ? 1 : 0]);
            $lineId = (int) $this->pdo->lastInsertId();
            foreach ($l['programs'] ?? [] as $p) $scope->execute([$lineId, 'PROGRAM', $p]);
            foreach ($l['year_levels'] ?? [] as $y) $scope->execute([$lineId, 'YEAR_LEVEL', $y]);
        }
    }

    /** @return array<string,list<string>> */
    private function versionScopes(int $versionId): array
    {
        $stmt = $this->pdo->prepare('SELECT dimension, scope_value FROM fee_group_version_scopes WHERE fee_group_version_id = ? ORDER BY dimension, scope_value');
        $stmt->execute([$versionId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['dimension']][] = $r['scope_value'];
        return $out;
    }

    /** @return array<int,array<string,list<string>>> */
    private function lineScopes(int $versionId): array
    {
        $stmt = $this->pdo->prepare('SELECT s.fee_breakdown_line_id, s.dimension, s.scope_value FROM fee_breakdown_line_scopes s
                                     JOIN fee_breakdown_lines l ON l.fee_breakdown_line_id = s.fee_breakdown_line_id
                                     WHERE l.fee_group_version_id = ? ORDER BY s.scope_value');
        $stmt->execute([$versionId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['fee_breakdown_line_id']][$r['dimension']][] = $r['scope_value'];
        return $out;
    }

    private function assertDraftTerm(array $term): void
    {
        // OR-15: Drafts only for an Upcoming or Open term. Closed and Archived terms are view-only (J5.1).
        if (!in_array($term['status'], ['UPCOMING', 'OPEN'], true)) {
            throw new FeeScheduleValidationException('TERM_NOT_UPCOMING_OR_OPEN', ['term_status' => $term['status']]);
        }
    }

    private function assertNoDraft(int $groupId, int $termId): void
    {
        $stmt = $this->pdo->prepare("SELECT version_no FROM fee_group_versions WHERE fee_catalog_group_id = ? AND academic_term_id = ? AND status = 'Draft'");
        $stmt->execute([$groupId, $termId]);
        $no = $stmt->fetchColumn();
        if ($no !== false) throw new FeeScheduleValidationException('DRAFT_ALREADY_EXISTS', ['version_no' => (int) $no]);
    }

    private function assertRowVersion(array $row, mixed $expected): void
    {
        if (filter_var($expected, FILTER_VALIDATE_INT) === false || (int) $expected !== (int) $row['row_version']) {
            throw new FeeScheduleConflictException('STALE_ROW_VERSION');
        }
    }

    private function nextVersionNo(int $groupId): int
    {
        // Under the group row lock, so two writers cannot pick the same number.
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM fee_group_versions WHERE fee_catalog_group_id = ?');
        $stmt->execute([$groupId]);
        return (int) $stmt->fetchColumn();
    }

    private function currentActiveNo(int $groupId, int $termId): ?int
    {
        $stmt = $this->pdo->prepare("SELECT version_no FROM fee_group_versions WHERE fee_catalog_group_id = ? AND academic_term_id = ? AND status = 'Active'");
        $stmt->execute([$groupId, $termId]);
        $no = $stmt->fetchColumn();
        return $no === false ? null : (int) $no;
    }

    /** Term row: shared lock when $lock, so the status cannot change until this transaction ends. */
    private function fetchTerm(int $termId, bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT t.academic_term_id, t.term_name, t.status, t.semester_type, y.ay_code FROM academic_terms t
                                     JOIN academic_years y ON y.academic_year_id = t.academic_year_id WHERE t.academic_term_id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$termId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FeeScheduleNotFoundException('TERM_NOT_FOUND');
        return $row;
    }

    private function termRow(array $t): array
    {
        return ['academic_term_id' => (int) $t['academic_term_id'], 'term_name' => $t['term_name'], 'status' => $t['status'],
            'semester_type' => $t['semester_type'], 'ay_code' => $t['ay_code']];
    }

    private function lockGroup(int $groupId): array
    {
        return $this->fetchGroup($groupId, true);
    }

    private function fetchGroup(int $groupId, bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM fee_catalog_groups WHERE fee_catalog_group_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$groupId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FeeScheduleNotFoundException('GROUP_NOT_FOUND');
        return $row;
    }

    private function fetchVersion(int $versionId, bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM fee_group_versions WHERE fee_group_version_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$versionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FeeScheduleNotFoundException('VERSION_NOT_FOUND');
        return $row;
    }

    /** @return array<string,mixed> */
    private function auditState(array $v): array
    {
        return ['version_no' => $v['version_no'], 'status' => $v['status'], 'all_programs' => $v['all_programs'], 'programs' => $v['programs'],
            'all_year_levels' => $v['all_year_levels'], 'year_levels' => $v['year_levels'], 'total' => $v['total'],
            'lines' => array_map(fn(array $l): array => ['fee_id' => $l['fee_id'], 'amount' => $l['amount'], 'behavior' => $l['behavior'],
                'programs' => $l['programs'], 'year_levels' => $l['year_levels']], $v['lines'])];
    }

    /**
     * D-1 (MariaDB 11.8, innodb_snapshot_isolation = ON, REPEATABLE READ): inside a write transaction the first
     * reads must be LOCKING reads. A plain read opens the transaction's snapshot; if another request then
     * commits a change to a row we lock afterwards, 11.8 refuses the lock with error 1020 instead of silently
     * locking the newer row (as 10.4 did).
     *
     * $beforeTransaction runs after the permission check and BEFORE the envelope opens the transaction, in
     * autocommit, so it never opens a snapshot inside the write. It is only a hint: the mutation then takes the
     * locks in the documented order (term, group, version) and re-checks everything under those locks.
     *
     * @param callable(mixed):CatalogMutationOutcome $mutation receives the value returned by $beforeTransaction (or null)
     * @param (callable():mixed)|null $beforeTransaction
     */
    private function write(string $action, ?int $entityId, string $correlationId, array $input, array $actor, string $permission, callable $mutation,
                           ?callable $beforeTransaction = null): array
    {
        $perms = $actor['permissions'] ?? [];
        if (!is_array($perms) || !in_array($permission, $perms, true)) {
            $this->recordDenied($action . '_DENIED', $entityId, $input, $actor, strtoupper(str_replace('.', '_', $permission)) . '_REQUIRED');
            throw new FeeScheduleAuthorizationException(strtoupper(str_replace('.', '_', $permission)) . '_REQUIRED');
        }
        $this->actorId($actor);
        try {
            $hint = $beforeTransaction !== null ? $beforeTransaction() : null;
            return $this->mutation->execute($correlationId, ['action' => $action, 'entity_id' => $entityId, 'input' => $input],
                $this->auditBase($action, $entityId, $actor), fn(): CatalogMutationOutcome => $mutation($hint));
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            // 1020 = "Record has changed since last read" (snapshot isolation, MariaDB 11.6+): another request changed
            // a row this one had already read. Same meaning as a lock wait timeout or deadlock: nothing was saved,
            // reload and try again. Never a 500.
            if (in_array($code, [1020, 1205, 1213], true)) throw new FeeScheduleConflictException('SCHEDULE_CONCURRENCY_CONFLICT', 0, $e);
            if ($code === 1062 && str_contains($e->getMessage(), 'uq_fgv_one_draft_per_term')) throw new FeeScheduleValidationException('DRAFT_ALREADY_EXISTS', [], $e);
            if ($code === 1062 && str_contains($e->getMessage(), 'uq_fgv_one_active_per_term')) throw new FeeScheduleConflictException('SCHEDULE_CONCURRENCY_CONFLICT', 0, $e);
            if ($code === 4025) throw new FeeScheduleValidationException('SCHEDULE_CONSTRAINT_FAILED', [], $e);
            throw $e;
        }
    }

    private function recordDenied(string $action, ?int $entityId, array $input, array $actor, string $code): void
    {
        $cid = CatalogCorrelationId::generate();
        try {
            $event = $this->auditBase($action, $entityId, $actor);
            $event['detail'] = 'Rejected: ' . $code . '.';
            $event['after_state'] = ['code' => $code];
            $this->pdo->beginTransaction();
            $this->outbox->insertPending($cid, CatalogCanonicalJson::fingerprint(['rejected' => $action, 'input' => $input]), $event, ['outcome' => 'rejected', 'code' => $code]);
            $this->pdo->commit();
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log('Fee schedule denial audit could not be written: ' . $t->getMessage());
            return;
        }
        $this->outbox->deliver($cid);
    }

    private function auditBase(string $action, ?int $entityId, array $actor): array
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = static fn(mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        return ['action' => $action, 'module_key' => 'payment', 'entity_type' => 'fee_group_version', 'entity_id' => $entityId, 'detail' => $action,
            'actor_user_id' => $id === false ? null : (int) $id, 'actor_user_name' => $limit($actor['user_name'] ?? null, 150),
            'actor_role_key' => $limit($actor['role_key'] ?? null, 40), 'actor_ip_address' => $limit($actor['ip_address'] ?? null, 45),
            'actor_user_agent' => $limit($actor['user_agent'] ?? null, 255)];
    }

    private function actorId(array $actor): int
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new FeeScheduleAuthorizationException('VALID_ACTOR_REQUIRED');
        return (int) $id;
    }

    private function rejectUnknown(array $input, array $allowed): void
    {
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) throw new FeeScheduleValidationException('UNKNOWN_FIELDS', ['fields' => $unknown]);
    }

    private function reason(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 500) throw new FeeScheduleValidationException('REASON_REQUIRED');
        return $text;
    }

    private function positiveId(mixed $value, string $code): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value)) throw new FeeScheduleValidationException($code);
        return (int) $id;
    }

    private function flag(?bool $value): ?int
    {
        return $value === null ? null : ($value ? 1 : 0);
    }

    private function clip(string $text, int $max = 300): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 3) . '...' : $text;
    }
}
