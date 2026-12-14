<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/module-controls.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentPersonnelService.php';

$checks = 0;
function pcheck(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
// Keep password-policy reads deterministic and confined to this SQLite fixture.
// smsSetting() otherwise opens the application's shared MySQL connection.
$GLOBALS['__sms_settings_cache'] = ['min_password_length' => '8'];
function pdb(): PDO {
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, email TEXT UNIQUE,
      password_hash TEXT, full_name TEXT, role_key TEXT, status TEXT DEFAULT 'active', must_change_password INTEGER DEFAULT 0,
      failed_login_attempts INTEGER DEFAULT 0, locked_until TEXT, password_changed_at TEXT, last_login_at TEXT, last_seen_at TEXT,
      created_at TEXT, updated_at TEXT)");
    $p->exec('CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, updated_at TEXT)');
    $p->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, user_name TEXT,
      role_key TEXT, action TEXT, module_key TEXT, entity_type TEXT, entity_id INTEGER, detail TEXT,
      before_state TEXT, after_state TEXT, correlation_id TEXT UNIQUE, ip_address TEXT, user_agent TEXT,
      created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    return $p;
}
function svc(PDO $p): PaymentPersonnelService {
    return new PaymentPersonnelService($p, new StructuredActivityAuditWriter($p),
        static fn(int $id): int => smsBumpUserKickEpoch($p, $id));
}
function actor(): array { return ['id'=>99,'name'=>'MIS Admin','role'=>'mis_admin']; }
function personnelRow(PDO $p, int $id): array {
    $q=$p->prepare('SELECT full_name,username,email,role_key,status FROM users WHERE id=?');$q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}
function personnelAuditCount(PDO $p, int $id): int {
    $q=$p->prepare('SELECT COUNT(*) FROM activity_logs WHERE entity_type=\'payment_user\' AND entity_id=?');$q->execute([$id]);
    return (int)$q->fetchColumn();
}
function persistedKickEpoch(PDO $p, int $id): int {
    $q=$p->prepare('SELECT setting_value FROM system_settings WHERE setting_key=?');
    $q->execute([smsUserKickEpochKey($id)]);
    $generation=$q->fetchColumn();
    return $generation===false?0:(int)$generation;
}
function addUser(PDO $p, string $role, string $name): int {
    $q=$p->prepare("INSERT INTO users (username,email,password_hash,full_name,role_key,status,must_change_password,
      failed_login_attempts,locked_until,created_at,updated_at) VALUES (?,?,?,?,?,'active',0,0,NULL,?,?)");
    $q->execute([$name,$name.'@example.test',password_hash('Old!Pass1234',PASSWORD_DEFAULT),$name,$role,'2026-10-04 10:00:00','2026-10-04 10:00:00']);
    return (int)$p->lastInsertId();
}

$policy = smsPasswordPolicy();
pcheck($policy['min'] === 8, 'Personnel fixture must use its isolated password-policy setting');
$p=pdb(); $s=svc($p);
$manager=addUser($p,'accounting_manager','manager1'); $admin=addUser($p,'accounting_admin','admin1'); $officer=addUser($p,'accounting_officer','officer1'); $cashier=addUser($p,'cashier','cashier1');
foreach(['mis_admin','student','superadmin','registrar','faculty','finance','payment_admin','unknown'] as $i=>$role) addUser($p,$role,'outside'.$i);
pcheck(count($s->list())===4,'Accounting Manager, Admin, Officer, and Cashier are the managed roles');
pcheck(PaymentPersonnelService::isManagedRole('accounting_manager'),'Accounting Manager can be provisioned by MIS');
foreach(PaymentPersonnelService::MANAGED_ROLES as $i=>$role){
    $r=$s->create(['full_name'=>'Created User '.$i,'username'=>'created'.$i,'email'=>'created'.$i.'@example.test',
      'role_key'=>$role,'password'=>'Strong!Pw9'.$i,'password_confirm'=>'Strong!Pw9'.$i],actor());
    pcheck($r['user_id']>0,'Managed role creation failed');
}
foreach(['mis_admin','student','superadmin','registrar','faculty','finance','payment_admin','unknown'] as $role){
    try{$s->create(['full_name'=>'Attack','username'=>'attack'.md5($role),'email'=>md5($role).'@example.test',
      'role_key'=>$role,'password'=>'Strong!Pw99','password_confirm'=>'Strong!Pw99'],actor());pcheck(false,'Forbidden role created');}
    catch(DomainException $e){pcheck($e->getMessage()==='PAYMENT_USER_ROLE_FORBIDDEN','Wrong role denial');}
}
try{$s->updateProfile(['user_id'=>$cashier,'full_name'=>'Attack','username'=>'cashier1','email'=>'cashier1@example.test','permissions'=>['*']],actor());pcheck(false,'Permission injection accepted');}
catch(InvalidArgumentException $e){pcheck(str_contains($e->getMessage(),'Unsupported request field'),'Protected field not rejected');}

