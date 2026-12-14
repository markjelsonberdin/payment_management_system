<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/module-controls.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentPersonnelService.php';

$checks = 0;
function mcheck(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function mthrows(string $class, callable $call): bool { try { $call(); return false; } catch (Throwable $e) { return $e instanceof $class; } }

$GLOBALS['__sms_settings_cache'] = ['min_password_length' => '8'];
$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, email TEXT UNIQUE, password_hash TEXT,
  full_name TEXT, role_key TEXT, status TEXT DEFAULT 'active', must_change_password INTEGER DEFAULT 0, failed_login_attempts INTEGER DEFAULT 0,
  locked_until TEXT, password_changed_at TEXT, last_login_at TEXT, last_seen_at TEXT, created_at TEXT, updated_at TEXT)");
$p->exec('CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, updated_at TEXT)');
$p->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, user_name TEXT, role_key TEXT, action TEXT,
  module_key TEXT, entity_type TEXT, entity_id INTEGER, detail TEXT, before_state TEXT, after_state TEXT, correlation_id TEXT UNIQUE,
  ip_address TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$add = static function (string $role, string $name, string $status = 'active') use ($p): int {
    $q = $p->prepare("INSERT INTO users (username,email,password_hash,full_name,role_key,status,created_at,updated_at) VALUES (?,?,?,?,?,?,'2026-11-03','2026-11-03')");
    $q->execute([$name, $name . '@example.test', password_hash('Mine!Pass123', PASSWORD_DEFAULT), $name, $role, $status]);
    return (int) $p->lastInsertId();
};
$service = new PaymentPersonnelService($p, new StructuredActivityAuditWriter($p), static fn(int $id): int => smsBumpUserKickEpoch($p, $id));
$row = static function (int $id) use ($p): array { $q = $p->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]); return $q->fetch() ?: []; };
$audit = static function (string $action, int $id) use ($p): int { $q = $p->prepare('SELECT COUNT(*) FROM activity_logs WHERE action=? AND entity_id=?'); $q->execute([$action, $id]); return (int) $q->fetchColumn(); };

$mis = $add('mis_admin', 'mis.one');
$other = $add('mis_admin', 'mis.two');
$cashier = $add('cashier', 'cash.one');
$student = $add('student', 'stud.one');
$super = $add('superadmin', 'super.one');
$actor = ['id' => $mis, 'name' => 'mis.one', 'role' => 'mis_admin'];
$input = ['full_name' => 'New Admin', 'username' => 'New.Admin', 'email' => 'new.admin@example.test', 'password' => 'Temp!Pass12', 'password_confirm' => 'Temp!Pass12', 'actor_password' => 'Mine!Pass123'];

// Creating
$before = count($service->listMisAdmins());
foreach ([
    'wrong creator password' => ['actor_password' => 'Wrong!Pass12'],
    'empty creator password' => ['actor_password' => ''],
    'mismatched confirmation' => ['password_confirm' => 'Other!Pass12'],
    'password under 8' => ['password' => 'Tmp!1a', 'password_confirm' => 'Tmp!1a'],
    'password over 64' => ['password' => str_repeat('Ab1!', 16) . 'x', 'password_confirm' => str_repeat('Ab1!', 16) . 'x'],
    'taken username' => ['username' => 'mis.two'],
    'taken email' => ['email' => 'mis.two@example.test'],
] as $case => $change) {
    mcheck(mthrows(InvalidArgumentException::class, fn() => $service->createMisAdmin(array_merge($input, $change), $actor)), "Rejected: $case");
}
mcheck(count($service->listMisAdmins()) === $before, 'Rejected attempts create nothing');
mcheck($audit('MIS_ADMIN_CONFIRMATION_FAILED', $mis) === 2, 'Failed password confirmations are recorded');
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->createMisAdmin(array_merge($input, ['role_key' => 'cashier']), $actor)), 'An extra role field is rejected');

