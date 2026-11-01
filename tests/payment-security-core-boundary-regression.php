<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/modules/payment/includes/PaymentStaffIdentityAdapter.php';
$n=0;
$check=static function(bool $ok,string $why)use(&$n):void{if(!$ok)throw new RuntimeException('FAIL: '.$why);++$n;};
$auth=file_get_contents(dirname(__DIR__).'/includes/authentication.php');
$gate=strpos($auth,'PaymentStaffDevRouteEnforcement::enforceCurrentRequest();');
$refresh=strpos($auth,'smsEnforceSessionTimeout();');
$check($gate!==false && $refresh!==false && $gate<$refresh,
    'Payment gate must check original idle state before Core refreshes last_activity');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$reject=static function(callable $f)use($check):void{
 $caught=false;try{$f();}catch(Throwable){$caught=true;}
 $check($caught,'Unverifiable Core generation must not default to zero');
};
$reject(static fn()=>PaymentStaffIdentityAdapter::readCoreGeneration($db,1));
$db->exec('CREATE TABLE system_settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$check(PaymentStaffIdentityAdapter::readCoreGeneration($db,1)===0,'Absent setting retains Core initial generation');
$stmt=$db->prepare('INSERT INTO system_settings VALUES(?,?)');
$stmt->execute(['user_kick_epoch_1','7']);
$check(PaymentStaffIdentityAdapter::readCoreGeneration($db,1)===7,'Authoritative generation read exactly');
foreach(['-1','garbage','7.1','9999999999999999999999999999999999999'] as $bad){
 $db->prepare('UPDATE system_settings SET setting_value=?')->execute([$bad]);
 $reject(static fn()=>PaymentStaffIdentityAdapter::readCoreGeneration($db,1));
}
$reject(static fn()=>PaymentStaffIdentityAdapter::readCoreGeneration($db,0));
$db->exec('DROP TABLE system_settings');
$reject(static fn()=>PaymentStaffIdentityAdapter::readCoreGeneration($db,1));
echo "Payment Core request ordering and generation: {$n} assertions passed.\n";
