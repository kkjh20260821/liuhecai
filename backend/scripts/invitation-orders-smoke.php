<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountDirectory,InvitationService,InvitationOrderService,AccountException};

final class InvitationCountingStore extends JsonStore
{
    public int $reads=0;
    public function read():array{$this->reads++;return parent::read();}
}
$path=dirname(__DIR__).'/runtime/verification-invitation-orders-'.bin2hex(random_bytes(8)).'.json';
$store=new InvitationCountingStore($path);$service=new InvitationOrderService($store);$invites=new InvitationService($store);$passed=0;
putenv('DEMO_INVITE_LIMIT=5');putenv('DEMO_TRIAL_MAX_PARENT_DEPTH=1');putenv('APP_TIMEZONE=Asia/Shanghai');
function io_check(bool $valid,string $label):void{global $passed;if(!$valid)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function io_reject(callable $call,string $code,int $status,string $label):void{try{$call();}catch(AccountException $error){io_check($error->errorCode===$code&&$error->getCode()===$status,$label);return;}throw new RuntimeException('Accepted '.$label);}
function io_child(InvitationService $invites,string $parent,string $name):array{$draft=$invites->draft($parent);return $invites->register($parent,['draftId'=>$draft['draftId'],'name'=>$name,'password'=>'HistoryFixture_123','confirmPassword'=>'HistoryFixture_123','rewardRate'=>0,'planCode'=>'TRIAL']);}
function io_order(string $id,string $owner,string $created,string $status='RECORDED'):array{return ['id'=>$id,'ownerId'=>$owner,'createdAt'=>$created,'status'=>$status,'items'=>array_fill(0,49,['number'=>1,'amount'=>'1.00']),'rawText'=>'PRIVATE SOURCE','totalAmount'=>'49.00','requestId'=>'same-source','lotteryCode'=>'MACAU'];}
$a=io_child($invites,'demo-account','统计甲');$b=io_child($invites,'demo-account','统计乙');$c=io_child($invites,$a['id'],'统计孙级');
$now=new DateTimeImmutable('2026-11-24T22:00:00+08:00');
$empty=$service->history('demo-account',$a['id'],$now);
io_check(count($empty['items'])===30&&$empty['totalCount']===0,'empty existing business partition returns thirty known zero counts');
io_check($empty['items'][0]['businessDate']==='2026-11-24'&&$empty['items'][29]['businessDate']==='2026-10-26','thirty descending displayed business dates match source window');
io_check($empty['items'][29]['startsAt']==='2026-10-25T17:00:00+08:00'&&$empty['items'][0]['endsAt']==='2026-11-24T17:00:00+08:00','authoritative start and end boundaries are explicit');
$orders=[
    io_order('lower',$a['id'],'2026-10-25 17:00:00'),
    io_order('outside-lower',$a['id'],'2026-10-25 16:59:59'),
    io_order('latest-start',$a['id'],'2026-11-23 17:00:00'),
    io_order('previous-end',$a['id'],'2026-11-23 16:59:59'),
    io_order('latest-last',$a['id'],'2026-11-24T16:59:59.999999+08:00'),
    io_order('outside-upper',$a['id'],'2026-11-24 17:00:00'),
    io_order('utc',$a['id'],'2026-11-24T08:30:00Z'),
    io_order('offset',$a['id'],'2026-11-24T17:00:00+09:00'),
    io_order('error',$a['id'],'2026-11-24 12:00:00','ERROR'),
    io_order('settled',$a['id'],'2026-11-24 13:00:00','SETTLED'),
    io_order('deleted',$a['id'],'invalid ignored timestamp','DELETED'),
    io_order('other-owner',$b['id'],'invalid other account timestamp'),
];
$orders[9]['lotteryCode']='HONGKONG';
$store->update(function($state)use($a,$b,$c,$orders){$state['accountBusiness'][$a['id']]['orders']=$orders;$state['accountBusiness'][$b['id']]['orders']=[io_order('b-private',$b['id'],'2026-11-24 12:00:00')];$state['accountBusiness'][$c['id']]['orders']=[io_order('grandchild-private',$c['id'],'2026-11-24 12:00:00')];$state['orders']=[io_order('primary-private','demo-account','2026-11-24 12:00:00')];return $state;});
$store->reads=0;$before=file_get_contents($path);$result=$service->history('demo-account',$a['id'],$now);
io_check($store->reads===1,'authorization and data use exactly one root snapshot');
io_check(file_get_contents($path)===$before,'history read does not change state');
io_check($result['totalCount']===8,'counts active parent records across lotteries including error and settled, excluding deleted and other owners');
io_check($result['items'][0]['orderCount']===6&&$result['items'][1]['orderCount']===1&&$result['items'][29]['orderCount']===1,'17:00 inclusive starts, exclusive ends, fractional and offset timestamps are assigned correctly');
io_check(array_sum(array_column($result['items'],'orderCount'))===$result['totalCount'],'total equals only the displayed thirty rows');
io_check($result['scope']['counted']==='ACTIVE_ORDER_RECORDS'&&$result['scope']['sourceCountVerified']===false,'local counting policy is explicit and source backend remains unverified');
io_check(!str_contains(json_encode($result),'PRIVATE SOURCE')&&!str_contains(json_encode($result),'latest-start')&&!str_contains(json_encode($result),'password')&&!str_contains(json_encode($result),'49.00'),'statistics omit order contents IDs amounts and secrets');
io_check($service->history('demo-account',$b['id'],$now)['totalCount']===1,'sibling partition never merged with target');
io_check($service->history($a['id'],$c['id'],$now)['totalCount']===1,'a child parent can read only its own direct invite');
foreach([['demo-account','demo-account'],[$a['id'],$b['id']],['demo-account',$c['id']],[$b['id'],$a['id']],[$a['id'],'demo-account'],['demo-account','unknown']] as [$owner,$id])io_reject(fn()=>$service->history($owner,$id,$now),'INVITE_NOT_FOUND',404,'self sibling ancestor grandchild or unknown target is hidden: '.$owner.' / '.$id);
io_reject(fn()=>$service->history('unknown',$a['id'],$now),'AUTH_REQUIRED',401,'unknown requesting identity is rejected');
$store->update(function($state)use($a){$state['accounts'][$a['id']]['status']='DISABLED';$state['accounts'][$a['id']]['expiresAt']='2020-01-01T00:00:00+08:00';return $state;});
io_check($service->history('demo-account',$a['id'],$now)['totalCount']===8,'disabled expired direct account keeps readable history');
io_reject(fn()=>$service->history($a['id'],$c['id'],$now),'AUTH_REQUIRED',401,'disabled requester cannot query its descendants');
$store->update(function($state)use($a){$state['accounts'][$a['id']]['status']='ACTIVE';return $state;});
io_check($service->history($a['id'],$c['id'],$now)['totalCount']===1,'expired active parent retains read-only statistics');
$store->update(function($state)use($b){$state['accounts'][$b['id']]['status']='DELETED';return $state;});
io_reject(fn()=>$service->history('demo-account',$b['id'],$now),'INVITE_NOT_FOUND',404,'deleted child history cannot be requested by stale id');
$before17=$service->history('demo-account',$a['id'],new DateTimeImmutable('2026-11-24T16:59:00+08:00'));
$after17=$service->history('demo-account',$a['id'],new DateTimeImmutable('2026-11-24T17:01:00+08:00'));
io_check($before17['scope']['anchorDate']===$after17['scope']['anchorDate'],'source date window does not silently roll over at 17:00');
io_check($before17['totalCount']===7&&$after17['totalCount']===8,'timestamps later than authoritative asOf are not counted');
io_check($service->history('demo-account',$a['id'],new DateTimeImmutable('2026-11-24T07:59:59+08:00'))['scope']['anchorDate']==='2026-11-23','UTC anchor date before Shanghai 08:00');
io_check($service->history('demo-account',$a['id'],new DateTimeImmutable('2026-11-24T08:00:00+08:00'))['scope']['anchorDate']==='2026-11-24','UTC anchor date at Shanghai 08:00');
$leap=$service->history('demo-account',$a['id'],new DateTimeImmutable('2028-03-01T22:00:00+08:00'));
io_check($leap['items'][1]['businessDate']==='2028-02-29'&&$leap['items'][29]['businessDate']==='2028-02-01','leap-year calendar produces thirty real consecutive dates');
$newYear=$service->history('demo-account',$a['id'],new DateTimeImmutable('2027-01-01T22:00:00+08:00'));
io_check($newYear['items'][1]['businessDate']==='2026-12-31'&&$newYear['items'][29]['businessDate']==='2026-12-03','calendar crosses year without dropping or duplicating a day');
$oldTimezone=date_default_timezone_get();date_default_timezone_set('America/New_York');
io_check($service->history('demo-account',$a['id'],$now)===$result,'server process timezone cannot change explicit Shanghai ranges');date_default_timezone_set($oldTimezone);
$oldSetting=getenv('APP_TIMEZONE');putenv('APP_TIMEZONE=UTC');
$store->update(function($state)use($a){$state['accountBusiness'][$a['id']]['orders']=[io_order('utc-writer',$a['id'],'2026-11-23 10:00:00'),io_order('explicit-offset',$a['id'],'2026-11-23T18:00:00+08:00')];return $state;});
$utcWriter=$service->history('demo-account',$a['id'],$now);
io_check($utcWriter['items'][0]['orderCount']===2&&$utcWriter['items'][1]['orderCount']===0,'legacy timestamps use configured writer timezone; explicit offset remains authoritative');
io_check($utcWriter['scope']['legacyTimeZone']==='UTC','legacy timestamp interpretation is disclosed in scope');
putenv($oldSetting===false?'APP_TIMEZONE':'APP_TIMEZONE='.$oldSetting);
foreach(['2026-02-30 12:00:00','2026-11-24 24:00:00','yesterday','2026-11-24','2026-11-24T12:00:00','2026-11-24T12:00:00+25:00'] as $bad){
    $store->update(function($state)use($a,$orders,$bad){$state['accountBusiness'][$a['id']]['orders']=array_merge($orders,[io_order('bad',$a['id'],$bad)]);return $state;});
    io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'malformed date cannot masquerade as zero: '.$bad);
}
$store->update(function($state)use($a,$orders){$state['accountBusiness'][$a['id']]['orders']=array_merge($orders,[$orders[0]]);return $state;});
io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'duplicate active order identity cannot inflate counts');
foreach([null,''] as $owner){$store->update(function($state)use($a,$owner){$row=io_order('ambiguous-owner',$a['id'],'2026-11-24 12:00:00');$row['ownerId']=$owner;$state['accountBusiness'][$a['id']]['orders']=[$row];return $state;});io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'ambiguous active order owner cannot masquerade as zero');}
$store->update(function($state)use($a){$state['accountBusiness'][$a['id']]['orders']='broken';return $state;});
io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'malformed order collection cannot masquerade as empty');
foreach(['broken',42,null,['orders'=>null]] as $partition){
    $store->update(function($state)use($a,$partition){$state['accountBusiness'][$a['id']]=$partition;return $state;});
    io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'explicitly malformed partition cannot become an empty history');
}
$store->update(function($state){$state['accountBusiness']=null;return $state;});
io_reject(fn()=>$service->history('demo-account',$a['id'],$now),'INVITE_ORDER_DATA_INCOMPLETE',409,'malformed account partition root cannot become an empty history');
$store->update(function($state)use($a,$orders){$state['accountBusiness'][$a['id']]['orders']=$orders;return $state;});
$fresh=new InvitationOrderService(new JsonStore($path));io_check($fresh->history('demo-account',$a['id'],$now)['totalCount']===8,'restart reads persisted counts without precomputed cache');
echo "PASSED $passed invitation order assertions. Fixture: ".basename($path)."\n";
