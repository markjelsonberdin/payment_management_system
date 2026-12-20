<?php
declare(strict_types=1);
require_once __DIR__.'/published-billing-test-db.php';

function rbCheck(bool $ok,string $message):void
{
    $GLOBALS['rb_checks']=($GLOBALS['rb_checks']??0)+1;
    if(!$ok)throw new RuntimeException('FAILED: '.$message);
}
function rbSql(string $script,string $db):array
{
    $client=(string)getenv('ACADEMIC_TERM_TEST_MYSQL');
    if($client==='')throw new RuntimeException('REFUSED: native client required');
    $s=academicTestServer();$env=getenv();$env['MYSQL_PWD']=$s['pass'];
    $p=proc_open([$client,'--no-defaults','--host='.$s['host'],'--port='.$s['port'],'--user='.$s['user'],'--batch',$db],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env,['bypass_shell'=>true]);
    if(!is_resource($p))throw new RuntimeException('Cannot start native client');
    @fwrite($pipes[0],(string)file_get_contents(ROOT_PATH.'/modules/payment/database/migrations/ready-billing-'.$script.'.sql'));
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return ['code'=>proc_close($p),'out'=>$out,'err'=>$err];
}
function rbFinancialDigest(PDO $pdo):array
{
    $hash=[];
    foreach(['billing','billing_items','payments','payment_allocations','one_time_fee_ledger','payment_allocation_selections','payment_selection_items'] as $table){
        $rows=$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
        $encoded=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$rows);sort($encoded,SORT_STRING);
        $hash[$table]=['count'=>count($rows),'sha256'=>hash('sha256',implode("\n",$encoded))];
    }
    return $hash;
}
function rbRefuses(callable $f,?string $code=null):bool
{
    try{$f();return false;}catch(PublishedBillingException $e){return $code===null||$e->errorCode===$code;}catch(PDOException $e){return $code===null;}
}
function rbOr05Sql(string $script,string $db):array
{
    return rbSql('or05-'.$script,$db);
}
function rbApply(PDO $pdo,string $db):void
{
    $exists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ready_billing_runs'")->fetchColumn();
    if($exists===0)foreach(['preflight','migration','validation'] as $script){$r=rbSql($script,$db);if($r['code']!==0)throw new RuntimeException('Migration '.$script.' failed: '.$r['err']);}
    $or05=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ready_billing_run_revisions'")->fetchColumn();
    if($or05===0)foreach(['preflight','migration','validation'] as $script){$r=rbOr05Sql($script,$db);if($r['code']!==0)throw new RuntimeException('OR-05 Migration '.$script.' failed: '.$r['err']);}
}

function rbFixtureWrite(string $path,int $term,array $rows,array $meta=[]):void
{
    $payload=['contract'=>'ready.synthetic.v1','synthetic'=>true,'terms'=>[(string)$term=>$rows]];
    if(array_key_exists('source_retrieved_at',$meta))$payload['source_retrieved_at']=$meta['source_retrieved_at'];
    if(array_key_exists('eligibility_cutoff_at',$meta))$payload['eligibility_cutoff_at']=$meta['eligibility_cutoff_at'];
    file_put_contents($path,json_encode($payload,JSON_THROW_ON_ERROR));
}
function rbStudent(PDO $pdo,int $n,string $program='PBA',?string $year='1',?string $admission='freshman'):array
{
    $number='RB13-SYNTHETIC-'.bin2hex(random_bytes(4)).'-'.$n;
    $pdo->prepare("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(?,?,?,'NEVER_USE_THIS','4','Enrolled')")
        ->execute([800000000+$n,$number,'Demo Student '.str_pad((string)$n,2,'0',STR_PAD_LEFT)]);
    return ['student_id'=>(int)$pdo->lastInsertId(),'student_number'=>$number,'full_name'=>'Demo Student '.str_pad((string)$n,2,'0',STR_PAD_LEFT),
        'program_code'=>$program,'program_name'=>$program==='PBA'?'BS Information Technology':'BS Business Administration','year_level'=>$year,'admission_type'=>$admission,'joined_at'=>'2026-12-04 09:00:00','payment_step'=>true];
}
function rbWorkflowDigest(PDO $pdo):array
{
    $out=[];foreach(['ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events'] as $t)$out[$t]=hash('sha256',serialize($pdo->query('SELECT * FROM '.$t.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC)));return $out;
}

function rbPublish(ScheduleKit $k,int $term,int $group,array $lines):array
{
    $r=$k->post('create_draft',['data'=>['academic_term_id'=>$term,'fee_catalog_group_id'=>$group,'reason'=>'Ready synthetic schedule','all_programs'=>true,'programs'=>[],'all_year_levels'=>true,'year_levels'=>[],'lines'=>$lines]]);
    if($r['status']!==200)throw new RuntimeException('Synthetic draft failed: '.json_encode($r));$v=$r['body']['data'];
    $r=$k->post('activate',['fee_group_version_id'=>$v['fee_group_version_id'],'data'=>['row_version'=>$v['row_version'],'confirm'=>true]]);
    if($r['status']!==200)throw new RuntimeException('Synthetic activation failed: '.json_encode($r));return $r['body']['data'];
}
