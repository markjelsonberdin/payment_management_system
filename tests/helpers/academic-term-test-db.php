<?php

declare(strict_types=1);

/*
 * FS-T4b shared helpers for the isolated academic-term test database.
 *
 * Only `pms_payment_db_test` on localhost is accepted. Every helper re-checks the connected
 * database, so a wrong DSN can never reach the dev database (`pms_payment_db`) or production.
 * Connection settings come from ACADEMIC_TERM_TEST_HOST, _PORT, _USER, _PASS.
 */

const ACADEMIC_TERM_TEST_DB = 'pms_payment_db_test';

/** Production session sql_mode (HostForge, owner-captured 2026-11-13). Test runs use it by default. */
const ACADEMIC_TERM_PRODUCTION_SQL_MODE = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

/** The sql_mode for test sessions: production by default; ACADEMIC_TERM_TEST_SQL_MODE=SERVER keeps the server default. */
function academicTestSqlMode(): ?string
{
    $mode = getenv('ACADEMIC_TERM_TEST_SQL_MODE');
    if ($mode === false || $mode === '') return ACADEMIC_TERM_PRODUCTION_SQL_MODE;
    return strtoupper($mode) === 'SERVER' ? null : $mode;
}

/** Payment session time zone (owner decision 2026-11-13): Asia/Manila, no DST, same as db_connect.php. */
const ACADEMIC_TERM_SESSION_TIME_ZONE = '+08:00';

/** Every test connection: production sql_mode (unless SERVER) and the Payment time zone. */
function academicTestApplySession(PDO $pdo): void
{
    $mode = academicTestSqlMode();
    if ($mode !== null) $pdo->prepare('SET SESSION sql_mode = ?')->execute([$mode]);
    $pdo->prepare('SET SESSION time_zone = ?')->execute([ACADEMIC_TERM_SESSION_TIME_ZONE]);
}

if (!defined('ROOT_PATH')) define('ROOT_PATH', dirname(__DIR__, 2));
require_once ROOT_PATH . '/modules/payment/includes/AcademicTermService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingTermActivityReader.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentTermCloseBlockerReader.php';

/** @return array{host:string,port:string,user:string,pass:string} */
function academicTestServer(): array
{
    $host = (string) (getenv('ACADEMIC_TERM_TEST_HOST') ?: '127.0.0.1');
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('REFUSED: ACADEMIC_TERM_TEST_HOST must be localhost.');
    }
    return [
        'host' => $host,
        'port' => (string) (getenv('ACADEMIC_TERM_TEST_PORT') ?: '3306'),
        'user' => (string) (getenv('ACADEMIC_TERM_TEST_USER') ?: 'root'),
        'pass' => (string) (getenv('ACADEMIC_TERM_TEST_PASS') ?: ''),
    ];
}

/** @return array<int,mixed> */
function academicTestPdoOptions(): array
{
    return [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false];
}

/** Connect to pms_payment_db_test and refuse anything else. */
function academicTestPdo(): PDO
{
    $s = academicTestServer();
    $pdo = new PDO("mysql:host={$s['host']};port={$s['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4',
        $s['user'], $s['pass'], academicTestPdoOptions());
    academicTestAssertTarget($pdo);
    academicTestApplySession($pdo);
    return $pdo;
}

function academicTestAssertTarget(PDO $pdo): void
{
    $row = $pdo->query('SELECT DATABASE() AS db, USER() AS session_user')->fetch();
    $host = substr((string) $row['session_user'], strrpos((string) $row['session_user'], '@') + 1);
    if ($row['db'] !== ACADEMIC_TERM_TEST_DB || !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException("REFUSED: connected to {$row['db']} as {$row['session_user']}; only " . ACADEMIC_TERM_TEST_DB . ' from localhost is allowed.');
    }
}

function academicTestService(PDO $pdo): AcademicTermService
{
    $outbox = new PaymentAuditOutboxService($pdo, null);
    return new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox,
        new BillingTermActivityReader($pdo), new PaymentTermCloseBlockerReader($pdo));
}

/** @return array<string,mixed> */
function academicTestAdmin(int $userId = 990201): array
{
    return ['user_id' => $userId, 'user_name' => 'FS-T4b Test Admin ' . $userId, 'role_key' => 'accounting_admin',
        'permissions' => ['academic_term.manage'], 'ip_address' => '127.0.0.1', 'user_agent' => 'FS-T4b concurrency'];
}

/**
 * Empty the term module, the fee catalogue and schedule tables (migration B, when present), and the audit
 * outbox of the TEST database only. Children first, because every FK is RESTRICT. Only catalogue rows of
 * `fees` are removed. Versions reference each other (source, superseded_by), so the links are cleared
 * first by marking every version Archived (the one state the CHECKs allow without those links).
 * Foreign key checks stay on.
 */
function academicTestReset(PDO $pdo): void
{
    academicTestAssertTarget($pdo);
    $hasCatalogue = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'fee_group_versions'")->fetchColumn() === 1;
    if ($hasCatalogue) {
        $pdo->exec('DELETE FROM fee_breakdown_line_scopes');
        $pdo->exec('DELETE FROM fee_group_version_scopes');
        $pdo->exec('DELETE FROM fee_breakdown_lines');
        $pdo->exec("UPDATE fee_group_versions SET status = 'Archived', archived_at = NOW(), archived_by = 1,
            archive_reason = 'test reset', superseded_by_version_id = NULL, source_kind = 'NEW', source_version_id = NULL");
        $pdo->exec('DELETE FROM fee_group_versions');
        $pdo->exec('DELETE FROM fees WHERE fee_catalog_group_id IS NOT NULL');
        $pdo->exec('DELETE FROM fee_catalog_groups');
        $pdo->exec('DELETE FROM fee_program_codes');
    }
    $pdo->exec('DELETE FROM academic_term_status_history');
    $pdo->exec('DELETE FROM academic_terms');
    $pdo->exec('DELETE FROM academic_years');
    $pdo->exec('DELETE FROM payment_audit_outbox');
}
