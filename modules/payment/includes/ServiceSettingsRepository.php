<?php
declare(strict_types=1);

/**
 * Phase 4A (S0-6 / Closes V-09): Service-Owned Settings Repository.
 *
 * Enforces strict service ownership over configuration keys previously co-located in
 * `payment_gateway_settings`:
 * - OWNER_PAYMENT_GATEWAY -> `payment_gateway_config`
 * - OWNER_OCR_SERVICE     -> `ocr_service_config`
 * - OWNER_FEE_POLICY      -> `fee_policy_config`
 *
 * During Stage 0 Strangler transition:
 * - Reads from the owning service table when present (with automatic read fallback to
 *   `payment_gateway_settings` if the S0-6 migration has not been applied yet or on SQLite tests).
 * - Writes to the owning service table AND dual-writes to `payment_gateway_settings` so legacy
 *   read adapters stay consistent until microservice extraction completes.
 * - Cross-owner key access is strictly refused with ServiceSettingsBoundaryException.
 */
final class ServiceSettingsBoundaryException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

final class ServiceSettingsRepository
{
    public const OWNER_PAYMENT_GATEWAY = 'payment_gateway';
    public const OWNER_OCR_SERVICE = 'ocr_service';
    public const OWNER_FEE_POLICY = 'fee_policy';

    /** @var array<string,string> */
    private const OWNER_TABLES = [
        self::OWNER_PAYMENT_GATEWAY => 'payment_gateway_config',
        self::OWNER_OCR_SERVICE => 'ocr_service_config',
        self::OWNER_FEE_POLICY => 'fee_policy_config',
    ];

    /** @var array<string,bool> */
    private array $tableExistsCache = [];

    public function __construct(private readonly PDO $pdo) {}

    public static function ownerForKey(string $key): string
    {
        $k = trim($key);
        if (str_starts_with($k, 'ocr_')) {
            return self::OWNER_OCR_SERVICE;
        }
        if ($k === 'fee_policy' || str_starts_with($k, 'fee_policy_')) {
            return self::OWNER_FEE_POLICY;
        }
        return self::OWNER_PAYMENT_GATEWAY;
    }

    public function get(string $owner, string $key, ?string $default = null): ?string
    {
        $this->assertOwnerAllowed($owner, $key);
        $table = self::OWNER_TABLES[$owner];

        if ($this->tableExists($table)) {
            $stmt = $this->pdo->prepare("SELECT setting_value FROM `{$table}` WHERE setting_key = ? LIMIT 1");
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            if ($val !== false) {
                return $val === null ? $default : (string) $val;
            }
        }

        // Stage 0 backward-compatible fallback to legacy payment_gateway_settings
        if ($this->tableExists('payment_gateway_settings')) {
            $stmt = $this->pdo->prepare('SELECT setting_value FROM payment_gateway_settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            if ($val !== false) {
                return $val === null ? $default : (string) $val;
            }
        }

        return $default;
    }

    /**
     * Reads all keys owned by the specified service.
     *
     * @return array<string,string>
     */
    public function getAll(string $owner): array
    {
        if (!isset(self::OWNER_TABLES[$owner])) {
            throw new ServiceSettingsBoundaryException('INVALID_SETTINGS_OWNER', "Unknown settings owner '{$owner}'.");
        }
        $table = self::OWNER_TABLES[$owner];

        if ($this->tableExists($table)) {
            $rows = $this->pdo->query("SELECT setting_key, setting_value FROM `{$table}`")->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($rows !== []) {
                return array_map(static fn($v): string => (string) ($v ?? ''), $rows);
            }
        }

        // Stage 0 fallback filtered strictly to this owner's keyspace
        if (!$this->tableExists('payment_gateway_settings')) {
            return [];
        }
        $legacyRows = $this->pdo->query('SELECT setting_key, setting_value FROM payment_gateway_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $filtered = [];
        foreach ($legacyRows as $k => $v) {
            if (self::ownerForKey((string) $k) === $owner) {
                $filtered[(string) $k] = (string) ($v ?? '');
            }
        }
        return $filtered;
    }

    /**
     * Writes an owner-scoped setting into its dedicated service table and dual-writes to
     * `payment_gateway_settings` during Stage 0 compatibility.
     */
    public function put(string $owner, string $key, string $value, ?string $description = null): void
    {
        $this->assertOwnerAllowed($owner, $key);
        $table = self::OWNER_TABLES[$owner];
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        if ($this->tableExists($table)) {
            $this->upsertRow($table, $key, $value, $description, $isSqlite);
        }
        if ($this->tableExists('payment_gateway_settings')) {
            $this->upsertRow('payment_gateway_settings', $key, $value, $description, $isSqlite);
        }
    }

    /**
     * @param array<string,array{value:string,description?:string|null}> $entries
     */
    public function putMany(string $owner, array $entries): void
    {
        foreach ($entries as $key => $meta) {
            $this->put($owner, (string) $key, (string) $meta['value'], $meta['description'] ?? null);
        }
    }

    public function hasSplitTable(string $owner): bool
    {
        if (!isset(self::OWNER_TABLES[$owner])) {
            return false;
        }
        return $this->tableExists(self::OWNER_TABLES[$owner]);
    }

    private function assertOwnerAllowed(string $owner, string $key): void
    {
        if (!isset(self::OWNER_TABLES[$owner])) {
            throw new ServiceSettingsBoundaryException('INVALID_SETTINGS_OWNER', "Unknown settings owner '{$owner}'.");
        }
        $expectedOwner = self::ownerForKey($key);
        if ($expectedOwner !== $owner) {
            throw new ServiceSettingsBoundaryException(
                'SETTINGS_OWNER_VIOLATION',
                "Service '{$owner}' cannot access setting key '{$key}' owned by '{$expectedOwner}'."
            );
        }
    }

    private function upsertRow(string $table, string $key, string $value, ?string $description, bool $isSqlite): void
    {
        if ($description !== null && $this->tableHasColumn($table, 'description')) {
            $sql = $isSqlite
                ? "INSERT INTO `{$table}` (setting_key, setting_value, description) VALUES (?, ?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, description = excluded.description"
                : "INSERT INTO `{$table}` (setting_key, setting_value, description) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), description = VALUES(description)";
            $this->pdo->prepare($sql)->execute([$key, $value, $description]);
            return;
        }
        $sql = $isSqlite
            ? "INSERT INTO `{$table}` (setting_key, setting_value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value"
            : "INSERT INTO `{$table}` (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
        $this->pdo->prepare($sql)->execute([$key, $value]);
    }

    /** @var array<string,bool> */
    private array $columnExistsCache = [];

    private function tableHasColumn(string $table, string $column): bool
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $this->columnExistsCache)) {
            return $this->columnExistsCache[$cacheKey];
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $rows = $this->pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC);
                $found = false;
                foreach ($rows as $row) {
                    if (strcasecmp((string) ($row['name'] ?? ''), $column) === 0) {
                        $found = true;
                        break;
                    }
                }
                return $this->columnExistsCache[$cacheKey] = $found;
            }
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1'
            );
            $stmt->execute([$table, $column]);
            return $this->columnExistsCache[$cacheKey] = (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return $this->columnExistsCache[$cacheKey] = false;
        }
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1");
                $stmt->execute([$table]);
                $exists = (bool) $stmt->fetchColumn();
            } else {
                $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
                $stmt->execute([$table]);
                $exists = (bool) $stmt->fetchColumn();
            }
        } catch (Throwable) {
            $exists = false;
        }
        $this->tableExistsCache[$table] = $exists;
        return $exists;
    }
}
