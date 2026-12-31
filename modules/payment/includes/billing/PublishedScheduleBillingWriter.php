<?php
declare(strict_types=1);

require_once __DIR__ . '/BillingContracts.php';
require_once __DIR__ . '/../BillingStudentContextProvider.php';
require_once __DIR__ . '/../PublishedFeeScheduleReader.php';
require_once __DIR__ . '/../ledger/PaymentLedgerPosting.php';
require_once __DIR__ . '/../StudentBalanceReadModelService.php';
require_once __DIR__ . '/../outbox/ServiceEventOutbox.php';

/**
 * FS-T13a / FS-T14, SPEC-20. Prices arrive exclusively through the published contract.
 * FT-3: before an append, locked legacy items must reconcile with the stored gross total and discounted balance.
 * Production stays closed by the authoritative production context provider and G0; no database-name gate.
 */
final class PublishedScheduleBillingWriter
{
    public function __construct(private readonly PDO $pdo, private readonly PublishedBillingTermReader $terms) {}

    public function preview(int $termId, array $context): array
    {
        $mapped = $this->openTerm($termId);
        $student = $this->context($mapped['term'], $context);
        $billing = $this->billing($student, $termId, false);
        $items = $billing ? $this->items((int) $billing['billing_id'], false) : [];
        return $this->result($this->plan($mapped['schedule'], $student, $items), $billing, $items, 'PREVIEW');
    }

    public function generate(int $termId, array $context, int $actorId, ?string $correlationId = null): array
    {
        return $this->generateStudent($termId,$context,$actorId,$correlationId,null);
    }

    /** Internal Ready workflow entry point. Never accepts a participant from an HTTP request. */
    public function generateReadyRun(int $termId,array $context,int $actorId,string $correlationId,ReadyBillingParticipant $participant):array
    {
        $participant->assertConnection($this->pdo);
        return $this->generateStudent($termId,$context,$actorId,$correlationId,$participant);
    }

