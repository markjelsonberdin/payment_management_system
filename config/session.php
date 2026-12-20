<?php
/**
 * SMS 2 - Hardened Session Management
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    $secure = smsRequestIsHttps();

    session_name('SMS2SESSID');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly'  => true,
        'samesite' => 'Lax',
    ]);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_trans_sid', '0');
    // Longer than the absolute limit, so garbage collection never ends a live session early.
    ini_set('session.gc_maxlifetime', '86400');

    session_start();
}

/**
 * TLS ends at the proxy in production. A forged header can only make the cookie stricter.
 */
function smsRequestIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $proto = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0];

    return strtolower(trim($proto)) === 'https';
}

/**
 * Save the session and release its lock so this user's other requests can run.
 * $_SESSION stays readable, but later writes are lost, so call this only in
 * read-only endpoints and only after the auth checks have finished.
 */
function smsReleaseSessionLock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/** Idle timeout in seconds (default 30 minutes). */
if (!defined('SMS_SESSION_IDLE_SECONDS')) {
    define('SMS_SESSION_IDLE_SECONDS', 30 * 60);
}

/**
 * Enforce idle timeout for authenticated sessions.
 */
function smsEnforceSessionTimeout(): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }

    $now = time();
    $last = (int) ($_SESSION['last_activity'] ?? $now);

    $idleMinutes = 30;
    if (function_exists('smsSetting')) {
        $idleMinutes = max(1, (int) smsSetting('session_timeout_minutes', '30'));
    } elseif (defined('SMS_SESSION_IDLE_SECONDS')) {
        $idleMinutes = (int) max(1, SMS_SESSION_IDLE_SECONDS / 60);
    }
    $idleSeconds = $idleMinutes * 60;

    $absoluteHours = function_exists('smsSetting')
        ? max(1, min(72, (int) smsSetting('session_absolute_hours', '12')))
        : 12;
    $loginAt = (int) ($_SESSION['login_at'] ?? 0);
    $pastAbsoluteLimit = $loginAt > 0 && ($now - $loginAt) > $absoluteHours * 3600;

    if ($pastAbsoluteLimit || ($now - $last) > $idleSeconds) {
        $expiredUserId = (int) ($_SESSION['user_id'] ?? 0);
        if ($expiredUserId > 0 && function_exists('smsMarkUserOffline')) {
            smsMarkUserOffline($expiredUserId);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
        }
        session_destroy();

        if (!headers_sent()) {
            require_once __DIR__ . '/config.php';
            header('Location: ' . BASE_URL . '/login/login.php?timeout=1');
            exit;
        }
        return;
    }

    // Background polls must not keep an unattended session alive.
    if (!defined('SMS_PASSIVE_REQUEST')) {
        $_SESSION['last_activity'] = $now;
    }
}
