<?php

declare(strict_types=1);

require_once __DIR__ . '/AcademicTermService.php';

/**
 * FS-T5b: thin JSON action router for the Academic Terms tab.
 *
 * The HTTP entry point (modules/payment/api/accounting/academic-terms.php) only collects the
 * session facts (authenticated, CSRF result, effective permissions, actor, correlation id) and
 * passes them here, so every rule below can be tested without a web server.
 *
 * Rules applied here:
 * - FS-08: Fee Setup is Accounting Admin only, with no read-only mode. Reads need
 *   academic_term.manage too, so a user without it gets 403 on every request (FS-T1 section 8, FS-T5 row).
 * - CSRF is checked on every write before anything else (403 when missing or wrong).
 * - Writes go straight to AcademicTermService, which checks academic_term.manage itself and
 *   audits a denied attempt (J5.44, D.9). The controller does not pre-check write permission,
 *   so that a denied write is always recorded.
 * - Idempotency: the browser sends one UUID v4 correlation id per user action. A repeated request
 *   with the same id and body (double-click, retry after a lost response) returns the first result
 *   and changes nothing (shared mutation envelope). The same id with a different body is a 409.
 * - Messages are plain English (owner rule). Codes are kept for the screen and the tests.
 */
final class AcademicTermApiController
{
    public const PERMISSION = 'academic_term.manage';

