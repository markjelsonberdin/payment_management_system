<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/module-controls.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentPersonnelService.php';

$checks = 0;
function hcheck(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

$GLOBALS['__sms_settings_cache'] = ['min_password_length' => '8'];
$policy = smsPasswordPolicy();
hcheck($policy['min'] === 8 && $policy['max'] === 64 && $policy['rules']['length'] === 'At least 8 characters', 'The rule is at least 8 characters');
foreach (['Abc1!xy' => false, 'Abc1!xyz' => true, 'Abcdefghij1!Abcdefgh' => true, 'abcdefg1!' => false, 'ABCDEFG1!' => false, 'Abcdefgh!' => false, 'Abcdefg12' => false] as $password => $ok) {
    hcheck(smsValidatePasswordStrength($password)['ok'] === $ok, "Rule result for $password");
}

$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, email TEXT UNIQUE, password_hash TEXT, full_name TEXT, role_key TEXT,
  status TEXT DEFAULT 'active', must_change_password INTEGER DEFAULT 0, failed_login_attempts INTEGER DEFAULT 0, locked_until TEXT, password_changed_at TEXT, last_seen_at TEXT, created_at TEXT, updated_at TEXT)");
$p->exec('CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, updated_at TEXT)');
$p->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, user_name TEXT, role_key TEXT, action TEXT, module_key TEXT, entity_type TEXT, entity_id INTEGER,
  detail TEXT, before_state TEXT, after_state TEXT, correlation_id TEXT UNIQUE, ip_address TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$p->prepare("INSERT INTO users (username,email,password_hash,full_name,role_key,created_at,updated_at) VALUES ('cash1','cash1@example.test',?,'Cash One','cashier','2026-11-03','2026-11-03')")->execute([password_hash('First!Pass1', PASSWORD_DEFAULT)]);
$id = (int) $p->lastInsertId();
$p->prepare("INSERT INTO users (username,email,password_hash,full_name,role_key,created_at,updated_at) VALUES ('off1','off1@example.test',?,'Off One','accounting_officer','2026-11-03','2026-11-03')")->execute([password_hash('Other!Pass1', PASSWORD_DEFAULT)]);
$other = (int) $p->lastInsertId();

