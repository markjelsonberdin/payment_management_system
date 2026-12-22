<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n";exit(77);}
require_once __DIR__.'/helpers/ready-billing-test-kit.php';
require_once __DIR__.'/helpers/ledger-posting-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingFactory.php';
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');
$db='ready_billing_workflow_test';$pdo=pbCloneTestDatabase('pms_payment_db_test',$db);$path=tempnam(sys_get_temp_dir(),'ready-intake-');
try{
    rbApply($pdo,$db);$f=pbCommittedFixture($pdo);$term=$f['term'];$k=new ScheduleKit($pdo);$rows=[];
    foreach(['freshman','transferee',null,'freshman',null,'freshman']as$i=>$a)$rows[]=rbStudent($pdo,$i+1,'TYPE','1',$a);
    $history=$pdo->prepare("INSERT INTO billing(student_id,billing_type,academic_year,semester,total_amount,discount_amount,remaining_balance,billing_status) VALUES(?,'Assessment',?,?,'10.00','0.00',?,'Unpaid')");
    $history->execute([$rows[3]['student_id'],'2608-2609','2nd','10.00']);
    $history->execute([$rows[4]['student_id'],'2608-2609','1st','10.00']);
    $history->execute([$rows[5]['student_id'],'2608-2609','Summer','10.00']);
    rbFixtureWrite($path,$term,$rows);putenv('PAYMENT_READY_BILLING_FIXTURE_FILE='.$path);$session=[];$service=ReadyBillingFactory::service($pdo,$session,'intake-session');$actor=990801;$manager=990802;$cid=ScheduleKit::cid();
    $list=$service->read->students($term);
    rbCheck(array_column($list,'type')===['New','Transferee','New','Continuing','Returning','New'],'first regular semester: four types with Summer excluded');
    rbCheck($list[2]['type_label']==='New (type not given)','missing admission first term fallback');
    rbCheck($list[3]['earlier_balance']&&$list[4]['earlier_balance'],'earlier debt information tag');
    $p=$service->preview($term,['tab'=>'Continuing','all'=>true],$actor);rbCheck($p['total']===1&&$p['students'][0]['preview']['amount']==='15.55','earlier debt does not block fees');
    // Group pagination never defines financial scope. Search and joined filters are server-owned.
    for($i=10;$i<35;$i++)$rows[]=rbStudent($pdo,$i,'COURSE'.$i);
    $rows[6]['joined_at']='2026-12-03 09:00:00';rbFixtureWrite($path,$term,$rows);
    $page1=$service->workspace($term);$page2=$service->workspace($term,'All',2);
    rbCheck(count($page1['groups'])===20&&count($page2['groups'])===6,'listing paginates groups');
    $last=$page2['groups'][5]['key'];$p=$service->preview($term,['tab'=>'All','groups'=>[$last]],$actor);
    rbCheck($p['total']===6,'selection from another page uses server scope, not current viewport');
    $p=$service->preview($term,['tab'=>'All','all'=>true],$actor);rbCheck($p['total']===31,'Generate all includes both pages');
    $p=$service->preview($term,['tab'=>'All','all'=>true,'search'=>'COURSE10'], $actor);rbCheck($p['total']===1&&$p['students'][0]['student']['program_code']==='COURSE10','search selector captured server-side');
    $p=$service->preview($term,['tab'=>'All','all'=>true,'joined_since'=>'2026-12-04T08:00'],$actor);rbCheck($p['total']===30,'joined-since includes time and excludes older intake');
    $p=$service->preview($term,['tab'=>'All','all'=>true],$actor);$before=[rbFinancialDigest($pdo),rbWorkflowDigest($pdo)];$rows[]=rbStudent($pdo,50,'NEWCOHORT');rbFixtureWrite($path,$term,$rows);
    rbCheck(rbRefuses(fn()=>$service->confirm($p['ticket'],[],$actor,$cid),'PREVIEW_CHANGED'),'new source member after preview requires fresh cohort approval');
    rbCheck([rbFinancialDigest($pdo),rbWorkflowDigest($pdo)]===$before,'changed scope refuses before workflow/financial writes');
    $p=$service->preview($term,['tab'=>'All','all'=>true],$actor);$contents=(string)file_get_contents($path);file_put_contents($path,'unavailable');
    rbCheck(rbRefuses(fn()=>$service->confirm($p['ticket'],[],$actor,$cid),'ACADEMIC_SOURCE_UNAVAILABLE'),'global source failure refuses entire confirm');file_put_contents($path,$contents);
    // New active fee: stale preview cannot silently increase the Officer's amount.
    $p=$service->preview($term,['tab'=>'All','groups'=>['NEWCOHORT:1']],$actor);$group=$k->group('Midterm exact cents');$gid=(int)$group['fee_catalog_group_id'];$fee=$k->breakdown($gid,'Midterm exact cents');
    rbPublish($k,$term,$gid,[['fee_id'=>$fee,'amount'=>'7.89','behavior'=>'Standard','programs'=>null,'year_levels'=>null]]);
    rbCheck(rbRefuses(fn()=>$service->confirm($p['ticket'],[],$actor,$cid),'PREVIEW_CHANGED'),'changed active schedule requires repreview');
    $p=$service->preview($term,['tab'=>'All','groups'=>['NEWCOHORT:1']],$actor);rbCheck($p['students'][0]['preview']['amount']==='23.44','refreshed amount is exact published sum');$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);
    // Change a source value after confirmation, before the writer's financial boundary.
    $rows[count($rows)-1]['program_code']='SHIFTED';rbFixtureWrite($path,$term,$rows);$financial=rbFinancialDigest($pdo);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);
    rbCheck($d['counts']['NeedsAttention']===1&&rbFinancialDigest($pdo)===$financial,'writer-boundary source revalidation refuses unseen context');
    $p=$service->preview($term,['tab'=>'All','all'=>true,'operation'=>'Reprocess'],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);rbCheck($d['counts']['Billed']===1,'fresh corrected context reprocess');
    $sid=end($rows)['student_id'];$bid=(int)$pdo->query('SELECT billing_id FROM billing WHERE student_id='.$sid.' AND academic_term_id='.$term)->fetchColumn();
    // Exercise the Ready participant with real nonempty allocation history, not an empty comparison.
    $payment=ledgerKitPendingPayment($pdo,$sid,$bid,'5.00','5.00','test','QRPh','Verified');
    $item=(int)$pdo->query('SELECT billing_item_id FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id LIMIT 1')->fetchColumn();
    $pdo->prepare('INSERT INTO payment_allocations(payment_id,billing_item_id,allocated_amount) VALUES(?,?,?)')->execute([$payment['payment_id'],$item,'5.00']);
    $original=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();$allocations=$pdo->query('SELECT * FROM payment_allocations')->fetchAll();
    rbCheck(count($allocations)===1&&$original[0]['paid_amount']==='5.00','midterm fixture has a posted allocation and partially paid item');
    $another=$k->breakdown($gid,'New midterm obligation');rbPublish($k,$term,$gid,[['fee_id'=>$fee,'amount'=>'99.99','behavior'=>'Standard','programs'=>null,'year_levels'=>null],['fee_id'=>$another,'amount'=>'1.01','behavior'=>'Standard','programs'=>null,'year_levels'=>null]]);
    $p=$service->preview($term,['tab'=>'All','students'=>[$sid],'operation'=>'AddMissing'],$actor);rbCheck($p['students'][0]['preview']['amount']==='1.01','midterm preview only missing identity, never reprices existing fee');$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);
    $now=$pdo->query('SELECT * FROM billing_items WHERE billing_id='.$bid.' ORDER BY billing_item_id')->fetchAll();
    rbCheck($d['counts']['Billed']===1&&array_slice($now,0,count($original))===$original,'midterm original snapshots/amounts/paid values byte equal');
    rbCheck($pdo->query('SELECT * FROM payment_allocations')->fetchAll()===$allocations,'midterm allocation history untouched');
    rbCheck($pdo->query('SELECT total_amount FROM billing WHERE billing_id='.$bid)->fetchColumn()==='24.45','midterm header reconciles exact old + new items');
    rbCheck($pdo->query('SELECT remaining_balance FROM billing WHERE billing_id='.$bid)->fetchColumn()==='19.45','midterm header preserves the prior five-peso payment');
    // Participant must be bound to the exact writer PDO, never a second audit connection.
    $s=academicTestServer();$other=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=$db;charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions());academicTestApplySession($other);
    $participant=new ReadyBillingParticipant(new ReadyBillingRepository($other),$service->read,[],[],1,$actor,$cid);$writer=new PublishedScheduleBillingWriter($pdo,PublishedBillingTermResolver::fromPdo($pdo));
    rbCheck(rbRefuses(fn()=>$writer->generateReadyRun($term,$f['context'],$actor,$cid,$participant),'WORKFLOW_CONNECTION_INVALID'),'participant rejects another PDO before financial work');
    // Closed term refusal is global and leaves financial/workflow unchanged.
    $year=(int)$pdo->query('SELECT academic_year_id FROM academic_terms WHERE academic_term_id='.$term)->fetchColumn();
    $second=$k->term($year,'2nd','Ready synthetic second','2610-01-05','2610-05-20');$secondId=(int)$second['academic_term_id'];
    $summer=$k->term($year,'Summer','Ready synthetic Summer','2610-05-21','2610-05-31');$summerId=(int)$summer['academic_term_id'];
    $p=$service->preview($term,['tab'=>'All','groups'=>['COURSE10:1']],$actor);$k->close($term);$before=[rbFinancialDigest($pdo),rbWorkflowDigest($pdo)];
    rbCheck(rbRefuses(fn()=>$service->confirm($p['ticket'],[],$actor,$cid),'TERM_NOT_OPEN'),'closed term after preview refuses confirm');
    rbCheck([rbFinancialDigest($pdo),rbWorkflowDigest($pdo)]===$before,'closed term writes nothing');
    $k->open($secondId);rbPublish($k,$secondId,$gid,[['fee_id'=>$fee,'amount'=>'7.89','behavior'=>'Standard','programs'=>null,'year_levels'=>null]]);
    $history->execute([$rows[0]['student_id'],'2609-2610','1st','10.00']);$history->execute([$rows[1]['student_id'],'2608-2609','Summer','10.00']);rbFixtureWrite($path,$secondId,$rows);
    $types=$service->read->students($secondId);rbCheck($types[0]['type']==='Continuing'&&$types[1]['type']==='Transferee','second semester uses immediately previous 1st, Summer-only history excluded');
    rbCheck($types[3]['type']==='Returning','last academic-year 2nd is no longer immediately previous in second semester');
    $k->close($secondId);$k->open($summerId);
    rbCheck(rbRefuses(fn()=>$service->workspace($summerId),'SUMMER_NOT_BILLED'),'Summer workspace refused');
    rbCheck(rbRefuses(fn()=>$service->preview($summerId,['tab'=>'All','all'=>true],$actor),'SUMMER_NOT_BILLED'),'Summer Generate/AddMissing cannot preview');
    echo 'PASS: '.$GLOBALS['rb_checks']." Ready billing intake/scope/stale/midterm checks.\n";
}finally{if(is_file($path))unlink($path);pbDropTestDatabase($pdo,$db);}
