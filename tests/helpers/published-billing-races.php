<?php
declare(strict_types=1);
require_once __DIR__.'/published-billing-test-db.php';

function pbRaceChecks():void
{
    $db=pbCloneTestDatabase('pms_payment_db_test','published_billing_race_test');
    $dir=sys_get_temp_dir().'/pb13-race-'.bin2hex(random_bytes(8));$workers=[];$files=[];
    if(!mkdir($dir,0700))throw new RuntimeException('Cannot create private race directory');
    try{
        $fixture=pbCommittedFixture($db);$sid=(int)$fixture['context']['student_id'];$tid=(int)$fixture['term'];
        $db->prepare("INSERT INTO billing(student_id,academic_year,semester,academic_term_id,billing_type,total_amount,discount_amount,remaining_balance) VALUES(?,'2609-2610','1st',?,'Enrollment','0.00','0.00','0.00')")->execute([$sid,$tid]);$bid=(int)$db->lastInsertId();
        $input=$dir.'/input.json';$files[]=$input;file_put_contents($input,json_encode($fixture,JSON_THROW_ON_ERROR));
        $launch=static function(string $name,int $timeout)use($dir,$input,&$workers,&$files):array{
            $ready=$dir.'/'.$name.'.ready';$go=$dir.'/'.$name.'.go';$out=$dir.'/'.$name.'.out';$err=$dir.'/'.$name.'.err';array_push($files,$ready,$go,$out,$err);
            $cmd=[PHP_BINARY,__DIR__.'/published-billing-race-worker.php','--database=published_billing_race_test','--input='.$input,'--ready='.$ready,'--go='.$go,'--timeout='.$timeout];
            $p=proc_open($cmd,[1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes,null,getenv(),['bypass_shell'=>true]);if(!is_resource($p))throw new RuntimeException('Worker failed to start');
            $workers[]=$p;return ['process'=>$p,'ready'=>$ready,'go'=>$go,'out'=>$out,'err'=>$err];
        };
        $finish=static function(array $worker):array{
            $rc=proc_close($worker['process']);if($rc!==0)throw new RuntimeException('Worker failed: '.file_get_contents($worker['err']));
            return json_decode(trim((string)file_get_contents($worker['out'])),true,512,JSON_THROW_ON_ERROR);
        };
        $awaitReady=static function(array $list):void{$end=microtime(true)+10;foreach($list as $w)while(!is_file($w['ready'])){if(microtime(true)>$end)throw new RuntimeException('Worker readiness timeout');usleep(10000);}};
        $db->beginTransaction();$lockStatement=$db->prepare('SELECT billing_id FROM billing WHERE billing_id=? FOR UPDATE');$lockStatement->execute([$bid]);$locked=$lockStatement->fetchColumn();
        if((int)$locked!==$bid || $bid<1)throw new RuntimeException('Canonical billing lock fixture was not found');
        $one=$launch('one',10);$two=$launch('two',10);$awaitReady([$one,$two]);touch($one['go']);touch($two['go']);
        $s=academicTestServer();$monitor=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=published_billing_race_test",$s['user'],$s['pass'],academicTestPdoOptions());
        $connections=[(int)file_get_contents($one['ready']),(int)file_get_contents($two['ready'])];$end=microtime(true)+8;$waiting=0;
        // Fresh cloned tables can wait in Statistics before their transaction is visible in INNODB_TRX.
        // Two simultaneous non-Sleep commands, held by the parent lock, prove overlap without a timing guess.
        while(microtime(true)<$end){$q=$monitor->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (?,?) AND COMMAND<>'Sleep'");$q->execute($connections);$waiting=(int)$q->fetchColumn();if($waiting>=2)break;usleep(20000);}
        $db->commit();$a=$finish($one);$b=$finish($two);$workers=[];
        pbCheck($waiting>=2,'AC-20.19 independent workers have truly overlapping SQL requests for the same student-term');
        $outcomes=[$a['outcome']??$a['error'],$b['outcome']??$b['error']];sort($outcomes);
        pbCheck(in_array('ADDED',$outcomes,true) && (in_array('NO_CHANGE',$outcomes,true)||in_array('BILLING_CONFLICT_RETRY',$outcomes,true)),'parallel student generate has one winner and an idempotent/retry loser');
        pbCheck((int)$db->query('SELECT COUNT(*) FROM billing')->fetchColumn()===1 && (int)$db->query('SELECT COUNT(*) FROM billing_items')->fetchColumn()===2,'parallel generate never produces a second billing or duplicate item');
        pbCheck((int)$db->query('SELECT COUNT(*) FROM one_time_fee_ledger')->fetchColumn()===1,'AC-20.05 parallel One-Time is charged exactly once');
        pbCheck($db->query('SELECT total_amount FROM billing')->fetchColumn()==='15.55','parallel commit total equals the item centavos');
        $db->beginTransaction();$db->query('SELECT billing_id FROM billing WHERE billing_id='.$bid.' FOR UPDATE')->fetchColumn();
        $timeout=$launch('timeout',1);$awaitReady([$timeout]);touch($timeout['go']);$result=$finish($timeout);$workers=[];$db->rollBack();
        pbCheck(($result['error']??'')==='BILLING_CONFLICT_RETRY' && ($result['status']??0)===409,'real MariaDB lock timeout maps to safe HTTP 409');
        pbCheck(!preg_match('/SQLSTATE|SELECT |INSERT |UPDATE |PDOException/',$result['message']??''),'conflict response exposes no SQL or driver text');
        pbCheck((int)$db->query('SELECT COUNT(*) FROM billing_items')->fetchColumn()===2 && (int)$db->query('SELECT COUNT(*) FROM one_time_fee_ledger')->fetchColumn()===1,'conflict/retry leaves One-Time and snapshots unchanged');
        $retry=(new PublishedScheduleBillingWriter($db,PublishedBillingTermResolver::fromPdo($db)))->generate($tid,$fixture['context'],990801);
        pbCheck($retry['outcome']==='NO_CHANGE','One-Time retry after parallel generation stays NO_CHANGE');
    }finally{
        if($db->inTransaction())$db->rollBack();foreach($workers as $worker)if(is_resource($worker)){proc_terminate($worker);proc_close($worker);}
        pbDropTestDatabase($db,'published_billing_race_test');foreach($files as $file)if(is_file($file))unlink($file);rmdir($dir);
    }
}
