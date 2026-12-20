<?php
require __DIR__.'/bootstrap.php';

use app\support\{AccountDirectory,AccountException,JsonStore,MembershipQuoteService};

final class MembershipQuoteMemoryStore extends JsonStore
{
    public int $reads=0;
    public int $writes=0;
    public function __construct(public array $state) {}
    public function read(): array { $this->reads++;return $this->state; }
    public function update(callable $mutator): array { $this->writes++;throw new RuntimeException('Read-only quote attempted a write'); }
}

$passed=0;
function mq_check(bool $condition,string $label): void
{ global $passed;if(!$condition)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label."\n"; }
function mq_equal(mixed $actual,mixed $expected,string $label): void
{ mq_check($actual===$expected,$label); }
function mq_reject(callable $call,string $code,int $status,string $label): void
{
    try{$call();}catch(AccountException $error){mq_check($error->errorCode===$code&&$error->getCode()===$status,$label);return;}
    throw new RuntimeException('FAIL accepted '.$label);
}
function mq_account(string $id,?string $parent=null): array
{
    return ['id'=>$id,'login'=>$id.'@example.test','displayName'=>$id,'parentId'=>$parent,'status'=>'ACTIVE',
        'membershipStatus'=>'PAID','planCode'=>'ENTERPRISE','planName'=>'专业版','expiresAt'=>'2026-11-29T10:51:21.541846Z',
        'rewardRate'=>0,'passwordHash'=>'NEVER_EXPOSE_PASSWORD','rememberToken'=>'NEVER_EXPOSE_TOKEN'];
}
function mq_state(): array
{
    return ['identity'=>mq_account('parent'),'accounts'=>['child'=>mq_account('child','parent'),'sibling'=>mq_account('sibling','parent'),
        'grandchild'=>mq_account('grandchild','child'),'stranger'=>mq_account('stranger')],
        'walletBalances'=>['parent'=>300000,'child'=>400000],'walletLedger'=>[],'subscriptions'=>[],'billingReceipts'=>[]];
}
function mq_call(MembershipQuoteMemoryStore $store,callable $call): mixed
{
    $before=serialize($store->state);$reads=$store->reads;
    try{return $call();}finally{
        mq_check($store->reads===$reads+1&&$store->writes===0&&serialize($store->state)===$before,'one immutable root snapshot');
    }
}
function mq_cash(string $value): int
{ if(!preg_match('/^\d+\.\d{2}$/D',$value))throw new RuntimeException('Invalid money output');[$a,$b]=explode('.',$value);return (int)$a*100+(int)$b; }
function mq_balanced(array $q): void
{
    foreach(['planPrice','creditAmount','paymentAmount','rewardAmount','netCost','rewardRate','walletAmount'] as $key)mq_cash($q[$key]);
    mq_check(mq_cash($q['planPrice'])-mq_cash($q['creditAmount'])===mq_cash($q['paymentAmount'])&&mq_cash($q['paymentAmount'])-mq_cash($q['rewardAmount'])===mq_cash($q['netCost']),'quote amounts balance in integer cents');
}

