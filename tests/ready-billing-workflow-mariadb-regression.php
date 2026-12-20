<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n";exit(77);}
require_once __DIR__.'/helpers/ready-billing-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingFactory.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingApiController.php';
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');
$db='ready_billing_workflow_test';$pdo=pbCloneTestDatabase('pms_payment_db_test',$db);$path=tempnam(sys_get_temp_dir(),'ready-synthetic-');
try{
    rbApply($pdo,$db);$f=pbCommittedFixture($pdo);$term=$f['term'];$rows=[];
    for($i=1;$i<=40;$i++)$rows[]=rbStudent($pdo,$i,'PBA',$i===40?null:'1',$i===1?null:'freshman');
    $rows[]=rbStudent($pdo,41,'PBB','2','transferee');
    rbFixtureWrite($path,$term,$rows);putenv('PAYMENT_READY_BILLING_FIXTURE_FILE='.$path);
    $session=[];$service=ReadyBillingFactory::service($pdo,$session,'rb-session-A');$actor=990801;$manager=990802;$cid=ScheduleKit::cid();
    $all=['tab'=>'All','all'=>true,'operation'=>'Generate'];$pba=['tab'=>'New','groups'=>['PBA:1'],'operation'=>'Generate'];
    $workspace=$service->workspace($term);
    rbCheck($workspace['counts']['Waiting']===40&&$workspace['counts']['NeedsAttention']===1,'known bad context is visible, no fabricated zero-price billing');
    rbCheck($workspace['types']['New']===40&&$workspace['types']['Transferee']===1,'New and Transferee intake');
    rbCheck($service->detail($term,'PBA:1')['students'][0]['type_label']==='New (type not given)','missing admission fallback is billable New');
    $before=[rbFinancialDigest($pdo),rbWorkflowDigest($pdo)];$preview=$service->preview($term,$pba,$actor);
    rbCheck(count($preview['students'])===39,'selected-group filter excludes other group and missing-year group');
    rbCheck([rbFinancialDigest($pdo),rbWorkflowDigest($pdo)]===$before,'preview has zero financial or workflow writes');
    rbCheck($preview['students'][0]['preview']['amount']==='15.55','exact published prices, not editable student academic columns');
    rbCheck(rbRefuses(fn()=>$service->preview($term,['tab'=>'Transferee','groups'=>['PBA:1']],$actor),'SCOPE_INVALID'),'other-tab group rejected');
    rbCheck(rbRefuses(fn()=>$service->preview($term,['tab'=>'New','students'=>[$rows[40]['student_id']]],$actor),'SCOPE_INVALID'),'other-tab student rejected');
    rbCheck(rbRefuses(fn()=>$service->preview($term,['tab'=>'All','all'=>true,'amount'=>'0.01'],$actor),'SCOPE_INVALID'),'client price/context fields refused');
    rbCheck(rbRefuses(fn()=>$service->confirm($preview['ticket'],[],990802,$cid),'PREVIEW_EXPIRED'),'ticket actor bound');
    $otherSession=$session;$other=ReadyBillingFactory::service($pdo,$otherSession,'rb-session-B');
    rbCheck(rbRefuses(fn()=>$other->confirm($preview['ticket'],[],$actor,$cid),'PREVIEW_EXPIRED'),'ticket session bound even with copied storage');
    rbCheck(rbRefuses(fn()=>$service->confirm(str_repeat('a',64),[],$actor,$cid),'PREVIEW_EXPIRED'),'ticket tampering refused');
    $session['ready_previews'][$preview['ticket']]['expires']=time()-1;
    rbCheck(rbRefuses(fn()=>$service->confirm($preview['ticket'],[],$actor,$cid),'PREVIEW_EXPIRED'),'15-minute expiry enforced');
    $preview=$service->preview($term,$pba,$actor);
    $hold=[['student_id'=>$rows[0]['student_id'],'reason'=>'  ']];
    rbCheck(rbRefuses(fn()=>$service->confirm($preview['ticket'],$hold,$actor,$cid),'HOLD_REASON_REQUIRED'),'required typed hold reason');
    rbCheck([rbFinancialDigest($pdo),rbWorkflowDigest($pdo)]===$before,'invalid confirmations write nothing');
    $rows[0]['year_level']='2';rbFixtureWrite($path,$term,$rows);
    rbCheck(rbRefuses(fn()=>$service->confirm($preview['ticket'],[],$actor,$cid)),'changed course/year/scope requires repreview');
    $rows[0]['year_level']='1';rbFixtureWrite($path,$term,$rows);
    // Exact AC-20.18: 40 students, one missing year, 39 successes and one durable exception.
    $preview=$service->preview($term,['tab'=>'New','all'=>true,'operation'=>'Generate'],$actor);
    rbCheck($preview['total']===40&&$preview['students'][39]['error']==='YEAR_REQUIRED','preview isolates known per-student source failure');
    $run=$service->confirm($preview['ticket'],[],$actor,$cid,'Officer Test');$rid=$run['run_id'];$intent=$run['intent'];
    rbCheck($run['counts']['Pending']===40&&$run['status']==='SUBMITTED','confirmed assignments durable in SUBMITTED status');
    rbCheck(rbRefuses(fn()=>$service->process($rid,$actor,$intent,$cid),'RUN_APPROVAL_REQUIRED'),'OR-05 blocks posting before Accounting Manager approval');
    $service->approve($rid,$manager,'Manager Test',$cid);
    rbCheck(rbRefuses(fn()=>$service->process($rid,$actor,str_repeat('f',64),$cid),'RUN_INTENT_INVALID'),'process confirmed session intent');
    rbCheck(rbRefuses(fn()=>$service->process($rid,$actor,$intent,$cid,51),'CHUNK_SIZE_INVALID'),'bounded maximum 50');
    $done=$service->process($rid,$actor,$intent,$cid);
    rbCheck($done['counts']['Billed']===39&&$done['counts']['NeedsAttention']===1&&$done['complete']&&$done['status']==='POSTING_FAILED','39 successful students unaffected by one bad context; run marked POSTING_FAILED');
    rbCheck((int)$pdo->query("SELECT COUNT(*) FROM ready_billing_student_states WHERE state='NeedsAttention'")->fetchColumn()===1,'exception durable across reload');
    $financial=rbFinancialDigest($pdo);$events=(int)$pdo->query('SELECT COUNT(*) FROM ready_billing_events')->fetchColumn();
    $retry=$service->process($rid,$actor,$intent,$cid);
    rbCheck($retry['counts']===$done['counts']&&rbFinancialDigest($pdo)===$financial,'transport retry no duplicate bill/item');
    rbCheck((int)$pdo->query('SELECT COUNT(*) FROM ready_billing_events')->fetchColumn()===$events,'completed assignment not audited twice');
    $same=$service->confirm($preview['ticket'],[],$actor,$cid);
    rbCheck($same['run_id']===$rid&&rbFinancialDigest($pdo)===$financial,'same confirmation request is idempotent');
    $rows[39]['year_level']='1';rbFixtureWrite($path,$term,$rows);
    $p=$service->preview($term,['tab'=>'All','all'=>true,'operation'=>'Reprocess'],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);
    rbCheck($d['counts']['Billed']===1&&$d['status']==='POSTED','corrected source fresh preview reprocess succeeds');
    rbCheck((int)$pdo->query('SELECT COUNT(*) FROM ready_billing_student_states')->fetchColumn()===0,'successful reprocess resolves current exception in same transaction');
    rbCheck((int)$pdo->query("SELECT COUNT(*) FROM ready_billing_events WHERE action='NEEDS_ATTENTION'")->fetchColumn()===1,'prior exception audit retained');
    // Hold persists, cannot silently disappear, only fresh confirmed inclusion resolves it.
    $p=$service->preview($term,['tab'=>'Transferee','all'=>true],$actor);$r=$service->confirm($p['ticket'],[['student_id'=>$rows[40]['student_id'],'reason'=>'Waiting for course update']],$actor,$cid,'Officer Test');
    rbCheck($r['counts']['Held']===1&&$r['status']==='SUBMITTED','held assignment not generated');
    rbCheck($service->detail($term,'PBB:2','Transferee')['students'][0]['reason']==='Waiting for course update','hold reason remains Ready across reload');
    $p=$service->preview($term,['tab'=>'Transferee','all'=>true],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);
    rbCheck($d['counts']['Billed']===1&&(int)$pdo->query('SELECT COUNT(*) FROM ready_billing_student_states')->fetchColumn()===0,'fresh inclusion transactionally resolves hold');
    rbCheck((int)$pdo->query("SELECT COUNT(*) FROM ready_billing_events WHERE action='REINCLUDE_CONFIRMED'")->fetchColumn()===1,'reinclude is audited');
    // Existing generate contract still refuses an outer transaction.
    $writer=new PublishedScheduleBillingWriter($pdo,PublishedBillingTermResolver::fromPdo($pdo));$pdo->beginTransaction();
    rbCheck(rbRefuses(fn()=>$writer->generate($term,$f['context'],$actor),'BILLING_TRANSACTION_ACTIVE'),'public generate active-transaction refusal preserved');$pdo->rollBack();
    // Same writer NO_CHANGE path commits workflow outcome/audit.
    $p=$service->preview($term,['tab'=>'All','students'=>[$rows[0]['student_id']],'operation'=>'AddMissing'],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$financial=rbFinancialDigest($pdo);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);
    rbCheck($d['counts']['NoChange']===1&&rbFinancialDigest($pdo)===$financial,'NO_CHANGE includes durable outcome with no financial mutation');
    // Auditing failure occurs after financial insert AND assignment outcome persistence: both roll back.
    $rows[]=rbStudent($pdo,42,'PBC');rbFixtureWrite($path,$term,$rows);
    $p=$service->preview($term,['tab'=>'All','groups'=>['PBC:1']],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$financial=rbFinancialDigest($pdo);
    $pdo->exec("CREATE TRIGGER rb_fail_success BEFORE INSERT ON ready_billing_events FOR EACH ROW BEGIN IF NEW.action='STUDENT_COMPLETED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
    try{$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);}finally{$pdo->exec('DROP TRIGGER rb_fail_success');}
    rbCheck($d['counts']['NeedsAttention']===1&&rbFinancialDigest($pdo)===$financial,'audit failure atomically rolls back billing/items/One-Time and success metadata');
    rbCheck((int)$pdo->query('SELECT COUNT(*) FROM ready_billing_assignments WHERE billing_id IS NULL AND status=\'NeedsAttention\'')->fetchColumn()===2,'failure recorded only after rollback, no orphan success link');
    // Controller role, CSRF, shape and direct write denials with safe audit codes.
    $audits=[];$api=new ReadyBillingApiController($service,fn():int=>$term,static function($code,$c)use(&$audits){$audits[]=$code;});
    $admin=['authenticated'=>true,'actor_id'=>990802,'permissions'=>['billing.bulk.view'],'csrf_valid'=>true];
    rbCheck($api->handle('GET',['action'=>'list'],$admin)['status']===200,'Admin read without individual.process');
    foreach(['preview','confirm','process','hold','reprocess','add-missing','reinclude'] as $action)rbCheck($api->handle('POST',['action'=>$action],$admin)['status']===403,'Admin direct '.$action.' denied');
    foreach(['cashier','student','mis','unauthenticated'] as $role)rbCheck($api->handle('POST',['action'=>'preview'],['authenticated'=>$role!=='unauthenticated','actor_id'=>1,'permissions'=>[],'csrf_valid'=>true])['status']===403,$role.' write denied');
    $officer=['authenticated'=>true,'actor_id'=>$actor,'permissions'=>['billing.bulk.view','billing.bulk.preview','billing.bulk.create','billing.bulk.process','billing.bulk.retry'],'csrf_valid'=>false];
    rbCheck($api->handle('POST',['action'=>'preview'],$officer)['body']['error']==='CSRF_INVALID','missing CSRF denied');
    $officer['csrf_valid']=true;
    rbCheck($api->handle('GET',['action'=>'list','term_id'=>['bad']],$officer)['status']===422,'malformed ID denied');
    rbCheck($api->handle('POST',['action'=>'preview','selector'=>$all,'cohort'=>[]],$officer)['status']===422,'browser cohort injection denied');
    rbCheck(count($audits)===14&&array_diff($audits,['FORBIDDEN','CSRF_INVALID','VALIDATION_FAILED'])===[]&&!str_contains(json_encode($audits),'Demo Student'),'all 14 denials audited using safe codes without student/driver detail');
    // Explicitly disabled source remains closed in production and wrong DB adapters.
    rbCheck(rbRefuses(fn()=>(new ProductionReadyBillingCohortProvider())->students([]),'ACADEMIC_SOURCE_UNAVAILABLE'),'production cohort fails closed');
    putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=false');rbCheck(rbRefuses(fn()=>$service->workspace($term),'ACADEMIC_SOURCE_UNAVAILABLE'),'synthetic provider requires explicit flag');putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');
    echo 'PASS: '.$GLOBALS['rb_checks']." Ready billing workflow checks.\n";
}finally{if(is_file($path))unlink($path);pbDropTestDatabase($pdo,$db);}
