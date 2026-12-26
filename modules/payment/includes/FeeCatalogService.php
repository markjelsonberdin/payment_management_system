<?php

declare(strict_types=1);

require_once __DIR__ . '/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/FeeApplicabilityScopeProvider.php';

/**
 * Fee Catalogue module of the Fee Catalogue & Policy service (FS-06, FS-T7).
 *
 * Owns fee_catalog_groups, the catalogue columns of `fees` (Fee Breakdown master), and
 * fee_program_codes (migration B, FS-T6). Rules:
 * - J1: two fixed categories, no category CRUD. A group's category is chosen at creation and never changes.
 * - FS-01: Accounting Admin creates, renames, archives, and restores groups and breakdowns, each with a
 *   mandatory reason, fully audited. Rename and archive affect future Drafts only; restore makes an item
 *   available to future Drafts only; restore is blocked by a non-archived item with the same name
 *   (enforced by the database's unique keys, so a race cannot slip through). A breakdown never moves to
 *   another group.
 * - FS-05: group allocation priority and breakdown order are configured here. The order is replaced as a
 *   whole (review fix #4 pattern), so no two breakdowns are ever half-way swapped.
 * - FS-09 rule 10: `excluded_from_enrollment_priority` must be given explicitly when a group is created.
 * - OD-2, OD-11: the admin program code list, maintained through fee.manage. Codes must already be
 *   UPPER(TRIM(code)) with no spaces; they are rejected, never silently normalised.
 * - FS-08: every write needs fee.manage (Accounting Admin only), checked here, not only in the API.
 *
 * Every write runs in the shared idempotency/outbox envelope: one correlation id per user action,
 * the audit row is inserted in the same transaction, and a replay returns the first result.
 * Lock order (FS-T1 6.2): group row, then breakdown rows. Catalogue writes never take the calendar lock.
 * Names never change history: versions and billing keep snapshots (OD-9).
 */

final class FeeCatalogValidationException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(string $code, public readonly array $details = [], ?Throwable $previous = null)
    {
        parent::__construct($code, 0, $previous);
    }
}

final class FeeCatalogAuthorizationException extends RuntimeException
{
}

final class FeeCatalogNotFoundException extends RuntimeException
{
}

final class FeeCatalogService
{
    public const PERMISSION_MANAGE = 'fee.manage';
    public const CATEGORIES = ['ACADEMIC' => 'Academic', 'NON_ACADEMIC' => 'Non-Academic'];
    public const BILLING_BASES = ['FIXED', 'PER_UNIT'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SchoolSalesCatalogMutationInfrastructure $mutation,
        private readonly PaymentAuditOutboxService $outbox
    ) {
    }

    // ------------------------------------------------------------------ reads

    /** @return list<array{category_code:string,label:string}> */
    public function categories(): array
    {
        $out = [];
        foreach (self::CATEGORIES as $code => $label) $out[] = ['category_code' => $code, 'label' => $label];
        return $out;
    }

    /** Groups with their breakdowns (archived ones included, marked). @return list<array<string,mixed>> */
    public function catalogue(): array
    {
        $groups = $this->pdo->query(
            'SELECT fee_catalog_group_id, category_code, group_code, group_name, description, allocation_priority,
                    excluded_from_enrollment_priority, billing_basis, status, archived_at, archived_by, archive_reason, created_at, updated_at
             FROM fee_catalog_groups
             ORDER BY category_code, allocation_priority IS NULL, allocation_priority, group_name'
        )->fetchAll(PDO::FETCH_ASSOC);
        $breakdowns = $this->pdo->query(
            'SELECT fee_id, fee_code, fee_name, description, fee_catalog_group_id, catalog_sort_order, identity_status, updated_at
             FROM fees WHERE fee_catalog_group_id IS NOT NULL
             ORDER BY catalog_sort_order IS NULL, catalog_sort_order, fee_name'
        )->fetchAll(PDO::FETCH_ASSOC);
        $byGroup = [];
        foreach ($breakdowns as $b) $byGroup[(int) $b['fee_catalog_group_id']][] = $this->breakdownRow($b);
        return array_map(fn(array $g): array => $this->groupRow($g) + ['breakdowns' => $byGroup[(int) $g['fee_catalog_group_id']] ?? []], $groups);
    }

