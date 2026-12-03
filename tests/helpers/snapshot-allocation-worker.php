<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$args=getopt('',['input:','source:','code-root:','ready:','go:','timeout:','commit']);
$current=dirname(__DIR__,2);$root=realpath((string)($args['code-root']??$current));
$allowed=array_filter([realpath($current),realpath((string)getenv('FS_T14_BASELINE_ROOT'))]);
if($root===false || !in_array($root,$allowed,true))throw new RuntimeException('REFUSED: unknown code root');
require_once $root.'/modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once $root.'/modules/payment/includes/PaymentSafeError.php';
require_once __DIR__.'/academic-term-test-db.php';
$fx=json_decode((string)file_get_contents($args['input']),true,512,JSON_THROW_ON_ERROR);
if(($fx['database']??'')!=='fs_t14_allocation_scratch')throw new RuntimeException('REFUSED: wrong synthetic database');
$s=academicTestServer();$pdo=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=fs_t14_allocation_scratch;charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions());academicTestApplySession($pdo);
$pdo->exec('SET SESSION innodb_lock_wait_timeout='.max(1,min(10,(int)($args['timeout']??10))));
if(isset($args['ready'])){
 file_put_contents($args['ready'],(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());$end=microtime(true)+20;
 while(!is_file($args['go'])){if(microtime(true)>$end)throw new RuntimeException('Barrier timeout');usleep(10000);}
}
$source=(string)($args['source']??'CASHIER');$amount=$fx['amount'];
try{
 $pdo->beginTransaction();(new PaymentAllocationService($pdo))->lockBillingForPosting((int)$fx['billing']);
 if($source==='CASHIER')$command=new PostPaymentCommand($source,$fx['key'],(int)$fx['student'],(int)$fx['billing'],$amount,null,990814,new AllocationSelection($fx['selection']??AllocationSelection::ALL_OUTSTANDING,null,$fx['items']??[]),new CashierTender($amount));
 elseif($source==='GATEWAY')$command=new PostPaymentCommand($source,$fx['key'],(int)$fx['student'],(int)$fx['billing'],$amount,LedgerMoney::toCentavos($amount));
 elseif($source==='CONCERN')$command=new PostPaymentCommand($source,'concern:'.$fx['concern'],(int)$fx['student'],(int)$fx['billing'],$amount,null,990814,new AllocationSelection(AllocationSelection::ALL_OUTSTANDING),null,null,new ConcernEvidence((int)$fx['concern'],$fx['key'],'2026-12-03',ConcernEvidence::CHANNEL_BANK_TRANSFER));
 else throw new RuntimeException('REFUSED: unsupported test source');
 $r=(new InProcessPaymentLedger($pdo))->postPayment($command);
 $q=$pdo->prepare('SELECT bi.fee_name,pa.allocated_amount FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE pa.payment_id=? ORDER BY pa.allocation_id');$q->execute([$r->paymentId]);
 $allocations=$q->fetchAll(PDO::FETCH_NUM);
 $q=$pdo->prepare('SELECT total_amount,remaining_balance,billing_status FROM billing WHERE billing_id=?');$q->execute([$fx['billing']]);$header=$q->fetch(PDO::FETCH_ASSOC);
 $q=$pdo->prepare('SELECT fee_name,paid_amount,remaining_amount,status FROM billing_items WHERE billing_id=? ORDER BY billing_item_id');$q->execute([$fx['billing']]);
 $out=['ok'=>true,'allocations'=>$allocations,'header'=>$header,'items'=>$q->fetchAll(PDO::FETCH_ASSOC)];
 $q=$pdo->prepare('SELECT posting_source,selection_type,category_id,fee_catalog_group_id FROM payment_allocation_selections WHERE payment_id=?');$q->execute([$r->paymentId]);$out['stored_selection']=$q->fetch(PDO::FETCH_ASSOC);
 if(isset($args['commit']))$pdo->commit();else $pdo->rollBack();
}catch(Throwable $e){
 if($pdo->inTransaction())$pdo->rollBack();$safe=PaymentSafeError::forUser($e,'fs-t14-synthetic-test');
 $out=['ok'=>false,'status'=>PaymentSafeError::isConcurrencyConflict($e)?409:422,'message'=>$safe['message']];
 if($fx['inspect_refusal']??false){
  $q=$pdo->prepare('SELECT COUNT(*) FROM payments WHERE billing_id=? AND payment_status=\'Verified\'');$q->execute([$fx['billing']]);
  $out['exception_class']=get_class($e);$out['exception_message']=$e->getMessage();$out['verified_payments']=(int)$q->fetchColumn();
  $q=$pdo->prepare('SELECT COUNT(*) FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE bi.billing_id=?');$q->execute([$fx['billing']]);$out['allocations']=(int)$q->fetchColumn();
  $q=$pdo->prepare('SELECT COUNT(*) FROM payment_allocation_selections s JOIN payments p ON p.payment_id=s.payment_id WHERE p.billing_id=?');$q->execute([$fx['billing']]);$out['selections']=(int)$q->fetchColumn();
 }
}
echo json_encode($out,JSON_THROW_ON_ERROR).PHP_EOL;
