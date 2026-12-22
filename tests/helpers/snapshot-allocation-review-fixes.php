<?php
declare(strict_types=1);

/** Native FTR14-A cases; the independent saOracle query text is deliberately unchanged. */
function saReviewFixChecks(PDO $db,array $fx,string $base,string $dir,array &$files):void {
 $tid=$fx['term'];$fees=$fx['fees'];
 saCase($db,static function()use($db,$tid,$fees):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);
  $null=saLegacy($db,$bid,$fees[0],'R1 NULL first');$valid=saLegacy($db,$bid,$fees[2],'R1 classified second');saHeader($db,$bid);
  $service=new PaymentAllocationService($db);$method=new ReflectionMethod($service,'eligibleItemQuery');
  foreach([['GENERAL_PRIORITY',null,'Walk-in',[]],['SPECIFIC_ITEMS',null,'Walk-in',[$null,$valid]],['ENROLLMENT_PRIORITY',null,'Walk-in',[]],['SPECIFIC_ITEM',$null,'Online',[]],['SPECIFIC_ITEM',$valid,'Online',[]]] as [$scope,$target,$type,$ids]){
   $old=saRows($db,saOracle($scope,$bid,$target,$type,$ids));$new=saRows($db,$method->invoke($service,$scope,$bid,$target,$type,' FOR UPDATE',$ids));
   $expected=$target===$null?[]:[$valid];
   saCheck($old===$new && array_map('intval',array_column($new,'billing_item_id'))===$expected,'R1 PARITY NULL legacy excluded: '.$scope.' / '.$type.' / '.($target===$null?'NULL':'classified'));
  }
  saCheck($service->enrollmentPriorityScopeCentavos($bid)===100000,'R1 enrollment minimum scope excludes NULL legacy exactly');
 });
 foreach(['CASHIER','GATEWAY','CONCERN'] as $source){
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);
  saLegacy($db,$bid,$fees[0],'R1 NULL first');saLegacy($db,$bid,$fees[2],'R1 classified second');saHeader($db,$bid);
  $input=['database'=>'fs_t14_allocation_scratch','student'=>$sid,'billing'=>$bid,'amount'=>'100.00','key'=>'OR-1996-000001'];
  if($source==='GATEWAY'){$input['key']='R1-GATEWAY';$db->prepare("INSERT INTO payments(student_id,billing_id,allocation_context,transaction_type,payment_method,payment_channel,amount,processing_fee,checkout_total,reference_number,payment_status,gateway_environment,payment_intent_id,payment_date) VALUES(?,?,'ENROLLMENT_PRIORITY','Online','Online','QRPh','100.00','0.00','100.00',?,'Pending','live','pi_r1_synthetic',CURDATE())")->execute([$sid,$bid,$input['key']]);}
  if($source==='CONCERN'){$db->prepare("INSERT INTO payment_concerns(student_id,receipt_path,verification_status,ocr_status,remarks) VALUES(?,'R1/fixture.png','Pending','Completed','Synthetic')")->execute([$sid]);$input['concern']=(int)$db->lastInsertId();$input['key']='R1-BANK';}
  [$old,$new]=saReviewRecords($input,$source,$base,$dir,$files);
  saCheck($old['ok'] && $new['ok'],'R1 PARITY '.$source.' actual old/new Ledger posts');
  if($source==='CONCERN'){$record=static fn(array $out):array=>['scenarios'=>['post'=>['ok'=>$out['ok']]],'groups'=>['post'=>$out],'initial'=>['post'=>[]]];$comparison=s02cConcernParityCompare($record($old),$record($new));}
  else{$record=static fn(array $out):array=>['scenarios'=>['post'=>['ok'=>$out['ok'],'payment'=>'P1','replay'=>false]],'state'=>['allocations'=>array_map(static fn(array $a):array=>['P1',$a[0],$a[1]],$out['allocations']),'billing'=>$out['header'],'items'=>$out['items'],'stored_selection'=>$out['stored_selection']]];$comparison=s02bStrictParityCompare($record($old),$record($new));}
  saCheck($old===$new && $comparison['unmapped']===0,'R1 PARITY '.$source.' exact allocations/order/balances/selection; 0 unmapped differences');
  saCheck($new['allocations']===[['R1 classified second','100.00']] && $new['items'][0]['paid_amount']==='0.00','R1 '.$source.' partial money goes only to item 2');
 }
 // Use the several-item path: the existing one-item Ledger selection maps to SPECIFIC_ITEM, unchanged.
 {
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$null=saLegacy($db,$bid,$fees[0],'R1 refusal NULL');$valid=saLegacy($db,$bid,$fees[2],'R1 refusal classified');saHeader($db,$bid);
  $input=['database'=>'fs_t14_allocation_scratch','student'=>$sid,'billing'=>$bid,'amount'=>'100.00','key'=>'OR-1996-000002','selection'=>AllocationSelection::SPECIFIC_ITEMS,'items'=>[$null,$valid],'inspect_refusal'=>true];
  [$old,$new]=saReviewRecords($input,'CASHIER',$base,$dir,$files);
  saCheck(!$old['ok'] && !$new['ok'] && $old===$new && $new['exception_class']===RuntimeException::class && $new['exception_message']==='One or more selected billing items are not payable for this billing.','R1 PARITY SPECIFIC_ITEMS NULL + classified: exact oracle exception/message');
  saCheck($new['verified_payments']===0 && $new['allocations']===0 && $new['selections']===0,'R1 invalid list refuses everything; no partial payment/allocation/selection');
 }
 saCase($db,static function()use($db,$tid,$fees,$fx):void{
  $sid=saStudent($db);$bid=saBilling($db,$sid,$tid);$null=saLegacy($db,$bid,$fees[0],'R1 mixed NULL');saLegacy($db,$bid,$fees[2],'R1 mixed classified','100.00');
  saSnapshot($db,$bid,$sid,$tid,$fx['lines']['SA14 early one']);saSnapshot($db,$bid,$sid,$tid,$fx['lines']['SA14 tuition one']);saHeader($db,$bid);
  $r=saPost($db,$sid,$bid,'600.22',new AllocationSelection(AllocationSelection::ALL_OUTSTANDING));
  saCheck(saAllocations($db,$r->paymentId)===[['R1 mixed classified','100.00'],['SA14 early one','400.11'],['SA14 tuition one','100.11']] && $db->query('SELECT paid_amount FROM billing_items WHERE billing_item_id='.$null)->fetchColumn()==='0.00','R1 mixed pays classified legacy then schedule NULL-category rows; legacy NULL untouched');
 });
}

/** Run the identical committed synthetic fixture against both actual code roots, rolled back in each child. */
function saReviewRecords(array $input,string $source,string $base,string $dir,array &$files):array {
 $path=$dir.'/R1-'.count($files).'.json';$files[]=$path;file_put_contents($path,json_encode($input,JSON_THROW_ON_ERROR));$records=[];
 foreach([$base,ROOT_PATH] as $root)$records[]=saChild([PHP_BINARY,__DIR__.'/snapshot-allocation-worker.php','--input='.$path,'--source='.$source,'--code-root='.$root]);
 return $records;
}
