<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function check_grant_db(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";$passed++;}
function expect_constraint(callable $operation,string $label): void {try{$operation();}catch(PDOException $e){check_grant_db(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Expected constraint failure: '.$label);}
$pdo=database_connection();$tag='schema_'.bin2hex(random_bytes(10));
$pdo->beginTransaction();
try {
    $account=$pdo->prepare("INSERT INTO accounts (login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$account->execute([$tag.'@example.test','Schema fixture']);$owner=$pdo->lastInsertId();
    $grant=$pdo->prepare("INSERT INTO accounting_grants (public_id,owner_account_id,ledger_key,code_hash,code_hint,scopes,starts_at,expires_at,created_at) VALUES (?,?,'local-ledger',UNHEX(?),'****-****-****-TEST',?,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 DAY),UTC_TIMESTAMP(6))");
    $hash=hash('sha256',random_bytes(32));$grant->execute([$tag,$owner,$hash,'["MEMBERS"]']);$id=$pdo->lastInsertId();
    check_grant_db((int)$pdo->query('SELECT COUNT(*) FROM accounting_grants WHERE id='.(int)$id)->fetchColumn()===1,'normalized grant inserted');
    expect_constraint(fn()=>$grant->execute([$tag.'_dup',$owner,$hash,'["MEMBERS"]']),'grant code hash unique');
    expect_constraint(fn()=>$grant->execute([$tag.'_empty',$owner,hash('sha256','empty'), '[]']),'empty scope array rejected');
    expect_constraint(fn()=>$grant->execute([$tag.'_object',$owner,hash('sha256','object'),'{}']),'object scopes rejected');
    expect_constraint(fn()=>$pdo->exec('UPDATE accounting_grants SET expires_at=starts_at WHERE id='.(int)$id),'zero validity interval rejected');
    $session=$pdo->prepare("INSERT INTO accounting_guest_sessions (session_hash,grant_id,scopes,created_at,expires_at) VALUES (UNHEX(?),?,'[\"MEMBERS\"]',UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 HOUR))");
    $session->execute([hash('sha256',$tag),$id]);check_grant_db((int)$pdo->query('SELECT COUNT(*) FROM accounting_guest_sessions WHERE grant_id='.(int)$id)->fetchColumn()===1,'normalized guest session inserted');
    expect_constraint(fn()=>$session->execute([hash('sha256',$tag.'_missing'),999999999999]),'session requires existing grant');
} finally { if($pdo->inTransaction())$pdo->rollBack(); }
$check=$pdo->prepare('SELECT COUNT(*) FROM accounting_grants WHERE public_id=?');$check->execute([$tag]);check_grant_db((int)$check->fetchColumn()===0,'schema fixtures rolled back');
$store=new app\support\MySqlStore();$before=$store->read();$service=new app\support\AccountingAccess($store);
try {
    $created=$service->create('validation@example.test',['scopes'=>['MEMBERS'],'startsAt'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expiresAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)]);$id=$created['grant']['id'];
    $secondStore=new app\support\MySqlStore();$secondService=new app\support\AccountingAccess($secondStore);
    check_grant_db(count(array_filter($secondService->summary('validation@example.test')['outgoing'],fn($g)=>$g['id']===$id))===1,'grant persists across MySQL connections');
    $login=$secondService->login(['accessCode'=>$created['accessCode']],'127.0.0.1');check_grant_db($login['status']===200,'grant login on MySQL state');
    preg_match('/^dfh_ledger=([^;]+)/',$login['headers']['Set-Cookie'],$m);$token=$m[1]??'';
    check_grant_db(($service->session($token)['scopes']??null)===['MEMBERS'],'guest session read from another connection');
    $service->revoke('validation@example.test',$id);check_grant_db($secondService->session($token)===null,'revocation visible across MySQL connections');
    $member=$secondStore->read()['members'][0];$ledger=new app\support\AdminFinance($secondStore);
    $receipt=$ledger->wallet($member['id'],'recharge',['amount'=>'0.10','remark'=>'mysql validation'],'validation@example.test',$tag);
    $after=$store->read();check_grant_db(app\support\AdminFinance::cents($after['members'][0]['balance'])===app\support\AdminFinance::cents($member['balance'])+10,'wallet balance persisted in MySQL state');
    $retry=$ledger->wallet($member['id'],'recharge',['amount'=>'0.10','remark'=>'mysql validation'],'validation@example.test',$tag);
    check_grant_db($retry['payment']['id']===$receipt['payment']['id']&&($retry['replayed']??false),'wallet retry idempotent in MySQL state');
} finally {$store->update(fn($s)=>$before);}
check_grant_db($store->read()===$before,'MySQL state restored after verification');
echo "PASSED $passed assertions.\n";
