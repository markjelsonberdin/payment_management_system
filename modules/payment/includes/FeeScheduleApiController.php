<?php

declare(strict_types=1);

require_once __DIR__ . '/FeeScheduleVersionService.php';

/**
 * FS-T8/FS-T9: JSON action router for the Fee Schedule tab and Copy Schedule (same contract as the other
 * Fee Setup controllers). Reads need fee.view. Writes are checked by the service: fee.manage, and
 * fee.activate (explicit grant) for activation; a denied write is audited there. CSRF first on writes;
 * one UUID v4 correlation id per user action. Plain-English messages; codes kept for the screen and tests.
 */
final class FeeScheduleApiController
{
    public const PERMISSION_VIEW = 'fee.view';

    public const CHECK_LABELS = [
        'TERM_IS_OPEN' => 'The term is open',
        'GROUP_IS_ACTIVE' => 'Fee group is active (not archived)',
        'HAS_LINES' => 'The draft has at least one fee',
        'APPLICABILITY_CHOSEN' => 'Applies-to is chosen for programs and year levels',
        'NO_ARCHIVED_BREAKDOWN' => 'No archived fee in the draft',
        'SCOPE_VALUES_VALID' => 'Every program code is still in the list',
    ];

    private const MESSAGES = [
        'TERM_NOT_UPCOMING_OR_OPEN' => 'Schedules can be prepared only for an upcoming or open term. This term is view-only.',
        'GROUP_IS_ARCHIVED' => 'This group is archived. Restore it in the Fee Catalogue first.',
        'DRAFT_ALREADY_EXISTS' => 'This group already has a draft in this term. Edit that draft instead.',
        'ONLY_ACTIVE_CAN_BE_DUPLICATED' => 'Only the active schedule can be copied into a new draft.',
        'VERSION_NOT_EDITABLE' => 'Only a draft can be changed. Active and older schedules stay as they are.',
        'VERSION_NOT_DRAFT' => 'This schedule is no longer a draft. Reload the page.',
        'INVALID_APPLICABILITY' => 'Choose "All" or the exact values for programs and for year levels.',
        'CHOOSE_PROGRAMS' => 'Pick at least one program, or choose All programs.',
        'CHOOSE_YEAR_LEVELS' => 'Pick at least one year level, or choose All year levels.',
        'UNKNOWN_PROGRAM_CODE' => 'A program code is not in the active program list.',
        'INVALID_YEAR_LEVEL' => 'Year levels are 1, 2, 3, or 4.',
        'INVALID_SCOPE_VALUE' => 'A program or year level value is not valid.',
        'DUPLICATE_SCOPE_VALUE' => 'A program or year level is listed twice.',
        'INVALID_LINES' => 'The list of breakdowns is not valid.',
        'INVALID_BREAKDOWN' => 'Choose a breakdown for every line.',
        'BREAKDOWN_NOT_IN_GROUP' => 'A breakdown does not belong to this group.',
        'BREAKDOWN_IS_ARCHIVED' => 'An archived breakdown cannot be added to a draft.',
        'DUPLICATE_BREAKDOWN' => 'A breakdown appears twice. Each breakdown can be used once per schedule.',
        'AMOUNT_MUST_BE_TEXT' => 'Enter each amount as a number with up to 2 decimals.',
        'INVALID_AMOUNT' => 'Enter each amount as a number with up to 2 decimals, for example 1500.00.',
        'AMOUNT_MUST_BE_MORE_THAN_ZERO' => 'An amount cannot be zero.',
        'INVALID_BEHAVIOR' => 'Each line must be Standard or One-Time.',
        'INVALID_LINE_SCOPE' => 'A narrowed line needs at least one program or year level.',
        'LINE_WIDENS_GROUP_SCOPE' => 'A line can only narrow the group\'s programs or year levels, never add new ones.',
        'ACTIVATION_BLOCKED' => 'This draft cannot be activated yet. Nothing was changed.',
        'CONFIRMATION_REQUIRED' => 'Please confirm this action.',
        'REASON_REQUIRED' => 'Enter a reason of up to 500 characters.',
        'UNKNOWN_FIELDS' => 'The request has fields this action does not accept.',
        'COPY_SAME_TERM' => 'Choose two different terms.',
        'COPY_SOURCE_MUST_BE_CLOSED_OR_ARCHIVED' => 'Copy from a closed or archived term.',
        'COPY_TARGET_MUST_BE_UPCOMING_OR_OPEN' => 'Copy into an upcoming or open term.',
        'INVALID_TERM_ID' => 'Choose a term.',
        'INVALID_GROUP_ID' => 'Choose a group.',
        'SCHEDULE_CONSTRAINT_FAILED' => 'The change breaks a data rule and was not saved.',
        'STALE_ROW_VERSION' => 'Someone else changed this schedule after you opened it. Reload the page and try again.',
        'SCHEDULE_CONCURRENCY_CONFLICT' => 'Someone else changed this schedule at the same time. Nothing was saved. Reload the page and try again.',
        'TERM_NOT_FOUND' => 'This term was not found. Reload the page.',
        'GROUP_NOT_FOUND' => 'This group was not found. Reload the page.',
        'VERSION_NOT_FOUND' => 'This schedule was not found. Reload the page.',
    ];

    private const WRITES = ['create_draft' => null, 'duplicate' => 'fee_group_version_id', 'update_draft' => 'fee_group_version_id',
        'activate' => 'fee_group_version_id', 'archive_draft' => 'fee_group_version_id', 'copy_schedule' => null];

