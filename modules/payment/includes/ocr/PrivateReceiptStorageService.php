<?php
declare(strict_types=1);

final class ReceiptStorageException extends RuntimeException {}

final class PrivateReceiptStorageService
{
    public const PREFIX = 'private-receipt:';
    public const DB_PREFIX = 'db-receipt:';
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const TABLE_SQL = 'CREATE TABLE IF NOT EXISTS payment_receipt_files (
        file_id CHAR(48) NOT NULL PRIMARY KEY,
        mime_type VARCHAR(20) NOT NULL,
        byte_size INT UNSIGNED NOT NULL,
        sha256 CHAR(64) NOT NULL,
        content MEDIUMBLOB NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** With a PDO, receipts live in payment_db, because files in the container do not survive a deploy. */
    public function __construct(private readonly ?string $configuredRoot = null, private readonly ?PDO $pdo = null) {}

    /** @return array{status:string,readable:bool,writable:bool,outside_application:bool} */
    public function configurationStatus(bool $testWrite = false): array
    {
        if ($this->pdo !== null) {
            try {
                $this->ensureTable();
                return ['status'=>'CONFIGURED','readable'=>true,'writable'=>true,'outside_application'=>true];
            } catch(Throwable) {
                return ['status'=>'NOT_CONFIGURED','readable'=>false,'writable'=>false,'outside_application'=>true];
            }
        }
        try {
            $root=$this->privateRoot(false);
            $writable=is_writable($root);
            if($testWrite&&$writable){
                $probe=$root.DIRECTORY_SEPARATOR.'.sms2-ocr-write-probe-'.bin2hex(random_bytes(8));
                $written=@file_put_contents($probe,'probe',LOCK_EX);
                $writable=$written===5&&is_file($probe);
                if(is_file($probe))@unlink($probe);
            }
            return ['status'=>$writable?'CONFIGURED':'NOT_WRITABLE','readable'=>is_readable($root),'writable'=>$writable,'outside_application'=>true];
        } catch(Throwable) {
            return ['status'=>'NOT_CONFIGURED','readable'=>false,'writable'=>false,'outside_application'=>false];
        }
    }