    private const MESSAGES = [
        // Academic year
        'INVALID_AY_CODE' => 'Enter the academic year as YYYY-YYYY, for example 2027-2028.',
        'INVALID_START_DATE' => 'Enter a valid start date.',
        'INVALID_END_DATE' => 'Enter a valid end date.',
        'END_DATE_MUST_BE_AFTER_START_DATE' => 'The end date must be after the start date.',
        'ACADEMIC_YEAR_ALREADY_EXISTS' => 'This academic year already exists.',
        'ACADEMIC_YEAR_DATES_OVERLAP' => 'These dates overlap another academic year. Academic years cannot overlap.',
        'ACADEMIC_YEAR_READ_ONLY' => 'This academic year is view-only. Completed and archived years cannot be changed.',
        'ACADEMIC_YEAR_LABEL_LOCKED' => 'The academic year label is locked because a term in this year has been opened.',
        'ACADEMIC_YEAR_LABEL_LOCKED_BY_FINANCIAL_ACTIVITY' => 'The academic year label is locked because billing or payments exist for this year.',
        'TERM_OUTSIDE_ACADEMIC_YEAR' => 'Every term must stay inside the academic year dates.',
        'ACADEMIC_YEAR_ALREADY_ARCHIVED' => 'This academic year is already archived.',
        'ACADEMIC_YEAR_HAS_NO_TERMS' => 'An academic year with no terms cannot be archived.',
        'ACADEMIC_YEAR_HAS_UNFINISHED_TERMS' => 'Every term in this year must be Closed or Archived before the year can be archived.',
        'ACADEMIC_YEAR_IS_CURRENT' => 'This is the current academic year, so it cannot be archived yet. It stops being current when a term in another year is opened.',
        'ACADEMIC_YEAR_CLOSED_FOR_NEW_TERMS' => 'This academic year does not accept new terms. Only Upcoming and Active years do.',
        // Term fields
        'INVALID_ACADEMIC_YEAR_ID' => 'Choose an academic year.',
        'INVALID_SEMESTER_TYPE' => 'Choose a semester.',
        'INVALID_TERM_NAME' => 'Enter a term name of up to 100 characters.',
        'INVALID_DESCRIPTION' => 'The description can be up to 500 characters.',
        'TERM_ALREADY_EXISTS' => 'This semester already exists in the academic year. Each year can have only one of each semester, even if it was archived.',
        'TERM_DATES_OVERLAP' => 'These dates overlap another term.',
        'ACADEMIC_TERM_READ_ONLY' => 'This term is view-only. Closed and archived terms cannot be changed.',
        'TERM_ACADEMIC_YEAR_LOCKED_AFTER_OPEN' => 'The academic year of a term is fixed once the term is opened.',
        'TERM_SEMESTER_LOCKED_AFTER_OPEN' => 'The semester is fixed once the term is opened.',
        'TERM_DATES_LOCKED_BY_FINANCIAL_ACTIVITY' => 'The term dates are locked because billing or payments exist for this term.',
        'TERM_KEY_LOCKED_BY_FINANCIAL_ACTIVITY' => 'The academic year and semester are locked because billing or payments exist for this term.',
        'NO_CHANGES' => 'Nothing was changed. Edit at least one field, then save again.',
        'UNKNOWN_FIELDS' => 'The request has fields this action does not accept.',
        // Lifecycle
        'TERM_OPEN_BLOCKED' => 'This term cannot be opened yet. Nothing was changed.',
        'ANOTHER_TERM_IS_OPEN' => 'Another term is already open. Close it before opening this one.',
        'TERM_CLOSE_BLOCKED' => 'This term cannot be closed yet. Some items must be finished first. Nothing was changed.',
        'TERM_WAS_OPENED' => 'This term was opened before, so it must be closed before it can be archived.',
        'TERM_MUST_BE_CLOSED_BEFORE_ARCHIVE' => 'An open term must be closed before it can be archived.',
        'TERM_NOT_OPEN' => 'Only an open term can be closed.',
        'TERM_REOPEN_NOT_ALLOWED' => 'A closed term cannot be opened again.',
        'TERM_RESTORE_NOT_ALLOWED' => 'An archived term cannot be restored or changed.',
        'TERM_ALREADY_OPEN' => 'This term is already open.',
        'TERM_ALREADY_CLOSED' => 'This term is already closed.',
        'TERM_ALREADY_ARCHIVED' => 'This term is already archived.',
        'TERM_TRANSITION_NOT_ALLOWED' => 'This status change is not allowed.',
        'CONFIRMATION_REQUIRED' => 'Please confirm this action.',
        'OPEN_CONFIRMATION_REQUIRED' => 'Please confirm that you want to open this term.',
        'REASON_REQUIRED' => 'Enter a reason of up to 500 characters.',
        'ASSESSMENT_CONFIRMATION_REQUIRED' => 'Confirm that every enrolled student in this term has been assessed.',
        'INVALID_TERM_STATUS_FILTER' => 'Choose a valid term status.',
        'ACADEMIC_TERM_CONSTRAINT_FAILED' => 'The change breaks a data rule and was not saved.',
        // Concurrency and identity
        'STALE_ROW_VERSION' => 'Someone else changed this record after you opened it. Reload the page and try again.',
        'ACADEMIC_TERM_CONCURRENCY_CONFLICT' => 'Someone else changed the academic calendar at the same time. Nothing was saved. Reload the page and try again.',
        'ACADEMIC_YEAR_NOT_FOUND' => 'This academic year was not found. Reload the page.',
        'ACADEMIC_TERM_NOT_FOUND' => 'This term was not found. Reload the page.',
    ];

    /** Every write action and the id field it needs (null = create). */
    private const WRITES = [
        'create_year' => null, 'update_year' => 'academic_year_id', 'archive_year' => 'academic_year_id',
        'create_term' => null, 'update_term' => 'academic_term_id', 'open_term' => 'academic_term_id',
        'close_term' => 'academic_term_id', 'archive_term' => 'academic_term_id',
    ];

