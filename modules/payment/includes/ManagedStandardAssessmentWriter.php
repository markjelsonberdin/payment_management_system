<?php
declare(strict_types=1);
require_once __DIR__ . '/ManagedStandardAssessmentService.php';
require_once __DIR__ . '/billing/PublishedBillingTermResolver.php';

final class ManagedAssessmentCommitException extends RuntimeException {
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null) { parent::__construct($message, 0, $previous); }
}

/**
 * Legacy transactional writer — RETIRED (Phase 2C / S0-3 / V-10).
 * All billing writes flow exclusively through PublishedScheduleBillingWriter + ReadyBillingService.
 */
final class ManagedStandardAssessmentWriter
{
    public function __construct(private readonly PDO $pdo, private readonly ManagedStandardAssessmentService $assessment) {}

    /** @param list<int|string> $selection @return array<string,mixed> */
    public function commitStudentAssessment(BillingStudentContext $context, array $selection, int $actorId, bool $manageTransaction = true): array
    {
        throw new ManagedAssessmentCommitException('LEGACY_BILLING_RETIRED', 'Legacy assessment writer is retired. Use the canonical Ready to bill workspace.', 409);
    }
}
