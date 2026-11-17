<?php

declare(strict_types=1);

/**
 * D-1b: safe user-facing errors for the money pages (cashier collection, school-item sale, concern approval).
 *
 * Rules:
 * - A concurrency conflict (MariaDB 1020 snapshot isolation, 1205 lock wait timeout, 1213 deadlock; also
 *   SQLSTATE 40001) shows one fixed message: nothing was saved, try again.
 * - Raw SQL, driver, or PHP exception text is NEVER shown. It is written to the server log with a
 *   correlation id; the user sees a short reference instead.
 * - A plain validation message written for users (thrown as Exception / RuntimeException /
 *   InvalidArgumentException / DomainException by our own code, without SQL or file details) is shown as is.
 * - The message travels in the session (one-time flash), never in the URL, and the page shows it as a
 *   pop-up (CLAUDE.md section 14: no banners).
 */
final class PaymentSafeError
{
    public const BUSY_MESSAGE = 'Someone else is saving at the same time. Nothing was saved. Please try again.';
    private const GENERIC_MESSAGE = 'Something went wrong. Nothing was saved. Please try again.';
    private const USER_MESSAGE_CLASSES = [Exception::class, RuntimeException::class, InvalidArgumentException::class, DomainException::class];
    private const INTERNAL_TEXT = '/SQLSTATE|PDO|mysql|mariadb|syntax error|stack trace|\.php\b|\bline \d+|Undefined|Call to|on null|TypeError|\bSELECT\b|\bINSERT\b|\bUPDATE\b|\bDELETE\b|\bFROM\b/i';

