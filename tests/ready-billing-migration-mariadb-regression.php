<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n";exit(77);}
require_once __DIR__.'/helpers/ready-billing-test-kit.php';
$db='ready_billing_migration_test';$pdo=pbCloneTestDatabase('pms_payment_db_test',$db);
try{
    // An already migrated source clone must first prove empty rollback.
    if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ready_billing_runs'")->fetchColumn())rbCheck(rbSql('rollback',$db)['code']===0,'empty inherited workflow rollback');
    putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');
    $f=pbCommittedFixture($pdo);
    $writer=new PublishedScheduleBillingWriter($pdo,PublishedBillingTermResolver::fromPdo($pdo));
    $writer->generate($f['term'],$f['context'],990801);
    $before=rbFinancialDigest($pdo);
    rbCheck($before['billing']['count']===1 && $before['billing_items']['count']===2 && $before['one_time_fee_ledger']['count']===1,'nonempty immutable financial fixture before DDL');
    foreach(['preflight','migration','validation','rollback'] as $script){
        $r=rbSql($script,'information_schema');rbCheck($r['code']!==0 && str_contains($r['err'],'allowlisted'),'wrong DB guard: '.$script);
    }
    foreach(['preflight','migration','validation'] as $script){$r=rbSql($script,$db);rbCheck($r['code']===0,$script.' succeeds: '.$r['err']);}
    rbCheck(rbFinancialDigest($pdo)===$before,'migration leaves every financial row byte equal');
    rbCheck(rbSql('migration',$db)['code']!==0,'repeat migration refused');
    rbCheck(rbSql('rollback',$db)['code']===0,'empty rollback');
    rbCheck(rbFinancialDigest($pdo)===$before,'rollback leaves financial rows equal');
    foreach(['preflight','migration','validation'] as $script)rbCheck(rbSql($script,$db)['code']===0,'empty reapply '.$script);
    $term=$f['term'];$sid=$f['context']['student_id'];$financial=rbFinancialDigest($pdo);
    $run=$pdo->prepare("INSERT INTO ready_billing_runs(academic_term_id,operation,actor_id,request_key,session_hash,manifest_hash,confirmed_manifest) VALUES(?,'Generate',990801,?,?,?,'{}')");
    rbCheck(rbRefuses(fn()=>$run->execute([999999,str_repeat('1',64),str_repeat('2',64),str_repeat('3',64)])),'run term FK');
    $run->execute([$term,str_repeat('1',64),str_repeat('2',64),str_repeat('3',64)]);$rid=(int)$pdo->lastInsertId();
    rbCheck(rbRefuses(fn()=>$run->execute([$term,str_repeat('1',64),str_repeat('2',64),str_repeat('3',64)])),'actor request unique');
    $insert=$pdo->prepare("INSERT INTO ready_billing_assignments(run_id,student_id,position_no,confirmed_context,plan_hash) VALUES(?,?,1,?,?)");
    rbCheck(rbRefuses(fn()=>$insert->execute([$rid,$sid,'invalid',str_repeat('4',64)])),'context JSON CHECK');
    rbCheck(rbRefuses(fn()=>$insert->execute([$rid,999999,'{}',str_repeat('4',64)])),'assignment student FK');
    $insert->execute([$rid,$sid,'{}',str_repeat('4',64)]);$aid=(int)$pdo->lastInsertId();
    rbCheck(rbRefuses(fn()=>$insert->execute([$rid,$sid,'{}',str_repeat('4',64)])),'unique run/student');
    rbCheck(rbRefuses(fn()=>$pdo->exec("UPDATE ready_billing_assignments SET status='Held',hold_reason='' WHERE assignment_id=$aid")),'hold reason CHECK');
    rbCheck(rbRefuses(fn()=>$pdo->exec("UPDATE ready_billing_assignments SET status='Processing' WHERE assignment_id=$aid")),'claim CHECK');
    $event=$pdo->prepare("INSERT INTO ready_billing_events(run_id,assignment_id,academic_term_id,student_id,actor_id,action,metadata_json,correlation_id) VALUES(?,?,?,?,990801,'TEST',?,?)");
    rbCheck(rbRefuses(fn()=>$event->execute([$rid,$aid,$term,$sid,'invalid',ScheduleKit::cid()])),'event JSON CHECK');
    $event->execute([$rid,$aid,$term,$sid,'{}',ScheduleKit::cid()]);
    rbCheck(rbRefuses(fn()=>$pdo->exec("UPDATE ready_billing_events SET action='EDIT'")),'audit UPDATE denied');
    rbCheck(rbRefuses(fn()=>$pdo->exec('DELETE FROM ready_billing_events')),'audit DELETE denied');
    rbCheck(rbSql('rollback',$db)['code']!==0,'populated rollback refused');
    rbCheck((int)$pdo->query('SELECT COUNT(*) FROM ready_billing_events')->fetchColumn()===1,'rollback preserved audit');
    rbCheck(rbFinancialDigest($pdo)===$financial,'workflow and rejected writes leave financial rows unchanged');
    echo 'PASS: '.$GLOBALS['rb_checks']." Ready billing migration checks.\n";
}finally{pbDropTestDatabase($pdo,$db);}
