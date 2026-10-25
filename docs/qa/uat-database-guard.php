<?php
declare(strict_types=1);

require_once __DIR__ . '/uat-database-guard-lib.php';

$arguments = array_slice($argv, 1);
$credentialFile = null;
if (($arguments[0] ?? '') !== '--verify'
    || !in_array(count($arguments), [1, 3], true)
    || (count($arguments) === 3 && $arguments[1] !== '--credential-file')
    || (count($arguments) === 3 && trim((string) $arguments[2]) === '')) {
    fwrite(STDERR, "Usage: php uat-database-guard.php --verify [--credential-file <private-path>]\n");
    exit(2);
}
if (count($arguments) === 3) {
    $credentialFile = (string) $arguments[2];
}

$repoRoot = dirname(__DIR__, 2);
require_once $repoRoot . '/config/database.php';

$source = [
    'host' => DB_HOST,
    'port' => DB_PORT,
    'database' => DB_NAME,
    'user' => DB_USER,
    'password' => DB_PASS,
];
if (!sms2UatSourceConfigurationIsAllowed($source)) {
    fwrite(STDERR, "UAT database guard failed: source connection is not the expected local root configuration.\n");
    exit(4);
}

$hostname = (string) getenv('COMPUTERNAME');
if ($hostname === '') {
    fwrite(STDERR, "UAT database guard failed: local machine identity is unavailable.\n");
    exit(5);
}

$verified = [];
foreach (['sms2_core_test', 'payment_history_test'] as $database) {
    $identity = sms2UatReadVerifiedIdentity(static function () use ($database): array {
        $pdo = new PDO(
            'mysql:host=127.0.0.1;port=3307;dbname=' . $database . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $row = $pdo->query('SELECT DATABASE() AS database_name, @@hostname AS server_hostname, @@port AS server_port')->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? [
            'database' => (string) ($row['database_name'] ?? ''),
            'hostname' => (string) ($row['server_hostname'] ?? ''),
            'port' => (int) ($row['server_port'] ?? 0),
        ] : [];
    }, $database, $hostname);

    if ($identity === null) {
        fwrite(STDERR, "UAT database guard failed: a local test schema identity could not be verified.\n");
        exit(6);
    }
    $verified[] = [
        'database' => $identity['database'],
        'hostname' => $identity['hostname'],
        'port' => $identity['port'],
    ];
}

if ($credentialFile !== null && !sms2UatWriteCredentialFile(DB_PASS, $credentialFile, __DIR__ . '/.local-uat')) {
    fwrite(STDERR, "UAT database guard failed: the private credential handoff could not be written.\n");
    exit(7);
}

// Stdout contains only non-sensitive database identity metadata.
fwrite(STDOUT, json_encode([
    'status' => 'verified',
    'identities' => $verified,
], JSON_THROW_ON_ERROR));
