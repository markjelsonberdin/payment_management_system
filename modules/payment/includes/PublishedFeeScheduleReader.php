<?php

declare(strict_types=1);

/*
 * FS-T11: the PUBLISHED fee schedule read contract (owner: Fee Catalogue and Policy service).
 *
 * Who uses it: Billing and Assessment (FS-T13) reads the prices it charges ONLY through this contract
 * (FS-06; M0 BOUNDARY_VIOLATIONS V-10). Billing must never query fee_group_versions, fee_breakdown_lines,
 * or the scope tables directly.
 *
 * Service boundary (ADR-001, M0 EXTRACTION_PLAN "Where FS-T11 fits"):
 *   - Today: this PHP interface plus an in-process implementation (FeeSchedulePublishedReader).
 *   - After the Fee Catalogue service is extracted: an HTTP client implements THIS SAME interface and calls
 *     GET /internal/v1/terms/{termId}/published-fee-schedule. The returned shape is identical, so Billing code
 *     does not change and the same contract tests run against both implementations.
 *
 * Contract rules (FS-T1 section 8, FS-T11 row; FS-02; OD-9; CLAUDE.md section 7):
 *   1. Only ACTIVE group versions of the requested term are returned. Draft, Superseded, and Archived
 *      versions are never returned.
 *   2. Names are the snapshots frozen at activation (OD-9). A later rename in the catalogue does not change them.
 *   3. A breakdown archived in the catalogue AFTER activation is still returned: archiving affects new Drafts
 *      only (FS-01 rule 3). Activation already refuses archived breakdowns.
 *   4. Money is never a float. Every amount is an exact DECIMAL string with two decimals ("1250.50") plus the
 *      same value as integer centavos (125050). Totals are summed in integer centavos.
 *   5. Read-only. The reader never writes. The whole schedule is read in ONE SQL statement, so it is
 *      consistent at any isolation level (no half-activated version is ever seen).
 *   6. Fail closed. If stored data breaks an invariant (missing snapshot, bad amount, a narrowed scope with no
 *      values), the reader throws PUBLISHED_SCHEDULE_INVALID instead of returning a partial schedule. A caller
 *      that cannot read the schedule must not bill (assessment fails closed; FS-02 rule 6 keeps old snapshots).
 *   7. The term is returned for any status. Whether billing may happen (Open term only, OR-15) is the
 *      caller's rule, not this reader's.
 *
 * Returned shape (contract version 'fee-schedule.published.v1'):
 * [
 *   'contract' => 'fee-schedule.published.v1',
 *   'term' => ['academic_term_id' => int, 'ay_code' => string, 'semester_type' => string, 'term_name' => string,
 *              'status' => 'UPCOMING'|'OPEN'|'CLOSED'|'ARCHIVED', 'start_date' => 'YYYY-MM-DD', 'end_date' => 'YYYY-MM-DD'],
 *   'groups' => [[                                     // ordered by allocation_priority (NULL last), then group id
 *       'fee_group_version_id' => int, 'version_no' => int, 'activated_at' => 'YYYY-MM-DD HH:MM:SS',
 *       'fee_catalog_group_id' => int, 'group_code' => string, 'category_code' => 'ACADEMIC'|'NON_ACADEMIC',
 *       'group_name' => string,                         // activation snapshot
 *       'allocation_priority' => ?int,                  // CURRENT catalogue value (FS-05); NULL until set. Billing snapshots it.
 *       'excluded_from_enrollment_priority' => bool,    // CURRENT catalogue value (FS-09 rule 10). Billing snapshots it.
 *       'billing_basis' => 'FIXED'|'PER_UNIT',          // CURRENT catalogue value (H-4). Billing defers PER_UNIT as UNITS_UNAVAILABLE.
 *       'applies_to_all_programs' => bool, 'programs' => list<string>,         // programs empty when all
 *       'applies_to_all_year_levels' => bool, 'year_levels' => list<string>,   // year levels empty when all
 *       'total_amount' => string, 'total_centavos' => int,
 *       'lines' => [[                                   // ordered by line_order (1..n)
 *           'fee_breakdown_line_id' => int, 'fee_id' => int, 'fee_code' => ?string,
 *           'breakdown_name' => string,                 // activation snapshot
 *           'amount' => string, 'amount_centavos' => int, 'behavior' => 'Standard'|'One-Time', 'line_order' => int,
 *           'programs' => ?list<string>,                // NULL = same as the group; a list = narrowed (J2)
 *           'year_levels' => ?list<string>,             // NULL = same as the group; a list = narrowed (J2)
 *       ], ...],
 *   ], ...],
 *   'total_amount' => string, 'total_centavos' => int,  // sum of all lines; for display and reconciliation only.
 *                                                       // A student's charge depends on applicability.
 * ]
 */

interface PublishedFeeScheduleReader
{
    public const CONTRACT_VERSION = 'fee-schedule.published.v1';

    /**
     * The Active (published) fee schedule of one academic term.
     *
     * @throws PublishedFeeScheduleException INVALID_TERM_ID, TERM_NOT_FOUND, PUBLISHED_SCHEDULE_INVALID
     * @return array<string,mixed> see the shape above
     */
    public function publishedSchedule(int $academicTermId): array;
}

/** Contract errors. The code is stable and part of the contract; the message is plain English for logs. */
final class PublishedFeeScheduleException extends RuntimeException
{
    public const INVALID_TERM_ID = 'INVALID_TERM_ID';
    public const TERM_NOT_FOUND = 'TERM_NOT_FOUND';
    public const PUBLISHED_SCHEDULE_INVALID = 'PUBLISHED_SCHEDULE_INVALID';

    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
