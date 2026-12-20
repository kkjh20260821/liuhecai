<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
use app\support\{MySqlStore,BillingService,AccountDirectory,BillingException};
$passed=0;$tag='walletsql_'.bin2hex(random_bytes(5));
function wallet_sql_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function wallet_sql_assertion(callable $call,string $code,string $label):void{try{$call();}catch(BillingException $e){wallet_sql_check($e->errorCode===$code,$label);return;}throw new RuntimeException('Accepted '.$label);}
putenv('BILLING_DEMO_MODE=true');putenv('DEMO_BILLING_PLANS=[{"code":"SQL_DEMO_30D","name":"SQL验证月包","priceCents":1000,"serviceDays":30,"enabled":true}]');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0||(int)$pdo->query('SELECT COUNT(*) FROM billing_projection_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh, dedicated *_validation database for the initial backfill test');
$legacyOwner=$tag.'_legacyowner';$legacyChild=$tag.'_legacychild';$legacyOwnerLogin=$legacyOwner.'@example.test';$legacyChildLogin=$legacyChild.'@example.test';$legacy=AccountDirectory::primary(app\support\JsonStore::seed());
$legacy=array_merge($legacy,['id'=>$legacyOwner,'login'=>$legacyOwnerLogin,'displayName'=>'旧状态上级','passwordHash'=>password_hash('local-only-legacy',PASSWORD_DEFAULT),'parentId'=>null,'depth'=>0,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS,'membershipStatus'=>'DEMO','expiresAt'=>null,'rewardRate'=>0,'revision'=>1]);
$legacyState=app\support\JsonStore::seed();$legacyState['identity']=$legacy;$legacyState['accounts']=[$legacyChild=>['id'=>$legacyChild,'login'=>$legacyChildLogin,'displayName'=>'旧状态下级','passwordHash'=>password_hash('local-only-legacy-child',PASSWORD_DEFAULT),'parentId'=>$legacyOwner,'depth'=>1,'status'=>'ACTIVE','membershipStatus'=>'TRIAL','expiresAt'=>date(DATE_ATOM,time()+86400),'rewardRate'=>10,'revision'=>1,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS]];
$legacyState['walletBalances']=[$legacyChild=>1234];$legacyState['walletLedger']=[['id'=>'wallet_'.$tag.'_legacy','ownerId'=>$legacyChild,'type'=>'DEMO_CREDIT','amount'=>'12.34','balanceBefore'=>'0.00','balanceAfter'=>'12.34','referenceId'=>'legacy-backfill','description'=>'预先存在的 JSON 测试流水','createdAt'=>date(DATE_ATOM)]];$legacyState['subscriptions']=[];$legacyState['billingReceipts']=[];
$pdo->prepare('INSERT INTO app_state(id,state_json) VALUES (1,?)')->execute([json_encode($legacyState,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
$store=new MySqlStore();$service=new BillingService($store);
wallet_sql_check($service->summary($legacyChild)['walletAmount']==='12.34'&&$service->rewards($legacyChild)['total']===1,'first MySQL startup backfills existing JSON wallets and ledger');
wallet_sql_check((int)$pdo->query('SELECT COUNT(*) FROM billing_projection_state')->fetchColumn()===1,'backfill commits its once-only projection marker');
$owner=$tag.'_owner';$child=$tag.'_child';$ownerLogin=$owner.'@example.test';$childLogin=$child.'@example.test';
$store->update(function(array $state)use($owner,$ownerLogin,$child,$childLogin){
    $state['identity']=['id'=>$owner,'login'=>$ownerLogin,'displayName'=>'SQL验证上级','passwordHash'=>password_hash('local-only-123',PASSWORD_DEFAULT),'version'=>1,'status'=>'ACTIVE','parentId'=>null,'depth'=>0,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS,'membershipStatus'=>'DEMO','expiresAt'=>null,'rewardRate'=>0,'revision'=>1];
    $state['accounts']=[$child=>['id'=>$child,'login'=>$childLogin,'displayName'=>'SQL验证下级','passwordHash'=>password_hash('local-only-456',PASSWORD_DEFAULT),'parentId'=>$owner,'depth'=>1,'status'=>'ACTIVE','membershipStatus'=>'TRIAL','planName'=>'试用','expiresAt'=>date(DATE_ATOM,time()+86400),'rewardRate'=>10,'revision'=>1,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS]];
    $state['walletBalances']=[];$state['walletLedger']=[];$state['subscriptions']=[];$state['billingReceipts']=[];return $state;
});
$service=new BillingService($store);
$credit=$service->demoCredit($child,['amount'=>'20.00'],$tag.'_childcredit');
 $sql=$pdo->prepare('SELECT status FROM accounts a JOIN runtime_account_links l ON l.account_id=a.id WHERE l.public_id=?');$sql->execute([$legacyOwner]);
wallet_sql_check($sql->fetchColumn()==='DISABLED','removed runtime identity is retained as a disabled normalized account');
wallet_sql_check($credit['walletAmount']==='20.00'&&$service->summary($child)['walletAmount']==='20.00','normalized wallet and summary balance match the committed credit');
wallet_sql_check(count($service->rewards($child)['items'])===1&&$service->rewards($owner)['total']===0,'normalized ledger reads remain account-scoped');
$subscription=$service->purchase($child,['planCode'=>'SQL_DEMO_30D'],$tag.'_purchase');
wallet_sql_check($subscription['walletAmount']==='10.00'&&$subscription['rebate']['amount']==='1.00','renewal and parent rebate remain atomic');
wallet_sql_check($service->rewards($owner)['rewardCount']===1&&$service->rewards($owner)['totalAmount']==='1.00','rebate totals read from normalized ledger rows');
$parentCredit=$service->demoCredit($owner,['amount'=>'20.00'],$tag.'_parentcredit');
wallet_sql_check($parentCredit['walletAmount']==='21.00'&&$service->summary($owner)['walletAmount']==='21.00','parent wallet receives its own account-scoped credit plus the child rebate');
$beforeTransfer=(int)$pdo->query("SELECT COUNT(*) FROM ledger_transactions")->fetchColumn();
wallet_sql_assertion(fn()=>$service->transferToChild($owner,$child,['amount'=>'22.00'],'low_'.$tag),'INSUFFICIENT_FUNDS','insufficient transfer rejects before any SQL mutation');
wallet_sql_check((int)$pdo->query("SELECT COUNT(*) FROM ledger_transactions")->fetchColumn()===$beforeTransfer,'rejected transfer leaves normalized transaction count unchanged');
$transfer=$service->transferToChild($owner,$child,['amount'=>'5.00','remark'=>'isolated SQL fixture'],$tag.'_transfer');
$transferTx=$pdo->prepare('SELECT t.id FROM ledger_transactions t WHERE t.reference_id=?');$transferTx->execute([$transfer['referenceId']]);$txId=(int)$transferTx->fetchColumn();
$balanced=$pdo->prepare("SELECT SUM(CASE direction WHEN 'CREDIT' THEN amount ELSE -amount END) FROM ledger_entries WHERE transaction_id=?");$balanced->execute([$txId]);
wallet_sql_check($balanced->fetchColumn()==='0.00'&&$pdo->query('SELECT COUNT(*) FROM ledger_entries WHERE transaction_id='.(int)$txId)->fetchColumn()==2,'parent-to-child transfer is one balanced two-wallet SQL transaction');
$countAfter=(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn();
wallet_sql_check($service->transferToChild($owner,$child,['amount'=>'5.00','remark'=>'isolated SQL fixture'],$tag.'_transfer')['replayed']===true&&(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn()===$countAfter,'idempotent transfer replay does not duplicate normalized entries');
$mismatch=$pdo->query("SELECT COUNT(*) FROM ledger_transactions t WHERE (SELECT COALESCE(SUM(CASE direction WHEN 'CREDIT' THEN amount ELSE -amount END),0) FROM ledger_entries e WHERE e.transaction_id=t.id)<>0")->fetchColumn();
wallet_sql_check((int)$mismatch===0,'all normalized posted transactions balance');
$sql=$pdo->prepare('SELECT COUNT(*) FROM billing_receipts r JOIN accounts a ON a.id=r.owner_account_id WHERE a.login_name IN (?,?)');$sql->execute([$ownerLogin,$childLogin]);
wallet_sql_check((int)$sql->fetchColumn()===4,'idempotency receipts are persisted with the correct account owner');
$sql=$pdo->prepare('SELECT COUNT(*) FROM reward_accruals r JOIN accounts a ON a.id=r.owner_account_id WHERE a.login_name=?');$sql->execute([$ownerLogin]);
wallet_sql_check((int)$sql->fetchColumn()===1,'reward accrual is persisted for the parent account');
$sql=$pdo->prepare('SELECT COUNT(*) FROM runtime_subscription_links WHERE owner_public_id=?');$sql->execute([$child]);
wallet_sql_check((int)$sql->fetchColumn()===1,'subscription has a stable external-ID link to normalized subscription row');
$details=$service->rewards($child);$eventId=$details['items'][0]['id'];wallet_sql_check(($service->rewardDetail($child,$eventId)['id']??null)===$eventId,'normalized owner detail is available to the owning account');
wallet_sql_assertion(fn()=>$service->rewardDetail($owner,$eventId),'REWARD_EVENT_NOT_FOUND','normalized ledger detail cannot cross account boundaries');
$txBefore=(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn();$oldIdentity=$store->read()['identity'];$badId=str_repeat('x',65);
try{$store->update(function(array $state)use($badId){$state['identity']['id']=$badId;return $state;});throw new RuntimeException('invalid normalized identity unexpectedly committed');}
catch(RuntimeException $e){wallet_sql_check(str_contains($e->getMessage(),'cannot be normalized'),'invalid normalized identity fails the mirror transaction');}
wallet_sql_check((int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn()===$txBefore&&!isset($store->read()['walletBalances'][$badId])&&$store->read()['identity']===$oldIdentity,'normalized projection failure rolls back wallet state identity and SQL rows together');
$stableCount=(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn();$reopened=new MySqlStore();$reopenedService=new BillingService($reopened);
wallet_sql_check((int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn()===$stableCount&&$reopenedService->summary($owner)['walletAmount']==='16.00','projection marker prevents duplicate replay across MySQL connections');
for($i=0;$i<21;$i++)$reopenedService->demoCredit($owner,['amount'=>'1.00'],$tag.'_array_'.$i);
$stateBeforeReads=$reopened->read();$transactionsBeforeReads=(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn();
$entries=$reopenedService->rewardEntries($owner);$ledger=$reopenedService->rewards($owner,['page'=>3]);
wallet_sql_check(array_is_list($entries)&&count($entries)>20&&count($entries)===$ledger['total'],'normalized complete reward array is not truncated by page boundaries');
wallet_sql_check($ledger['page']===3&&count($ledger['items'])===count($entries)-20&&array_column($ledger['items'],'id')===array_column(array_slice($entries,20,10),'id'),'normalized local ledger uses ten rows per page with the same stable ordering');
wallet_sql_check(!str_contains(json_encode($entries),'ownerId')&&count(array_intersect(array_column($entries,'id'),array_column($reopenedService->rewardEntries($child),'id')))===0,'normalized public arrays omit internal ownership and do not cross account boundaries');
wallet_sql_check($reopened->read()===$stateBeforeReads&&(int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn()===$transactionsBeforeReads,'normalized array and page reads do not mutate business or finance state');
echo "PASSED $passed normalized billing MySQL assertions. Database: ".getenv('DB_NAME')."\n";
