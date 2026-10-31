<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root=dirname(__DIR__);
$auth=(string)file_get_contents($root.'/includes/authentication.php');
$crypto=(string)file_get_contents($root.'/includes/crypto.php');
$checks=0;
$check=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);$checks++;};
$login=substr($auth,strpos($auth,'function smsLoginAttempt('),strpos($auth,'function smsCompleteLoginSession(')-strpos($auth,'function smsLoginAttempt('));
$check(!str_contains($login,'SMS2_RECOVERY_PASSWORD'),'No shared recovery password accepted in login');
$check(!str_contains($login,'$recoveryPassword'),'No recovery password alternate path');
$check(str_contains($login,'smsRegisterFailedLogin($user)'),'Wrong password increments user failures');
$check(str_contains($login,'smsRegisterLoginThrottleFailure($username)'),'Wrong password increments throttle');
$check(str_contains($login,'password_verify($password'),'Normal password verification preserved');
$check(str_contains($crypto,"throw new RuntimeException('Secret encryption requires OpenSSL.')"),'Missing OpenSSL must fail closed');
$check(str_contains($crypto,"throw new RuntimeException('Secret encryption failed.')"),'Encryption failure must fail closed');
$check(str_contains($crypto,"throw new RuntimeException('Encryption key is unavailable.')"),'Key write failure must fail closed');
$check(!str_contains($crypto,'storing secret in plaintext'),'No plaintext fallback');
define('ROOT_PATH',sys_get_temp_dir().'/sms2-security-test-'.bin2hex(random_bytes(8)));
mkdir(ROOT_PATH,0700);
require $root.'/includes/crypto.php';
try{
 $plain='test-secret-'.bin2hex(random_bytes(16));
 $cipher=smsSecretEncrypt($plain);
 $check(str_starts_with($cipher,'sms2enc1.') && $cipher!==$plain,'Encryption produces ciphertext');
 $check(smsSecretDecrypt($cipher)===$plain,'Encrypted secret decrypts');
 $check(smsSecretDecrypt($cipher.'tampered')!==$plain,'Tampered ciphertext not accepted');
 $check(smsSecretEncrypt('')==='','Empty value compatible');
 $check(smsSecretDecrypt('legacy-plaintext')==='legacy-plaintext','Legacy stored value read compatibility maintained');
}finally{
 $path=ROOT_PATH.'/storage/keys/app.key';
 if(is_file($path))unlink($path);
 if(is_dir(dirname($path)))rmdir(dirname($path));
 if(is_dir(dirname(dirname($path))))rmdir(dirname(dirname($path)));
 rmdir(ROOT_PATH);
}
echo "Core authentication and secret encryption hardening: {$checks} checks passed.\n";
