<?php
$mode=$argv[1]??'';$replayFile=$argv[2]??null;
$argv=[__FILE__,'--fixture-only'];require __DIR__.'/admin-plans-smoke.php';
use app\support\{AccountException,AdminPlanService,BillingService,MembershipQuoteService,MySqlStore};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307')throw new RuntimeException('Use a new dedicated local33307 *_validation database');
if($mode==='--replay'){
    if(!is_string($replayFile)||!str_starts_with(basename($replayFile),'verification-admin-plans-replay-')||realpath(dirname($replayFile))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Invalid replay fixture');
    $fixture=json_decode(file_get_contents($replayFile),true,512,JSON_THROW_ON_ERROR);$store=new MySqlStore();$before=$store->read();$r=(new AdminPlanService($store))->save('plan-super',$fixture['code'],$fixture['input']);
    if(!$r['replayed']||$r['catalogVersion']!==$fixture['savedVersion']||$before!==$store->read())throw new RuntimeException('Restart receipt mismatch');echo 'FRESH_PROCESS_REPLAY_OK';return;
}
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0||(int)$pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn()!==0)throw new RuntimeException('This test needs a fresh migrated database and never resets existing data');
function plans_sql_tables():array{global $pdo;$tables=['plans','subscriptions','accounts','account_profiles','runtime_account_links','runtime_subscription_links','wallets','ledger_transactions','ledger_entries','billing_receipts','normalized_wallet_events','reward_accruals'];$out=[];foreach($tables as $t)$out[$t]=$pdo->query('SELECT * FROM '.$t.' ORDER BY 1')->fetchAll();return $out;}
$store=new MySqlStore();$fixture=plan_fixture();$fixture['walletLedger']=[];$fixture['subscriptions']=[];$fixture['billingReceipts']=[];$fixture['walletBalances']=[];$store->update(fn()=>$fixture);
putenv('BILLING_DEMO_MODE=true');putenv('DEMO_BILLING_PLANS=[{"code":"SQL_LEGACY","name":"Existing demo plan","priceCents":1234,"serviceDays":30,"enabled":true}]');
$billing=new BillingService($store);$owner=$store->read()['identity']['id'];$billing->demoCredit($owner,['amount'=>'100.00'],'plans-sql-initial-credit');$billing->purchase($owner,['planCode'=>'SQL_LEGACY'],'plans-sql-existing-purchase');
$service=new AdminPlanService($store);$other=new MySqlStore();$otherService=new AdminPlanService($other);$start=$store->read();$sqlBefore=plans_sql_tables();
plan_check(count($sqlBefore['plans'])===1&&count($sqlBefore['subscriptions'])===1&&count($sqlBefore['ledger_transactions'])===2,'fixture has real old normalized plan subscription and financial history');
$rows=plan_rows($service);$input=plan_input($rows['BASIC'],'mysql-first',['planName'=>'SQL目录','price'=>'0.00','durationDays'=>18]);$r=$service->save('plan-super','BASIC',$input);$savedVersion=$r['catalogVersion'];
plan_check($otherService->listing('plan-super')[1]['planName']==='SQL目录','catalog save visible from independent MySQL connection');
$state=$other->read();plan_check(count($state['membershipCatalog']['history'])===2&&count($state['membershipCatalogReceipts'])===1&&count($state['membershipCatalogAudit'])===1,'catalog original snapshot revision receipt and audit commit in root state');
$q=(new MembershipQuoteService($other))->quote($owner,'plan-trial','BASIC');plan_check($q['planPrice']==='0.00'&&$q['catalogVersion']===$savedVersion&&$q['catalogMode']==='LOCAL_CONFIGURED','independent connection user quote consumes saved configured version');
plan_check(plan_protected($state)===plan_protected($start)&&plans_sql_tables()===$sqlBefore,'catalog save never mirrors or changes historical SQL plans accounts subscriptions wallets or ledger');
$retry=$otherService->save('plan-super','BASIC',$input);plan_check($retry['replayed']&&$other->read()===$state,'two-connection retry cannot append catalog history or receipts');
$current=plan_rows($service);$later=$service->save('plan-super','CUSTOM',plan_input($current['CUSTOM'],'mysql-second',['price'=>'2999.00']));
plan_check($later['catalogVersion']!==$savedVersion&&$otherService->save('plan-super','BASIC',$input)['catalogVersion']===$savedVersion,'old completed receipt keeps original response after later global version');
plan_error(fn()=>$otherService->save('plan-super','PROFESSIONAL',plan_input($rows['PROFESSIONAL'],'mysql-stale')),'CATALOG_CHANGED',409,'independent stale writer rejected against locked current catalog');

$pdo->exec("CREATE TRIGGER plans_test_reject_state BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='plans-state-test-rejection'");
try{
    $rollback=$store->read();$current=plan_rows($service);$rejected=plan_input($current['PROFESSIONAL'],'mysql-rejected',['planName'=>'Must rollback']);
    try{$service->save('plan-super','PROFESSIONAL',$rejected);throw new RuntimeException('SQL rejection unexpectedly succeeded');}catch(PDOException $e){plan_check(str_contains($e->getMessage(),'plans-state-test-rejection'),'actual MySQL root-state write failure reached transaction rollback');}
    plan_check($other->read()===$rollback,'failed commit restores entire catalog history audit and receipt');
    plan_check(plans_sql_tables()===$sqlBefore,'failed catalog mutation leaves every old normalized row unchanged');
}finally{$pdo->exec('DROP TRIGGER plans_test_reject_state');}
$accepted=$otherService->save('plan-super','PROFESSIONAL',$rejected);plan_check(!$accepted['replayed']&&$accepted['planName']==='Must rollback','rolled-back request id remains unused and can commit once');
$restartState=$store->read();$temp=__DIR__.'/../runtime/verification-admin-plans-replay-'.bin2hex(random_bytes(8)).'.json';
try{
    file_put_contents($temp,json_encode(['code'=>'BASIC','input'=>$input,'savedVersion'=>$savedVersion],JSON_THROW_ON_ERROR));
    $proc=proc_open([PHP_BINARY,__FILE__,'--replay',realpath($temp)],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));if(!is_resource($proc))throw new RuntimeException('Cannot start fresh validation process');fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
    plan_check($exit===0&&$stdout==='FRESH_PROCESS_REPLAY_OK'&&$stderr==='','fresh PHP process reopens MySQL and replays old saved request without new writes');
}finally{if(is_file($temp))unlink($temp);}
plan_check($store->read()===$restartState&&plans_sql_tables()===$sqlBefore,'process restart and retries preserve root state and all prior SQL financial rows');
plan_check((new BillingService($other))->summary($owner)['plans'][0]['code']==='SQL_LEGACY','DEMO_BILLING_PLANS remains independent and unchanged by configured catalog');
echo 'PASSED '.$passed.' admin plan MySQL assertions. Database: '.getenv('DB_NAME').PHP_EOL;
