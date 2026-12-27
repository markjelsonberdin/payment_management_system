<?php
declare(strict_types=1);
require_once __DIR__.'/published-billing-test-db.php';

function pbApiChecks():void
{
    $php=(string)(getenv('SUITE_PHP_ZIP')?:'');
    if(preg_match('#^/([a-zA-Z])/(.*)$#',$php,$m))$php=strtoupper($m[1]).':/'.$m[2];
    $cgi=(string)(getenv('RBAC_EV_PHP_CGI')?:($php!==''?dirname($php).'/php-cgi.exe':''));
    if($cgi==='' || !is_file($cgi))throw new RuntimeException('BLOCKED: php-cgi is required for direct API RBAC');
    $core=pbCloneTestDatabase('pms_core_db_test','published_billing_api_core_test',['roles','role_permissions','system_settings']);
    $payment=null;$dir=sys_get_temp_dir().'/pb13-api-'.bin2hex(random_bytes(8));$files=[];
    try{
        $payment=pbCloneTestDatabase('pms_payment_db_test','published_billing_api_payment_test');
        $fixture=pbCommittedFixture($payment);
        if(!mkdir($dir,0700))throw new RuntimeException('Cannot create private CGI session directory');
        $users=[];$i=0;
        foreach(['accounting_officer','accounting_admin','cashier','mis_admin','student'] as $role){
            $id=9991310+$i++;$name='PB13 synthetic '.$role;
            $core->prepare("INSERT INTO users(id,username,email,password_hash,full_name,role_key,status,must_change_password,password_changed_at) VALUES(?,?,?,?,?,?,'active',0,NOW())")
                ->execute([$id,'pb13-'.$role,'pb13-'.$role.'@example.invalid','$2y$10$'.str_repeat('x',53),$name,$role]);
            $users[$role]=['user_id'=>$id,'user_name'=>$name,'user_role'=>$role,'user_role_key'=>$role];
        }
        $request=static function(?string $role,array $input,bool $csrf=true,string $method='POST')use($cgi,$dir,$users,&$files):array{
            $s=academicTestServer();$sessionId=bin2hex(random_bytes(16));$token=bin2hex(random_bytes(32));$sessionFile=$dir.'/sess_'.$sessionId;$body=json_encode($input,JSON_THROW_ON_ERROR);
            if($role!==null){$session=$users[$role]+['login_at'=>time(),'last_activity'=>time(),'csrf_token'=>$token];$encoded='';foreach($session as $key=>$value)$encoded.=$key.'|'.serialize($value);file_put_contents($sessionFile,$encoded);$files[]=$sessionFile;}
            $env=[];foreach(['SystemRoot','SYSTEMROOT','WINDIR','PATH','Path','TEMP','TMP','COMSPEC'] as $key)if(getenv($key)!==false)$env[$key]=getenv($key);
            $path='/modules/payment/api/accounting/published-schedule-billing.php';
            $env+=['GATEWAY_INTERFACE'=>'CGI/1.1','SERVER_PROTOCOL'=>'HTTP/1.1','SERVER_SOFTWARE'=>'pb13-cgi','REDIRECT_STATUS'=>'200','REQUEST_METHOD'=>$method,
                'SCRIPT_FILENAME'=>ROOT_PATH.$path,'SCRIPT_NAME'=>$path,'PHP_SELF'=>$path,'REQUEST_URI'=>$path,'QUERY_STRING'=>'','DOCUMENT_ROOT'=>ROOT_PATH,
                'SERVER_NAME'=>'localhost','SERVER_PORT'=>'80','HTTP_HOST'=>'localhost','REMOTE_ADDR'=>'127.0.0.1','REMOTE_PORT'=>'50000','HTTP_ACCEPT'=>'application/json','HTTP_USER_AGENT'=>'PB13 synthetic API regression',
                'CONTENT_TYPE'=>'application/json','CONTENT_LENGTH'=>(string)strlen($body),
                'SMS2_DB_HOST'=>$s['host'],'SMS2_DB_PORT'=>$s['port'],'SMS2_DB_DATABASE'=>'published_billing_api_core_test','SMS2_DB_USER'=>$s['user'],'SMS2_DB_PASS'=>$s['pass'],
                'PAYMENT_DB_HOST'=>$s['host'],'PAYMENT_DB_PORT'=>$s['port'],'PAYMENT_DB_DATABASE'=>'published_billing_api_payment_test','PAYMENT_DB_USER'=>$s['user'],'PAYMENT_DB_PASS'=>$s['pass'],
                'APP_ENV'=>'test','PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED'=>'true','SMS2_APP_KEY'=>''];
            if($role!==null)$env['HTTP_COOKIE']='SMS2SESSID='.$sessionId;
            if($csrf)$env['HTTP_X_CSRF_TOKEN']=$token;
            $in=$dir.'/in-'.$sessionId;$out=$dir.'/out-'.$sessionId;$err=$dir.'/err-'.$sessionId;array_push($files,$in,$out,$err);file_put_contents($in,$body);
            $p=proc_open([$cgi,'-d','session.save_path='.$dir,'-d','display_errors=0','-d','log_errors=1','-d','error_log='.$err],
                [0=>['file',$in,'r'],1=>['file',$out,'w'],2=>['file',$err,'a']],$pipes,ROOT_PATH,$env,['bypass_shell'=>true]);
            if(!is_resource($p))throw new RuntimeException('Cannot start CGI');$exit=proc_close($p);$raw=(string)file_get_contents($out);
            $parts=preg_split('/\r?\n\r?\n/',$raw,2);$headers=$parts[0]??'';$payload=$parts[1]??'';
            $status=preg_match('/^Status:\s*(\d+)/mi',$headers,$match)?(int)$match[1]:(preg_match('/^Location:/mi',$headers)?302:200);
            if($exit!==0)throw new RuntimeException('CGI failed: '.file_get_contents($err));
            return ['status'=>$status,'body'=>json_decode($payload,true),'raw'=>$payload,'headers'=>$headers];
        };
        $state=static fn():array=>$payment->query('SELECT (SELECT COUNT(*) FROM billing) b,(SELECT COUNT(*) FROM billing_items) i,(SELECT COUNT(*) FROM one_time_fee_ledger) o')->fetch();
        $input=['scope'=>'student','action'=>'generate','academic_term_id'=>$fixture['term'],'context'=>$fixture['context']];
        foreach(['accounting_admin','cashier','mis_admin','student',null] as $role){
            foreach(['student','group'] as $scope){
                $body=$input;$body['scope']=$scope;if($scope==='group'){$body['cohort']=[$fixture['context']];unset($body['context']);}
                $before=$state();$r=$request($role,$body);
                pbCheck($r['status']===403,'direct API '.($role??'anonymous').' denied for '.$scope.' scope');
                pbCheck($state()===$before,'direct API denial writes no billing/items/One-Time rows');
                pbCheck(!preg_match('/SQLSTATE|PDOException|Stack trace|INSERT INTO/',$r['raw']),'direct denial has safe response text');
            }
        }
        $before=$state();$r=$request('accounting_officer',$input,false);
        pbCheck($r['status']===403 && ($r['body']['error']??'')==='CSRF_INVALID','direct API Officer with bad CSRF denied');
        pbCheck($state()===$before,'bad CSRF creates no financial rows');
        $preview=$input;$preview['action']='preview';$r=$request('accounting_officer',$preview);
        pbCheck($r['status']===200 && ($r['body']['data']['amount']??'')==='15.55','direct API Officer preview reads authoritative schedule');
        pbCheck($state()===$before,'direct API preview remains financially read-only');
        pbCheck(isset($r['body']['correlation_id']) && str_contains(strtolower($r['headers']),'x-correlation-id:'),'direct API carries a request correlation ID');
        $r=$request('accounting_officer',$input);
        pbCheck($r['status']===200 && ($r['body']['data']['added_item_count']??0)===2,'direct API Officer generates Enrollment billing');
        $r=$request('accounting_officer',$input);
        pbCheck($r['status']===200 && ($r['body']['data']['outcome']??'')==='NO_CHANGE','direct API repeated generate is idempotent');
        $beforeBulk=$state();$bulk=['scope'=>'group','action'=>'generate','academic_term_id'=>$fixture['term'],'cohort'=>[$fixture['context']]];$r=$request('accounting_officer',$bulk);
        pbCheck($r['status']===409 && ($r['body']['error']??'')==='USE_OR05_READY_TO_BILL_FOR_BULK' && $state()===$beforeBulk,'direct API bulk scope redirects Officer to OR-05 Ready-to-Bill with 409');
        $r=$request('accounting_officer',$preview,true,'GET');pbCheck($r['status']===405,'direct API refuses GET');
        $invalidTerm=$input;$invalidTerm['academic_term_id']=99999999;$before=$state();$r=$request('accounting_officer',$invalidTerm);
        pbCheck($r['status']===422 && ($r['body']['error']??'')==='TERM_NOT_FOUND','direct API business refusal uses safe HTTP 422');
        pbCheck($state()===$before,'business refusal creates no financial rows');
        $audit=$core->query("SELECT detail FROM activity_logs WHERE action IN ('published_schedule_billing_preview','published_schedule_billing_generate')")->fetchAll(PDO::FETCH_COLUMN);
        pbCheck(count($audit)===4,'direct API audits successful and refused individual preview/generate calls');
        $bulkBlocked=$core->query("SELECT COUNT(*) FROM activity_logs WHERE action='access_denied' AND detail LIKE '%Published schedule billing bulk bypass blocked: group%'")->fetchColumn();
        pbCheck((int)$bulkBlocked>=1,'direct API logs blocked bulk bypass attempt in activity_logs');
        foreach($audit as $text)pbCheck(!str_contains($text,'PB13 synthetic fixture') && str_contains($text,'scope=') && str_contains($text,'outcomes='),'audit text has term/scope/counts without student names');
        pbCheck(count(array_filter($audit,static fn(string $text):bool=>str_contains($text,'"FAILED":1')))===1,'business refusal audit records a failure count');
        pbCheck($state()===['b'=>1,'i'=>2,'o'=>1] || array_map('intval',$state())===['b'=>1,'i'=>2,'o'=>1],'direct API leaves one canonical billing and one One-Time CHARGE');
    }finally{
        if($payment!==null)pbDropTestDatabase($payment,'published_billing_api_payment_test');
        pbDropTestDatabase($core,'published_billing_api_core_test');
        foreach($files as $file)if(is_file($file))unlink($file);
        if(is_dir($dir)){foreach(glob($dir.'/sess_*')?:[] as $file)if(is_file($file))unlink($file);rmdir($dir);}
    }
}