    /** True for 1020 / 1205 / 1213 (and SQLSTATE 40001) anywhere in the exception chain. */
    public static function isConcurrencyConflict(Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof PDOException) {
                $driver = (int) ($x->errorInfo[1] ?? 0);
                if (in_array($driver, [1020, 1205, 1213], true) || (string) ($x->errorInfo[0] ?? '') === '40001' || (string) $x->getCode() === '40001') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Logs the full detail server-side and returns what the user may see.
     * @return array{kind:'busy'|'validation'|'error', message:string, reference:string, correlation_id:string}
     */
    public static function forUser(Throwable $e, string $context, bool $allowValidationMessage = true): array
    {
        $cid = self::uuid();
        $reference = strtoupper(substr($cid, 0, 8));
        if (self::isConcurrencyConflict($e)) {
            self::log($context, $cid, 'conflict', $e);
            return ['kind' => 'busy', 'message' => self::BUSY_MESSAGE, 'reference' => $reference, 'correlation_id' => $cid];
        }
        $message = trim($e->getMessage());
        if ($allowValidationMessage && in_array(get_class($e), self::USER_MESSAGE_CLASSES, true) && $message !== '' && strlen($message) <= 300
            && !preg_match(self::INTERNAL_TEXT, $message)) {
            return ['kind' => 'validation', 'message' => $message, 'reference' => $reference, 'correlation_id' => $cid];
        }
        self::log($context, $cid, 'error', $e);
        return ['kind' => 'error', 'message' => self::GENERIC_MESSAGE . ' Reference: ' . $reference . '.', 'reference' => $reference, 'correlation_id' => $cid];
    }

    /**
     * D-1c: response of the Student Portal JSON endpoints (cancel-payment) on an unexpected error. Same HTTP status
     * and error code as before (500, SERVER_ERROR); the message is always generic with a reference, never the
     * exception text. Frozen module: security fix only.
     * @return array{status:int, body:array<string,mixed>}
     */
    public static function studentJsonFailure(Throwable $e, string $context): array
    {
        $safe = self::forUser($e, $context, false);
        if ($safe['kind'] !== 'error') {
            // forUser() logs only unexpected errors; a generic page also logs the conflicts it hides.
            self::log($context, $safe['correlation_id'], $safe['kind'], $e);
        }
        return ['status' => 500, 'body' => ['success' => false, 'error' => 'SERVER_ERROR',
            'message' => self::GENERIC_MESSAGE . ' Reference: ' . $safe['reference'] . '.', 'reference' => $safe['reference']]];
    }

    /**
     * D-1c: text of the Student Portal resume-payment page on an unexpected error (it ends with die()).
     * Always generic with a reference, HTML-escaped; never the exception text.
     */
    public static function studentTextFailure(Throwable $e, string $context, string $prefix): string
    {
        $safe = self::forUser($e, $context, false);
        if ($safe['kind'] !== 'error') {
            self::log($context, $safe['correlation_id'], $safe['kind'], $e);
        }
        return htmlspecialchars($prefix . ': ' . self::GENERIC_MESSAGE . ' Reference: ' . $safe['reference'] . '.', ENT_QUOTES, 'UTF-8');
    }

    /**
     * D-1c: response of the bank-statement import. Same statuses as before: database errors 500, other failures
     * 400. Database errors and unexpected errors get a generic message with a reference (detail in the server log).
     * The import's own plain messages written for Accounting (for example "This bank statement has already been
     * uploaded.") are kept, through the same vetted rule as the cashier pages.
     * @return array{status:int, body:array<string,mixed>}
     */
    public static function bankImportFailure(Throwable $e): array
    {
        $isDatabase = false;
        for ($x = $e; $x !== null; $x = $x->getPrevious()) if ($x instanceof PDOException) { $isDatabase = true; break; }
        $safe = self::forUser($e, 'bank-statement-import', !$isDatabase);
        if ($isDatabase && $safe['kind'] === 'busy') {
            $message = self::BUSY_MESSAGE . ' Reference: ' . $safe['reference'] . '.';
        } elseif ($isDatabase) {
            $message = 'The statement could not be saved. Please try again. Reference: ' . $safe['reference'] . '.';
        } else {
            $message = $safe['message'];
        }
        return ['status' => $isDatabase ? 500 : 400, 'body' => ['success' => false, 'error' => 'IMPORT_FAILED', 'message' => $message, 'reference' => $safe['reference']]];
    }

    /** Store the safe message for the next page view (one time). */
    public static function flash(string $page, array $safe): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['payment_safe_error'][$page] = ['kind' => $safe['kind'], 'message' => $safe['message']];
        }
    }

    /** Read and clear the flashed message for this page. @return array{kind:string,message:string}|null */
    public static function takeFlash(string $page): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION['payment_safe_error'][$page])) {
            return null;
        }
        $value = $_SESSION['payment_safe_error'][$page];
        unset($_SESSION['payment_safe_error'][$page]);
        return is_array($value) ? ['kind' => (string) ($value['kind'] ?? 'error'), 'message' => (string) ($value['message'] ?? '')] : null;
    }

    /** Pop-up markup for a flashed message (icon dialog through sms-popup; text is JSON-encoded, never raw HTML). */
    public static function popupScript(?array $flash): string
    {
        if ($flash === null || $flash['message'] === '') {
            return '';
        }
        $type = $flash['kind'] === 'busy' ? 'warning' : 'error';
        $payload = json_encode(['message' => $flash['message'], 'type' => $type], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        return '<script>document.addEventListener("DOMContentLoaded",function(){var p=' . $payload . ';'
            . 'if(window.smsPopup&&typeof window.smsPopup.notify==="function"){window.smsPopup.notify({type:p.type,message:p.message});}else{window.alert(p.message);}});</script>';
    }

    private static function log(string $context, string $cid, string $kind, Throwable $e): void
    {
        $driver = $e instanceof PDOException ? (string) ($e->errorInfo[1] ?? '') : '';
        error_log(sprintf('[payment:%s] correlation_id=%s kind=%s class=%s code=%s driver=%s message=%s at %s:%d',
            $context, $cid, $kind, get_class($e), (string) $e->getCode(), $driver, str_replace(["\r", "\n"], ' ', $e->getMessage()), $e->getFile(), $e->getLine()));
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
