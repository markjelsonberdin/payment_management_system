<?php
declare(strict_types=1);

require_once __DIR__ . '/IdentityRoleCatalog.php';

/**
 * Domain exception raised by IdentityAuthService on policy/validation failure.
 */
final class IdentityDomainException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * Phase 2 (ADR-001 Service #1): Identity & Access Domain Service.
 *
 * Operates strictly within `svc_identity` least-privilege Core DB tables (`pms_core_db`):
 * - `roles`, `users`, `role_permissions`, `password_history`, `login_throttles`,
 *   `user_authenticators`, `user_passkeys`, `payment_rate_limits`, and read-only `system_settings`.
 * - ZERO direct access to `payment_db`; ZERO runtime DDL.
 * - Never exposes bcrypt hashes, TOTP secrets, pending secrets, or raw WebAuthn public keys.
 */
final class IdentityAuthService
{
    private const DEFAULT_MAX_FAILED_LOGINS = 3;
    private const DEFAULT_LOCKOUT_SECONDS = 900;
    private const DEFAULT_MIN_PASSWORD_LENGTH = 8;
    private const PASSWORD_HISTORY_DEPTH = 5;

    public function __construct(private readonly PDO $corePdo) {}

    /**
     * Authenticates a user by username or email using bcrypt and IP-independent SHA-256 lockout throttling.
     *
     * @return array<string,mixed>
     */
    public function authenticate(
        string $login,
        string $password,
        string $clientIp = '',
        ?string $nowIso = null
    ): array {
        $cleanLogin = trim($login);
        if ($cleanLogin === '' || $password === '') {
            return [
                'authenticated' => false,
                'error_code' => 'INVALID_CREDENTIALS',
                'message' => 'Invalid username or password.',
            ];
        }

        $nowDt = $this->parseManilaTime($nowIso);
        $nowStr = $nowDt->format('Y-m-d H:i:s');
        $settings = $this->loadSecuritySettings();
        $maxFailed = max(1, (int) ($settings['max_failed_logins'] ?? self::DEFAULT_MAX_FAILED_LOGINS));
        $lockoutSeconds = max(60, (int) ($settings['lockout_seconds'] ?? self::DEFAULT_LOCKOUT_SECONDS));

        // IP-independent SHA-256 login throttle key prevents IP rotation from resetting failed attempts
        $throttleKey = hash('sha256', 'login:' . strtolower($cleanLogin));
        $throttle = $this->readThrottle($throttleKey);
        if ($throttle !== null && !empty($throttle['locked_until']) && (string) $throttle['locked_until'] > $nowStr) {
            return [
                'authenticated' => false,
                'error_code' => 'ACCOUNT_LOCKED',
                'message' => 'Account is temporarily locked due to too many failed sign-in attempts.',
                'locked_until' => (string) $throttle['locked_until'],
            ];
        }

        $stmt = $this->corePdo->prepare(
            'SELECT id, username, email, password_hash, full_name, role_key, student_id,
                    status, must_change_password, failed_login_attempts, locked_until,
                    password_changed_at, last_login_at
             FROM users
             WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?)
             LIMIT 1'
        );
        $stmt->execute([$cleanLogin, $cleanLogin]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            // Constant-time mitigation against username enumeration timing side-channel
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            $lockedUntil = $this->recordFailedThrottle($throttleKey, $clientIp, $maxFailed, $lockoutSeconds, $nowDt);
            return [
                'authenticated' => false,
                'error_code' => $lockedUntil !== null ? 'ACCOUNT_LOCKED' : 'INVALID_CREDENTIALS',
                'message' => $lockedUntil !== null
                    ? 'Account is temporarily locked due to too many failed sign-in attempts.'
                    : 'Invalid username or password.',
                'locked_until' => $lockedUntil,
            ];
        }

        $userId = (int) $user['id'];
        $status = (string) $user['status'];

        if (!empty($user['locked_until']) && (string) $user['locked_until'] > $nowStr) {
            return [
                'authenticated' => false,
                'error_code' => 'ACCOUNT_LOCKED',
                'message' => 'Account is temporarily locked due to too many failed sign-in attempts.',
                'locked_until' => (string) $user['locked_until'],
            ];
        }

        $hash = (string) ($user['password_hash'] ?? '');
        if ($hash === '' || !password_verify($password, $hash)) {
            $lockedUntil = $this->recordFailedThrottle($throttleKey, $clientIp, $maxFailed, $lockoutSeconds, $nowDt);
            $prevUserAttempts = (!empty($user['locked_until']) && (string) $user['locked_until'] <= $nowStr)
                ? 0
                : (int) $user['failed_login_attempts'];
            $newAttempts = $prevUserAttempts + 1;
            $userLockedUntil = $lockedUntil;
            if ($userLockedUntil === null && $newAttempts >= $maxFailed) {
                $userLockedUntil = $nowDt->modify('+' . $lockoutSeconds . ' seconds')->format('Y-m-d H:i:s');
            }
            $this->corePdo->prepare(
                'UPDATE users SET failed_login_attempts = ?, locked_until = ? WHERE id = ?'
            )->execute([min(255, $newAttempts), $userLockedUntil, $userId]);

            return [
                'authenticated' => false,
                'error_code' => $userLockedUntil !== null ? 'ACCOUNT_LOCKED' : 'INVALID_CREDENTIALS',
                'message' => $userLockedUntil !== null
                    ? 'Account is temporarily locked due to too many failed sign-in attempts.'
                    : 'Invalid username or password.',
                'locked_until' => $userLockedUntil,
            ];
        }

        // Check active status only AFTER valid password verification to prevent inactive-account enumeration
        if ($status !== 'active') {
            return [
                'authenticated' => false,
                'error_code' => 'ACCOUNT_INACTIVE',
                'message' => 'This account is currently not active. Contact Payment MIS Admin.',
            ];
        }

        // Valid credentials: reset throttle & user lockout counters atomically
        $this->clearThrottle($throttleKey);
        $this->corePdo->prepare(
            'UPDATE users
             SET failed_login_attempts = 0, locked_until = NULL, last_login_at = ?, last_seen_at = ?, last_login_ip = ?
             WHERE id = ?'
        )->execute([$nowStr, $nowStr, $this->sanitizeIp($clientIp), $userId]);

        $mfa = $this->getMfaStatus($userId, (bool) $user['must_change_password']);

        return [
            'authenticated' => true,
            'user' => $this->sanitizeUserRow($user),
            'mfa' => $mfa,
        ];
    }

    /**
     * Checks whether a candidate plaintext password matches the current password or recent password_history (A-01).
     */
    public function isPasswordReused(int $userId, string $candidatePassword, int $depth = self::PASSWORD_HISTORY_DEPTH): bool
    {
        $uStmt = $this->corePdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $currentHash = (string) $uStmt->fetchColumn();
        if ($currentHash !== '' && password_verify($candidatePassword, $currentHash)) {
            return true;
        }

        $limit = max(1, min(20, $depth));
        $hStmt = $this->corePdo->prepare(
            "SELECT password_hash FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}"
        );
        $hStmt->execute([$userId]);
        foreach ($hStmt->fetchAll(PDO::FETCH_COLUMN) as $histHash) {
            if (is_string($histHash) && $histHash !== '' && password_verify($candidatePassword, $histHash)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validates password length & non-reuse, hashes via bcrypt, updates user record, and appends to password_history.
     */
    public function changePassword(int $userId, string $newPassword, ?string $nowIso = null): void
    {
        $settings = $this->loadSecuritySettings();
        $minLen = max(8, (int) ($settings['min_password_length'] ?? self::DEFAULT_MIN_PASSWORD_LENGTH));
        if (mb_strlen($newPassword) < $minLen) {
            throw new IdentityDomainException(
                'PASSWORD_TOO_SHORT',
                "Password must be at least {$minLen} characters long."
            );
        }

        $uStmt = $this->corePdo->prepare('SELECT id, username, email FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new IdentityDomainException('USER_NOT_FOUND', 'Account not found.', 404);
        }

        if ($this->isPasswordReused($userId, $newPassword)) {
            throw new IdentityDomainException(
                'PASSWORD_REUSED',
                'Cannot reuse your current or recent passwords. Choose a new password.'
            );
        }

        $nowStr = $this->parseManilaTime($nowIso)->format('Y-m-d H:i:s');
        $newHash = password_hash($newPassword, PASSWORD_BCRYPT);

        $ownsTx = !$this->corePdo->inTransaction();
        if ($ownsTx) {
            $this->corePdo->beginTransaction();
        }
        try {
            $this->corePdo->prepare(
                'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = ? WHERE id = ?'
            )->execute([$newHash, $nowStr, $userId]);

            $this->corePdo->prepare(
                'INSERT INTO password_history (user_id, password_hash, created_at) VALUES (?, ?, ?)'
            )->execute([$userId, $newHash, $nowStr]);

            if ($ownsTx) {
                $this->corePdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTx && $this->corePdo->inTransaction()) {
                $this->corePdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns a sanitized actor profile with MFA/Passkey status and effective permissions (ZERO secrets).
     *
     * @return array<string,mixed>
     */
    public function getActorProfile(int $userId): array
    {
        $stmt = $this->corePdo->prepare(
            'SELECT u.id, u.username, u.email, u.full_name, u.role_key, u.student_id,
                    u.status, u.must_change_password, u.last_login_at, u.last_seen_at,
                    r.label AS role_label
             FROM users u
             LEFT JOIN roles r ON r.role_key = u.role_key
             WHERE u.id = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new IdentityDomainException('USER_NOT_FOUND', 'User account was not found.', 404);
        }

        $roleKey = IdentityRoleCatalog::normalizeRole((string) $row['role_key']);
        return [
            'user' => $this->sanitizeUserRow($row),
            'role_label' => (string) ($row['role_label'] ?? $roleKey),
            'mfa' => $this->getMfaStatus($userId, (bool) $row['must_change_password']),
            'effective_permissions' => $row['status'] === 'active'
                ? $this->effectivePermissionsForRole($roleKey)
                : [],
        ];
    }

    /**
     * Dual-layer server-side permission evaluation for an actor (`users.status`, role ceiling,
     * retired-capability blocklist, and `role_permissions` explicit DB override).
     *
     * @return array{allowed:bool,user_id:int,role_key:string,canonical_permission:string,reason:string}
     */
    public function checkPermission(int $userId, string $permission): array
    {
        $canonical = IdentityRoleCatalog::canonicalPermission($permission);
        $stmt = $this->corePdo->prepare('SELECT role_key, status FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return [
                'allowed' => false,
                'user_id' => $userId,
                'role_key' => '',
                'canonical_permission' => $canonical,
                'reason' => 'USER_NOT_FOUND',
            ];
        }

        $roleKey = IdentityRoleCatalog::normalizeRole((string) $user['role_key']);
        if ((string) $user['status'] !== 'active') {
            return [
                'allowed' => false,
                'user_id' => $userId,
                'role_key' => $roleKey,
                'canonical_permission' => $canonical,
                'reason' => 'USER_NOT_ACTIVE',
            ];
        }

        $decision = $this->evaluateRolePermission($roleKey, $canonical);
        return [
            'allowed' => $decision['allowed'],
            'user_id' => $userId,
            'role_key' => $roleKey,
            'canonical_permission' => $canonical,
            'reason' => $decision['reason'],
        ];
    }

    /**
     * Returns the list of effective canonical permissions currently active for a canonical role.
     *
     * @return list<string>
     */
    public function effectivePermissionsForRole(string $roleKey): array
    {
        $normRole = IdentityRoleCatalog::normalizeRole($roleKey);
        if (!IdentityRoleCatalog::isCanonicalRole($normRole)) {
            throw new IdentityDomainException('UNKNOWN_ROLE', 'Requested role is not a canonical SMS2 role.', 404);
        }

        $bundles = IdentityRoleCatalog::roleBundles();
        $candidates = $bundles[$normRole] ?? [];
        $effective = [];
        foreach ($candidates as $perm) {
            $eval = $this->evaluateRolePermission($normRole, $perm);
            if ($eval['allowed']) {
                $effective[] = $perm;
            }
        }
        return array_values(array_unique($effective));
    }

    /**
     * DB-backed rate limiter operating on `payment_rate_limits`.
     *
     * @return array{allowed:bool,attempts:int,max_attempts:int,locked_until:?string}
     */
    public function consumeRateLimit(
        string $scopeKey,
        int $maxAttempts,
        int $windowSeconds,
        string $clientIp = '',
        ?string $nowIso = null
    ): array {
        $cleanScope = trim($scopeKey);
        if ($cleanScope === '') {
            throw new IdentityDomainException('INVALID_SCOPE_KEY', 'scope_key is required.', 400);
        }
        $maxAttempts = max(1, min(10000, $maxAttempts));
        $windowSeconds = max(1, min(86400, $windowSeconds));

        $nowDt = $this->parseManilaTime($nowIso);
        $nowStr = $nowDt->format('Y-m-d H:i:s');
        $key = hash('sha256', 'rl:' . $cleanScope);
        $ip = $this->sanitizeIp($clientIp);

        $ownsTx = !$this->corePdo->inTransaction();
        if ($ownsTx) {
            $this->corePdo->beginTransaction();
        }
        try {
            $stmt = $this->corePdo->prepare(
                'SELECT attempts, locked_until, updated_at FROM payment_rate_limits WHERE throttle_key = ? FOR UPDATE'
            );
            $stmt->execute([$key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['locked_until']) && (string) $row['locked_until'] > $nowStr) {
                if ($ownsTx) {
                    $this->corePdo->commit();
                }
                return [
                    'allowed' => false,
                    'attempts' => (int) $row['attempts'],
                    'max_attempts' => $maxAttempts,
                    'locked_until' => (string) $row['locked_until'],
                ];
            }

            $windowStart = $nowDt->modify('-' . $windowSeconds . ' seconds')->format('Y-m-d H:i:s');
            $prevAttempts = ($row && (string) $row['updated_at'] >= $windowStart && (empty($row['locked_until']) || (string) $row['locked_until'] <= $nowStr))
                ? (int) $row['attempts']
                : 0;
            $nextAttempts = $prevAttempts + 1;
            $allowed = $nextAttempts <= $maxAttempts;
            $lockedUntil = $allowed ? null : $nowDt->modify('+' . $windowSeconds . ' seconds')->format('Y-m-d H:i:s');

            $this->corePdo->prepare(
                'INSERT INTO payment_rate_limits (throttle_key, ip_address, attempts, locked_until, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    ip_address = VALUES(ip_address),
                    attempts = VALUES(attempts),
                    locked_until = VALUES(locked_until),
                    updated_at = VALUES(updated_at)'
            )->execute([$key, $ip, $nextAttempts, $lockedUntil, $nowStr]);

            if ($ownsTx) {
                $this->corePdo->commit();
            }

            return [
                'allowed' => $allowed,
                'attempts' => $nextAttempts,
                'max_attempts' => $maxAttempts,
                'locked_until' => $lockedUntil,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->corePdo->inTransaction()) {
                $this->corePdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{allowed:bool,reason:string} */
    private function evaluateRolePermission(string $normRole, string $canonical): array
    {
        if (!IdentityRoleCatalog::isImplemented($canonical)) {
            return ['allowed' => false, 'reason' => 'CAPABILITY_RETIRED'];
        }
        if (!IdentityRoleCatalog::roleAllows($normRole, $canonical)) {
            return ['allowed' => false, 'reason' => 'ROLE_CEILING_DENIED'];
        }

        // Check DB explicit deny override across canonical + legacy alias keys
        $keys = IdentityRoleCatalog::equivalentPermissionKeys($canonical);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $this->corePdo->prepare(
            "SELECT module_key, granted FROM role_permissions WHERE role_key = ? AND module_key IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$normRole], $keys));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
            if ((int) ($r['granted'] ?? 0) === 0) {
                return ['allowed' => false, 'reason' => 'DB_EXPLICIT_DENY'];
            }
        }

        return ['allowed' => true, 'reason' => 'GRANTED'];
    }

    /** @return array{totp_enabled:bool,passkey_count:int,must_change_password:bool} */
    private function getMfaStatus(int $userId, bool $mustChangePassword): array
    {
        $tStmt = $this->corePdo->prepare('SELECT enabled FROM user_authenticators WHERE user_id = ? LIMIT 1');
        $tStmt->execute([$userId]);
        $totpEnabled = ((int) $tStmt->fetchColumn()) === 1;

        $pStmt = $this->corePdo->prepare('SELECT COUNT(*) FROM user_passkeys WHERE user_id = ?');
        $pStmt->execute([$userId]);
        $passkeyCount = (int) $pStmt->fetchColumn();

        return [
            'totp_enabled' => $totpEnabled,
            'passkey_count' => $passkeyCount,
            'must_change_password' => $mustChangePassword,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function sanitizeUserRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'email' => (string) $row['email'],
            'full_name' => (string) $row['full_name'],
            'role_key' => IdentityRoleCatalog::normalizeRole((string) $row['role_key']),
            'student_id' => $row['student_id'] !== null ? (string) $row['student_id'] : null,
            'status' => (string) $row['status'],
            'last_login_at' => $row['last_login_at'] ?? null,
        ];
    }

    /** @return array<string,string> */
    private function loadSecuritySettings(): array
    {
        $rows = $this->corePdo->query(
            "SELECT setting_key, setting_value FROM system_settings
             WHERE setting_key IN ('max_failed_logins','lockout_seconds','lockout_minutes','min_password_length')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $map = is_array($rows) ? $rows : [];
        if (!isset($map['lockout_seconds']) && isset($map['lockout_minutes'])) {
            $map['lockout_seconds'] = (string) (max(1, (int) $map['lockout_minutes']) * 60);
        }
        return $map;
    }

    /** @return array<string,mixed>|null */
    private function readThrottle(string $throttleKey): ?array
    {
        $stmt = $this->corePdo->prepare('SELECT attempts, locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1');
        $stmt->execute([$throttleKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function recordFailedThrottle(
        string $throttleKey,
        string $clientIp,
        int $maxFailed,
        int $lockoutSeconds,
        DateTimeImmutable $nowDt
    ): ?string {
        $nowStr = $nowDt->format('Y-m-d H:i:s');
        $ownsTx = !$this->corePdo->inTransaction();
        if ($ownsTx) {
            $this->corePdo->beginTransaction();
        }
        try {
            $stmt = $this->corePdo->prepare('SELECT attempts, locked_until FROM login_throttles WHERE throttle_key = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$throttleKey]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            // Reset attempts to 0 once a prior lockout has expired so the user gets a fresh attempt window
            $priorLockExpired = $existing && !empty($existing['locked_until']) && (string) $existing['locked_until'] <= $nowStr;
            $prevAttempts = ($existing && !$priorLockExpired) ? (int) $existing['attempts'] : 0;
            $nextAttempts = $prevAttempts + 1;
            $lockedUntil = $nextAttempts >= $maxFailed
                ? $nowDt->modify('+' . $lockoutSeconds . ' seconds')->format('Y-m-d H:i:s')
                : null;

            $this->corePdo->prepare(
                'INSERT INTO login_throttles (throttle_key, ip_address, attempts, locked_until, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    ip_address = VALUES(ip_address),
                    attempts = VALUES(attempts),
                    locked_until = VALUES(locked_until),
                    updated_at = VALUES(updated_at)'
            )->execute([$throttleKey, $this->sanitizeIp($clientIp), $nextAttempts, $lockedUntil, $nowStr]);

            if ($ownsTx) {
                $this->corePdo->commit();
            }
            return $lockedUntil;
        } catch (Throwable $e) {
            if ($ownsTx && $this->corePdo->inTransaction()) {
                $this->corePdo->rollBack();
            }
            throw $e;
        }
    }

    private function clearThrottle(string $throttleKey): void
    {
        $this->corePdo->prepare('DELETE FROM login_throttles WHERE throttle_key = ?')->execute([$throttleKey]);
    }

    private function sanitizeIp(string $ip): string
    {
        $clean = trim($ip);
        return mb_substr($clean !== '' ? $clean : '0.0.0.0', 0, 45);
    }

    private function parseManilaTime(?string $nowIso): DateTimeImmutable
    {
        $tz = new DateTimeZone('Asia/Manila');
        if ($nowIso !== null && trim($nowIso) !== '') {
            return new DateTimeImmutable($nowIso, $tz);
        }
        return new DateTimeImmutable('now', $tz);
    }
}
