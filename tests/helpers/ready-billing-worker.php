<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/ready-billing-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingFactory.php';
$args=getopt('',['input:','ready:','go:','crash:']);
$input=json_decode((string)file_get_contents($args['input']),true,512,JSON_THROW_ON_ERROR);
if(($input['database']??null)!=='ready_billing_race_test')throw new RuntimeException('REFUSED: worker database');
$mode=$args['crash']??'none';if(!in_array($mode,['none','before_outcome','after_outcome','after_event'],true))throw new RuntimeException('REFUSED: crash mode');
$GLOBALS['rb_crash']=$mode;
final class ReadyCrashStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        $outcome=str_starts_with($this->queryString,'UPDATE ready_billing_assignments SET status=?,billing_id=');
        if($outcome&&$GLOBALS['rb_crash']==='before_outcome')exit(86);
        $ok=parent::execute($params);
        if($outcome&&$GLOBALS['rb_crash']==='after_outcome')exit(87);
        if(str_starts_with($this->queryString,'INSERT INTO ready_billing_events')&&($params[5]??null)==='STUDENT_COMPLETED'&&$GLOBALS['rb_crash']==='after_event')exit(88);
        return $ok;
    }
}
$s=academicTestServer();$pdo=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=ready_billing_race_test;charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions());academicTestApplySession($pdo);
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ReadyCrashStatement::class]);$pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');putenv('PAYMENT_READY_BILLING_FIXTURE_FILE='.$input['fixture_path']);
$session=$input['session'];$service=ReadyBillingFactory::service($pdo,$session,$input['session_key']);
file_put_contents($args['ready'],(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());$deadline=microtime(true)+20;
while(!is_file($args['go'])){if(microtime(true)>$deadline)throw new RuntimeException('Worker barrier timeout');usleep(10000);}
$r=$service->process($input['run_id'],$input['actor'],$input['intent'],ScheduleKit::cid(),$input['limit']??50);
echo json_encode(['counts'=>$r['counts'],'complete'=>$r['complete']],JSON_THROW_ON_ERROR).PHP_EOL;
