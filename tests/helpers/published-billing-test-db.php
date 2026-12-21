<?php
declare(strict_types=1);
require_once __DIR__.'/fee-schedule-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/PublishedBillingTermResolver.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/PublishedScheduleBillingWriter.php';

/** Disposable databases preserve actual FKs, CHECKs and triggers; never disable a financial constraint. */
function pbCloneTestDatabase(string $source,string $target,array $copyTables=[]):PDO
{
    $allowed=['published_billing_race_test','published_billing_api_payment_test','published_billing_api_core_test','fs_t14_allocation_scratch','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test','ready_billing_or05_test','or03_ledger_credit_test','school_sales_rebuild_test','payment_concern_rebuild_test','bank_reconciliation_rebuild_test','s0_decoupling_test','p1_outbox_sweeps_test'];
    if(!in_array($source,['pms_payment_db_test','pms_core_db_test'],true) || !in_array($target,$allowed,true))throw new RuntimeException('REFUSED: unexpected fixture database');
    $s=academicTestServer();
    $pdo=new PDO("mysql:host={$s['host']};port={$s['port']};charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions());academicTestApplySession($pdo);
    $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name=?');$q->execute([$target]);
    if((int)$q->fetchColumn()!==0)throw new RuntimeException('REFUSED: fixture database already exists; inspect it first');
    $q=$pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema=? AND table_type='BASE TABLE' ORDER BY table_name");$q->execute([$source]);$tables=$q->fetchAll(PDO::FETCH_COLUMN);
    if($tables===[])throw new RuntimeException('REFUSED: source schema is missing');
    $q=$pdo->prepare('SELECT table_name,referenced_table_name,referenced_table_schema FROM information_schema.key_column_usage WHERE table_schema=? AND referenced_table_name IS NOT NULL');$q->execute([$source]);$dependencies=[];
    foreach($q->fetchAll() as $fk){if($fk['referenced_table_schema']!==$source)throw new RuntimeException('REFUSED: cross-database FK in fixture source');if($fk['table_name']!==$fk['referenced_table_name'])$dependencies[$fk['table_name']][]=$fk['referenced_table_name'];}
    $order=[];$pending=$tables;
    while($pending!==[]){$progress=false;foreach($pending as $i=>$table){if(array_diff($dependencies[$table]??[],$order)===[]){$order[]=$table;unset($pending[$i]);$progress=true;}}if(!$progress)throw new RuntimeException('REFUSED: cyclic fixture schema needs an explicit migration order');}
    $pdo->exec("CREATE DATABASE `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try{
        $pdo->exec("USE `$target`");
        foreach($order as $table){
            if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table))throw new RuntimeException('REFUSED: unexpected table name');
            $ddl=$pdo->query("SHOW CREATE TABLE `$source`.`$table`")->fetch(PDO::FETCH_NUM)[1];
            $pdo->exec(str_replace("`$source`.","`$target`.",$ddl));
            if(in_array($table,$copyTables,true))$pdo->exec("INSERT INTO `$target`.`$table` SELECT * FROM `$source`.`$table`");
        }
        $q=$pdo->prepare('SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema=? ORDER BY trigger_name');$q->execute([$source]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $trigger){$row=$pdo->query("SHOW CREATE TRIGGER `$source`.`$trigger`")->fetch();$ddl=$row['SQL Original Statement'];$pdo->exec(str_replace("`$source`.","`$target`.",$ddl));}
        if($source==='pms_payment_db_test')$pdo->exec('INSERT INTO academic_calendar_lock(lock_id) VALUES(1)');
        return $pdo;
    }catch(Throwable $e){$pdo->exec("DROP DATABASE `$target`");throw $e;}
}

function pbDropTestDatabase(PDO $pdo,string $target):void
{
    if(!in_array($target,['published_billing_race_test','published_billing_api_payment_test','published_billing_api_core_test','fs_t14_allocation_scratch','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test','ready_billing_or05_test','or03_ledger_credit_test','school_sales_rebuild_test','payment_concern_rebuild_test','bank_reconciliation_rebuild_test','s0_decoupling_test','p1_outbox_sweeps_test'],true))throw new RuntimeException('REFUSED: unexpected fixture cleanup target');
    if($pdo->inTransaction())$pdo->rollBack();
    $pdo->exec("DROP DATABASE `$target`");
}

function pbCommittedFixture(PDO $pdo):array
{
    $k=new ScheduleKit($pdo);$ay=$k->year('2609-2610');$term=$k->term($ay,'1st','PB13 committed synthetic term','2609-08-01','2609-12-20');$tid=(int)$term['academic_term_id'];$k->open($tid);
    $group=$k->group('PB13 committed synthetic group');
    $a=$k->breakdown((int)$group['fee_catalog_group_id'],'PB13 standard');$b=$k->breakdown((int)$group['fee_catalog_group_id'],'PB13 one-time');
    $r=$k->post('create_draft',['data'=>['academic_term_id'=>$tid,'fee_catalog_group_id'=>$group['fee_catalog_group_id'],'reason'=>'Synthetic race/API fixture','all_programs'=>true,'programs'=>[],'all_year_levels'=>true,'year_levels'=>[],'lines'=>[
        ['fee_id'=>$a,'amount'=>'12.34','behavior'=>'Standard','programs'=>null,'year_levels'=>null],['fee_id'=>$b,'amount'=>'3.21','behavior'=>'One-Time','programs'=>null,'year_levels'=>null]]]]);
    if($r['status']!==200)throw new RuntimeException('Committed synthetic draft refused');$v=$r['body']['data'];
    $r=$k->post('activate',['fee_group_version_id'=>$v['fee_group_version_id'],'data'=>['row_version'=>$v['row_version'],'confirm'=>true]]);if($r['status']!==200)throw new RuntimeException('Committed synthetic activation refused');
    $pdo->exec("INSERT INTO students(user_id,student_number,full_name,course,year_level,status) VALUES(9991399,'PB13-COMMITTED-TEST','PB13 synthetic fixture','IGNORE_THIS','4','Enrolled')");$sid=(int)$pdo->lastInsertId();
    return ['term'=>$tid,'context'=>['student_id'=>$sid,'student_number'=>'PB13-COMMITTED-TEST','full_name'=>'PB13 synthetic fixture','academic_year'=>'2609-2610','semester'=>'1st','program_code'=>'PBA','year_level'=>'1','financially_eligible'=>true,'eligibility_source'=>'synthetic','metadata'=>['program_code_canonical'=>true]]];
}
