<?php

declare(strict_types=1);

require_once __DIR__ . '/AcademicTermContracts.php';

/**
 * Billing-side, read-only implementation of TermActivityReader (owner-approved for FS-T4, I4).
 *
 * A term has financial activity when any billing row has the same AY code and semester, in any
 * status. Billing has no term id until migration C, so the AY code + semester pair is the link.
 * When true, the term's dates, AY, semester, and its AY label are locked (J5.39, OR-09, I4).
 */
final class BillingTermActivityReader implements TermActivityReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function hasFinancialActivity(string $ayCode, string $semesterType): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM billing WHERE TRIM(academic_year) = ? AND semester = ? LIMIT 1');
        $stmt->execute([$ayCode, $semesterType]);
        return $stmt->fetchColumn() !== false;
    }
}
