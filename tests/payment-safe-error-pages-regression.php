<?php
declare(strict_types=1);
/*
 * D-1c regression (no database): the remaining pages never show raw exception text.
 *
 *   modules/student-portal/api/cancel-payment.php   -> PaymentSafeError::studentJsonFailure()  (always generic)
 *   modules/student-portal/api/resume-payment.php   -> PaymentSafeError::studentTextFailure()  (always generic)
 *   modules/payment/api/accounting/import-bank-statement.php -> PaymentSafeError::bankImportFailure()
 *
 * Part 1 checks the wiring in the page source (each catch uses exactly that builder, catches Throwable, and no
 * $e->getMessage() reaches the output). Part 2 feeds the builders the kinds of exceptions those pages can meet
 * (PDO errors with SQL text, deadlocks, PayMongo/runtime errors, PHP errors with file paths, and the import's
 * own Accounting messages) and checks exactly what the user would receive, plus the server log line.
 * Usage: php tests/payment-safe-error-pages-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
require_once $root . '/modules/payment/includes/PaymentSafeError.php';
$checks = 0;
function se(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) { echo "FAIL: $message\n"; exit(1); }
}
const RAW = '/SQLSTATE|1064|1213|SELECT|INSERT|payment_intent|\.php|Stack|PDOException|TypeError|sk_test|PayMongo returned|Call to/i';

// ------------------------------------------------------------ Part 1: wiring in the page source
$pages = [
    'modules/student-portal/api/cancel-payment.php' => 'PaymentSafeError::studentJsonFailure(',
    'modules/student-portal/api/resume-payment.php' => 'PaymentSafeError::studentTextFailure(',
    'modules/payment/api/accounting/import-bank-statement.php' => 'PaymentSafeError::bankImportFailure(',
];
foreach ($pages as $file => $builder) {
    $src = (string) file_get_contents("$root/$file");
    se(str_contains($src, 'PaymentSafeError.php') && str_contains($src, $builder), "$file: loads PaymentSafeError and uses $builder");
    se(!str_contains($src, '$e->getMessage()'), "$file: no \$e->getMessage() anywhere in the page");
    $last = strrpos($src, 'catch (');
    se($last !== false && str_starts_with(substr($src, $last), 'catch (Throwable $e)'), "$file: the final catch is catch (Throwable \$e)");
}

// ------------------------------------------------------------ Part 2: what the user receives
$log = tempnam(sys_get_temp_dir(), 'd1c_log_');
ini_set('log_errors', '1');
ini_set('error_log', $log);
$pdo = function (string $state, int $driver, string $text): PDOException {
    $e = new PDOException("SQLSTATE[$state]: General error: $driver $text");
    $e->errorInfo = [$state, $driver, $text];
    return $e;
};
$sqlError = $pdo('42S22', 1054, "Unknown column 'payment_intent' in 'SELECT payment_id FROM payments'");
$deadlock = $pdo('40001', 1213, 'Deadlock found when trying to get lock');
$payMongo = new RuntimeException('PayMongo returned an invalid checkout URL. sk_test_abc123');
$phpError = new TypeError('Call to a member function fetch() on null in D:\\app\\modules\\x.php:12');
$hasRef = static fn(string $m, string $ref): bool => (bool) preg_match('/Reference: [0-9A-F]{8}\./', $m) && str_contains($m, $ref);

// cancel-payment: always generic, 500 / SERVER_ERROR as before
foreach (['SQL error' => $sqlError, 'deadlock' => $deadlock, 'PayMongo error' => $payMongo, 'PHP error' => $phpError] as $label => $e) {
    $r = PaymentSafeError::studentJsonFailure($e, 'student-cancel-payment');
    se($r['status'] === 500 && $r['body']['success'] === false && $r['body']['error'] === 'SERVER_ERROR', "cancel-payment ($label): same status and error code as before");
    se(!preg_match(RAW, json_encode($r['body'])) && $hasRef($r['body']['message'], $r['body']['reference']),
        "cancel-payment ($label): generic message with a reference, no raw text");
}
// resume-payment: always generic text, HTML-escaped
foreach (['SQL error' => $sqlError, 'PayMongo error' => $payMongo, 'PHP error' => $phpError, 'markup' => new RuntimeException('<script>alert(1)</script>')] as $label => $e) {
    $t = PaymentSafeError::studentTextFailure($e, 'student-resume-payment', 'Error processing resume payment');
    se(str_starts_with($t, 'Error processing resume payment: Something went wrong.') && !preg_match(RAW, $t) && !str_contains($t, '<script')
        && (bool) preg_match('/Reference: [0-9A-F]{8}\./', $t), "resume-payment ($label): generic escaped text with a reference");
}
// bank import: database 500 generic; own Accounting messages kept (400); anything else generic (400)
$r = PaymentSafeError::bankImportFailure($sqlError);
se($r['status'] === 500 && str_starts_with($r['body']['message'], 'The statement could not be saved. Please try again.') && $hasRef($r['body']['message'], $r['body']['reference'])
    && !preg_match(RAW, json_encode($r['body'])), 'bank import: database error -> 500, generic message with a reference');
$r = PaymentSafeError::bankImportFailure($deadlock);
se($r['status'] === 500 && str_starts_with($r['body']['message'], PaymentSafeError::BUSY_MESSAGE) && $hasRef($r['body']['message'], $r['body']['reference']),
    'bank import: deadlock -> 500 with the busy message and a reference');
foreach (['This bank statement has already been uploaded.', 'Unsupported AUB CSV columns. Expected Date, Time, Reference, Description, Amount. Import was rolled back.',
          'No new AUB transactions were found in the CSV. Import was rolled back.'] as $own) {
    $r = PaymentSafeError::bankImportFailure(new Exception($own));
    se($r['status'] === 400 && $r['body']['message'] === $own, "bank import: Accounting message kept: $own");
}
foreach (['PHP error' => $phpError, 'value error' => new ValueError('fgetcsv(): Argument #3 ($separator) must be a single character'),
          'runtime with SQL text' => new RuntimeException('SQLSTATE[HY000]: 2006 MySQL server has gone away'),
          'wrapped database error' => new RuntimeException('Import failed', 0, $sqlError)] as $label => $e) {
    $r = PaymentSafeError::bankImportFailure($e);
    se(!preg_match(RAW, json_encode($r['body'])) && str_contains($r['body']['message'], 'Reference: '), "bank import ($label): generic message with a reference, no raw text");
}

// bank import: the kept Accounting messages never echo file content (CSV column names, cell values, file name),
// and the page inserts the message as text, never as HTML.
$svc = (string) file_get_contents("$root/modules/payment/includes/bank_recon/BankReconciliationService.php");
preg_match_all('/throw new \w+\((.*?)\);/s', $svc, $throws);
se(count($throws[1]) >= 7, 'bank import: the service throw sites were found');
foreach ($throws[1] as $arg) {
    se((bool) preg_match('/^(\'[^\'$]*\'|"[^"${]*")$/', trim($arg)), 'bank import: service message is a fixed literal (no file content echoed): ' . trim($arg));
}
$page = (string) file_get_contents("$root/modules/payment/pages/accounting/bank-reconciliation.php");
$js = (string) file_get_contents("$root/modules/payment/assets/js/bank-reconciliation-workspace.js");
se((str_contains($js, 'window.smsPopup.notify(') || (bool) preg_match('/function showAlert\(type, message\)\s*\{[^}]*document\.createTextNode\(message\)/s', $page))
    && !preg_match('/innerHTML\s*=[^;]*message/', $page)
    && !preg_match('/innerHTML\s*=[^;]*message/', $js), 'bank reconciliation page & workspace JS: error messages render via smsPopup/text, never innerHTML');

// detail goes to the server log, under the reference the user sees
$r = PaymentSafeError::studentJsonFailure($sqlError, 'student-cancel-payment');
$logText = (string) file_get_contents($log);
se(str_contains($logText, '[payment:student-cancel-payment] correlation_id=') && str_contains($logText, "Unknown column 'payment_intent'"),
    'server log keeps the full detail with a correlation id');
se((bool) preg_match('/correlation_id=' . strtolower($r['body']['reference']) . '/i', $logText), 'the reference the user sees is the start of the logged correlation id');
@unlink($log);

echo "PASS: $checks safe-error checks for cancel-payment, resume-payment, and bank-statement import.\n";
