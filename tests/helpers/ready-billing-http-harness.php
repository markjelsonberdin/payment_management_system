<?php
declare(strict_types=1);
require_once __DIR__.'/ready-billing-test-kit.php';
require_once ROOT_PATH.'/modules/payment/includes/billing/ready/ReadyBillingFactory.php';

/** Real auth, real session files, real CGI requests, disposable synthetic Payment/Core schemas. */
final class ReadyBillingHttpHarness
{
    public PDO $core;
    public PDO $payment;
    public string $dir;
    public string $fixturePath;
    public int $term;
    public array $users=[];
    public array $sessions=[];
    private int $requestNo=0;
    public function __construct(bool $ui=false)
    {
        $this->core=pbCloneTestDatabase('pms_core_db_test','published_billing_api_core_test',['roles','role_permissions','system_settings']);
        // Jay approved 2026-12-04 resume: synthetic clone-only module visibility for page QA.
        // No financial operation grant and no source Core/production change.
        $this->core->prepare("INSERT IGNORE INTO roles(role_key,label,description,is_system) VALUES('accounting_manager','Accounting Manager','Accounting supervision',1)")->execute();
        foreach(['accounting_officer','accounting_admin','accounting_manager'] as $role)
            $this->core->prepare("INSERT INTO role_permissions(role_key,module_key,granted) VALUES(?,'payment',1) ON DUPLICATE KEY UPDATE granted=VALUES(granted)")->execute([$role]);
        $this->core->prepare("INSERT INTO role_permissions(role_key,module_key,granted) VALUES('accounting_manager','billing.bulk.view',1),('accounting_manager','billing.bulk.approve',1) ON DUPLICATE KEY UPDATE granted=VALUES(granted)")->execute();
        try{$this->payment=pbCloneTestDatabase('pms_payment_db_test','ready_billing_api_test');}catch(Throwable $e){pbDropTestDatabase($this->core,'published_billing_api_core_test');throw $e;}
        $this->dir=sys_get_temp_dir().'/ready-http-'.bin2hex(random_bytes(8));mkdir($this->dir,0700);$this->fixturePath=$this->dir.'/cohort.json';
        rbApply($this->payment,'ready_billing_api_test');$f=pbCommittedFixture($this->payment);$this->term=$f['term'];$rows=[];
        if($ui){
            foreach([['PBA','1',42,'freshman'],['PBA','2',35,'freshman'],['PBB','1',32,'freshman'],['PBC','1',28,'transferee']] as[$program,$year,$n,$admission]){
                for($i=0;$i<$n;$i++){$row=rbStudent($this->payment,count($rows)+1,$program,$year,$admission);if($program==='PBC')$row['program_name']='BS Secondary Education';
                    if($program==='PBA'&&$year==='2'||$program==='PBB')$this->payment->prepare("INSERT INTO billing(student_id,billing_type,academic_year,semester,total_amount,remaining_balance,billing_status) VALUES(?,'Assessment','2608-2609',?,'10.00','10.00','Unpaid')")->execute([$row['student_id'],$program==='PBB'?'1st':'2nd']);
                    $rows[]=$row;
                }
            }
            for($i=0;$i<3;$i++)$rows[]=rbStudent($this->payment,200+$i,'PBA',null);
            $k=new ScheduleKit($this->payment);$mapped=PublishedBillingTermResolver::fromPdo($this->payment)->resolve($this->term);$group=$mapped['schedule']['groups'][0];$gid=(int)$group['fee_catalog_group_id'];
            $k->catalogue->updateGroup($gid,ScheduleKit::cid(),['group_name'=>'Miscellaneous','reason'=>'Synthetic UI fixture'],$k->admin);
            $one=$group['lines'][0]['fee_id'];$two=$group['lines'][1]['fee_id'];
            rbPublish($k,$this->term,$gid,[['fee_id'=>$one,'amount'=>'2500.00','behavior'=>'Standard','programs'=>null,'year_levels'=>['1']],['fee_id'=>$two,'amount'=>'1950.00','behavior'=>'Standard','programs'=>null,'year_levels'=>['2']]]);
            $lab=$k->group('Laboratory');$fee=$k->breakdown((int)$lab['fee_catalog_group_id'],'Laboratory');rbPublish($k,$this->term,(int)$lab['fee_catalog_group_id'],[['fee_id'=>$fee,'amount'=>'1000.00','behavior'=>'Standard','programs'=>null,'year_levels'=>null]]);
        }else{for($i=1;$i<=2;$i++)$rows[]=rbStudent($this->payment,$i,'PBA');}
        rbFixtureWrite($this->fixturePath,$this->term,$rows);
        foreach(['accounting_officer','accounting_admin','accounting_manager','cashier','mis_admin','student']as$i=>$role){
            $id=9991410+$i;$name='Ready synthetic '.$role;
            $this->core->prepare("INSERT INTO users(id,username,email,password_hash,full_name,role_key,status,must_change_password,password_changed_at) VALUES(?,?,?,?,?,?,'active',0,NOW())")
                ->execute([$id,'ready-'.$role,'ready-'.$role.'@example.invalid','$2y$10$'.str_repeat('x',53),$name,$role]);
            $sid=bin2hex(random_bytes(16));$token=bin2hex(random_bytes(32));$session=['user_id'=>$id,'user_name'=>$name,'user_role'=>$role,'user_role_key'=>$role,'login_at'=>time(),'last_activity'=>time(),'csrf_token'=>$token];
            $encoded='';foreach($session as$key=>$value)$encoded.=$key.'|'.serialize($value);file_put_contents($this->dir.'/sess_'.$sid,$encoded);
            $this->sessions[$role]=['id'=>$sid,'token'=>$token];$this->users[$role]=$id;
        }
    }
    public function environment():array
    {
        $s=academicTestServer();$env=[];foreach(['SystemRoot','SYSTEMROOT','WINDIR','PATH','Path','TEMP','TMP','COMSPEC']as$key)if(getenv($key)!==false)$env[$key]=getenv($key);
        return $env+['SMS2_DB_HOST'=>$s['host'],'SMS2_DB_PORT'=>$s['port'],'SMS2_DB_DATABASE'=>'published_billing_api_core_test','SMS2_DB_USER'=>$s['user'],'SMS2_DB_PASS'=>$s['pass'],
            'PAYMENT_DB_HOST'=>$s['host'],'PAYMENT_DB_PORT'=>$s['port'],'PAYMENT_DB_DATABASE'=>'ready_billing_api_test','PAYMENT_DB_USER'=>$s['user'],'PAYMENT_DB_PASS'=>$s['pass'],
            'APP_ENV'=>'test','PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED'=>'true','PAYMENT_READY_BILLING_FIXTURES_ENABLED'=>'true','PAYMENT_READY_BILLING_FIXTURE_FILE'=>$this->fixturePath,'SMS2_APP_KEY'=>'','SMS2_BASE_URL'=>'http://127.0.0.1:8813'];
    }
    public function request(?string $role,array $input=[],bool $csrf=true,string $method='POST',string $path='/modules/payment/api/accounting/ready-to-bill.php'):array
    {
        $cgi=(string)(getenv('RBAC_EV_PHP_CGI')?:'C:/xampp/php/php-cgi.exe');if(!is_file($cgi))throw new RuntimeException('BLOCKED: real PHP CGI required');
        $query=$method==='GET'?http_build_query($input):'';$body=$method==='POST'?json_encode($input,JSON_THROW_ON_ERROR):'';$base=$this->dir.'/request-'.++$this->requestNo;
        $env=$this->environment()+['GATEWAY_INTERFACE'=>'CGI/1.1','SERVER_PROTOCOL'=>'HTTP/1.1','SERVER_SOFTWARE'=>'ready-cgi','REDIRECT_STATUS'=>'200','REQUEST_METHOD'=>$method,
            'SCRIPT_FILENAME'=>ROOT_PATH.$path,'SCRIPT_NAME'=>$path,'PHP_SELF'=>$path,'REQUEST_URI'=>$path.($query!==''?'?'.$query:''),'QUERY_STRING'=>$query,'DOCUMENT_ROOT'=>ROOT_PATH,
            'SERVER_NAME'=>'localhost','SERVER_PORT'=>'8813','HTTP_HOST'=>'127.0.0.1:8813','REMOTE_ADDR'=>'127.0.0.1','REMOTE_PORT'=>'50000','HTTP_ACCEPT'=>'application/json','HTTP_USER_AGENT'=>'Ready synthetic native regression',
            'CONTENT_TYPE'=>'application/json','CONTENT_LENGTH'=>(string)strlen($body)];
        if($role!==null){$env['HTTP_COOKIE']='SMS2SESSID='.$this->sessions[$role]['id'];if($csrf)$env['HTTP_X_CSRF_TOKEN']=$this->sessions[$role]['token'];}
        file_put_contents($base.'.in',$body);
        $p=proc_open([$cgi,'-d','session.save_path='.$this->dir,'-d','display_errors=0','-d','log_errors=1','-d','error_log='.$base.'.err'],
            [0=>['file',$base.'.in','r'],1=>['file',$base.'.out','w'],2=>['file',$base.'.err','a']],$pipes,ROOT_PATH,$env,['bypass_shell'=>true]);
        if(!is_resource($p))throw new RuntimeException('Cannot start CGI');$exit=proc_close($p);$raw=(string)file_get_contents($base.'.out');
        [$headers,$payload]=array_pad(preg_split('/\r?\n\r?\n/',$raw,2),2,'');$status=preg_match('/^Status:\s*(\d+)/mi',$headers,$m)?(int)$m[1]:(preg_match('/^Location:/mi',$headers)?302:200);
        if($exit!==0)throw new RuntimeException('CGI execution failed: '.file_get_contents($base.'.err'));
        return ['status'=>$status,'body'=>json_decode($payload,true),'raw'=>$payload,'headers'=>$headers,'errors'=>(string)file_get_contents($base.'.err')];
    }
    public function cleanup():void
    {
        pbDropTestDatabase($this->payment,'ready_billing_api_test');pbDropTestDatabase($this->core,'published_billing_api_core_test');
        foreach(glob($this->dir.'/*')?:[]as$file)if(is_file($file))unlink($file);rmdir($this->dir);
    }
}
