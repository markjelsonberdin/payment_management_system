<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$node=getenv('FS_T14_NODE')?:'node';
$probe=@proc_open([$node,'--version'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
if(!is_resource($probe)){echo "SKIP: node not found\n";exit(77);}
stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
if(proc_close($probe)!==0){echo "SKIP: node not found\n";exit(77);}
$process=proc_open([$node,__DIR__.'/helpers/cashier-money-format-check.js',dirname(__DIR__)],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
if(!is_resource($process))throw new RuntimeException('Node test could not start');
echo stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
if($error!=='')fwrite(STDERR,$error);
exit($code===0?0:1);
