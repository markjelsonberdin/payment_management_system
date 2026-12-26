<?php

declare(strict_types=1);

require_once __DIR__ . '/FeeCatalogService.php';

/**
 * FS-T7: JSON action router for the Fee Catalogue (same contract as AcademicTermApiController).
 *
 * - FS-08: reads need fee.view, writes need fee.manage (Accounting Admin only). Writes are passed to the
 *   service, which checks fee.manage itself and audits a denied attempt.
 * - CSRF is checked first on every write (403). One UUID v4 correlation id per user action; a repeat
 *   returns the first result; the same id with a different body is 409.
 * - Plain-English messages (owner rule); codes kept for the screen and the tests.
 */
final class FeeCatalogApiController
{
    public const PERMISSION_VIEW = 'fee.view';
    public const PERMISSION_MANAGE = 'fee.manage';

    private const MESSAGES = [
        'INVALID_CATEGORY' => 'Choose Academic or Non-Academic.',
        'INVALID_GROUP_NAME' => 'Enter a group name of up to 100 characters.',
        'INVALID_BREAKDOWN_NAME' => 'Enter a breakdown name of up to 100 characters.',
        'INVALID_DESCRIPTION' => 'The description is too long.',
        'ENROLLMENT_PRIORITY_CHOICE_REQUIRED' => 'Choose whether this group is left out of enrollment-priority payments.',
        'INVALID_ENROLLMENT_PRIORITY_FLAG' => 'Choose whether this group is left out of enrollment-priority payments.',
        'INVALID_BILLING_BASIS' => 'Choose Fixed amount per term or Per unit for the billing basis.',
        'REASON_REQUIRED' => 'Enter a reason of up to 500 characters.',
        'CONFIRMATION_REQUIRED' => 'Please confirm this action.',
        'NO_CHANGES' => 'Nothing was changed. Edit at least one field, then save again.',
        'UNKNOWN_FIELDS' => 'The request has fields this action does not accept.',
        'GROUP_IS_ARCHIVED' => 'This group is archived. Restore it first.',
        'GROUP_ALREADY_ARCHIVED' => 'This group is already archived.',
        'GROUP_NOT_ARCHIVED' => 'This group is not archived.',
        'GROUP_NAME_IN_USE' => 'Another active group already uses this name.',
        'BREAKDOWN_NAME_IN_USE' => 'Another active breakdown in this group already uses this name.',
        'BREAKDOWN_IS_ARCHIVED' => 'This breakdown is archived. Restore it first.',
        'BREAKDOWN_ALREADY_ARCHIVED' => 'This breakdown is already archived.',
        'BREAKDOWN_NOT_ARCHIVED' => 'This breakdown is not archived.',
        'BREAKDOWN_GROUP_FIXED' => 'A breakdown cannot move to another group.',
        'INVALID_GROUP_ID' => 'Choose a group.',
        'INVALID_PRIORITIES' => 'The priority list is not valid.',
        'INVALID_PRIORITY_VALUE' => 'A priority must be a whole number from 1.',
        'DUPLICATE_GROUP_IN_LIST' => 'A group appears twice in the list.',
        'DUPLICATE_PRIORITY_VALUE' => 'Two groups cannot have the same priority.',
        'INVALID_ORDER_LIST' => 'The order list is not valid.',
        'DUPLICATE_BREAKDOWN_IN_LIST' => 'A breakdown appears twice in the list.',
        'ORDER_LIST_MUST_MATCH_ACTIVE_BREAKDOWNS' => 'The order must list every active breakdown of the group exactly once. Reload and try again.',
        'INVALID_PROGRAM_CODE' => 'Enter the program code in capital letters with no spaces, for example BSIT.',
        'INVALID_PROGRAM_NAME' => 'Enter a program name of up to 150 characters.',
        'PROGRAM_CODE_EXISTS' => 'This program code is already in the list.',
        'PROGRAM_CODE_ALREADY_ARCHIVED' => 'This program code is already archived.',
        'CATALOG_CONCURRENCY_CONFLICT' => 'Someone else changed this at the same time. Nothing was saved. Reload the page and try again.',
        'CATALOG_CONSTRAINT_FAILED' => 'The change breaks a data rule and was not saved.',
        'GROUP_NOT_FOUND' => 'This group was not found. Reload the page.',
        'BREAKDOWN_NOT_FOUND' => 'This breakdown was not found. Reload the page.',
        'PROGRAM_CODE_NOT_FOUND' => 'This program code was not found. Reload the page.',
    ];

