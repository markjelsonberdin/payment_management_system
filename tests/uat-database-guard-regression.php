<?php
declare(strict_types=1);

require_once __DIR__ . '/../docs/qa/uat-database-guard-lib.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$source = ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'sms2_db', 'user' => 'root', 'password' => ''];
$guardSource = (string) file_get_contents(__DIR__ . '/../docs/qa/uat-database-guard.php');
$check(!str_contains($guardSource, 'password_base64'), 'guard stdout has no encoded credential field');
$check(sms2UatSourceConfigurationIsAllowed($source), 'allows the expected local source connection');
$bad = $source;
$bad['database'] = 'sms2_core_test';
$check(!sms2UatSourceConfigurationIsAllowed($bad), 'rejects a source config that already targets a test schema');
$bad = $source;
$bad['host'] = 'db.example.invalid';
$check(!sms2UatSourceConfigurationIsAllowed($bad), 'rejects a non-local source host');
$bad = $source;
$bad['password'] = null;
$check(!sms2UatSourceConfigurationIsAllowed($bad), 'rejects missing password configuration');
$bad = $source;
$bad['port'] = 3306;
$check(!sms2UatSourceConfigurationIsAllowed($bad), 'rejects an unexpected source port');

$core = ['database' => 'sms2_core_test', 'hostname' => 'DESKTOP-UG7P7SR', 'port' => 3307];
$payment = ['database' => 'payment_history_test', 'hostname' => 'DESKTOP-UG7P7SR', 'port' => 3307];
$check(sms2UatIdentityIsAllowed($core, 'sms2_core_test', 'DESKTOP-UG7P7SR', 3307), 'accepts verified Core test identity');
$check(sms2UatIdentityIsAllowed($payment, 'payment_history_test', 'DESKTOP-UG7P7SR', 3307), 'accepts verified Payment test identity');
$check(!sms2UatIdentityIsAllowed($payment, 'sms2_core_test', 'DESKTOP-UG7P7SR', 3307), 'rejects incorrect Core schema identity');
$check(!sms2UatIdentityIsAllowed($core, 'payment_history_test', 'DESKTOP-UG7P7SR', 3307), 'rejects incorrect Payment schema identity');
$check(!sms2UatIdentityIsAllowed(['database' => 'sms2_db', 'hostname' => 'DESKTOP-UG7P7SR', 'port' => 3307], 'sms2_core_test', 'DESKTOP-UG7P7SR', 3307), 'rejects production Core schema');
$check(!sms2UatIdentityIsAllowed(['database' => 'payment_db', 'hostname' => 'DESKTOP-UG7P7SR', 'port' => 3307], 'payment_history_test', 'DESKTOP-UG7P7SR', 3307), 'rejects production Payment schema');
$check(!sms2UatIdentityIsAllowed($core, 'sms2_core_test', 'REMOTE-DB', 3307), 'rejects an unexpected server hostname');
$wrongPort = $core;
$wrongPort['port'] = 3306;
$check(!sms2UatIdentityIsAllowed($wrongPort, 'sms2_core_test', 'DESKTOP-UG7P7SR', 3307), 'rejects an unexpected server port');
$check(sms2UatReadVerifiedIdentity(static fn(): array => $core, 'sms2_core_test', 'DESKTOP-UG7P7SR') !== null, 'returns verified identity');
$check(sms2UatReadVerifiedIdentity(static function (): never { throw new PDOException('synthetic unavailable connection'); }, 'sms2_core_test', 'DESKTOP-UG7P7SR') === null, 'fails closed on unavailable connection');
$check(sms2UatReadVerifiedIdentity(static fn(): array => ['database' => 'sms2_db', 'hostname' => 'DESKTOP-UG7P7SR', 'port' => 3307], 'sms2_core_test', 'DESKTOP-UG7P7SR') === null, 'fails closed on mismatched selected schema');

$testUatRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms2-uat-credential-' . bin2hex(random_bytes(8));
$testGuardDirectory = $testUatRoot . DIRECTORY_SEPARATOR . 'guard-' . str_repeat('a', 32);
mkdir($testGuardDirectory, 0700, true);
$testCredentialPath = $testGuardDirectory . DIRECTORY_SEPARATOR . 'database-password.txt';
try {
    $check(sms2UatCredentialFilePathIsAllowed($testCredentialPath, $testUatRoot), 'allows a credential file only in the private guard directory');
    $check(!sms2UatCredentialFilePathIsAllowed($testUatRoot . DIRECTORY_SEPARATOR . 'database-password.txt', $testUatRoot), 'rejects a credential file in the shared UAT root');
    $check(!sms2UatCredentialFilePathIsAllowed($testGuardDirectory . DIRECTORY_SEPARATOR . 'other.txt', $testUatRoot), 'rejects an unexpected credential filename');
    $check(sms2UatWriteCredentialFile('synthetic-local-password', $testCredentialPath, $testUatRoot), 'writes the synthetic UAT credential to the private handoff file');
    $check(file_get_contents($testCredentialPath) === 'synthetic-local-password', 'private handoff preserves the credential bytes without stdout');
} finally {
    if (is_file($testCredentialPath)) unlink($testCredentialPath);
    if (is_dir($testGuardDirectory)) rmdir($testGuardDirectory);
    if (is_dir($testUatRoot)) rmdir($testUatRoot);
}

fwrite(STDOUT, "PASS: {$checks} UAT database guard regression checks.\n");