$store=new MembershipQuoteMemoryStore(mq_state());$service=new MembershipQuoteService($store);
$now=new DateTimeImmutable('2026-11-24T23:49:35.830614+08:00');
$projected=AccountDirectory::publicRow($store->state['identity']);
mq_check($projected['planCode']==='ENTERPRISE'&&$projected['planName']==='专业版'&&!isset($projected['passwordHash'])&&!isset($projected['rememberToken']),'account list preserves public plan identity without credentials');
$withoutPlan=$store->state['identity'];unset($withoutPlan['planCode'],$withoutPlan['planName']);
mq_check(!array_key_exists('planCode',AccountDirectory::publicRow($withoutPlan))&&!array_key_exists('planName',AccountDirectory::publicRow($withoutPlan)),'public projection does not invent a missing plan');
$catalog=mq_call($store,fn()=>$service->plans('parent'));
mq_equal(array_column($catalog['plans'],'planCode'),['TRIAL','BASIC','PROFESSIONAL','ENTERPRISE','CUSTOM','LEVEL_6','LEVEL_7'],'seven observed plans in source order');
mq_equal(array_column($catalog['plans'],'planName'),['试用套餐','基础版','会员版','专业版','企业版','至尊版','定制版'],'observed Chinese names do not infer from English codes');
$runtime=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/membership-runtime-20261124.json'),true,32,JSON_THROW_ON_ERROR);
$observed=$runtime['observations'][0]['result']['data'];
foreach($observed as &$plan)$plan['price']=number_format($plan['price'],2,'.','');unset($plan);
mq_equal($catalog['plans'],$observed,'versioned seed matches all fields of the saved observed catalog');
mq_check($catalog['paymentAvailable']===true&&$catalog['paymentMethod']==='ACCOUNT_WALLET'&&$catalog['externalPayment']===false&&$catalog['intentRequired']===true&&$catalog['catalogMode']==='REFERENCE'&&$catalog['observedAt']===$runtime['observations'][0]['observedAt']&&$catalog['quotePolicy']['sourceVerified']===false,'reference metadata never promises source-verified payment');
$options=mq_call($store,fn()=>$service->options('parent','self',$now));
mq_equal(array_column($options['plans'],'planCode'),['ENTERPRISE','CUSTOM','LEVEL_6','LEVEL_7'],'active professional membership exposes same tier and strictly more expensive plans');
mq_check($options['activePaid']===true&&$options['unavailableReason']===null,'known active paid membership can receive quotes');
mq_equal(array_keys($options['payer']),['id','login','displayName','rewardRate'],'payer contains only four public fields');
mq_check(!str_contains(json_encode($options),'NEVER_EXPOSE')&&!str_contains(json_encode($options),'password'),'options exclude credentials and tokens');
$renewal=mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now));
mq_equal([$renewal['action'],$renewal['planPrice'],$renewal['creditAmount'],$renewal['paymentAmount'],$renewal['rewardAmount'],$renewal['netCost']],['RENEWAL','1888.00','0.00','1888.00','0.00','1888.00'],'observed renewal amount replay at a fixed clock');
mq_equal($renewal['expiresAt'],'2026-12-30T18:51:21.541846+08:00','same plan extends existing expiry 31 days preserving microseconds');
$upgrade=mq_call($store,fn()=>$service->quote('parent','self','CUSTOM',$now));
mq_equal([$upgrade['action'],$upgrade['planPrice'],$upgrade['creditAmount'],$upgrade['paymentAmount'],$upgrade['rewardAmount'],$upgrade['netCost']],['UPGRADE','2888.00','291.90','2596.10','0.00','2596.10'],'observed upgrade amount replay with the explicit local proration');
mq_equal($upgrade['expiresAt'],'2026-12-25T23:49:35.830614+08:00','upgrade begins at quote clock rather than previous expiry');
mq_balanced($upgrade);
mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now)),'MEMBERSHIP_DOWNGRADE_NOT_ALLOWED',409,'active paid downgrade is rejected');
mq_equal(mq_call($store,fn()=>$service->quote('parent','parent','ENTERPRISE',$now)),$renewal,'self alias and current account id have identical results');
mq_check($renewal['paymentAvailable']===true&&$renewal['paymentMethod']==='ACCOUNT_WALLET'&&$renewal['externalPayment']===false&&$renewal['intentRequired']===true&&$renewal['catalogVersion']===$catalog['catalogVersion']&&$renewal['quotePolicy']['id']==='LOCAL_WALLET_REMAINING_TIME_V1','quote exposes fixed reference policy and disables payment');

