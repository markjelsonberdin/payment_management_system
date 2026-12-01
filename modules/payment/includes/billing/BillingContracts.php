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

final class PublishedBillingCorrelationId
{
    public static function generate(): string
    {
        $hex=bin2hex(random_bytes(16));
        return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);
    }
}
