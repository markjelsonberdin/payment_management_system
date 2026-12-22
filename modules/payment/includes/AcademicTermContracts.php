<?php

declare(strict_types=1);

/*
 * Read-only contracts consumed by the Academic Year & Term module (FS-06).
 * Implementations live with the owning module: BillingTermActivityReader (Billing side) and
 * PaymentTermCloseBlockerReader (Payment side). Implementations must never write.
 */

/** Does a term have any financial record (J5.39, OR-09)? */
interface TermActivityReader
{
    public function hasFinancialActivity(string $ayCode, string $semesterType): bool;
}

/** Critical unfinished operations that block closing a term (J5.24-J5.26). */
interface TermCloseBlockerReader
{
    /**
     * Returns an empty list when nothing blocks the close. Each blocker names its records.
     *
     * @param array{academic_term_id:int|string,ay_code:string,semester_type:string,start_date:string,end_date:string} $term
     * @return list<array{code:string,count:int,message:string,items:list<array<string,mixed>>,items_truncated:bool}>
     */
    public function closeBlockers(array $term): array;
}

/**
 * FS-T8 (OR-12, OR-15): when an Upcoming term that was never opened is archived, its Draft fee
 * schedules are archived with it. Implemented by the Fee Schedule Versions module and called inside
 * the term service's own transaction (lock order: calendar, term, group, version).
 */
interface TermDraftArchiver
{
    /** Archives every Draft version of the term; returns how many were archived. Must not commit. */
    public function archiveDraftsOfTerm(int $academicTermId, int $actorUserId, string $reason): int;
}
