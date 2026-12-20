<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingService.php';

final class ReadyBillingApiController
{
    public function __construct(private readonly ReadyBillingService $service,private readonly Closure $openTerm,private readonly ?Closure $audit=null){}

    public function handle(string $method,array $input,array $context):array
    {
        $cid=$context['correlation_id']??PublishedBillingCorrelationId::generate();
        try{
            if(!in_array($method,['GET','POST'],true))throw new PublishedBillingException('METHOD_NOT_ALLOWED','Use GET or POST.',405);
            $action=$input['action']??($method==='GET'?'list':'');
            if(!is_string($action))throw new PublishedBillingException('VALIDATION_FAILED','Invalid action.');
            $required=match($action){
                'list','detail','status','attention','runs','run-detail'=>['billing.bulk.view'],
                'preview','add-missing'=>['billing.bulk.preview'],
                'reprocess'=>['billing.bulk.retry','billing.bulk.process','billing.bulk.preview'],
                'reinclude'=>['billing.bulk.process','billing.bulk.preview'],
                'confirm','submit','resubmit','cancel'=>['billing.bulk.create'],
                'process','hold'=>['billing.bulk.process'],
                'approve','return-run','return-assessment'=>['billing.bulk.approve'],
                default=>throw new PublishedBillingException('UNKNOWN_ACTION','Unknown billing action.',404)
            };
            $read=in_array($action,['list','detail','status','attention','runs','run-detail'],true);
            if(($read&&$method!=='GET')||(!$read&&$method!=='POST'))throw new PublishedBillingException('METHOD_NOT_ALLOWED','Invalid request method.',405);
            if(!($context['authenticated']??false)||($context['actor_id']??0)<1||array_diff($required,$context['permissions']??[])!==[])throw new PublishedBillingException('FORBIDDEN','You do not have permission for this billing action.',403);
            if($method==='POST'&&!($context['csrf_valid']??false))throw new PublishedBillingException('CSRF_INVALID','Security token expired. Refresh the page and try again.',403);
            $allowed=match($action){
                'list'=>['action','term_id','tab','page','operation','joined_since','search'],
                'attention'=>['action','term_id','page'],
                'detail'=>['action','term_id','tab','group','page','operation'],
                'status'=>['action','run_id','page'],
                'runs'=>['action','term_id','run_id','parent_run_id','status','page','page_size'],
                'run-detail'=>['action','run_id','page'],
                'preview','add-missing','reprocess','reinclude'=>['action','term_id','selector'],
                'confirm'=>['action','ticket','holds','parent_run_id','save_as_draft'],
                'submit'=>['action','run_id'],
                'resubmit'=>['action','run_id','ticket','holds','remarks'],
                'cancel'=>['action','run_id','reason'],
                'approve'=>['action','run_id','auto_post'],
                'return-run'=>['action','run_id','remarks'],
                'return-assessment'=>['action','run_id','assignment_id','remarks'],
                'process'=>['action','run_id','intent','limit'],
                'hold'=>['action','run_id','assignment_id','intent','reason']
            };
            if(array_diff(array_keys($input),$allowed)!==[])throw new PublishedBillingException('VALIDATION_FAILED','Request contains invalid fields.');
            $needsTerm=in_array($action,['list','attention','detail','preview','add-missing','reprocess','reinclude'],true);
            $term=$needsTerm?(isset($input['term_id'])?self::id($input['term_id']):($this->openTerm)()):0;
            $actor=(int)$context['actor_id'];
            $actorName=isset($context['actor_name'])&&is_string($context['actor_name'])&&trim($context['actor_name'])!==''?trim($context['actor_name']):null;
            if(in_array($action,['preview','add-missing','reprocess','reinclude'],true)){
                $selector=$input['selector']??null;if(!is_array($selector))throw new PublishedBillingException('SCOPE_INVALID','Select a billing scope.');
                $selector['operation']=match($action){'add-missing'=>'AddMissing','reprocess'=>'Reprocess',default=>$selector['operation']??'Generate'};
                if(($selector['operation']??'Generate')==='Reprocess' && array_diff(['billing.bulk.retry','billing.bulk.process'],$context['permissions'])!==[])throw new PublishedBillingException('FORBIDDEN','Reprocess permission required.',403);
                $data=$this->service->preview($term,$selector,$actor);
            }elseif($action==='confirm'){
                $ticket=self::string($input['ticket']??null,64);
                if($this->service->previewOperation($ticket)==='Reprocess' && !in_array('billing.bulk.retry',$context['permissions'],true))throw new PublishedBillingException('FORBIDDEN','Reprocess permission required.',403);
                if(!is_array($input['holds']??[]))throw new PublishedBillingException('HOLD_INVALID','Invalid hold list.');
                $parentRunId=isset($input['parent_run_id'])&&$input['parent_run_id']!==null&&$input['parent_run_id']!==''?self::id($input['parent_run_id']):null;
                $saveAsDraft=(bool)($input['save_as_draft']??false);
                $data=$this->service->confirm($ticket,$input['holds']??[],$actor,$cid,$actorName,$parentRunId,$saveAsDraft);
            }elseif($action==='resubmit'){
                $ticket=self::string($input['ticket']??null,64);
                if(!is_array($input['holds']??[]))throw new PublishedBillingException('HOLD_INVALID','Invalid hold list.');
                $remarks=isset($input['remarks'])?self::string($input['remarks'],500):'';
                $data=$this->service->resubmit(self::id($input['run_id']??null),$ticket,$input['holds']??[],$actor,$actorName,$remarks,$cid);
            }elseif($action==='approve'){
                $runId=self::id($input['run_id']??null);
                $autoPost=(bool)($input['auto_post']??false);
                $data=$autoPost?$this->service->approveAndPost($runId,$actor,$actorName,$cid):$this->service->approve($runId,$actor,$actorName,$cid);
            }else $data=match($action){
                'list'=>$this->service->workspace($term,self::string($input['tab']??'All',20),self::id($input['page']??1),self::string($input['operation']??'Generate',20),self::string($input['joined_since']??'',16),self::string($input['search']??'',120)),
                'attention'=>$this->service->attention($term,self::id($input['page']??1)),
                'detail'=>$this->service->detail($term,self::string($input['group']??null,160),self::string($input['tab']??'All',20),self::id($input['page']??1),self::string($input['operation']??'Generate',20)),
                'status'=>$this->service->status(self::id($input['run_id']??null),self::id($input['page']??1)),
                'runs'=>$this->service->listRuns([
                    'run_id'=>isset($input['run_id'])&&$input['run_id']!==''?self::id($input['run_id']):null,
                    'term_id'=>isset($input['term_id'])&&$input['term_id']!==''?self::id($input['term_id']):null,
                    'parent_run_id'=>isset($input['parent_run_id'])&&$input['parent_run_id']!==''?self::id($input['parent_run_id']):null,
                    'status'=>isset($input['status'])?self::string($input['status'],200):'',
                    'page'=>self::id($input['page']??1),
                    'page_size'=>self::id($input['page_size']??25),
                ],$actor,$cid),
                'run-detail'=>$this->service->runDetail(self::id($input['run_id']??null),$actor,$cid,self::id($input['page']??1)),
                'submit'=>$this->service->submitDraft(self::id($input['run_id']??null),$actor,$actorName,$cid),
                'cancel'=>$this->service->cancelRun(self::id($input['run_id']??null),$actor,self::string($input['reason']??null,500),$cid),
                'return-run'=>$this->service->returnRun(self::id($input['run_id']??null),$actor,self::string($input['remarks']??null,1000),$cid),
                'return-assessment'=>$this->service->returnAssessment(self::id($input['run_id']??null),self::id($input['assignment_id']??null),$actor,self::string($input['remarks']??null,500),$cid),
                'process'=>$this->service->process(self::id($input['run_id']??null),$actor,isset($input['intent'])&&$input['intent']!==null&&$input['intent']!==''?self::string($input['intent'],64):null,$cid,self::id($input['limit']??50)),
                'hold'=>$this->service->hold(self::id($input['run_id']??null),self::id($input['assignment_id']??null),self::string($input['reason']??null,500),$actor,isset($input['intent'])&&$input['intent']!==null&&$input['intent']!==''?self::string($input['intent'],64):null,$cid),
            };
            if($action==='list'&&in_array('billing.bulk.process',$context['permissions'],true))$data['confirmed_requests']=$this->service->activeRequests($actor);
            return ['status'=>200,'body'=>['ok'=>true,'data'=>$data,'correlation_id'=>$cid]];
        }catch(PublishedBillingException $e){
            if($this->audit!==null)($this->audit)($e->errorCode,$cid);
            return ['status'=>$e->httpStatus,'body'=>['ok'=>false,'error'=>$e->errorCode,'message'=>$e->getMessage(),'correlation_id'=>$cid]];
        }catch(Throwable){
            if($this->audit!==null)($this->audit)('READY_BILLING_UNAVAILABLE',$cid);
            return ['status'=>503,'body'=>['ok'=>false,'error'=>'READY_BILLING_UNAVAILABLE','message'=>'Billing is temporarily unavailable. Refresh and try again.','correlation_id'=>$cid]];
        }
    }

    private static function id(mixed $v):int
    {
        if((!is_int($v)&&!is_string($v))||!preg_match('/^[1-9][0-9]{0,8}$/D',(string)$v))throw new PublishedBillingException('VALIDATION_FAILED','Invalid ID or page.');
        return (int)$v;
    }

    private static function string(mixed $v,int $max):string
    {
        if(!is_string($v)||mb_strlen($v)>$max)throw new PublishedBillingException('VALIDATION_FAILED','Invalid request field.');
        return $v;
    }
}
