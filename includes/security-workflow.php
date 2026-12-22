<?php
/**
 * SMS 2 – Security helpers (OTP + password reset requests)
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/icons.php';

/**
 * Ensure security-related tables exist (safe to call repeatedly).
 */
function smsEnsureSecurityTables(): void
{
    $pdo = db();
    if (!$pdo) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS security_otps (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            purpose VARCHAR(40) NOT NULL,
            code_hash CHAR(64) NOT NULL,
            module_key VARCHAR(60) NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_otp_user (user_id),
            KEY idx_otp_expires (expires_at),
            CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_reset_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            module_key VARCHAR(60) NOT NULL,
            reason VARCHAR(500) NULL,
            requested_password_hash VARCHAR(255) NULL,
            status ENUM(\'pending\',\'approved\',\'rejected\',\'cancelled\') NOT NULL DEFAULT \'pending\',
            admin_id INT UNSIGNED NULL,
            admin_note VARCHAR(500) NULL,
            temp_password_set TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_prr_user (user_id),
            KEY idx_prr_status (status),
            KEY idx_prr_module (module_key),
            CONSTRAINT fk_prr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_prr_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Upgrade older installs that lack requested_password_hash
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM password_reset_requests LIKE 'requested_password_hash'")->fetch();
        if (!$cols) {
            $pdo->exec(
                'ALTER TABLE password_reset_requests
                 ADD COLUMN requested_password_hash VARCHAR(255) NULL AFTER reason'
            );
        }
    } catch (Throwable $e) {
        // ignore
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS login_throttles (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            throttle_key CHAR(64) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_login_throttle_key (throttle_key),
            KEY idx_login_throttle_ip (ip_address),
            KEY idx_login_throttle_locked (locked_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    smsRepairLoginThrottles($pdo);

    if (function_exists('smsEnsureAuthenticatorTable')) {
        smsEnsureAuthenticatorTable();
    } else {
        require_once __DIR__ . '/totp.php';
        smsEnsureAuthenticatorTable();
    }
}

/**
 * Older installs have no key on login_throttles, so lockouts cannot count attempts
 * and strict SQL mode rejects the insert. Same steps as repair_login_throttles.sql.
 */
function smsRepairLoginThrottles(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $hasKey = static fn(): bool => $pdo
        ->query("SHOW INDEX FROM login_throttles WHERE Key_name = 'uq_login_throttle_key'")
        ->fetchAll() !== [];

    try {
        if ($hasKey()) {
            return;
        }
        if (!(int) $pdo->query("SELECT GET_LOCK('sms_login_throttles_repair', 5)")->fetchColumn()) {
            return;
        }
        try {
            if (!$hasKey()) {
                if ($pdo->query("SHOW COLUMNS FROM login_throttles LIKE 'migration_id'")->fetchAll() === []) {
                    $pdo->exec('ALTER TABLE login_throttles
                        ADD COLUMN migration_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST');
                }
                $pdo->exec('DELETE older FROM login_throttles AS older
                    JOIN login_throttles AS newer
                      ON newer.throttle_key = older.throttle_key
                     AND newer.migration_id > older.migration_id');
                $pdo->exec('ALTER TABLE login_throttles
                    DROP COLUMN id,
                    CHANGE COLUMN migration_id id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    ADD UNIQUE KEY uq_login_throttle_key (throttle_key),
                    ADD KEY idx_login_throttle_ip (ip_address),
                    ADD KEY idx_login_throttle_locked (locked_until)');
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('sms_login_throttles_repair')")->fetchAll();
        }
    } catch (Throwable $e) {
        error_log('Login throttle repair failed: ' . $e->getMessage());
    }
}

/**
 * Create a 6-digit OTP. Returns plaintext code (show once / email later).
 */
function smsCreateOtp(int $userId, string $purpose, ?string $moduleKey = null, int $ttlMinutes = 10): ?string
{
    $pdo = db();
    if (!$pdo) {
        return null;
    }

    smsEnsureSecurityTables();

    // Invalidate previous unused OTPs for same purpose
    $pdo->prepare(
        'UPDATE security_otps SET used_at = NOW()
         WHERE user_id = ? AND purpose = ? AND used_at IS NULL'
    )->execute([$userId, $purpose]);

    $code = (string) random_int(100000, 999999);
    $hash = hash('sha256', $code);

    $pdo->prepare(
        'INSERT INTO security_otps (user_id, purpose, code_hash, module_key, expires_at)
         VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))'
    )->execute([$userId, $purpose, $hash, $moduleKey, $ttlMinutes]);

    return $code;
}

function smsVerifyOtp(int $userId, string $purpose, string $code): bool
{
    $pdo = db();
    if (!$pdo || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }

    smsEnsureSecurityTables();
    $hash = hash('sha256', $code);

    $stmt = $pdo->prepare(
        'SELECT id FROM security_otps
         WHERE user_id = ? AND purpose = ? AND code_hash = ?
           AND used_at IS NULL AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$userId, $purpose, $hash]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }

    $pdo->prepare('UPDATE security_otps SET used_at = NOW() WHERE id = ?')
        ->execute([(int) $row['id']]);

    return true;
}

/** Max wrong Authenticator / email codes before temporary lock. */
function smsCodeChallengeMaxAttempts(): int
{
    return max(3, min(10, (int) smsSetting('otp_max_attempts', '5')));
}

/** Lockout after too many wrong codes (default 3 minutes). */
function smsCodeChallengeLockSeconds(): int
{
    $sec = (int) smsSetting('otp_lock_seconds', '0');
    if ($sec > 0) {
        return max(60, min(900, $sec));
    }
    return max(60, min(900, (int) smsSetting('otp_lock_minutes', '3') * 60));
}

/** Minimum wait between email OTP resends. */
function smsOtpResendCooldownSeconds(): int
{
    return max(30, min(300, (int) smsSetting('otp_resend_cooldown', '60')));
}

/** Max email OTP sends in a short window before longer lock. */
function smsOtpResendMaxBurst(): int
{
    return max(2, min(8, (int) smsSetting('otp_resend_max', '3')));
}

function smsCodeGateSessionKey(int $userId, string $purpose): string
{
    return 'u' . max(0, $userId) . '|' . strtolower(trim($purpose));
}

/**
 * Wrong-code counts live in the database: a new session must not reset them.
 * Falls back to the session only when the database cannot record them.
 *
 * @return array{attempts:int,locked_until:int}
 */
function smsCodeGateRead(string $key): array
{
    $pdo = db();
    if ($pdo) {
        try {
            smsEnsureSecurityTables();
            $stmt = $pdo->prepare(
                'SELECT attempts, UNIX_TIMESTAMP(locked_until) AS locked_ts FROM login_throttles WHERE throttle_key = ? LIMIT 1'
            );
            $stmt->execute([hash('sha256', 'code|' . $key)]);
            $row = $stmt->fetch();
            return ['attempts' => (int) ($row['attempts'] ?? 0), 'locked_until' => (int) ($row['locked_ts'] ?? 0)];
        } catch (Throwable $e) {
            error_log('SMS2: code gate read failed: ' . $e->getMessage());
        }
    }
    $row = $_SESSION['sms_code_gates'][$key] ?? null;
    return ['attempts' => (int) ($row['attempts'] ?? 0), 'locked_until' => (int) ($row['locked_until'] ?? 0)];
}

function smsCodeGateWrite(string $key, int $attempts, int $lockedUntil): void
{
    $pdo = db();
    if ($pdo) {
        try {
            $pdo->prepare(
                'INSERT INTO login_throttles (throttle_key, ip_address, attempts, locked_until)
                 VALUES (?, ?, ?, IF(? > 0, FROM_UNIXTIME(?), NULL))
                 ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), locked_until = VALUES(locked_until)'
            )->execute([hash('sha256', 'code|' . $key), smsClientIp(), $attempts, $lockedUntil, $lockedUntil]);
            return;
        } catch (Throwable $e) {
            error_log('SMS2: code gate write failed: ' . $e->getMessage());
        }
    }
    $_SESSION['sms_code_gates'][$key] = ['attempts' => $attempts, 'locked_until' => $lockedUntil];
}

function smsCodeGateClearRow(string $key): void
{
    unset($_SESSION['sms_code_gates'][$key]);
    $pdo = db();
    if ($pdo) {
        try {
            $pdo->prepare('DELETE FROM login_throttles WHERE throttle_key = ?')->execute([hash('sha256', 'code|' . $key)]);
        } catch (Throwable $e) {
            error_log('SMS2: code gate clear failed: ' . $e->getMessage());
        }
    }
}

/**
 * @return array{attempts:int,max:int,remaining:int,locked:bool,wait_seconds:int,message:string}
 */
function smsGetCodeGate(int $userId, string $purpose): array
{
    $max = smsCodeChallengeMaxAttempts();
    $key = smsCodeGateSessionKey($userId, $purpose);
    $row = smsCodeGateRead($key);
    $attempts = max(0, (int) ($row['attempts'] ?? 0));
    $lockedUntil = (int) ($row['locked_until'] ?? 0);
    $now = time();

    if ($lockedUntil > 0 && $lockedUntil <= $now) {
        smsCodeGateClearRow($key);
        $attempts = 0;
        $lockedUntil = 0;
    }

    $locked = $lockedUntil > $now;
    $wait = $locked ? max(1, $lockedUntil - $now) : 0;
    $remaining = max(0, $max - $attempts);

    $message = '';
    if ($locked) {
        $message = 'Too many wrong codes. Please try again later ('
            . (function_exists('smsFormatDuration') ? smsFormatDuration($wait) : ($wait . 's'))
            . ').';
    }

    return [
        'attempts' => $attempts,
        'max' => $max,
        'remaining' => $remaining,
        'locked' => $locked,
        'wait_seconds' => $wait,
        'message' => $message,
    ];
}

/**
 * Record a wrong Authenticator / email code. Locks after max attempts.
 *
 * @return array{attempts:int,max:int,remaining:int,locked:bool,wait_seconds:int,message:string}
 */
function smsRegisterCodeFailure(int $userId, string $purpose): array
{
    $max = smsCodeChallengeMaxAttempts();
    $lockSec = smsCodeChallengeLockSeconds();
    $key = smsCodeGateSessionKey($userId, $purpose);
    $gate = smsGetCodeGate($userId, $purpose);
    if ($gate['locked']) {
        return $gate;
    }

    $attempts = (int) $gate['attempts'] + 1;
    $lockedUntil = 0;
    if ($attempts >= $max) {
        $lockedUntil = time() + $lockSec;
        $attempts = $max;
    }

    smsCodeGateWrite($key, $attempts, $lockedUntil);

    return smsGetCodeGate($userId, $purpose);
}

function smsClearCodeGate(int $userId, string $purpose): void
{
    $key = smsCodeGateSessionKey($userId, $purpose);
    smsCodeGateClearRow($key);
    unset($_SESSION['sms_otp_resend'][$key]);
}

/**
 * @return array{ok:bool,error:string,wait_seconds:int,locked:bool}
 */
function smsCheckOtpResendAllowed(int $userId, string $purpose): array
{
    // Wrong-code lockout also blocks resending
    $codeGate = smsGetCodeGate($userId, $purpose);
    if (!empty($codeGate['locked'])) {
        return [
            'ok' => false,
            'error' => $codeGate['message'],
            'wait_seconds' => (int) $codeGate['wait_seconds'],
            'locked' => true,
        ];
    }

    $key = smsCodeGateSessionKey($userId, $purpose);
    $row = $_SESSION['sms_otp_resend'][$key] ?? null;
    $now = time();
    $cooldown = smsOtpResendCooldownSeconds();
    $maxBurst = smsOtpResendMaxBurst();
    $lockSec = smsCodeChallengeLockSeconds();

    $count = is_array($row) ? max(0, (int) ($row['count'] ?? 0)) : 0;
    $lastAt = is_array($row) ? (int) ($row['last_at'] ?? 0) : 0;
    $lockedUntil = is_array($row) ? (int) ($row['locked_until'] ?? 0) : 0;
    $windowStart = is_array($row) ? (int) ($row['window_start'] ?? 0) : 0;

    if ($lockedUntil > 0 && $lockedUntil <= $now) {
        $lockedUntil = 0;
        $count = 0;
        $windowStart = 0;
        unset($_SESSION['sms_otp_resend'][$key]);
    }

    if ($lockedUntil > $now) {
        $wait = max(1, $lockedUntil - $now);
        return [
            'ok' => false,
            'error' => 'Too many code requests. Please try again later ('
                . (function_exists('smsFormatDuration') ? smsFormatDuration($wait) : ($wait . 's'))
                . ').',
            'wait_seconds' => $wait,
            'locked' => true,
        ];
    }

    // Reset burst window after lock duration
    if ($windowStart > 0 && ($now - $windowStart) >= $lockSec) {
        $count = 0;
        $windowStart = 0;
    }

    if ($lastAt > 0 && ($now - $lastAt) < $cooldown) {
        $wait = max(1, $cooldown - ($now - $lastAt));
        return [
            'ok' => false,
            'error' => 'Please wait '
                . (function_exists('smsFormatDuration') ? smsFormatDuration($wait) : ($wait . 's'))
                . ' before requesting another code.',
            'wait_seconds' => $wait,
            'locked' => false,
        ];
    }

    if ($count >= $maxBurst) {
        $lockedUntil = $now + $lockSec;
        $_SESSION['sms_otp_resend'][$key] = [
            'count' => $count,
            'last_at' => $lastAt,
            'locked_until' => $lockedUntil,
            'window_start' => $windowStart > 0 ? $windowStart : $now,
        ];
        return [
            'ok' => false,
            'error' => 'Too many code requests. Please try again later ('
                . (function_exists('smsFormatDuration') ? smsFormatDuration($lockSec) : ($lockSec . 's'))
                . ').',
            'wait_seconds' => $lockSec,
            'locked' => true,
        ];
    }

    return ['ok' => true, 'error' => '', 'wait_seconds' => 0, 'locked' => false];
}

function smsMarkOtpResend(int $userId, string $purpose): void
{
    $key = smsCodeGateSessionKey($userId, $purpose);
    $row = $_SESSION['sms_otp_resend'][$key] ?? [];
    $now = time();
    $windowStart = (int) ($row['window_start'] ?? 0);
    if ($windowStart <= 0 || ($now - $windowStart) >= smsCodeChallengeLockSeconds()) {
        $windowStart = $now;
        $count = 0;
    } else {
        $count = max(0, (int) ($row['count'] ?? 0));
    }

    $_SESSION['sms_otp_resend'][$key] = [
        'count' => $count + 1,
        'last_at' => $now,
        'locked_until' => (int) ($row['locked_until'] ?? 0),
        'window_start' => $windowStart,
    ];
}

/**
 * Wrong-code message with remaining attempts, or lockout text.
 */
function smsCodeFailureMessage(array $gate, string $kind = 'code'): string
{
    if (!empty($gate['locked'])) {
        return (string) ($gate['message'] !== '' ? $gate['message']
            : 'Too many wrong codes. Please try again later.');
    }
    $left = (int) ($gate['remaining'] ?? 0);
    $label = $kind === 'authenticator' ? 'Authenticator code' : ($kind === 'email' ? 'email code' : 'code');
    if ($left > 0) {
        return 'Invalid or expired ' . $label . '. ' . $left . ' attempt'
            . ($left === 1 ? '' : 's') . ' left before a temporary lock.';
    }
    return 'Invalid or expired ' . $label . '. Please try again.';
}

/**
 * Create an OTP and email it to the user’s account address.
 * On-screen code is only returned when email fails and local fallback is enabled.
 *
 * @return array{ok:bool,code:?string,emailed:bool,to:string,error:string,show_local:bool}
 */
function smsIssueOtpToEmail(
    int $userId,
    string $purpose,
    ?string $moduleKey = null,
    int $ttlMinutes = 10,
    string $purposeLabel = 'password change'
): array {
    require_once __DIR__ . '/mail.php';

    $empty = [
        'ok' => false,
        'code' => null,
        'emailed' => false,
        'to' => '',
        'error' => 'Could not generate OTP.',
        'show_local' => false,
    ];

    $resend = smsCheckOtpResendAllowed($userId, $purpose);
    if (empty($resend['ok'])) {
        return [
            'ok' => false,
            'code' => null,
            'emailed' => false,
            'to' => '',
            'error' => (string) ($resend['error'] !== '' ? $resend['error'] : 'Please try again later.'),
            'show_local' => false,
        ];
    }

    $pdo = db();
    if ($pdo) {
        // The resend limits above are per session. This cap holds across sessions.
        $sent = $pdo->prepare(
            'SELECT COUNT(*) FROM security_otps
             WHERE user_id = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        $sent->execute([$userId, $purpose]);
        if ((int) $sent->fetchColumn() >= 6) {
            return ['error' => 'Too many codes were requested. Please try again later.'] + $empty;
        }
    }

    $code = smsCreateOtp($userId, $purpose, $moduleKey, $ttlMinutes);
    if (!$code) {
        return $empty;
    }

    $user = [
        'id' => $userId,
        'full_name' => '',
        'email' => '',
    ];
    if ($pdo) {
        $stmt = $pdo->prepare('SELECT id, full_name, email FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row) {
            $user = $row;
        }
    }

    $sent = smsSendOtpEmail($user, $code, $purposeLabel, $ttlMinutes);
    $showLocal = empty($sent['ok'])
        && getenv('APP_ENV') === 'local'
        && smsSetting('mail_show_link_on_failure', '0') === '1';
    // Never surface OTP on public login 2FA (anti-leak)
    if (strtolower(trim($purpose)) === 'login_2fa') {
        $showLocal = false;
    }

    smsMarkOtpResend($userId, $purpose);

    return [
        'ok' => true,
        'code' => $showLocal ? $code : null,
        'emailed' => !empty($sent['ok']),
        'to' => (string) ($sent['to'] ?? ''),
        'error' => !empty($sent['ok']) ? '' : (string) ($sent['error'] ?? 'Email failed.'),
        'show_local' => $showLocal,
    ];
}

/**
 * Password strength policy (college SMS 2).
 *
 * @return array{min:int,rules:array<string,string>}
 */
function smsPasswordPolicy(): array
{
    // At least 8 characters. The maximum only stops oversized input before hashing.
    $max = 64;
    $min = max(8, min($max, (int) smsSetting('min_password_length', '8')));
    return [
        'min' => $min,
        'max' => $max,
        'rules' => [
            'length'  => "At least {$min} characters",
            'upper'   => 'At least one uppercase letter (A–Z)',
            'lower'   => 'At least one lowercase letter (a–z)',
            'number'  => 'At least one number (0–9)',
            'special' => 'At least one special character (!@#$%^&* etc.)',
            'not_blank' => 'Not only spaces',
        ],
    ];
}

/**
 * Validate password against policy.
 *
 * @return array{ok:bool,checks:array<string,bool>,missing:list<string>,message:string}
 */
function smsValidatePasswordStrength(string $password): array
{
    $policy = smsPasswordPolicy();
    $checks = [
        'length'  => strlen($password) >= $policy['min'] && strlen($password) <= $policy['max'],
        'upper'   => (bool) preg_match('/[A-Z]/', $password),
        'lower'   => (bool) preg_match('/[a-z]/', $password),
        'number'  => (bool) preg_match('/[0-9]/', $password),
        'special' => (bool) preg_match('/[^A-Za-z0-9]/', $password),
        'not_blank' => trim($password) !== '',
    ];

    $missing = [];
    foreach ($checks as $key => $ok) {
        if (!$ok) {
            $missing[] = $policy['rules'][$key];
        }
    }

    $ok = $missing === [];
    return [
        'ok'      => $ok,
        'checks'  => $checks,
        'missing' => $missing,
        'message' => $ok ? 'Password meets security requirements.' : ('Password needs: ' . implode('; ', $missing)),
    ];
}

/** Validate the account-specific rules that cannot safely live only in JS. */
function smsValidatePasswordForAccount(string $password, string $username = '', string $email = ''): array
{
    $result = smsValidatePasswordStrength($password);
    $normalized = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $password));
    $common = ['password123', 'password123!', 'admin123', 'admin123!', 'cashier123', 'cashier123!', 'accounting123', 'qwerty123', 'welcome123'];
    $identifiers = array_filter([
        strtolower(trim($username)),
        strtolower(trim($email)),
        strtolower(trim((string) strtok($email, '@'))),
    ], static fn(string $value): bool => strlen($value) >= 3);
    $usesIdentifier = false;
    foreach ($identifiers as $identifier) {
        if (str_contains(strtolower($password), $identifier)) { $usesIdentifier = true; break; }
    }
    $isCommon = in_array($normalized, $common, true);
    $result['checks']['identifier'] = !$usesIdentifier;
    $result['checks']['common'] = !$isCommon;
    if ($usesIdentifier) $result['missing'][] = 'Must not contain the username or email';
    if ($isCommon) $result['missing'][] = 'Must not use a common/default password';
    $result['ok'] = $result['missing'] === [];
    $result['message'] = $result['ok'] ? 'Password meets security requirements.' : ('Password needs: ' . implode('; ', $result['missing']));
    return $result;
}

const SMS_PASSWORD_REUSED_MESSAGE = 'You already used this password. Choose a new one.';

function smsEnsurePasswordHistoryTable(PDO $pdo): void
{
    static $ready = false;
    if ($ready || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_password_history_user (user_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $ready = true;
}

/**
 * True when this is the account's current password or one it used before. Checks the newest
 * 50, which keeps a very long history from slowing every password change.
 */
function smsPasswordWasUsed(PDO $pdo, int $userId, string $password): bool
{
    $hashes = [];
    $current = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
    $current->execute([$userId]);
    $hashes[] = (string) $current->fetchColumn();
    try {
        smsEnsurePasswordHistoryTable($pdo);
        $old = $pdo->prepare('SELECT password_hash FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT 50');
        $old->execute([$userId]);
        $hashes = array_merge($hashes, $old->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (PDOException $e) {
        error_log('SMS2: password history unavailable: ' . $e->getCode());
    }
    foreach ($hashes as $hash) {
        if ($hash !== '' && password_verify($password, (string) $hash)) {
            return true;
        }
    }
    return false;
}

/** Call right before replacing a password, so the old one can never come back. */
function smsRememberCurrentPassword(PDO $pdo, int $userId): void
{
    try {
        smsEnsurePasswordHistoryTable($pdo);
        $pdo->prepare(
            "INSERT INTO password_history (user_id, password_hash)
             SELECT id, password_hash FROM users WHERE id = ? AND password_hash <> ''"
        )->execute([$userId]);
    } catch (PDOException $e) {
        error_log('SMS2: password history not saved: ' . $e->getCode());
    }
}

/**
 * Render live password-requirement checklist (pair with assets/js/password-strength.js).
 */
function smsPasswordStrengthMarkup(string $inputId = 'password'): string
{
    $policy = smsPasswordPolicy();
    $items = '';
    foreach ($policy['rules'] as $key => $label) {
        $items .= '<li class="pw-rule" data-rule="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '">'
            . smsIcon('circle', ['class' => 'pw-rule-icon', 'aria-hidden' => 'true'])
            . ' <span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</li>';
    }

    return '<div class="pw-strength mt-2" data-pw-input="' . htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') . '" data-pw-min="' . (int) $policy['min'] . '">'
        . '<div class="pw-strength-head">'
        . '<span class="pw-strength-label">Password strength</span>'
        . '<span class="pw-strength-score" data-pw-score>—</span>'
        . '</div>'
        . '<div class="pw-strength-bar" aria-hidden="true"><span class="pw-strength-bar-fill"></span></div>'
        . '<div class="pw-strength-rules-title">Requirements</div>'
        . '<ul class="pw-rules list-unstyled mb-0">' . $items . '</ul>'
        . '</div>';
}

/**
 * Active users allowed for admin reset within a module (role-scoped).
 *
 * @return list<array<string,mixed>>
 */
function smsUsersForModuleReset(string $moduleKey): array
{
    $pdo = db();
    if (!$pdo) {
        return [];
    }

    if (function_exists('smsEnsureUserPresenceColumn')) {
        smsEnsureUserPresenceColumn();
    }

    $roles = smsRolesForModule($moduleKey);
    if ($roles === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($roles), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, full_name, username, email, role_key, status, last_login_at, last_seen_at
         FROM users
         WHERE status IN ('active','locked')
           AND role_key IN ($placeholders)
         ORDER BY full_name ASC"
    );
    $stmt->execute($roles);
    return $stmt->fetchAll() ?: [];
}

/**
 * Primary module used when logging auth events for a role.
 */
function smsPrimaryModuleForRole(string $roleKey): string
{
    if (function_exists('smsAllowedModuleKeysForRole')) {
        $allowed = smsAllowedModuleKeysForRole($roleKey);
        $priority = ['payment', 'student_portal'];
        foreach ($priority as $moduleKey) {
            if (in_array($moduleKey, $allowed, true)) {
                return $moduleKey;
            }
        }
    }

    $map = [
        'student'      => 'student_portal',
    ];
    return $map[$roleKey] ?? 'System';
}

/**
 * Role keys that typically work in a given module (for activity log filtering).
 *
 * @return list<string>
 */
function smsRolesForModule(string $moduleKey): array
{
    $pdo = db();
    if ($pdo) {
        try {
            // One read per request: the navigation asks about every module on each page.
            if (!isset($GLOBALS['__sms_granted_roles_by_module'])) {
                $byModule = [];
                $rows = $pdo->query('SELECT DISTINCT module_key, role_key FROM role_permissions WHERE granted = 1');
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $byModule[smsPermissionKeyFold((string) $row['module_key'])][] = (string) $row['role_key'];
                }
                $GLOBALS['__sms_granted_roles_by_module'] = $byModule;
            }
            $roles = array_map(
                static function ($role): string {
                    $roleKey = (string) $role;
                    if (function_exists('smsNormalizeRoleKey')) {
                        return smsNormalizeRoleKey($roleKey);
                    }
                    return $roleKey;
                },
                $GLOBALS['__sms_granted_roles_by_module'][smsPermissionKeyFold($moduleKey)] ?? []
            );
            if ($roles !== []) {
                return array_values(array_unique($roles));
            }
        } catch (Throwable $e) {
            // fall back to static defaults below
        }
    }

    $map = [
        'payment'            => ['mis_admin', 'accounting_manager', 'accounting_admin', 'accounting_officer', 'cashier'],
        'student_portal'     => ['student'],
    ];
    return $map[$moduleKey] ?? [];
}

/**
 * Tell the account owner their password changed. Never blocks the change itself.
 */
function smsNotifyPasswordChanged(int $userId): void
{
    try {
        $pdo = db();
        if (!$pdo || $userId <= 0) {
            return;
        }
        $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $email = trim((string) $stmt->fetchColumn());
        if ($email === '') {
            return;
        }
        require_once __DIR__ . '/mail.php';
        $when = date('M j, Y g:i A');
        smsSendMail(
            $email,
            APP_SHORT_NAME . ' password changed',
            '<p>Your ' . htmlspecialchars(APP_SHORT_NAME, ENT_QUOTES, 'UTF-8') . ' password was changed on ' . $when
                . '.</p><p>If this was not you, contact your administrator right away.</p>',
            'Your ' . APP_SHORT_NAME . ' password was changed on ' . $when
                . ". If this was not you, contact your administrator right away.\n"
        );
    } catch (Throwable $e) {
        error_log('SMS2: password change notice failed: ' . $e->getMessage());
    }
}

/**
 * Staff and students request a chosen new password for an administrator to approve.
 */
function smsCreatePasswordResetRequest(
    int $userId,
    string $moduleKey,
    string $reason,
    string $newPassword
): array {
    $pdo = db();
    if (!$pdo) {
        return ['ok' => false, 'error' => 'Database unavailable'];
    }

    smsEnsureSecurityTables();

    $reason = trim($reason);
    if ($reason === '') {
        return ['ok' => false, 'error' => 'Reason is required.'];
    }

    $strength = smsValidatePasswordStrength($newPassword);
    if (!$strength['ok']) {
        return ['ok' => false, 'error' => $strength['message']];
    }
    if (smsPasswordWasUsed($pdo, $userId, $newPassword)) {
        return ['ok' => false, 'error' => SMS_PASSWORD_REUSED_MESSAGE];
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM password_reset_requests
         WHERE user_id = ? AND status = \'pending\' LIMIT 1'
    );
    $stmt->execute([$userId]);
    if ($stmt->fetch()) {
        return ['ok' => false, 'error' => 'You already have a pending password reset request.'];
    }

    $pdo->prepare(
        'INSERT INTO password_reset_requests (user_id, module_key, reason, requested_password_hash)
         VALUES (?, ?, ?, ?)'
    )->execute([
        $userId,
        $moduleKey,
        substr($reason, 0, 500),
        password_hash($newPassword, PASSWORD_DEFAULT),
    ]);

    logActivity(
        'password_reset_request',
        'Requested password reset via ' . $moduleKey . ': ' . substr($reason, 0, 120),
        $moduleKey,
        $userId
    );

    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

/**
 * @return list<array<string,mixed>>
 */
function smsPendingPasswordRequests(?string $moduleKey = null): array
{
    $pdo = db();
    if (!$pdo) {
        return [];
    }
    smsEnsureSecurityTables();

    if ($moduleKey) {
        $stmt = $pdo->prepare(
            'SELECT r.*, u.full_name, u.email, u.username, u.role_key
             FROM password_reset_requests r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.status = \'pending\' AND r.module_key = ?
             ORDER BY r.created_at ASC'
        );
        $stmt->execute([$moduleKey]);
    } else {
        $stmt = $pdo->query(
            'SELECT r.*, u.full_name, u.email, u.username, u.role_key
             FROM password_reset_requests r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.status = \'pending\'
             ORDER BY r.created_at ASC'
        );
    }

    return $stmt->fetchAll() ?: [];
}

/**
 * Admin approves request — applies the password the user already chose.
 *
 * @return array{ok:bool,error?:string}
 */
function smsApprovePasswordRequest(int $requestId, int $adminId): array
{
    $pdo = db();
    if (!$pdo) {
        return ['ok' => false, 'error' => 'Database unavailable'];
    }
    smsEnsureSecurityTables();

    $stmt = $pdo->prepare(
        'SELECT * FROM password_reset_requests WHERE id = ? AND status = \'pending\' LIMIT 1'
    );
    $stmt->execute([$requestId]);
    $req = $stmt->fetch();
    if (!$req) {
        return ['ok' => false, 'error' => 'Request not found or already resolved'];
    }

    if ((int) $req['user_id'] === $adminId) {
        return ['ok' => false, 'error' => 'You cannot approve your own request. Ask another MIS Admin.'];
    }
    $target = $pdo->prepare('SELECT role_key FROM users WHERE id = ? LIMIT 1');
    $target->execute([(int) $req['user_id']]);
    if (!smsIsPaymentStaffRole((string) $target->fetchColumn())) {
        return ['ok' => false, 'error' => 'That account is not Payment staff.'];
    }

    $hash = (string) ($req['requested_password_hash'] ?? '');
    if ($hash === '') {
        return ['ok' => false, 'error' => 'Request has no chosen password. Ask the user to submit a new request.'];
    }

    smsRememberCurrentPassword($pdo, (int) $req['user_id']);
    $pdo->prepare(
        'UPDATE users
         SET password_hash = ?, must_change_password = 0, password_changed_at = NOW(),
             failed_login_attempts = 0, locked_until = NULL,
             status = CASE WHEN status = \'locked\' THEN \'active\' ELSE status END
         WHERE id = ?'
    )->execute([$hash, (int) $req['user_id']]);

    $pdo->prepare(
        'UPDATE password_reset_requests
         SET status = \'approved\', admin_id = ?, temp_password_set = 0, resolved_at = NOW(),
             requested_password_hash = NULL
         WHERE id = ?'
    )->execute([$adminId, $requestId]);

    require_once __DIR__ . '/module-controls.php';
    smsBumpUserKickEpoch($pdo, (int) $req['user_id']);
    smsNotifyPasswordChanged((int) $req['user_id']);

    logActivity(
        'password_reset',
        'Approved password reset for ' . smsUserLogLabel((int) $req['user_id']),
        (string) $req['module_key'],
        $adminId
    );

    return ['ok' => true];
}

function smsRejectPasswordRequest(int $requestId, int $adminId, string $note = ''): bool
{
    $pdo = db();
    if (!$pdo) {
        return false;
    }
    smsEnsureSecurityTables();

    $stmt = $pdo->prepare(
        'UPDATE password_reset_requests
         SET status = \'rejected\', admin_id = ?, admin_note = ?, resolved_at = NOW(),
             requested_password_hash = NULL
         WHERE id = ? AND status = \'pending\''
    );
    $stmt->execute([$adminId, $note !== '' ? substr($note, 0, 500) : null, $requestId]);

    if ($stmt->rowCount() > 0) {
        $modKey = 'payment';
        try {
            $q = $pdo->prepare('SELECT module_key FROM password_reset_requests WHERE id = ? LIMIT 1');
            $q->execute([$requestId]);
            $row = $q->fetch();
            if ($row && !empty($row['module_key'])) {
                $modKey = (string) $row['module_key'];
            }
        } catch (Throwable $e) {
            // keep default
        }
        logActivity(
            'update',
            'Rejected password reset request' . ($note !== '' ? ': ' . substr($note, 0, 120) : ''),
            $modKey,
            $adminId
        );
        return true;
    }
    return false;
}

/**
 * Per-module activity logs for Module Security.
 * Strict: only this module’s events — never System / other modules.
 * Includes account actions done for this module (password reset, Authenticator, etc.).
 *
 * @return list<array<string,mixed>>
 */
function smsModuleActivityLogs(string $moduleKey, int $limit = 100, ?int $userId = null): array
{
    $pdo = db();
    if (!$pdo) {
        return [];
    }

    $moduleKey = strtolower(trim($moduleKey));
    if ($moduleKey === '') {
        return [];
    }

    $limit = max(1, min(500, $limit));

    $sql = "SELECT id, user_name, role_key, action, detail, module_key, ip_address,
                   created_at,
                   DATE_FORMAT(created_at, '%b %e, %Y %H:%i:%s') AS time,
                   DATE_FORMAT(created_at, '%Y-%m-%d') AS log_date
            FROM activity_logs
            WHERE module_key = ?";
    $params = [$moduleKey];
    if ($userId !== null && $userId > 0) {
        $sql .= " AND user_id = ?";
        $params[] = $userId;
    }
    $sql .= "
            ORDER BY id DESC
            LIMIT {$limit}";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Short label for activity log details (name + email/username).
 */
function smsUserLogLabel(int $userId): string
{
    if ($userId <= 0) {
        return 'user #' . $userId;
    }
    $pdo = db();
    if (!$pdo) {
        return 'user #' . $userId;
    }
    $stmt = $pdo->prepare('SELECT full_name, email, username FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch() ?: null;
    if (!$row) {
        return 'user #' . $userId;
    }
    $name = trim((string) ($row['full_name'] ?? ''));
    $who = (string) (($row['email'] ?? '') !== '' ? $row['email'] : ($row['username'] ?? ''));
    if ($name !== '' && $who !== '') {
        return $name . ' (' . $who . ')';
    }
    return $name !== '' ? $name : ($who !== '' ? $who : 'user #' . $userId);
}

/**
 * Display labels for modules (sidebar keys).
 */
function smsModuleLabel(string $moduleKey): string
{
    require_once __DIR__ . '/module-security-catalog.php';
    $info = smsModuleSecurityInfo($moduleKey);
    if ($info) {
        return $info['label'];
    }
    global $MODULES;
    if (isset($MODULES[$moduleKey]['label'])) {
        return (string) $MODULES[$moduleKey]['label'];
    }
    return ucwords(str_replace(['_', '-'], ' ', $moduleKey));
}

