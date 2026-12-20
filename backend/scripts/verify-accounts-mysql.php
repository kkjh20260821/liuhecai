<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,MySqlStore,AccountStore,AccountDirectory,AccountWorker,AccountException,AuthService,InvitationService,QuickTaskService,IssueCatalog};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function adb_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function adb_constraint(callable $f,string $label):void{try{$f();}catch(PDOException $e){adb_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Constraint accepted '.$label);}
$pdo=database_connection();$tag='acct_'.bin2hex(random_bytes(8));$pdo->beginTransaction();
try{
    $insert=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','BOSS','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
    $insert->execute([$tag.'@example.test','Parent']);$parent=(int)$pdo->lastInsertId();$insert->execute([$tag.'child@example.test','Child']);$child=(int)$pdo->lastInsertId();
    $profile=$pdo->prepare("INSERT INTO account_profiles(account_id,public_id,roles,permissions) VALUES (?,?,'[]','[]')");$profile->execute([$parent,$tag]);
    adb_constraint(fn()=>$profile->execute([$child,$tag]),'stable public identity cannot duplicate');
    adb_constraint(fn()=>$profile->execute([0,$tag.'missing']),'profile must reference existing login');
    adb_constraint(fn()=>$pdo->exec("UPDATE account_profiles SET reward_rate=101 WHERE account_id=$parent"),'reward rate bounded');
    adb_constraint(fn()=>$pdo->exec("UPDATE account_profiles SET permissions='{}' WHERE account_id=$parent"),'permissions require array');
    adb_constraint(fn()=>$pdo->exec("UPDATE account_profiles SET revision=0 WHERE account_id=$parent"),'revision must be positive');
    $draft=$pdo->prepare("INSERT INTO invite_account_drafts(draft_id,owner_account_id,reserved_login,created_at,expires_at) VALUES (?,?,?,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))");$draft->execute([$tag,$parent,$tag.'reserved@example.test']);
    adb_constraint(fn()=>$draft->execute([$tag.'duplicate',$child,$tag.'reserved@example.test']),'reserved login globally unique');
    adb_constraint(fn()=>$pdo->exec("UPDATE invite_account_drafts SET consumed_at=UTC_TIMESTAMP(6) WHERE draft_id='$tag'"),'partial draft consumption rejected');
    $pdo->exec("UPDATE invite_account_drafts SET consumed_at=UTC_TIMESTAMP(6),invited_account_id=$child,request_hash=UNHEX(SHA2('payload',256)),password_proof='validation-hash' WHERE draft_id='$tag'");
    adb_constraint(fn()=>$pdo->exec("UPDATE invite_account_drafts SET invited_account_id=$parent WHERE draft_id='$tag'"),'cannot invite own identity');
    adb_constraint(fn()=>$pdo->exec("UPDATE invite_account_drafts SET expires_at=created_at WHERE draft_id='$tag'"),'draft expiry must follow creation');
}finally{$pdo->rollBack();}
$root=new MySqlStore();$before=$root->read();
try{
    $root->update(fn($s)=>JsonStore::upgrade(JsonStore::seed()));$svc=new InvitationService($root);$otherRoot=new MySqlStore();$other=new InvitationService($otherRoot);
    $d=$svc->draft('demo-account');adb_check($other->draft('demo-account')==$d,'draft reservation survives independent connection');
    $input=['draftId'=>$d['draftId'],'name'=>'MySQL child','password'=>'MySQLAccount_123','confirmPassword'=>'MySQLAccount_123','rewardRate'=>0,'planCode'=>'TRIAL'];
    $a=$other->register('demo-account',$input);adb_check($svc->register('demo-account',$input)==$a,'consumed draft replays across connections');
    adb_check(count(AccountDirectory::all($root->read()))===2&&$svc->listing('demo-account')['summary']['usedInviteCount']===1,'identity slot and receipt commit together');
    $left=new AccountStore($root,$a['id']);$right=new AccountStore($otherRoot,$a['id']);$primary=new AccountStore($root,'demo-account');
    $left->update(function($s){$s['issueSettings']['macau']='12:34';return $s;});
    adb_check($right->read()['issueSettings']['macau']==='12:34'&&$primary->read()['issueSettings']['macau']==='17:30','account settings persist across connections without changing primary');
    $snapshot=$root->read();try{$left->update(function($s){$s['salespersons']=[];throw new RuntimeException('rollback');});}catch(RuntimeException){}
    adb_check($otherRoot->read()===$snapshot,'account transaction failure rolls back root state');
    $task=['taskId'=>'mysql-account-task','rawText'=>'特码 01 各10','salespersonId'=>'manager','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($left->read(),'MACAU')['issueNumber']];
    (new QuickTaskService($left))->enqueue($a['id'],$task);(new AccountWorker($otherRoot))->tick();(new AccountWorker(new MySqlStore()))->tick();(new AccountWorker($root))->tick();
    adb_check((new QuickTaskService($right))->detail($a['id'],$task['taskId'])['status']==='SUCCESS'&&count($right->read()['orders'])===1,'worker resumes account queue through new database connections');
    adb_check($primary->read()['orders']===[],'async child order never reaches primary partition');
    $other->adminStatus('admin',$a['id'],['status'=>'DISABLED','revision'=>1]);
    try{$left->update(fn($s)=>$s);throw new RuntimeException('disabled write accepted');}catch(AccountException $e){adb_check($e->errorCode==='ACCOUNT_DISABLED','status rechecked under same transaction as business write');}
    $snapshot=$root->read();try{$svc->adminStatus('admin',$a['id'],['status'=>'ACTIVE','revision'=>1]);throw new RuntimeException('stale accepted');}catch(AccountException $e){adb_check($e->errorCode==='ACCOUNT_CHANGED','stale status revision rejected');}
    adb_check($root->read()===$snapshot,'stale account update leaves audit and sessions unchanged');
}finally{$root->update(fn($s)=>$before);}
adb_check($root->read()===$before,'temporary database state restored');echo "PASSED $passed MySQL account assertions.\n";