$created = (int) $service->createMisAdmin($input, $actor)['user_id'];
$new = $row($created);
mcheck($new['role_key'] === 'mis_admin' && $new['status'] === 'active', 'The new account is an active MIS Admin');
mcheck((int) $new['must_change_password'] === 1, 'The new account must change its password at first login');
mcheck($new['username'] === 'new.admin' && password_verify('Temp!Pass12', (string) $new['password_hash']), 'Saved with a normalized username and hashed password');
mcheck($audit('PAYMENT_USER_CREATED', $created) === 1, 'Creating an MIS Admin is recorded');
$log = $p->query("SELECT after_state FROM activity_logs WHERE action='PAYMENT_USER_CREATED'")->fetchColumn();
mcheck(!str_contains((string) $log, 'Temp!Pass12') && !str_contains((string) $log, '$2y$'), 'The log holds no password');
$creatorOnly = ['id' => $cashier, 'name' => 'cash.one', 'role' => 'cashier'];
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->createMisAdmin(array_merge($input, ['username' => 'x.y', 'email' => 'x@example.test', 'actor_password' => 'Mine!Pass123']), $creatorOnly)), 'A password from another role does not confirm');

// Listing and scope
$names = array_column($service->listMisAdmins(), 'username');
mcheck(count($names) === 3 && array_diff($names, ['mis.one', 'mis.two', 'new.admin']) === [], 'The list shows MIS Admins only');
mcheck(!array_key_exists('password_hash', $service->listMisAdmins()[0]), 'The list exposes no password hash');
mcheck(!in_array('mis_admin', array_column($service->list(), 'role_key'), true), 'The staff list still excludes MIS Admins');
mcheck(mthrows(DomainException::class, fn() => $service->create(array_diff_key(array_merge($input, ['role_key' => 'mis_admin', 'username' => 'z.z', 'email' => 'z@example.test']), ['actor_password' => true]), $actor)), 'The staff form still cannot create an MIS Admin');
mcheck(mthrows(DomainException::class, fn() => $service->assignRole(['user_id' => $cashier, 'role_key' => 'mis_admin'], $actor)), 'Staff still cannot be promoted to MIS Admin');
foreach ([$cashier, $student, $super, 99999] as $outside) {
    mcheck(mthrows(DomainException::class, fn() => $service->setMisAdminStatus(['user_id' => $outside, 'reason' => 'other'], $actor, false)), 'Status change stays within MIS Admins');
    mcheck(mthrows(DomainException::class, fn() => $service->unlockMisAdmin(['user_id' => $outside], $actor)), 'Unlock stays within MIS Admins');
}

// Protection
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->setMisAdminStatus(['user_id' => $mis, 'reason' => 'other'], $actor, false)), 'You cannot deactivate yourself');
mcheck($row($mis)['status'] === 'active', 'Your account stays active');
$service->setMisAdminStatus(['user_id' => $other, 'reason' => 'other'], $actor, false);
mcheck($row($other)['status'] === 'inactive', 'Another MIS Admin can be deactivated');
$reasonLog = (string) $p->query("SELECT after_state FROM activity_logs WHERE action='PAYMENT_USER_DEACTIVATED' ORDER BY id DESC LIMIT 1")->fetchColumn();
mcheck((json_decode($reasonLog, true)['reason'] ?? '') === 'Other', 'The reason is recorded in the log');
$service->setMisAdminStatus(['user_id' => $other], $actor, true);
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->setMisAdminStatus(['user_id' => $other], $actor, false)), 'Deactivating needs a reason');
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->setMisAdminStatus(['user_id' => $other, 'reason' => 'made-up'], $actor, false)), 'Only listed reasons are accepted');
mcheck(mthrows(InvalidArgumentException::class, fn() => $service->setMisAdminStatus(['user_id' => $other, 'reason' => 'other'], $actor, true)), 'Activating takes no reason');
mcheck($row($other)['status'] === 'active', 'A refused deactivation changes nothing');
$service->setMisAdminStatus(['user_id' => $other, 'reason' => 'other'], $actor, false);
mcheck($audit('PAYMENT_USER_DEACTIVATED', $other) === 2, 'Each deactivation is recorded');
$q = $p->prepare('SELECT COUNT(*) FROM system_settings WHERE setting_key=?'); $q->execute([smsUserKickEpochKey($other)]);
mcheck((int) $q->fetchColumn() === 1, 'Deactivating ends their sessions');
$service->setMisAdminStatus(['user_id' => $created, 'reason' => 'other'], $actor, false);
$otherActor = ['id' => $other, 'name' => 'mis.two', 'role' => 'mis_admin'];
mcheck(mthrows(DomainException::class, fn() => $service->setMisAdminStatus(['user_id' => $mis, 'reason' => 'other'], $otherActor, false)), 'An inactive MIS Admin cannot deactivate the last active one');
mcheck($row($mis)['status'] === 'active', 'The last active MIS Admin stays active');
$service->setMisAdminStatus(['user_id' => $other], $actor, true);
mcheck($row($other)['status'] === 'active', 'An MIS Admin can be activated');

