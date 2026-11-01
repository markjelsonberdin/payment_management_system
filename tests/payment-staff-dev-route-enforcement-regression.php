<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__).'/modules/payment/includes/PaymentStaffDevRouteEnforcement.php';
$now=1800000000;$n=0;$check=static function(bool $v,string $s)use(&$n):void{if(!$v)throw new RuntimeException($s);++$n;};
$env=['APP_ENV'=>'development','PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'1','PAYMENT_DEV_ROUTING_ENABLED'=>'1','PAYMENT_STAFF_MFA_ENFORCEMENT'=>'1','PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'1','REMOTE_ADDR'=>'127.0.0.1'];
$session=['user_id'=>19,'user_role_key'=>'cashier','login_at'=>$now-100,'last_activity'=>$now-4,'user_kick_epoch'=>3];
$actor=['id'=>19,'role_key'=>'cashier','status'=>'active'];
foreach(['/modules/payment/index.php','/modules/payment/pages/cashier/dashboard.php','/modules/payment/api/mis_admin/overview.php'] as $path){
 $check(PaymentStaffDevRouteEnforcement::target($path,'cashier'),'Payment staff path matched');
 $d=PaymentStaffDevRouteEnforcement::evaluate($session,$path,$env,$actor,3,$now);
 $check(!$d['allowed']&&$d['reason']==='MFA_ASSURANCE_REQUIRED','Missing proof denied');
 $verified=$session;PaymentStaffAuthAssurance::stamp($verified,'totp',$now-5);
 $d=PaymentStaffDevRouteEnforcement::evaluate($verified,$path,$env,$actor,3,$now);
 $check($d['allowed'],'Approved proof and Core identity');
 $check(PaymentStaffDevRouteEnforcement::evaluate($verified,$path,$env,$actor,4,$now)['allowed']===false,'Revocation denied');
 $check(PaymentStaffDevRouteEnforcement::evaluate($verified,$path,$env,array_replace($actor,['status'=>'inactive']),3,$now)['allowed']===false,'Inactive denied');
}
foreach(['/modules/payment/api/paymongo/webhook.php','/modules/student-portal/pages/my-profile.php','/login/verify-2fa.php','/api/passkey.php'] as $p){
 // Exclude webhooks as noninteractive. All other non-Payment routes are outside.
 $expected=false;
 $check(PaymentStaffDevRouteEnforcement::target($p,'cashier')===$expected,'Path discovery uses staff scoping');
}
foreach([['APP_ENV'=>'production'],['PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'0'],['PAYMENT_STAFF_MFA_ENFORCEMENT'=>'0'],['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'0'],['REMOTE_ADDR'=>'192.168.0.1']] as $change){
 $check(!PaymentStaffDevRouteEnforcement::enabled(array_replace($env,$change)),'Dev route guard disabled outside sandbox');
 $d=PaymentStaffDevRouteEnforcement::evaluate($session,'/modules/payment/pages/cashier/dashboard.php',array_replace($env,$change),null,null,$now);
 $check($d['allowed']&&$d['reason']==='NOT_IN_SCOPE','Disabled mode leaves existing auth unchanged');
}
$check(PaymentStaffDevRouteEnforcement::target('/modules/payment/pages/cashier/dashboard.php','student'),'Staff route cannot be skipped by changing session role');
$check(!PaymentStaffDevRouteEnforcement::target('/login/login.php','cashier'),'Core login not gated');
$check(!PaymentStaffDevRouteEnforcement::target('/modules/student-portal/pages/my-profile.php','cashier'),'Student portal excluded');
echo "Payment development route security: {$n} assertions passed.\n";