foreach([['parent','grandchild'],['child','sibling'],['child','parent'],['parent','stranger'],['parent','missing']] as [$owner,$target]){
    mq_reject(fn()=>mq_call($store,fn()=>$service->options($owner,$target,$now)),'INVITE_NOT_FOUND',404,'options hide unrelated or unknown target '.$owner.'/'.$target);
    mq_reject(fn()=>mq_call($store,fn()=>$service->quote($owner,$target,'BASIC',$now)),'INVITE_NOT_FOUND',404,'quotes hide unrelated or unknown target '.$owner.'/'.$target);
}
$store->state['accounts']['child']['status']='DELETED';
mq_reject(fn()=>mq_call($store,fn()=>$service->options('parent','child',$now)),'INVITE_NOT_FOUND',404,'deleted direct target is hidden');
$store->state['accounts']['child']['status']='DISABLED';
mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','child','CUSTOM',$now)),'MEMBERSHIP_TARGET_DISABLED',409,'disabled direct target cannot receive a quote');
$store->state=mq_state();$store->state['identity']['status']='DISABLED';
mq_reject(fn()=>mq_call($store,fn()=>$service->plans('parent')),'AUTH_REQUIRED',401,'disabled payer cannot read a catalog');
$store->state=mq_state();
mq_reject(fn()=>mq_call($store,fn()=>$service->options('missing','self',$now)),'AUTH_REQUIRED',401,'unknown requester cannot read options');

$store->state['identity']['rewardRate']='12.34';$store->state['accounts']['child']['rewardRate']='2.34';
$direct=mq_call($store,fn()=>$service->quote('parent','child','ENTERPRISE',$now));
mq_equal([$direct['accountId'],$direct['payerId'],$direct['rewardRate'],$direct['rewardAmount'],$direct['netCost']],['child','parent','10.00','188.80','1699.20'],'direct payer receives parent minus child rate on actual payment');
mq_balanced($direct);
$store->state['accounts']['child']['rewardRate']='99.99';
mq_equal(mq_call($store,fn()=>$service->quote('parent','child','ENTERPRISE',$now))['rewardRate'],'0.00','negative parent-child spread clamps to zero');
$store->state['identity']['rewardRate']='100.00';$store->state['walletBalances']['parent']=188799;
$fullRebate=mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now));
mq_check($fullRebate['netCost']==='0.00'&&$fullRebate['paymentAmount']==='1888.00'&&$fullRebate['canAfford']===false,'rebate does not replace the wallet funding requirement');
$store->state['walletBalances']['parent']=188800;
mq_check(mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now))['canAfford']===true,'exact payment balance is sufficient');

foreach(['DEMO','TRIAL','EXPIRED'] as $status){
    $store->state=mq_state();$store->state['identity']['membershipStatus']=$status;$store->state['identity']['planCode']=$status==='TRIAL'?'TRIAL':'LOCAL_'.$status;$store->state['identity']['planName']='本地'.$status;
    $store->state['identity']['expiresAt']=$status==='DEMO'?null:($status==='EXPIRED'?'2026-01-01T00:00:00+08:00':'2026-12-01T00:00:00+08:00');
    $o=mq_call($store,fn()=>$service->options('parent','self',$now));$q=mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now));
    mq_check(!$o['activePaid']&&count($o['plans'])===6&&$q['creditAmount']==='0.00'&&$q['expiresAt']==='2026-12-25T23:49:35.830614+08:00','local '.$status.' starts from now with no prior credit');
    mq_check($q['currentPlanCode']===null&&$q['currentPlanName']===null,'inactive '.$status.' quote has no active current-plan label');
}
$store->state=mq_state();$store->state['identity']['expiresAt']='2026-11-24T23:49:35.830614+08:00';
mq_check(mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now))['creditAmount']==='0.00','exact expiry permits a lower tier without credit');
$store->state['identity']['expiresAt']='2026-11-20T12:00:00+08:00';
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now))['expiresAt'],'2026-12-25T23:49:35.830614+08:00','expired same-plan renewal starts from quote time');

$store->state=mq_state();$store->state['identity']['expiresAt']=$now->modify('+31 days')->format('Y-m-d\TH:i:s.uP');
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','CUSTOM',$now))['creditAmount'],'1888.00','one full remaining period credits one current catalog price');
$store->state['identity']['expiresAt']=$now->modify('+31 days +1 microsecond')->format('Y-m-d\TH:i:s.uP');
mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','CUSTOM',$now)),'MEMBERSHIP_UPGRADE_PERIOD_UNSUPPORTED',409,'one microsecond over a period blocks guessed multi-period credit');
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now))['creditAmount'],'0.00','same-tier multi-period renewal needs no guessed upgrade credit');

