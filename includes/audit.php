<?php
/**
 * SMS 2 - Activity / audit logging
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/StructuredActivityAuditWriter.php';

/**
 * Write an audit log entry.
 */
function logActivity(
    string $action,
    string $detail,
    ?string $moduleKey = 'System',
    ?int $userId = null,
    ?string $userName = null,
    ?string $roleKey = null,
    bool $allowSessionFallback = true
): void {
    $pdo = db();
    if (!$pdo) {
        return;
    }

    if ($allowSessionFallback) {
        if ($userId === null && !empty($_SESSION['user_id'])) {
            $userId = (int) $_SESSION['user_id'];
        }
        if ($userName === null) {
            $userName = $_SESSION['user_name'] ?? null;
        }
        if ($roleKey === null) {
            $roleKey = $_SESSION['user_role_key'] ?? null;
        }
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs
                (user_id, user_name, role_key, action, module_key, detail, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $stmt->execute([
            $userId,
            $userName !== null ? substr($userName, 0, 150) : null,
            $roleKey !== null ? substr($roleKey, 0, 40) : null,
            substr($action, 0, 40),
            $moduleKey !== null ? substr($moduleKey, 0, 60) : null,
            substr($detail, 0, 500),
            smsClientIp(),
            $ua !== '' ? $ua : null,
        ]);
    } catch (Throwable $e) {
        error_log('SMS2 audit log failed: ' . $e->getMessage());
    }
}

/**
 * Record that staff opened a student's fees, balance, or payment history. Reopening the
 * same record within five minutes is not recorded again.
 */
function smsLogStudentRecordView(string $student, string $what): void
{
    $student = mb_substr(trim($student), 0, 60);
    if ($student === '' || empty($_SESSION['user_id']) || ($_SESSION['user_role_key'] ?? '') === 'student') {
        return;
    }
    $key = strtolower($what . ':' . $student);
    $seen = array_filter((array) ($_SESSION['student_views_logged'] ?? []), static fn($at): bool => time() - (int) $at < 300);
    if (!isset($seen[$key])) {
        logActivity('student_record_viewed', $what . ': ' . $student, 'payment');
        $seen[$key] = time();
    }
    $_SESSION['student_views_logged'] = $seen;
}

/**
 * Record that a signed-in person was refused. Repeats within a minute are dropped so a
 * retrying page cannot flood the log, and anonymous requests are not recorded here.
 */
function smsLogAccessDenied(string $what, string $action = 'access_denied'): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }
    $key = $action . ':' . $what;
    if (time() - (int) ($_SESSION['denied_logged'][$key] ?? 0) < 60) {
        return;
    }
    $_SESSION['denied_logged'][$key] = time();
    $path = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
    logActivity($action, $what . ($path !== '' ? ' at ' . $path : ''), 'payment');
}
