<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingManifest.php';
require_once __DIR__.'/../../PaymentMoney.php';

/** Only the Ready workflow metadata tables are writable here. Never owns financial SQL. */
final class ReadyBillingRepository
{
    public const APPROVAL_EXPIRY_DAYS=7;

    public function __construct(public readonly PDO $pdo){}

    public function run(int $id):array
    {
        $q=$this->pdo->prepare('SELECT * FROM ready_billing_runs WHERE run_id=?');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new PublishedBillingException('RUN_NOT_FOUND','Billing run not found.',404);
        return $r;
    }

    public function lockRun(int $id):array
    {
        if(!$this->pdo->inTransaction())throw new LogicException('Run lock needs a transaction');
        $q=$this->pdo->prepare('SELECT * FROM ready_billing_runs WHERE run_id=? FOR UPDATE');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new PublishedBillingException('RUN_NOT_FOUND','Billing run not found.',404);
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

    public function recordRevision(
        int $runId,
        int $revisionNo,
        string $manifestHash,
        string $confirmedManifestJson,
        ?string $duplicateReportJson,
        ?string $summaryJson,
        int $submittedBy,
        ?string $submittedByName,
        string $submittedAt,
        string $expiresAt,
        ?string $remarks,
        string $cid
    ):void {
        if(!$this->pdo->inTransaction())throw new LogicException('Revision snapshot needs a transaction');
        $q=$this->pdo->prepare(
            'INSERT INTO ready_billing_run_revisions(run_id,revision_no,manifest_hash,confirmed_manifest,duplicate_report_json,summary_json,submitted_by,submitted_by_name_snapshot,submitted_at,expires_at,remarks,correlation_id)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $q->execute([$runId,$revisionNo,$manifestHash,$confirmedManifestJson,$duplicateReportJson,$summaryJson,$submittedBy,$submittedByName,$submittedAt,$expiresAt,$remarks,$cid]);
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
        if(!$a)throw new PublishedBillingException('ASSIGNMENT_NOT_FOUND','Selected student assignment not found.',404);
        return $a;
    }

    public function expireOverdueRuns(int $actor,string $cid):int
    {
        if($this->pdo->inTransaction())return 0;
        $q=$this->pdo->query("SELECT run_id FROM ready_billing_runs WHERE status IN ('SUBMITTED','RESUBMITTED') AND expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP(6)");
        $ids=$q->fetchAll(PDO::FETCH_COLUMN);
        $expired=0;
        foreach($ids as $rawId){
            $rid=(int)$rawId;
            $this->pdo->beginTransaction();
            try{
                $run=$this->lockRun($rid);
                if(in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)&&$run['expires_at']!==null&&$this->isTimestampExpired((string)$run['expires_at'])){
                    $this->pdo->prepare("UPDATE ready_billing_runs SET status='EXPIRED' WHERE run_id=?")->execute([$rid]);
                    $this->event($run,null,$actor,'RUN_EXPIRED',['before'=>$run['status'],'after'=>'EXPIRED','expires_at'=>$run['expires_at']],'Approval request expired after '.self::APPROVAL_EXPIRY_DAYS.' calendar days.',$cid);
                    $expired++;
                }
                $this->pdo->commit();
            }catch(Throwable){
                if($this->pdo->inTransaction())$this->pdo->rollBack();
            }
        }
        return $expired;
    }

    public function isTimestampExpired(?string $expiresAt):bool
    {
        if($expiresAt===null||trim($expiresAt)==='')return false;
        $q=$this->pdo->prepare('SELECT CASE WHEN ? <= CURRENT_TIMESTAMP(6) THEN 1 ELSE 0 END');
        $q->execute([$expiresAt]);
        return (int)$q->fetchColumn()===1;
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
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw new PublishedBillingException('WORKFLOW_UNAVAILABLE','Could not save workflow outcome. Refresh and try again.',503);}
    }

    public static function message(string $code):string
    {
        return match($code){
            'YEAR_REQUIRED'=>'Year level is missing in the academic source. Request a Registrar correction.',
            'PROGRAM_REQUIRED'=>'Program/course code is missing in the academic source. Request a Registrar correction.',
            'PREVIEW_CHANGED','SCOPE_CHANGED'=>'Fee schedule or student context changed. Generate a fresh preview.',
            'TERM_NOT_OPEN','SUMMER_NOT_BILLED'=>'Billing is unavailable for this academic term.',
            'HELD_REPREVIEW'=>'Student is on hold. Create a new preview before re-including.',
            default=>'Student billing did not complete. Check the source record and create a new preview.'
        };
    }

