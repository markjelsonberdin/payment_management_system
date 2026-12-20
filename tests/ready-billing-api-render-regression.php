<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
if(getenv('ACADEMIC_TERM_TEST_USER')===false){echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n";exit(77);}
require_once __DIR__.'/helpers/ready-billing-http-harness.php';
$h=new ReadyBillingHttpHarness();
try{
    $before=[rbFinancialDigest($h->payment),rbWorkflowDigest($h->payment)];
    foreach(['accounting_admin','cashier','mis_admin','student',null]as$role){
        foreach(['preview','confirm','process','hold','reprocess','add-missing','reinclude']as$action){$r=$h->request($role,['action'=>$action]);rbCheck($r['status']===403,'real endpoint '.($role??'anonymous').' '.$action.' denied');rbCheck(!preg_match('/SQLSTATE|PDOException|Stack trace|INSERT INTO/',$r['raw']),'safe direct denial');}
    }
    rbCheck([rbFinancialDigest($h->payment),rbWorkflowDigest($h->payment)]===$before,'all wrong-role calls make zero financial/workflow writes');
    $r=$h->request('accounting_officer',['action'=>'preview'],false);rbCheck($r['status']===403&&$r['body']['error']==='CSRF_INVALID','real endpoint requires CSRF');
    $r=$h->request('accounting_admin',['action'=>'list'],true,'GET');rbCheck($r['status']===200&&$r['body']['data']['counts']['Waiting']===2,'Admin list works without individual.process');
    $r=$h->request('accounting_officer',['action'=>'preview','selector'=>['tab'=>'All','all'=>true]]);rbCheck($r['status']===200&&$r['body']['data']['total']===2,'real Officer preview from server source');$ticket=$r['body']['data']['ticket'];
    rbCheck([rbFinancialDigest($h->payment),rbWorkflowDigest($h->payment)]===$before,'real preview zero financial/workflow writes');
    $r=$h->request('accounting_officer',['action'=>'confirm','ticket'=>$ticket,'holds'=>[['student_id'=>999999,'reason'=>'tamper']]]);rbCheck($r['status']===422,'real endpoint invalid held student refused');
    $r=$h->request('accounting_officer',['action'=>'confirm','ticket'=>$ticket,'holds'=>[]]);rbCheck($r['status']===200&&$r['body']['data']['counts']['Pending']===2,'real confirmation persists run');$run=$r['body']['data'];
    $r=$h->request('accounting_admin',['action'=>'process','run_id'=>$run['run_id'],'intent'=>$run['intent']]);rbCheck($r['status']===403,'Admin cannot process leaked run intent');
    $r=$h->request('accounting_officer',['action'=>'process','run_id'=>$run['run_id'],'intent'=>$run['intent']]);rbCheck($r['status']===200&&$r['body']['data']['counts']['Billed']===2,'real process commits canonical billing and workflow');
    $after=rbFinancialDigest($h->payment);$r=$h->request('accounting_officer',['action'=>'process','run_id'=>$run['run_id'],'intent'=>$run['intent']]);rbCheck($r['status']===200&&rbFinancialDigest($h->payment)===$after,'real transport retry idempotent');
    foreach(['/modules/payment/api/accounting/managed-assessment.php'=>['action'=>'commit'],'/modules/payment/api/accounting/managed-billing-runs.php'=>['action'=>'process_chunk']]as$path=>$body){$r=$h->request('accounting_officer',$body,true,'POST',$path);rbCheck($r['status']===409&&$r['body']['error']==='LEGACY_BILLING_RETIRED','direct old endpoint refuses: '.$path);rbCheck(rbFinancialDigest($h->payment)===$after,'old endpoint zero financial mutation');}
    foreach(['accounting_officer','accounting_admin']as$role){$r=$h->request($role,[],true,'GET','/modules/payment/pages/accounting/student-billing-invoicing.php');rbCheck($r['status']===200,'real '.$role.' page renders; '.$r['headers']);rbCheck(str_contains($r['raw'],'Ready to bill')&&!str_contains($r['raw'],'Controlled cohort JSON')&&!str_contains($r['raw'],'selected_versions'),'page has workspace, no technical cohort/version input');rbCheck(!preg_match('/Warning:|Fatal error|SQLSTATE/',$r['raw'].$r['errors']),'page clean PHP output');if($role==='accounting_admin')rbCheck(!str_contains($r['raw'],'id="rbAll"')&&!str_contains($r['raw'],'id="rbSelectedPreview"'),'Admin write controls absent from rendered HTML');}
    foreach(['accounting_officer','accounting_admin'] as $role){
        $r=$h->request($role,[],true,'GET','/modules/payment/pages/accounting/student-billing-invoicing.php');
        rbCheck($r['status']===200&&preg_match_all('/<main\b[^>]*>/i',$r['raw'])===1,'one shared main landmark for '.$role.'; no nested page main');
    }
    $logs=$h->core->query("SELECT detail FROM activity_logs WHERE action='access_denied'")->fetchAll(PDO::FETCH_COLUMN);rbCheck(count($logs)>=35,'actual safe denial audit rows persisted');
    rbCheck(!str_contains(implode(' ',$logs),'Demo Student'),'denial audit omits student names');
    echo 'PASS: '.$GLOBALS['rb_checks']." Ready billing direct API/render checks.\n";
}finally{$h->cleanup();}
