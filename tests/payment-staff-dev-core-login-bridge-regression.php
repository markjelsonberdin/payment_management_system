<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffDevCoreLoginBridge.php';
$checks=0;
$assert=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);$checks++;};
$env=['APP_ENV'=>'development','PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'1','PAYMENT_DEV_ROUTING_ENABLED'=>'1','PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'1','REMOTE_ADDR'=>'127.0.0.1'];
$now=1800000000;
$db=new PDO('sqlite::memory:');
$db->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, role_key TEXT, status TEXT)');
$roles=['mis_admin'=>'payment.mis_overview','accounting_admin'=>'report.view','accounting_officer'=>'billing.individual.process','cashier'=>'payment.cashier_dashboard'];
$i=1;
foreach($roles as $role=>$permission){$stmt=$db->prepare('INSERT INTO users VALUES(?,?,?)');$stmt->execute([$i++,$role,'active']);}
foreach($roles as $role=>$permission){
 $id=array_search($role,array_keys($roles),true)+1;
 foreach(['totp','passkey'] as $factor){
  $session=['user_id'=>$id,'user_role_key'=>$role,'login_at'=>$now-40,'last_activity'=>$now-10,'user_kick_epoch'=>7];
  $r=PaymentStaffDevCoreLoginBridge::evaluate($factor,$session,$env,$db,static fn(int $id):int=>7,static fn(string $r,string $p):bool=>($roles[$r]??null)===$p,$now);
  $assert($r!==null && $r['allowed']===true && str_starts_with($r['portal_path'],'/modules/payment/pages/'),"Approved $role $factor");
 }
}
foreach([['APP_ENV'=>'production'],['PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'0'],['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'0'],['REMOTE_ADDR'=>'192.168.1.3']] as $off){
 $session=['user_id'=>1,'user_role_key'=>'mis_admin','login_at'=>$now-40,'last_activity'=>$now-10,'user_kick_epoch'=>7];
 $r=PaymentStaffDevCoreLoginBridge::evaluate('totp',$session,array_replace($env,$off),$db,static fn(int $id):int=>7,static fn():bool=>true,$now);
 $assert($r===null && !PaymentStaffAuthAssurance::verified($session,$now),'Disabled bridge must not alter Core');
}
foreach(['email','password','email_otp'] as $method){
 $session=['user_id'=>1,'user_role_key'=>'mis_admin','login_at'=>$now-40,'last_activity'=>$now-10,'user_kick_epoch'=>7];
 $r=PaymentStaffDevCoreLoginBridge::evaluate($method,$session,$env,$db,static fn(int $id):int=>7,static fn():bool=>true,$now);
 $assert($r!==null && !$r['allowed'] && $r['reason']==='UNTRUSTED_FACTOR','Untrusted method rejected');
}
$session=['user_id'=>1,'user_role_key'=>'mis_admin','login_at'=>$now-40,'last_activity'=>$now-10,'user_kick_epoch'=>7];
$r=PaymentStaffDevCoreLoginBridge::evaluate('totp',$session,$env,null,static fn(int $id):int=>7,static fn():bool=>true,$now);
$assert($r!==null && $r['reason']==='CORE_AUTH_UNAVAILABLE','Core missing fails closed');
$session=['user_id'=>1,'user_role_key'=>'student','login_at'=>$now-40,'last_activity'=>$now-10,'user_kick_epoch'=>7];
$assert(PaymentStaffDevCoreLoginBridge::evaluate('totp',$session,$env,$db,static fn(int $id):int=>7,static fn():bool=>true,$now)===null,'Student Core remains unchanged');
echo "Payment dev Core login bridge: {$checks} assertions passed.\n";
