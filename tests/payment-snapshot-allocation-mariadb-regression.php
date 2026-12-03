<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/helpers/snapshot-allocation-test-kit.php';
if(getenv('ACADEMIC_TERM_TEST_USER')===false || !is_dir((string)getenv('FS_T14_BASELINE_ROOT'))){echo "SKIP: local test settings and verified ee62c68 baseline root are required.\n";exit(77);}
$saChecks=0;$base=(string)realpath((string)getenv('FS_T14_BASELINE_ROOT'));
$db=pbCloneTestDatabase('pms_payment_db_test','fs_t14_allocation_scratch');$dir=sys_get_temp_dir().'/sa14-'.bin2hex(random_bytes(8));mkdir($dir,0700);$files=[];
try{
 $fx=saFixture($db);$tid=$fx['term'];$lines=$fx['lines'];$fees=$fx['fees'];
 require_once __DIR__.'/helpers/snapshot-allocation-review-fixes.php';saReviewFixChecks($db,$fx,$base,$dir,$files);
 // PARITY FIRST: several categories, equal priorities, fully/partly paid rows, enrollment/Mid-term, tuition.
 saCase($db,static function()use($db,$tid,$fees):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$ids=[];
  $ids[]=saLegacy($db,$bid,$fees[2],'SA14 parity A');$ids[]=saLegacy($db,$bid,$fees[3],'SA14 parity B','1000.00','125.50','Enrollment Assessment');
  $ids[]=saLegacy($db,$bid,$fees[2],'SA14 parity A2','1000.00','0.00','Mid-term');$ids[]=saLegacy($db,$bid,$fees[4],'SA14 parity paid','10.00','10.00');$ids[]=saLegacy($db,$bid,$fees[1],'SA14 parity tuition');
  $method=new ReflectionMethod(PaymentAllocationService::class,'eligibleItemQuery');$service=new PaymentAllocationService($db);
  foreach([['GENERAL_PRIORITY',null,'Walk-in'],['ENROLLMENT_PRIORITY',null,'Walk-in'],['SPECIFIC_ITEMS',null,'Walk-in'],['SPECIFIC_ITEM',$ids[0],'Walk-in'],['SPECIFIC_ITEM',$ids[0],'Online'],['SPECIFIC_ITEM',$ids[4],'Online'],['CATEGORY_PRIORITY',2,'Walk-in']] as [$scope,$target,$type]){
   $selection=$scope==='SPECIFIC_ITEMS'?array_reverse($ids):[];
   $old=saRows($db,saOracle($scope,$bid,$target,$type,$selection));$new=saRows($db,$method->invoke($service,$scope,$bid,$target,$type,' FOR UPDATE',$selection));
   saCheck($old===$new,'PARITY ee62c68 query item sequence: '.$scope.' / '.$type.' / '.($target===$ids[4]?'tuition':'standard'));
  }
 });
 // Real old/new Ledger processes, same committed legacy fixtures, transaction rolled back after each record.
 foreach(['CASHIER','GATEWAY','CONCERN'] as $source){
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);saLegacy($db,$bid,$fees[2],'SA14 post A','1000.00','0.00');saLegacy($db,$bid,$fees[3],'SA14 post B','1000.00','125.50');saLegacy($db,$bid,$fees[1],'SA14 post tuition');saHeader($db,$bid);
  $input=['database'=>'fs_t14_allocation_scratch','student'=>$sid,'billing'=>$bid,'amount'=>'100.00','key'=>'OR-1995-000001'];
  if($source==='GATEWAY'){$input['key']='SA14-GATEWAY';$db->prepare("INSERT INTO payments(student_id,billing_id,allocation_context,transaction_type,payment_method,payment_channel,amount,processing_fee,checkout_total,reference_number,payment_status,gateway_environment,payment_intent_id,payment_date) VALUES(?,?,'ENROLLMENT_PRIORITY','Online','Online','QRPh','100.00','0.00','100.00',?,'Pending','live','pi_sa14_fixture',CURDATE())")->execute([$sid,$bid,$input['key']]);}
  if($source==='CONCERN'){$db->prepare("INSERT INTO payment_concerns(student_id,receipt_path,verification_status,ocr_status,remarks) VALUES(?,'SA14/fixture.png','Pending','Completed','Synthetic')")->execute([$sid]);$input['concern']=(int)$db->lastInsertId();$input['key']='SA14-BANK';}
  $path=$dir.'/'.$source.'.json';$files[]=$path;file_put_contents($path,json_encode($input,JSON_THROW_ON_ERROR));$records=[];
  foreach([$base,ROOT_PATH] as $root)$records[]=saChild([PHP_BINARY,__DIR__.'/helpers/snapshot-allocation-worker.php','--input='.$path,'--source='.$source,'--code-root='.$root]);
  [$old,$new]=$records;saCheck($old['ok'] && $new['ok'],'PARITY '.$source.' posts through both actual Ledger versions');
  if($source==='CONCERN'){$record=static fn(array $out):array=>['scenarios'=>['post'=>['ok'=>$out['ok']]],'groups'=>['post'=>$out],'initial'=>['post'=>[]]];$comparison=s02cConcernParityCompare($record($old),$record($new));}
  else{$record=static fn(array $out):array=>['scenarios'=>['post'=>['ok'=>$out['ok'],'payment'=>'P1','replay'=>false]],'state'=>['allocations'=>array_map(static fn(array $a):array=>['P1',$a[0],$a[1]],$out['allocations']),'billing'=>$out['header'],'items'=>$out['items'],'stored_selection'=>$out['stored_selection']]];$comparison=s02bStrictParityCompare($record($old),$record($new));}
  saCheck($old===$new && $comparison['unmapped']===0,'PARITY '.$source.' item/amount/order/balances/selection identical; existing parity helper: 0 differences');
 }
 $make=static function(array $names)use($db,$tid,$lines):array{$sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$ids=[];foreach($names as $name)$ids[$name]=saSnapshot($db,$bid,$sid,$tid,$lines[$name]);saHeader($db,$bid);return [$sid,$bid,$ids];};
 $reverse=['SA14 nullB two','SA14 nullB one','SA14 nullA two','SA14 nullA one','SA14 tuition two','SA14 tuition one','SA14 early two','SA14 early one'];
 foreach([AllocationSelection::ALL_OUTSTANDING,AllocationSelection::ENROLLMENT_PRIORITY,AllocationSelection::SPECIFIC_ITEMS] as $mode)saCase($db,static function()use($db,$make,$reverse,$mode):void{
  [$sid,$bid,$ids]=$make($reverse);$sel=new AllocationSelection($mode,null,$mode===AllocationSelection::SPECIFIC_ITEMS?array_values($ids):[]);$r=saPost($db,$sid,$bid,'1100.44',$sel);
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 early one','400.11'],['SA14 early two','600.22'],['SA14 tuition one','100.11']],$mode.' uses group priority then group/line/id; schedule tuition receives remaining money');
  saCheck($r->amount==='1100.44' || LedgerMoney::storedToCentavos($r->amount)===110044,$mode.' allocated amount remains exact');
 });
 saCase($db,static function()use($db,$make,$reverse):void{
  [$sid,$bid]=$make($reverse);$r=saPost($db,$sid,$bid,'2500.99',new AllocationSelection(AllocationSelection::ALL_OUTSTANDING));
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 early one','400.11'],['SA14 early two','600.22'],['SA14 tuition one','400.11'],['SA14 tuition two','600.22'],['SA14 nullA one','400.11'],['SA14 nullA two','100.22']],'NULL priorities are last, then stable group id and line order');
 });
 saCase($db,static function()use($db,$tid,$lines,$fees):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);saSnapshot($db,$bid,$sid,$tid,array_replace($lines['SA14 early one'],['allocation_priority'=>1]));saLegacy($db,$bid,$fees[2],'SA14 mixed legacy','600.00');saHeader($db,$bid);
  $r=saPost($db,$sid,$bid,'700.33',new AllocationSelection(AllocationSelection::ALL_OUTSTANDING));
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 mixed legacy','600.00'],['SA14 early one','100.33']],'mixed billing pays legacy first even when snapshot numeric priority is higher');
 });
 $flagResults=[];
 foreach([false,true] as $flag)saCase($db,static function()use($db,$tid,$lines,$fees,$flag,&$flagResults):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);saSnapshot($db,$bid,$sid,$tid,$lines['SA14 early one']);saSnapshot($db,$bid,$sid,$tid,array_replace($lines['SA14 tuition one'],['excluded_from_enrollment_priority'=>$flag]));saLegacy($db,$bid,$fees[1],'SA14 legacy tuition');saHeader($db,$bid);
  saCheck((new PaymentAllocationService($db))->enrollmentPriorityScopeCentavos($bid)===80022,'enrollment minimum scope includes schedule tuition, excludes legacy category 1');
  $r=saPost($db,$sid,$bid,'800.22',new AllocationSelection(AllocationSelection::ENROLLMENT_PRIORITY));$flagResults[]=saAllocations($db,$r->paymentId);
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 early one','400.11'],['SA14 tuition one','400.11']],'TU-1/TU-2 only schedule tuition receives enrollment money after higher priority group');
 });
 saCheck($flagResults[0]===$flagResults[1],'TU-3 equivalent immutable fixtures with different flags allocate identically');
 saCase($db,static function()use($db,$tid,$lines):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$item=saSnapshot($db,$bid,$sid,$tid,$lines['SA14 tuition one']);saHeader($db,$bid);
  $db->prepare("INSERT INTO payments(student_id,billing_id,billing_item_id,allocation_context,transaction_type,payment_method,payment_channel,amount,processing_fee,checkout_total,reference_number,payment_status,gateway_environment,payment_intent_id,payment_date) VALUES(?,?,?,'SPECIFIC_ITEM','Online','Online','QRPh','400.11','0.00','400.11','SA14-TUITION-ONLINE','Pending','live','pi_sa14_tuition',CURDATE())")->execute([$sid,$bid,$item]);
  $r=(new InProcessPaymentLedger($db))->postPayment(new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY,'SA14-TUITION-ONLINE',$sid,$bid,'400.11',40011));
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 tuition one','400.11']],'online SPECIFIC_ITEM Ledger accepts flagged schedule tuition');
 });
 foreach([false,true] as $mixed)foreach([false,true] as $large)saCase($db,static function()use($db,$tid,$lines,$fees,$mixed,$large):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$line=array_replace($lines['SA14 tuition one'],['amount'=>$large?'1200.00':'400.11']);saSnapshot($db,$bid,$sid,$tid,$line);if($mixed)saLegacy($db,$bid,$fees[2],'SA14 minimum legacy','100.00');saHeader($db,$bid);
  $scope=(new PaymentAllocationService($db))->enrollmentPriorityScopeCentavos($bid);$bad=$large?'999.99':'1.00';$caught=false;$before=(int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn();try{saPost($db,$sid,$bid,$bad,new AllocationSelection(AllocationSelection::ENROLLMENT_PRIORITY));}catch(LedgerPostingException $e){$caught=$e->errorCode==='BELOW_ENROLLMENT_MINIMUM';}
  saCheck($caught && (int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===$before,'enrollment minimum refuses before posting: '.($mixed?'mixed':'schedule').' / '.($large?'at least 1000':'exact lower scope'));
  $amount=$large?'1000.00':LedgerMoney::fromCentavos($scope);$r=saPost($db,$sid,$bid,$amount,new AllocationSelection(AllocationSelection::ENROLLMENT_PRIORITY));
  saCheck($r->amount===$amount,'enrollment minimum accepts correct amount: '.($mixed?'mixed':'schedule').' / '.($large?'1000':'exact balance'));
 });
 saCase($db,static function()use($db,$tid,$lines,$fees):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);saLegacy($db,$bid,$fees[2],'SA14 category legacy','100.00');saSnapshot($db,$bid,$sid,$tid,$lines['SA14 early one']);saHeader($db,$bid);$r=saPost($db,$sid,$bid,'100.00',new AllocationSelection(AllocationSelection::LEGACY_CATEGORY,2));
  saCheck(saAllocations($db,$r->paymentId)===[['SA14 category legacy','100.00']],'legacy category payment never matches a schedule group');
  $refused=false;try{saPost($db,$sid,$bid,'1.00',new AllocationSelection(AllocationSelection::FEE_GROUP,1));}catch(LedgerPostingException $e){$refused=$e->errorCode==='SELECTION_NOT_SUPPORTED';}saCheck($refused,'FEE_GROUP remains SELECTION_NOT_SUPPORTED');
 });
 saCase($db,static function()use($db,$make,$reverse,$fees):void{
  [$sid,$bid]=$make($reverse);saLegacy($db,$bid,$fees[2],'SA14 display A1');saLegacy($db,$bid,$fees[3],'SA14 display B1');saLegacy($db,$bid,$fees[2],'SA14 display A2');saHeader($db,$bid);
  $src=(string)file_get_contents(ROOT_PATH.'/modules/payment/api/fetch_collection_billing.php');preg_match('/\$stmtItems = \$pdo->prepare\("(.*?)"\);/s',$src,$match);
  $sql=str_replace(['{$categoryIdSql}','{$itemOrderSql}','{$itemEligibilitySql}'],[PublishedBillingCategoryMap::sql(),PaymentAllocationService::billingItemOrderSql(),PaymentAllocationService::billingItemEligibilitySql()],$match[1]);$q=$db->prepare($sql);$q->execute([':billing_id'=>$bid]);$visible=$q->fetchAll();
  $method=new ReflectionMethod(PaymentAllocationService::class,'eligibleItemQuery');$expected=saRows($db,$method->invoke(new PaymentAllocationService($db),'GENERAL_PRIORITY',$bid,null,'Walk-in','',[]));
  // Execute only the trusted endpoint's pure grouping block, avoiding Registrar/auth/network entry points.
  $items=$visible;$start=strpos($src,'$breakdownCentavos = 0;');$end=strpos($src,'// Consistency Check',$start);eval(substr($src,$start,$end-$start));$display=[];foreach($orderedBreakdown as $section)foreach($section['fees'] as $fee)$display[]=$fee['billing_item_id'];
  saCheck(array_column($visible,'billing_item_id')===array_column($expected,'billing_item_id') && $display===array_column($visible,'billing_item_id') && $breakdownCentavos===LedgerMoney::storedToCentavos($db->query('SELECT remaining_balance FROM billing WHERE billing_id='.$bid)->fetchColumn()),'actual Cashier fetch and display order equal allocation order, including interleaved legacy ties');
  $schedule=array_values(array_filter($visible,static fn(array $r):bool=>$r['category_id']===null));
  saCheck(count($visible)===11 && count($schedule)===8,'FT-1 every schedule item is visible with NULL category, never category 1');
  saCheck(array_filter($schedule,static fn(array $r):bool=>$r['fee_catalog_group_id']===null)===[] && count(array_filter($visible,static fn(array $r):bool=>(int)$r['is_tuition_group']===1))===2,'Cashier returns snapshot group identity and display-only tuition marker');
  $null=saLegacy($db,$bid,$fees[0],'R1 hidden Cashier legacy NULL');saHeader($db,$bid);$q->execute([':billing_id'=>$bid]);$filtered=$q->fetchAll();
  saCheck(count($filtered)===11 && !in_array($null,array_map('intval',array_column($filtered,'billing_item_id')),true) && count(array_filter($filtered,static fn(array $r):bool=>$r['category_id']===null))===8,'R1 actual Cashier fetch hides legacy NULL, keeps every schedule NULL-category item');
 });
 $p=proc_open([(getenv('FS_T14_NODE')?:'node'),__DIR__.'/helpers/cashier-category-options-check.js',ROOT_PATH.'/modules/payment/assets/js/payment-collection.js'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);saCheck($rc===0 && str_contains($out,'PASS:'),'DOM-free check: actual dropdown has no NULL/schedule category option');
 // Non-_test synthetic name proves the temporary writer database gate is gone, without production access.
 $sid=saStudent($db);$context=['student_id'=>$sid,'student_number'=>'SA14-WRITER','full_name'=>'Synthetic','academic_year'=>'2609-2610','semester'=>'1st','program_code'=>'SA14','year_level'=>'1','financially_eligible'=>true,'eligibility_source'=>'synthetic','metadata'=>['program_code_canonical'=>true]];
 putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');$writer=new PublishedScheduleBillingWriter($db,PublishedBillingTermResolver::fromPdo($db));$generated=$writer->generate($tid,$context,990814);saCheck($generated['added_item_count']===6,'writer works on allowlisted non-_test scratch name, tuition still skipped until units');
 putenv('APP_ENV=production');$closed=false;try{$writer->preview($tid,$context);}catch(PublishedBillingException $e){$closed=$e->errorCode==='ACADEMIC_CONTEXT_UNAVAILABLE';}saCheck($closed,'production context provider remains fail closed');putenv('APP_ENV=test');
 require_once __DIR__.'/helpers/snapshot-allocation-races.php';saMixedRaceChecks($db,$fx,$dir,$files);
}finally{if($db->inTransaction())$db->rollBack();pbDropTestDatabase($db,'fs_t14_allocation_scratch');foreach($files as $file)if(is_file($file))unlink($file);rmdir($dir);}
echo "PASS: $saChecks FS-T14 snapshot allocation checks.\n";