    public function listRuns(array $filters=[]):array
    {
        $where=[];$params=[];
        if(isset($filters['run_id'])&&$filters['run_id']>0){$where[]='r.run_id=?';$params[]=(int)$filters['run_id'];}
        if(isset($filters['term_id'])&&$filters['term_id']>0){$where[]='r.academic_term_id=?';$params[]=(int)$filters['term_id'];}
        if(isset($filters['parent_run_id'])&&$filters['parent_run_id']>0){$where[]='r.parent_run_id=?';$params[]=(int)$filters['parent_run_id'];}
        if(isset($filters['status'])&&$filters['status']!==''){
            $statuses=is_array($filters['status'])?$filters['status']:explode(',',(string)$filters['status']);
            $statuses=array_values(array_filter(array_map('trim',$statuses),static fn(string $s):bool=>$s!==''));
            if($statuses!==[]){$where[]='r.status IN ('.implode(',',array_fill(0,count($statuses),'?')).')';array_push($params,...$statuses);}
        }
        $sqlWhere=$where!==[]?' WHERE '.implode(' AND ',$where):'';
        $page=max(1,(int)($filters['page']??1));
        $pageSize=min(100,max(1,(int)($filters['page_size']??25)));
        $offset=($page-1)*$pageSize;
        $c=$this->pdo->prepare('SELECT COUNT(*) FROM ready_billing_runs r'.$sqlWhere);$c->execute($params);$total=(int)$c->fetchColumn();
        $q=$this->pdo->prepare(
            'SELECT r.*, t.semester_type, ay.ay_code
             FROM ready_billing_runs r
             LEFT JOIN academic_terms t ON t.academic_term_id=r.academic_term_id
             LEFT JOIN academic_years ay ON ay.academic_year_id=t.academic_year_id'
            .$sqlWhere.' ORDER BY r.run_id DESC LIMIT ? OFFSET ?'
        );
        foreach($params as $i=>$p)$q->bindValue($i+1,$p);
        $q->bindValue(count($params)+1,$pageSize,PDO::PARAM_INT);
        $q->bindValue(count($params)+2,$offset,PDO::PARAM_INT);
        $q->execute();
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $runs=[];
        foreach($rows as $r)$runs[]=$this->hydrateRunRow($r);
        return ['runs'=>$runs,'total'=>$total,'page'=>$page,'page_size'=>$pageSize];
    }

    /** Exact server-side KPI counts & integer-centavo total across ALL runs (uncapped by list pagination). */
    public function runKpiSummary(?int $termId=null):array
    {
        $where='';$params=[];
        if($termId!==null&&$termId>0){$where=' WHERE academic_term_id=?';$params[]=$termId;}
        $countStmt=$this->pdo->prepare(
            "SELECT
                COUNT(*) AS total_runs,
                COALESCE(SUM(CASE WHEN status IN ('SUBMITTED','RESUBMITTED') THEN 1 ELSE 0 END), 0) AS pending_review_count,
                COALESCE(SUM(CASE WHEN status IN ('APPROVED_PENDING_POSTING','POSTING_FAILED') THEN 1 ELSE 0 END), 0) AS approved_queue_count,
                COALESCE(SUM(CASE WHEN status = 'RETURNED_FOR_CORRECTION' THEN 1 ELSE 0 END), 0) AS returned_count
             FROM ready_billing_runs".$where
        );
        $countStmt->execute($params);
        $counts=$countStmt->fetch(PDO::FETCH_ASSOC)?:[];

        $pendingWhere=" WHERE status IN ('SUBMITTED','RESUBMITTED')";
        $pendingParams=[];
        if($termId!==null&&$termId>0){$pendingWhere.=' AND academic_term_id=?';$pendingParams[]=$termId;}
        $sumStmt=$this->pdo->prepare(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(summary_json, '$.total_amount_centavos')) AS total_cents,
                    JSON_UNQUOTE(JSON_EXTRACT(summary_json, '$.total_amount')) AS total_amt
             FROM ready_billing_runs".$pendingWhere
        );
        $sumStmt->execute($pendingParams);
        $pendingCentavos=0;
        while($row=$sumStmt->fetch(PDO::FETCH_ASSOC)){
            $rawCents=$row['total_cents']??null;
            if($rawCents!==null&&$rawCents!==''&&$rawCents!=='null'&&preg_match('/^-?[0-9]+$/',(string)$rawCents)){
                $pendingCentavos+=(int)$rawCents;
                continue;
            }
            $rawAmt=$row['total_amt']??null;
            if($rawAmt!==null&&$rawAmt!==''&&$rawAmt!=='null'){
                try{$pendingCentavos+=PaymentMoney::signedCentavosFromDecimal((string)$rawAmt);}catch(Throwable){}
            }
        }

