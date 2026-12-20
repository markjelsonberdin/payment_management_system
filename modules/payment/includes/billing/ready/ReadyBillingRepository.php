<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingManifest.php';

/** Only the four Ready workflow tables are writable here. Never owns financial SQL. */
final class ReadyBillingRepository
{
    public function __construct(public readonly PDO $pdo){}
    public function run(int $id):array
    {
        $q=$this->pdo->prepare('SELECT * FROM ready_billing_runs WHERE run_id=?');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new PublishedBillingException('RUN_NOT_FOUND','Hindi nakita ang billing run.',404);
        return $r;
    }
    public function request(int $actor,string $key):?array
    {
        $q=$this->pdo->prepare('SELECT * FROM ready_billing_runs WHERE actor_id=? AND request_key=?');$q->execute([$actor,$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public function event(array $run,?array $assignment,int $actor,string $action,array $metadata,?string $reason,string $cid):void
    {
        if(!$this->pdo->inTransaction())throw new LogicException('Workflow audit needs the mutation transaction');
        $q=$this->pdo->prepare('INSERT INTO ready_billing_events(run_id,assignment_id,academic_term_id,student_id,actor_id,action,metadata_json,reason,correlation_id) VALUES(?,?,?,?,?,?,?,?,?)');
        $q->execute([$run['run_id'],$assignment['assignment_id']??null,$run['academic_term_id'],$assignment['student_id']??null,$actor,$action,ReadyBillingManifest::json($metadata),$reason,$cid]);
    }
    public function state(array $run,array $a,int $actor,string $state,string $reason,?string $code):void
    {
        $q=$this->pdo->prepare('INSERT INTO ready_billing_student_states(academic_term_id,student_id,state,reason,safe_error_code,actor_id,assignment_id) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE state=VALUES(state),reason=VALUES(reason),safe_error_code=VALUES(safe_error_code),actor_id=VALUES(actor_id),assignment_id=VALUES(assignment_id)');
        $q->execute([$run['academic_term_id'],$a['student_id'],$state,$reason,$code,$actor,$a['assignment_id']]);
    }
    public function lockAssignment(int $id):array
    {
        if(!$this->pdo->inTransaction())throw new LogicException('Assignment lock needs a transaction');
        $q=$this->pdo->prepare('SELECT * FROM ready_billing_assignments WHERE assignment_id=? FOR UPDATE');$q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);
        if(!$a)throw new PublishedBillingException('ASSIGNMENT_NOT_FOUND','Hindi nakita ang napiling student.',404);
        return $a;
    }
    public function failure(array $run,int $id,int $actor,string $code,string $cid):void
    {
        if($this->pdo->inTransaction())throw new LogicException('Failure metadata follows financial rollback');
        $this->pdo->beginTransaction();
        try{
            $a=$this->lockAssignment($id);
            if(!in_array($a['status'],['Pending','Processing'],true)){$this->pdo->rollBack();return;}
            if($a['status']==='Processing' && strtotime($a['claim_expires_at'].' +08:00')>time()){$this->pdo->rollBack();return;}
            $message=self::message($code);
            $this->pdo->prepare("UPDATE ready_billing_assignments SET status='NeedsAttention',safe_error_code=?,claim_token=NULL,claim_expires_at=NULL,result_json=? WHERE assignment_id=?")
                ->execute([$code,ReadyBillingManifest::json(['outcome'=>'NeedsAttention','error'=>$code,'message'=>$message]),$id]);
            $q=$this->pdo->prepare('SELECT state FROM ready_billing_student_states WHERE academic_term_id=? AND student_id=? FOR UPDATE');$q->execute([$run['academic_term_id'],$a['student_id']]);
            $current=$q->fetchColumn();
            if($current!=='Held')$this->state($run,$a,$actor,'NeedsAttention',$message,$code);
            $this->event($run,$a,$actor,'NEEDS_ATTENTION',['before'=>$a['status'],'after'=>'NeedsAttention','error'=>$code],null,$cid);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw new PublishedBillingException('WORKFLOW_UNAVAILABLE','Hindi na-save ang workflow result. I-refresh at subukan muli.',503);}
    }
    public static function message(string $code):string
    {
        return match($code){
            'YEAR_REQUIRED'=>'Kulang ang year level sa academic source. Ipaayos sa Registrar.',
            'PROGRAM_REQUIRED'=>'Kulang ang course sa academic source. Ipaayos sa Registrar.',
            'PREVIEW_CHANGED','SCOPE_CHANGED'=>'Nagbago ang fees o student context. Kailangan ng bagong preview.',
            'TERM_NOT_OPEN','SUMMER_NOT_BILLED'=>'Hindi available ang billing sa term na ito.',
            'HELD_REPREVIEW'=>'Naka-hold ang student. Gumawa ng bagong preview bago isama.',
            default=>'Hindi natapos ang billing ng student. I-check ang source at gumawa ng bagong preview.'
        };
    }
    public function status(int $runId,int $page=1):array
    {
        $run=$this->run($runId);
        $q=$this->pdo->prepare('SELECT status,COUNT(*) n FROM ready_billing_assignments WHERE run_id=? GROUP BY status');$q->execute([$runId]);
        $counts=array_fill_keys(['Pending','Processing','Held','Billed','NoChange','NeedsAttention'],0);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$counts[$r['status']]=(int)$r['n'];
        $q=$this->pdo->prepare('SELECT assignment_id,student_id,status,billing_id,result_json,safe_error_code,hold_reason,confirmed_context FROM ready_billing_assignments WHERE run_id=? ORDER BY position_no LIMIT 50 OFFSET ?');
        $q->bindValue(1,$runId,PDO::PARAM_INT);$q->bindValue(2,(max(1,$page)-1)*50,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$r){$context=json_decode($r['confirmed_context'],true,512,JSON_THROW_ON_ERROR);$r['student']=$context['student'];unset($r['confirmed_context']);$r['result']=$r['result_json']===null?null:json_decode($r['result_json'],true,512,JSON_THROW_ON_ERROR);unset($r['result_json']);}unset($r);
        return ['run_id'=>$runId,'term_id'=>(int)$run['academic_term_id'],'operation'=>$run['operation'],'counts'=>$counts,'complete'=>$counts['Pending']+$counts['Processing']===0,'assignments'=>$rows,'page'=>max(1,$page),'total'=>array_sum($counts)];
    }
    public function reconcile(int $runId):array
    {
        // No run lock is held during per-student generation. Counts are always derived.
        $status=$this->status($runId);
        if($status['complete'])$this->pdo->prepare("UPDATE ready_billing_runs SET status=?,completed_at=COALESCE(completed_at,CURRENT_TIMESTAMP(6)) WHERE run_id=?")
            ->execute([$status['counts']['NeedsAttention']>0?'CompletedWithExceptions':'Completed',$runId]);
        return $status;
    }
}