    /** @return array<string,mixed> */
    public function group(int $groupId): array
    {
        return $this->groupRow($this->fetchGroup($groupId, false));
    }

    /** @return array<string,mixed> */
    public function breakdown(int $feeId): array
    {
        return $this->breakdownRow($this->fetchBreakdown($feeId, false));
    }

    /** @return list<array<string,mixed>> */
    public function programCodes(): array
    {
        return $this->pdo->query('SELECT program_code, program_name, status, created_at, updated_at FROM fee_program_codes ORDER BY status, program_code')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------ group writes

    /** FS-01 rule 1: create a Fee Group under one of the two fixed categories. */
    public function createGroup(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_GROUP_CREATE', 'fee_catalog_group', null, $correlationId, $input, $actor,
            function () use ($input, $actor): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['category_code', 'group_name', 'description', 'excluded_from_enrollment_priority', 'billing_basis', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $category = $input['category_code'] ?? null;
                if (!is_string($category) || !array_key_exists($category, self::CATEGORIES)) throw new FeeCatalogValidationException('INVALID_CATEGORY');
                $name = $this->name($input['group_name'] ?? null, 'INVALID_GROUP_NAME');
                $description = $this->optionalText($input['description'] ?? null, 500);
                // FS-09 rule 10: no silent default for the enrollment-priority flag.
                if (!array_key_exists('excluded_from_enrollment_priority', $input) || !is_bool($input['excluded_from_enrollment_priority'])) {
                    throw new FeeCatalogValidationException('ENROLLMENT_PRIORITY_CHOICE_REQUIRED');
                }
                $billingBasis = 'FIXED';
                if (array_key_exists('billing_basis', $input)) {
                    if (!is_string($input['billing_basis']) || !in_array($input['billing_basis'], self::BILLING_BASES, true)) {
                        throw new FeeCatalogValidationException('INVALID_BILLING_BASIS');
                    }
                    $billingBasis = $input['billing_basis'];
                }
                $code = 'GRP-' . strtoupper(bin2hex(random_bytes(5)));   // system-generated, never changes
                $stmt = $this->pdo->prepare(
                    'INSERT INTO fee_catalog_groups (category_code, group_code, group_name, description, excluded_from_enrollment_priority, billing_basis, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$category, $code, $name, $description, $input['excluded_from_enrollment_priority'] ? 1 : 0, $billingBasis, $this->actorId($actor)]);
                $group = $this->group((int) $this->pdo->lastInsertId());
                return new CatalogMutationOutcome($group, [
                    'entity_id' => $group['fee_catalog_group_id'],
                    'detail' => 'Fee group ' . $name . ' created. Reason: ' . $this->clip($reason),
                    'after_state' => $group + ['reason' => $reason],
                ]);
            });
    }

    /** FS-01 rule 2: rename, description, or enrollment-priority flag. Affects future Drafts only (OD-9). */
    public function updateGroup(int $groupId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_GROUP_UPDATE', 'fee_catalog_group', $groupId, $correlationId, $input, $actor,
            function () use ($groupId, $input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['group_name', 'description', 'excluded_from_enrollment_priority', 'billing_basis', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $before = $this->fetchGroup($groupId, true);
                if ($before['status'] !== 'Active') throw new FeeCatalogValidationException('GROUP_IS_ARCHIVED');
                $new = [
                    'group_name' => array_key_exists('group_name', $input) ? $this->name($input['group_name'], 'INVALID_GROUP_NAME') : $before['group_name'],
                    'description' => array_key_exists('description', $input) ? $this->optionalText($input['description'], 500) : $before['description'],
                    'excluded_from_enrollment_priority' => (int) $before['excluded_from_enrollment_priority'],
                    'billing_basis' => (string) ($before['billing_basis'] ?? 'FIXED'),
                ];
                if (array_key_exists('excluded_from_enrollment_priority', $input)) {
                    if (!is_bool($input['excluded_from_enrollment_priority'])) throw new FeeCatalogValidationException('INVALID_ENROLLMENT_PRIORITY_FLAG');
                    $new['excluded_from_enrollment_priority'] = $input['excluded_from_enrollment_priority'] ? 1 : 0;
                }
                if (array_key_exists('billing_basis', $input)) {
                    if (!is_string($input['billing_basis']) || !in_array($input['billing_basis'], self::BILLING_BASES, true)) {
                        throw new FeeCatalogValidationException('INVALID_BILLING_BASIS');
                    }
                    $new['billing_basis'] = $input['billing_basis'];
                }
                $changes = $this->changes($before, $new);
                if ($changes === []) throw new FeeCatalogValidationException('NO_CHANGES');
                $stmt = $this->pdo->prepare('UPDATE fee_catalog_groups SET group_name = ?, description = ?, excluded_from_enrollment_priority = ?, billing_basis = ? WHERE fee_catalog_group_id = ?');
                $stmt->execute([$new['group_name'], $new['description'], $new['excluded_from_enrollment_priority'], $new['billing_basis'], $groupId]);
                $after = $this->group($groupId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Fee group ' . $after['group_name'] . ' changed. Reason: ' . $this->clip($reason),
                    'before_state' => $this->pick($before, array_keys($changes)),
                    'after_state' => $this->pick($after, array_keys($changes)) + ['reason' => $reason],
                ]);
            });
    }

