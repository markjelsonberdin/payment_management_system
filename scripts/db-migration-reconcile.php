<?php
declare(strict_types=1);

/**
 * Phase 3 (Database Migration Foundation): Read-Only Profiling, Anomaly Audit & Parity CLI.
 *
 * Usage:
 *   php scripts/db-migration-reconcile.php --mode=profile [--output=baseline.json]
 *   php scripts/db-migration-reconcile.php --mode=audit
 *   php scripts/db-migration-reconcile.php --mode=compare --before=before.json --after=after.json
 *
 * Strictly read-only: NEVER runs DDL or mutates any database row.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/database/migration-foundation/FinancialControlTotals.php';
require_once $root . '/database/migration-foundation/LegacyAnomalyAuditor.php';

$opts = getopt('', ['mode:', 'output:', 'before:', 'after:']);
$mode = strtolower(trim((string) ($opts['mode'] ?? '')));

if ($mode === 'compare') {
    $beforePath = (string) ($opts['before'] ?? '');
    $afterPath = (string) ($opts['after'] ?? '');
    if (!is_file($beforePath) || !is_file($afterPath)) {
        fwrite(STDERR, "ERROR: --before and --after JSON snapshot files are required for --mode=compare.\n");
        exit(2);
    }
    $before = json_decode((string) file_get_contents($beforePath), true, 16, JSON_THROW_ON_ERROR);
    $after = json_decode((string) file_get_contents($afterPath), true, 16, JSON_THROW_ON_ERROR);
    $res = FinancialControlTotals::compareSnapshots($before, $after);
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($res['parity_passed'] ? 0 : 1);
}

if (!in_array($mode, ['profile', 'audit'], true)) {
    fwrite(STDERR, "Usage: php scripts/db-migration-reconcile.php --mode=profile|audit|compare\n");
    exit(2);
}

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/modules/payment/database/db_connect.php';

$corePdo = db();
global $pdo;
$paymentPdo = $pdo;

if (!($corePdo instanceof PDO) || !($paymentPdo instanceof PDO)) {
    fwrite(STDERR, "ERROR: Core and Payment PDO connections are required.\n");
    exit(2);
}

if ($mode === 'profile') {
    $snapshot = (new FinancialControlTotals($corePdo, $paymentPdo))->capture();
    $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (!empty($opts['output']) && is_string($opts['output'])) {
        file_put_contents($opts['output'], $json);
    }
    echo $json;
    exit(0);
}

$audit = (new LegacyAnomalyAuditor($paymentPdo))->audit();
echo json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($audit['has_blockers'] ? 1 : 0);
