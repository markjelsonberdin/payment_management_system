<?php
declare(strict_types=1);

function saMixedRaceChecks(PDO $db,array $fx,string $dir,array &$files):void
{
    $sid=saStudent($db);$bid=saBilling($db,$sid,$fx['term']);saLegacy($db,$bid,$fx['fees'][2],'SA14 race legacy','600.00');
    foreach(['SA14 early one','SA14 early two'] as $name)saSnapshot($db,$bid,$sid,$fx['term'],$fx['lines'][$name]);saHeader($db,$bid);
    $workers=[];
    $launch=static function(string $name,string $key,int $timeout)use($db,$sid,$bid,$dir,&$files,&$workers):array{
        $input=$dir.'/'.$name.'.json';$ready=$dir.'/'.$name.'.ready';$go=$dir.'/'.$name.'.go';$out=$dir.'/'.$name.'.out';$err=$dir.'/'.$name.'.err';array_push($files,$input,$ready,$go,$out,$err);
        file_put_contents($input,json_encode(['database'=>'fs_t14_allocation_scratch','student'=>$sid,'billing'=>$bid,'amount'=>'1000.00','key'=>$key],JSON_THROW_ON_ERROR));
        $p=proc_open([PHP_BINARY,__DIR__.'/snapshot-allocation-worker.php','--input='.$input,'--source=CASHIER','--ready='.$ready,'--go='.$go,'--timeout='.$timeout,'--commit'],[1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes,null,getenv(),['bypass_shell'=>true]);if(!is_resource($p))throw new RuntimeException('Race worker failed to start');$workers[]=$p;return ['process'=>$p,'ready'=>$ready,'go'=>$go,'out'=>$out,'err'=>$err];
    };
    $ready=static function(array $list):void{$end=microtime(true)+15;foreach($list as $w)while(!is_file($w['ready'])){if(microtime(true)>$end)throw new RuntimeException('Race readiness timeout');usleep(10000);}};
    $finish=static function(array $w):array{$rc=proc_close($w['process']);if($rc!==0)throw new RuntimeException('Race worker failed: '.file_get_contents($w['err']));return json_decode(trim((string)file_get_contents($w['out'])),true,512,JSON_THROW_ON_ERROR);};
    try{
        $db->beginTransaction();$db->query('SELECT billing_id FROM billing WHERE billing_id='.$bid.' FOR UPDATE')->fetchColumn();
        $one=$launch('race-one','OR-1995-000011',10);$two=$launch('race-two','OR-1995-000012',10);$ready([$one,$two]);touch($one['go']);touch($two['go']);
        $s=academicTestServer();$monitor=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=fs_t14_allocation_scratch",$s['user'],$s['pass'],academicTestPdoOptions());$ids=[(int)file_get_contents($one['ready']),(int)file_get_contents($two['ready'])];$end=microtime(true)+8;$overlap=0;
        while(microtime(true)<$end){$q=$monitor->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (?,?) AND COMMAND<>'Sleep'");$q->execute($ids);$overlap=(int)$q->fetchColumn();if($overlap===2)break;usleep(20000);}
        $db->commit();$a=$finish($one);$b=$finish($two);$workers=[];
        saCheck($overlap===2,'two actual Ledger postings overlap on the same mixed billing');
        saCheck((int)$a['ok']+(int)$b['ok']===1,'mixed concurrent postings have exactly one winner, loser saves nothing');
        $q=$db->prepare('SELECT COUNT(*),COALESCE(SUM(amount),0.00) FROM payments WHERE billing_id=?');$q->execute([$bid]);$posted=$q->fetch(PDO::FETCH_NUM);
        saCheck((int)$posted[0]===1 && LedgerMoney::storedToCentavos($posted[1])===100000,'one verified payment after the mixed race');
        $q=$db->prepare('SELECT COALESCE(SUM(pa.allocated_amount),0.00) FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE bi.billing_id=?');$q->execute([$bid]);
        saCheck(LedgerMoney::storedToCentavos($q->fetchColumn())===100000 && (int)$db->query('SELECT COUNT(*) FROM billing_items WHERE billing_id='.$bid.' AND paid_amount>amount')->fetchColumn()===0,'mixed race never over-allocates and allocated sum equals payment');
        $db->beginTransaction();$db->query('SELECT billing_id FROM billing WHERE billing_id='.$bid.' FOR UPDATE')->fetchColumn();$w=$launch('race-timeout','OR-1995-000013',1);$ready([$w]);touch($w['go']);$r=$finish($w);$workers=[];$db->rollBack();
        saCheck(!$r['ok'] && $r['status']===409 && $r['message']===PaymentSafeError::BUSY_MESSAGE,'actual mixed billing lock timeout maps to existing safe 409 message');
        saCheck(!preg_match('/SQLSTATE|SELECT |INSERT |PDOException/',$r['message']),'mixed conflict JSON exposes no SQL/driver detail');
        saCheck((int)$db->query('SELECT COUNT(*) FROM payments WHERE billing_id='.$bid)->fetchColumn()===1,'conflict rollback leaves no extra payment or partial posting');
    }finally{
        if($db->inTransaction())$db->rollBack();foreach($workers as $p)if(is_resource($p)){proc_terminate($p);proc_close($p);}
    }
}
