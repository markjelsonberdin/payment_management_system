<?php
declare(strict_types=1);

require_once __DIR__ . '/BillingContracts.php';
require_once __DIR__ . '/../AcademicTermService.php';
require_once __DIR__ . '/../PublishedFeeScheduleReader.php';

/**
 * FS-T13a: read-only term mapping shared by Billing's new writer and legacy guards.
 * The canonical legacy billing.semester values 1st, 2nd and Summer map identically
 * to semester_type. Trimmed case-insensitive "1st Semester" / "2nd Semester"
 * labels also map to 1st / 2nd. Academic year maps exactly to ay_code.
 * Unknown pairs retain legacy behaviour. Term rows come only through AcademicTermService;
 * published status comes only through PublishedFeeScheduleReader, never a catalogue query.
 */
final class PublishedBillingTermResolver implements PublishedBillingTermReader
{
    public const LEGACY_MESSAGE = 'This term uses the published fee schedule. Bill it from Fee Setup billing.';

    public function __construct(private readonly AcademicTermService $terms, private readonly PublishedFeeScheduleReader $schedule) {}

    public static function fromPdo(PDO $pdo): self
    {
        require_once __DIR__ . '/../BillingTermActivityReader.php';
        require_once __DIR__ . '/../PaymentTermCloseBlockerReader.php';
        require_once __DIR__ . '/../FeeSchedulePublishedReader.php';
        $outbox = new PaymentAuditOutboxService($pdo, null);
        $terms = new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox,
            new BillingTermActivityReader($pdo), new PaymentTermCloseBlockerReader($pdo));
        return new self($terms, new FeeSchedulePublishedReader($pdo));
    }

    public function resolve(?int $academicTermId, ?string $academicYear = null, ?string $semester = null): ?array
    {
        try { return $this->readTerm($academicTermId,$academicYear,$semester); }
        catch (PublishedBillingException $e) { throw $e; }
        catch (Throwable $e) { throw self::unavailable(); }
    }

    private function readTerm(?int $academicTermId, ?string $academicYear, ?string $semester): ?array
    {
        if ($academicTermId !== null) {
            if ($academicTermId < 1) throw new PublishedBillingException('INVALID_TERM_ID', 'Choose a valid academic term.');
            try { $term = $this->terms->term($academicTermId); }
            catch (AcademicTermNotFoundException $e) { throw new PublishedBillingException('TERM_NOT_FOUND', 'The academic term was not found.'); }
        } else {
            $key = strtolower(trim((string) $semester));
            $sem = ['1st'=>'1st', '1st semester'=>'1st', '2nd'=>'2nd', '2nd semester'=>'2nd', 'summer'=>'Summer'][$key] ?? null;
            if ($sem === null || $academicYear === null) return null;
            $term = null;
            foreach ($this->terms->terms() as $candidate) {
                if ($candidate['ay_code'] === trim($academicYear) && $candidate['semester_type'] === $sem) {
                    $term = $candidate;
                    break;
                }
            }
            if ($term === null) return null;
        }
        try { $published = $this->schedule->publishedSchedule((int) $term['academic_term_id']); }
        catch (PublishedFeeScheduleException $e) {
            throw new PublishedBillingException($e->errorCode, 'The published fee schedule could not be validated. Nothing was saved.');
        }
        return ['term'=>$term, 'has_published_schedule'=>$published['groups'] !== [], 'schedule'=>$published];
    }

    public static function assertLegacyAllowed(PDO $pdo, ?int $termId, ?string $year = null, ?string $semester = null): void
    {
        if (!self::termModuleInstalled($pdo)) return;
        $mapped = self::fromPdo($pdo)->resolve($termId, $year, $semester);
        if ($mapped !== null && $mapped['has_published_schedule']) {
            throw new PublishedBillingException('TERM_USES_PUBLISHED_SCHEDULE', self::LEGACY_MESSAGE);
        }
    }

    public static function assertLegacyBillingAllowed(PDO $pdo, int $billingId): void
    {
        if (!self::termModuleInstalled($pdo)) return;
        try {
            $q=$pdo->prepare('SELECT academic_year,semester FROM billing WHERE billing_id=?');
            $q->execute([$billingId]);$term=$q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { throw self::unavailable(); }
        if($term)self::assertLegacyAllowed($pdo,null,(string)$term['academic_year'],(string)$term['semester']);
    }

    private static function termModuleInstalled(PDO $pdo): bool
    {
        try {
        // Old deployments and isolated legacy fixtures can predate Academic Terms entirely.
        // Absence is an unmappable legacy term; connection failures are never swallowed.
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $installed = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='academic_terms'")->fetchColumn();
        } else {
            $installed = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='academic_terms'")->fetchColumn();
        }
        return $installed !== 0;
        } catch (Throwable $e) { throw self::unavailable(); }
    }

    private static function unavailable(): PublishedBillingException
    {
        return new PublishedBillingException('PUBLISHED_SCHEDULE_UNAVAILABLE','Published fee-schedule status is temporarily unavailable. Nothing was saved.',500);
    }
}
