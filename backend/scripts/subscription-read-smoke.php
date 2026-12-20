<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountStore,AccountDirectory,BillingService,BillingException,OrderExportService,IssueCatalog};
$path=dirname(__DIR__).'/runtime/verification-subscription-read-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$owner='demo-account';$other='subscription-reader';$passed=0;
function subscription_check(bool $value,string $message):void{global $passed;if(!$value)throw new RuntimeException('FAIL '.$message);$passed++;echo "PASS $message\n";}
putenv('BILLING_DEMO_MODE=true');
putenv('DEMO_BILLING_PLANS=[{"code":"DEMO_READ","name":"订阅读取演示","priceCents":1000,"serviceDays":30}]');
$store->update(function($state)use($other){
    $account=AccountDirectory::find($state,'demo-account');$account['expiresAt']=null;AccountDirectory::save($state,$account);
    $account['id']=$other;$account['login']='subscription-reader@example.test';$account['membershipStatus']='TRIAL';$account['expiresAt']=date(DATE_ATOM,time()+86400*5);$account['parentId']='demo-account';
    AccountDirectory::save($state,$account);return $state;
});
$billing=new BillingService($store);
$membership=new OrderExportService(new AccountStore($store,$owner));
$initial=$membership->membership($owner);
subscription_check($initial['expiresAt']===null&&$initial['remainingDays']===null,'missing expiry stays unknown rather than becoming zero days');
subscription_check($initial['todayOrders']===0&&$initial['rankingLimit']===null&&is_int($initial['exportLimit']),'unbound viewing quota stays unknown while export accounting remains separate');
subscription_check($initial['exportScope']['lotteryCode']==='MACAU'&&!$initial['exportScope']['sourceScopeKnown'],'default export scope explicitly identifies local Macau semantics');
$child=(new OrderExportService(new AccountStore($store,$other)))->membership($other);
subscription_check($child['remainingDays']===5,'local remaining days use ceiling on real expiry');
subscription_check($billing->subscriptionOrders($owner)===[],'empty subscription history is not a fake payment record');
$billing->demoCredit($owner,['amount'=>'40.00'],'subscription-credit-owner');
$billing->demoCredit($other,['amount'=>'20.00'],'subscription-credit-child');
subscription_check($billing->subscriptionOrders($owner)===[],'wallet topup does not create a subscription order');
$purchased=$billing->purchase($owner,['planCode'=>'DEMO_READ'],'subscription-purchase-owner');
$billing->purchase($other,['planCode'=>'DEMO_READ'],'subscription-purchase-child');
$billing->transferToChild($owner,$other,['amount'=>'1.00'],'subscription-transfer-child');
$rows=$billing->subscriptionOrders($owner);
subscription_check(count($rows)===1&&$rows[0]['orderNo']===$purchased['subscription']['id'],'history includes only own subscription purchases');
subscription_check($rows[0]['amount']==='10.00'&&$rows[0]['planName']==='订阅读取演示','purchase amount and plan snapshot are preserved');
subscription_check($rows[0]['status']==='SUCCESS'&&$rows[0]['completedAt']===$purchased['payment']['createdAt'],'success requires a matching persisted purchase event');
subscription_check($rows[0]['simulated']===true&&$rows[0]['origin']==='LOCAL_BILLING_DEMO','simulated payment provenance is explicit');
subscription_check(!isset($rows[0]['ownerId'])&&!isset($rows[0]['balanceAfter']),'history does not expose wallet or account internals');
subscription_check(count($billing->subscriptionOrders($other))===1&&$billing->subscriptionOrders($other)[0]['id']!==$rows[0]['id'],'different accounts cannot read each other subscription orders');
$billing->purchase($owner,['planCode'=>'DEMO_READ'],'subscription-purchase-owner');
subscription_check(count($billing->subscriptionOrders($owner))===1,'idempotent purchase retry still has one history record');
$before=$store->read();$billing->subscriptionOrders($owner);$membership->membership($owner);
subscription_check($before===$store->read(),'history and membership projections do not mutate state');
putenv('BILLING_DEMO_MODE=false');
subscription_check(count($billing->subscriptionOrders($owner))===1,'turning off demo writes does not hide prior history');
$store->update(function($state)use($other){
    $account=AccountDirectory::find($state,$other);$account['expiresAt']=date(DATE_ATOM,time()-1);AccountDirectory::save($state,$account);
    $state['subscriptions'][]=['id'=>'sub_incomplete','ownerId'=>'demo-account','planName'=>'不完整演示记录','price'=>'8.00','createdAt'=>'2099-01-01T00:00:00+08:00'];
    $state['subscriptions'][]=['id'=>'sub_invalid_amount','ownerId'=>'demo-account','planName'=>'未知金额','price'=>null,'createdAt'=>'2099-01-02T00:00:00+08:00'];
    return $state;
});
$expired=(new OrderExportService(new AccountStore($store,$other)))->membership($other);
subscription_check($expired['remainingDays']===0&&$expired['status']==='EXPIRED','expired membership has zero remaining days');
subscription_check(count($billing->subscriptionOrders($other))===1,'expired accounts retain read access to own history');
$rows=$billing->subscriptionOrders($owner);
subscription_check($rows[0]['id']==='sub_invalid_amount'&&$rows[1]['id']==='sub_incomplete','history is newest-first with stable identity');
subscription_check($rows[0]['amount']===null&&$rows[0]['status']==='UNKNOWN','missing monetary values stay unknown');
subscription_check($rows[1]['status']==='UNKNOWN'&&$rows[1]['completedAt']===null,'unmatched subscription does not claim payment success');
$store->update(function($state){
    $catalog=$state['issueCatalog']??IssueCatalog::seed();$state['issueCatalog']=$catalog;
    $state['exportLimits']['demo-account']=25;
    foreach(['MACAU'=>3,'HONGKONG'=>2] as $market=>$count){$issue=IssueCatalog::current($state,$market)['issueNumber'];$key=hash('sha256','demo-account:'.$market.':'.$issue);$state['exportedOrders'][$key]=array_fill(0,$count,'test-order');}
    return $state;
});
$counts=$membership->membership($owner);
subscription_check($counts['todayOrders']===3&&$counts['exportLimit']===25&&$counts['rankingLimit']===null,'changing local export quota does not invent a membership viewing limit');
subscription_check($counts['exportPeriods'][1]['used']===2&&$counts['exportPeriods'][1]['remaining']===23,'Hong Kong remains independently available');
subscription_check((new OrderExportService(new AccountStore($store,$other)))->membership($other)['todayOrders']===0,'export totals remain account scoped');
$store->update(function($state)use($other){$account=AccountDirectory::find($state,$other);$account['status']='DISABLED';AccountDirectory::save($state,$account);return $state;});
try{$billing->subscriptionOrders($other);throw new RuntimeException('disabled account accepted');}catch(BillingException $e){subscription_check($e->errorCode==='AUTH_REQUIRED','disabled accounts cannot read subscription history');}
echo "PASSED $passed subscription read assertions; fixture: ".basename($path)."\n";
