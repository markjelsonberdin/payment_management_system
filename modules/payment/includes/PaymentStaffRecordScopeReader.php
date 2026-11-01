<?php
declare(strict_types=1);

/** Trusted server-side reader for an approved staff-to-record assignment source. */
interface PaymentStaffRecordScopeReader
{
    public function allows(int $actorId, string $role, string $capability, string $objectType, int $objectId): bool;
}
