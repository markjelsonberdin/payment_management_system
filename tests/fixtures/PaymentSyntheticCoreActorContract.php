<?php
declare(strict_types=1);

/**
 * Disposable Core actor contract only. This is not the authoritative Core
 * users schema and does not authenticate passwords or factors.
 */
final class PaymentSyntheticCoreActorContract
{
    public const ROLES = [
        101 => 'mis_admin',
        102 => 'accounting_admin',
        103 => 'accounting_officer',
        104 => 'cashier',
    ];

    public static function create(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role_key TEXT NOT NULL, status TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
        $actor = $pdo->prepare('INSERT INTO users (id, role_key, status) VALUES (?, ?, ?)');
        $epoch = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach (self::ROLES as $id => $role) {
            $actor->execute([$id, $role, 'active']);
            $epoch->execute(['user_kick_epoch_' . $id, '1']);
        }
        return $pdo;
    }

    public static function session(int $actorId, string $role, int $now): array
    {
        return [
            'user_id' => $actorId,
            'user_role_key' => $role,
            'login_at' => $now - 60,
            'last_activity' => $now - 5,
            'user_kick_epoch' => 1,
        ];
    }
}