        return [
            'pending_review_count'=>(int)($counts['pending_review_count']??0),
            'pending_assessment_total_centavos'=>$pendingCentavos,
            'pending_assessment_total'=>PaymentMoney::signedCentavosToDecimalString($pendingCentavos),
            'approved_queue_count'=>(int)($counts['approved_queue_count']??0),
            'returned_count'=>(int)($counts['returned_count']??0),
            'total_runs'=>(int)($counts['total_runs']??0),
        ];
    }

    public function revisions(int $runId):array
    {
        $q=$this->pdo->prepare('SELECT revision_id,run_id,revision_no,manifest_hash,submitted_by,submitted_by_name_snapshot,submitted_at,expires_at,remarks,correlation_id,summary_json,duplicate_report_json FROM ready_billing_run_revisions WHERE run_id=? ORDER BY revision_no DESC');
        $q->execute([$runId]);
        $out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            $r['revision_id']=(int)$r['revision_id'];
            $r['run_id']=(int)$r['run_id'];
            $r['revision_no']=(int)$r['revision_no'];
            $r['submitted_by']=(int)$r['submitted_by'];
            $r['summary']=$r['summary_json']===null?null:json_decode($r['summary_json'],true,512,JSON_THROW_ON_ERROR);
            $r['duplicate_report']=$r['duplicate_report_json']===null?[]:json_decode($r['duplicate_report_json'],true,512,JSON_THROW_ON_ERROR);
            unset($r['summary_json'],$r['duplicate_report_json']);
            $out[]=$r;
        }
        return $out;
    }

    public function events(int $runId,int $limit=100):array
    {
        $q=$this->pdo->prepare('SELECT event_id,run_id,assignment_id,student_id,actor_id,action,metadata_json,reason,correlation_id,created_at FROM ready_billing_events WHERE run_id=? ORDER BY event_id DESC LIMIT ?');
        $q->bindValue(1,$runId,PDO::PARAM_INT);$q->bindValue(2,$limit,PDO::PARAM_INT);$q->execute();
        $out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            $r['event_id']=(int)$r['event_id'];
            $r['metadata']=json_decode($r['metadata_json'],true,512,JSON_THROW_ON_ERROR);
            unset($r['metadata_json']);
            $out[]=$r;
        }
        return $out;
    }

    public function status(int $runId,int $page=1,bool $includeAudit=false):array
    {
        $run=$this->run($runId);
        $q=$this->pdo->prepare('SELECT status,COUNT(*) n FROM ready_billing_assignments WHERE run_id=? GROUP BY status');$q->execute([$runId]);
        $counts=array_fill_keys(['Pending','Processing','Held','Returned','Billed','NoChange','NeedsAttention'],0);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$counts[$r['status']]=(int)$r['n'];
        $q=$this->pdo->prepare('SELECT assignment_id,student_id,status,billing_id,result_json,safe_error_code,hold_reason,return_remarks,returned_by,returned_at,confirmed_context FROM ready_billing_assignments WHERE run_id=? ORDER BY position_no LIMIT 50 OFFSET ?');
        $q->bindValue(1,$runId,PDO::PARAM_INT);$q->bindValue(2,(max(1,$page)-1)*50,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$r){
            $context=json_decode($r['confirmed_context'],true,512,JSON_THROW_ON_ERROR);
            $r['assignment_id']=(int)$r['assignment_id'];
            $r['student_id']=(int)$r['student_id'];
            $r['billing_id']=$r['billing_id']===null?null:(int)$r['billing_id'];
            $r['student']=$context['student'];
            $r['preview']=$context['preview']??null;
            $r['plan_error']=$context['error']??null;
            unset($r['confirmed_context']);
            $r['result']=$r['result_json']===null?null:json_decode($r['result_json'],true,512,JSON_THROW_ON_ERROR);
            unset($r['result_json']);
        }unset($r);
        $hydrated=$this->hydrateRunRow($run);
        $isApprovedStage=in_array($hydrated['status'],['APPROVED_PENDING_POSTING','POSTING_FAILED','POSTED','Running','Completed','CompletedWithExceptions'],true);
        $complete=$isApprovedStage && ($counts['Pending']+$counts['Processing']+$counts['Returned']===0);
        $payload=[
            'run_id'=>$runId,
            'term_id'=>(int)$run['academic_term_id'],
            'parent_run_id'=>$hydrated['parent_run_id'],
            'operation'=>$run['operation'],
            'status'=>$hydrated['status'],
            'revision_no'=>$hydrated['revision_no'],
            'manifest_hash'=>$hydrated['manifest_hash'],
            'actor_id'=>$hydrated['actor_id'],
            'submitted_by'=>$hydrated['submitted_by'],
            'submitted_by_name_snapshot'=>$hydrated['submitted_by_name_snapshot'],
            'submitted_at'=>$hydrated['submitted_at'],
            'expires_at'=>$hydrated['expires_at'],
            'approved_by'=>$hydrated['approved_by'],
            'approved_by_name_snapshot'=>$hydrated['approved_by_name_snapshot'],
            'approved_at'=>$hydrated['approved_at'],
            'returned_by'=>$hydrated['returned_by'],
            'returned_at'=>$hydrated['returned_at'],
            'return_remarks'=>$hydrated['return_remarks'],
            'cancelled_by'=>$hydrated['cancelled_by'],
            'cancelled_at'=>$hydrated['cancelled_at'],
            'cancellation_reason'=>$hydrated['cancellation_reason'],
            'source_retrieved_at'=>$hydrated['source_retrieved_at'],
            'eligibility_cutoff_at'=>$hydrated['eligibility_cutoff_at'],
            'summary'=>$hydrated['summary'],
            'duplicate_report'=>$hydrated['duplicate_report'],
            'counts'=>$counts,
            'complete'=>$complete,
            'assignments'=>$rows,
            'page'=>max(1,$page),
            'total'=>array_sum($counts),
        ];
        if($includeAudit){
            $payload['revisions']=$this->revisions($runId);
            $payload['events']=$this->events($runId);
        }
        return $payload;
    }

    public function reconcile(int $runId):array
    {
        // No run lock is held during per-student generation. Counts are always derived.
        $status=$this->status($runId);
        $postable=in_array($status['status'],['APPROVED_PENDING_POSTING','POSTING_FAILED','Running'],true);
        if($postable && $status['complete']){
            $next=$status['counts']['NeedsAttention']>0?'POSTING_FAILED':'POSTED';
            $this->pdo->prepare('UPDATE ready_billing_runs SET status=?,completed_at=CASE WHEN ?= \'POSTED\' THEN COALESCE(completed_at,CURRENT_TIMESTAMP(6)) ELSE completed_at END WHERE run_id=?')
                ->execute([$next,$next,$runId]);
            $status['status']=$next;
        }
        return $status;
    }

    private function hydrateRunRow(array $r):array
    {
        return [
            'run_id'=>(int)$r['run_id'],
            'academic_term_id'=>(int)$r['academic_term_id'],
            'ay_code'=>$r['ay_code']??null,
            'semester_type'=>$r['semester_type']??null,
            'parent_run_id'=>isset($r['parent_run_id'])&&$r['parent_run_id']!==null?(int)$r['parent_run_id']:null,
            'operation'=>$r['operation'],
            'revision_no'=>(int)($r['revision_no']??1),
            'status'=>$r['status'],
            'actor_id'=>(int)$r['actor_id'],
            'manifest_hash'=>$r['manifest_hash'],
            'submitted_by'=>isset($r['submitted_by'])&&$r['submitted_by']!==null?(int)$r['submitted_by']:null,
            'submitted_by_name_snapshot'=>$r['submitted_by_name_snapshot']??null,
            'submitted_at'=>$r['submitted_at']??null,
            'expires_at'=>$r['expires_at']??null,
            'approved_by'=>isset($r['approved_by'])&&$r['approved_by']!==null?(int)$r['approved_by']:null,
            'approved_by_name_snapshot'=>$r['approved_by_name_snapshot']??null,
            'approved_at'=>$r['approved_at']??null,
            'returned_by'=>isset($r['returned_by'])&&$r['returned_by']!==null?(int)$r['returned_by']:null,
            'returned_at'=>$r['returned_at']??null,
            'return_remarks'=>$r['return_remarks']??null,
            'cancelled_by'=>isset($r['cancelled_by'])&&$r['cancelled_by']!==null?(int)$r['cancelled_by']:null,
            'cancelled_at'=>$r['cancelled_at']??null,
            'cancellation_reason'=>$r['cancellation_reason']??null,
            'source_retrieved_at'=>$r['source_retrieved_at']??null,
            'eligibility_cutoff_at'=>$r['eligibility_cutoff_at']??null,
            'created_at'=>$r['created_at']??null,
            'completed_at'=>$r['completed_at']??null,
            'summary'=>isset($r['summary_json'])&&$r['summary_json']!==null?json_decode($r['summary_json'],true,512,JSON_THROW_ON_ERROR):null,
            'duplicate_report'=>isset($r['duplicate_report_json'])&&$r['duplicate_report_json']!==null?json_decode($r['duplicate_report_json'],true,512,JSON_THROW_ON_ERROR):[],
        ];
    }
}
