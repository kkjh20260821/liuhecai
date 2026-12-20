<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountException,AdminMemberService,AuthService,BillingService,JsonStore,MySqlStore,NormalizedBillingRepository};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true)||getenv('DB_PORT')!=='33307')throw new RuntimeException('Requires dedicated local MySQL 33307 and a fresh *_validation database');
$passed=0;$pdo=database_connection();
function member_sql_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function member_sql_row(string $publicId): array {global $pdo;$q=$pdo->prepare('SELECT a.login_name,a.display_name,a.password_hash,a.status,a.auth_version,p.revision,p.membership_status,p.expires_at FROM accounts a JOIN account_profiles p ON p.account_id=a.id WHERE p.public_id=?');$q->execute([$publicId]);return $q->fetch()?:[];}
function member_sql_tables(array $tables): array {global $pdo;$out=[];foreach($tables as $table)$out[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll();return $out;}
function member_sql_finance(array $state): array {return array_intersect_key($state,array_flip(['members','payments','walletReceipts','adminAudit','walletBalances','walletLedger','billingReceipts','subscriptions']));}
function member_sql_input(string $request,int $revision,array $data=[]): array {return ['requestId'=>'member-sql-'.$request,'revision'=>$revision]+$data;}
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0||(int)$pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn()!==0)throw new RuntimeException('Use a new dedicated database; this test never resets an existing database');
putenv('BILLING_DEMO_MODE=true');$store=new MySqlStore();
$store->update(function(array $s){
    $primary=AccountDirectory::primary($s);$primary['passwordHash']=password_hash('MemberSql_123',PASSWORD_BCRYPT);$s['identity']=$primary;
    foreach(['a','b'] as $id){$account=array_merge($primary,['id'=>'sql-member-'.$id,'login'=>'sql-member-'.$id.'@example.test','displayName'=>'SQL会员'.$id,'parentId'=>$primary['id'],'depth'=>1,'membershipStatus'=>'TRIAL','expiresAt'=>gmdate(DATE_ATOM,time()+86400),'revision'=>1,'version'=>1]);AccountDirectory::save($s,$account);}
    $s['adminSessions']=['sql-super'=>['login'=>'sql-admin@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600]];
    $s['members']=[array_merge($s['members'][0],['login'=>'sql-member-a@example.test','balance'=>'43.21'])];
    $s['payments']=[['id'=>'legacy-payment']];$s['walletReceipts']=['legacy'=>['balance'=>'43.21']];$s['adminAudit']=[['id'=>'legacy-audit']];
    $s['sessions']=[];$s['rememberedSessions']=[];
    foreach(['a','b'] as $id){$a=$s['accounts']['sql-member-'.$id];$s['sessions']['sha256:'.hash('sha256','sql-session-'.$id)]=['sessionId'=>'sid-sql-'.$id,'accountId'=>$a['id'],'login'=>$a['login'],'identityVersion'=>1,'expiresAt'=>time()+3600,'lastActiveAt'=>date(DATE_ATOM)];$s['rememberedSessions']['sha256:'.hash('sha256','sql-remember-'.$id)]=['accountId'=>$a['id'],'login'=>$a['login'],'identityVersion'=>1,'expiresAt'=>time()+3600];}
    return $s;
});
$billing=new BillingService($store);$billing->demoCredit('sql-member-a',['amount'=>'12.34'],'sql-member-initial-credit');
$service=new AdminMemberService($store);$other=new MySqlStore();$otherService=new AdminMemberService($other);$auth=new AuthService($other);
$financeTables=['wallets','ledger_transactions','ledger_entries','billing_receipts','normalized_wallet_events','reward_accruals','subscriptions','runtime_subscription_links'];
$financeBefore=member_sql_finance($store->read());$sqlFinanceBefore=member_sql_tables($financeTables);
member_sql_check($store->normalizedBillingReady(),'normalized account projection active in fresh migrated database');
member_sql_check(member_sql_row('sql-member-a')['login_name']==='sql-member-a@example.test'&&member_sql_row('sql-member-a')['revision']===1,'initial public id resolves canonical normalized account');
member_sql_check(count(array_filter($service->listing('sql-super'),fn($m)=>$m['account']==='sql-member-a@example.test'))===1,'same-login legacy finance row does not become a second canonical identity');
$nameInput=member_sql_input('name',1,['displayName'=>'SQL修改姓名']);$name=$service->mutate('sql-super','sql-member-a','display-name',$nameInput);$row=member_sql_row('sql-member-a');
member_sql_check($row['display_name']==='SQL修改姓名'&&$row['revision']===2&&$row['auth_version']===1,'name revision projected without changing authentication version');
member_sql_check($auth->session('sql-session-a')['displayName']==='SQL修改姓名','independent connection existing session reads committed renamed identity');
member_sql_check($otherService->mutate('sql-super','sql-member-a','display-name',$nameInput)['replayed'],'receipt replays across independent MySQL connections');
$beforeStatus=$store->read();$r=$service->mutate('sql-super','sql-member-a','status',member_sql_input('status',2,['status'=>'DISABLED','reason'=>'SQL专项']));$row=member_sql_row('sql-member-a');
member_sql_check($row['status']==='DISABLED'&&$row['auth_version']===2&&$row['revision']===3,'status auth version and profile revision commit to normalized tables');
member_sql_check($auth->session('sql-session-a')===null&&$auth->session('sql-session-b')!==null&&count($other->read()['rememberedSessions'])===1,'session and remembered revocation visible across connections and account-scoped');
member_sql_check(count($other->read()['adminMemberReceipts'])===2&&count($other->read()['adminMemberAudit'])===4,'account mutation receipt and audit committed together');
$service->mutate('sql-super','sql-member-a','status',member_sql_input('enable',3,['status'=>'ENABLED','reason'=>'SQL恢复']));
$secret='SqlMember_New_123';$passwordInput=member_sql_input('password',4,['newPassword'=>$secret]);$r=$service->mutate('sql-super','sql-member-a','password',$passwordInput);$row=member_sql_row('sql-member-a');
member_sql_check(password_verify($secret,$row['password_hash'])&&$row['auth_version']===4&&$row['revision']===5,'password bcrypt auth version and profile revision match normalized state');
member_sql_check($otherService->mutate('sql-super','sql-member-a','password',$passwordInput)['replayed'],'password receipt survives connection change with bcrypt proof');
member_sql_check(!str_contains(json_encode($other->read()),$secret)&&!str_contains(json_encode($other->read()),hash('sha256',$secret)),'MySQL JSON state never contains plaintext or fast password digest');
$future=strtotime($row['expires_at']);$expiry=$service->mutate('sql-super','sql-member-a','extend-expiry',member_sql_input('expiry',5,['days'=>2]));$row=member_sql_row('sql-member-a');
member_sql_check(strtotime($row['expires_at'])===$future+172800&&$row['revision']===6,'expiry normalized timestamp advances by exact 24-hour days');
$bulk=['requestId'=>'member-sql-bulk','days'=>1];$first=$service->mutate('sql-super',null,'extend-all-expiry',$bulk);$bulkBefore=$store->read();$second=$otherService->mutate('sql-super',null,'extend-all-expiry',$bulk);
member_sql_check($first['affectedMembers']===2&&$first['skippedMembers']===1&&$second['replayed']&&$other->read()===$bulkBefore,'bulk commits once with unlimited demo skip and cross-connection replay');
member_sql_check(member_sql_finance($other->read())===$financeBefore&&member_sql_tables($financeTables)===$sqlFinanceBefore,'all lifecycle operations leave legacy and normalized wallets ledger receipts and versions unchanged');

// A late SQL constraint error proves rollback of earlier account writes, session deletion, audit and receipt.
$pdo->exec("CREATE TRIGGER member_test_reject_status BEFORE UPDATE ON accounts FOR EACH ROW BEGIN IF NEW.login_name='sql-member-b@example.test' AND NEW.status='DISABLED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='member-projection-test-rejection'; END IF; END");
try{
    $rollbackState=$store->read();$rollbackSql=member_sql_tables(['accounts','account_profiles','runtime_account_links']);
    $revision=$rollbackState['accounts']['sql-member-b']['revision'];
    try{$service->mutate('sql-super','sql-member-b','status',member_sql_input('rejected', $revision,['status'=>'DISABLED','reason'=>'should rollback']));throw new RuntimeException('Projection failure unexpectedly succeeded');}
    catch(PDOException $e){member_sql_check(str_contains($e->getMessage(),'member-projection-test-rejection'),'actual SQL projection rejection reaches transaction boundary');}
    member_sql_check($other->read()===$rollbackState,'SQL failure restores account session remembered audit and receipt JSON state');
    member_sql_check(member_sql_tables(['accounts','account_profiles','runtime_account_links'])===$rollbackSql,'SQL failure rolls back normalized account changes including earlier rows');
    member_sql_check($auth->session('sql-session-b')!==null&&member_sql_tables($financeTables)===$sqlFinanceBefore,'rejected disable preserves login and all existing financial SQL rows');
}finally{$pdo->exec('DROP TRIGGER member_test_reject_status');}
$r=$otherService->mutate('sql-super','sql-member-b','status',member_sql_input('rejected',$revision,['status'=>'DISABLED','reason'=>'should rollback']));
member_sql_check(!$r['replayed']&&member_sql_row('sql-member-b')['status']==='DISABLED','rolled-back request key is reusable and commits only after projection succeeds');

$store->update(function(array $s){$s['identity']['passwordHash']=null;return $s;});$newAuth=new AuthService($store);$gate=$newAuth->access(getenv('DEMO_ACCESS_CODE')?:'local-demo-gate','sql-primary');preg_match('/dfh_gate=([^;]+)/',$gate['headers']['Set-Cookie'][0],$matches);
$login=$newAuth->login(['username'=>AccountDirectory::primary($store->read())['login'],'password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345'],$matches[1],'','sql-primary','SQL member smoke');
$primary=AccountDirectory::primary($other->read());$row=member_sql_row($primary['id']);
member_sql_check($login['status']===200&&password_verify(getenv('DEMO_PASSWORD')?:'ChangeMe_12345',$row['password_hash'])&&$row['password_hash']===$primary['passwordHash'],'first login password upgrade synchronizes normalized identity');
$changed=$newAuth->changePassword($login['data']['token'],['currentPassword'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345','newPassword'=>'SqlSelfChange_123'],'sql-primary');$row=member_sql_row($primary['id']);
member_sql_check($changed['status']===200&&password_verify('SqlSelfChange_123',$row['password_hash'])&&$row['auth_version']===$primary['version']+1,'self password change also synchronizes normalized auth version');
member_sql_check(member_sql_finance($other->read())===$financeBefore&&member_sql_tables($financeTables)===$sqlFinanceBefore,'authentication projection synchronization preserves financial tables and receipts');
try{(new NormalizedBillingRepository($store))->mirrorAccounts($store->read());throw new RuntimeException('outside transaction accepted');}catch(LogicException){member_sql_check(true,'identity mirror cannot execute outside store transaction');}
echo 'PASSED '.$passed.' admin member MySQL assertions. Database: '.getenv('DB_NAME').PHP_EOL;
