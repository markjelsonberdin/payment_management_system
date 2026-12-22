<?php
declare(strict_types=1);

/** FS-T13a; Billing & Assessment. Stable, user-safe refusal at the API boundary. */
final class PublishedBillingException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}

interface PublishedBillingTermReader
{
    /** @return array<string,mixed>|null */
    public function resolve(?int $academicTermId, ?string $academicYear = null, ?string $semester = null): ?array;
}

/** Internal Billing participant only. Financial SQL/transaction ownership stays in the writer. */
interface PublishedBillingWorkflowParticipant
{
    /** Called AFTER canonical billing/items locks, BEFORE any financial mutation. */
    public function validateAndClaim(array $preview, ?array $billing, array $items): void;
    /** Same Payment PDO transaction; called on ADDED and NO_CHANGE before commit. */
    public function persistOutcome(array $result): void;
}

/** FT-2: one alias rule for term mapping and legacy billing reuse. */
final class PublishedBillingSemester
{
    private const ALIASES = ['1st'=>'1st', '1st semester'=>'1st', '2nd'=>'2nd', '2nd semester'=>'2nd', 'summer'=>'Summer'];

    public static function canonical(?string $value): ?string
    {
        return self::ALIASES[strtolower(trim((string)$value))] ?? null;
    }

    public static function aliases(string $semester): array
    {
        $canonical = self::canonical($semester);
        return array_keys(array_filter(self::ALIASES, static fn(string $value): bool => $value === $canonical));
    }
}

final class PublishedBillingCorrelationId
{
    public static function generate(): string
    {
        $hex=bin2hex(random_bytes(16));
        return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);
    }
}
