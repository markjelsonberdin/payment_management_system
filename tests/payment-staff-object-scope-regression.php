<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/modules/payment/includes/PaymentStaffObjectScopePolicy.php';
$n=0;$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException($label);$n++;};
$p=static fn(string $r,string $c):bool=>$r==='accounting_officer'&&$c==='payment.concern.evidence.review';
$scope=static fn(int $actor,string $role,string $type,int $id,string $cap):bool=>$actor===15&&$type==='concern'&&$id===44;
$run=static fn(int $user,string $role,string $type,int $id,callable $permission,callable $scope):array=>PaymentStaffObjectScopePolicy::evaluate($user,$role,'payment.concern.evidence.review',$type,$id,$permission,$scope);
$check($run(15,'accounting_officer','concern',44,$p,$scope)['allowed'],'Explicit assigned concern allowed');
foreach([43,45,99999] as $id)$check($run(15,'accounting_officer','concern',$id,$p,$scope)['reason']==='OBJECT_SCOPE_DENIED','Other record denied');
$check($run(16,'accounting_officer','concern',44,$p,$scope)['reason']==='OBJECT_SCOPE_DENIED','Different staff denied');
$check($run(15,'cashier','concern',44,$p,$scope)['reason']==='PERMISSION_DENIED','Unauthorized role denied by permission');
$check($run(15,'student','concern',44,$p,$scope)['reason']==='ROLE_NOT_ALLOWED','Student not treated as staff');
$check($run(15,'accounting_officer','unknown',44,$p,$scope)['reason']==='OBJECT_TYPE_NOT_ALLOWED','Unknown object type denied');
$check($run(0,'accounting_officer','concern',44,$p,$scope)['reason']==='INVALID_CONTEXT','Invalid actor denied');
$check($run(15,'accounting_officer','concern',0,$p,$scope)['reason']==='INVALID_CONTEXT','Invalid object denied');
$check($run(15,'accounting_officer','concern',44,$p,static fn()=>null)['reason']==='OBJECT_SCOPE_DENIED','Missing scope policy fails closed');
$check($run(15,'accounting_officer','concern',44,$p,static function():never{throw new RuntimeException('SQL unavailable');})['reason']==='SCOPE_UNAVAILABLE','Scope backend failure denied');
echo "Payment staff object scope: {$n} assertions passed.\n";
