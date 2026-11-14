<?php

declare(strict_types=1);

/*
 * FS-T7 (FS-T1 Rev 4, section 6.3.1): where valid applicability values come from.
 *
 * One interface, two sources. Until the Registrar connection exists (DEF-11), the admin program code
 * list (fee_program_codes, maintained by accounting_admin through fee.manage, OD-11) is the source.
 * When Registrar is connected, a Registrar-backed provider replaces this one; Fee Setup code does
 * not change. Same method names and value format as SchoolSalesApplicabilityScopeProvider.
 */
interface FeeApplicabilityScopeProvider
{
    /** Program code exactly as stored: UPPER(TRIM(code)), non-empty, no spaces, Active in the list. */
    public function isCanonicalProgram(string $programCode): bool;

    /** Year level is one of the fixed strings '1', '2', '3', '4' (same set as the Registrar provider). */
    public function isCanonicalYearLevel(string $yearLevel): bool;
}

/** Reads the admin program code list in the Payment database. Read only. */
final class AdminProgramListScopeProvider implements FeeApplicabilityScopeProvider
{
    public const YEAR_LEVELS = ['1', '2', '3', '4'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function isCanonicalProgram(string $programCode): bool
    {
        // The value must already be in canonical form; a lowercase or padded value is not normalised.
        if ($programCode === '' || $programCode !== strtoupper(trim($programCode)) || str_contains($programCode, ' ')) return false;
        $stmt = $this->pdo->prepare("SELECT 1 FROM fee_program_codes WHERE program_code = ? AND BINARY program_code = BINARY ? AND status = 'Active'");
        $stmt->execute([$programCode, $programCode]);
        return $stmt->fetchColumn() !== false;
    }

    public function isCanonicalYearLevel(string $yearLevel): bool
    {
        return in_array($yearLevel, self::YEAR_LEVELS, true);
    }
}