    /** Write action => id field (null = none). */
    private const WRITES = [
        'create_group' => null, 'update_group' => 'fee_catalog_group_id', 'archive_group' => 'fee_catalog_group_id',
        'restore_group' => 'fee_catalog_group_id', 'set_group_priorities' => null,
        'create_breakdown' => null, 'update_breakdown' => 'fee_id', 'archive_breakdown' => 'fee_id', 'restore_breakdown' => 'fee_id',
        'set_breakdown_order' => 'fee_catalog_group_id', 'add_program_code' => null, 'archive_program_code' => null,
    ];

    public function __construct(private readonly FeeCatalogService $service)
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
                if (!in_array(self::PERMISSION_VIEW, $permissions, true)) {
                    return $this->error(403, 'FEE_VIEW_REQUIRED', 'You do not have permission to view the fee catalogue.');
                }
                $action = trim((string) ($query['action'] ?? 'catalogue'));
                return $this->success(match ($action) {
                    'catalogue' => ['categories' => $this->service->categories(), 'groups' => $this->service->catalogue(),
                        'program_codes' => $this->service->programCodes(), 'year_levels' => AdminProgramListScopeProvider::YEAR_LEVELS],
                    default => throw new FeeCatalogNotFoundException('UNKNOWN_ACTION'),
                });
            }

            if (!($context['csrf_valid'] ?? false)) {
                return $this->error(403, 'CSRF_INVALID', 'Your security token is invalid or expired. Reload the page and try again.');
            }
            $action = trim((string) ($input['action'] ?? ''));
            if (!array_key_exists($action, self::WRITES)) return $this->error(404, 'UNKNOWN_ACTION', 'Unknown Fee Catalogue action.');
            $cid = trim((string) ($context['correlation_id'] ?? ''));
            try {
                CatalogCorrelationId::assertValid($cid);
            } catch (InvalidArgumentException $e) {
                return $this->error(422, 'INVALID_CORRELATION_ID', 'The request is missing its request id. Reload the page and try again.');
            }
            $actor = $context['actor'] ?? null;
            if (!is_array($actor)) return $this->denied();
            // Server-side permissions only: whatever the browser sent is replaced.
            $actor['permissions'] = in_array(self::PERMISSION_MANAGE, $permissions, true) ? [self::PERMISSION_MANAGE] : [];
            $data = $input['data'] ?? [];
            if (!is_array($data) || ($data !== [] && array_is_list($data))) throw new InvalidArgumentException('INVALID_DATA');
            $field = self::WRITES[$action];
            $id = $field === null ? 0 : $this->id($input, $field);

            $response = match ($action) {
                'create_group' => $this->service->createGroup($cid, $data, $actor),
                'update_group' => $this->service->updateGroup($id, $cid, $data, $actor),
                'archive_group' => $this->service->archiveGroup($id, $cid, $data, $actor),
                'restore_group' => $this->service->restoreGroup($id, $cid, $data, $actor),
                'set_group_priorities' => $this->service->setGroupPriorities($cid, $data, $actor),
                'create_breakdown' => $this->service->createBreakdown($cid, $data, $actor),
                'update_breakdown' => $this->service->updateBreakdown($id, $cid, $data, $actor),
                'archive_breakdown' => $this->service->archiveBreakdown($id, $cid, $data, $actor),
                'restore_breakdown' => $this->service->restoreBreakdown($id, $cid, $data, $actor),
                'set_breakdown_order' => $this->service->setBreakdownOrder($id, $cid, $data, $actor),
                'add_program_code' => $this->service->addProgramCode($cid, $data, $actor),
                'archive_program_code' => $this->service->archiveProgramCode($cid, $data, $actor),
            };
            return $this->success($response['result'], ['correlation_id' => $response['correlation_id'], 'idempotent_replay' => (bool) $response['idempotent_replay']]);
        } catch (FeeCatalogAuthorizationException $e) {
            return $this->denied();
        } catch (FeeCatalogNotFoundException $e) {
            return $this->error(404, $e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'Not found.');
        } catch (FeeCatalogValidationException $e) {
            $status = $e->getMessage() === 'CATALOG_CONCURRENCY_CONFLICT' ? 409 : 422;
            return $this->error($status, $e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'The request could not be completed.', $e->details === [] ? null : $e->details);
        } catch (CatalogCorrelationConflictException $e) {
            return $this->error(409, 'CORRELATION_ID_CONFLICT', 'This request id was already used for a different change. Reload the page and try again.');
        } catch (InvalidArgumentException $e) {
            return $this->error(422, 'INVALID_REQUEST', 'The request is malformed or incomplete.');
        }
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
        return $this->error(403, 'FEE_MANAGE_REQUIRED', 'You do not have permission to change the fee catalogue.');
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