$store->state=mq_state();$store->state['identity']['membershipStatus']='DEMO';$store->state['identity']['expiresAt']=null;$store->state['identity']['rewardRate']='0.01';
$small=mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now));
mq_equal($small['rewardAmount'],'0.04','sub-cent reward rounds half up to a cent');mq_balanced($small);
$store->state['identity']['rewardRate']='0.50';
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now))['rewardAmount'],'2.00','exact half-cent reward rounds upward');
$leap=new DateTimeImmutable('2028-01-31T12:34:56.123456+08:00');
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','BASIC',$leap))['expiresAt'],'2028-03-02T12:34:56.123456+08:00','duration is 31 days across a leap February');
$year=new DateTimeImmutable('2026-12-31T23:59:59.999999+08:00');
mq_equal(mq_call($store,fn()=>$service->quote('parent','self','BASIC',$year))['expiresAt'],'2027-01-31T23:59:59.999999+08:00','year boundary and fractional precision are preserved');
$oldZone=getenv('APP_TIMEZONE');$oldDefault=date_default_timezone_get();
try{
    putenv('APP_TIMEZONE=UTC');date_default_timezone_set('America/New_York');$store->state=mq_state();$store->state['identity']['expiresAt']='2026-11-29 10:51:21';
    mq_equal(mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now))['expiresAt'],'2026-12-30T18:51:21.000000+08:00','legacy offset-free expiry uses configured writer timezone');
    $store->state['identity']['expiresAt']='2026-11-29T10:51:21.541846Z';
    mq_equal(mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now))['expiresAt'],$renewal['expiresAt'],'explicit offsets do not depend on PHP default timezone');
}finally{putenv($oldZone===false?'APP_TIMEZONE':'APP_TIMEZONE='.$oldZone);date_default_timezone_set($oldDefault);}

foreach([null,'UNKNOWN'] as $unknown){
    $store->state=mq_state();$store->state['identity']['planCode']=$unknown;
    $o=mq_call($store,fn()=>$service->options('parent','self',$now));
    mq_check($o['plans']===[]&&is_string($o['unavailableReason'])&&$o['unavailableCode']==='MEMBERSHIP_CURRENT_PLAN_UNKNOWN','unknown paid plan has explicit unavailable options');
    mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','CUSTOM',$now)),'MEMBERSHIP_CURRENT_PLAN_UNKNOWN',409,'unknown paid plan cannot invent a credit');
}
foreach([null,'2026-02-30T12:00:00Z','2026-11-29T24:00:00Z','yesterday','2026-11-29','2026-11-29T12:00:00','2026-11-29T12:00:00+25:00'] as $badDate){
    $store->state=mq_state();$store->state['identity']['expiresAt']=$badDate;
    $o=mq_call($store,fn()=>$service->options('parent','self',$now));mq_check($o['plans']===[]&&is_string($o['unavailableReason']),'bad expiry is unavailable rather than a zero credit');
    mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','CUSTOM',$now)),'MEMBERSHIP_DATA_INCOMPLETE',409,'bad expiry rejects quote');
}
foreach([null,-1,10001.1,'100.001','1e2',' 1','-0',true,[],INF] as $badRate){
    $store->state=mq_state();$store->state['identity']['rewardRate']=$badRate;
    mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','ENTERPRISE',$now)),'MEMBERSHIP_REWARD_RATE_INVALID',409,'invalid rate never becomes zero');
}
foreach([null,-1,0.1,'100',[],true] as $badBalance){
    $store->state=mq_state();$store->state['walletBalances']['parent']=$badBalance;
    mq_reject(fn()=>mq_call($store,fn()=>$service->options('parent','self',$now)),'MEMBERSHIP_WALLET_INVALID',409,'bad wallet does not masquerade as zero');
}
$store->state=mq_state();unset($store->state['walletBalances']);
mq_equal(mq_call($store,fn()=>$service->options('parent','self',$now))['walletAmount'],'0.00','new uninitialized wallet has a known zero balance');
$store->state=mq_state();$store->state['identity']['membershipStatus']='BROKEN';
mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self','BASIC',$now)),'MEMBERSHIP_DATA_INCOMPLETE',409,'unknown membership state cannot be treated as expired');
$store->state=mq_state();$store->state['accounts']['child']=null;
mq_reject(fn()=>mq_call($store,fn()=>$service->options('parent','child',$now)),'MEMBERSHIP_DATA_INCOMPLETE',409,'malformed account record fails explicitly');
$store->state=mq_state();
foreach([null,[],['BASIC'],' BASIC','basic',1] as $badCode)mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self',$badCode,$now)),'MEMBERSHIP_PLAN_INVALID',422,'invalid or array planCode is rejected');
foreach(['TRIAL','MISSING'] as $badCode)mq_reject(fn()=>mq_call($store,fn()=>$service->quote('parent','self',$badCode,$now)),'PLAN_UNAVAILABLE',404,'unavailable target plan cannot be quoted');