    /** @param ?Closure(list<int>):array<int,string> $userNames */
    public function __construct(private readonly FeeScheduleVersionService $service, private readonly ?Closure $userNames = null)
    {
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function handle(string $method, array $query, array $input, array $context): array
    {
        try {
            if (!($context['authenticated'] ?? false)) return $this->error(401, 'AUTHENTICATION_REQUIRED', 'Please sign in again.');
            $method = strtoupper($method);
            if (!in_array($method, ['GET', 'POST'], true)) return $this->error(405, 'METHOD_NOT_ALLOWED', 'Use GET or POST for this endpoint.');
            $permissions = is_array($context['permissions'] ?? null) ? $context['permissions'] : [];
            if ($method === 'GET') {
                if (!in_array(self::PERMISSION_VIEW, $permissions, true)) return $this->error(403, 'FEE_VIEW_REQUIRED', 'You do not have permission to view fee schedules.');
                $action = trim((string) ($query['action'] ?? 'schedule'));
                return $this->success(match ($action) {
                    'terms' => $this->service->terms(),
                    'schedule' => $this->service->schedule($this->id($query, 'academic_term_id')),
                    'history' => $this->named($this->service->history($this->id($query, 'fee_catalog_group_id'))),
                    'activation_readiness' => $this->service->activationReadiness($this->id($query, 'fee_group_version_id')),
                    'copy_preview' => $this->service->copyPreview($this->id($query, 'source_term_id'), $this->id($query, 'target_term_id')),
                    default => throw new FeeScheduleNotFoundException('UNKNOWN_ACTION'),
                });
            }
            if (!($context['csrf_valid'] ?? false)) return $this->error(403, 'CSRF_INVALID', 'Your security token is invalid or expired. Reload the page and try again.');
            $action = trim((string) ($input['action'] ?? ''));
            if (!array_key_exists($action, self::WRITES)) return $this->error(404, 'UNKNOWN_ACTION', 'Unknown Fee Schedule action.');
            $cid = trim((string) ($context['correlation_id'] ?? ''));
            try {
                CatalogCorrelationId::assertValid($cid);
            } catch (InvalidArgumentException $e) {
                return $this->error(422, 'INVALID_CORRELATION_ID', 'The request is missing its request id. Reload the page and try again.');
            }
            $actor = $context['actor'] ?? null;
            if (!is_array($actor)) return $this->denied();
            // Server-side permissions only; the service decides which one each action needs.
            $actor['permissions'] = array_values(array_intersect($permissions, [FeeScheduleVersionService::PERMISSION_MANAGE, FeeScheduleVersionService::PERMISSION_ACTIVATE]));
            $data = $input['data'] ?? [];
            if (!is_array($data) || ($data !== [] && array_is_list($data))) throw new InvalidArgumentException('INVALID_DATA');
            $field = self::WRITES[$action];
            $id = $field === null ? 0 : $this->id($input, $field);
            $r = match ($action) {
                'create_draft' => $this->service->createDraft($cid, $data, $actor),
                'duplicate' => $this->service->duplicateAsDraft($id, $cid, $data, $actor),
                'update_draft' => $this->service->updateDraft($id, $cid, $data, $actor),
                'activate' => $this->service->activate($id, $cid, $data, $actor),
                'archive_draft' => $this->service->archiveDraft($id, $cid, $data, $actor),
                'copy_schedule' => $this->service->copySchedule($cid, $data, $actor),
            };
            return $this->success($r['result'], ['correlation_id' => $r['correlation_id'], 'idempotent_replay' => (bool) $r['idempotent_replay']]);
        } catch (FeeScheduleAuthorizationException $e) {
            return $e->getMessage() === 'FEE_ACTIVATE_REQUIRED'
                ? $this->error(403, 'FEE_ACTIVATE_REQUIRED', 'You do not have permission to activate fee schedules.')
                : $this->denied();
        } catch (FeeScheduleNotFoundException $e) {
            return $this->error(404, $e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'Not found.');
        } catch (FeeScheduleValidationException $e) {
            return $this->error(422, $e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'The request could not be completed.', $e->details === [] ? null : $e->details);
        } catch (FeeScheduleConflictException $e) {
            return $this->error(409, $e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'Try again.');
        } catch (CatalogCorrelationConflictException $e) {
            return $this->error(409, 'CORRELATION_ID_CONFLICT', 'This request id was already used for a different change. Reload the page and try again.');
        } catch (InvalidArgumentException $e) {
            return $this->error(422, 'INVALID_REQUEST', 'The request is malformed or incomplete.');
        }
    }

    /** Adds the activating user's name to history rows (Core users, read only). */
    private function named(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn(array $r): int => (int) ($r['activated_by'] ?? 0), $rows))));
        $names = [];
        if ($ids !== [] && $this->userNames !== null) {
            try { $names = ($this->userNames)($ids); } catch (Throwable $e) { error_log('Fee schedule: user names unavailable: ' . get_class($e)); }
        }
        return array_map(fn(array $r): array => $r + ['activated_by_name' => $r['activated_by'] === null ? null : ($names[$r['activated_by']] ?? 'User #' . $r['activated_by'])], $rows);
    }

    private function id(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value)) throw new InvalidArgumentException('INVALID_ID');
        return (int) $id;
    }

    private function denied(): array
    {
        return $this->error(403, 'FEE_MANAGE_REQUIRED', 'You do not have permission to change fee schedules.');
    }

    private function success(mixed $data, ?array $meta = null): array
    {
        $body = ['ok' => true, 'data' => $data];
        if ($meta !== null) $body['meta'] = $meta;
        return ['status' => 200, 'body' => $body];
    }

    private function error(int $status, string $code, string $message, ?array $details = null): array
    {
        $body = ['ok' => false, 'error' => $code, 'message' => $message];
        if ($details !== null) $body['details'] = $details;
        return ['status' => $status, 'body' => $body];
    }
}