$editTarget=addUser($p,'cashier','edit_target');
$profileOnly=['user_id'=>$editTarget,'full_name'=>'Edited Target','username'=>'edited_target','email'=>'edited_target@example.test'];
$beforeAuditCount=personnelAuditCount($p,$editTarget);
$profileResult=$s->updatePersonnel($profileOnly,actor(),true,false);
$profileRow=personnelRow($p,$editTarget);
pcheck($profileResult['profile_changed']===true&&!$profileResult['role_changed'],'Profile-only update result was incorrect');
pcheck($profileRow['full_name']==='Edited Target'&&$profileRow['username']==='edited_target'
    &&$profileRow['email']==='edited_target@example.test'&&$profileRow['role_key']==='cashier','Profile-only update persisted unexpected fields');
$profileActions=$p->query("SELECT action FROM activity_logs WHERE entity_type='payment_user' AND entity_id=$editTarget ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
pcheck(count($profileActions)===$beforeAuditCount+1&&end($profileActions)==='PAYMENT_USER_UPDATED','Profile-only update did not write exactly one profile audit');

$combined=['user_id'=>$editTarget,'full_name'=>'Combined Target','username'=>'combined_target','email'=>'combined_target@example.test','role_key'=>'accounting_admin'];
$combinedGenerationBefore=persistedKickEpoch($p,$editTarget);
$combinedResult=$s->updatePersonnel($combined,actor(),true,true);
$combinedRow=personnelRow($p,$editTarget);
pcheck($combinedResult['profile_changed']===true&&$combinedResult['role_changed']===true,'Combined update result omitted a requested change');
pcheck($combinedRow['full_name']==='Combined Target'&&$combinedRow['username']==='combined_target'
    &&$combinedRow['email']==='combined_target@example.test'&&$combinedRow['role_key']==='accounting_admin','Combined profile and role update did not persist together');
$combinedGenerationAfter=persistedKickEpoch($p,$editTarget);
pcheck($combinedGenerationAfter>$combinedGenerationBefore,
    'Successful atomic combined role change did not advance the persisted session generation');
$combinedActions=$p->query("SELECT action FROM activity_logs WHERE entity_type='payment_user' AND entity_id=$editTarget ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
pcheck($combinedActions===['PAYMENT_USER_ROLE_CHANGED','PAYMENT_USER_UPDATED'],'Combined update did not emit both established audit events');

$profileBeforeRoleOnly=personnelRow($p,$editTarget);$roleOnlyAuditCount=personnelAuditCount($p,$editTarget);
$roleOnlyGenerationBefore=persistedKickEpoch($p,$editTarget);
$roleOnly=$s->updatePersonnel(['user_id'=>$editTarget,'role_key'=>'cashier'],actor(),false,true);
$roleOnlyRow=personnelRow($p,$editTarget);
pcheck(!$roleOnly['profile_changed']&&$roleOnly['role_changed']&&$roleOnlyRow['role_key']==='cashier',
    'Role-only update was not preserved for an actor with role-assignment authority');
pcheck($roleOnlyRow['full_name']===$profileBeforeRoleOnly['full_name']
    &&$roleOnlyRow['username']===$profileBeforeRoleOnly['username']&&$roleOnlyRow['email']===$profileBeforeRoleOnly['email'],
    'Role-only update changed profile fields');
pcheck(personnelAuditCount($p,$editTarget)===$roleOnlyAuditCount+1,'Role-only update emitted an incorrect audit count');
$roleOnlyGenerationAfter=persistedKickEpoch($p,$editTarget);
pcheck($roleOnlyGenerationAfter>$roleOnlyGenerationBefore,
    'Successful atomic role-only change did not advance the persisted session generation');
$roleOnlyActions=$p->query("SELECT action FROM activity_logs WHERE entity_type='payment_user' AND entity_id=$editTarget ORDER BY id DESC LIMIT 1")->fetchAll(PDO::FETCH_COLUMN);
pcheck($roleOnlyActions===['PAYMENT_USER_ROLE_CHANGED'],'Role-only update emitted a profile-change audit event');

$stableRow=personnelRow($p,$editTarget);$stableAuditCount=personnelAuditCount($p,$editTarget);
$stableGeneration=persistedKickEpoch($p,$editTarget);
try{$s->updatePersonnel(array_merge($combined,['full_name'=>'Must Not Persist']),actor(),false,true);pcheck(false,'Combined update accepted without profile-update permission');}
catch(DomainException $e){pcheck($e->getMessage()==='PAYMENT_USER_PROFILE_UPDATE_FORBIDDEN','Missing profile permission returned the wrong safe error');}
pcheck(personnelRow($p,$editTarget)===$stableRow&&personnelAuditCount($p,$editTarget)===$stableAuditCount,'Missing profile permission partially changed role or audit');
try{$s->updatePersonnel(array_merge($combined,['full_name'=>'Must Not Persist','role_key'=>'mis_admin']),actor(),true,true);pcheck(false,'Forbidden role accepted in combined update');}
catch(DomainException $e){pcheck($e->getMessage()==='PAYMENT_USER_ROLE_FORBIDDEN','Forbidden role returned the wrong safe error');}
pcheck(personnelRow($p,$editTarget)===$stableRow&&personnelAuditCount($p,$editTarget)===$stableAuditCount,'Forbidden role partially changed profile or audit');
try{$s->updatePersonnel(array_merge($combined,['full_name'=>'Must Not Persist','role_key'=>'cashier']),actor(),true,false);pcheck(false,'Combined update accepted without role-assignment permission');}
catch(DomainException $e){pcheck($e->getMessage()==='PAYMENT_USER_ROLE_ASSIGN_FORBIDDEN','Missing role permission returned wrong safe error');}
pcheck(personnelRow($p,$editTarget)===$stableRow&&personnelAuditCount($p,$editTarget)===$stableAuditCount,'Missing role permission partially changed profile or audit');

$noOp=$s->updatePersonnel(['user_id'=>$editTarget,'full_name'=>$stableRow['full_name'],'username'=>$stableRow['username'],
    'email'=>$stableRow['email'],'role_key'=>$stableRow['role_key']],actor(),true,true);
pcheck($noOp['changed']===false&&personnelRow($p,$editTarget)===$stableRow,'No-op edit changed persisted personnel state');
pcheck(personnelAuditCount($p,$editTarget)===$stableAuditCount,'No-op edit emitted misleading audit events');

$p->exec("CREATE TRIGGER fail_personnel_role_audit BEFORE INSERT ON activity_logs
    WHEN NEW.action='PAYMENT_USER_ROLE_CHANGED' BEGIN SELECT RAISE(ABORT,'synthetic audit failure'); END");
$auditFailed=false;
try{$s->updatePersonnel(array_merge($combined,['full_name'=>'Audit Rollback','username'=>'audit_rollback',
    'email'=>'audit_rollback@example.test','role_key'=>'accounting_admin']),actor(),true,true);}
catch(Throwable $e){$auditFailed=true;}
pcheck($auditFailed,'Role audit failure did not abort combined update');
$p->exec('DROP TRIGGER fail_personnel_role_audit');
pcheck(personnelRow($p,$editTarget)===$stableRow,'Role audit failure did not roll back profile and role');
pcheck(personnelAuditCount($p,$editTarget)===$stableAuditCount,'Role audit failure left a partial profile audit');
pcheck(persistedKickEpoch($p,$editTarget)===$stableGeneration,'Role audit failure did not roll back persisted session generation');

$failingService=new PaymentPersonnelService($p,new StructuredActivityAuditWriter($p),static function(int $id) use($p): int {
    $p->exec('INSERT INTO unavailable_session_store (user_id) VALUES (' . $id . ')'); return 0;
});
$databaseWriteFailed=false;
try{$failingService->updatePersonnel(array_merge($combined,['full_name'=>'Write Rollback','username'=>'write_rollback',
    'email'=>'write_rollback@example.test','role_key'=>'accounting_admin']),actor(),true,true);}
catch(PDOException $e){$databaseWriteFailed=true;}
pcheck($databaseWriteFailed,'Session-generation database write failure did not abort combined update');
pcheck(personnelRow($p,$editTarget)===$stableRow,'Database write failure did not roll back profile and role');
pcheck(personnelAuditCount($p,$editTarget)===$stableAuditCount,'Database write failure left audit events');
pcheck(persistedKickEpoch($p,$editTarget)===$stableGeneration,'Session-generation write failure changed the persisted session generation');

$targetEpochKey=$p->quote(smsUserKickEpochKey($editTarget));
$p->exec("CREATE TRIGGER fail_actual_personnel_epoch_write BEFORE INSERT ON system_settings
    WHEN NEW.setting_key=$targetEpochKey BEGIN SELECT RAISE(ABORT,'synthetic actual session-generation storage failure'); END");
$actualEpochWriteError=null;
try {
    // svc() uses the real smsBumpUserKickEpoch() callback and this PDO connection.
    $s->updatePersonnel(array_merge($combined,['full_name'=>'Trigger Rollback','username'=>'trigger_rollback',
        'email'=>'trigger_rollback@example.test','role_key'=>'accounting_admin']),actor(),true,true);
} catch (Throwable $e) {
    $actualEpochWriteError=$e;
} finally {
    $p->exec('DROP TRIGGER IF EXISTS fail_actual_personnel_epoch_write');
}
pcheck($actualEpochWriteError instanceof PDOException,'Actual session-generation storage trigger did not fail the atomic update');
pcheck(str_contains($actualEpochWriteError->getMessage(),'synthetic actual session-generation storage failure'),
    'Atomic update failed before reaching the actual session-generation storage trigger');
$afterActualEpochFailure=personnelRow($p,$editTarget);
pcheck($afterActualEpochFailure['full_name']===$stableRow['full_name']
    &&$afterActualEpochFailure['username']===$stableRow['username']
    &&$afterActualEpochFailure['email']===$stableRow['email'],'Actual generation-write failure did not roll back the profile');
pcheck($afterActualEpochFailure['role_key']===$stableRow['role_key'],'Actual generation-write failure did not roll back the role');
pcheck(persistedKickEpoch($p,$editTarget)===$stableGeneration,
    'Actual generation-write failure changed the persisted session generation');
pcheck(personnelAuditCount($p,$editTarget)===$stableAuditCount,
    'Actual generation-write failure left audit events from the failed transaction');

$apiSource=(string)file_get_contents(ROOT_PATH.'/modules/payment/api/mis_admin/payment-users.php');
pcheck(str_contains($apiSource,"case 'update_personnel'")&&str_contains($apiSource,"paymentEffectivePermission(getCurrentUserRoleKey(), 'payment_users.update')"),
    'Atomic update API must enforce profile permission when profile fields are included');
pcheck(str_contains($apiSource,"paymentEffectivePermission(getCurrentUserRoleKey(), 'payment_users.role.assign')")
    &&str_contains($apiSource,'$service->updatePersonnel($input, $actor, $hasProfile, $hasRole)'),
    'Atomic update API must independently enforce role permission before invoking the service');
$frontendSource=(string)file_get_contents(ROOT_PATH.'/modules/payment/assets/js/accounting-user-management.js');
$roleOnlyNoOpGuard=strpos($frontendSource,"if (!can('canUpdate') && !roleChanged)");
$atomicUpdateCall=strpos($frontendSource,"await call('update_personnel', update)");
pcheck($roleOnlyNoOpGuard!==false&&$atomicUpdateCall!==false&&$roleOnlyNoOpGuard<$atomicUpdateCall
    &&str_contains($frontendSource,"show('No changes to save.', 'info')"),
    'Role-only no-op must show informational feedback before the atomic API request');

$old=persistedKickEpoch($p,$cashier); $s->assignRole(['user_id'=>$cashier,'role_key'=>'accounting_officer'],actor()); $new=persistedKickEpoch($p,$cashier);
pcheck($new!==$old && $new>time(),'Role change did not revoke same-second sessions');
foreach(['mis_admin','superadmin','student','custom_role'] as $role){try{$s->assignRole(['user_id'=>$cashier,'role_key'=>$role],actor());pcheck(false,'Escalation accepted');}catch(DomainException $e){pcheck(true,'Escalation denied');}}

$p->prepare("UPDATE users SET status='locked',failed_login_attempts=5,locked_until='2099-01-01 00:00:00' WHERE id=?")->execute([$officer]);
$s->setAdministrativeStatus(['user_id'=>$officer],actor(),true);
$row=$p->query("SELECT status,failed_login_attempts,locked_until FROM users WHERE id=$officer")->fetch();
pcheck($row['status']==='locked'&&(int)$row['failed_login_attempts']===5&&$row['locked_until']==='2099-01-01 00:00:00','Activation changed lock state');
$before=persistedKickEpoch($p,$officer); $s->setAdministrativeStatus(['user_id'=>$officer,'reason'=>'security'],actor(),false);
$row=$p->query("SELECT status,failed_login_attempts,locked_until FROM users WHERE id=$officer")->fetch();
pcheck($row['status']==='inactive'&&(int)$row['failed_login_attempts']===5&&$row['locked_until']==='2099-01-01 00:00:00','Deactivation changed lock state');
pcheck(persistedKickEpoch($p,$officer)!==$before,'Deactivation did not revoke sessions');
$hash=$p->query("SELECT password_hash FROM users WHERE id=$officer")->fetchColumn(); $s->unlock(['user_id'=>$officer],actor());
$row=$p->query("SELECT status,failed_login_attempts,locked_until,password_hash FROM users WHERE id=$officer")->fetch();
pcheck($row['status']==='inactive'&&(int)$row['failed_login_attempts']===0&&$row['locked_until']===null,'Unlock changed administrative state');
pcheck(hash_equals($hash,$row['password_hash']),'Unlock changed password');

$p->prepare("UPDATE users SET failed_login_attempts=4,locked_until='2099-01-01 00:00:00' WHERE id=?")->execute([$admin]);
$before=persistedKickEpoch($p,$admin); $s->resetPassword(['user_id'=>$admin,'password'=>'New!Pass1234','password_confirm'=>'New!Pass1234'],actor());
$row=$p->query("SELECT failed_login_attempts,locked_until,password_hash,must_change_password FROM users WHERE id=$admin")->fetch();
pcheck((int)$row['failed_login_attempts']===4&&$row['locked_until']==='2099-01-01 00:00:00','Password reset unlocked account');
pcheck(password_verify('New!Pass1234',$row['password_hash'])&&(int)$row['must_change_password']===1,'Password reset failed');
pcheck(persistedKickEpoch($p,$admin)!==$before,'Password reset did not revoke sessions');

$events=$p->query('SELECT action,before_state,after_state,correlation_id FROM activity_logs')->fetchAll(PDO::FETCH_ASSOC);
$actions=array_column($events,'action');
foreach(['PAYMENT_USER_CREATED','PAYMENT_USER_ROLE_CHANGED','PAYMENT_USER_ACTIVATED','PAYMENT_USER_DEACTIVATED','PAYMENT_USER_UNLOCKED','PAYMENT_USER_PASSWORD_RESET'] as $a)pcheck(in_array($a,$actions,true),'Missing audit '.$a);
$json=json_encode($events); pcheck(!str_contains($json,'New!Pass1234')&&!str_contains($json,'$2y$'),'Audit leaked password material');
pcheck(count(array_unique(array_column($events,'correlation_id')))===count($events),'Correlation IDs are not unique per command');
$reset=array_values(array_filter($events,static fn($e)=>$e['action']==='PAYMENT_USER_PASSWORD_RESET'))[0];
pcheck(str_contains($reset['after_state'],'sessions_revoked'),'Audit lacks revocation linkage');

$p2=pdb();$id2=addUser($p2,'cashier','same');$loginAt=time();$g1=smsBumpUserKickEpoch($p2,$id2);pcheck($g1>$loginAt,'Legacy same-second race remains');
$sessionOne=$g1;$sessionTwo=$g1;$g2=smsBumpUserKickEpoch($p2,$id2);
pcheck($g2!==$g1,'Generation snapshot race remains');
pcheck(smsUserSessionGenerationRevoked($sessionOne,$g2,$loginAt)&&smsUserSessionGenerationRevoked($sessionTwo,$g2,$loginAt),'Two old sessions survived revocation');
pcheck(!smsUserSessionGenerationRevoked($g2,$g2,time()),'New login after revocation was rejected');
$broken=pdb();$broken->exec('DROP TABLE activity_logs');$bs=svc($broken);
try{$bs->create(['full_name'=>'No Audit','username'=>'noaudit','email'=>'noaudit@example.test','role_key'=>'cashier','password'=>'Strong!Pw88','password_confirm'=>'Strong!Pw88'],actor());pcheck(false,'Unaudited mutation committed');}
catch(Throwable $e){pcheck((int)$broken->query("SELECT COUNT(*) FROM users WHERE username='noaudit'")->fetchColumn()===0,'Audit failure did not roll back');}
echo "PASS: $checks Payment personnel security checks.\n";