    /** FS-01 rule 3: archive removes the group from new Drafts. Existing versions and billing are untouched. */
    public function archiveGroup(int $groupId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_GROUP_ARCHIVE', 'fee_catalog_group', $groupId, $correlationId, $input, $actor,
            function () use ($groupId, $input, $actor): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['reason', 'confirm']);
                $reason = $this->reason($input['reason'] ?? null);
                if (($input['confirm'] ?? null) !== true) throw new FeeCatalogValidationException('CONFIRMATION_REQUIRED');
                $before = $this->fetchGroup($groupId, true);
                if ($before['status'] === 'Archived') throw new FeeCatalogValidationException('GROUP_ALREADY_ARCHIVED');
                $stmt = $this->pdo->prepare("UPDATE fee_catalog_groups SET status = 'Archived', archived_at = NOW(), archived_by = ?, archive_reason = ?
                                             WHERE fee_catalog_group_id = ? AND status = 'Active'");
                $stmt->execute([$this->actorId($actor), $reason, $groupId]);
                $after = $this->group($groupId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Fee group ' . $after['group_name'] . ' archived. Reason: ' . $this->clip($reason),
                    'before_state' => ['status' => 'Active'], 'after_state' => ['status' => 'Archived', 'reason' => $reason],
                ]);
            });
    }

    /** FS-01 rules 4-5: restore for future Drafts only; blocked by an active group with the same name. */
    public function restoreGroup(int $groupId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_GROUP_RESTORE', 'fee_catalog_group', $groupId, $correlationId, $input, $actor,
            function () use ($groupId, $input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $before = $this->fetchGroup($groupId, true);
                if ($before['status'] !== 'Archived') throw new FeeCatalogValidationException('GROUP_NOT_ARCHIVED');
                $stmt = $this->pdo->prepare("UPDATE fee_catalog_groups SET status = 'Active', archived_at = NULL, archived_by = NULL, archive_reason = NULL
                                             WHERE fee_catalog_group_id = ? AND status = 'Archived'");
                $stmt->execute([$groupId]);   // a duplicate active name fails here (uq_fee_catalog_groups_active_name)
                $after = $this->group($groupId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Fee group ' . $after['group_name'] . ' restored. Reason: ' . $this->clip($reason),
                    'before_state' => ['status' => 'Archived', 'archive_reason' => $before['archive_reason']],
                    'after_state' => ['status' => 'Active', 'reason' => $reason],
                ]);
            });
    }

    /**
     * FS-05: set the allocation priority of the listed groups (1 = paid first). Groups not listed keep
     * their value. Values must be unique among the listed groups.
     * @param array{priorities:list<array{fee_catalog_group_id:int,allocation_priority:int|null}>,reason:string} $input
     */
    public function setGroupPriorities(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_GROUP_PRIORITY_SET', 'fee_catalog_group', null, $correlationId, $input, $actor,
            function () use ($input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['priorities', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $list = $input['priorities'] ?? null;
                if (!is_array($list) || $list === [] || !array_is_list($list)) throw new FeeCatalogValidationException('INVALID_PRIORITIES');
                $seenGroups = [];
                $seenValues = [];
                foreach ($list as $row) {
                    if (!is_array($row)) throw new FeeCatalogValidationException('INVALID_PRIORITIES');
                    $id = $this->positiveId($row['fee_catalog_group_id'] ?? null, 'INVALID_PRIORITIES');
                    $value = $row['allocation_priority'] ?? null;
                    if ($value !== null) $value = $this->positiveId($value, 'INVALID_PRIORITY_VALUE');
                    if (isset($seenGroups[$id])) throw new FeeCatalogValidationException('DUPLICATE_GROUP_IN_LIST');
                    if ($value !== null && isset($seenValues[$value])) throw new FeeCatalogValidationException('DUPLICATE_PRIORITY_VALUE');
                    $seenGroups[$id] = $value;
                    if ($value !== null) $seenValues[$value] = true;
                }
                ksort($seenGroups);                                           // lock in id order: no deadlock between two lists
                $before = [];
                foreach (array_keys($seenGroups) as $id) $before[$id] = $this->fetchGroup($id, true)['allocation_priority'];
                $stmt = $this->pdo->prepare('UPDATE fee_catalog_groups SET allocation_priority = ? WHERE fee_catalog_group_id = ?');
                foreach ($seenGroups as $id => $value) $stmt->execute([$value, $id]);
                return new CatalogMutationOutcome(['priorities' => $seenGroups], [
                    'detail' => 'Fee group allocation priority set for ' . count($seenGroups) . ' group(s). Reason: ' . $this->clip($reason),
                    'before_state' => $before, 'after_state' => $seenGroups + ['reason' => $reason],
                ]);
            });
    }

    // ------------------------------------------------------------------ breakdown writes

    /** FS-01: create a Fee Breakdown in an Active group. It is placed last in the group's order. */
    public function createBreakdown(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_BREAKDOWN_CREATE', 'fee_breakdown', null, $correlationId, $input, $actor,
            function () use ($input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['fee_catalog_group_id', 'fee_name', 'description', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $groupId = $this->positiveId($input['fee_catalog_group_id'] ?? null, 'INVALID_GROUP_ID');
                $name = $this->name($input['fee_name'] ?? null, 'INVALID_BREAKDOWN_NAME');
                $description = $this->optionalText($input['description'] ?? null, 2000);
                $group = $this->fetchGroup($groupId, true);
                if ($group['status'] !== 'Active') throw new FeeCatalogValidationException('GROUP_IS_ARCHIVED');
                $next = $this->pdo->prepare('SELECT COALESCE(MAX(catalog_sort_order), 0) + 1 FROM fees WHERE fee_catalog_group_id = ?');
                $next->execute([$groupId]);
                $order = (int) $next->fetchColumn();
                // default_amount is a legacy column; amounts live on version lines (J3), so it is 0.00 here.
                $stmt = $this->pdo->prepare(
                    "INSERT INTO fees (fee_code, fee_name, default_amount, is_required, status, identity_status, description,
                                       fee_catalog_group_id, catalog_sort_order)
                     VALUES (?, ?, 0.00, 1, 'Active', 'Active', ?, ?, ?)"
                );
                $stmt->execute(['BRK-' . strtoupper(bin2hex(random_bytes(5))), $name, $description, $groupId, $order]);
                $breakdown = $this->breakdown((int) $this->pdo->lastInsertId());
                return new CatalogMutationOutcome($breakdown, [
                    'entity_id' => $breakdown['fee_id'],
                    'detail' => 'Fee breakdown ' . $name . ' created in ' . $group['group_name'] . '. Reason: ' . $this->clip($reason),
                    'after_state' => $breakdown + ['reason' => $reason],
                ]);
            });
    }

    /** FS-01 rule 2: rename or describe. A breakdown can never move to another group. */
    public function updateBreakdown(int $feeId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_BREAKDOWN_UPDATE', 'fee_breakdown', $feeId, $correlationId, $input, $actor,
            function (array $hint) use ($feeId, $input): CatalogMutationOutcome {
                if (array_key_exists('fee_catalog_group_id', $input)) throw new FeeCatalogValidationException('BREAKDOWN_GROUP_FIXED');
                $this->rejectUnknownFields($input, ['fee_name', 'description', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                // D-1: locks first (group, then breakdown); $hint was read before the transaction.
                $this->fetchGroup((int) $hint['fee_catalog_group_id'], true);
                $before = $this->fetchBreakdown($feeId, true);
                $this->assertSameGroup($hint, $before);
                if ($before['identity_status'] !== 'Active') throw new FeeCatalogValidationException('BREAKDOWN_IS_ARCHIVED');
                $new = [
                    'fee_name' => array_key_exists('fee_name', $input) ? $this->name($input['fee_name'], 'INVALID_BREAKDOWN_NAME') : $before['fee_name'],
                    'description' => array_key_exists('description', $input) ? $this->optionalText($input['description'], 2000) : $before['description'],
                ];
                $changes = $this->changes($before, $new);
                if ($changes === []) throw new FeeCatalogValidationException('NO_CHANGES');
                $this->pdo->prepare('UPDATE fees SET fee_name = ?, description = ? WHERE fee_id = ?')->execute([$new['fee_name'], $new['description'], $feeId]);
                $after = $this->breakdown($feeId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Fee breakdown ' . $after['fee_name'] . ' changed. Reason: ' . $this->clip($reason),
                    'before_state' => $this->pick($before, array_keys($changes)),
                    'after_state' => $this->pick($after, array_keys($changes)) + ['reason' => $reason],
                ]);
            }, fn(): array => $this->fetchBreakdown($feeId, false));
    }

    public function archiveBreakdown(int $feeId, string $correlationId, array $input, array $actor): array
    {
        return $this->setBreakdownStatus($feeId, $correlationId, $input, $actor, 'Archived');
    }

    public function restoreBreakdown(int $feeId, string $correlationId, array $input, array $actor): array
    {
        return $this->setBreakdownStatus($feeId, $correlationId, $input, $actor, 'Active');
    }

    /**
     * FS-05: replace a group's breakdown order as a whole (1..n). The list must name exactly the group's
     * Active breakdowns. Archived breakdowns keep their last number. Existing versions keep their own order.
     */
    public function setBreakdownOrder(int $groupId, string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_BREAKDOWN_ORDER_SET', 'fee_catalog_group', $groupId, $correlationId, $input, $actor,
            function () use ($groupId, $input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['fee_ids', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $ids = $input['fee_ids'] ?? null;
                if (!is_array($ids) || $ids === [] || !array_is_list($ids)) throw new FeeCatalogValidationException('INVALID_ORDER_LIST');
                $ids = array_map(fn($v): int => $this->positiveId($v, 'INVALID_ORDER_LIST'), $ids);
                if (count(array_unique($ids)) !== count($ids)) throw new FeeCatalogValidationException('DUPLICATE_BREAKDOWN_IN_LIST');
                $this->fetchGroup($groupId, true);
                $stmt = $this->pdo->prepare("SELECT fee_id FROM fees WHERE fee_catalog_group_id = ? AND identity_status = 'Active' ORDER BY fee_id FOR UPDATE");
                $stmt->execute([$groupId]);
                $active = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                $sorted = $ids;
                sort($sorted);
                if ($sorted !== $active) throw new FeeCatalogValidationException('ORDER_LIST_MUST_MATCH_ACTIVE_BREAKDOWNS', ['active_fee_ids' => $active]);
                $update = $this->pdo->prepare('UPDATE fees SET catalog_sort_order = ? WHERE fee_id = ?');
                foreach ($ids as $i => $id) $update->execute([$i + 1, $id]);
                return new CatalogMutationOutcome(['fee_catalog_group_id' => $groupId, 'fee_ids' => $ids], [
                    'detail' => 'Breakdown order set for ' . count($ids) . ' breakdown(s). Reason: ' . $this->clip($reason),
                    'after_state' => ['fee_ids' => $ids, 'reason' => $reason],
                ]);
            });
    }

    // ------------------------------------------------------------------ program codes (OD-2, OD-11)

    public function addProgramCode(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_PROGRAM_CODE_ADD', 'fee_program_code', null, $correlationId, $input, $actor,
            function () use ($input, $actor): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['program_code', 'program_name', 'reason']);
                $reason = $this->reason($input['reason'] ?? null);
                $code = $input['program_code'] ?? null;
                // Same format as the Registrar provider; rejected, never normalised (FS-T1 section 8, FS-T7 row).
                if (!is_string($code) || $code === '' || strlen($code) > 60 || $code !== strtoupper(trim($code)) || str_contains($code, ' ')) {
                    throw new FeeCatalogValidationException('INVALID_PROGRAM_CODE');
                }
                $name = $this->name($input['program_name'] ?? null, 'INVALID_PROGRAM_NAME', 150);
                $this->pdo->prepare('INSERT INTO fee_program_codes (program_code, program_name, created_by) VALUES (?, ?, ?)')
                    ->execute([$code, $name, $this->actorId($actor)]);
                $row = ['program_code' => $code, 'program_name' => $name, 'status' => 'Active'];
                return new CatalogMutationOutcome($row, [
                    'detail' => 'Program code ' . $code . ' added. Reason: ' . $this->clip($reason),
                    'after_state' => $row + ['reason' => $reason],
                ]);
            });
    }

    /** Archiving blocks new scope rows only; existing versions keep their values (FS-T1 6.3.1). */
    public function archiveProgramCode(string $correlationId, array $input, array $actor): array
    {
        return $this->write('FEE_PROGRAM_CODE_ARCHIVE', 'fee_program_code', null, $correlationId, $input, $actor,
            function () use ($input): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, ['program_code', 'reason', 'confirm']);
                $reason = $this->reason($input['reason'] ?? null);
                if (($input['confirm'] ?? null) !== true) throw new FeeCatalogValidationException('CONFIRMATION_REQUIRED');
                $code = is_string($input['program_code'] ?? null) ? $input['program_code'] : '';
                $stmt = $this->pdo->prepare('SELECT status FROM fee_program_codes WHERE BINARY program_code = BINARY ? FOR UPDATE');
                $stmt->execute([$code]);
                $status = $stmt->fetchColumn();
                if ($status === false) throw new FeeCatalogNotFoundException('PROGRAM_CODE_NOT_FOUND');
                if ($status === 'Archived') throw new FeeCatalogValidationException('PROGRAM_CODE_ALREADY_ARCHIVED');
                $this->pdo->prepare("UPDATE fee_program_codes SET status = 'Archived' WHERE BINARY program_code = BINARY ?")->execute([$code]);
                return new CatalogMutationOutcome(['program_code' => $code, 'status' => 'Archived'], [
                    'detail' => 'Program code ' . $code . ' archived. Reason: ' . $this->clip($reason),
                    'before_state' => ['status' => 'Active'], 'after_state' => ['status' => 'Archived', 'reason' => $reason],
                ]);
            });
    }

    // ------------------------------------------------------------------ internals

    private function setBreakdownStatus(int $feeId, string $correlationId, array $input, array $actor, string $to): array
    {
        $action = $to === 'Archived' ? 'FEE_BREAKDOWN_ARCHIVE' : 'FEE_BREAKDOWN_RESTORE';
        return $this->write($action, 'fee_breakdown', $feeId, $correlationId, $input, $actor,
            function (array $hint) use ($feeId, $input, $to): CatalogMutationOutcome {
                $this->rejectUnknownFields($input, $to === 'Archived' ? ['reason', 'confirm'] : ['reason']);
                $reason = $this->reason($input['reason'] ?? null);
                if ($to === 'Archived' && ($input['confirm'] ?? null) !== true) throw new FeeCatalogValidationException('CONFIRMATION_REQUIRED');
                // D-1: locks first (group, then breakdown); $hint was read before the transaction.
                $group = $this->fetchGroup((int) $hint['fee_catalog_group_id'], true);
                $before = $this->fetchBreakdown($feeId, true);
                $this->assertSameGroup($hint, $before);
                if ($before['identity_status'] === $to) {
                    throw new FeeCatalogValidationException($to === 'Archived' ? 'BREAKDOWN_ALREADY_ARCHIVED' : 'BREAKDOWN_NOT_ARCHIVED');
                }
                // Restoring into an archived group would make it usable nowhere; restore the group first.
                if ($to === 'Active' && $group['status'] !== 'Active') throw new FeeCatalogValidationException('GROUP_IS_ARCHIVED');
                // A duplicate active name in the same group fails here (uq_fees_catalog_active_name).
                $this->pdo->prepare('UPDATE fees SET identity_status = ? WHERE fee_id = ?')->execute([$to, $feeId]);
                $after = $this->breakdown($feeId);
                return new CatalogMutationOutcome($after, [
                    'detail' => 'Fee breakdown ' . $after['fee_name'] . ($to === 'Archived' ? ' archived' : ' restored') . '. Reason: ' . $this->clip($reason),
                    'before_state' => ['identity_status' => $before['identity_status']],
                    'after_state' => ['identity_status' => $to, 'reason' => $reason],
                ]);
            }, fn(): array => $this->fetchBreakdown($feeId, false));
    }

    /** D-1: a breakdown's group never changes (FS-01, BREAKDOWN_GROUP_FIXED); the hint and the locked row must agree. */
    private function assertSameGroup(array $hint, array $locked): void
    {
        if ((int) $hint['fee_catalog_group_id'] !== (int) $locked['fee_catalog_group_id']) {
            throw new FeeCatalogValidationException('CATALOG_CONCURRENCY_CONFLICT');
        }
    }

    /**
     * D-1 (MariaDB 11.8 snapshot isolation): $beforeTransaction runs after the permission check and before the
     * envelope opens the transaction (autocommit), so no plain read opens a snapshot ahead of the row locks.
     * @param callable(mixed):CatalogMutationOutcome $mutation receives the value of $beforeTransaction (or null)
     * @param (callable():mixed)|null $beforeTransaction
     * @return array<string,mixed>
     */
    private function write(string $action, string $entityType, ?int $entityId, string $correlationId, array $input, array $actor, callable $mutation,
                           ?callable $beforeTransaction = null): array
    {
        try {
            $this->requireManage($actor);
        } catch (FeeCatalogAuthorizationException $e) {
            $this->recordRejection($action . '_DENIED', $entityType, $entityId, $input, $actor, $e->getMessage(), $correlationId);
            throw $e;
        }
        $request = ['action' => $action, 'entity_id' => $entityId, 'input' => $input];
        try {
            $hint = $beforeTransaction !== null ? $beforeTransaction() : null;
            return $this->mutation->execute($correlationId, $request, $this->auditBase($action, $entityType, $entityId, $actor),
                fn(): CatalogMutationOutcome => $mutation($hint));
        } catch (PDOException $e) {
            throw $this->translate($e);
        }
    }

    private function translate(PDOException $e): Throwable
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $message = $e->getMessage();
        // 1020 = "Record has changed since last read" (MariaDB 11.6+ snapshot isolation): same as a lock wait
        // timeout or deadlock for the user. Nothing was saved; reload and try again (409, never a 500).
        if (in_array($code, [1020, 1205, 1213], true)) return new FeeCatalogValidationException('CATALOG_CONCURRENCY_CONFLICT', [], $e);
        if ($code === 1062) {
            if (str_contains($message, 'uq_fee_catalog_groups_active_name')) return new FeeCatalogValidationException('GROUP_NAME_IN_USE', [], $e);
            if (str_contains($message, 'uq_fees_catalog_active_name')) return new FeeCatalogValidationException('BREAKDOWN_NAME_IN_USE', [], $e);
            // fee_program_codes is the only catalogue table whose primary key is a business value.
            if (str_contains($message, "for key 'PRIMARY'")) return new FeeCatalogValidationException('PROGRAM_CODE_EXISTS', [], $e);
        }
        if ($code === 4025) return new FeeCatalogValidationException('CATALOG_CONSTRAINT_FAILED', [], $e);
        return $e;
    }

    private function recordRejection(string $action, string $entityType, ?int $entityId, array $input, array $actor, string $code, string $attempt): void
    {
        $cid = CatalogCorrelationId::generate();
        try {
            $event = $this->auditBase($action, $entityType, $entityId, $actor);
            $event['detail'] = 'Rejected: ' . $code . '.';
            $event['after_state'] = ['code' => $code];
            $this->pdo->beginTransaction();
            $this->outbox->insertPending($cid, CatalogCanonicalJson::fingerprint(['rejected' => $action, 'input' => $input]), $event,
                ['outcome' => 'rejected', 'code' => $code, 'attempt_correlation_id' => $attempt]);
            $this->pdo->commit();
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log('Fee catalogue rejection audit could not be written: ' . $t->getMessage());
            return;
        }
        $this->outbox->deliver($cid);
    }

    /** @return array<string,mixed> */
    private function fetchGroup(int $groupId, bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM fee_catalog_groups WHERE fee_catalog_group_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$groupId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FeeCatalogNotFoundException('GROUP_NOT_FOUND');
        return $row;
    }

    /** Catalogue breakdowns only; a legacy fee (no group) is never found here. @return array<string,mixed> */
    private function fetchBreakdown(int $feeId, bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT fee_id, fee_code, fee_name, description, fee_catalog_group_id, catalog_sort_order, identity_status, updated_at
                                     FROM fees WHERE fee_id = ? AND fee_catalog_group_id IS NOT NULL' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$feeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FeeCatalogNotFoundException('BREAKDOWN_NOT_FOUND');
        return $row;
    }

    /** @return array<string,mixed> */
    private function groupRow(array $g): array
    {
        return [
            'fee_catalog_group_id' => (int) $g['fee_catalog_group_id'], 'category_code' => $g['category_code'],
            'group_code' => $g['group_code'], 'group_name' => $g['group_name'], 'description' => $g['description'],
            'allocation_priority' => $g['allocation_priority'] === null ? null : (int) $g['allocation_priority'],
            'excluded_from_enrollment_priority' => (int) $g['excluded_from_enrollment_priority'] === 1,
            'billing_basis' => (string) ($g['billing_basis'] ?? 'FIXED'),
            'status' => $g['status'], 'archived_at' => $g['archived_at'], 'archive_reason' => $g['archive_reason'],
            'updated_at' => $g['updated_at'],
        ];
    }

    /** @return array<string,mixed> */
    private function breakdownRow(array $b): array
    {
        return [
            'fee_id' => (int) $b['fee_id'], 'fee_code' => $b['fee_code'], 'fee_name' => $b['fee_name'], 'description' => $b['description'],
            'fee_catalog_group_id' => (int) $b['fee_catalog_group_id'],
            'catalog_sort_order' => $b['catalog_sort_order'] === null ? null : (int) $b['catalog_sort_order'],
            'status' => $b['identity_status'], 'updated_at' => $b['updated_at'],
        ];
    }

    private function rejectUnknownFields(array $input, array $allowed): void
    {
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) throw new FeeCatalogValidationException('UNKNOWN_FIELDS', ['fields' => $unknown]);
    }

    private function reason(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 500) throw new FeeCatalogValidationException('REASON_REQUIRED');
        return $text;
    }

    private function name(mixed $value, string $code, int $max = 100): string
    {
        $text = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';
        if ($text === '' || mb_strlen($text) > $max) throw new FeeCatalogValidationException($code);
        return $text;
    }

    private function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new FeeCatalogValidationException('INVALID_DESCRIPTION');
        $text = trim($value);
        if (mb_strlen($text) > $max) throw new FeeCatalogValidationException('INVALID_DESCRIPTION');
        return $text === '' ? null : $text;
    }

    private function positiveId(mixed $value, string $code): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value)) throw new FeeCatalogValidationException($code);
        return (int) $id;
    }

    /** @return array<string,array{0:mixed,1:mixed}> */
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

    private function pick(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) $out[$key] = $row[$key] ?? null;
        return $out;
    }

    private function clip(string $text, int $max = 300): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 3) . '...' : $text;
    }

    private function requireManage(array $actor): void
    {
        $permissions = $actor['permissions'] ?? [];
        if (!is_array($permissions) || !in_array(self::PERMISSION_MANAGE, $permissions, true)) {
            throw new FeeCatalogAuthorizationException('FEE_MANAGE_REQUIRED');
        }
        $this->actorId($actor);
    }

    private function actorId(array $actor): int
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new FeeCatalogAuthorizationException('VALID_ACTOR_REQUIRED');
        return (int) $id;
    }

    private function auditBase(string $action, string $entityType, ?int $entityId, array $actor): array
    {
        $id = filter_var($actor['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = static fn(mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        return [
            'action' => $action, 'module_key' => 'payment', 'entity_type' => $entityType, 'entity_id' => $entityId,
            'detail' => $action, 'actor_user_id' => $id === false ? null : (int) $id,
            'actor_user_name' => $limit($actor['user_name'] ?? null, 150), 'actor_role_key' => $limit($actor['role_key'] ?? null, 40),
            'actor_ip_address' => $limit($actor['ip_address'] ?? null, 45), 'actor_user_agent' => $limit($actor['user_agent'] ?? null, 255),
        ];
    }
}
