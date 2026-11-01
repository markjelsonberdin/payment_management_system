<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__).'/modules/payment/includes/PaymentStaffMfaGate.php';
$n=0;
$ok=static function(bool $result,string $label)use(&$n):void{if(!$result)throw new RuntimeException($label);++$n;};
$t=1800000000;$env=['APP_ENV'=>'development','PAYMENT_STAFF_MFA_ENFORCEMENT'=>'1','PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'1','REMOTE_ADDR'=>'127.0.0.1'];
foreach(['mis_admin','accounting_admin','accounting_officer','cashier'] as $role){
 foreach(['totp','passkey'] as $method){
  $s=['user_id'=>7,'user_role_key'=>$role,'login_at'=>$t-70,'last_activity'=>$t-8,'user_kick_epoch'=>3];
  $actor=['id'=>7,'role_key'=>$role,'status'=>'active'];
  $ok(PaymentStaffMfaGate::stamp($s,$method,$t-5),'stamp role/factor');
  $ok(PaymentStaffMfaGate::check($s,$t,$actor,3)==='ALLOWED','valid session');
  foreach([
   ['user_id'=>8],['user_role_key'=>'cashier'=== $role?'mis_admin':'cashier'],
   ['user_kick_epoch'=>4],['pending_2fa'=>true],['must_change_password'=>1],
   ['last_activity'=>$t-1900],['login_at'=>$t-28800],
  ] as $mutation){
   $ok(PaymentStaffMfaGate::check(array_replace($s,$mutation),$t,$actor,3)!=='ALLOWED','mutation denied');
  }
  $ok(PaymentStaffMfaGate::check($s,$t,$actor,4)==='SESSION_REVOKED','epoch mismatch');
  $ok(PaymentStaffMfaGate::check($s,$t,array_replace($actor,['status'=>'inactive']),3)==='ACTOR_STALE','inactive denied');
  PaymentStaffMfaGate::clear($s);
  $ok(PaymentStaffMfaGate::check($s,$t,$actor,3)==='MFA_REQUIRED','cleared proof denied');
 }
}
foreach(['email','password','email_otp',''] as $method){
 $s=['user_id'=>7,'user_role_key'=>'cashier','login_at'=>$t-10,'last_activity'=>$t-5,'user_kick_epoch'=>3];
 $ok(!PaymentStaffMfaGate::stamp($s,$method,$t),'weak factor denied');
}
foreach([['APP_ENV'=>'production'],['PAYMENT_STAFF_MFA_ENFORCEMENT'=>'0'],['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'0'],['REMOTE_ADDR'=>'192.0.2.1']] as $e)
 $ok(!PaymentStaffMfaGate::enabled(array_replace($env,$e)),'default/offsite denied');
$ok(PaymentStaffMfaGate::enabled($env),'isolated setting supported');
echo "Payment staff MFA gate: {$n} assertions passed.\n";
