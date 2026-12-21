<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-03 & P1-07) TDD Regression Suite:
 * - P1-03: Local multi-container `docker-compose.yml` matching HostForge runtime
 *   (MariaDB 11.8.8 with innodb_snapshot_isolation=ON & +08:00, web-gateway, svc-notification,
 *   svc-fee-catalogue, svc-ocr-worker, outbox-worker, internal bridge network, ZERO Redis/RabbitMQ)
 * - P1-07: D-4 Least-Privilege DB Credential Templates
 *   - Fixes stale table names in `database/migrations/d4-least-privilege-db-users.sql`
 *   - Verifies complete 10-service ADR-001 template `database/migrations/d4-ten-service-db-users.sql`
 *     covering all 10 runtime/deploy accounts with ZERO DDL (DROP/ALTER/CREATE/TRIGGER) on runtime users
 *   - Cross-checks every granted table name against verified Phase 0 schema dumps (`110` tables)
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p1InfraAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// ============================================================================
// 1. P1-03: docker-compose.yml
// ============================================================================
$composePath = $root . '/docker-compose.yml';
p1InfraAssert(is_file($composePath), 'docker-compose.yml exists at repository root');
if (is_file($composePath)) {
    $compose = (string) file_get_contents($composePath);
    p1InfraAssert(str_contains($compose, 'mariadb:11.8.8'), 'docker-compose.yml pins mariadb:11.8.8');
    p1InfraAssert(str_contains($compose, 'innodb-snapshot-isolation=ON'), 'MariaDB enables --innodb-snapshot-isolation=ON');
    p1InfraAssert(str_contains($compose, 'default-time-zone=+08:00'), 'MariaDB pins Asia/Manila +08:00 timezone');
    foreach (['web-gateway:', 'svc-notification:', 'svc-fee-catalogue:', 'svc-ocr-worker:', 'outbox-worker:'] as $svc) {
        p1InfraAssert(str_contains($compose, $svc), "docker-compose.yml defines service {$svc}");
    }
    p1InfraAssert(str_contains($compose, 'scripts/outbox-worker.php') && str_contains($compose, '--daemon'), 'outbox-worker runs scripts/outbox-worker.php --daemon');
    p1InfraAssert(str_contains($compose, 'sms2-internal:'), 'docker-compose.yml defines internal bridge network sms2-internal');
    p1InfraAssert(is_file($root . '/database/pms_core_schema.sql') && str_contains($compose, './database/pms_core_schema.sql'), 'docker-compose.yml mounts existing database/pms_core_schema.sql');
    p1InfraAssert(is_file($root . '/modules/payment/database/staging_payment_schema.sql') && str_contains($compose, './modules/payment/database/staging_payment_schema.sql'), 'docker-compose.yml mounts existing staging_payment_schema.sql');
    p1InfraAssert(!preg_match('/^\s*(redis|rabbitmq|kafka|memcached)\s*:/im', $compose), 'docker-compose.yml contains ZERO Redis/RabbitMQ/Kafka brokers');

    $initShPath = $root . '/docker/mariadb/init/01-init-dbs.sh';
    $initSh = is_file($initShPath) ? (string) file_get_contents($initShPath) : '';
    p1InfraAssert(
        is_file($initShPath) && str_contains($initSh, 'pms_core_db') && str_contains($initSh, 'payment_db'),
        'docker/mariadb/init/01-init-dbs.sh initializes both pms_core_db and payment_db'
    );

    // Every microservice Dockerfile enables AllowOverride All so .htaccess routes /internal/v1/* to index.php
    $dockerfiles = glob($root . '/services/*/Dockerfile') ?: [];
    $missingAllowOverride = [];
    foreach ($dockerfiles as $df) {
        $dfSrc = (string) file_get_contents($df);
        if (!str_contains($dfSrc, 'AllowOverride All')) {
            $missingAllowOverride[] = basename(dirname($df));
        }
    }
    p1InfraAssert(
        count($dockerfiles) >= 11 && $missingAllowOverride === [],
        'All ' . count($dockerfiles) . ' microservice Dockerfiles enable Apache AllowOverride All (' . implode(', ', $missingAllowOverride) . ')'
    );
}

// ============================================================================
// 2. P1-07: Legacy d4-least-privilege-db-users.sql stale table bugfix
// ============================================================================
$legacyD4Path = $root . '/database/migrations/d4-least-privilege-db-users.sql';
$legacyD4 = is_file($legacyD4Path) ? (string) file_get_contents($legacyD4Path) : '';
foreach (['fee_group_version_programs', 'fee_group_version_year_levels', 'fee_breakdown_line_programs', 'fee_breakdown_line_year_levels'] as $stale) {
    p1InfraAssert(!str_contains($legacyD4, $stale), "d4-least-privilege-db-users.sql removes stale table {$stale}");
}
p1InfraAssert(str_contains($legacyD4, 'fee_group_version_scopes') && str_contains($legacyD4, 'fee_breakdown_line_scopes'), 'd4-least-privilege-db-users.sql grants real scope tables');