    /**
     * @param ?Closure(list<int>):array<int,string> $userNames maps staff user ids to display names
     *        (Core users table). Null in tests: names fall back to "User #id".
     */
    public function __construct(
        private readonly AcademicTermService $service,
        private readonly TermActivityReader $activityReader,
        private readonly ?Closure $userNames = null
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $input
     * @param array<string,mixed> $context authenticated, csrf_valid, permissions, actor, correlation_id
     * @return array{status:int,body:array<string,mixed>}
     */
    public function handle(string $method, array $query, array $input, array $context): array
    {
        try {
            if (!($context['authenticated'] ?? false)) {
                return $this->error(401, 'AUTHENTICATION_REQUIRED', 'Please sign in again.');
            }
            $method = strtoupper($method);
            if (!in_array($method, ['GET', 'POST'], true)) {
                return $this->error(405, 'METHOD_NOT_ALLOWED', 'Use GET or POST for this endpoint.');
            }

            if ($method === 'GET') {
                if (!$this->hasPermission($context)) return $this->denied();
                $action = trim((string) ($query['action'] ?? 'overview'));
                return $this->success($this->read($action, $query));
            }

            // CSRF first: a forged request is refused before anything else is looked at.
            if (!($context['csrf_valid'] ?? false)) {
                return $this->error(403, 'CSRF_INVALID', 'Your security token is invalid or expired. Reload the page and try again.');
            }
            $action = trim((string) ($input['action'] ?? ''));
            if (!array_key_exists($action, self::WRITES)) {
                return $this->error(404, 'UNKNOWN_ACTION', 'Unknown Academic Terms action.');
            }
            $correlationId = trim((string) ($context['correlation_id'] ?? ''));
            try {
                CatalogCorrelationId::assertValid($correlationId);
            } catch (InvalidArgumentException $e) {
                return $this->error(422, 'INVALID_CORRELATION_ID', 'The request is missing its request id. Reload the page and try again.');
            }
            $actor = $context['actor'] ?? null;
            if (!is_array($actor)) return $this->denied();
            // Server-side permissions only: whatever the browser sent is replaced.
            $actor['permissions'] = $this->hasPermission($context) ? [self::PERMISSION] : [];

            $response = $this->mutate($action, $input, $correlationId, $actor);
            return $this->success($response['result'], [
                'correlation_id' => $response['correlation_id'],
                'idempotent_replay' => (bool) $response['idempotent_replay'],
            ]);
        } catch (AcademicTermAuthorizationException $e) {
            return $this->denied();
        } catch (AcademicTermNotFoundException $e) {
            return $this->error(404, $e->getMessage(), $this->message($e->getMessage()));
        } catch (AcademicTermValidationException $e) {
            return $this->error(422, $e->getMessage(), $this->message($e->getMessage()), $e->details === [] ? null : $e->details);
        } catch (AcademicTermConflictException $e) {
            return $this->error(409, $e->getMessage(), $this->message($e->getMessage()));
        } catch (CatalogCorrelationConflictException $e) {
            return $this->error(409, 'CORRELATION_ID_CONFLICT', 'This request id was already used for a different change. Reload the page and try again.');
        } catch (InvalidArgumentException $e) {
            return $this->error(422, 'INVALID_REQUEST', 'The request is malformed or incomplete.');
        }
    }

    /** @param array<string,mixed> $query */
    private function read(string $action, array $query): mixed
    {
        return match ($action) {
            'overview' => $this->overview(),
            'term' => $this->termDetails($this->id($query, 'academic_term_id')),
            'opening_readiness' => $this->service->openingReadiness($this->id($query, 'academic_term_id')),
            'closing_readiness' => $this->service->closingReadiness($this->id($query, 'academic_term_id')),
            default => throw new AcademicTermNotFoundException('UNKNOWN_ACTION'),
        };
    }

    /**
     * Everything the tab needs in one read: years, terms, the current AY, and per-row flags the
     * screen uses to lock fields and hide actions. The service still enforces every rule on write;
     * these flags only keep the screen honest (no button for an action that would be refused).
     *
     * @return array<string,mixed>
     */
    private function overview(): array
    {
        $current = $this->service->currentAcademicYearId();
        $terms = array_map(function (array $t): array {
            // J5.39, OR-09: dates lock once any billing or payment exists. Asked only where an edit is
            // still possible (Upcoming, Open); Closed and Archived terms are view-only anyway.
            $t['has_financial_activity'] = in_array($t['status'], ['UPCOMING', 'OPEN'], true)
                ? $this->activityReader->hasFinancialActivity((string) $t['ay_code'], (string) $t['semester_type'])
                : null;
            return $t;
        }, $this->service->terms());

        $years = array_map(function (array $y) use ($terms, $current): array {
            $own = array_values(array_filter($terms, fn(array $t): bool => $t['academic_year_id'] === $y['academic_year_id']));
            $y['is_current'] = $current === $y['academic_year_id'];
            // OR-04 + I4: the label stays editable only while Upcoming and before any billing.
            $y['has_financial_activity'] = (bool) array_filter($own, fn(array $t): bool => $t['has_financial_activity'] === true);
            // J5.16 + OD-7: Completed (every term Closed or Archived) and not the current AY.
            $y['can_archive'] = $y['status'] === 'COMPLETED' && !$y['is_current'];
            return $y;
        }, $this->service->years());

        return ['years' => $years, 'terms' => $terms, 'current_academic_year_id' => $current];
    }

    /** @return array<string,mixed> */
    private function termDetails(int $termId): array
    {
        $term = $this->service->term($termId);
        $history = $this->service->statusHistory($termId);
        $ids = array_values(array_unique(array_filter(array_map(
            fn(array $h): int => (int) $h['actor_user_id'], $history
        ))));
        $names = $this->names($ids);
        foreach ($history as &$row) {
            $id = (int) $row['actor_user_id'];
            $row['actor_name'] = $names[$id] ?? ('User #' . $id);
        }
        unset($row);
        $term['has_financial_activity'] = $this->activityReader->hasFinancialActivity((string) $term['ay_code'], (string) $term['semester_type']);
        return ['term' => $term, 'history' => $history];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function mutate(string $action, array $input, string $correlationId, array $actor): array
    {
        $data = $input['data'] ?? [];
        if (!is_array($data) || ($data !== [] && array_is_list($data))) throw new InvalidArgumentException('INVALID_DATA');
        $idField = self::WRITES[$action];
        $id = $idField === null ? 0 : $this->id($input, $idField);

        return match ($action) {
            'create_year' => $this->service->createYear($correlationId, $data, $actor),
            'update_year' => $this->service->updateYear($id, $correlationId, $data, $actor),
            'archive_year' => $this->service->archiveYear($id, $correlationId, $data, $actor),
            'create_term' => $this->service->createTerm($correlationId, $data, $actor),
            'update_term' => $this->service->updateTerm($id, $correlationId, $data, $actor),
            'open_term' => $this->service->openTerm($id, $correlationId, $data, $actor),
            'close_term' => $this->service->closeTerm($id, $correlationId, $data, $actor),
            'archive_term' => $this->service->archiveTerm($id, $correlationId, $data, $actor),
        };
    }

    /** @param array<string,mixed> $source */
    private function id(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value)) throw new InvalidArgumentException('INVALID_ID');
        return (int) $id;
    }

