<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
// Load the real coordinator with deliberately synthetic Core dependencies.
// No application bootstrap, MySQL driver, account, or external service is used.
$sourceRoot = dirname(__DIR__);
$fixtureRoot = sys_get_temp_dir() . '/payment-scope-' . bin2hex(random_bytes(10));
mkdir($fixtureRoot . '/includes', 0700, true);
define('ROOT_PATH', $fixtureRoot);
file_put_contents($fixtureRoot . '/includes/security.php', '<?php');
file_put_contents($fixtureRoot . '/includes/authentication.php', <<<'PHP'
<?php
function paymentRoleAllowsPermission(string $r, string $p): bool { return true; }
function userCanAccessModule(string $p): bool { return true; }
function paymentEffectivePermission(string $r, string $p): bool { return $GLOBALS['scopePermission'] === true; }
PHP);
register_shutdown_function(static function () use ($fixtureRoot): void {
    unlink($fixtureRoot . '/includes/security.php');
    unlink($fixtureRoot . '/includes/authentication.php');
    rmdir($fixtureRoot . '/includes'); rmdir($fixtureRoot);
});
require $sourceRoot . '/modules/payment/includes/PaymentStaffAuthAssurance.php';
require $sourceRoot . '/modules/payment/includes/PaymentSecurityService.php';
foreach (['APP_ENV'=>'development','PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'1',
    'PAYMENT_DEV_ROUTING_ENABLED'=>'1','PAYMENT_STAFF_MFA_ENFORCEMENT'=>'1',
    'PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'1'] as $k=>$v) putenv($k.'='.$v);
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$db = new PDO('sqlite::memory:');
$scopePermission = true;
$n = 0;
$check = static function(bool $ok, string $why) use (&$n): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$why);
    ++$n;
};
$denied = static function(callable $attempt) use ($check): void {
    $rejected = false;
    try { $attempt(); } catch (Exception $e) { $rejected = $e->getMessage() === 'Access Denied: Payment record scope could not be verified.'; }
    $check($rejected, 'Missing/invalid scope must fail closed without disclosing record details');
};
foreach (['mis_admin','accounting_admin','accounting_officer','cashier'] as $role) {
    $_SESSION = ['user_id'=>9,'user_role_key'=>$role,'login_at'=>time()-10,
        'last_activity'=>time(),'user_kick_epoch'=>2];
    PaymentStaffAuthAssurance::stamp($_SESSION,'totp',time());
    $unassigned = new PaymentSecurityService($db);
    $denied(static fn()=>$unassigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',11,'concern'));
    $assigned = new PaymentSecurityService($db, static fn(int $id,string $r,string $type,int $record,string $p): bool =>
        $id===9 && $r===$role && $type==='concern' && $record===11 && $p==='payment.concern.evidence.review');
    $check($assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',11,'concern'), 'Exact synthetic assignment allowed');
    $denied(static fn()=>$assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',12,'concern'));
    $denied(static fn()=>$assigned->ensurePaymentAccess(10,$role,'payment.concern.evidence.review',11,'concern'));
    $denied(static fn()=>$assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',0,'concern'));
    $denied(static fn()=>$assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',11,'system'));
    $scopePermission=false;
    $denied(static fn()=>$assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',11,'concern'));
    $scopePermission=true;
    PaymentStaffAuthAssurance::clear($_SESSION);
    $denied(static fn()=>$assigned->ensurePaymentAccess(9,$role,'payment.concern.evidence.review',11,'concern'));
}
putenv('PAYMENT_STAFF_MFA_ENFORCEMENT=0');
$check((new PaymentSecurityService($db))->ensurePaymentAccess(9,'cashier','payment.concern.evidence.review',11,'concern'), 'Feature off preserves legacy branch (not production approval)');
$check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn()===0, 'No tables or persistent data created');
echo "Payment security coordinator scope: {$n} assertions passed.\n";