    /** @param array<string,mixed> $upload */
    public function store(array $upload): string
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new ReceiptStorageException('RECEIPT_UPLOAD_FAILED');
        $temporary = (string) ($upload['tmp_name'] ?? '');
        $size = (int) ($upload['size'] ?? 0);
        if ($size < 1 || $size > self::MAX_BYTES || !is_uploaded_file($temporary)) throw new ReceiptStorageException('RECEIPT_SIZE_INVALID');

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);
        if (!is_string($mime) || !isset(self::MIME_EXTENSIONS[$mime])) throw new ReceiptStorageException('RECEIPT_TYPE_INVALID');
        $imageInfo = @getimagesize($temporary);
        if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mime || $imageInfo[0] < 1 || $imageInfo[1] < 1) {
            throw new ReceiptStorageException('RECEIPT_IMAGE_INVALID');
        }
        $bytes = file_get_contents($temporary);
        if ($bytes === false || (function_exists('imagecreatefromstring') && @imagecreatefromstring($bytes) === false)) {
            throw new ReceiptStorageException('RECEIPT_IMAGE_INVALID');
        }

        if ($this->pdo !== null) return $this->saveToDatabase($bytes, $mime);

        $root = $this->privateRoot(true);
        $name = bin2hex(random_bytes(24)) . '.' . self::MIME_EXTENSIONS[$mime];
        $destination = $root . DIRECTORY_SEPARATOR . $name;
        if (!move_uploaded_file($temporary, $destination)) throw new ReceiptStorageException('RECEIPT_STORE_FAILED');
        @chmod($destination, 0640);
        return self::PREFIX . $name;
    }

    /**
     * Validates raw image bytes using the canonical storage policy (<= MAX_BYTES, JPEG/PNG/WebP,
     * valid image geometry and decode) and persists exclusively in the database receipt store.
     */
    public function storeBytes(string $bytes): string
    {
        $size = strlen($bytes);
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new ReceiptStorageException('RECEIPT_SIZE_INVALID');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !isset(self::MIME_EXTENSIONS[$mime])) {
            throw new ReceiptStorageException('RECEIPT_TYPE_INVALID');
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mime || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1) {
            throw new ReceiptStorageException('RECEIPT_IMAGE_INVALID');
        }
        if (function_exists('imagecreatefromstring') && @imagecreatefromstring($bytes) === false) {
            throw new ReceiptStorageException('RECEIPT_IMAGE_INVALID');
        }

        if ($this->pdo === null) {
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        }

        return $this->saveToDatabase($bytes, $mime);
    }

    /** @return array{bytes:string,mime:string,extension:string,modified:int,legacy:bool} */
    public function read(string $reference): array
    {
        if (str_starts_with($reference, self::DB_PREFIX)) return $this->readFromDatabase($reference);
        $resolved = $this->resolve($reference);
        $bytes = file_get_contents($resolved['path']);
        if ($bytes === false) throw new ReceiptStorageException('RECEIPT_NOT_FOUND');
        return ['bytes' => $bytes, 'mime' => $resolved['mime'], 'extension' => $resolved['extension'],
            'modified' => (int) (filemtime($resolved['path']) ?: 0), 'legacy' => $resolved['legacy']];
    }

    /** @return array{path:string,mime:string,extension:string,legacy:bool} */
    public function resolve(string $reference): array
    {
        if (str_starts_with($reference, self::PREFIX)) {
            $name = substr($reference, strlen(self::PREFIX));
            if (!preg_match('/^[a-f0-9]{48}\.(?:jpg|png|webp)$/', $name)) throw new ReceiptStorageException('RECEIPT_REFERENCE_INVALID');
            $root = $this->privateRoot(false);
            $path = realpath($root . DIRECTORY_SEPARATOR . $name);
            if ($path === false || !$this->isWithin($path, $root) || !is_file($path) || !is_readable($path)) throw new ReceiptStorageException('RECEIPT_NOT_FOUND');
            return $this->resolved($path, false);
        }

        // Read-only compatibility for receipts created before private storage.
        $legacyRoot = realpath(ROOT_PATH . '/uploads/receipts');
        $candidate = realpath(ROOT_PATH . '/' . ltrim(str_replace('\\', '/', $reference), '/'));
        if ($legacyRoot === false || $candidate === false || !$this->isWithin($candidate, $legacyRoot) || !is_file($candidate)) {
            throw new ReceiptStorageException('RECEIPT_NOT_FOUND');
        }
        return $this->resolved($candidate, true);
    }

    public function discardNew(string $reference): void
    {
        if(str_starts_with($reference,self::DB_PREFIX)){
            try{$this->pdo?->prepare('DELETE FROM payment_receipt_files WHERE file_id=?')->execute([substr($reference,strlen(self::DB_PREFIX))]);}catch(Throwable){}
            return;
        }
        if(!str_starts_with($reference,self::PREFIX))return;
        try{$resolved=$this->resolve($reference);if(!$resolved['legacy'])@unlink($resolved['path']);}catch(Throwable){}
    }

    private function saveToDatabase(string $bytes, string $mime): string
    {
        $id = bin2hex(random_bytes(24));
        try {
            $this->ensureTable();
            $stmt = $this->pdo->prepare('INSERT INTO payment_receipt_files (file_id,mime_type,byte_size,sha256,content) VALUES (?,?,?,?,?)');
            $stmt->bindValue(1, $id);
            $stmt->bindValue(2, $mime);
            $stmt->bindValue(3, strlen($bytes), PDO::PARAM_INT);
            $stmt->bindValue(4, hash('sha256', $bytes));
            $stmt->bindValue(5, $bytes, PDO::PARAM_LOB);
            $stmt->execute();
        } catch (PDOException $e) {
            error_log('Receipt could not be saved to the database: ' . $e->getCode());
            throw new ReceiptStorageException('RECEIPT_STORE_FAILED');
        }
        return self::DB_PREFIX . $id;
    }

    /** @return array{bytes:string,mime:string,extension:string,modified:int,legacy:bool} */
    private function readFromDatabase(string $reference): array
    {
        $id = substr($reference, strlen(self::DB_PREFIX));
        if (!preg_match('/^[a-f0-9]{48}$/', $id)) throw new ReceiptStorageException('RECEIPT_REFERENCE_INVALID');
        if ($this->pdo === null) throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        try {
            $stmt = $this->pdo->prepare('SELECT mime_type,sha256,content,created_at FROM payment_receipt_files WHERE file_id=? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Receipt could not be read from the database: ' . $e->getCode());
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        }
        if (!$row) throw new ReceiptStorageException('RECEIPT_NOT_FOUND');
        $bytes = is_resource($row['content']) ? (string) stream_get_contents($row['content']) : (string) $row['content'];
        $mime = (string) $row['mime_type'];
        if (!isset(self::MIME_EXTENSIONS[$mime]) || !hash_equals((string) $row['sha256'], hash('sha256', $bytes))) {
            throw new ReceiptStorageException('RECEIPT_NOT_FOUND');
        }
        return ['bytes' => $bytes, 'mime' => $mime, 'extension' => self::MIME_EXTENSIONS[$mime],
            'modified' => (int) (strtotime((string) $row['created_at']) ?: 0), 'legacy' => false];
    }

    private function ensureTable(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM payment_receipt_files LIMIT 1');
            return;
        } catch (PDOException) {
            // First use on this database.
        }
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        try {
            $this->pdo->exec(self::TABLE_SQL);
        } catch (PDOException $e) {
            error_log('Receipt table could not be created: ' . $e->getCode());
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        }
    }

    private function privateRoot(bool $create): string
    {
        $configured = trim((string) ($this->configuredRoot ?? getenv('PAYMENT_PRIVATE_RECEIPT_ROOT')));
        if ($configured === '' || preg_match('~^(?:[A-Za-z]:[\\\\/]|[\\\\/]{2}|/)~', $configured) !== 1) {
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_NOT_CONFIGURED');
        }
        if ($this->isWithin($configured, ROOT_PATH) || $this->samePath($configured, ROOT_PATH)) {
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNSAFE');
        }
        if ($create && !is_dir($configured) && !mkdir($configured, 0750, true)) throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        $root = realpath($configured);
        if ($root === false || !is_dir($root) || !is_readable($root) || ($create && !is_writable($root))) {
            throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNAVAILABLE');
        }
        $applicationRoot=realpath(ROOT_PATH)?:ROOT_PATH;
        if($this->isWithin($root,$applicationRoot)||$this->samePath($root,$applicationRoot))throw new ReceiptStorageException('PRIVATE_RECEIPT_STORAGE_UNSAFE');
        return $root;
    }

    /** @return array{path:string,mime:string,extension:string,legacy:bool} */
    private function resolved(string $path, bool $legacy): array
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mime) || !isset(self::MIME_EXTENSIONS[$mime]) || @getimagesize($path) === false) throw new ReceiptStorageException('RECEIPT_IMAGE_INVALID');
        return ['path' => $path, 'mime' => $mime, 'extension' => self::MIME_EXTENSIONS[$mime], 'legacy' => $legacy];
    }

    private function isWithin(string $path, string $root): bool
    {
        $path = strtolower(str_replace('\\', '/', $path));
        $root = rtrim(strtolower(str_replace('\\', '/', $root)), '/');
        return str_starts_with($path, $root . '/');
    }

    private function samePath(string $a, string $b): bool
    {
        return rtrim(strtolower(str_replace('\\', '/', $a)), '/') === rtrim(strtolower(str_replace('\\', '/', $b)), '/');
    }
}
