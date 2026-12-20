<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountDirectory,BillingService,BillingException};

$path=dirname(__DIR__).'/runtime/verification-billing-'.bin2hex(random_bytes(8)).'.json';
$store=new JsonStore($path);$owner='demo-account';$child='billing-child';$passed=0;
function bill_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function bill_reject(callable $call,string $code,string $label):void{try{$call();}catch(BillingException $e){bill_check($e->errorCode===$code,$label);return;}throw new RuntimeException('Accepted '.$label);}
putenv('BILLING_DEMO_MODE=false');
putenv('DEMO_BILLING_PLANS=[{"code":"DEMO_30D","name":"演示月度套餐","priceCents":1000,"serviceDays":30,"enabled":true},{"code":"DEMO_90D","name":"演示季度套餐","priceCents":2500,"serviceDays":90,"enabled":true}]');
$store->update(function(array $state)use($owner,$child){
    $parent=AccountDirectory::find($state,$owner);$parent['rewardRate']=20;AccountDirectory::save($state,$parent);
    AccountDirectory::save($state,['id'=>$child,'login'=>'billing-child@example.test','displayName'=>'账务子账号','parentId'=>$owner,'depth'=>1,
        'status'=>'ACTIVE','membershipStatus'=>'TRIAL','planName'=>'试用','expiresAt'=>date(DATE_ATOM,time()+86400),
        'rewardRate'=>10,'revision'=>1,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS]);
    return $state;
});
$service=new BillingService($store);
bill_reject(fn()=>$service->demoCredit($owner,['amount'=>'10.00'],'credit-disabled-001'),'DEMO_BILLING_DISABLED','simulation is disabled by default');
putenv('BILLING_DEMO_MODE=true');
$first=$service->demoCredit($child,['amount'=>'20.00'],'credit-child-0001');
bill_check($first['walletAmount']==='20.00','simulated credit posts to the account wallet');
bill_check($service->demoCredit($child,['amount'=>'20.00'],'credit-child-0001')['replayed']===true,'credit retry replays idempotently');
bill_reject(fn()=>$service->demoCredit($child,['amount'=>'21.00'],'credit-child-0001'),'IDEMPOTENCY_CONFLICT','credit key rejects changed payload');
bill_reject(fn()=>$service->purchase($child,['planCode'=>'DEMO_90D'],'purchase-child-01'),'INSUFFICIENT_FUNDS','purchase rejects insufficient balance without mutation');
$before=(int)$store->read()['walletBalances'][$child];
$purchase=$service->purchase($child,['planCode'=>'DEMO_30D'],'purchase-child-01');
bill_check($purchase['walletAmount']==='10.00'&&$purchase['subscription']['planCode']==='DEMO_30D','purchase debits wallet and records subscription');
bill_check(strtotime($purchase['subscription']['expiresAt'])>time()+29*86400,'renewal extends membership expiry');
bill_check($service->purchase($child,['planCode'=>'DEMO_30D'],'purchase-child-01')['replayed']===true,'purchase retry does not debit twice');
bill_reject(fn()=>$service->purchase($child,['planCode'=>'DEMO_90D'],'purchase-child-01'),'IDEMPOTENCY_CONFLICT','purchase key rejects changed plan');
$state=$store->read();
bill_check((int)$state['walletBalances'][$child]===$before-1000,'insufficient attempt left wallet unchanged');
$parentRewards=$service->rewards($owner);$childRewards=$service->rewards($child);
bill_check($parentRewards['total']===1&&$parentRewards['rewardCount']===1&&$parentRewards['items'][0]['ownerId']===$owner&&$parentRewards['totalAmount']==='1.00','rebate posts to the parent account only');
bill_check($childRewards['total']===2&&$childRewards['rewardCount']===0&&$childRewards['walletAmount']==='10.00','child ledger contains only its own credit and purchase');
bill_check($service->rewardDetail($owner,$parentRewards['items'][0]['id'])['amount']==='1.00','ledger event details are available to the owner');
bill_reject(fn()=>$service->rewardDetail($child,$parentRewards['items'][0]['id']),'REWARD_EVENT_NOT_FOUND','ledger event details cannot cross owners');
bill_reject(fn()=>$service->transferToChild($owner,$child,['amount'=>'2.00','remark'=>'余额不足'],'transfer-low-001'),'INSUFFICIENT_FUNDS','transfer rejects insufficient parent balance');
$ownerCredit=$service->demoCredit($owner,['amount'=>'20.00'],'credit-owner-transfer');
$revisionBeforeTransfer=$service->eventsRevision($owner);
$transfer=$service->transferToChild($owner,$child,['amount'=>'10.00','remark'=>'本地测试'],'transfer-child-0001');
bill_check($transfer['ownerWalletAmount']==='11.00'&&$transfer['childWalletAmount']==='20.00'&&$transfer['debit']['type']==='DOWNLINE_TRANSFER_OUT','transfer debits parent and credits direct child atomically');
bill_check($service->eventsRevision($owner)!==$revisionBeforeTransfer,'wallet mutation advances opaque notification revision');
bill_check($service->transferToChild($owner,$child,['amount'=>'10.00','remark'=>'本地测试'],'transfer-child-0001')['replayed']===true,'transfer retry replays idempotently');
bill_reject(fn()=>$service->transferToChild($owner,$child,['amount'=>'11.00','remark'=>'changed'],'transfer-child-0001'),'IDEMPOTENCY_CONFLICT','transfer key rejects changed payload');
$parentAfterTransfer=$service->rewards($owner);$childAfterTransfer=$service->rewards($child);
bill_check($parentAfterTransfer['total']===3&&$parentAfterTransfer['walletAmount']==='11.00','parent ledger includes credit, rebate and transfer debit');
bill_check($childAfterTransfer['total']===3&&$childAfterTransfer['walletAmount']==='20.00','child ledger includes transfer credit without cross-account leakage');
$store->update(function(array $state)use($child){$state['accounts'][$child]['status']='DISABLED';return $state;});
bill_reject(fn()=>$service->demoCredit($child,['amount'=>'1.00'],'credit-disabled-02'),'AUTH_REQUIRED','disabled account cannot mutate wallet');
bill_reject(fn()=>$service->summary($child),'AUTH_REQUIRED','disabled account cannot read wallet summary');
echo "PASSED $passed billing demo assertions. Fixture: ".basename($path)."\n";
