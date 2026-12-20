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
        if(!in_array($tab,ReadyBillingReadModel::TABS,true)||!in_array($operation,['Generate','AddMissing','Reprocess'],true))throw new PublishedBillingException('SCOPE_INVALID','Invalid tab o action.');
        if($since!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/D',$since)||strtotime($since)===false))throw new PublishedBillingException('SCOPE_INVALID','Invalid date filter.');
        if(mb_strlen($search)>120)throw new PublishedBillingException('SCOPE_INVALID','Invalid search.');
        $term=$this->read->term($termId);$rows=$this->read->students($termId);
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
        return ['term'=>$term,'counts'=>$counts,'types'=>$types,'tab'=>$tab,'operation'=>$operation,'groups'=>array_slice($groupRows,(max(1,$page)-1)*20,20),'group_count'=>count($groupRows),'page'=>max(1,$page),'needs_attention'=>array_slice($attention,0,50),'attention_total'=>count($attention)];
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
        $termRow=$this->read->term($term);$rows=$this->read->scope($term,$selector);$entries=[];
        foreach($rows as $row)$entries[]=$this->plan($term,$row);
        return ['term'=>array_intersect_key($termRow,array_flip(['academic_term_id','ay_code','semester_type','status'])),'selector'=>$selector,'entries'=>$entries];
    }
    private function digest(array $m):string
    {
        $entries=[];foreach($m['entries'] as $e)$entries[]=['id'=>$e['student']['student_id'],'type'=>$e['student']['type'],'group'=>$e['student']['group_key'],'state'=>$e['student']['state'],'state_assignment'=>$e['student']['state_assignment_id'],'reason'=>$e['student']['reason'],'plan_hash'=>$e['plan_hash']];
        return ReadyBillingManifest::hash(['term'=>$m['term'],'selector'=>$m['selector'],'entries'=>$entries]);
    }
    public function preview(int $term,array $selector,int $actor):array
    {
        $m=$this->manifest($term,$selector);$ticket=bin2hex(random_bytes(32));
        // Session-only tickets: no workflow or financial DB writes.
        foreach($this->session['ready_previews']??[] as $k=>$v)if(($v['expires']??0)<time())unset($this->session['ready_previews'][$k]);
        if(count($this->session['ready_previews']??[])>=8)array_shift($this->session['ready_previews']);
        $this->session['ready_previews'][$ticket]=['actor'=>$actor,'session'=>$this->sessionHash,'expires'=>time()+900,'manifest'=>$m,'digest'=>$this->digest($m)];
        return ['ticket'=>$ticket,'expires_at'=>time()+900,'term'=>$m['term'],'selector'=>$selector,'students'=>$m['entries'],'total'=>count($m['entries'])];
    }
    public function confirm(string $ticket,array $holds,int $actor,string $cid):array
    {
        $t=$this->session['ready_previews'][$ticket]??null;
        if(!preg_match('/^[a-f0-9]{64}$/D',$ticket)||!is_array($t)||$t['actor']!==$actor||!hash_equals($t['session'],$this->sessionHash)||$t['expires']<time())throw new PublishedBillingException('PREVIEW_EXPIRED','Expired o hindi valid ang preview. Gumawa ng bagong preview.',409);
        if(!array_is_list($holds))throw new PublishedBillingException('HOLD_INVALID','Invalid hold selection.');
        $held=[];$ids=array_column(array_column($t['manifest']['entries'],'student'),'student_id');
        foreach($holds as $hold){
            if(!is_array($hold)||array_diff(array_keys($hold),['student_id','reason'])!==[]||!is_int($hold['student_id']??null)||!in_array($hold['student_id'],$ids,true)||isset($held[$hold['student_id']]))throw new PublishedBillingException('HOLD_INVALID','Invalid hold selection.');
            $reason=$hold['reason']??null;
            if(!is_string($reason)||trim($reason)===''||mb_strlen($reason)>500)throw new PublishedBillingException('HOLD_REASON_REQUIRED','Maglagay ng reason para sa bawat naka-hold na student.');
            $held[$hold['student_id']]=trim($reason);
        }
        ksort($held,SORT_NUMERIC);$confirmedHash=ReadyBillingManifest::hash(['digest'=>$t['digest'],'holds'=>$held]);
        $existing=$this->repo->request($actor,$ticket);
        if($existing)return $this->confirmedRetry($existing,$confirmedHash,$actor);
        $m=$this->manifest((int)$t['manifest']['term']['academic_term_id'],$t['manifest']['selector']);
        if(!hash_equals($t['digest'],$this->digest($m)))throw new PublishedBillingException('PREVIEW_CHANGED','Nagbago ang fees, scope o source. I-refresh muna ang preview.',409);
        if($this->pdo->inTransaction())throw new LogicException('Confirmation owns metadata transaction only');
        // Metadata-only holds serialize on student state; nonlocking financial reads afterward
        // must see a competing writer that committed while we waited. Writer transactions retain their isolation.
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('INSERT INTO ready_billing_runs(academic_term_id,operation,actor_id,request_key,session_hash,manifest_hash,confirmed_manifest) VALUES(?,?,?,?,?,?,?)');
            $q->execute([$m['term']['academic_term_id'],$m['selector']['operation']??'Generate',$actor,$ticket,$this->sessionHash,$confirmedHash,ReadyBillingManifest::json(['term'=>$m['term'],'selector'=>$m['selector'],'digest'=>$t['digest'],'holds'=>$held])]);
            $rid=(int)$this->pdo->lastInsertId();$run=$this->repo->run($rid);
            $insert=$this->pdo->prepare('INSERT INTO ready_billing_assignments(run_id,student_id,position_no,confirmed_context,plan_hash,status,hold_reason) VALUES(?,?,?,?,?,?,?)');
            foreach($m['entries'] as $i=>$entry){$sid=$entry['student']['student_id'];$isHeld=isset($held[$sid]);
                $insert->execute([$rid,$sid,$i+1,ReadyBillingManifest::json($entry),$entry['plan_hash'],$isHeld?'Held':'Pending',$held[$sid]??null]);
                $a=['assignment_id'=>(int)$this->pdo->lastInsertId(),'student_id'=>$sid];
                if($isHeld){$this->repo->state($run,$a,$actor,'Held',$held[$sid],null);$this->assertHeldPlan((int)$run['academic_term_id'],$entry);$this->repo->event($run,$a,$actor,'STUDENT_HELD',['before'=>$entry['student']['state'],'after'=>'Held'],$held[$sid],$cid);}
                elseif($entry['student']['state']==='Held')$this->repo->event($run,$a,$actor,'REINCLUDE_CONFIRMED',['before'=>'Held','after'=>'Pending'],null,$cid);
            }
            $this->repo->event($run,null,$actor,'RUN_CONFIRMED',['operation'=>$run['operation'],'students'=>count($m['entries']),'held'=>count($held)],null,$cid);
            $this->pdo->commit();$this->session['ready_runs'][$rid]=['actor'=>$actor,'intent'=>bin2hex(random_bytes(32))];
            return $this->repo->reconcile($rid)+['intent'=>$this->session['ready_runs'][$rid]['intent']];
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof PDOException&&(int)($e->errorInfo[1]??0)===1062){$existing=$this->repo->request($actor,$ticket);if($existing)return $this->confirmedRetry($existing,$confirmedHash,$actor);}
            throw $e instanceof PublishedBillingException?$e:new PublishedBillingException('WORKFLOW_UNAVAILABLE','Hindi na-save ang billing run. Subukan muli.',503);
        }
    }
    private function confirmedRetry(array $run,string $hash,int $actor):array
    {
        if(!hash_equals($run['manifest_hash'],$hash)||!hash_equals($run['session_hash'],$this->sessionHash))throw new PublishedBillingException('RUN_INTENT_INVALID','Hindi tugma ang confirmed request.',409);
        $rid=(int)$run['run_id'];
        // The same actor/session/ticket may recover a lost confirmation response.
        $this->session['ready_runs'][$rid]??=['actor'=>$actor,'intent'=>bin2hex(random_bytes(32))];
        return $this->repo->reconcile($rid)+['intent'=>$this->session['ready_runs'][$rid]['intent']];
    }
    private function intent(int $rid,int $actor,string $intent):array
    {
        $run=$this->repo->run($rid);$s=$this->session['ready_runs'][$rid]??null;
        if((int)$run['actor_id']!==$actor||!hash_equals($run['session_hash'],$this->sessionHash)||!is_array($s)||$s['actor']!==$actor||!hash_equals($s['intent'],$intent))throw new PublishedBillingException('RUN_INTENT_INVALID','I-refresh ang confirmed billing request.',403);
        return $run;
    }
    public function process(int $rid,int $actor,string $intent,string $cid,int $limit=50):array
    {
        if($limit<1||$limit>50)throw new PublishedBillingException('CHUNK_SIZE_INVALID','Hanggang 50 students lang bawat chunk.');
        $run=$this->intent($rid,$actor,$intent);
        if($this->pdo->inTransaction())throw new PublishedBillingException('BILLING_TRANSACTION_ACTIVE','Kailangan ng sariling student transaction ang billing.',409);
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
    public function hold(int $rid,int $aid,string $reason,int $actor,string $intent,string $cid):array
    {
        if(trim($reason)===''||mb_strlen($reason)>500)throw new PublishedBillingException('HOLD_REASON_REQUIRED','Maglagay ng reason para sa hold.');
        $run=$this->intent($rid,$actor,$intent);
        if($this->pdo->inTransaction())throw new PublishedBillingException('BILLING_TRANSACTION_ACTIVE','Kailangan ng sariling transaction ang hold.',409);
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$this->pdo->beginTransaction();
        try{$a=$this->repo->lockAssignment($aid);
            if((int)$a['run_id']!==$rid||$a['status']!=='Pending')throw new PublishedBillingException('HOLD_NOT_PENDING','Pending student lang ang puwedeng i-hold.',409);
            $this->pdo->prepare("UPDATE ready_billing_assignments SET status='Held',hold_reason=? WHERE assignment_id=?")->execute([trim($reason),$aid]);
            $this->repo->state($run,$a,$actor,'Held',trim($reason),null);
            $this->assertHeldPlan((int)$run['academic_term_id'],json_decode($a['confirmed_context'],true,512,JSON_THROW_ON_ERROR));
            $this->repo->event($run,$a,$actor,'STUDENT_HELD',['before'=>'Pending','after'=>'Held'],trim($reason),$cid);$this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        return $this->repo->reconcile($rid);
    }
    private function assertHeldPlan(int $term,array $entry):void
    {
        $fresh=$this->plan($term,$entry['student']);
        if(!hash_equals($entry['plan_hash'],$fresh['plan_hash']))throw new PublishedBillingException('PREVIEW_CHANGED','May nagbago na sa billing. I-refresh muna ang preview.',409);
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
            $run=$this->repo->run((int)$rid);if(!hash_equals($run['session_hash'],$this->sessionHash))continue;
            $status=$this->repo->status((int)$rid);
            if(!$status['complete'])$out[]=['run_id'=>(int)$rid,'intent'=>$s['intent'],'counts'=>$status['counts']];
            if(count($out)===5)break;
        }return $out;
    }
}
