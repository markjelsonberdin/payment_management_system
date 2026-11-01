<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffAuthAssurance.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffMfaGate.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffDevRouteEnforcement.php';
$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;};
$now=time();
$base=['user_id'=>41,'user_role_key'=>'mis_admin','login_at'=>$now-60,'last_activity'=>$now-2,'user_kick_epoch'=>7];
$proof=$base;
$check(PaymentStaffAuthAssurance::stamp($proof,'totp',$now-1),'Trusted completion stamps proof');
$check(PaymentStaffAuthAssurance::verified($proof,$now),'Current native session accepts proof');
session_regenerate_id(true);
$check(!PaymentStaffAuthAssurance::verified($proof,$now),'Copied proof cannot authorize a different PHP session');
$proof=$base;
PaymentStaffAuthAssurance::stamp($proof,'totp',$now-1);
$proof['user_kick_epoch']=8;
$check(!PaymentStaffAuthAssurance::verified($proof,$now),'Proof cannot survive a changed revocation epoch');
$proof=$base;
$check(PaymentStaffMfaGate::stamp($proof,'totp',$now-1),'Compatibility API stamps canonical assurance');
$check(PaymentStaffAuthAssurance::verified($proof,$now),'Both public interfaces use the same assurance');
$check(PaymentStaffMfaGate::KEY===PaymentStaffAuthAssurance::SESSION_KEY,'Only one canonical proof key');
$legacy=$base;
$legacy['payment_staff_verified_factor']=['method'=>'totp'];
$check(!PaymentStaffAuthAssurance::verified($legacy,$now),'Old disconnected proof is not trusted');
PaymentStaffAuthAssurance::clear($legacy);
$check(!isset($legacy['payment_staff_verified_factor']),'Legacy proof is cleared too');
$noEpoch=$base;unset($noEpoch['user_kick_epoch']);
$check(!PaymentStaffAuthAssurance::stamp($noEpoch,'passkey',$now),'Missing revocation state cannot be stamped');
$env=['APP_ENV'=>'development','PAYMENT_DEV_AUTH_BRIDGE_ENABLED'=>'1','PAYMENT_DEV_ROUTING_ENABLED'=>'1','PAYMENT_STAFF_MFA_ENFORCEMENT'=>'1','PAYMENT_SYNTHETIC_IDENTITIES_ONLY'=>'1','REMOTE_ADDR'=>'127.0.0.1'];
$path='/modules/payment/pages/mis_admin/overview.php';
foreach(['student','admin','unknown',''] as $role){
 $s=array_replace($base,['user_role_key'=>$role]);
 $d=PaymentStaffDevRouteEnforcement::evaluate($s,$path,$env,null,null,$now);
 $check(!$d['allowed'],'Unsupported role cannot skip staff-route gate');
}
foreach(['/modules/payment/api/paymongo/webhook.php','/modules/payment/api/paymongo/create-qr-payment.php','/modules/payment/api/paymongo/create-checkout.php','/modules/payment/api/paymongo/available-channels.php','/modules/student-portal/pages/my-profile.php'] as $publicPath){
 $d=PaymentStaffDevRouteEnforcement::evaluate(['user_role_key'=>'student'],$publicPath,$env,null,null,$now);
 $check($d['allowed']&&$d['reason']==='NOT_IN_SCOPE','Machine/student paths retain independent authentication');
}
$anonymous=PaymentStaffDevRouteEnforcement::evaluate([],$path,$env,null,null,$now);
$check(!$anonymous['allowed'],'Anonymous permission-only caller fails closed');
foreach (['/modules/payment/pages/cashier/print-receipt.php','/modules/payment/api/accounting/view-receipt.php'] as $shared) {
 $check(!PaymentStaffDevRouteEnforcement::target($shared,'student'),'Shared student receipt viewer retains its own ownership guard');
 $check(PaymentStaffDevRouteEnforcement::target($shared,'cashier'),'Staff receipt access still requires MFA');
}
$authSource=file_get_contents(dirname(__DIR__).'/includes/authentication.php');
$check(strpos($authSource,'PaymentStaffDevRouteEnforcement::enforceCurrentRequest()')<strpos($authSource,'smsEnforceSessionTimeout()'),'Gate runs for direct APIs before Core refreshes idle time');
$disabled=PaymentStaffDevRouteEnforcement::evaluate([],$path,[],null,null,$now);
$check($disabled['allowed']&&$disabled['reason']==='NOT_IN_SCOPE','Default-off behavior unchanged');
echo "Payment Phase 2 proof and route regression: {$n} assertions passed.\n";