// ============================================================================
// 3. P1-07: Complete 10-service ADR-001 template d4-ten-service-db-users.sql
// ============================================================================
$tenSvcPath = $root . '/database/migrations/d4-ten-service-db-users.sql';
p1InfraAssert(is_file($tenSvcPath), 'database/migrations/d4-ten-service-db-users.sql exists');
if (is_file($tenSvcPath)) {
    $tenSql = (string) file_get_contents($tenSvcPath);

    $expectedUsers = [
        'svc_deploy_ddl',
        'svc_identity',
        'svc_fee_catalogue',
        'svc_financial_core',
        'svc_cashier',
        'svc_gateway',
        'svc_evidence',
        'svc_notification',
        'svc_reporting',
        'svc_audit',
    ];
    foreach ($expectedUsers as $u) {
        p1InfraAssert(str_contains($tenSql, "'{$u}'@'%'"), "Defines DB account '{$u}'@'%'");
    }

    // Verify ZERO runtime accounts receive DDL privileges (CREATE/ALTER/DROP/TRIGGER)
    $ddlLeakLines = [];
    foreach (preg_split('/\R/', $tenSql) as $line) {
        if (preg_match('/^\s*GRANT\s+(.+?)\s+ON\s+.+\s+TO\s+\'([^\']+)\'@/i', $line, $m)) {
            $privs = strtoupper($m[1]);
            $grantee = $m[2];
            if ($grantee !== 'svc_deploy_ddl' && preg_match('/\b(CREATE|ALTER|DROP|TRIGGER|SUPER|GRANT OPTION|ALL PRIVILEGES)\b/', $privs)) {
                $ddlLeakLines[] = "{$grantee}: {$privs}";
            }
        }
    }
    p1InfraAssert($ddlLeakLines === [], 'Zero DDL or SUPER privileges granted to any runtime service account (' . implode('; ', $ddlLeakLines) . ')');

    // Cross-check every table referenced in d4-ten-service-db-users.sql against actual Core + Payment schema dumps
    $coreDump = (string) file_get_contents($root . '/database/pms_core_schema.sql');
    $payDump = (string) file_get_contents($root . '/modules/payment/database/staging_payment_schema.sql');
    preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`([^`]+)`/i', $coreDump, $cm);
    preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`([^`]+)`/i', $payDump, $pm);
    $knownCore = array_flip($cm[1] ?? []);
    $knownPay = array_flip($pm[1] ?? []);
    p1InfraAssert(count($knownCore) >= 13, 'Core schema dump contains at least 13 verified tables (' . count($knownCore) . ' found)');
    p1InfraAssert(count($knownPay) >= 97, 'Payment schema dump contains at least 97 verified tables (' . count($knownPay) . ' found)');

    preg_match_all('/ON\s+`(pms_core_db|payment_db)`\.`([^`]+)`/i', $tenSql, $gm, PREG_SET_ORDER);
    $unknownTables = [];
    $coveredCore = [];
    $coveredPay = [];
    foreach ($gm as $match) {
        $db = $match[1];
        $tbl = $match[2];
        if ($db === 'pms_core_db') {
            if (!isset($knownCore[$tbl])) {
                $unknownTables[] = "{$db}.{$tbl}";
            } else {
                $coveredCore[$tbl] = true;
            }
        } else {
            if (!isset($knownPay[$tbl])) {
                $unknownTables[] = "{$db}.{$tbl}";
            } else {
                $coveredPay[$tbl] = true;
            }
        }
    }
    p1InfraAssert($unknownTables === [], 'Every granted table in d4-ten-service-db-users.sql exists in verified schemas (' . implode(', ', $unknownTables) . ')');
    p1InfraAssert(count($coveredCore) === count($knownCore), 'All ' . count($knownCore) . ' verified pms_core_db tables are mapped (' . count($coveredCore) . ' covered)');
    // Retired 3 legacy fee_billing_* tables are read-only archive (covered by svc_reporting SELECT or archived) -> require all 97 covered
    p1InfraAssert(count($coveredPay) === count($knownPay), 'All ' . count($knownPay) . ' verified payment_db tables are mapped (' . count($coveredPay) . ' covered)');

    // Reporting user MUST be strictly SELECT-only
    $reportingWriteLeaks = [];
    foreach (preg_split('/\R/', $tenSql) as $line) {
        if (preg_match('/^\s*GRANT\s+(.+?)\s+ON\s+.+\s+TO\s+\'svc_reporting\'@/i', $line, $m)) {
            if (preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', $m[1])) {
                $reportingWriteLeaks[] = trim($m[1]);
            }
        }
    }
    p1InfraAssert($reportingWriteLeaks === [], 'svc_reporting has strictly SELECT-only privileges');

    // Payment Ledger (`payments`, `payment_allocations`, `payment_posting_keys`) writes belong ONLY to svc_financial_core (V-01!)
    $v01Leaks = [];
    foreach (preg_split('/\R/', $tenSql) as $line) {
        if (preg_match('/^\s*GRANT\s+(.+?)\s+ON\s+`payment_db`\.`(payments|payment_allocations|payment_posting_keys)`\s+TO\s+\'([^\']+)\'@/i', $line, $m)) {
            if ($m[3] !== 'svc_financial_core' && $m[3] !== 'svc_deploy_ddl' && preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', $m[1])) {
                $v01Leaks[] = "{$m[3]} on {$m[2]}";
            }
        }
    }
    p1InfraAssert($v01Leaks === [], 'V-01 DB-level enforcement: only svc_financial_core can write to payments/payment_allocations/payment_posting_keys');
}

echo "\nPhase 1 (P1-03/P1-07) Docker Compose & D-4 Grants Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