// Unlock
$p->prepare("UPDATE users SET status='locked', failed_login_attempts=3, locked_until='2099-01-01 00:00:00' WHERE id=?")->execute([$other]);
$service->setMisAdminStatus(['user_id' => $other], $actor, true);
mcheck($row($other)['status'] === 'locked', 'Activating does not remove a security lock');
$service->unlockMisAdmin(['user_id' => $other], $actor);
$unlocked = $row($other);
mcheck($unlocked['status'] === 'active' && (int) $unlocked['failed_login_attempts'] === 0 && $unlocked['locked_until'] === null, 'Unlock clears the lock');
mcheck($audit('PAYMENT_USER_UNLOCKED', $other) === 1, 'Unlocking is recorded');

// Maintenance from a server variable
putenv('SMS2_MAINTENANCE_MODE=1');
mcheck(smsIsSystemInMaintenance(), 'A server variable turns maintenance on without a database write');
mcheck(smsCanBypassSystemControls('mis_admin') && !smsCanBypassSystemControls('cashier') && !smsCanBypassSystemControls('student'), 'Only MIS Admin stays in during maintenance');
putenv('SMS2_MAINTENANCE_MODE');
$GLOBALS['__sms_settings_cache']['system_maintenance'] = '0';
mcheck(!smsIsSystemInMaintenance(), 'Without the variable, maintenance follows the saved setting');

// Wiring and cleanup
$read = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
$api = $read('modules/payment/api/mis_admin/payment-users.php');
mcheck(str_contains($api, "!== 'mis_admin'") && strpos($api, "!== 'mis_admin'") < strpos($api, 'switch ($action)'), 'The API checks for an active MIS Admin before any action');
mcheck(str_contains($api, "PaymentRateLimiter::throttle('create_mis_admin:user:'"), 'Creating an MIS Admin is rate limited');
foreach (['create_mis_admin' => 'payment_users.create', 'activate_mis_admin' => 'payment_users.activate', 'deactivate_mis_admin' => 'payment_users.deactivate', 'unlock_mis_admin' => 'payment_users.unlock', 'list_mis_admins' => 'payment_users.view'] as $action => $permission) {
    mcheck(preg_match("/case '$action':\s+requirePaymentPermission\('" . preg_quote($permission, '/') . "'\)/", $api) === 1, "$action needs $permission");
}
foreach (['accounting_admin', 'accounting_manager', 'accounting_officer', 'cashier', 'student', 'superadmin', 'admin', 'sms_admin'] as $role) {
    mcheck(!paymentRoleAllowsPermission($role, 'payment_users.create'), "$role cannot create accounts");
}
foreach (['superadmin', 'admin', 'sms_admin', 'registrar', 'hr', 'panel'] as $role) {
    mcheck(!smsCanUsePaymentSystem($role) && smsDefaultModulesForRole($role) === [], "$role gets nothing");
}
foreach (['smsIsGrantedAdminRole', 'smsHasGrantedModuleAdminAccess', 'requireAdminAccountSettings'] as $gone) {
    mcheck(!function_exists($gone), "$gone stays removed");
}
foreach (['config/perm_overrides.json', 'account/security.php', 'database/.installed', 'database/seed_accounts.php', 'database/install.php', 'scratch/MIS-1-admin-audit.md'] as $gone) {
    mcheck(!file_exists(ROOT_PATH . '/' . $gone), "$gone stays removed");
}
foreach (['login/reset-password.php', 'login/forgot-password.php', 'account/module-security.php', 'includes/captcha.php'] as $file) {
    $text = $read($file);
    mcheck(!str_contains($text, 'System Settings') && !str_contains($text, 'SMS 2 account'), "$file has no old wording");
}
mcheck(!preg_match("/'(grade-level-assignment|research-defense-scheduling|user-accounts|system-settings)' => 'fa-/", $read('includes/nav-icons.php')), 'Menu icons hold no other department pages');
echo "PASS payment-mis-admin-management-regression ($checks checks)\n";
