<?php
declare(strict_types=1);
require_once __DIR__.'/../../../../config/config.php';
require_once ROOT_PATH.'/includes/authentication.php';
require_once __DIR__.'/../../includes/billing/ready/ReadyBillingFactory.php';
require_once __DIR__.'/../../includes/billing/ready/ReadyBillingApiController.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
$cid=PublishedBillingCorrelationId::generate();header('X-Correlation-ID: '.$cid);
try{
    if(!isAuthenticated()){
        // The shared signed-in helper intentionally omits anonymous attempts. This endpoint
        // records its own safe anonymous refusal without session identity or request payload.
        logActivity('access_denied','Ready billing unauthenticated; correlation='.$cid,'payment',null,null,null,false);
        http_response_code(403);echo json_encode(['ok'=>false,'error'=>'FORBIDDEN','message'=>'Sign in required.','correlation_id'=>$cid]);exit;
    }
    requireAuth();
    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??''));
    $permissions=[];
    foreach(['billing.bulk.view','billing.bulk.preview','billing.bulk.create','billing.bulk.revise','billing.bulk.approve','billing.bulk.process','billing.bulk.retry'] as $permission)
        if(paymentEffectivePermission(getCurrentUserRoleKey(),$permission))$permissions[]=$permission;
    if($permissions===[])throw new PublishedBillingException('FORBIDDEN','You do not have access to the billing workspace.',403);
    if($method==='GET')$input=$_GET;
    else{$raw=(string)file_get_contents('php://input');$input=json_decode($raw,true,512,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException();}
    require_once __DIR__.'/../../database/db_connect.php';
    $service=ReadyBillingFactory::service($pdo,$_SESSION,session_id());
    $controller=new ReadyBillingApiController($service,static fn():int=>ReadyBillingFactory::openTermId($pdo),
        static function(string $code,string $correlation):void{smsLogAccessDenied('Ready billing refusal; code='.$code.'; correlation='.$correlation);});
    $r=$controller->handle($method,$input,[
        'authenticated'=>true,
        'actor_id'=>(int)getCurrentUserId(),
        'actor_name'=>getCurrentUserName(),
        'permissions'=>$permissions,
        'csrf_valid'=>$method==='POST'&&verifyCsrfToken((string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')),
        'correlation_id'=>$cid,
    ]);
    if($r['status']===200){
        $act=(string)($input['action']??'list');
        if(in_array($act,['list','detail','status','attention','runs','run-detail','preview','add-missing','reprocess','reinclude'],true))
            logActivity('ready_billing_read','Ready billing; action='.$act.'; correlation='.$cid,'payment');
        elseif(in_array($act,['confirm','submit','resubmit','cancel','approve','return-run','return-assessment','process','hold'],true))
            logActivity('ready_billing_'.$act,'Ready billing mutation; action='.$act.'; correlation='.$cid,'payment');
    }
    http_response_code($r['status']);echo json_encode($r['body'],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
}catch(PublishedBillingException $e){
    smsLogAccessDenied('Ready billing refusal; code='.$e->errorCode.'; correlation='.$cid);
    http_response_code($e->httpStatus);echo json_encode(['ok'=>false,'error'=>$e->errorCode,'message'=>$e->getMessage(),'correlation_id'=>$cid]);
}catch(JsonException|InvalidArgumentException){
    smsLogAccessDenied('Ready billing malformed request; correlation='.$cid);
    http_response_code(422);echo json_encode(['ok'=>false,'error'=>'VALIDATION_FAILED','message'=>'Invalid billing request.','correlation_id'=>$cid]);
}catch(Throwable){
    error_log('Ready billing unavailable; correlation='.$cid);
    http_response_code(503);echo json_encode(['ok'=>false,'error'=>'READY_BILLING_UNAVAILABLE','message'=>'Billing is temporarily unavailable. Please try again.','correlation_id'=>$cid]);
}
