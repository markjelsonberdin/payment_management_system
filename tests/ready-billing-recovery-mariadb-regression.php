<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n";exit(77);}
require_once __DIR__.'/helpers/ready-billing-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingFactory.php';
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');
$db='ready_billing_race_test';$pdo=pbCloneTestDatabase('pms_payment_db_test',$db);$dir=sys_get_temp_dir().'/ready-recovery-'.bin2hex(random_bytes(8));mkdir($dir,0700);$children=[];
function rbLaunch(array $input,string $mode,string $name):array
{
    global $dir,$children;$path=$dir.'/'.$name;file_put_contents($path.'.json',json_encode($input,JSON_THROW_ON_ERROR));
    $proc=proc_open([PHP_BINARY,__DIR__.'/helpers/ready-billing-worker.php','--input='.$path.'.json','--ready='.$path.'.ready','--go='.$path.'.go','--crash='.$mode],
        [0=>['pipe','r'],1=>['file',$path.'.out','w'],2=>['file',$path.'.err','w']],$pipes,ROOT_PATH,null,['bypass_shell'=>true]);
    if(!is_resource($proc))throw new RuntimeException('Cannot start recovery worker');fclose($pipes[0]);$children[]=$proc;return [$proc,$path];
}
function rbRelease(array $workers):void
{
    $deadline=microtime(true)+20;
    do{$ready=true;foreach($workers as[$proc,$path]){if(!is_file($path.'.ready')){$ready=false;$status=proc_get_status($proc);if(!$status['running'])throw new RuntimeException('Worker setup failed: '.file_get_contents($path.'.err'));}}if(!$ready)usleep(10000);}while(!$ready&&microtime(true)<$deadline);
    if(!$ready)throw new RuntimeException('Worker ready timeout');foreach($workers as[$proc,$path])file_put_contents($path.'.go','go');
}
try{
    rbApply($pdo,$db);$f=pbCommittedFixture($pdo);$term=$f['term'];$rows=[rbStudent($pdo,1)];$path=$dir.'/cohort.json';rbFixtureWrite($path,$term,$rows);putenv('PAYMENT_READY_BILLING_FIXTURE_FILE='.$path);
    $session=[];$service=ReadyBillingFactory::service($pdo,$session,'ready-recovery-session');$actor=990801;$manager=990802;$cid=ScheduleKit::cid();
    foreach(['before_outcome'=>86,'after_outcome'=>87,'after_event'=>88]as$mode=>$exit){
        $p=$service->preview($term,['tab'=>'All','all'=>true],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);
        $input=['database'=>$db,'fixture_path'=>$path,'session'=>$session,'session_key'=>'ready-recovery-session','actor'=>$actor,'run_id'=>$r['run_id'],'intent'=>$r['intent']];
        $before=rbFinancialDigest($pdo);$w=rbLaunch($input,$mode,$mode);rbRelease([$w]);$code=proc_close($w[0]);
        rbCheck($code===$exit,'real worker exits '.$mode.' inside canonical student transaction');
        rbCheck(rbFinancialDigest($pdo)===$before,'connection death '.$mode.' rolls back all financial rows');
        $status=$service->status($r['run_id']);rbCheck($status['counts']['Pending']===1&&$status['counts']['Billed']===0,'connection death rolls back claim/outcome '.$mode);
        $done=$service->process($r['run_id'],$actor,$r['intent'],$cid);
        rbCheck($done['counts']['Billed']===1,'same confirmed request recovers after '.$mode);
        $rows[]=rbStudent($pdo,count($rows)+1);rbFixtureWrite($path,$term,$rows);
    }
    // Concurrent same request: both workers hit a barrier and run real SQL on distinct connections.
    $p=$service->preview($term,['tab'=>'All','all'=>true],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$sid=end($rows)['student_id'];
    $input=['database'=>$db,'fixture_path'=>$path,'session'=>$session,'session_key'=>'ready-recovery-session','actor'=>$actor,'run_id'=>$r['run_id'],'intent'=>$r['intent']];
    $workers=[rbLaunch($input,'none','race-A'),rbLaunch($input,'none','race-B')];rbRelease($workers);
    $connections=array_map(static fn(array $w):string=>(string)file_get_contents($w[1].'.ready'),$workers);
    rbCheck($connections[0]!==$connections[1],'race uses two native connections');
    foreach($workers as[$proc,$base])rbCheck(proc_close($proc)===0,'overlapping worker exits safely: '.file_get_contents($base.'.err'));
    $q=$pdo->prepare('SELECT COUNT(*) FROM billing WHERE student_id=? AND academic_term_id=?');$q->execute([$sid,$term]);
    rbCheck((int)$q->fetchColumn()<=1,'overlap never duplicates canonical billing');
    $q=$pdo->prepare("SELECT COUNT(*) FROM ready_billing_events WHERE run_id=? AND action='STUDENT_COMPLETED'");$q->execute([$r['run_id']]);
    rbCheck((int)$q->fetchColumn()<=1,'overlap never duplicates success audit');
    $status=$service->status($r['run_id']);
    if($status['counts']['NeedsAttention']){$p=$service->preview($term,['tab'=>'All','all'=>true,'operation'=>'Reprocess'],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$status=$service->process($r['run_id'],$actor,$r['intent'],$cid);}
    rbCheck($status['counts']['Billed']+$status['counts']['NoChange']===1,'safe conflict can recover via fresh reprocess');
    // Recover an expired synthetic claim, then show replay is financially inert.
    $rows[]=rbStudent($pdo,10,'REC');rbFixtureWrite($path,$term,$rows);$p=$service->preview($term,['tab'=>'All','groups'=>['REC:1']],$actor);$r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);
    $pdo->prepare("UPDATE ready_billing_assignments SET status='Processing',claim_token=?,claim_expires_at=DATE_SUB(CURRENT_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE run_id=?")->execute([str_repeat('c',64),$r['run_id']]);
    $d=$service->process($r['run_id'],$actor,$r['intent'],$cid);rbCheck($d['counts']['Billed']===1,'expired claim safely recovered');$before=rbFinancialDigest($pdo);$service->process($r['run_id'],$actor,$r['intent'],$cid);rbCheck(rbFinancialDigest($pdo)===$before,'recovered claim cannot post twice');
    // Full cohort above the old writer run() limit: deterministic bounded chunks, no first-page cap.
    for($i=20;$i<525;$i++)$rows[]=rbStudent($pdo,$i,'LARGE');rbFixtureWrite($path,$term,$rows);
    $p=$service->preview($term,['tab'=>'All','groups'=>['LARGE:1']],$actor);rbCheck($p['total']===505,'preview captures all 505 group students');
    $r=$service->confirm($p['ticket'],[],$actor,$cid,'Officer Test');$service->approve($r['run_id'],$manager,'Manager Test',$cid);$chunks=0;
    do{$prior=$service->status($r['run_id']);$d=$service->process($r['run_id'],$actor,$r['intent'],$cid);$chunks++;rbCheck($d['counts']['Billed']-$prior['counts']['Billed']<=50,'chunk '.$chunks.' bounded to 50');}while(!$d['complete']&&$chunks<12);
    rbCheck($d['complete']&&$d['counts']['Billed']===505&&$chunks===11,'all 505 billed in 11 chunks, no 500 cap');
    $q=$pdo->prepare("SELECT COUNT(*) FROM ready_billing_events WHERE run_id=? AND action='STUDENT_COMPLETED'");$q->execute([$r['run_id']]);rbCheck((int)$q->fetchColumn()===505,'every committed billing has durable success event');
    rbCheck((int)$pdo->query("SELECT COUNT(*) FROM billing b LEFT JOIN ready_billing_assignments a ON a.billing_id=b.billing_id AND a.status IN ('Billed','NoChange') WHERE b.academic_term_id=$term AND a.assignment_id IS NULL")->fetchColumn()===0,'no committed billing without committed success metadata');
    echo 'PASS: '.$GLOBALS['rb_checks']." Ready billing recovery/race/cohort checks.\n";
}finally{
    foreach($children as$p)if(is_resource($p)){ $s=proc_get_status($p);if($s['running'])proc_terminate($p);proc_close($p); }
    foreach(glob($dir.'/*')?:[]as$file)if(is_file($file))unlink($file);if(is_dir($dir))rmdir($dir);
    pbDropTestDatabase($pdo,$db);
}
