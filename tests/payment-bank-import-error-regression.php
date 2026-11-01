<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentBankImportError.php';
require_once dirname(__DIR__) . '/modules/payment/includes/bank_recon/BankReconciliationService.php';

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
};

$known = [
    'File not found.',
    'This bank statement has already been uploaded.',
    'Could not read CSV file.',
    'Unsupported AUB CSV columns. Expected Date, Time, Reference, Description, Amount. Import was rolled back.',
    'AUB CSV contains an invalid date, time, reference or amount. Import was rolled back.',
    'AUB CSV contains an incomplete transaction row. Import was rolled back.',
    'No new AUB transactions were found in the CSV. Import was rolled back.',
];
foreach ($known as $message) {
    $check(PaymentBankImportError::response(new BankStatementValidationException($message)) === [400, $message], 'Known validation response preserved');
}
foreach ([new Exception('SQLSTATE[HY000] secret-dsn'), new PDOException('SQLSTATE[HY000] secret-dsn'), new Error('internal path'), new Exception('File not found.')] as $error) {
    [$status, $message] = PaymentBankImportError::response($error);
    $check($status === 503 && $message === 'Bank statement import is temporarily unavailable.', 'Internal error details withheld');
}
$source = (string) file_get_contents(dirname(__DIR__) . '/modules/payment/api/accounting/import-bank-statement.php');
$check(str_contains($source, 'PaymentBankImportError::response($e)') && !str_contains($source, '$e->getMessage()'), 'Import endpoint uses sanitized response');

// Exercise the real import service against memory-only SQLite and a disposable CSV.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE bank_statements (id INTEGER PRIMARY KEY, source_bank TEXT, filename TEXT, file_hash TEXT, uploaded_by INTEGER, status TEXT, row_count INTEGER)');
$pdo->exec('CREATE TABLE bank_statement_rows (id INTEGER PRIMARY KEY, statement_id INTEGER, transaction_date TEXT, transaction_time TEXT, reference_number TEXT, description TEXT, amount TEXT, raw_row_data TEXT)');
$csv = tempnam(sys_get_temp_dir(), 'payment-bank-');
if ($csv === false) throw new RuntimeException('Could not create disposable CSV.');
try {
    file_put_contents($csv, "Bad,Header\n");
    $service = new BankReconciliationService($pdo);
    try {
        $service->importAUBStatement($csv, 1, 'synthetic.csv');
        $check(false, 'Invalid header rejected');
    } catch (BankStatementValidationException $e) {
        $check(PaymentBankImportError::response($e)[0] === 400, 'Invalid header remains a safe client error');
        $check((int) $pdo->query('SELECT COUNT(*) FROM bank_statements')->fetchColumn() === 0, 'Invalid import rolled back');
    }
    file_put_contents($csv, "Date,Time,Reference,Description,Amount\n2026-11-01,12:00:00,TEST-1,Synthetic,25.00\n");
    $result = $service->importAUBStatement($csv, 1, 'synthetic.csv');
    $check($result['success'] === true && $result['rows_imported'] === 1, 'Valid synthetic CSV imported');
    try {
        $service->importAUBStatement($csv, 1, 'synthetic.csv');
        $check(false, 'Duplicate import rejected');
    } catch (BankStatementValidationException $e) {
        $check(PaymentBankImportError::response($e)[0] === 400, 'Duplicate remains a safe client error');
    }
    $broken = new PDO('sqlite::memory:');
    $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        (new BankReconciliationService($broken))->importAUBStatement($csv, 1, 'synthetic.csv');
        $check(false, 'Missing database schema rejected');
    } catch (PDOException $e) {
        [$status, $message] = PaymentBankImportError::response($e);
        $check($status === 503 && !str_contains($message, 'bank_statements'), 'Database detail withheld');
    }
} finally {
    unlink($csv);
}
echo "Payment bank import error handling: {$checks} assertions passed.\n";