$referencePath=dirname(__DIR__).'/database/seeds/membership-plans-reference-20261124-v1.json';
$tempCatalog=tempnam(sys_get_temp_dir(),'mq-catalog-');$tempState=dirname(__DIR__).'/runtime/verification-membership-renewal-'.bin2hex(random_bytes(8)).'.json';
try{
    $seed=json_decode(file_get_contents($referencePath),true,32,JSON_THROW_ON_ERROR);$seed['plans'][1]['price']='399.01';file_put_contents($tempCatalog,json_encode($seed,JSON_THROW_ON_ERROR));
    $store->state['identity']['planCode']='BASIC';$store->state['identity']['expiresAt']=$now->modify('+15 days +12 hours')->format('Y-m-d\TH:i:s.uP');
    $fractional=new MembershipQuoteService($store,$tempCatalog);$fractionalQuote=mq_call($store,fn()=>$fractional->quote('parent','self','CUSTOM',$now));
    mq_equal($fractionalQuote['creditAmount'],'199.51','exact half-cent remaining value of a fractional catalog price rounds upward');mq_balanced($fractionalQuote);
    $store->state=mq_state();
    $seed=json_decode(file_get_contents($referencePath),true,32,JSON_THROW_ON_ERROR);$seed['plans'][4]['price']='1888.00';file_put_contents($tempCatalog,json_encode($seed,JSON_THROW_ON_ERROR));
    $samePrice=new MembershipQuoteService($store,$tempCatalog);
    mq_check(!in_array('CUSTOM',array_column(mq_call($store,fn()=>$samePrice->options('parent','self',$now))['plans'],'planCode'),true),'different plan at same price is not offered as an upgrade');
    mq_reject(fn()=>mq_call($store,fn()=>$samePrice->quote('parent','self','CUSTOM',$now)),'MEMBERSHIP_DOWNGRADE_NOT_ALLOWED',409,'different plan at same price cannot bypass filtering');
    $seed['plans'][4]['permissions'][]=$seed['plans'][4]['permissions'][0];file_put_contents($tempCatalog,json_encode($seed,JSON_THROW_ON_ERROR));
    mq_reject(fn()=>mq_call($store,fn()=>$samePrice->plans('parent')),'MEMBERSHIP_CATALOG_INVALID',409,'duplicate catalog permission is rejected');
    file_put_contents($tempCatalog,'not json');
    mq_reject(fn()=>mq_call($store,fn()=>$samePrice->plans('parent')),'MEMBERSHIP_CATALOG_INVALID',409,'corrupt reference is never replaced by zero-priced plans');
    $realStore=new JsonStore($tempState);$realStore->update(fn($state)=>mq_state()+$state);$before=file_get_contents($tempState);$realService=new MembershipQuoteService($realStore);
    $realService->plans('parent');$realService->options('parent','self',$now);$realService->quote('parent','child','CUSTOM',$now);
    mq_equal(file_get_contents($tempState),$before,'all read-only endpoints leave persisted JSON bytes unchanged');
}finally{if(is_file($tempCatalog))unlink($tempCatalog);if(is_file($tempState))unlink($tempState);}

echo 'PASSED '.$passed." membership renewal assertions. No network or payment operations.\n";
