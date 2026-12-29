<?php
declare(strict_types=1);
require_once __DIR__.'/../../../../config/config.php';
require_once ROOT_PATH.'/includes/authentication.php';
require_once __DIR__.'/../../includes/billing/ready/ReadyBillingFactory.php';
require_once __DIR__.'/../../includes/billing/ready/ReadyBillingApiController.php';
require_once __DIR__.'/../../includes/PaymentNotificationService.php';
require_once __DIR__.'/../../includes/StudentBillingNotifier.php';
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
        if($method==='POST' && is_array($r['body']['data']??null)){
            try{
                $runData=$r['body']['data'];
                $runId=(int)($runData['run_id']??$input['run_id']??0);
                $rev=max(1,(int)($runData['revision_no']??1));
                $runStatus=(string)($runData['status']??'');
                $notifier=new PaymentNotificationService($pdo);
                if(
                    in_array($act,['submit','resubmit'],true)
                    || ($act==='confirm' && $runStatus==='SUBMITTED')
                ){
                    if($runId>0){
                        $actorLabel=trim((string)($runData['submitted_by_name_snapshot']??getCurrentUserName()??'Accounting Officer'));
                        $included=(int)($runData['summary']['included_count']??0);
                        $totalAmount=(string)($runData['summary']['total_amount']??'');
                        $actionWord=$act==='resubmit'?'resubmitted':'submitted';
                        $body=sprintf(
                            '%s %s Bulk Billing Run #%d (Rev %d%s%s) for Accounting Manager approval.',
                            $actorLabel!==''?$actorLabel:'Accounting Officer',
                            $actionWord,
                            $runId,
                            $rev,
                            $included>0?', '.$included.' student(s)':'',
                            $totalAmount!==''?', PHP '.$totalAmount:''
                        );
                        $notifier->notifyAccountingManagers(
                            "mgr-bulk-submit:{$runId}:v{$rev}",
                            "Bulk Billing Run #{$runId} Submitted",
                            $body,
                            '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php'
                        );
                    }
                }elseif(in_array($act,['approve','return-run','return-assessment'],true)){
                    $officerId=(int)($runData['submitted_by']??$runData['actor_id']??0);
                    if($runId>0 && $officerId<=0){
                        $qOfficer=$pdo->prepare('SELECT COALESCE(submitted_by, actor_id) FROM ready_billing_runs WHERE run_id = ? LIMIT 1');
                        $qOfficer->execute([$runId]);
                        $officerId=(int)$qOfficer->fetchColumn();
                    }
                    if($runId>0 && $officerId>0){
                        $label=match($act){
                            'approve'=>$runStatus==='POSTED'?'Approved & Posted':'Approved',
                            'return-run'=>'Returned for Correction',
                            'return-assessment'=>'Assessment Returned for Correction',
                        };
                        $remarksText=trim((string)($input['remarks']??$runData['return_remarks']??''));
                        if($remarksText===''){
                            $remarksText=$act==='approve'
                                ?sprintf('Accounting Manager approved Bulk Billing Run #%d (Rev %d). Status: %s.',$runId,$rev,$runStatus!==''?$runStatus:'APPROVED_PENDING_POSTING')
                                :sprintf('Accounting Manager returned Bulk Billing Run #%d (Rev %d) for correction.',$runId,$rev);
                        }
                        $assignmentId=(int)($input['assignment_id']??0);
                        $eventKey=$act==='return-assessment'
                            ?"off-bulk-decision:{$runId}:{$act}:v{$rev}:a{$assignmentId}"
                            :"off-bulk-decision:{$runId}:{$act}:v{$rev}";
                        $notifier->notifyStaffWorkflowDecision(
                            $officerId,
                            $eventKey,
                            "Bulk Billing Run #{$runId} {$label}",
                            $remarksText,
                            "/modules/payment/pages/accounting/student-billing-invoicing.php?tab=bulk&run_id={$runId}"
                        );
                    }
                }elseif($act==='process' && $runId>0){
                    $termStmt=$pdo->prepare(
                        'SELECT ay.ay_code, t.semester_type, r.operation
                         FROM ready_billing_runs r
                         LEFT JOIN academic_terms t ON t.academic_term_id = r.academic_term_id
                         LEFT JOIN academic_years ay ON ay.academic_year_id = t.academic_year_id
                         WHERE r.run_id = ? LIMIT 1'
                    );
                    $termStmt->execute([$runId]);
                    $runMeta=$termStmt->fetch(PDO::FETCH_ASSOC)?:[];
                    $ayCode=trim((string)($runMeta['ay_code']??''));
                    $semType=trim((string)($runMeta['semester_type']??''));
                    $termLabel=trim($ayCode.' '.$semType);
                    $isAddMissing=((string)($runMeta['operation']??$runData['operation']??'')==='AddMissing');

                    $aStmt=$pdo->prepare(
                        "SELECT a.student_id, a.billing_id, a.result_json, s.student_number
                         FROM ready_billing_assignments a
                         JOIN students s ON s.student_id = a.student_id
                         WHERE a.run_id = ? AND a.status = 'Billed' AND a.billing_id IS NOT NULL
                         ORDER BY a.position_no ASC"
                    );
                    $aStmt->execute([$runId]);
                    $studentEntries=[];
                    foreach($aStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow){
                        $resDecoded=is_string($aRow['result_json']??null)?json_decode($aRow['result_json'],true):null;
                        if(!is_array($resDecoded) || (int)($resDecoded['added_item_count']??0)<=0)continue;
                        $feeNames=[];
                        foreach($resDecoded['items']??[] as $line){
                            if(!is_array($line))continue;
                            $fn=trim((string)($line['breakdown_name']??$line['fee_name']??''));
                            if($fn!=='')$feeNames[]=$fn;
                        }
                        $studentEntries[]=[
                            'student_id'=>(int)$aRow['student_id'],
                            'student_number'=>trim((string)($aRow['student_number']??'')),
                            'billing_id'=>(int)$aRow['billing_id'],
                            'academic_year'=>$ayCode,
                            'semester'=>$semType,
                            'term_label'=>$termLabel,
                            'added_amount'=>(string)($resDecoded['amount']??'0.00'),
                            'remaining_balance'=>isset($resDecoded['billing_summary']['remaining_balance'])
                                ?(string)$resDecoded['billing_summary']['remaining_balance']
                                :null,
                            'fee_names'=>$feeNames,
                            'is_mid_term'=>$isAddMissing,
                        ];
                    }
                    if($studentEntries!==[]){
                        (new StudentBillingNotifier($pdo))->notifyBulkBilledStudents($studentEntries,$runId,$termLabel);
                    }
                }
            }catch(Throwable $notifyErr){
                error_log('Ready billing notification failed: '.$notifyErr->getMessage());
            }
        }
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
