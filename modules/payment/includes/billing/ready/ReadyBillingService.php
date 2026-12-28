<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingParticipant.php';

final class ReadyBillingService
{
    private array $session;
    private readonly string $sessionHash;
    public readonly ReadyBillingReadModel $read;
    private readonly ReadyBillingRepository $repo;
    private readonly PublishedScheduleBillingWriter $writer;

    public function __construct(private readonly PDO $pdo,PublishedBillingTermReader $terms,ReadyBillingCohortProvider $provider,array &$session,string $sessionKey)
    {
        if($sessionKey==='')throw new LogicException('A server session is required');
        $this->session=&$session;$this->sessionHash=hash('sha256',$sessionKey);
        $this->read=new ReadyBillingReadModel($pdo,$terms,$provider);$this->repo=new ReadyBillingRepository($pdo);$this->writer=new PublishedScheduleBillingWriter($pdo,$terms);
    }

    public function workspace(int $termId,string $tab='All',int $page=1,string $operation='Generate',string $since='',string $search=''):array
    {
        if(!in_array($tab,ReadyBillingReadModel::TABS,true)||!in_array($operation,['Generate','AddMissing','Reprocess'],true))throw new PublishedBillingException('SCOPE_INVALID','Invalid tab or operation.');
        if($since!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/D',$since)||strtotime($since)===false))throw new PublishedBillingException('SCOPE_INVALID','Invalid date filter.');
        if(mb_strlen($search)>120)throw new PublishedBillingException('SCOPE_INVALID','Invalid search.');
        $term=$this->read->term($termId);$rows=$this->read->students($termId);
        $sourceMeta=$this->read->sourceMetadata();
        $freshnessHours=ReadyBillingReadModel::freshnessHours();
        $isFresh=true;
        try{$this->read->assertSourceFreshness($sourceMeta);}catch(PublishedBillingException){$isFresh=false;}
        $counts=['Waiting'=>0,'NeedsAttention'=>0,'Billed'=>0];$types=array_fill_keys(ReadyBillingReadModel::TABS,0);$groups=[];$attention=[];
        foreach($rows as $row){
            if($row['billing_id']!==null)$counts['Billed']++;
            if($row['state']==='NeedsAttention'||$row['context_error']!==null)$counts['NeedsAttention']++;
            elseif($row['billing_id']===null)$counts['Waiting']++;
            if($row['state']==='NeedsAttention'||$row['context_error']!==null)$attention[]=$row;
            $eligible=match($operation){'AddMissing'=>$row['billing_id']!==null,'Reprocess'=>$row['state']==='NeedsAttention',default=>$row['billing_id']===null};
            if($operation!=='Reprocess'&&$row['state']==='NeedsAttention')$eligible=false;
            if(!$eligible)continue;
            $types[$row['type']]++;$types['All']++;
            if($tab!=='All'&&$row['type']!==$tab)continue;
            if($since!==''&&str_replace(' ','T',$row['joined_at'])<$since)continue;
            if($search!==''&&!ReadyBillingReadModel::matches($row,$search))continue;
            $key=$row['group_key'];
            if(!isset($groups[$key]))$groups[$key]=['key'=>$key,'program'=>$row['program_name'],'year'=>$row['year_level'],'count'=>0,'joined_count'=>0,'fees'=>[],'amount_from'=>null,'amount_to'=>null,'needs_attention'=>0,'held'=>0];
            $g=&$groups[$key];$g['count']++;if($since!==''&&str_replace(' ','T',$row['joined_at'])>=$since)$g['joined_count']++;
            if($row['state']==='Held')$g['held']++;
            try{$p=$this->plan($termId,$row);if($p['error']!==null){$g['needs_attention']++;continue;}
                foreach($p['preview']['items'] as $line)$g['fees'][$line['group_name']]=true;
                $c=$p['preview']['amount_centavos'];$g['amount_from']=$g['amount_from']===null?$c:min($g['amount_from'],$c);$g['amount_to']=$g['amount_to']===null?$c:max($g['amount_to'],$c);
            }finally{unset($g);}
        }
        ksort($groups,SORT_STRING);$groupRows=array_values($groups);
        foreach($groupRows as &$g){$g['fees']=array_keys($g['fees']);$g['amount_from']=$g['amount_from']===null?null:LedgerMoney::fromCentavos($g['amount_from']);$g['amount_to']=$g['amount_to']===null?null:LedgerMoney::fromCentavos($g['amount_to']);}unset($g);
        return [
            'term'=>$term,
            'counts'=>$counts,
            'types'=>$types,
            'tab'=>$tab,
            'operation'=>$operation,
            'groups'=>array_slice($groupRows,(max(1,$page)-1)*20,20),
            'group_count'=>count($groupRows),
            'page'=>max(1,$page),
            'needs_attention'=>array_slice($attention,0,50),
            'attention_total'=>count($attention),
            'source_metadata'=>[
                'retrieved_at'=>$sourceMeta['retrieved_at'],
                'eligibility_cutoff_at'=>$sourceMeta['eligibility_cutoff_at'],
                'freshness_hours'=>$freshnessHours,
                'is_fresh'=>$isFresh,
                'source_duplicate_count'=>count($sourceMeta['duplicates']),
            ],
        ];
    }

    public function detail(int $termId,string $group,string $tab='All',int $page=1,string $operation='Generate'):array
    {
        $rows=$this->read->scope($termId,['tab'=>$tab,'groups'=>[$group],'operation'=>$operation]);
        return ['students'=>array_slice($rows,(max(1,$page)-1)*50,50),'total'=>count($rows),'page'=>max(1,$page)];
    }

    private function plan(int $term,array $row):array
    {
        try{
            if($row['context_error']!==null)throw new PublishedBillingException($row['context_error'],ReadyBillingRepository::message($row['context_error']));
            $preview=$this->writer->preview($term,ReadyBillingManifest::context($row));
            [$billing,$items]=ReadyBillingManifest::financialState($this->pdo,$row,$term);
            return ['student'=>$row,'plan_hash'=>ReadyBillingManifest::plan($row,$preview,$billing,$items),'preview'=>$preview,'error'=>null];
        }catch(PublishedBillingException $e){
            if(in_array($e->errorCode,['ACADEMIC_SOURCE_UNAVAILABLE','ACADEMIC_CONTEXT_UNAVAILABLE','TERM_NOT_OPEN','SUMMER_NOT_BILLED','TERM_NOT_FOUND','NO_PUBLISHED_SCHEDULE','PUBLISHED_SCHEDULE_INVALID','PUBLISHED_SCHEDULE_UNAVAILABLE'],true))throw $e;
            return ['student'=>$row,'plan_hash'=>ReadyBillingManifest::hash(['context'=>ReadyBillingManifest::context($row),'error'=>$e->errorCode]),'preview'=>null,'error'=>$e->errorCode];
        }
    }

    private function manifest(int $term,array $selector):array
    {
        $termRow=$this->read->term($term);$rows=$this->read->scope($term,$selector);
        $sourceMeta=$this->read->assertSourceFreshness();
        $entries=[];
        foreach($rows as $row)$entries[]=$this->plan($term,$row);
        $duplicates=$this->buildDuplicateReport($term,$entries,$sourceMeta['duplicates']);
        return [
            'term'=>array_intersect_key($termRow,array_flip(['academic_term_id','ay_code','semester_type','status'])),
            'selector'=>$selector,
            'entries'=>$entries,
            'source_metadata'=>[
                'retrieved_at'=>$sourceMeta['retrieved_at'],
                'eligibility_cutoff_at'=>$sourceMeta['eligibility_cutoff_at'],
                'freshness_hours'=>$sourceMeta['freshness_hours'],
            ],
            'duplicate_report'=>$duplicates,
        ];
    }

    private function digest(array $m):string
    {
        $entries=[];foreach($m['entries'] as $e)$entries[]=['id'=>$e['student']['student_id'],'type'=>$e['student']['type'],'group'=>$e['student']['group_key'],'state'=>$e['student']['state'],'state_assignment'=>$e['student']['state_assignment_id'],'reason'=>$e['student']['reason'],'plan_hash'=>$e['plan_hash']];
        return ReadyBillingManifest::hash(['term'=>$m['term'],'selector'=>$m['selector'],'entries'=>$entries,'source_metadata'=>$m['source_metadata']]);
    }

    /** Exact integer-centavo summary, fee breakdown, exclusion report, and validation warnings (zero floats). */
    private function buildSummary(array $entries,array $heldMap,array $duplicateReport):array
    {
        $totalCentavos=0;$includedCount=0;$heldCount=0;$needsAttentionCount=0;
        $feeBreakdown=[];$exclusions=[];$warnings=[];
        foreach($entries as $entry){
            $s=$entry['student'];$sid=(int)$s['student_id'];
            if(isset($heldMap[$sid])){
                $heldCount++;
                $exclusions[]=[
                    'student_id'=>$sid,
                    'student_number'=>$s['student_number'],
                    'full_name'=>$s['full_name'],
                    'reason'=>$heldMap[$sid],
                    'validation_result'=>$entry['error']??'HELD_BY_OFFICER',
                ];
                continue;
            }
            $includedCount++;
            if($entry['error']!==null){
                $needsAttentionCount++;
                $warnings[]=[
                    'student_id'=>$sid,
                    'student_number'=>$s['student_number'],
                    'full_name'=>$s['full_name'],
                    'code'=>$entry['error'],
                    'message'=>ReadyBillingRepository::message($entry['error']),
                ];
                continue;
            }
            $preview=$entry['preview'];
            $totalCentavos+=(int)($preview['amount_centavos']??0);
            foreach($preview['items']??[] as $line){
                $key=($line['group_name']??'Fee').'|'.($line['breakdown_name']??'Item');
                if(!isset($feeBreakdown[$key])){
                    $feeBreakdown[$key]=[
                        'group_name'=>$line['group_name']??'Fee',
                        'breakdown_name'=>$line['breakdown_name']??'Item',
                        'behavior'=>$line['behavior']??'Standard',
                        'student_count'=>0,
                        'amount_centavos'=>0,
                    ];
                }
                $feeBreakdown[$key]['student_count']++;
                $feeBreakdown[$key]['amount_centavos']+=LedgerMoney::storedToCentavos((string)$line['amount']);
            }
            foreach($preview['skipped_items']??[] as $skipped){
                $warnings[]=[
                    'student_id'=>$sid,
                    'student_number'=>$s['student_number'],
                    'full_name'=>$s['full_name'],
                    'code'=>$skipped['skipped_reason']??'SKIPPED_FEE',
                    'message'=>($skipped['breakdown_name']??'Fee').' skipped ('.($skipped['skipped_reason']??'already assessed').').',
                ];
            }
        }
        $breakdownList=[];
        ksort($feeBreakdown,SORT_STRING);
        foreach($feeBreakdown as $b){
            $b['amount']=LedgerMoney::fromCentavos($b['amount_centavos']);
            $breakdownList[]=$b;
        }
        return [
            'total_students'=>count($entries),
            'included_count'=>$includedCount,
            'held_count'=>$heldCount,
            'needs_attention_count'=>$needsAttentionCount,
            'duplicate_count'=>count($duplicateReport),
            'total_amount_centavos'=>$totalCentavos,
            'total_amount'=>LedgerMoney::fromCentavos($totalCentavos),
            'fee_breakdown'=>$breakdownList,
            'exclusion_report'=>$exclusions,
            'validation_warnings'=>$warnings,
        ];
    }

    /** Section 6.5 & 7.4: Capture auto-excluded source duplicates + already-billed duplicate fee notices. */
    private function buildDuplicateReport(int $termId,array $entries,array $sourceDuplicates):array
    {
        $report=$sourceDuplicates;
        foreach($entries as $entry){
            $s=$entry['student'];$preview=$entry['preview'];
            if(!is_array($preview))continue;
            foreach($preview['skipped_items']??[] as $skipped){
                if(!in_array($skipped['skipped_reason']??'',['ALREADY_BILLED','ALREADY_CHARGED'],true))continue;
                $origRun=null;
                if(($preview['billing_id']??null)!==null){
                    $q=$this->pdo->prepare("SELECT run_id FROM ready_billing_assignments WHERE billing_id=? AND status='Billed' ORDER BY assignment_id ASC LIMIT 1");
                    $q->execute([(int)$preview['billing_id']]);
                    $found=$q->fetchColumn();
                    if($found!==false)$origRun=(int)$found;
                }
                $report[]=[
                    'student_id'=>(int)$s['student_id'],
                    'student_number'=>$s['student_number'],
                    'full_name'=>$s['full_name'],
                    'existing_billing_id'=>$preview['billing_id']??null,
                    'original_run_id'=>$origRun,
                    'fee_reference'=>$skipped['breakdown_name']??null,
                    'duplicate_reason'=>$skipped['skipped_reason']==='ALREADY_CHARGED'
                        ?'One-Time fee already charged in prior assessment.'
                        :'Fee line already assessed in current term billing.',
                ];
            }
        }
        return $report;
    }

    public function preview(int $term,array $selector,int $actor):array
    {
        $m=$this->manifest($term,$selector);$ticket=bin2hex(random_bytes(32));
        $summary=$this->buildSummary($m['entries'],[],$m['duplicate_report']);
        // Session-only tickets: no workflow or financial DB writes.
        foreach($this->session['ready_previews']??[] as $k=>$v)if(($v['expires']??0)<time())unset($this->session['ready_previews'][$k]);
        if(count($this->session['ready_previews']??[])>=8)array_shift($this->session['ready_previews']);
        $this->session['ready_previews'][$ticket]=['actor'=>$actor,'session'=>$this->sessionHash,'expires'=>time()+900,'manifest'=>$m,'digest'=>$this->digest($m)];
        return [
            'ticket'=>$ticket,
            'expires_at'=>time()+900,
            'term'=>$m['term'],
            'selector'=>$selector,
            'students'=>$m['entries'],
            'total'=>count($m['entries']),
            'summary'=>$summary,
            'duplicate_report'=>$m['duplicate_report'],
            'source_metadata'=>$m['source_metadata'],
        ];
    }

    /**
     * Validates preview ticket, holds, and source freshness; persists a frozen SUBMITTED (default) or DRAFT Bulk Billing run.
     * Under OR-05, SUBMITTED runs require independent Accounting Manager approval before posting can execute.
     */
    public function confirm(string $ticket,array $holds,int $actor,string $cid,?string $actorName=null,?int $parentRunId=null,bool $saveAsDraft=false):array
    {
        [$t,$held,$confirmedHash]=$this->validatePreviewTicketAndHolds($ticket,$holds,$actor);
        $existing=$this->repo->request($actor,$ticket);
        if($existing)return $this->confirmedRetry($existing,$confirmedHash,$actor);
        $termId=(int)$t['manifest']['term']['academic_term_id'];
        $m=$this->manifest($termId,$t['manifest']['selector']);
        if(!hash_equals($t['digest'],$this->digest($m)))throw new PublishedBillingException('PREVIEW_CHANGED','Fees, scope, or Registrar source changed. Refresh the preview first.',409);
        if($parentRunId!==null)$this->assertValidParentRun($parentRunId,$termId);
        if($this->pdo->inTransaction())throw new LogicException('Confirmation owns metadata transaction only');
        $summary=$this->buildSummary($m['entries'],$held,$m['duplicate_report']);
        $manifestJson=ReadyBillingManifest::json(['term'=>$m['term'],'selector'=>$m['selector'],'digest'=>$t['digest'],'holds'=>$held,'source_metadata'=>$m['source_metadata']]);
        $duplicateJson=ReadyBillingManifest::json($m['duplicate_report']);
        $summaryJson=ReadyBillingManifest::json($summary);
        $initialStatus=$saveAsDraft?'DRAFT':'SUBMITTED';
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare(
                'INSERT INTO ready_billing_runs(
                    academic_term_id,parent_run_id,operation,revision_no,actor_id,submitted_by,submitted_by_name_snapshot,
                    submitted_at,expires_at,source_retrieved_at,eligibility_cutoff_at,
                    request_key,session_hash,manifest_hash,confirmed_manifest,duplicate_report_json,summary_json,status
                 ) VALUES(
                    ?,?,?,1,?,?,?,
                    CASE WHEN ?=\'SUBMITTED\' THEN CURRENT_TIMESTAMP(6) ELSE NULL END,
                    CASE WHEN ?=\'SUBMITTED\' THEN DATE_ADD(CURRENT_TIMESTAMP(6),INTERVAL '.ReadyBillingRepository::APPROVAL_EXPIRY_DAYS.' DAY) ELSE NULL END,
                    ?,?,
                    ?,?,?,?,?,?,?
                 )'
            );
            $q->execute([
                $termId,$parentRunId,$m['selector']['operation']??'Generate',$actor,
                $saveAsDraft?null:$actor,$actorName,
                $initialStatus,$initialStatus,
                $m['source_metadata']['retrieved_at'],$m['source_metadata']['eligibility_cutoff_at'],
                $ticket,$this->sessionHash,$confirmedHash,$manifestJson,$duplicateJson,$summaryJson,$initialStatus,
            ]);
            $rid=(int)$this->pdo->lastInsertId();$run=$this->repo->run($rid);
            $insert=$this->pdo->prepare('INSERT INTO ready_billing_assignments(run_id,student_id,position_no,confirmed_context,plan_hash,status,hold_reason) VALUES(?,?,?,?,?,?,?)');
            foreach($m['entries'] as $i=>$entry){$sid=$entry['student']['student_id'];$isHeld=isset($held[$sid]);
                $insert->execute([$rid,$sid,$i+1,ReadyBillingManifest::json($entry),$entry['plan_hash'],$isHeld?'Held':'Pending',$held[$sid]??null]);
                $a=['assignment_id'=>(int)$this->pdo->lastInsertId(),'student_id'=>$sid];
                if($isHeld){$this->repo->state($run,$a,$actor,'Held',$held[$sid],null);$this->assertHeldPlan($termId,$entry);$this->repo->event($run,$a,$actor,'STUDENT_HELD',['before'=>$entry['student']['state'],'after'=>'Held'],$held[$sid],$cid);}
                elseif($entry['student']['state']==='Held')$this->repo->event($run,$a,$actor,'REINCLUDE_CONFIRMED',['before'=>'Held','after'=>'Pending'],null,$cid);
            }
            if(!$saveAsDraft){
                $this->repo->recordRevision($rid,1,$confirmedHash,$manifestJson,$duplicateJson,$summaryJson,$actor,$actorName,(string)$run['submitted_at'],(string)$run['expires_at'],'Initial submission',$cid);
                $this->repo->event($run,null,$actor,'RUN_SUBMITTED',['operation'=>$run['operation'],'revision_no'=>1,'students'=>count($m['entries']),'held'=>count($held),'parent_run_id'=>$parentRunId,'total_amount'=>$summary['total_amount']],null,$cid);
            }else{
                $this->repo->event($run,null,$actor,'RUN_DRAFT_CREATED',['operation'=>$run['operation'],'students'=>count($m['entries']),'held'=>count($held),'parent_run_id'=>$parentRunId],null,$cid);
            }
            $this->pdo->commit();$this->session['ready_runs'][$rid]=['actor'=>$actor,'intent'=>bin2hex(random_bytes(32))];
            return $this->repo->status($rid)+['intent'=>$this->session['ready_runs'][$rid]['intent']];
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof PDOException&&(int)($e->errorInfo[1]??0)===1062){$existing=$this->repo->request($actor,$ticket);if($existing)return $this->confirmedRetry($existing,$confirmedHash,$actor);}
            throw $e instanceof PublishedBillingException?$e:new PublishedBillingException('WORKFLOW_UNAVAILABLE','Could not save billing run. Please try again.',503);
        }
    }

    /** Transition a DRAFT run to SUBMITTED with a 7-calendar-day expiration window. */
    public function submitDraft(int $runId,int $actor,?string $actorName,string $cid):array
    {
        if($this->pdo->inTransaction())throw new LogicException('Submit owns metadata transaction only');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if($run['status']!=='DRAFT')throw new PublishedBillingException('RUN_NOT_DRAFT','Only Draft billing runs can be submitted.',409);
            $this->pdo->prepare(
                "UPDATE ready_billing_runs
                 SET status='SUBMITTED',submitted_by=?,submitted_by_name_snapshot=?,submitted_at=CURRENT_TIMESTAMP(6),
                     expires_at=DATE_ADD(CURRENT_TIMESTAMP(6),INTERVAL ".ReadyBillingRepository::APPROVAL_EXPIRY_DAYS." DAY)
                 WHERE run_id=?"
            )->execute([$actor,$actorName,$runId]);
            $updated=$this->repo->run($runId);
            $this->repo->recordRevision($runId,(int)$updated['revision_no'],$updated['manifest_hash'],$updated['confirmed_manifest'],$updated['duplicate_report_json'],$updated['summary_json'],$actor,$actorName,(string)$updated['submitted_at'],(string)$updated['expires_at'],'Submitted from Draft',$cid);
            $this->repo->event($updated,null,$actor,'RUN_SUBMITTED',['before'=>'DRAFT','after'=>'SUBMITTED','revision_no'=>(int)$updated['revision_no']],null,$cid);
            $this->pdo->commit();
            return $this->repo->status($runId,1,true);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * OR-05: Independent Accounting Manager approval of the entire Bulk Billing run in one action.
     * Transitions SUBMITTED/RESUBMITTED -> APPROVED_PENDING_POSTING (approval is distinct from posting).
     */
    public function approve(int $runId,int $managerId,?string $managerName,string $cid):array
    {
        if($this->pdo->inTransaction())throw new LogicException('Approval owns metadata transaction only');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if(in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)&&$this->repo->isTimestampExpired($run['expires_at'])){
                $this->pdo->prepare("UPDATE ready_billing_runs SET status='EXPIRED' WHERE run_id=?")->execute([$runId]);
                $this->repo->event($run,null,$managerId,'RUN_EXPIRED',['before'=>$run['status'],'after'=>'EXPIRED','expires_at'=>$run['expires_at']],'Approval request expired after '.ReadyBillingRepository::APPROVAL_EXPIRY_DAYS.' calendar days.',$cid);
                $this->pdo->commit();
                throw new PublishedBillingException('RUN_EXPIRED','This Bulk Billing submission has expired after 7 calendar days. Officer must verify current data and submit a new revision.',409);
            }
            if((int)$run['actor_id']===$managerId||($run['submitted_by']!==null&&(int)$run['submitted_by']===$managerId)){
                throw new PublishedBillingException('MAKER_CANNOT_APPROVE','Maker-Checker violation: you cannot approve a Bulk Billing run that you prepared or submitted.',403);
            }
            if(in_array($run['status'],['APPROVED_PENDING_POSTING','POSTED','POSTING_FAILED','Running','Completed','CompletedWithExceptions'],true)){
                throw new PublishedBillingException('RUN_ALREADY_APPROVED','This Bulk Billing run has already been approved.',409);
            }
            if(!in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)){
                throw new PublishedBillingException('RUN_NOT_SUBMITTED','Only Submitted or Resubmitted Bulk Billing runs can be approved.',409);
            }
            $returnedCount=(int)$this->pdo->query("SELECT COUNT(*) FROM ready_billing_assignments WHERE run_id={$runId} AND status='Returned'")->fetchColumn();
            if($returnedCount>0){
                throw new PublishedBillingException('RETURNED_ASSESSMENTS_PENDING','Cannot approve run while '.$returnedCount.' returned individual assessment(s) remain unresolved.',409);
            }
            $this->pdo->prepare(
                "UPDATE ready_billing_runs
                 SET status='APPROVED_PENDING_POSTING',approved_by=?,approved_by_name_snapshot=?,approved_at=CURRENT_TIMESTAMP(6)
                 WHERE run_id=?"
            )->execute([$managerId,$managerName,$runId]);
            $this->repo->event($run,null,$managerId,'RUN_APPROVED',['before'=>$run['status'],'after'=>'APPROVED_PENDING_POSTING','revision_no'=>(int)$run['revision_no'],'manifest_hash'=>$run['manifest_hash']],null,$cid);
            $this->pdo->commit();
            return $this->repo->status($runId,1,true);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * Section 12: Approve run (-> APPROVED_PENDING_POSTING) and immediately initiate automatic posting.
     * Approval commits first; posting runs via idempotent bounded chunks and marks POSTED only when all succeed.
     */
    public function approveAndPost(int $runId,int $managerId,?string $managerName,string $cid):array
    {
        $approved=$this->approve($runId,$managerId,$managerName,$cid);
        $chunks=0;
        $result=$approved;
        while(!$result['complete']&&$chunks<200){
            $result=$this->process($runId,$managerId,null,$cid,50);
            $chunks++;
        }
        return $this->repo->status($runId,1,true);
    }

    /** Section 9.3: Accounting Manager returns the entire run for correction with mandatory remarks. */
    public function returnRun(int $runId,int $managerId,string $remarks,string $cid):array
    {
        $clean=trim($remarks);
        if($clean===''||mb_strlen($clean)>1000)throw new PublishedBillingException('RETURN_REMARKS_REQUIRED','Mandatory remarks are required when returning a Bulk Billing run for correction.',422);
        if($this->pdo->inTransaction())throw new LogicException('Return owns metadata transaction only');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if(in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)&&$this->repo->isTimestampExpired($run['expires_at'])){
                $this->pdo->prepare("UPDATE ready_billing_runs SET status='EXPIRED' WHERE run_id=?")->execute([$runId]);
                $this->repo->event($run,null,$managerId,'RUN_EXPIRED',['before'=>$run['status'],'after'=>'EXPIRED'],'Approval request expired after 7 calendar days.',$cid);
                $this->pdo->commit();
                throw new PublishedBillingException('RUN_EXPIRED','This submission has expired and can no longer be returned.',409);
            }
            if((int)$run['actor_id']===$managerId||($run['submitted_by']!==null&&(int)$run['submitted_by']===$managerId)){
                throw new PublishedBillingException('MAKER_CANNOT_APPROVE','Maker-Checker violation: you cannot decide your own submitted Bulk Billing run.',403);
            }
            if(!in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)){
                throw new PublishedBillingException('RUN_NOT_SUBMITTED','Only Submitted or Resubmitted runs can be returned for correction.',409);
            }
            $this->pdo->prepare("UPDATE ready_billing_runs SET status='RETURNED_FOR_CORRECTION',returned_by=?,returned_at=CURRENT_TIMESTAMP(6),return_remarks=? WHERE run_id=?")
                ->execute([$managerId,$clean,$runId]);
            $this->repo->event($run,null,$managerId,'RUN_RETURNED',['before'=>$run['status'],'after'=>'RETURNED_FOR_CORRECTION'],$clean,$cid);
            $this->pdo->commit();
            return $this->repo->status($runId,1,true);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * Section 10: Return an individual assessment for correction.
     * Holds the entire Bulk Billing run (RETURNED_FOR_CORRECTION) until the returned assessment is resolved and re-approved.
     */
    public function returnAssessment(int $runId,int $assignmentId,int $managerId,string $remarks,string $cid):array
    {
        $clean=trim($remarks);
        if($clean===''||mb_strlen($clean)>500)throw new PublishedBillingException('RETURN_REMARKS_REQUIRED','Mandatory remarks are required when returning an individual assessment.',422);
        if($this->pdo->inTransaction())throw new LogicException('Return assessment owns metadata transaction only');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if(in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)&&$this->repo->isTimestampExpired($run['expires_at'])){
                $this->pdo->prepare("UPDATE ready_billing_runs SET status='EXPIRED' WHERE run_id=?")->execute([$runId]);
                $this->repo->event($run,null,$managerId,'RUN_EXPIRED',['before'=>$run['status'],'after'=>'EXPIRED'],'Approval request expired after 7 calendar days.',$cid);
                $this->pdo->commit();
                throw new PublishedBillingException('RUN_EXPIRED','This submission has expired.',409);
            }
            if((int)$run['actor_id']===$managerId||($run['submitted_by']!==null&&(int)$run['submitted_by']===$managerId)){
                throw new PublishedBillingException('MAKER_CANNOT_APPROVE','Maker-Checker violation: you cannot return assessments on your own run.',403);
            }
            if(!in_array($run['status'],['SUBMITTED','RESUBMITTED','RETURNED_FOR_CORRECTION'],true)){
                throw new PublishedBillingException('RUN_NOT_SUBMITTED','Assessments can only be returned while the run is awaiting review.',409);
            }
            $a=$this->repo->lockAssignment($assignmentId);
            if((int)$a['run_id']!==$runId||$a['status']!=='Pending'){
                throw new PublishedBillingException('ASSIGNMENT_NOT_RETURNABLE','Only Pending assessments in this run can be returned.',409);
            }
            $this->pdo->prepare("UPDATE ready_billing_assignments SET status='Returned',return_remarks=?,returned_by=?,returned_at=CURRENT_TIMESTAMP(6) WHERE assignment_id=?")
                ->execute([$clean,$managerId,$assignmentId]);
            $this->pdo->prepare("UPDATE ready_billing_runs SET status='RETURNED_FOR_CORRECTION',returned_by=?,returned_at=CURRENT_TIMESTAMP(6),return_remarks=? WHERE run_id=?")
                ->execute([$managerId,$clean,$runId]);
            $this->repo->event($run,$a,$managerId,'ASSESSMENT_RETURNED',['before'=>$a['status'],'after'=>'Returned','run_after'=>'RETURNED_FOR_CORRECTION'],$clean,$cid);
            $this->pdo->commit();
            return $this->repo->status($runId,1,true);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * Section 9.3, 10, 11: Officer corrects a RETURNED_FOR_CORRECTION, EXPIRED, or DRAFT run using a fresh preview
     * and resubmits a new frozen revision (incrementing revision_no and resetting the 7-day approval window).
     */
    public function resubmit(int $runId,string $ticket,array $holds,int $actor,?string $actorName,string $remarks,string $cid):array
    {
        [$t,$held,$confirmedHash]=$this->validatePreviewTicketAndHolds($ticket,$holds,$actor);
        $termId=(int)$t['manifest']['term']['academic_term_id'];
        $m=$this->manifest($termId,$t['manifest']['selector']);
        if(!hash_equals($t['digest'],$this->digest($m)))throw new PublishedBillingException('PREVIEW_CHANGED','Fees, scope, or Registrar source changed. Refresh the preview before resubmitting.',409);
        $summary=$this->buildSummary($m['entries'],$held,$m['duplicate_report']);
        $manifestJson=ReadyBillingManifest::json(['term'=>$m['term'],'selector'=>$m['selector'],'digest'=>$t['digest'],'holds'=>$held,'source_metadata'=>$m['source_metadata']]);
        $duplicateJson=ReadyBillingManifest::json($m['duplicate_report']);
        $summaryJson=ReadyBillingManifest::json($summary);
        $cleanRemarks=trim($remarks);
        if(mb_strlen($cleanRemarks)>500)throw new PublishedBillingException('VALIDATION_FAILED','Resubmission remarks must be 500 characters or fewer.',422);
        if($this->pdo->inTransaction())throw new LogicException('Resubmit owns metadata transaction only');
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if(!in_array($run['status'],['RETURNED_FOR_CORRECTION','EXPIRED','DRAFT'],true)){
                throw new PublishedBillingException('RUN_NOT_RESUBMITTABLE','Only Draft, Returned, or Expired runs can be resubmitted.',409);
            }
            if((int)$run['academic_term_id']!==$termId){
                throw new PublishedBillingException('TERM_MISMATCH','Resubmission preview must belong to the same academic term.',409);
            }
            $postedCount=(int)$this->pdo->query("SELECT COUNT(*) FROM ready_billing_assignments WHERE run_id={$runId} AND status IN ('Billed','Processing')")->fetchColumn();
            if($postedCount>0)throw new PublishedBillingException('RUN_ALREADY_POSTING','Cannot resubmit a run that already has posted or processing assignments.',409);

            $existingRows=$this->pdo->prepare('SELECT assignment_id,student_id,position_no,status FROM ready_billing_assignments WHERE run_id=? FOR UPDATE');
            $existingRows->execute([$runId]);
            $byStudent=[];$maxPos=0;
            foreach($existingRows->fetchAll(PDO::FETCH_ASSOC) as $er){
                $byStudent[(int)$er['student_id']]=$er;
                $maxPos=max($maxPos,(int)$er['position_no']);
            }
            $seenStudents=[];
            $updateStmt=$this->pdo->prepare('UPDATE ready_billing_assignments SET confirmed_context=?,plan_hash=?,status=?,hold_reason=?,return_remarks=NULL,returned_by=NULL,returned_at=NULL,safe_error_code=NULL,result_json=NULL WHERE assignment_id=?');
            $insertStmt=$this->pdo->prepare('INSERT INTO ready_billing_assignments(run_id,student_id,position_no,confirmed_context,plan_hash,status,hold_reason) VALUES(?,?,?,?,?,?,?)');
            foreach($m['entries'] as $entry){
                $sid=(int)$entry['student']['student_id'];$seenStudents[$sid]=true;$isHeld=isset($held[$sid]);
                $newStatus=$isHeld?'Held':'Pending';
                if(isset($byStudent[$sid])){
                    $aid=(int)$byStudent[$sid]['assignment_id'];
                    $updateStmt->execute([ReadyBillingManifest::json($entry),$entry['plan_hash'],$newStatus,$held[$sid]??null,$aid]);
                }else{
                    $maxPos++;
                    $insertStmt->execute([$runId,$sid,$maxPos,ReadyBillingManifest::json($entry),$entry['plan_hash'],$newStatus,$held[$sid]??null]);
                    $aid=(int)$this->pdo->lastInsertId();
                }
                $a=['assignment_id'=>$aid,'student_id'=>$sid];
                if($isHeld){$this->repo->state($run,$a,$actor,'Held',$held[$sid],null);$this->assertHeldPlan($termId,$entry);$this->repo->event($run,$a,$actor,'STUDENT_HELD',['before'=>$entry['student']['state'],'after'=>'Held'],$held[$sid],$cid);}
                elseif($entry['student']['state']==='Held')$this->repo->event($run,$a,$actor,'REINCLUDE_CONFIRMED',['before'=>'Held','after'=>'Pending'],null,$cid);
            }
            // Any previously-included student removed from this revision is preserved as Held (FK-safe, never hard-deleted).
            $removeReason='Excluded in revision '.((int)$run['revision_no']+1).($cleanRemarks!==''?': '.$cleanRemarks:'');
            foreach($byStudent as $sid=>$er){
                if(isset($seenStudents[$sid]))continue;
                if($er['status']!=='Held'){
                    $this->pdo->prepare("UPDATE ready_billing_assignments SET status='Held',hold_reason=?,return_remarks=NULL,returned_by=NULL,returned_at=NULL WHERE assignment_id=?")
                        ->execute([mb_substr($removeReason,0,500),(int)$er['assignment_id']]);
                }
            }
            $nextRevision=(int)$run['revision_no']+1;
            $nextStatus=$run['status']==='DRAFT'?'SUBMITTED':'RESUBMITTED';
            $this->pdo->prepare(
                "UPDATE ready_billing_runs
                 SET revision_no=?,status=?,actor_id=?,submitted_by=?,submitted_by_name_snapshot=?,
                     submitted_at=CURRENT_TIMESTAMP(6),expires_at=DATE_ADD(CURRENT_TIMESTAMP(6),INTERVAL ".ReadyBillingRepository::APPROVAL_EXPIRY_DAYS." DAY),
                     source_retrieved_at=?,eligibility_cutoff_at=?,manifest_hash=?,confirmed_manifest=?,
                     duplicate_report_json=?,summary_json=?,return_remarks=NULL
                 WHERE run_id=?"
            )->execute([
                $nextRevision,$nextStatus,$actor,$actor,$actorName,
                $m['source_metadata']['retrieved_at'],$m['source_metadata']['eligibility_cutoff_at'],
                $confirmedHash,$manifestJson,$duplicateJson,$summaryJson,$runId,
            ]);
            $updated=$this->repo->run($runId);
            $this->repo->recordRevision($runId,$nextRevision,$confirmedHash,$manifestJson,$duplicateJson,$summaryJson,$actor,$actorName,(string)$updated['submitted_at'],(string)$updated['expires_at'],$cleanRemarks!==''?$cleanRemarks:'Resubmitted after correction',$cid);
            $this->repo->event($updated,null,$actor,'RUN_RESUBMITTED',['before'=>$run['status'],'after'=>$nextStatus,'revision_no'=>$nextRevision,'students'=>count($m['entries']),'held'=>count($held)],$cleanRemarks!==''?$cleanRemarks:null,$cid);
            $this->pdo->commit();
            $this->session['ready_runs'][$runId]=['actor'=>$actor,'intent'=>bin2hex(random_bytes(32))];
            return $this->repo->status($runId,1,true)+['intent'=>$this->session['ready_runs'][$runId]['intent']];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Section 13: Cancel a Draft or Submitted/Returned/Resubmitted run before Manager approval and posting. */
    public function cancelRun(int $runId,int $actor,string $reason,string $cid):array
    {
        $clean=trim($reason);
        if($clean===''||mb_strlen($clean)>500)throw new PublishedBillingException('CANCEL_REASON_REQUIRED','A mandatory cancellation reason is required.',422);
        if($this->pdo->inTransaction())throw new LogicException('Cancel owns metadata transaction only');
        $this->pdo->beginTransaction();
        try{
            $run=$this->repo->lockRun($runId);
            if(!in_array($run['status'],['DRAFT','SUBMITTED','RETURNED_FOR_CORRECTION','RESUBMITTED'],true)){
                throw new PublishedBillingException('RUN_CANNOT_CANCEL','Approved, posted, expired, or already cancelled runs cannot be cancelled. Use OR-03 for posted financial corrections.',409);
            }
            $this->pdo->prepare("UPDATE ready_billing_runs SET status='CANCELLED',cancelled_by=?,cancelled_at=CURRENT_TIMESTAMP(6),cancellation_reason=? WHERE run_id=?")
                ->execute([$actor,$clean,$runId]);
            $this->repo->event($run,null,$actor,'RUN_CANCELLED',['before'=>$run['status'],'after'=>'CANCELLED'],$clean,$cid);
            $this->pdo->commit();
            return $this->repo->status($runId,1,true);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function listRuns(array $filters,int $actor,string $cid):array
    {
        $this->repo->expireOverdueRuns($actor,$cid);
        $result=$this->repo->listRuns($filters);
        $termFilter=isset($filters['term_id'])&&(int)$filters['term_id']>0?(int)$filters['term_id']:null;
        $result['kpi_summary']=$this->repo->runKpiSummary($termFilter);
        return $result;
    }

    public function runDetail(int $runId,int $actor,string $cid,int $page=1):array
    {
        $this->repo->expireOverdueRuns($actor,$cid);
        return $this->repo->status($runId,$page,true);
    }

    private function validatePreviewTicketAndHolds(string $ticket,array $holds,int $actor):array
    {
        $t=$this->session['ready_previews'][$ticket]??null;
        if(!preg_match('/^[a-f0-9]{64}$/D',$ticket)||!is_array($t)||$t['actor']!==$actor||!hash_equals($t['session'],$this->sessionHash)||$t['expires']<time())throw new PublishedBillingException('PREVIEW_EXPIRED','Preview ticket is invalid or expired. Generate a new preview.',409);
        if(!array_is_list($holds))throw new PublishedBillingException('HOLD_INVALID','Invalid hold selection.');
        $held=[];$ids=array_column(array_column($t['manifest']['entries'],'student'),'student_id');
        foreach($holds as $hold){
            if(!is_array($hold)||array_diff(array_keys($hold),['student_id','reason'])!==[]||!is_int($hold['student_id']??null)||!in_array($hold['student_id'],$ids,true)||isset($held[$hold['student_id']]))throw new PublishedBillingException('HOLD_INVALID','Invalid hold selection.');
            $reason=$hold['reason']??null;
            if(!is_string($reason)||trim($reason)===''||mb_strlen($reason)>500)throw new PublishedBillingException('HOLD_REASON_REQUIRED','A reason is required for every held/excluded student.');
            $held[$hold['student_id']]=trim($reason);
        }
        ksort($held,SORT_NUMERIC);$confirmedHash=ReadyBillingManifest::hash(['digest'=>$t['digest'],'holds'=>$held]);
        return [$t,$held,$confirmedHash];
    }

    private function assertValidParentRun(int $parentRunId,int $termId):void
    {
        $parent=$this->repo->run($parentRunId);
        if((int)$parent['academic_term_id']!==$termId||$parent['status']==='CANCELLED'){
            throw new PublishedBillingException('PARENT_RUN_INVALID','Supplemental parent run must belong to the same academic term and cannot be cancelled.',422);
        }
    }

    private function confirmedRetry(array $run,string $hash,int $actor):array
    {
        if(!hash_equals($run['manifest_hash'],$hash)||!hash_equals($run['session_hash'],$this->sessionHash))throw new PublishedBillingException('RUN_INTENT_INVALID','Confirmed request does not match original snapshot.',409);
        $rid=(int)$run['run_id'];
        $this->session['ready_runs'][$rid]??=['actor'=>$actor,'intent'=>bin2hex(random_bytes(32))];
        return $this->repo->status($rid)+['intent'=>$this->session['ready_runs'][$rid]['intent']];
    }

    private function verifyIntentIfProvided(array $run,int $actor,?string $intent):void
    {
        if($intent===null||$intent==='')return;
        $rid=(int)$run['run_id'];$s=$this->session['ready_runs'][$rid]??null;
        if((int)$run['actor_id']!==$actor||!hash_equals($run['session_hash'],$this->sessionHash)||!is_array($s)||$s['actor']!==$actor||!hash_equals($s['intent'],$intent)){
            throw new PublishedBillingException('RUN_INTENT_INVALID','Refresh the confirmed billing request.',403);
        }
    }

    public function process(int $rid,int $actor,?string $intent,string $cid,int $limit=50):array
    {
        if($limit<1||$limit>50)throw new PublishedBillingException('CHUNK_SIZE_INVALID','Maximum 50 students per chunk.');
        $run=$this->repo->run($rid);
        $this->verifyIntentIfProvided($run,$actor,$intent);
        if(in_array($run['status'],['SUBMITTED','RESUBMITTED'],true)&&$this->repo->isTimestampExpired($run['expires_at'])){
            $this->repo->expireOverdueRuns($actor,$cid);
            throw new PublishedBillingException('RUN_EXPIRED','This Bulk Billing run has expired and cannot be posted.',409);
        }
        // OR-05 Mandatory Gate: Posting requires prior Accounting Manager approval (APPROVED_PENDING_POSTING).
        if($run['approved_by']===null||!in_array($run['status'],['APPROVED_PENDING_POSTING','POSTING_FAILED','POSTED','Running','Completed','CompletedWithExceptions'],true)){
            throw new PublishedBillingException('RUN_APPROVAL_REQUIRED','Accounting Manager approval is required before posting this Bulk Billing run.',409);
        }
        $returnedCount=(int)$this->pdo->query("SELECT COUNT(*) FROM ready_billing_assignments WHERE run_id={$rid} AND status='Returned'")->fetchColumn();
        if($returnedCount>0){
            throw new PublishedBillingException('RETURNED_ASSESSMENTS_PENDING','Cannot post while returned individual assessments remain unresolved.',409);
        }
        if($this->pdo->inTransaction())throw new PublishedBillingException('BILLING_TRANSACTION_ACTIVE','Billing requires its own per-student transaction.',409);
        $q=$this->pdo->prepare("SELECT assignment_id,confirmed_context FROM ready_billing_assignments WHERE run_id=? AND (status='Pending' OR (status='Processing' AND claim_expires_at<CURRENT_TIMESTAMP(6))) ORDER BY position_no LIMIT ?");
        $q->bindValue(1,$rid,PDO::PARAM_INT);$q->bindValue(2,$limit,PDO::PARAM_INT);$q->execute();$assignments=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($assignments as $a){$entry=json_decode($a['confirmed_context'],true,512,JSON_THROW_ON_ERROR);
            try{
                if($entry['error']!==null)throw new PublishedBillingException($entry['error'],ReadyBillingRepository::message($entry['error']));
                $p=new ReadyBillingParticipant($this->repo,$this->read,$run,$entry,(int)$a['assignment_id'],$actor,$cid);
                $this->writer->generateReadyRun((int)$run['academic_term_id'],ReadyBillingManifest::context($entry['student']),$actor,$cid,$p);
            }catch(PublishedBillingException $e){
                if(in_array($e->errorCode,['ASSIGNMENT_FINISHED','ASSIGNMENT_BUSY'],true))continue;
                $this->repo->failure($run,(int)$a['assignment_id'],$actor,$e->errorCode,$cid);
            }
        }
        return $this->repo->reconcile($rid);
    }

    public function hold(int $rid,int $aid,string $reason,int $actor,?string $intent,string $cid):array
    {
        if(trim($reason)===''||mb_strlen($reason)>500)throw new PublishedBillingException('HOLD_REASON_REQUIRED','A reason is required to hold a student.');
        $run=$this->repo->run($rid);
        $this->verifyIntentIfProvided($run,$actor,$intent);
        if(!in_array($run['status'],['DRAFT','RETURNED_FOR_CORRECTION'],true)){
            throw new PublishedBillingException('SNAPSHOT_FROZEN','Submitted or approved runs are read-only. Return the run for correction before modifying holds.',409);
        }
        if($this->pdo->inTransaction())throw new PublishedBillingException('BILLING_TRANSACTION_ACTIVE','Hold requires its own transaction.',409);
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$this->pdo->beginTransaction();
        try{$a=$this->repo->lockAssignment($aid);
            if((int)$a['run_id']!==$rid||$a['status']!=='Pending')throw new PublishedBillingException('HOLD_NOT_PENDING','Only Pending students can be held.',409);
            $this->pdo->prepare("UPDATE ready_billing_assignments SET status='Held',hold_reason=? WHERE assignment_id=?")->execute([trim($reason),$aid]);
            $this->repo->state($run,$a,$actor,'Held',trim($reason),null);
            $this->assertHeldPlan((int)$run['academic_term_id'],json_decode($a['confirmed_context'],true,512,JSON_THROW_ON_ERROR));
            $this->repo->event($run,$a,$actor,'STUDENT_HELD',['before'=>'Pending','after'=>'Held'],trim($reason),$cid);$this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        return $this->repo->status($rid);
    }

    private function assertHeldPlan(int $term,array $entry):void
    {
        $fresh=$this->plan($term,$entry['student']);
        if(!hash_equals($entry['plan_hash'],$fresh['plan_hash']))throw new PublishedBillingException('PREVIEW_CHANGED','Billing context changed. Refresh the preview first.',409);
    }

    public function status(int $rid,int $page=1):array{return $this->repo->status($rid,$page);}

    public function attention(int $term,int $page=1):array
    {
        $rows=array_values(array_filter($this->read->students($term),static fn(array $r):bool=>$r['state']==='NeedsAttention'||$r['context_error']!==null));
        return ['students'=>array_slice($rows,(max(1,$page)-1)*50,50),'total'=>count($rows),'page'=>max(1,$page)];
    }

    public function previewOperation(string $ticket):?string{return $this->session['ready_previews'][$ticket]['manifest']['selector']['operation']??null;}

    public function activeRequests(int $actor):array
    {
        $out=[];foreach(array_reverse($this->session['ready_runs']??[],true) as $rid=>$s){
            if($s['actor']!==$actor)continue;
            try{$run=$this->repo->run((int)$rid);}catch(PublishedBillingException){continue;}
            if(!hash_equals($run['session_hash'],$this->sessionHash))continue;
            if(!in_array($run['status'],['APPROVED_PENDING_POSTING','POSTING_FAILED'],true))continue;
            $status=$this->repo->status((int)$rid);
            if(!$status['complete'])$out[]=['run_id'=>(int)$rid,'status'=>$run['status'],'intent'=>$s['intent'],'counts'=>$status['counts']];
            if(count($out)===5)break;
        }return $out;
    }
}
