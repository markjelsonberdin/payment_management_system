<?php
declare(strict_types=1);

/**
 * Pure validation helpers shared by the guarded UAT launcher and its tests.
 * Keep this file free of environment reads and database side effects.
 */
function sms2UatSourceConfigurationIsAllowed(array $config): bool
{
    return in_array((string) ($config['host'] ?? ''), ['127.0.0.1', 'localhost'], true)
        && (int) ($config['port'] ?? 0) === 3307
        && (string) ($config['database'] ?? '') === 'sms2_db'
        && (string) ($config['user'] ?? '') === 'root'
        && array_key_exists('password', $config)
        && is_string($config['password']);
}

function sms2UatIdentityIsAllowed(array $identity, string $database, string $hostname, int $port): bool
{
    return in_array($database, ['sms2_core_test', 'payment_history_test'], true)
        && (string) ($identity['database'] ?? '') === $database
        && strcasecmp((string) ($identity['hostname'] ?? ''), $hostname) === 0
        && (int) ($identity['port'] ?? 0) === $port
        && $port === 3307;
}

/** @return array<string, scalar>|null */
function sms2UatReadVerifiedIdentity(callable $readIdentity, string $database, string $hostname): ?array
{
    try {
        $identity = $readIdentity();
        if (!is_array($identity) || !sms2UatIdentityIsAllowed($identity, $database, $hostname, 3307)) {
            return null;
        }
        return $identity;
    } catch (Throwable $error) {
        return null;
    }
}

/**
 * Accept only the private credential handoff path created by the PowerShell
 * launcher: a fresh guard-<random-hex> directory under ignored .local-uat.
 */
function sms2UatCredentialFilePathIsAllowed(string $path, string $uatRoot): bool
{
    $root = realpath($uatRoot);
    $parent = realpath(dirname($path));
    if ($root === false || $parent === false) {
        return false;
    }

    $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with(strtolower($parent . DIRECTORY_SEPARATOR), strtolower($rootPrefix))) {
        return false;
    }

    return basename($path) === 'database-password.txt'
        && preg_match('/\Aguard-[a-f0-9]{32}\z/', basename($parent)) === 1;
}

/** Write a local UAT credential without placing it in stdout or logs. */
function sms2UatWriteCredentialFile(string $password, string $path, string $uatRoot): bool
{
    if (!sms2UatCredentialFilePathIsAllowed($path, $uatRoot)) {
        return false;
    }

    // Exclusive create prevents following an existing file or symlink.
    $handle = @fopen($path, 'xb');
    if ($handle === false) {
        return false;
    }

    $written = 0;
    $length = strlen($password);
    $ok = true;
    try {
        while ($written < $length) {
            $count = fwrite($handle, substr($password, $written));
            if ($count === false || $count === 0) {
                $ok = false;
                break;
            }
            $written += $count;
        }
        $ok = $ok && fflush($handle);
    } finally {
        fclose($handle);
    }

    if (!$ok || $written !== $length) {
        @unlink($path);
        return false;
    }

    return true;
}
