<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/modules/payment/includes/ocr/PrivateReceiptStorageService.php';

$checks = 0;
function rcheck(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function rfails(callable $call, string $code): bool { try { $call(); return false; } catch (ReceiptStorageException $e) { return $e->getMessage() === $code; } }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$service = new PrivateReceiptStorageService(null, $pdo);
rcheck($service->configurationStatus()['status'] === 'NOT_CONFIGURED', 'A missing table is reported');
$pdo->exec('CREATE TABLE payment_receipt_files (file_id TEXT PRIMARY KEY, mime_type TEXT, byte_size INTEGER, sha256 TEXT, content BLOB, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
rcheck($service->configurationStatus()['status'] === 'CONFIGURED', 'An existing table is reported ready');

$fill = static function (string $bytes, string $mime) use ($pdo): string {
    $id = bin2hex(random_bytes(24));
    $s = $pdo->prepare('INSERT INTO payment_receipt_files (file_id,mime_type,byte_size,sha256,content) VALUES (?,?,?,?,?)');
    $s->bindValue(1, $id); $s->bindValue(2, $mime); $s->bindValue(3, strlen($bytes), PDO::PARAM_INT); $s->bindValue(4, hash('sha256', $bytes)); $s->bindValue(5, $bytes, PDO::PARAM_LOB);
    $s->execute();
    return PrivateReceiptStorageService::DB_PREFIX . $id;
};
$binary = random_bytes(4096) . "\0\xFF\xD8'\"\\";
$reference = $fill($binary, 'image/jpeg');
$read = $service->read($reference);
rcheck($read['bytes'] === $binary, 'Binary data comes back unchanged');
rcheck($read['mime'] === 'image/jpeg' && $read['extension'] === 'jpg' && $read['legacy'] === false, 'Type comes back');

$pdo->prepare('UPDATE payment_receipt_files SET content=? WHERE file_id=?')->execute(['changed', substr($reference, strlen(PrivateReceiptStorageService::DB_PREFIX))]);
rcheck(rfails(fn() => $service->read($reference), 'RECEIPT_NOT_FOUND'), 'A changed file is not served');
$other = $fill('x', 'image/svg+xml');
rcheck(rfails(fn() => $service->read($other), 'RECEIPT_NOT_FOUND'), 'A disallowed type is not served');
foreach (['db-receipt:../../etc/passwd', 'db-receipt:', "db-receipt:' OR 1=1 -- "] as $bad) {
    rcheck(rfails(fn() => $service->read($bad), 'RECEIPT_REFERENCE_INVALID'), "Rejected reference: $bad");
}
rcheck(rfails(fn() => $service->read(PrivateReceiptStorageService::DB_PREFIX . str_repeat('a', 48)), 'RECEIPT_NOT_FOUND'), 'An unknown file is reported missing');
rcheck(rfails(fn() => (new PrivateReceiptStorageService())->read($reference), 'PRIVATE_RECEIPT_STORAGE_UNAVAILABLE'), 'A database receipt needs the database');

$keep = $fill('keep', 'image/png');
$service->discardNew($keep);
rcheck(rfails(fn() => $service->read($keep), 'RECEIPT_NOT_FOUND'), 'A failed submission removes its file');
rcheck(rfails(fn() => $service->store(['error' => UPLOAD_ERR_NO_FILE]), 'RECEIPT_UPLOAD_FAILED'), 'A failed upload is refused');
rcheck(rfails(fn() => $service->store(['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__, 'size' => 10]), 'RECEIPT_SIZE_INVALID'), 'A file that was not uploaded is refused');

// Older file receipts stay readable through the same call.
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms2-receipt-' . bin2hex(random_bytes(6));
mkdir($dir, 0750, true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$name = str_repeat('b', 48) . '.png';
file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $png);
$fileRead = (new PrivateReceiptStorageService($dir, $pdo))->read(PrivateReceiptStorageService::PREFIX . $name);
rcheck($fileRead['bytes'] === $png && $fileRead['modified'] > 0, 'Older private file receipts stay readable');
unlink($dir . DIRECTORY_SEPARATOR . $name);
rmdir($dir);

$read = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
foreach (['modules/student-portal/pages/student-concern-portal.php' => 'new PrivateReceiptStorageService(null, $pdo)',
    'modules/payment/api/accounting/view-receipt.php' => 'new PrivateReceiptStorageService(null, $pdo)',
    'modules/payment/api/accounting/ocr-scan-concern.php' => 'new PrivateReceiptStorageService(null,$pdo)',
    'modules/payment/includes/OcrTechnicalStatusService.php' => 'new PrivateReceiptStorageService(null, $this->pdo)'] as $file => $call) {
    rcheck(str_contains($read($file), $call), "$file uses database storage");
}
$viewer = $read('modules/payment/api/accounting/view-receipt.php');
rcheck(strpos($viewer, 'ensurePaymentAccess') < strpos($viewer, '->read('), 'Access is checked before a receipt is read');
rcheck(str_contains($viewer, 'X-Content-Type-Options: nosniff') && str_contains($viewer, 'private, no-store'), 'Receipts are not cached or sniffed');
rcheck(str_contains($read('modules/payment/includes/ocr/ReceiptOcrProcessor.php'), '$this->storage->read('), 'OCR reads through the same call');
rcheck(str_contains($read('modules/payment/database/migrations/add_payment_receipt_files.sql'), 'CREATE TABLE IF NOT EXISTS `payment_receipt_files`'), 'A safe migration exists');
rcheck(str_contains($read('modules/payment/pages/accounting/payment-concern-portal.php'), 'The receipt file is no longer available.'), 'Reviewers see why a lost receipt is missing');

$guard = $read('modules/payment/includes/ocr/OcrUsageGuardService.php');
$mark = substr($guard, (int) strpos($guard, 'function markProviderCalled'), (int) strpos($guard, 'function succeed') - (int) strpos($guard, 'function markProviderCalled'));
rcheck(!str_contains($mark, 'UPDATE ocr_usage_months'), 'Calling the provider does not break the month totals rule');
rcheck(str_contains($guard, 'consumed_units=consumed_units+1,successful_units=successful_units+1'), 'A success counts as consumed and successful together');
rcheck(str_contains($guard, 'consumed_units=consumed_units+1,failed_units=failed_units+1'), 'A failure counts as consumed and failed together');

echo "PASS payment-receipt-database-storage-regression ($checks checks)\n";