hcheck(smsPasswordWasUsed($p, $id, 'First!Pass1'), 'The current password counts, even with no history table yet');
hcheck(!smsPasswordWasUsed($p, $id, 'Brand!New12'), 'A new password passes when the history table is missing');
$p->exec('CREATE TABLE password_history (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, password_hash TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$service = new PaymentPersonnelService($p, new StructuredActivityAuditWriter($p), static fn(int $user): int => smsBumpUserKickEpoch($p, $user));
$actor = ['id' => 99, 'name' => 'MIS', 'role' => 'mis_admin'];
$reset = static fn(string $password, int $user = 0) => $service->resetPassword(['user_id' => $user ?: $id, 'password' => $password, 'password_confirm' => $password], $actor);
$refused = static function (callable $call): bool { try { $call(); return false; } catch (InvalidArgumentException $e) { return str_contains($e->getMessage(), 'already used'); } };

hcheck($refused(fn() => $reset('First!Pass1')), 'A temporary password cannot be the current password');
$reset('Second!Pass2');
hcheck((int) $p->query('SELECT COUNT(*) FROM password_history')->fetchColumn() === 1, 'The old password is remembered');
hcheck(password_verify('Second!Pass2', (string) $p->query("SELECT password_hash FROM users WHERE id=$id")->fetchColumn()), 'The new password is saved');
hcheck($refused(fn() => $reset('First!Pass1')), 'An older password cannot come back');
hcheck($refused(fn() => $reset('Second!Pass2')), 'The current password cannot be set again');
$reset('Third!Pass3');
hcheck($refused(fn() => $reset('First!Pass1')) && $refused(fn() => $reset('Second!Pass2')), 'All older passwords stay blocked');
hcheck(!smsPasswordWasUsed($p, $other, 'First!Pass1'), 'History belongs to one account only');
$reset('First!Pass1', $other);
hcheck(password_verify('First!Pass1', (string) $p->query("SELECT password_hash FROM users WHERE id=$other")->fetchColumn()), 'Another account may use a password it never used');

smsRememberCurrentPassword($p, 123456);
hcheck((int) $p->query('SELECT COUNT(*) FROM password_history WHERE user_id=123456')->fetchColumn() === 0, 'An unknown account adds nothing');
$stored = (string) $p->query('SELECT password_hash FROM password_history LIMIT 1')->fetchColumn();
hcheck(str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon'), 'History holds hashes, never plain passwords');

$read = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
$auth = $read('includes/authentication.php');
$workflow = $read('includes/security-workflow.php');
$settings = $read('account/module-security.php');
foreach (['smsSetUserPassword' => 'function smsSetUserPassword(', 'reset link' => 'function smsResetPasswordWithToken('] as $name => $start) {
    $body = substr($auth, (int) strpos($auth, $start), 2500);
    hcheck(str_contains($body, 'smsPasswordWasUsed(') && strpos($body, 'smsRememberCurrentPassword(') < strpos($body, 'password_hash($newPassword'), "$name checks and remembers before saving");
}
hcheck(str_contains($settings, 'smsPasswordWasUsed($pdo, $userId, $password)') && strpos($settings, 'smsRememberCurrentPassword(') < strpos($settings, "'UPDATE users SET password_hash = ?, must_change_password = 0"), 'Security Settings checks and remembers');
hcheck(str_contains($workflow, "smsRememberCurrentPassword(\$pdo, (int) \$req['user_id'])"), 'Approved requests remember the old password');
hcheck(str_contains($read('login/reset-password.php'), 'smsResetWouldReusePassword('), 'The reset page explains a reused password');
hcheck(str_contains($read('login/change-password.php'), 'smsPasswordWasUsed('), 'The change page explains a reused password');
hcheck(!str_contains($settings, 'request_admin_reset') && !str_contains($settings, 'Send request to Admin'), 'The old request to Admin form is gone');
hcheck(str_contains($read('database/pms_core_schema.sql'), 'CREATE TABLE `password_history`'), 'A new database includes password history');
$page = $read('modules/payment/pages/mis_admin/payment-user-management.php');
hcheck(str_contains($page, 'MIS Admin (high authority)') && !str_contains($page, 'highest access'), 'The form says high authority');
hcheck(str_contains($read('modules/payment/assets/js/accounting-user-management.js'), 'MIS Admin · High authority'), 'The table says high authority');

$finish = substr($auth, (int) strpos($auth, 'function smsFinishPasswordChange('), 500);
hcheck(str_contains($finish, 'logout();') && str_contains($finish, '/login/login.php?changed=1') && strpos($finish, 'logout();') < strpos($finish, 'header('), 'Finishing a password change ends the session first');
hcheck(str_contains($finish, '&access=admin'), 'An MIS Admin returns through the admin door during maintenance');
foreach (['login/change-password.php' => 'smsNotifyPasswordChanged((int) $userId);', 'account/module-security.php' => 'Password changed with OTP verification'] as $file => $saved) {
    $source = $read($file);
    hcheck(str_contains($source, 'smsFinishPasswordChange();') && strpos($source, $saved) < strpos($source, 'smsFinishPasswordChange();'), "$file returns to login after saving and logging");
}
hcheck(str_contains($read('login/reset-password.php'), '/login/login.php?reset=1'), 'A reset link already returns to login');
hcheck(str_contains($read('login/login.php'), 'isset($_GET[\'changed\'])'), 'The login page explains why the person is back');
$people = $read('modules/payment/includes/PaymentPersonnelService.php');
hcheck(substr_count(substr($people, 0, (int) strpos($people, 'function createMisAdmin')), 'last_login_at') === 2, 'Both account lists return the last login');

echo "PASS payment-password-history-regression ($checks checks)\n";
