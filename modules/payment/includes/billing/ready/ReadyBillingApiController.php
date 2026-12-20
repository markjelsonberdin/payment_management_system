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
            if(!in_array($method,['GET','POST'],true))throw new PublishedBillingException('METHOD_NOT_ALLOWED','Gumamit ng GET o POST.',405);
            $action=$input['action']??($method==='GET'?'list':'');
            if(!is_string($action))throw new PublishedBillingException('VALIDATION_FAILED','Invalid action.');
            $required=match($action){
                'list','detail','status','attention'=>['billing.bulk.view'],
                'preview','add-missing'=>['billing.bulk.preview'],
                'reprocess'=>['billing.bulk.retry','billing.bulk.process','billing.bulk.preview'],
                'reinclude'=>['billing.bulk.process','billing.bulk.preview'],
                'confirm'=>['billing.bulk.create','billing.bulk.process'],
                'process','hold'=>['billing.bulk.process'],
                default=>throw new PublishedBillingException('UNKNOWN_ACTION','Hindi kilalang action.',404)
            };
            $read=in_array($action,['list','detail','status','attention'],true);
            if(($read&&$method!=='GET')||(!$read&&$method!=='POST'))throw new PublishedBillingException('METHOD_NOT_ALLOWED','Invalid request method.',405);
            if(!($context['authenticated']??false)||($context['actor_id']??0)<1||array_diff($required,$context['permissions']??[])!==[])throw new PublishedBillingException('FORBIDDEN','Wala kang access sa action na ito.',403);
            if($method==='POST'&&!($context['csrf_valid']??false))throw new PublishedBillingException('CSRF_INVALID','Expired ang security token. I-refresh ang page.',403);
            $allowed=match($action){
                'list'=>['action','term_id','tab','page','operation','joined_since','search'],
                'attention'=>['action','term_id','page'],
                'detail'=>['action','term_id','tab','group','page','operation'],
                'status'=>['action','run_id','page'],
                'preview','add-missing','reprocess','reinclude'=>['action','term_id','selector'],
                'confirm'=>['action','ticket','holds'],
                'process'=>['action','run_id','intent','limit'],
                'hold'=>['action','run_id','assignment_id','intent','reason']
            };
            if(array_diff(array_keys($input),$allowed)!==[])throw new PublishedBillingException('VALIDATION_FAILED','May invalid fields sa request.');
            $term=$action==='status'||in_array($action,['confirm','process','hold'],true)?0:(isset($input['term_id'])?self::id($input['term_id']):($this->openTerm)());
            $actor=(int)$context['actor_id'];
            if(in_array($action,['preview','add-missing','reprocess','reinclude'],true)){
                $selector=$input['selector']??null;if(!is_array($selector))throw new PublishedBillingException('SCOPE_INVALID','Pumili ng scope.');
                $selector['operation']=match($action){'add-missing'=>'AddMissing','reprocess'=>'Reprocess',default=>$selector['operation']??'Generate'};
                if(($selector['operation']??'Generate')==='Reprocess' && array_diff(['billing.bulk.retry','billing.bulk.process'],$context['permissions'])!==[])throw new PublishedBillingException('FORBIDDEN','Wala kang access sa reprocess.',403);
                $data=$this->service->preview($term,$selector,$actor);
            }elseif($action==='confirm'){
                $ticket=self::string($input['ticket']??null,64);
                if($this->service->previewOperation($ticket)==='Reprocess' && !in_array('billing.bulk.retry',$context['permissions'],true))throw new PublishedBillingException('FORBIDDEN','Wala kang access sa reprocess.',403);
                if(!is_array($input['holds']??[]))throw new PublishedBillingException('HOLD_INVALID','Invalid hold list.');
                $data=$this->service->confirm($ticket,$input['holds']??[],$actor,$cid);
            }else $data=match($action){
                'list'=>$this->service->workspace($term,self::string($input['tab']??'All',20),self::id($input['page']??1),self::string($input['operation']??'Generate',20),self::string($input['joined_since']??'',16),self::string($input['search']??'',120)),
                'attention'=>$this->service->attention($term,self::id($input['page']??1)),
                'detail'=>$this->service->detail($term,self::string($input['group']??null,160),self::string($input['tab']??'All',20),self::id($input['page']??1),self::string($input['operation']??'Generate',20)),
                'status'=>$this->service->status(self::id($input['run_id']??null),self::id($input['page']??1)),
                'process'=>$this->service->process(self::id($input['run_id']??null),$actor,self::string($input['intent']??null,64),$cid,self::id($input['limit']??50)),
                'hold'=>$this->service->hold(self::id($input['run_id']??null),self::id($input['assignment_id']??null),self::string($input['reason']??null,500),$actor,self::string($input['intent']??null,64),$cid)
            };
            if($action==='list'&&in_array('billing.bulk.process',$context['permissions'],true))$data['confirmed_requests']=$this->service->activeRequests($actor);
            return ['status'=>200,'body'=>['ok'=>true,'data'=>$data,'correlation_id'=>$cid]];
        }catch(PublishedBillingException $e){
            if($this->audit!==null)($this->audit)($e->errorCode,$cid);
            return ['status'=>$e->httpStatus,'body'=>['ok'=>false,'error'=>$e->errorCode,'message'=>$e->getMessage(),'correlation_id'=>$cid]];
        }catch(Throwable){
            if($this->audit!==null)($this->audit)('READY_BILLING_UNAVAILABLE',$cid);
            return ['status'=>503,'body'=>['ok'=>false,'error'=>'READY_BILLING_UNAVAILABLE','message'=>'Hindi available ang billing. I-refresh at subukan muli.','correlation_id'=>$cid]];
        }
    }
    private static function id(mixed $v):int
    {
        if((!is_int($v)&&!is_string($v))||!preg_match('/^[1-9][0-9]{0,8}$/D',(string)$v))throw new PublishedBillingException('VALIDATION_FAILED','Invalid ID o page.');
        return (int)$v;
    }
    private static function string(mixed $v,int $max):string
    {
        if(!is_string($v)||mb_strlen($v)>$max)throw new PublishedBillingException('VALIDATION_FAILED','Invalid request field.');
        return $v;
    }
}