    /** @param list<int> $ids @return array<int,string> */
    private function names(array $ids): array
    {
        if ($ids === [] || $this->userNames === null) return [];
        try {
            return ($this->userNames)($ids);
        } catch (Throwable $e) {
            // Names are a convenience; history still shows the user id.
            error_log('Academic Terms: user names unavailable: ' . get_class($e));
            return [];
        }
    }

    /** @param array<string,mixed> $context */
    private function hasPermission(array $context): bool
    {
        $permissions = $context['permissions'] ?? [];
        return is_array($permissions) && in_array(self::PERMISSION, $permissions, true);
    }

    private function message(string $code): string
    {
        return self::MESSAGES[$code] ?? 'The request could not be completed.';
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function denied(): array
    {
        return $this->error(403, 'ACADEMIC_TERM_MANAGE_REQUIRED', 'You do not have permission to manage academic terms.');
    }

    /** @param array<string,mixed>|null $meta @return array{status:int,body:array<string,mixed>} */
    private function success(mixed $data, ?array $meta = null): array
    {
        $body = ['ok' => true, 'data' => $data];
        if ($meta !== null) $body['meta'] = $meta;
        return ['status' => 200, 'body' => $body];
    }

    /** @param array<string,mixed>|null $details @return array{status:int,body:array<string,mixed>} */
    private function error(int $status, string $code, string $message, ?array $details = null): array
    {
        $body = ['ok' => false, 'error' => $code, 'message' => $message];
        if ($details !== null) $body['details'] = $details;
        return ['status' => $status, 'body' => $body];
    }
}
