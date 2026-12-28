<?php
declare(strict_types=1);
require_once __DIR__.'/../../../../config/config.php';
require_once ROOT_PATH.'/includes/authentication.php';
require_once __DIR__.'/../../includes/billing/PublishedBillingTermResolver.php';
require_once __DIR__.'/../../includes/billing/PublishedScheduleBillingApiController.php';
header('Content-Type: application/json; charset=utf-8');
$correlationId=PublishedBillingCorrelationId::generate();
header('X-Correlation-ID: '.$correlationId);
function publishedBillingRespond(array $body,int $status,string $correlation): never
{
    http_response_code($status);
    echo json_encode($body+['correlation_id'=>$correlation],JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
try{
    if(strtoupper((string)($_SERVER['REQUEST_METHOD']??''))!=='POST')publishedBillingRespond(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED','message'=>'Use POST.'],405,$correlationId);
    if(!isAuthenticated()){
        smsLogAccessDenied('Published schedule billing');
        publishedBillingRespond(['ok'=>false,'error'=>'FORBIDDEN','message'=>'You are not authorized to bill students.'],403,$correlationId);
    }
    requireAuth();
    $raw=(string)file_get_contents('php://input');
    $input=$raw!==''?json_decode($raw,true,512,JSON_THROW_ON_ERROR):$_POST;
    if(!is_array($input))throw new InvalidArgumentException();
    $scope=(string)($input['scope']??'student');
    $permission=$scope==='student'?'billing.individual.process':'billing.bulk.process';
    if(!paymentEffectivePermission(getCurrentUserRoleKey(),$permission)){
        smsLogAccessDenied('Published schedule billing '.$scope);
        publishedBillingRespond(['ok'=>false,'error'=>'FORBIDDEN','message'=>'You are not authorized to bill students.'],403,$correlationId);
    }
    requirePaymentPermission($permission);
    $csrf=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??$input['csrf_token']??'');
    if(!verifyCsrfToken($csrf)){
        smsLogAccessDenied('Published schedule billing CSRF');
        publishedBillingRespond(['ok'=>false,'error'=>'CSRF_INVALID','message'=>'Your security token is invalid or expired.'],403,$correlationId);
    }
    if($scope!=='student'){
        smsLogAccessDenied('Published schedule billing bulk bypass blocked: '.$scope);
        publishedBillingRespond([
            'ok'=>false,
            'error'=>'USE_OR05_READY_TO_BILL_FOR_BULK',
            'message'=>'Bulk billing must be submitted through OR-05 Ready-to-Bill for Accounting Manager approval.',
        ],409,$correlationId);
    }
    require_once __DIR__.'/../../database/db_connect.php';
    $controller=new PublishedScheduleBillingApiController(new PublishedScheduleBillingWriter($pdo,PublishedBillingTermResolver::fromPdo($pdo)),
        static function(string $action,int $term,string $scope,array $counts,string $correlation):void{
            logActivity('published_schedule_billing_'.$action,'Published schedule billing; term='.$term.'; scope='.$scope.'; outcomes='.json_encode($counts).'; correlation='.$correlation,'payment');
        });
    $response=$controller->handle('POST',$input,['authenticated'=>true,'permissions'=>[$permission],'csrf_valid'=>true,'actor_id'=>(int)getCurrentUserId(),'correlation_id'=>$correlationId]);
    publishedBillingRespond($response['body'],$response['status'],$correlationId);
}catch(PublishedBillingException $e){publishedBillingRespond(['ok'=>false,'error'=>$e->errorCode,'message'=>$e->getMessage()],$e->httpStatus,$correlationId);}
catch(InvalidArgumentException|JsonException $e){publishedBillingRespond(['ok'=>false,'error'=>'VALIDATION_FAILED','message'=>'Invalid billing request.'],422,$correlationId);}
catch(Throwable $e){
    error_log('Published schedule billing unavailable; correlation='.$correlationId);
    publishedBillingRespond(['ok'=>false,'error'=>'BILLING_UNAVAILABLE','message'=>'Billing is temporarily unavailable.'],500,$correlationId);
}
