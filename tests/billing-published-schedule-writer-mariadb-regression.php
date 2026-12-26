<?php
declare(strict_types=1);
/* FS-T13a: synthetic fixtures through real Fee Setup services; outer transaction always rolls back. */
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/helpers/fee-schedule-test-kit.php';
require_once __DIR__.'/helpers/ledger-posting-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/PublishedBillingTermResolver.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/PublishedScheduleBillingApiController.php';
require_once ROOT_PATH.'/modules/payment/includes/OnlinePaymentValidationService.php';
require_once ROOT_PATH.'/modules/payment/includes/BillingService.php';
require_once ROOT_PATH.'/modules/payment/includes/ManagedStandardAssessmentWriter.php';
require_once ROOT_PATH.'/modules/payment/includes/FeeBillingWorkflow.php';
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: isolated database settings are not set.\n";exit(77);}
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');
$checks=0;
function pbCheck(bool $ok,string $message):void {global $checks;$checks++;echo ($ok?'PASS: ':'FAIL: ').$message.PHP_EOL;if(!$ok)throw new RuntimeException($message);}
function pbCode(string $code,callable $fn):bool {try{$fn();}catch(PublishedBillingException|ManagedAssessmentCommitException $e){return $e->errorCode===$code;}return false;}
function pbCase(PDO $pdo,callable $fn):void {$pdo->exec('SAVEPOINT pb_case');try{$fn();}finally{$pdo->exec('ROLLBACK TO SAVEPOINT pb_case');$pdo->exec('RELEASE SAVEPOINT pb_case');}}
function pbActivate(ScheduleKit $k,int $term,array $group,array $lines,array $scope=[]):array {
 $scope+=['all_programs'=>true,'programs'=>[],'all_year_levels'=>true,'year_levels'=>[]];
 $r=$k->post('create_draft',['data'=>['academic_term_id'=>$term,'fee_catalog_group_id'=>$group['fee_catalog_group_id'],'reason'=>'FS-T13a synthetic']+$scope+['lines'=>$lines]]);
 if($r['status']!==200)throw new RuntimeException('Synthetic draft refused: '.json_encode($r['body']));
 return pbPublish($k,$r['body']['data']);
}
function pbPublish(ScheduleKit $k,array $v):array {$r=$k->post('activate',['fee_group_version_id'=>$v['fee_group_version_id'],'data'=>['row_version'=>$v['row_version'],'confirm'=>true]]);if($r['status']!==200)throw new RuntimeException('Synthetic activation refused: '.json_encode($r['body']));return $r['body']['data'];}
function pbStudent(PDO $pdo,int $n):array {
 $pdo->prepare("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(?,?,?,'IGNORE_THIS','4','Enrolled')")->execute([9991300+$n,'PB13-TEST-'.$n,'PB13 synthetic student '.$n]);
 return ['student_id'=>(int)$pdo->lastInsertId(),'student_number'=>'PB13-TEST-'.$n,'full_name'=>'PB13 synthetic student '.$n,'academic_year'=>'2609-2610','semester'=>'1st','program_code'=>'PBA','year_level'=>'1','financially_eligible'=>true,'eligibility_source'=>'synthetic','metadata'=>['program_code_canonical'=>true]];
}
$probe=academicTestPdo();scheduleKitRefuseIfDirty($probe);
$pdo=scheduleKitConnect();$k=new ScheduleKit($pdo);
try{
 foreach(['PBA','PBB','PBC'] as $program)$k->program($program);
 $ay=$k->year('2609-2610');
 $term=$k->term($ay,'1st','PB13 synthetic term','2609-08-01','2609-12-20');$tid=(int)$term['academic_term_id'];$k->open($tid);
 $upcoming=$k->term($ay,'2nd','PB13 synthetic upcoming','2610-01-01','2610-05-10');
 $misc=$k->group('PB13 synthetic non-academic');
 $tuition=$k->catalogue->createGroup(ScheduleKit::cid(),['category_code'=>'ACADEMIC','group_name'=>'PB13 synthetic tuition','excluded_from_enrollment_priority'=>true,'billing_basis'=>'PER_UNIT','reason'=>'Synthetic units-unavailable fixture'],$k->admin)['result'];
 $mismatch=$k->group('PB13 mismatching group');
 $standard=$k->breakdown((int)$misc['fee_catalog_group_id'],'PB13 Library');
 $one=$k->breakdown((int)$misc['fee_catalog_group_id'],'PB13 One-Time');
 $narrow=$k->breakdown((int)$misc['fee_catalog_group_id'],'PB13 Narrowed');
 $tuitionFee=$k->breakdown((int)$tuition['fee_catalog_group_id'],'PB13 Units Rate');
 $other=$k->breakdown((int)$mismatch['fee_catalog_group_id'],'PB13 Other program');
 $line=static fn(int $fee,string $amount,string $behavior='Standard',?array $programs=null,?array $years=null):array=>['fee_id'=>$fee,'amount'=>$amount,'behavior'=>$behavior,'programs'=>$programs,'year_levels'=>$years];
 $scope=['all_programs'=>false,'programs'=>['PBA','PBB'],'all_year_levels'=>false,'year_levels'=>['1','2']];
 $v1=pbActivate($k,$tid,$misc,[$line($standard,'18.25'),$line($one,'3.10','One-Time'),$line($narrow,'99.99','Standard',['PBB'],['2'])],$scope);
 pbActivate($k,$tid,$tuition,[$line($tuitionFee,'7.25')]);
 pbActivate($k,$tid,$mismatch,[$line($other,'45.67')],['all_programs'=>false,'programs'=>['PBC'],'all_year_levels'=>false,'year_levels'=>['3']]);
 $pdo->exec("INSERT INTO fee_categories(category_id,category_name,priority_order,status) VALUES(1,'Tuition',1,'Active'),(2,'Non-Academic',2,'Active')");
 $resolver=PublishedBillingTermResolver::fromPdo($pdo);$writer=new PublishedScheduleBillingWriter($pdo,$resolver);
 $a=pbStudent($pdo,1);$b=pbStudent($pdo,2);$c=pbStudent($pdo,3);
 pbCheck($resolver->resolve(null,'2609-2610','1st Semester')['term']['academic_term_id']===$tid,'term text maps through AcademicTermService');
 pbCheck($resolver->resolve(null,'2098-2099','1st')===null,'unmapped legacy term stays unmapped');
 $before=(int)$pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn();
 $preview=$writer->preview($tid,$a);
 pbCheck((int)$pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn()===$before,'preview is financially read-only');
 pbCheck($preview['amount']==='21.35' && $preview['amount_centavos']===2135,'AC-20.14 applicability total is exact centavos');
 pbCheck(count(array_filter($preview['skipped_items'],static fn(array $x):bool=>$x['skipped_reason']==='UNITS_UNAVAILABLE'))===1,'AC-20.08 tuition identified by PER_UNIT billing_basis and skipped');
 pbCase($pdo,function()use($pdo,$k,$tid,$writer,$line):void{
  $rfid=$k->catalogue->createGroup(ScheduleKit::cid(),['category_code'=>'NON_ACADEMIC','group_name'=>'PB13 synthetic RFID','excluded_from_enrollment_priority'=>true,'billing_basis'=>'FIXED','reason'=>'H-4 FIXED excluded fixture'],$k->admin)['result'];
  $rfidFee=$k->breakdown((int)$rfid['fee_catalog_group_id'],'PB13 RFID Card');
  pbActivate($k,$tid,$rfid,[$line($rfidFee,'150.00')]);
  $st=pbStudent($pdo,99);
  $res=$writer->generate($tid,$st,990801);
  $row=$pdo->query("SELECT amount,excluded_from_enrollment_priority_snapshot FROM billing_items WHERE billing_id=".(int)$res['billing_id']." AND fee_id={$rfidFee}")->fetch();
  pbCheck(is_array($row) && $row['amount']==='150.00' && (int)$row['excluded_from_enrollment_priority_snapshot']===1,'H-4 FIXED group with excluded_from_enrollment_priority=true IS billed with snapshot=1');
 });
 pbCheck(count(array_filter($preview['skipped_items'],static fn(array $x):bool=>$x['skipped_reason']==='NOT_APPLICABLE'))===2,'AC-20.04 group scope and line narrowing both exclude');
 $first=$writer->generate($tid,$a,990801);$bid=(int)$first['billing_id'];
 pbCheck($first['outcome']==='ADDED' && $first['added_item_count']===2,'generate adds only applicable non-tuition lines');
 $header=$pdo->query('SELECT * FROM billing WHERE billing_id='.$bid)->fetch();
 pbCheck($header['billing_type']==='Enrollment' && $header['discount_amount']==='0.00' && (int)$header['academic_term_id']===$tid,'T13-3 / AC-20.23 Enrollment header, zero discount, term snapshot');
 $snapshot=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();
 pbCheck(array_column($snapshot,'source_context')===['Enrollment','Enrollment'],'new item context is Enrollment');
 foreach($snapshot as $item){
  pbCheck($item['fee_group_version_id']!==null && $item['fee_breakdown_line_id']!==null && (int)$item['billing_student_id']===$a['student_id'] && (int)$item['billing_academic_term_id']===$tid && $item['category_code_snapshot']==='NON_ACADEMIC' && $item['group_name_snapshot']===$misc['group_name'] && $item['line_order_snapshot']!==null && (int)$item['excluded_from_enrollment_priority_snapshot']===0,'AC-20.12 complete immutable snapshot');
 }
 pbCheck((int)$pdo->query("SELECT COUNT(*) FROM one_time_fee_ledger WHERE student_id=".$a['student_id'])->fetchColumn()===1,'AC-20.05 one CHARGE in same student transaction');
 $unchanged=$pdo->query('SELECT * FROM billing WHERE billing_id='.$bid)->fetch();
 $second=$writer->generate($tid,$a,990801);
 pbCheck($second['outcome']==='NO_CHANGE' && $second['added_item_count']===0,'AC-20.03 unchanged student run adds nothing');
 pbCheck($pdo->query('SELECT * FROM billing WHERE billing_id='.$bid)->fetch()===$unchanged && $pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll()===$snapshot,'NO_CHANGE preserves header and item bytes');
 $batch=$writer->run($tid,[$a,$b],990801);$again=$writer->run($tid,[$a,$b],990801);
 pbCheck($batch['counts']['ADDED']===1 && $batch['counts']['NO_CHANGE']===1 && $again['counts']['NO_CHANGE']===2,'AC-20.19 group retry creates no duplicates');
 pbCheck(pbCode('BILLING_SCOPE_INVALID',fn()=>$writer->run($tid,[$c,$c],990801)),'duplicate cohort students refused before writing');
 $bad=pbStudent($pdo,4);$bad['year_level']=null;
 $batch=$writer->run($tid,[$bad,$c],990801);
 pbCheck($batch['counts']['FAILED']===1 && $batch['counts']['ADDED']===1,'one student refusal does not roll back another student');
 $mismatched=pbStudent($pdo,5);$mismatched['program_code']='PBC';$mismatched['year_level']='4';
 pbCheck($writer->generate($tid,$mismatched,990801)['outcome']==='NO_CHANGE','AC-20.04 mismatched program/year writes no empty billing');
 pbCheck((int)$pdo->query('SELECT COUNT(*) FROM billing WHERE student_id='.$mismatched['student_id'])->fetchColumn()===0,'no applicable items means no header');
 putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=false');
 try{pbCheck(pbCode('ACADEMIC_CONTEXT_UNAVAILABLE',fn()=>$writer->generate($tid,$mismatched,990801)),'production provider fails closed without student-column fallback');}
 finally{putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');}
 pbCheck(pbCode('TERM_NOT_OPEN',fn()=>$writer->generate((int)$upcoming['academic_term_id'],$a,990801)),'AC-20.01 Upcoming term writes nothing');
 pbCase($pdo,function()use($k,$ay,$tid,$upcoming,$writer,$a):void{
  $summer=$k->term($ay,'Summer','PB13 synthetic Summer','2610-05-11','2610-05-30');
  $k->close($tid);$k->open((int)$upcoming['academic_term_id']);$k->close((int)$upcoming['academic_term_id']);$k->open((int)$summer['academic_term_id']);
  $context=$a;$context['semester']='Summer';
  pbCheck(pbCode('SUMMER_NOT_BILLED',fn()=>$writer->generate((int)$summer['academic_term_id'],$context,990801)),'AC-20.24 real Open Summer term refuses billing');
 });
 $badReader=new class implements PublishedFeeScheduleReader {public function publishedSchedule(int $id):array{throw new PublishedFeeScheduleException('PUBLISHED_SCHEDULE_INVALID','Deliberately corrupt synthetic schedule');}};
 $invalidWriter=new PublishedScheduleBillingWriter($pdo,new PublishedBillingTermResolver($k->terms,$badReader));
 pbCheck(pbCode('PUBLISHED_SCHEDULE_INVALID',fn()=>$invalidWriter->generate($tid,$a,990801)),'invalid published contract fails closed');
 $unavailableReader=new class implements PublishedFeeScheduleReader {public function publishedSchedule(int $id):array{throw new PDOException('SQLSTATE synthetic sensitive SELECT');}};
 $unavailable=new PublishedBillingTermResolver($k->terms,$unavailableReader);
 pbCheck(pbCode('PUBLISHED_SCHEDULE_UNAVAILABLE',fn()=>$unavailable->resolve($tid)),'schedule database failure becomes a safe unavailable error');
 $unavailablePdo=new class('sqlite::memory:') extends PDO {public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false{throw new PDOException('SQLSTATE synthetic sensitive SELECT');}};
 foreach([static fn()=>PublishedBillingTermResolver::assertLegacyAllowed($unavailablePdo,null,'2609-2610','1st'),static fn()=>PublishedBillingTermResolver::assertLegacyBillingAllowed($unavailablePdo,1)] as $guard){$safe=false;try{$guard();}catch(PublishedBillingException $e){$safe=$e->httpStatus===500 && $e->errorCode==='PUBLISHED_SCHEDULE_UNAVAILABLE' && !str_contains($e->getMessage(),'SQLSTATE');}pbCheck($safe,'legacy guard dependency failure never exposes SQL text');}
 $memory=new PDO('sqlite::memory:');
 pbCheck(pbCode('TERM_NOT_OPEN',fn()=>(new PublishedScheduleBillingWriter($memory,$resolver))->preview((int)$upcoming['academic_term_id'],$a)),'FS-T14 removes database-name gate; term policy still refuses before financial queries');
 foreach([1062,1020,1213] as $driverCode){
  $s=academicTestServer();
  $fault=new class("mysql:host={$s['host']};port={$s['port']};dbname=pms_payment_db_test;charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions(),$driverCode) extends PDO {
   public function __construct(string $dsn,string $user,string $pass,array $options,private int $driver){parent::__construct($dsn,$user,$pass,$options);}
   public function prepare(string $query,array $options=[]):PDOStatement|false{if(str_starts_with($query,'SELECT billing_id,academic_term_id,discount_amount,')){$e=new PDOException('Synthetic database conflict');$e->errorInfo=['40001',$this->driver,'Synthetic conflict'];throw $e;}return parent::prepare($query,$options);}
  };
  $refused=false;try{(new PublishedScheduleBillingWriter($fault,$resolver))->generate($tid,$a,990801);}catch(PublishedBillingException $e){$refused=$e->errorCode==='BILLING_CONFLICT_RETRY' && $e->httpStatus===409 && !$fault->inTransaction();}
  pbCheck($refused,'MariaDB '.$driverCode.' maps to 409 and rolls back its transaction');
 }
 $itemId=(int)$snapshot[0]['billing_item_id'];
 $changes=['fee_group_version_id'=>'fee_group_version_id+100000','fee_breakdown_line_id'=>'fee_breakdown_line_id+100000','billing_student_id'=>'billing_student_id+100000','billing_academic_term_id'=>'billing_academic_term_id+100000','category_code_snapshot'=>"'ACADEMIC'",'fee_catalog_group_id_snapshot'=>'fee_catalog_group_id_snapshot+100000','group_name_snapshot'=>"'changed'",'behavior_snapshot'=>"'One-Time'",'allocation_priority_snapshot'=>'2','line_order_snapshot'=>'line_order_snapshot+1','excluded_from_enrollment_priority_snapshot'=>'1','fee_name'=>"'changed'",'amount'=>'amount+0.01','fee_id'=>'fee_id+100000'];
 foreach($changes as $column=>$value){
  $denied=false;try{$pdo->exec("UPDATE billing_items SET $column=$value WHERE billing_item_id=$itemId");}catch(PDOException $e){$denied=(int)($e->errorInfo[1]??0)===1644;}
  pbCheck($denied,'AC-20.12 trigger refuses snapshot update: '.$column);
 }
 pbCase($pdo,function()use($pdo,$k,$v1,$line,$standard,$one,$narrow,$misc,$tid,$writer,$a,$bid,$scope):void{
  $payment=ledgerKitPendingPayment($pdo,$a['student_id'],$bid,'5.00','5.00','live','QRPh','Verified');
  $old=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();
  $pdo->prepare('INSERT INTO payment_allocations(payment_id,billing_item_id,allocated_amount) VALUES(?,?,?)')->execute([$payment['payment_id'],$old[0]['billing_item_id'],'5.00']);
  $beforeItems=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();
  $beforeAlloc=$pdo->query('SELECT * FROM payment_allocations ORDER BY allocation_id')->fetchAll();
  $new=$k->breakdown((int)$misc['fee_catalog_group_id'],'PB13 appended line');
  $dup=$k->post('duplicate',['fee_group_version_id'=>$v1['fee_group_version_id'],'data'=>['reason'=>'Synthetic replacement']])['body']['data'];
  $update=$k->post('update_draft',['fee_group_version_id'=>$dup['fee_group_version_id'],'data'=>['row_version'=>$dup['row_version'],'reason'=>'Synthetic replacement']+$scope+['lines'=>[$line($standard,'20.00'),$line($one,'3.10','One-Time'),$line($narrow,'99.99','Standard',['PBB'],['2']),$line($new,'5.01')]]]);
  if($update['status']!==200)throw new RuntimeException('Replacement fixture refused');pbPublish($k,$update['body']['data']);
  $result=$writer->generate($tid,$a,990801);
  pbCheck($result['added_item_count']===1 && $result['items'][0]['amount']==='5.01','AC-20.06 replacement never recharges a previously billed breakdown');
  pbCheck($result['items'][0]['fee_id']===$new && $result['billing_id']===$bid,'AC-20.09 appends into the canonical billing');
  $afterItems=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();
  pbCheck(array_slice($afterItems,0,count($beforeItems))===$beforeItems,'AC-20.06 original item snapshot amounts remain byte-for-byte');
  pbCheck(end($afterItems)['source_context']==='Mid-term','T13-3 appended item context is Mid-term');
  pbCheck($pdo->query('SELECT * FROM payment_allocations ORDER BY allocation_id')->fetchAll()===$beforeAlloc,'AC-20.09 existing allocations unchanged');
  pbCheck($result['billing_summary']['total_amount']==='26.36' && $result['billing_summary']['remaining_balance']==='21.36','AC-20.14 appended total and paid balance recomputed exactly');
 });
 pbCase($pdo,function()use($pdo,$k,$writer,$tid,$a,$upcoming,$misc,$standard,$one,$line):void{
  $k->close($tid);$nextId=(int)$upcoming['academic_term_id'];$k->open($nextId);
  pbActivate($k,$nextId,$misc,[$line($standard,'18.25'),$line($one,'3.10','One-Time')]);
  $next=$a;$next['semester']='2nd';$r=$writer->generate($nextId,$next,990801);
  pbCheck($r['added_item_count']===1 && $r['items'][0]['behavior']==='Standard','AC-20.05 earlier-term One-Time charge is skipped');
  pbCheck(count(array_filter($r['skipped_items'],static fn(array $x):bool=>$x['skipped_reason']==='ALREADY_CHARGED'))===1,'One-Time skip is reported explicitly');
  pbCheck($writer->generate($nextId,$next,990801)['outcome']==='NO_CHANGE','One-Time retry remains idempotent across terms');
  pbCheck(pbCode('TERM_NOT_OPEN',fn()=>$writer->generate($tid,$a,990801)),'AC-20.10 Closed term append refused');
 });
 pbCase($pdo,function()use($pdo,$k,$writer,$tid,$line):void{
  $student=pbStudent($pdo,6);$group=$k->group('PB13 transaction overflow');$fee=$k->breakdown((int)$group['fee_catalog_group_id'],'PB13 max amount');
  pbActivate($k,$tid,$group,[$line($fee,'99999999.99')]);
  $count=(int)$pdo->query('SELECT COUNT(*) FROM one_time_fee_ledger')->fetchColumn();
  pbCheck(pbCode('BILLING_TOTAL_TOO_LARGE',fn()=>$writer->generate($tid,$student,990801)),'BD-1 failure after item/CHARGE inserts rolls back');
  pbCheck((int)$pdo->query('SELECT COUNT(*) FROM billing WHERE student_id='.$student['student_id'])->fetchColumn()===0 && (int)$pdo->query('SELECT COUNT(*) FROM one_time_fee_ledger')->fetchColumn()===$count,'rollback leaves neither header/items nor partial One-Time charge');
 });
 $pdo->prepare("INSERT INTO fees(fee_name,category_id,default_amount,status,is_required) VALUES('PB13 legacy fee',2,'8.00','Active',1)")->execute();$legacyFee=(int)$pdo->lastInsertId();
 pbCase($pdo,function()use($pdo,$writer,$tid,$legacyFee):void{
  $student=pbStudent($pdo,7);
  $pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,billing_type,total_amount,remaining_balance) VALUES(?,'2609-2610','1st','Assessment','8.00','8.00')")->execute([$student['student_id']]);$id=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,source_context,amount,remaining_amount) VALUES(?,?,'PB13 legacy fee','Enrollment Assessment','8.00','8.00')")->execute([$id,$legacyFee]);
  $r=$writer->generate($tid,$student,990801);
  pbCheck($r['billing_id']===$id && $r['has_legacy_items']===true,'legacy pre-publication billing is reused and flagged');
  pbCheck($r['billing_summary']['total_amount']==='29.35','legacy and new items total together without repricing');
  pbCheck($pdo->query('SELECT source_context FROM billing_items WHERE billing_id='.$id.' ORDER BY billing_item_id DESC LIMIT 1')->fetchColumn()==='Mid-term','legacy append uses Mid-term');
 });
 pbCheck(PublishedBillingSemester::canonical(' 1ST Semester ')==='1st' && PublishedBillingSemester::aliases('1st')===['1st','1st semester'],'FT-2 one shared canonical/alias rule');
 require_once __DIR__.'/helpers/published-billing-semester-alias-sqlite.php';
 foreach(pbSemesterAliasSqliteChecks() as [$ok,$label])pbCheck($ok,$label);
 pbCase($pdo,function()use($pdo,$writer,$tid,$legacyFee):void{
  $context=pbStudent($pdo,81);
  $pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,billing_type,total_amount,discount_amount,remaining_balance) VALUES(?,'2609-2610','1st','Enrollment','8.00','1.00','5.00')")->execute([$context['student_id']]);$id=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,source_context,amount,paid_amount,remaining_amount) VALUES(?,?,'PB13 alias legacy','Enrollment','8.00','2.00','6.00')")->execute([$id,$legacyFee]);
  // The billing INSERT trigger initializes gross-discount before any historical item payments exist.
  $pdo->prepare("UPDATE billing SET remaining_balance='5.00',billing_status='Partial' WHERE billing_id=?")->execute([$id]);
  $r=$writer->generate($tid,$context,990801);
  pbCheck($r['billing_id']===$id && $r['has_legacy_items'],'FT-3 canonical MariaDB legacy billing is reused');
  pbCheck((int)$pdo->query('SELECT COUNT(*) FROM billing WHERE student_id='.$context['student_id'])->fetchColumn()===1,'FT-3 canonical MariaDB append never creates a second billing');
  pbCheck($r['billing_summary']['total_amount']==='29.35' && $r['billing_summary']['remaining_balance']==='26.35','FT-3 matching legacy gross, paid and discount append exactly');
 });
 foreach(['total_amount'=>'9.00','remaining_balance'=>'7.00'] as $column=>$bad)pbCase($pdo,function()use($pdo,$writer,$tid,$legacyFee,$column,$bad):void{
  $context=pbStudent($pdo,82);
  $pdo->prepare("INSERT INTO billing(student_id,academic_year,semester,billing_type,total_amount,remaining_balance) VALUES(?,'2609-2610','1st','Enrollment','8.00','8.00')")->execute([$context['student_id']]);$id=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,source_context,amount,remaining_amount) VALUES(?,?,'PB13 inconsistent legacy','Enrollment','8.00','8.00')")->execute([$id,$legacyFee]);
  $pdo->prepare("UPDATE billing SET $column=? WHERE billing_id=?")->execute([$bad,$id]);
  $before=[$pdo->query('SELECT * FROM billing WHERE billing_id='.$id)->fetchAll(),$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$id)->fetchAll(),$pdo->query('SELECT * FROM one_time_fee_ledger')->fetchAll()];
  $refused=false;try{$writer->generate($tid,$context,990801);}catch(PublishedBillingException $e){$refused=$e->errorCode==='REVIEW_REQUIRED_LEGACY_TOTALS' && $e->httpStatus===422 && $e->getMessage()==='This billing needs Accounting review before new fees can be added.';}
  pbCheck($refused,'FT-3 mismatched '.$column.' refuses safely with 422');
  pbCheck([$pdo->query('SELECT * FROM billing WHERE billing_id='.$id)->fetchAll(),$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$id)->fetchAll(),$pdo->query('SELECT * FROM one_time_fee_ledger')->fetchAll()]===$before,'FT-3 mismatch preserves byte-equal header, items and ledger');
 });
 $legacy=new BillingService($pdo);
 pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$legacy->generateBilling($a['student_id'],'2609-2610','1st','Assessment',[$legacyFee],0,990801)),'AC-20.22 legacy generate refuses every term');
 pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$legacy->appendFeesToBilling($bid,[$legacyFee],'Mid-term',990801)),'AC-20.22 legacy append refuses every term');
 $managed=new ManagedStandardAssessmentWriter($pdo,new ManagedStandardAssessmentService($pdo));
 pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$managed->commitStudentAssessment(BillingStudentContext::fromArray($a),[],990801)),'AC-20.22 managed writer refuses every term');
 pbCase($pdo,function()use($pdo,$legacy,$a,$legacyFee):void{
  $before=$pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn();
  pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$legacy->generateBilling($a['student_id'],'2098-2099','1st','Assessment',[$legacyFee],0,990801)) && $pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn()===$before,'AC-20.22 unmapped legacy generate also refuses with zero writes');
 });
 $workflow=new FeeBillingWorkflow($pdo);putenv('PAYMENT_BULK_BILLING_ENABLED=1');
 pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$workflow->submitCategory(2,'2609-2610','1st','1',990801)),'AC-20.22 workflow submit refuses every term');
 $pdo->prepare("INSERT INTO fee_billing_campaigns(fee_id,category_id,category_name_snapshot,academic_year,semester,year_level,fee_name_snapshot,amount_snapshot,submitted_by) VALUES(NULL,2,'PB13','2609-2610','1st','1','PB13','8.00',990801)")->execute();$campaign=(int)$pdo->lastInsertId();
 foreach(['start','runChunk','retryFailures'] as $method){$before=$workflow->get($campaign);pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$workflow->$method($campaign,990801)),'AC-20.22 workflow '.$method.' refuses every term');pbCheck($workflow->get($campaign)===$before,'refused '.$method.' preserves campaign state/lease');}
 pbCase($pdo,function()use($workflow):void{pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$workflow->submitCategory(2,'2098-2099','1st','1',990801)),'unmapped category submit retired');pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$workflow->start(999999,990801)),'unmapped/absent campaign cannot start');pbCheck(pbCode('LEGACY_BILLING_RETIRED',fn()=>$workflow->retryFailures(999999)),'legacy retry cannot revive processing');});
 $src=(string)file_get_contents(ROOT_PATH.'/modules/payment/api/fetch_collection_billing.php');
 preg_match('/\$stmtItems = \$pdo->prepare\("(.*?)"\);/s',$src,$sqlMatch);
 if(!isset($sqlMatch[1]))throw new RuntimeException('Cashier item query not found');
 $sql=str_replace(['{$categoryIdSql}','{$itemOrderSql}','{$itemEligibilitySql}'],[PublishedBillingCategoryMap::sql(),PaymentAllocationService::billingItemOrderSql(),PaymentAllocationService::billingItemEligibilitySql()],$sqlMatch[1]);$q=$pdo->prepare($sql);$q->execute([':billing_id'=>$bid]);$visible=$q->fetchAll();
 pbCheck(count($visible)===2 && $visible[0]['category_name']===$misc['group_name'] && $visible[0]['category_id']===null,'FT-1 actual Cashier query retains schedule groups without legacy category');
 pbCheck(array_filter($visible,static fn(array $item):bool=>$item['category_id']!==null)===[],'FT-1 no schedule item is reported as legacy Tuition category 1');
 $online=new OnlinePaymentValidationService($pdo);$validation=$online->validatePaymentRequest($a['student_id'],$bid,2,'21.35');
 pbCheck(!$validation['is_valid'] && $validation['message']==='There is no outstanding balance for the selected category in this billing.','FT-1 unused category validator never aliases schedule groups to legacy categories');
 pbCheck(!$online->validatePaymentRequest($a['student_id'],$bid,2,'21.34')['is_valid'],'legacy exact-balance message/policy remains enforced');
 pbCheck(!$online->validatePaymentRequest($a['student_id'],$bid,2,21.35)['is_valid'],'AC-20.14 category validation rejects floating-point money');
 pbCase($pdo,function()use($pdo,$legacy,$a,$legacyFee,$online):void{
  // Historical fixture SQL only: retired application writers never seed financial test history.
  $pdo->prepare("INSERT INTO billing(student_id,billing_type,academic_year,semester,total_amount,discount_amount,remaining_balance,billing_status) VALUES(?,'Assessment','2098-2099','1st','8.00','0.00','8.00','Unpaid')")->execute([$a['student_id']]);$id=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context) VALUES(?,?,'PB13 legacy history','8.00','0.00','8.00','Unpaid','Synthetic history')")->execute([$id,$legacyFee]);
  pbCheck($online->validatePaymentRequest($a['student_id'],$id,2,'8.00')['is_valid'],'legacy online category exact balance stays valid');
  pbCheck(!$online->validatePaymentRequest($a['student_id'],$id,2,'7.99')['is_valid'],'legacy online category amount rule stays unchanged');
 });
 $audits=[];$controller=new PublishedScheduleBillingApiController($writer,static function(...$data)use(&$audits):void{$audits[]=$data;});
 $request=['authenticated'=>true,'csrf_valid'=>true,'permissions'=>['billing.individual.process','billing.bulk.process'],'actor_id'=>990801,'correlation_id'=>PublishedBillingCorrelationId::generate()];
 $input=['action'=>'preview','scope'=>'student','academic_term_id'=>$tid,'context'=>$a];
 pbCheck($controller->handle('POST',$input,$request)['status']===200,'RBAC Officer allowed to preview');
 foreach(['accounting_admin','cashier','mis_admin','student','anonymous'] as $role){$denied=$request;$denied['permissions']=[];$denied['authenticated']=$role!=='anonymous';pbCheck($controller->handle('POST',$input,$denied)['status']===403,'RBAC '.$role.' denied');}
 $csrf=$request;$csrf['csrf_valid']=false;pbCheck($controller->handle('POST',$input,$csrf)['status']===403,'RBAC bad CSRF refused');
 pbCheck($controller->handle('GET',$input,$request)['status']===405,'API is POST only');
 pbCheck(count($audits)===7 && $audits[0][0]==='preview' && $audits[0][2]==='student' && $audits[0][3]===['PREVIEW'=>1],'audit callback receives scope and counts without student names');
 pbCheck(count(array_filter($audits,static fn(array $row):bool=>$row[3]===['FAILED'=>1]))===6,'controller audits refused POST operations with failure counts');
 $coreServer=academicTestServer();$core=new PDO("mysql:host={$coreServer['host']};port={$coreServer['port']};dbname=pms_core_db_test;charset=utf8mb4",$coreServer['user'],$coreServer['pass'],academicTestPdoOptions());
 $grants=$core->query("SELECT role_key,module_key,granted FROM role_permissions WHERE module_key IN ('billing.individual.process','billing.bulk.process') ORDER BY module_key,role_key")->fetchAll();
 pbCheck(count($grants)===10,'canonical Core fixture has explicit billing grants for all five roles');
 foreach($grants as $grant)pbCheck((int)$grant['granted']===($grant['role_key']==='accounting_officer'?1:0),'seeded '.$grant['module_key'].' is Officer-only: '.$grant['role_key']);
 require_once __DIR__.'/helpers/published-billing-races.php';pbRaceChecks();
 require_once __DIR__.'/helpers/published-billing-api-checks.php';pbApiChecks();
 echo "NOT TESTED: AC-20.01 exception queue (out of scope).\n";
}finally{$pdo->discardEverything();}
scheduleKitRefuseIfDirty($probe);
echo "PASS: $checks published-schedule billing checks.\n";
