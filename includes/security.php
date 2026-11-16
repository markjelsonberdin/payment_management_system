<?php
/**
 * SMS 2 - Security helpers (CSRF, headers, escaping, client IP)
 */

declare(strict_types=1);

/**
 * Send common security headers (call early on HTML/API responses).
 */
function smsSendSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('Cross-Origin-Opener-Policy: same-origin');

    // Baseline CSP — local assets + Cloudflare Turnstile CAPTCHA only when used
    header(
        "Content-Security-Policy: default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com; " .
        "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; " .
        "font-src 'self' data: https://cdn.jsdelivr.net; " .
        "img-src 'self' data: blob:; " .
        "connect-src 'self' https://challenges.cloudflare.com; " .
        "frame-src 'self' https://challenges.cloudflare.com https://bcp-admissions.elearningcommons.com; " .
        "child-src 'self' https://challenges.cloudflare.com https://bcp-admissions.elearningcommons.com; " .
        "frame-ancestors 'self'; " .
        "base-uri 'self'; " .
        "object-src 'none'; " .
        "form-action 'self' https://checkout.paymongo.com"
    );
}

/**
 * HTML escape helper.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * IP address for showing on screen: enough to tell networks apart, not enough to
 * identify a person. Full addresses stay in the database for lockouts and audits.
 */
function smsMaskIp(?string $ip): ?string
{
    $ip = trim((string) $ip);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        [$first, $second] = explode('.', $ip);
        return "$first.$second.*.*";
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        [$first, $second] = explode(':', $ip);
        return "$first:$second:*:*";
    }
    return null;
}

/**
 * Best-effort client IP.
 */
function smsClientIp(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $remote = is_string($remote) ? substr($remote, 0, 45) : '0.0.0.0';
    $trusted = array_values(array_filter(array_map('trim', explode(',', (string) getenv('TRUSTED_PROXY_CIDRS')))));
    if ($trusted === [] || !smsIpInCidrs($remote, $trusted)) {
        return $remote;
    }

    // Each proxy appends on the right, so anything left of the first untrusted hop is client-supplied.
    $hops = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    foreach (array_reverse($hops) as $hop) {
        $hop = trim($hop);
        if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
            return $remote;
        }
        if (!smsIpInCidrs($hop, $trusted)) {
            return substr($hop, 0, 45);
        }
    }

    return $remote;
}

/**
 * @param list<string> $cidrs IPs or CIDR ranges
 */
function smsIpInCidrs(string $ip, array $cidrs): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    foreach ($cidrs as $cidr) {
        [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $net = @inet_pton((string) $network);
        if ($net === false || strlen($net) !== strlen($packed)) {
            continue;
        }
        $bits = $bits === null ? strlen($net) * 8 : (int) $bits;
        if ($bits < 0 || $bits > strlen($net) * 8) {
            continue;
        }
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
            continue;
        }
        if ($rest === 0 || ((ord($packed[$bytes]) ^ ord($net[$bytes])) >> (8 - $rest)) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Get or create CSRF token for the session.
 */
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Hidden input for HTML forms.
 */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/**
 * Validate CSRF token from POST (or custom array).
 */
function csrfVerify(?string $token = null): bool
{
    $token = $token ?? ($_POST['csrf_token'] ?? '');
    $sessionToken = $_SESSION['csrf_token'] ?? '';

    if (!is_string($token) || $token === '' || !is_string($sessionToken) || $sessionToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $token);
}

/**
 * Require valid CSRF or abort with 403.
 */
function requireCsrf(?string $token = null): void
{
    if (!csrfVerify($token)) {
        if (function_exists('smsLogAccessDenied')) {
            smsLogAccessDenied('Security token rejected', 'csrf_failed');
        }
        http_response_code(403);
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
        } else {
            echo 'Forbidden: invalid CSRF token.';
        }
        exit;
    }
}

/**
 * Validate CSRF from JSON body field csrf_token.
 */
function requireCsrfJson(array $data): void
{
    requireCsrf(isset($data['csrf_token']) ? (string) $data['csrf_token'] : null);
}

/**
 * Fold a role or module key the way the database collation compares it, so
 * in-memory lookups match the rows a WHERE clause would have matched.
 */
function smsPermissionKeyFold(string $key): string
{
    return strtolower(rtrim($key));
}

/**
 * Drop the permission rows held for this request. Call after writing to
 * role_permissions so the same request cannot read its old grants.
 */
function smsForgetPermissionCache(): void
{
    unset(
        $GLOBALS['__sms_role_permission_rows'],
        $GLOBALS['__sms_allowed_modules'],
        $GLOBALS['__sms_granted_roles_by_module']
    );
}

/**
 * Read a system setting with default.
 * Sensitive keys (SMTP / Turnstile secret) are decrypted transparently.
 */
function smsSetting(string $key, string $default = ''): string
{
    if (!isset($GLOBALS['__sms_settings_cache']) || !is_array($GLOBALS['__sms_settings_cache'])) {
        $GLOBALS['__sms_settings_cache'] = [];
    }
    $cache =& $GLOBALS['__sms_settings_cache'];

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    require_once __DIR__ . '/../config/database.php';
    $pdo = db();
    if (!$pdo) {
        return $default;
    }

    try {
        // One read per request: pages ask for several settings on every load.
        if (!isset($GLOBALS['__sms_settings_rows'])) {
            $GLOBALS['__sms_settings_rows'] = $pdo
                ->query('SELECT setting_key, setting_value FROM system_settings')
                ->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $found = array_key_exists($key, $GLOBALS['__sms_settings_rows']);
        $raw = $found ? (string) $GLOBALS['__sms_settings_rows'][$key] : $default;
        if ($found) {
            require_once __DIR__ . '/crypto.php';
            if (smsIsEncryptedSettingKey($key) && $raw !== '') {
                if (!smsCryptoIsEncrypted($raw)) {
                    // Upgrade legacy plaintext secret on first read (direct write — avoid recursion)
                    try {
                        $enc = smsSecretEncrypt($raw);
                        $upd = $pdo->prepare(
                            'UPDATE system_settings SET setting_value = ? WHERE setting_key = ?'
                        );
                        $upd->execute([$enc, $key]);
                    } catch (Throwable $e) {
                        // keep serving plaintext this request
                    }
                } else {
                    $raw = smsSecretDecrypt($raw);
                }
            }
        }
        $cache[$key] = $raw;
    } catch (Throwable $e) {
        $cache[$key] = $default;
    }

    return $cache[$key];
}

/**
 * Upsert a system setting and refresh the in-request cache.
 * Sensitive keys are encrypted at rest.
 */
function smsSetSetting(string $key, string $value): bool
{
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/crypto.php';
    $pdo = db();
    if (!$pdo || $key === '') {
        return false;
    }

    $storeValue = $value;
    if (smsIsEncryptedSettingKey($key) && $value !== '') {
        $storeValue = smsSecretEncrypt($value);
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([$key, $storeValue]);
        if (!isset($GLOBALS['__sms_settings_cache']) || !is_array($GLOBALS['__sms_settings_cache'])) {
            $GLOBALS['__sms_settings_cache'] = [];
        }
        // Cache plaintext for this request
        $GLOBALS['__sms_settings_cache'][$key] = $value;
        return true;
    } catch (Throwable $e) {
        error_log('SMS2 smsSetSetting failed: ' . $e->getMessage());
        return false;
    }
}
