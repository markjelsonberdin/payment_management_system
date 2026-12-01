<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/published-billing-test-db.php';
$args=getopt('',['database:','input:','ready:','go:','timeout:']);
if(($args['database']??'')!=='published_billing_race_test')throw new RuntimeException('REFUSED: wrong race database');
$s=academicTestServer();$pdo=new PDO("mysql:host={$s['host']};port={$s['port']};dbname=published_billing_race_test;charset=utf8mb4",$s['user'],$s['pass'],academicTestPdoOptions());academicTestApplySession($pdo);
$timeout=(int)($args['timeout']??10);$pdo->exec('SET SESSION innodb_lock_wait_timeout='.max(1,min(10,$timeout)));
$fixture=json_decode((string)file_get_contents($args['input']),true,512,JSON_THROW_ON_ERROR);
putenv('APP_ENV=test');putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');
file_put_contents($args['ready'],(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
$deadline=microtime(true)+15;
while(!is_file($args['go'])){if(microtime(true)>$deadline)throw new RuntimeException('Race barrier timed out');usleep(10000);}
try{$r=(new PublishedScheduleBillingWriter($pdo,PublishedBillingTermResolver::fromPdo($pdo)))->generate((int)$fixture['term'],$fixture['context'],990801);echo json_encode(['outcome'=>$r['outcome']]).PHP_EOL;}
catch(PublishedBillingException $e){echo json_encode(['error'=>$e->errorCode,'status'=>$e->httpStatus,'message'=>$e->getMessage()]).PHP_EOL;}
