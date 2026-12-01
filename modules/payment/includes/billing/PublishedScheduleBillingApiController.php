<?php
declare(strict_types=1);
require_once __DIR__.'/PublishedScheduleBillingWriter.php';

/** FS-T13a internal API adapter; no student names enter audit text. */
final class PublishedScheduleBillingApiController
{
    public function __construct(private readonly PublishedScheduleBillingWriter $writer, private readonly Closure $audit) {}

    public function handle(string $method,array $input,array $request): array
    {
        $correlation=(string)($request['correlation_id']??PublishedBillingCorrelationId::generate());
        try {
            if($method!=='POST')throw new PublishedBillingException('METHOD_NOT_ALLOWED','Use POST.',405);
            if(empty($request['authenticated']))throw new PublishedBillingException('FORBIDDEN','You are not authorized to bill students.',403);
            $scope=(string)($input['scope']??'student');
            if(!in_array($scope,['student','group','term'],true))throw new PublishedBillingException('BILLING_SCOPE_INVALID','Choose a valid billing scope.');
            $permission=$scope==='student'?'billing.individual.process':'billing.bulk.process';
            if(!in_array($permission,$request['permissions']??[],true))throw new PublishedBillingException('FORBIDDEN','You are not authorized to bill students.',403);
            if(empty($request['csrf_valid']))throw new PublishedBillingException('CSRF_INVALID','Your security token is invalid or expired.',403);
            $action=(string)($input['action']??'');
            if(!in_array($action,['preview','generate'],true))throw new PublishedBillingException('UNKNOWN_ACTION','Choose preview or generate.');
            $id=$input['academic_term_id']??null;
            if(!is_scalar($id) || !ctype_digit((string)$id) || (int)$id<1)throw new PublishedBillingException('INVALID_TERM_ID','Choose a valid academic term.');
            if($scope==='student'){
                if(!isset($input['context']) || !is_array($input['context']))throw new PublishedBillingException('INVALID_CONTEXT','The student billing context is incomplete.');
                $data=$action==='preview'?$this->writer->preview((int)$id,$input['context']):$this->writer->generate((int)$id,$input['context'],(int)$request['actor_id'],$correlation);
                $counts=[$data['outcome']=>1];
            }else{
                $contexts=$input['cohort']??null;
                if(!is_array($contexts))throw new PublishedBillingException('BILLING_SCOPE_INVALID','Provide the authoritative student cohort.');
                if($scope==='group'){
                    $group=null;
                    foreach($contexts as $context){
                        if(!is_array($context))throw new PublishedBillingException('BILLING_SCOPE_INVALID','Provide a valid student group.');
                        $key=[(string)($context['program_code']??''),(string)($context['year_level']??'')];
                        if($group!==null && $group!==$key)throw new PublishedBillingException('BILLING_SCOPE_INVALID','A group must have one program and year level.');
                        $group=$key;
                    }
                }
                $data=$this->writer->run((int)$id,$contexts,(int)$request['actor_id'],$action==='preview',$correlation);
                $counts=$data['counts'];
            }
            ($this->audit)($action,(int)$id,$scope,$counts,$correlation);
            return ['status'=>200,'body'=>['ok'=>true,'data'=>$data,'correlation_id'=>$correlation]];
        }catch(PublishedBillingException $e){
            if($method==='POST'){
                $auditAction=in_array($input['action']??null,['preview','generate'],true)?$input['action']:'rejected';
                $auditScope=in_array($input['scope']??'student',['student','group','term'],true)?($input['scope']??'student'):'rejected';
                $auditTerm=filter_var($input['academic_term_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                ($this->audit)($auditAction,$auditTerm===false?0:(int)$auditTerm,$auditScope,['FAILED'=>1],$correlation);
            }
            return ['status'=>$e->httpStatus,'body'=>['ok'=>false,'error'=>$e->errorCode,'message'=>$e->getMessage(),'correlation_id'=>$correlation]];
        }
    }
}