    private function generateStudent(int $termId,array $context,int $actorId,?string $correlationId,?PublishedBillingWorkflowParticipant $participant):array
    {
        if ($actorId < 1) throw new PublishedBillingException('ACTOR_INVALID', 'A valid Accounting actor is required.');
        $correlationId ??= PublishedBillingCorrelationId::generate();
        if(!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$correlationId)) throw new PublishedBillingException('CORRELATION_ID_INVALID','The request reference is invalid.');
        if ($this->pdo->inTransaction()) throw new PublishedBillingException('BILLING_TRANSACTION_ACTIVE', 'Billing needs its own student transaction.', 409);
        // Resolve identifiers before BEGIN; re-read policy after taking the billing lock.
        $mapped = $this->openTerm($termId);
        $student = $this->context($mapped['term'], $context);
        $this->pdo->beginTransaction();
        try {
            // BD-1 lock order: canonical student-term billing first, then its items.
            $billing = $this->billing($student, $termId, true);
            $items = $billing ? $this->items((int) $billing['billing_id'], true) : [];
            $mapped = $this->openTerm($termId);
            $plan = $this->plan($mapped['schedule'], $student, $items);
            $participant?->validateAndClaim($this->result($plan,$billing,$items,'PREVIEW'),$billing,$items);
            if ($plan['lines'] === []) {
                $result=$this->result($plan,$billing,$items,'NO_CHANGE');
                $participant?->persistOutcome($result);
                $this->pdo->commit();
                return $result;
            }
            if($participant!==null)$this->pdo->exec('SAVEPOINT ready_financial_changes');
            $created = $billing === null;
            if (!$created) $this->assertLegacyTotals($billing, $items);
            if ($created) {
                $q = $this->pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,academic_term_id,billing_type,total_amount,discount_amount,remaining_balance,billing_status,generated_by) VALUES(?,?,?,?,'Enrollment','0.00','0.00','0.00','Unpaid',?)");
                $q->execute([$student->studentId,$mapped['term']['ay_code'],$mapped['term']['semester_type'],$termId,$actorId]);
                $billing = ['billing_id'=>(int)$this->pdo->lastInsertId(),'discount_amount'=>'0.00'];
            } elseif ($billing['academic_term_id'] === null) {
                $q = $this->pdo->prepare('UPDATE billing SET academic_term_id=? WHERE billing_id=?');
                $q->execute([$termId,$billing['billing_id']]);
            }
            $added = [];
            $insert = $this->pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context,added_by,fee_group_version_id,fee_breakdown_line_id,billing_student_id,billing_academic_term_id,category_code_snapshot,fee_catalog_group_id_snapshot,group_name_snapshot,behavior_snapshot,allocation_priority_snapshot,line_order_snapshot,excluded_from_enrollment_priority_snapshot) VALUES(?,?,?,?,'0.00',?,'Unpaid',?,?,?,?,?,?,?,?,?,?,?,?,?)");
            foreach ($plan['lines'] as $line) {
                $this->pdo->exec('SAVEPOINT published_billing_line');
                $insert->execute([$billing['billing_id'],$line['fee_id'],$line['breakdown_name'],$line['amount'],$line['amount'],
                    $created?'Enrollment':'Mid-term',$actorId,$line['fee_group_version_id'],$line['fee_breakdown_line_id'],
                    $student->studentId,$termId,$line['category_code'],$line['fee_catalog_group_id'],$line['group_name'],
                    $line['behavior'],$line['allocation_priority'],$line['line_order'],$line['excluded_from_enrollment_priority']?1:0]);
                $itemId = (int) $this->pdo->lastInsertId();
                if ($line['behavior'] === 'One-Time') {
                    try {
                        $charge = $this->pdo->prepare("INSERT INTO one_time_fee_ledger(student_id,fee_id,billing_item_id,entry_type,charge_no,actor_user_id,correlation_id) VALUES(?,?,?,'CHARGE',1,?,?)");
                        $charge->execute([$student->studentId,$line['fee_id'],$itemId,$actorId,$correlationId]);
                    } catch (PDOException $e) {
                        if ((int)($e->errorInfo[1]??0) !== 1062) throw $e;
                        $this->pdo->exec('ROLLBACK TO SAVEPOINT published_billing_line');
                        $this->pdo->exec('RELEASE SAVEPOINT published_billing_line');
                        $plan['skipped'][]=$line+['skipped_reason'=>'ALREADY_CHARGED'];
                        continue;
                    }
                }
                $this->pdo->exec('RELEASE SAVEPOINT published_billing_line');
                $added[]=$line+['billing_item_id'=>$itemId];
            }
            if ($added === []) {
                $plan['lines']=[];
                $result=$this->result($plan,$created?null:$billing,$items,'NO_CHANGE');
                if($participant===null){$this->pdo->rollBack();return $result;}
                // Keep the claim but undo a newly empty header / legacy attachment.
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ready_financial_changes');
                $participant->persistOutcome($result);
                $this->pdo->commit();
                return $result;
            }
            $summary=$this->totals((int)$billing['billing_id'],(string)$billing['discount_amount']);
            $plan['lines']=$added;
            $result=$this->result($plan,$billing,$items,'ADDED')+['billing_summary'=>$summary];
            $participant?->persistOutcome($result);
            $outboxMeta=$this->enqueueNotificationOutboxAtomic($student,$mapped['term'],(int)$billing['billing_id'],$added,$summary,$created,$participant,$correlationId);
            if($outboxMeta!==null){
                $result['notification_event_key']=$outboxMeta['event_key'];
                $result['notification_outbox_event_id']=$outboxMeta['event_id'];
            }
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof PublishedBillingException) throw $e;
            if ($e instanceof PDOException && in_array((int)($e->errorInfo[1]??0),[1062,1020,1205,1213],true)) {
                throw new PublishedBillingException('BILLING_CONFLICT_RETRY','Someone else is saving at the same time. Nothing was saved. Please try again.',409);
            }
            throw new PublishedBillingException('BILLING_UNAVAILABLE','Billing is temporarily unavailable. Nothing was saved.',500);
        }
    }

    /** A cohort/group or term run isolates each student's transaction and error. */
    public function run(int $termId, array $contexts, int $actorId, bool $preview = false, ?string $correlationId = null): array
    {
        $this->openTerm($termId);
        if ($contexts === [] || count($contexts)>500) throw new PublishedBillingException('BILLING_SCOPE_INVALID','Choose between one and 500 students.');
        $seen=[];
        foreach($contexts as $context){
            if(!is_array($context) || !isset($context['student_id']) || !ctype_digit((string)$context['student_id']) || (int)$context['student_id']<1 || isset($seen[(int)$context['student_id']])) throw new PublishedBillingException('BILLING_SCOPE_INVALID','Choose distinct valid students.');
            $seen[(int)$context['student_id']]=true;
        }
        $results=[];$counts=['ADDED'=>0,'NO_CHANGE'=>0,'PREVIEW'=>0,'FAILED'=>0];
        foreach($contexts as $context){
            try{$r=$preview?$this->preview($termId,$context):$this->generate($termId,$context,$actorId,$correlationId);$counts[$r['outcome']]++;$results[]=['student_id'=>(int)$context['student_id']]+$r;}
            catch(PublishedBillingException $e){$counts['FAILED']++;$results[]=['student_id'=>(int)$context['student_id'],'outcome'=>'FAILED','error'=>$e->errorCode,'message'=>$e->getMessage(),'http_status'=>$e->httpStatus];}
            catch(Throwable $e){$counts['FAILED']++;$results[]=['student_id'=>(int)$context['student_id'],'outcome'=>'FAILED','error'=>'BILLING_UNAVAILABLE','message'=>'Billing is temporarily unavailable. Nothing was saved.','http_status'=>500];}
        }
        return ['counts'=>$counts,'results'=>$results];
    }

    private function openTerm(int $termId): array
    {
        $mapped=$this->terms->resolve($termId);
        if($mapped===null) throw new PublishedBillingException('TERM_NOT_FOUND','The academic term was not found.');
        if($mapped['term']['status']!=='OPEN') throw new PublishedBillingException('TERM_NOT_OPEN','Billing is available only for an Open term.');
        if($mapped['term']['semester_type']==='Summer') throw new PublishedBillingException('SUMMER_NOT_BILLED','Summer billing is not available.');
        if(!$mapped['has_published_schedule']) throw new PublishedBillingException('NO_PUBLISHED_SCHEDULE','This term has no published fee schedule.');
        return $mapped;
    }

    private function context(array $term,array $input): BillingStudentContext
    {
        if(!isset($input['student_id']) || (!is_int($input['student_id']) && !is_string($input['student_id'])) || !ctype_digit((string)$input['student_id']) || (int)$input['student_id']<1) throw new PublishedBillingException('INVALID_CONTEXT','The student billing context is incomplete.');
        try{$student=BillingStudentContextProviderFactory::current()->resolve($input);}
        catch(AcademicContextUnavailableException $e){throw new PublishedBillingException('ACADEMIC_CONTEXT_UNAVAILABLE','Billing requires an authoritative academic context.');}
        catch(InvalidArgumentException $e){throw new PublishedBillingException('INVALID_CONTEXT','The student billing context is incomplete.');}
        if($student->academicYear!==$term['ay_code'] || $student->semester!==$term['semester_type'] || !$student->hasCanonicalProgramCode() || $student->yearLevel===null || !$student->financiallyEligible) throw new PublishedBillingException('INVALID_CONTEXT','The student academic context is not eligible for this term.');
        return $student;
    }

    private function billing(BillingStudentContext $student,int $termId,bool $lock): ?array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $q=$this->pdo->prepare('SELECT billing_id,academic_term_id,discount_amount,total_amount,remaining_balance FROM billing WHERE student_id=? AND assessment_term_key=?'.$suffix);
        $q->execute([$student->studentId,$termId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if($row) return $row;
        $aliases=PublishedBillingSemester::aliases($student->semester);
        $marks=implode(',',array_fill(0,count($aliases),'?'));
        $q=$this->pdo->prepare("SELECT billing_id,academic_term_id,discount_amount,total_amount,remaining_balance FROM billing WHERE student_id=? AND academic_year=? AND LOWER(TRIM(semester)) IN ($marks) AND academic_term_id IS NULL AND billing_type IN ('Enrollment','Assessment')".$suffix);
        $q->execute([$student->studentId,$student->academicYear,...$aliases]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1) throw new PublishedBillingException('AMBIGUOUS_LEGACY_BILLING','More than one legacy billing needs Accounting review for this term.');
        return $rows[0]??null;
    }

    private function items(int $billingId,bool $lock): array
    {
        $q=$this->pdo->prepare('SELECT billing_item_id,fee_id,fee_group_version_id,fee_breakdown_line_id,amount,paid_amount FROM billing_items WHERE billing_id=? ORDER BY billing_item_id'.($lock?' FOR UPDATE':''));
        $q->execute([$billingId]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertLegacyTotals(array $billing, array $items): void
    {
        $legacy=false; $gross=0; $paid=0;
        foreach($items as $item){
            $legacy=$legacy || $item['fee_group_version_id']===null;
            $gross+=LedgerMoney::storedToCentavos($item['amount']);
            $paid+=LedgerMoney::storedToCentavos($item['paid_amount']);
        }
        if(!$legacy)return;
        if($this->hasAuthoritativeLedgerRows((int)$billing['billing_id'])){
            if(LedgerMoney::storedToCentavos($billing['total_amount'])!==$gross){
                throw new PublishedBillingException('REVIEW_REQUIRED_LEGACY_TOTALS','This billing needs Accounting review before new fees can be added.',422);
            }
            return;
        }
        $remaining=max(0,$gross-LedgerMoney::storedToCentavos($billing['discount_amount'])-$paid);
        if(LedgerMoney::storedToCentavos($billing['total_amount'])!==$gross || LedgerMoney::storedToCentavos($billing['remaining_balance'])!==$remaining){
            throw new PublishedBillingException('REVIEW_REQUIRED_LEGACY_TOTALS','This billing needs Accounting review before new fees can be added.',422);
        }
    }

    private function plan(array $schedule,BillingStudentContext $student,array $items): array
    {
        $existing=[];foreach($items as $item)$existing[(int)$item['fee_id']]=true;
        $plan=['lines'=>[],'skipped'=>[]];
        foreach($schedule['groups'] as $group){
            $groupMatches=($group['applies_to_all_programs'] || in_array($student->programCode,$group['programs'],true)) && ($group['applies_to_all_year_levels'] || in_array($student->yearLevel,$group['year_levels'],true));
            foreach($group['lines'] as $line){
                $line=$line+array_intersect_key($group,array_flip(['fee_group_version_id','category_code','fee_catalog_group_id','group_name','allocation_priority','excluded_from_enrollment_priority','billing_basis']));
                $reason=null;
                if(!$groupMatches || ($line['programs']!==null && !in_array($student->programCode,$line['programs'],true)) || ($line['year_levels']!==null && !in_array($student->yearLevel,$line['year_levels'],true))) $reason='NOT_APPLICABLE';
                elseif(($group['billing_basis']??'FIXED')==='PER_UNIT') $reason='UNITS_UNAVAILABLE';
                elseif(isset($existing[(int)$line['fee_id']])) $reason='ALREADY_BILLED';
                elseif($line['behavior']==='One-Time'){
                    $q=$this->pdo->prepare("SELECT COUNT(*) FROM one_time_fee_ledger c WHERE c.student_id=? AND c.fee_id=? AND c.entry_type='CHARGE' AND NOT EXISTS(SELECT 1 FROM one_time_fee_ledger r WHERE r.reverses_entry_id=c.ledger_entry_id AND r.entry_type='REVERSAL')");
                    $q->execute([$student->studentId,$line['fee_id']]);if((int)$q->fetchColumn()>0)$reason='ALREADY_CHARGED';
                }
                if($reason!==null){$plan['skipped'][]=$line+['skipped_reason'=>$reason];continue;}
                if(!is_string($line['amount']) || LedgerMoney::storedToCentavos($line['amount'])!==$line['amount_centavos'] || $line['amount_centavos']<=0) throw new PublishedBillingException('PUBLISHED_SCHEDULE_INVALID','The published fee schedule could not be validated. Nothing was saved.');
                $existing[(int)$line['fee_id']]=true;$plan['lines'][]=$line;
            }
        }
        return $plan;
    }

    private function totals(int $billingId,string $discount): array
    {
        $gross=0;$paid=0;
        foreach($this->items($billingId,true) as $item){$gross+=LedgerMoney::storedToCentavos($item['amount']);$paid+=LedgerMoney::storedToCentavos($item['paid_amount']);}
        if($gross>LedgerMoney::MAX_CENTAVOS) throw new PublishedBillingException('BILLING_TOTAL_TOO_LARGE','The billing total is above the supported limit.');
        if($this->hasAuthoritativeLedgerRows($billingId)){
            $auth=(new StudentBalanceReadModelService($this->pdo))->billingSummary($billingId);
            if($auth!==null){
                $remainingStr=(string)$auth['outstanding_balance'];
                $status=(string)$auth['billing_status'];
                $q=$this->pdo->prepare('UPDATE billing SET total_amount=?,remaining_balance=?,billing_status=?,updated_at=CURRENT_TIMESTAMP WHERE billing_id=?');
                $q->execute([LedgerMoney::fromCentavos($gross),$remainingStr,$status,$billingId]);
                return ['total_amount'=>LedgerMoney::fromCentavos($gross),'remaining_balance'=>$remainingStr,'billing_status'=>$status];
            }
        }
        $net=max(0,$gross-LedgerMoney::storedToCentavos($discount));$remaining=max(0,$net-$paid);
        $status=$remaining===0?'Paid':($paid>0?'Partial':'Unpaid');
        $q=$this->pdo->prepare('UPDATE billing SET total_amount=?,remaining_balance=?,billing_status=?,updated_at=CURRENT_TIMESTAMP WHERE billing_id=?');
        $q->execute([LedgerMoney::fromCentavos($gross),LedgerMoney::fromCentavos($remaining),$status,$billingId]);
        return ['total_amount'=>LedgerMoney::fromCentavos($gross),'remaining_balance'=>LedgerMoney::fromCentavos($remaining),'billing_status'=>$status];
    }

    private function hasAuthoritativeLedgerRows(int $billingId): bool
    {
        if($billingId<=0)return false;
        try{
            $driver=(string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $tables=$driver==='sqlite'
                ?$this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN)
                :$this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            $present=array_flip(array_map('strval',$tables?:[]));
            if(isset($present['billing_adjustments'])){
                $q=$this->pdo->prepare('SELECT 1 FROM billing_adjustments WHERE billing_id=? LIMIT 1');
                $q->execute([$billingId]);
                if($q->fetchColumn())return true;
            }
            if(isset($present['billing_allocation_reversals'])){
                $q=$this->pdo->prepare('SELECT 1 FROM billing_allocation_reversals WHERE billing_id=? LIMIT 1');
                $q->execute([$billingId]);
                if($q->fetchColumn())return true;
            }
            if(isset($present['student_credit_ledger'])){
                $q=$this->pdo->prepare("SELECT 1 FROM student_credit_ledger WHERE entry_type='CREDIT_APPLICATION' AND applied_billing_id=? LIMIT 1");
                $q->execute([$billingId]);
                if($q->fetchColumn())return true;
            }
        }catch(Throwable){
            return false;
        }
        return false;
    }

    /**
     * Atomically enqueues `billing.notification_requested` inside the billing commit transaction
     * whenever `service_event_outbox` exists (HIGH-01: guarantees zero dropped notifications on
     * post-commit HTTP timeout or webhook/SMTP outage).
     *
     * @param array<string,mixed> $term
     * @param list<array<string,mixed>> $addedLines
     * @param array<string,mixed> $summary
     * @return ?array{event_id:int,event_key:string}
     */
    private function enqueueNotificationOutboxAtomic(
        BillingStudentContext $student,
        array $term,
        int $billingId,
        array $addedLines,
        array $summary,
        bool $created,
        ?PublishedBillingWorkflowParticipant $participant,
        string $correlationId
    ): ?array {
        if ($addedLines === [] || !$this->hasServiceOutboxTable()) {
            return null;
        }
        $runId = 0;
        $isMidTerm = !$created;
        if ($participant !== null && method_exists($participant, 'notificationMeta')) {
            $meta = $participant->notificationMeta();
            $runId = (int) ($meta['run_id'] ?? 0);
            $op = (string) ($meta['operation'] ?? '');
            if ($op !== '') {
                $isMidTerm = ($op === 'AddMissing');
            }
        }
        $firstItemId = (int) ($addedLines[0]['billing_item_id'] ?? 0);
        $eventKey = $runId > 0
            ? "ready-run:{$runId}:student:{$student->studentId}"
            : "billing-gen:{$billingId}:first-item:{$firstItemId}";

        $addedCentavos = 0;
        $feeNames = [];
        foreach ($addedLines as $line) {
            $addedCentavos += (int) ($line['amount_centavos'] ?? 0);
            $fn = trim((string) ($line['breakdown_name'] ?? $line['fee_name'] ?? ''));
            if ($fn !== '') {
                $feeNames[] = $fn;
            }
        }
        $addedExact = LedgerMoney::fromCentavos($addedCentavos);
        $ayCode = trim((string) ($term['ay_code'] ?? $student->academicYear));
        $semType = trim((string) ($term['semester_type'] ?? $student->semester));
        $termLabel = trim($ayCode . ' ' . $semType);

        $stNumStmt = $this->pdo->prepare('SELECT student_number FROM students WHERE student_id = ? LIMIT 1');
        $stNumStmt->execute([$student->studentId]);
        $studentNumber = trim((string) ($stNumStmt->fetchColumn() ?: ''));

        $pub = (new ServiceEventOutbox($this->pdo))->publish(
            ServiceEventOutbox::SERVICE_BILLING,
            ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
            $eventKey,
            'billing',
            (string) $billingId,
            [
                'student_id' => $student->studentId,
                'student_number' => $studentNumber,
                'billing_id' => $billingId,
                'academic_year' => $ayCode,
                'semester' => $semType,
                'term_label' => $termLabel,
                'amount' => $addedExact,
                'added_amount' => $addedExact,
                'remaining_balance' => (string) ($summary['remaining_balance'] ?? $addedExact),
                'fee_names' => $feeNames,
                'is_mid_term' => $isMidTerm,
                'run_id' => $runId,
                'event_key' => $eventKey,
            ],
            $correlationId
        );
        return ['event_id' => (int) $pub['event_id'], 'event_key' => $eventKey];
    }

    private function hasServiceOutboxTable(): bool
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return (bool) $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='service_event_outbox' LIMIT 1")->fetchColumn();
            }
            return (bool) $this->pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'service_event_outbox' LIMIT 1")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    private function result(array $plan,?array $billing,array $existing,string $outcome): array
    {
        $total=0;foreach($plan['lines'] as $line)$total+=$line['amount_centavos'];
        $legacy=false;foreach($existing as $item)if($item['fee_group_version_id']===null)$legacy=true;
        return ['outcome'=>$outcome,'billing_id'=>$billing?(int)$billing['billing_id']:null,'has_legacy_items'=>$legacy,
            'added_item_count'=>$outcome==='ADDED'?count($plan['lines']):0,'projected_item_count'=>count($plan['lines']),
            'amount'=>LedgerMoney::fromCentavos($total),'amount_centavos'=>$total,'items'=>$plan['lines'],'skipped_items'=>$plan['skipped']];
    }
}
