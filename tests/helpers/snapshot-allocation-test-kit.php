<?php
declare(strict_types=1);
require_once __DIR__.'/published-billing-test-db.php';
require_once ROOT_PATH.'/modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once ROOT_PATH.'/modules/payment/includes/FeeSchedulePublishedReader.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/PublishedBillingCategoryMap.php';
require_once ROOT_PATH.'/modules/payment/includes/PaymentSafeError.php';
require_once __DIR__.'/cashier-parity-compare.php';
require_once __DIR__.'/concern-parity-compare.php';

function saCheck(bool $ok,string $label):void { global $saChecks;$saChecks++;echo ($ok?'PASS: ':'FAIL: ').$label.PHP_EOL;if(!$ok)throw new RuntimeException($label); }
function saCase(PDO $db,callable $fn):void { $db->beginTransaction();try{$fn();}finally{if($db->inTransaction())$db->rollBack();} }
function saStudent(PDO $db):int {
 static $i=0;$i++;$db->prepare("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(?,?,?,'IGNORE','4','Enrolled')")->execute([9991400+$i,'SA14-TEST-'.$i,'SA14 synthetic '.$i]);return (int)$db->lastInsertId();
}
function saBilling(PDO $db,int $student,int $term):int {
 $db->prepare("INSERT INTO billing(student_id,academic_year,semester,academic_term_id,billing_type,total_amount,remaining_balance) VALUES(?,'2609-2610','1st',?,'Enrollment','0.00','0.00')")->execute([$student,$term]);return (int)$db->lastInsertId();
}
function saSnapshot(PDO $db,int $bill,int $student,int $term,array $line,string $source='Enrollment'):int {
 $db->prepare("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,remaining_amount,source_context,fee_group_version_id,fee_breakdown_line_id,billing_student_id,billing_academic_term_id,category_code_snapshot,fee_catalog_group_id_snapshot,group_name_snapshot,behavior_snapshot,allocation_priority_snapshot,line_order_snapshot,excluded_from_enrollment_priority_snapshot) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
 ->execute([$bill,$line['fee_id'],$line['breakdown_name'],$line['amount'],$line['amount'],$source,$line['fee_group_version_id'],$line['fee_breakdown_line_id'],$student,$term,$line['category_code'],$line['fee_catalog_group_id'],$line['group_name'],$line['behavior'],$line['allocation_priority'],$line['line_order'],$line['excluded_from_enrollment_priority']?1:0]);return (int)$db->lastInsertId();
}
function saLegacy(PDO $db,int $bill,int $fee,string $name,string $amount='1000.00',string $paid='0.00',string $source='Enrollment'):int {
 $db->prepare('INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,source_context) VALUES(?,?,?,?,?,?,?)')->execute([$bill,$fee,$name,$amount,$paid,$amount,$source]);return (int)$db->lastInsertId();
}
function saHeader(PDO $db,int $bill):void {
 $q=$db->prepare('SELECT amount,paid_amount FROM billing_items WHERE billing_id=?');$q->execute([$bill]);$gross=0;$paid=0;
 foreach($q->fetchAll() as $row){$gross+=LedgerMoney::storedToCentavos($row['amount']);$paid+=LedgerMoney::storedToCentavos($row['paid_amount']);}
 $db->prepare('UPDATE billing SET total_amount=?,remaining_balance=?,billing_status=? WHERE billing_id=?')->execute([LedgerMoney::fromCentavos($gross),LedgerMoney::fromCentavos(max(0,$gross-$paid)),$paid===$gross?'Paid':($paid>0?'Partial':'Unpaid'),$bill]);
}
function saPost(PDO $db,int $student,int $bill,string $amount,AllocationSelection $selection):LedgerPostingResult {
 static $i=0;$i++;return (new InProcessPaymentLedger($db))->postPayment(new PostPaymentCommand(PostPaymentCommand::SOURCE_CASHIER,'OR-1994-'.str_pad((string)$i,6,'0',STR_PAD_LEFT),$student,$bill,$amount,null,990814,$selection,new CashierTender($amount)));
}
function saAllocations(PDO $db,int $payment):array {
 $q=$db->prepare('SELECT bi.fee_name,pa.allocated_amount FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE pa.payment_id=? ORDER BY pa.allocation_id');$q->execute([$payment]);return $q->fetchAll(PDO::FETCH_NUM);
}
function saFixture(PDO $db):array {
 $kit=new ScheduleKit($db);$year=$kit->year('2609-2610');$term=$kit->term($year,'1st','SA14 synthetic term','2609-08-01','2609-12-20');$tid=(int)$term['academic_term_id'];$kit->open($tid);
 $groups=[];foreach(['tuition','early','nullA','nullB'] as $label){$groups[$label]=$kit->catalogue->createGroup(ScheduleKit::cid(),['category_code'=>$label==='tuition'?'ACADEMIC':'NON_ACADEMIC','group_name'=>'SA14 '.$label,'excluded_from_enrollment_priority'=>$label==='tuition','billing_basis'=>$label==='tuition'?'PER_UNIT':'FIXED','reason'=>'Synthetic snapshot fixture'],$kit->admin)['result'];}
 $kit->catalogue->setGroupPriorities(ScheduleKit::cid(),['priorities'=>[['fee_catalog_group_id'=>$groups['tuition']['fee_catalog_group_id'],'allocation_priority'=>20],['fee_catalog_group_id'=>$groups['early']['fee_catalog_group_id'],'allocation_priority'=>10]],'reason'=>'Synthetic order'],$kit->admin);
 foreach($groups as $label=>$g){$lines=[];foreach(['one'=>'400.11','two'=>'600.22'] as $name=>$amount){$id=$kit->breakdown((int)$g['fee_catalog_group_id'],'SA14 '.$label.' '.$name);$lines[]=['fee_id'=>$id,'amount'=>$amount,'behavior'=>'Standard','programs'=>null,'year_levels'=>null];}
  $r=$kit->post('create_draft',['data'=>['academic_term_id'=>$tid,'fee_catalog_group_id'=>$g['fee_catalog_group_id'],'reason'=>'Synthetic allocation fixture','all_programs'=>true,'programs'=>[],'all_year_levels'=>true,'year_levels'=>[],'lines'=>$lines]]);if($r['status']!==200)throw new RuntimeException('Synthetic draft refused');$v=$r['body']['data'];$r=$kit->post('activate',['fee_group_version_id'=>$v['fee_group_version_id'],'data'=>['row_version'=>$v['row_version'],'confirm'=>true]]);if($r['status']!==200)throw new RuntimeException('Synthetic activation refused');
 }
 $all=[];foreach((new FeeSchedulePublishedReader($db))->publishedSchedule($tid)['groups'] as $g)foreach($g['lines'] as $line)$all[$line['breakdown_name']]=$line+array_intersect_key($g,array_flip(['fee_group_version_id','category_code','fee_catalog_group_id','group_name','allocation_priority','excluded_from_enrollment_priority']));
 $db->exec("INSERT INTO fee_categories(category_id,category_name,priority_order,status) VALUES(1,'Tuition',1,'Active'),(2,'SA14 legacy A',5,'Active'),(3,'SA14 legacy B',5,'Active'),(4,'SA14 legacy C',2,'Active')");
 $fees=[];foreach([null,1,2,3,4] as $category){$db->prepare("INSERT INTO fees(fee_name,category_id,default_amount,is_required,status) VALUES(?,?,'1000.00',0,'Active')")->execute(['SA14 legacy '.($category??'NULL'),$category]);$fees[$category??0]=(int)$db->lastInsertId();}
 return ['term'=>$tid,'lines'=>$all,'fees'=>$fees];
}

/** Literal ee62c68 SQL oracle: retain its old category joins/order/filters, independently of the new builder. */
function saOracle(string $context,int $bill,?int $target,string $type,array $ids=[]):array {
 $params=[':billing_id'=>$bill];$joins='FROM billing_items bi JOIN fees f ON bi.fee_id = f.fee_id JOIN fee_categories fc ON f.category_id = fc.category_id';
 if($context==='SPECIFIC_ITEMS'){$marks=[];foreach($ids as $i=>$id){$marks[]=":item_$i";$params[":item_$i"]=$id;}return ["SELECT bi.billing_item_id, bi.remaining_amount $joins WHERE bi.billing_id = :billing_id AND bi.billing_item_id IN (".implode(', ',$marks).") AND bi.status != 'Paid' AND bi.remaining_amount > 0 ORDER BY fc.priority_order, bi.billing_item_id FOR UPDATE",$params];}
 if($context==='GENERAL_PRIORITY')return ["SELECT bi.billing_item_id, bi.remaining_amount $joins WHERE bi.billing_id = :billing_id AND bi.status != 'Paid' AND bi.remaining_amount > 0 ORDER BY fc.priority_order, bi.billing_item_id FOR UPDATE",$params];
 if($context==='ENROLLMENT_PRIORITY')return ["SELECT bi.billing_item_id, bi.remaining_amount $joins WHERE bi.billing_id = :billing_id AND bi.source_context IN ('Enrollment Assessment', 'Enrollment') AND bi.status != 'Paid' AND bi.remaining_amount > 0 AND fc.category_id != :tuition_category_id ORDER BY fc.priority_order, bi.billing_item_id FOR UPDATE",$params+[':tuition_category_id'=>1]];
 $joins='FROM billing_items bi JOIN fees f ON bi.fee_id = f.fee_id';$params[':target_id']=$target;
 if($context==='SPECIFIC_ITEM'){$filter=$type==='Online'?' AND f.category_id IS NOT NULL AND f.category_id != :tuition_category_id':'';if($type==='Online')$params[':tuition_category_id']=1;return ["SELECT bi.billing_item_id, bi.remaining_amount $joins WHERE bi.billing_id = :billing_id AND bi.billing_item_id = :target_id AND bi.status != 'Paid' AND bi.remaining_amount > 0$filter FOR UPDATE",$params];}
 return ["SELECT bi.billing_item_id, bi.remaining_amount $joins WHERE bi.billing_id = :billing_id AND f.category_id = :target_id AND bi.status != 'Paid' AND bi.remaining_amount > 0 ORDER BY bi.billing_item_id FOR UPDATE",$params];
}
function saRows(PDO $db,array $query):array {$q=$db->prepare($query[0]);$q->execute($query[1]);return $q->fetchAll(PDO::FETCH_ASSOC);}
function saChild(array $command):array {
 $p=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,getenv(),['bypass_shell'=>true]);if(!is_resource($p))throw new RuntimeException('Worker could not start');$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);if($rc!==0)throw new RuntimeException('Test worker failed: '.$err);return json_decode(trim($out),true,512,JSON_THROW_ON_ERROR);
}
