<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingRepository.php';
require_once __DIR__.'/ReadyBillingReadModel.php';

/** Trusted internal participant; only the canonical writer invokes this inside its transaction. */
final class ReadyBillingParticipant implements PublishedBillingWorkflowParticipant
{
    private ?array $assignment=null;
    public function __construct(private readonly ReadyBillingRepository $repo,private readonly ReadyBillingReadModel $read,
        private readonly array $run,private readonly array $expected,private readonly int $assignmentId,private readonly int $actor,private readonly string $cid){}

    public function assertConnection(PDO $pdo):void
    {
        if($this->repo->pdo!==$pdo)throw new PublishedBillingException('WORKFLOW_CONNECTION_INVALID','Kailangan ng iisang billing transaction ang workflow.',409);
    }

    public function validateAndClaim(array $preview,?array $billing,array $items):void
    {
        // Canonical writer already owns billing/items locks. Source and plan are revalidated before writes.
        $fresh=null;
        foreach($this->read->students((int)$this->run['academic_term_id'],$this->expected['student']['student_id']) as $row){$fresh=$row;break;}
        if($fresh===null || $fresh['type']!==$this->expected['student']['type'] || $fresh['group_key']!==$this->expected['student']['group_key'])throw new PublishedBillingException('SCOPE_CHANGED',ReadyBillingRepository::message('SCOPE_CHANGED'),409);
        if(!hash_equals($this->expected['plan_hash'],ReadyBillingManifest::plan($fresh,$preview,$billing,$items)))throw new PublishedBillingException('PREVIEW_CHANGED',ReadyBillingRepository::message('PREVIEW_CHANGED'),409);
        $a=$this->repo->lockAssignment($this->assignmentId);
        if((int)$a['run_id']!==(int)$this->run['run_id'] || !hash_equals($a['plan_hash'],$this->expected['plan_hash']))throw new PublishedBillingException('RUN_INTENT_INVALID','I-refresh ang billing run.',409);
        if(!in_array($a['status'],['Pending','Processing'],true))throw new PublishedBillingException('ASSIGNMENT_FINISHED','Na-process na ang student.',409);
        if($a['status']==='Processing' && strtotime($a['claim_expires_at'].' +08:00')>time())throw new PublishedBillingException('ASSIGNMENT_BUSY','May nagpo-process na sa student.',409);
        $q=$this->repo->pdo->prepare('SELECT state,assignment_id FROM ready_billing_student_states WHERE academic_term_id=? AND student_id=? FOR UPDATE');
        $q->execute([$this->run['academic_term_id'],$a['student_id']]);$state=$q->fetch(PDO::FETCH_ASSOC);
        if($state && $state['state']==='Held' && (($this->expected['student']['state']??null)!=='Held'||(int)$state['assignment_id']!==$this->expected['student']['state_assignment_id']))throw new PublishedBillingException('HELD_REPREVIEW',ReadyBillingRepository::message('HELD_REPREVIEW'),409);
        $this->repo->pdo->prepare("UPDATE ready_billing_assignments SET status='Processing',claim_token=?,claim_expires_at=DATE_ADD(CURRENT_TIMESTAMP(6),INTERVAL 2 MINUTE) WHERE assignment_id=?")
            ->execute([bin2hex(random_bytes(32)),$this->assignmentId]);
        $this->assignment=$a;
    }
    /** @return array{run_id:int,operation:string} */
    public function notificationMeta(): array
    {
        return [
            'run_id' => (int) ($this->run['run_id'] ?? 0),
            'operation' => (string) ($this->run['operation'] ?? ''),
        ];
    }

    public function persistOutcome(array $result):void
    {
        if($this->assignment===null || !$this->repo->pdo->inTransaction())throw new LogicException('Ready participant must claim before outcome');
        $state=$result['outcome']==='ADDED'?'Billed':'NoChange';
        $this->repo->pdo->prepare('UPDATE ready_billing_assignments SET status=?,billing_id=?,result_json=?,safe_error_code=NULL,claim_token=NULL,claim_expires_at=NULL WHERE assignment_id=?')
            ->execute([$state,$result['billing_id'],ReadyBillingManifest::json($result),$this->assignmentId]);
        $this->repo->pdo->prepare('DELETE FROM ready_billing_student_states WHERE academic_term_id=? AND student_id=?')
            ->execute([$this->run['academic_term_id'],$this->assignment['student_id']]);
        $this->repo->event($this->run,$this->assignment,$this->actor,'STUDENT_COMPLETED',
            ['before'=>$this->expected['student']['state'],'after'=>$state,'amount'=>$result['amount'],'added_item_count'=>$result['added_item_count']],null,$this->cid);
    }
}
