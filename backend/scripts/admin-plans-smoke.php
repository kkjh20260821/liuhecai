<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountException,AdminMemberService,AdminPlanService,JsonStore,MembershipCatalog,MembershipQuoteService};
function plan_path(): string {
    $p=getenv('DFH_STATE_PATH');if(getenv('DB_DRIVER')!=='json'||!$p||!preg_match('/^verification-admin-plans-[A-Za-z0-9_-]+\.json$/D',basename($p))||realpath(dirname($p))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Require isolated runtime/verification-admin-plans-*.json');return $p;
}
if(($argv[1]??'')==='--serve'){
    plan_path();if(getenv('APP_HOST')!=='127.0.0.1'||getenv('APP_PORT')!=='8898')throw new RuntimeException('Use dedicated localhost8898');
    $argv=$_SERVER['argv']=[__FILE__,'start'];support\App::run();return;
}
final class PlanMemoryStore extends JsonStore {
    public int $reads=0;public int $writes=0;
    public function __construct(public array $state){}
    public function read():array{$this->reads++;return $this->state;}
    public function update(callable $mutator):array{$next=$mutator($this->state);$this->state=$next;$this->writes++;return $next;}
}
function plan_fixture():array {
    $s=JsonStore::upgrade(JsonStore::seed());$s['identity']=AccountDirectory::primary($s);
    $s['identity']['membershipStatus']='PAID';$s['identity']['planCode']='ENTERPRISE';$s['identity']['planName']='专业版';$s['identity']['expiresAt']=gmdate(DATE_ATOM,time()+86400*2);$s['identity']['rewardRate']=0;
    $s['accounts']['plan-trial']=array_merge($s['identity'],['id'=>'plan-trial','login'=>'plan-trial@example.test','parentId'=>$s['identity']['id'],'membershipStatus'=>'TRIAL','planCode'=>'TRIAL','planName'=>'试用','expiresAt'=>gmdate(DATE_ATOM,time()+86400)]);
    $s['walletBalances']=[$s['identity']['id']=>1000000];$s['walletLedger']=[['id'=>'legacy-wallet-marker']];$s['subscriptions']=[['id'=>'legacy-sub-marker']];$s['billingReceipts']=['legacy-billing'=>['amount'=>'1.00']];$s['exportLimits']=[$s['identity']['id']=>13];
    $s['adminSessions']=[];foreach(['super','plans','other','business','expired'] as $kind)$s['adminSessions']['plan-'.$kind]=['login'=>$kind.'@example.test','roles'=>[$kind==='super'?'SUPER_ADMIN':($kind==='business'?'BOSS':'ADMIN')],'permissions'=>$kind==='plans'?['ADMIN_PLANS']:[],'expiresAt'=>time()+($kind==='expired'?-1:3600)];
    $s['sessions']['sha256:'.hash('sha256','plan-user')]=['sessionId'=>'plan-user','accountId'=>$s['identity']['id'],'login'=>$s['identity']['login'],'identityVersion'=>1,'createdAt'=>gmdate(DATE_ATOM),'lastActiveAt'=>gmdate(DATE_ATOM),'expiresAt'=>time()+3600];return $s;
}
$passed=0;
function plan_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function plan_error(callable $f,string $code,int $status,string $label):void{try{$f();}catch(AccountException $e){plan_check($e->errorCode===$code&&$e->getCode()===$status,$label);return;}throw new RuntimeException('Accepted '.$label);}
function plan_invalid(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException){plan_check(true,$label);return;}throw new RuntimeException('Accepted '.$label);}
function plan_input(array $row,string $key,array $override=[]):array{return array_replace(array_intersect_key($row,array_flip(array_merge(MembershipCatalog::FIELDS,['revision','catalogVersion'])))+['requestId'=>'plan-test-'.$key],$override);}
function plan_rows(AdminPlanService $service,string $actor='super'):array{return array_column($service->listing('plan-'.$actor),null,'planCode');}
function plan_protected(array $state):array{return array_diff_key($state,array_flip(['membershipCatalog','membershipCatalogReceipts','membershipCatalogAudit']));}
if(($argv[1]??'')==='--fixture-only')return;

$store=new PlanMemoryStore(plan_fixture());$service=new AdminPlanService($store);$quotes=new MembershipQuoteService($store);$owner=$store->state['identity']['id'];$before=$store->read();$rows=plan_rows($service);
plan_check(count($rows)===7&&$store->state===$before&&$store->writes===0,'unconfigured catalog reads seven immutable seed plans without initialization writes');
plan_check($rows['TRIAL']['revision']===1&&$rows['BASIC']['price']==='399.00'&&$rows['TRIAL']['capabilities']['write'],'seed plan revision price and super trial capability');
$ordinary=plan_rows($service,'plans');plan_check($ordinary['BASIC']['capabilities']['write']&&!$ordinary['TRIAL']['capabilities']['write']&&!$ordinary['TRIAL']['capabilities']['trialRankingLimit'],'ordinary plan admin can write paid plan but not trial');
foreach(['super'=>true,'plans'=>true,'other'=>false] as $kind=>$allowed){$me=(new AdminMemberService($store))->me('plan-'.$kind);plan_check($me['planCapabilities']['write']===$allowed,'auth me exposes plan ability '.$kind);}
foreach(['other','business'] as $kind)plan_error(fn()=>$service->listing('plan-'.$kind),'FORBIDDEN',403,'listing denies non-plan role '.$kind);
foreach(['expired','unknown'] as $kind)plan_error(fn()=>$service->listing('plan-'.$kind),'AUTH_REQUIRED',401,'listing denies invalid session '.$kind);
plan_invalid(fn()=>$service->listing('plan-super',['page'=>1]),'no pagination or unknown query fields');
$input=plan_input($rows['BASIC'],'first',['planName'=>' 配置基础版 ','price'=>'500.10','durationDays'=>20,'rankingLimit'=>600]);$saved=$service->save('plan-plans','BASIC',$input,$input['requestId']);$frozen=$store->state;
plan_check($saved['planName']==='配置基础版'&&$saved['price']==='500.10'&&$saved['revision']===2&&$saved['catalogVersion']!==$rows['BASIC']['catalogVersion'],'save updates name price period revision and global version');
plan_check(count($frozen['membershipCatalog']['plans'])===7&&count($frozen['membershipCatalog']['history'])===2&&$frozen['membershipCatalog']['history'][0]['catalogMode']==='REFERENCE','first save freezes all original plans and immutable original snapshot');
plan_check(count($frozen['membershipCatalogReceipts'])===1&&count($frozen['membershipCatalogAudit'])===1&&plan_protected($frozen)===plan_protected($before),'catalog receipt audit and snapshot commit together without account financial export changes');
$reads=$store->reads;$options=$quotes->options($owner,'plan-trial');plan_check($store->reads===$reads+1&&$options['catalogMode']==='LOCAL_CONFIGURED'&&$options['updatedAt']!==null&&$options['observedAt']===$frozen['membershipCatalog']['observedAt'],'options uses one root snapshot with separate local update and observed timestamps');
$optionMap=array_column($options['plans'],null,'planCode');plan_check($optionMap['BASIC']['planName']==='配置基础版'&&$optionMap['BASIC']['durationDays']===20&&$optionMap['BASIC']['rankingLimit']===600,'saved user options consume configured field values');
$clock=new DateTimeImmutable('2026-11-25T00:00:00+08:00');$reads=$store->reads;$quote=$quotes->quote($owner,'plan-trial','BASIC',$clock);
plan_check($store->reads===$reads+1&&$quote['planPrice']==='500.10'&&$quote['expiresAt']==='2026-12-15T00:00:00.000000+08:00'&&$quote['paymentAvailable']&&$quote['paymentMethod']==='ACCOUNT_WALLET'&&$quote['intentRequired']&&!$quote['externalPayment']&&!$quote['quotePolicy']['sourceVerified']&&$store->state===$frozen,'quote consumes configured price and 20 days with local-wallet intent required and no mutation');
$retry=$service->save('plan-plans','BASIC',$input);plan_check($retry['replayed']&&$retry['catalogVersion']===$saved['catalogVersion']&&$store->state===$frozen,'lost-response save replays exact original version without new history audit');
plan_error(fn()=>$service->save('plan-plans','BASIC',array_replace($input,['price'=>'501.00'])),'IDEMPOTENCY_CONFLICT',409,'same key changed contents rejected');
plan_error(fn()=>$service->save('plan-super','PROFESSIONAL',plan_input($rows['PROFESSIONAL'],'old-global')),'CATALOG_CHANGED',409,'untouched plan still requires current global catalog version');
$latest=plan_rows($service);plan_error(fn()=>$service->save('plan-super','BASIC',plan_input($latest['BASIC'],'old-row',['revision'=>1])),'PLAN_CHANGED',409,'current global version cannot bypass stale plan revision');
$new=plan_input($latest['BASIC'],'new-zero',['planName'=>'零价配置','price'=>0,'revision'=>0,'durationDays'=>31,'rankingLimit'=>10,'sortOrder'=>80,'permissions'=>MembershipCatalog::REQUIRED]);$zero=$service->save('plan-plans','LEVEL_8',$new);
$q=$quotes->quote($owner,'plan-trial','LEVEL_8',$clock);plan_check($zero['price']==='0.00'&&$zero['revision']===1&&$q['planPrice']==='0.00'&&$q['paymentAmount']==='0.00'&&$q['rewardAmount']==='0.00','new ordinary zero-price plan is configurable and quote arithmetic supports zero');
plan_check($q['canAfford']&&$q['paymentAvailable']&&$q['intentRequired']&&$q['paymentMethod']==='ACCOUNT_WALLET'&&!$q['externalPayment'],'zero amount still requires a local-wallet intent and never enables external payment');
$latest=plan_rows($service);plan_error(fn()=>$service->save('plan-plans','LEVEL_8',plan_input($latest['LEVEL_8'],'duplicate',['revision'=>0])),'PLAN_CHANGED',409,'new revision zero cannot overwrite retained code');
$oldHistory=$store->state['membershipCatalog']['history'];$inactive=$service->save('plan-super','ENTERPRISE',plan_input($latest['ENTERPRISE'],'inactive',['active'=>false]));
$options=$quotes->options($owner,'self');plan_check($options['unavailableReason']===null&&$options['account']['planCode']==='ENTERPRISE'&&!in_array('ENTERPRISE',array_column($options['plans'],'planCode'),true),'disabled current paid plan remains identifiable but absent from purchasable options');
plan_error(fn()=>$quotes->quote($owner,'self','ENTERPRISE'),'PLAN_UNAVAILABLE',404,'disabled plan cannot receive new quote');
plan_check(array_slice($store->state['membershipCatalog']['history'],0,count($oldHistory))===$oldHistory,'later writes retain every earlier immutable catalog snapshot');
$latest=plan_rows($service);$trial=plan_input($latest['TRIAL'],'trial',['rankingLimit'=>120]);
plan_error(fn()=>$service->save('plan-plans','TRIAL',$trial),'FORBIDDEN',403,'ordinary plan administrator cannot modify trial');
foreach(['planName'=>'changed','price'=>'1.00','durationDays'=>4,'active'=>false,'sortOrder'=>1,'permissions'=>MembershipCatalog::REQUIRED] as $field=>$value)plan_invalid(fn()=>$service->save('plan-super','TRIAL',array_replace($trial,[$field=>$value,'requestId'=>'plan-trial-'.$field])),'trial fixed field rejected '.$field);
$r=$service->save('plan-super','TRIAL',$trial);plan_check($r['rankingLimit']===120&&$r['durationDays']===3&&$r['revision']===2,'super changes only trial limit leaving source period and all permissions');
plan_check(plan_protected($store->state)===plan_protected($before),'all plan configuration keeps legacy trial registration and existing account entitlements unchanged');
$latest=plan_rows($service);$good=plan_input($latest['BASIC'],'invalid');
$cases=[['price',-1],['price','100000000.00'],['price','1.001'],['price','1e2'],['price',true],['durationDays',0],['durationDays',367],['durationDays','31'],['durationDays',1.5],['rankingLimit',0],['rankingLimit',2147483648],['sortOrder',-1],['sortOrder',1000001],['active',1],['planName',' '],['planName',str_repeat('密',65)],['permissions',['ADMIN_PLANS']],['permissions',[]],['permissions',array_merge(MembershipCatalog::REQUIRED,['IMAGE_BET'])]];
foreach($cases as $i=>[$field,$value])plan_invalid(fn()=>$service->save('plan-super','BASIC',array_replace($good,[$field=>$value,'requestId'=>'plan-invalid-'.$i])),'reject invalid '.$field.' case '.$i);
foreach(['a','lowercase','1PLAN',str_repeat('A',17),'AA-BB'] as $code)plan_invalid(fn()=>$service->save('plan-super',$code,$good),'strict immutable code '.$code);
plan_invalid(fn()=>$service->save('plan-super','BASIC',$good,'different-key'),'inconsistent header and body request key');
plan_invalid(fn()=>$service->save('plan-super','BASIC',$good+['walletBalance'=>'999']),'unknown field cannot mutate wallet');
plan_invalid(fn()=>$service->save('plan-super','BASIC',array_diff_key($good,['active'=>true])),'full seven fields required');
$store->state['adminSessions']['plan-plans']['permissions']=[];plan_error(fn()=>$service->save('plan-plans','BASIC',$input),'FORBIDDEN',403,'receipt replay rechecks current administrator ability');$store->state['adminSessions']['plan-plans']['permissions']=['ADMIN_PLANS'];
$roleStore=new PlanMemoryStore(plan_fixture());$roleService=new AdminPlanService($roleStore);$roleInput=plan_input(plan_rows($roleService)['BASIC'],'role-replay');$roleService->save('plan-super','BASIC',$roleInput);
$roleStore->state['adminSessions']['plan-super']['roles']=['ADMIN'];$roleStore->state['adminSessions']['plan-super']['permissions']=['ADMIN_PLANS'];$roleReplay=$roleService->save('plan-super','BASIC',$roleInput);
plan_check($roleReplay['replayed']&&$roleReplay['capabilities']['write']&&!$roleReplay['capabilities']['trialRankingLimit'],'replayed response capabilities reflect current role rather than historical receipt');
foreach(['null','unknown-permission','bad-price','history'] as $kind){$broken=$store->state;if($kind==='null')$broken['membershipCatalog']=null;elseif($kind==='history')$broken['membershipCatalog']['history']=[];else{$broken['membershipCatalog']['plans'][1][$kind==='bad-price'?'price':'permissions']=$kind==='bad-price'?'1.001':['UNKNOWN'];}$badStore=new PlanMemoryStore($broken);$badService=new AdminPlanService($badStore);plan_error(fn()=>$badService->listing('plan-super'),'MEMBERSHIP_CATALOG_INVALID',409,'corrupt configured catalog cannot fall back to seed '.$kind);plan_error(fn()=>(new MembershipQuoteService($badStore))->plans($owner),'MEMBERSHIP_CATALOG_INVALID',409,'user catalog uses same full validation '.$kind);}
$boundaries=plan_input(plan_rows($service)['BASIC'],'boundary',['price'=>'99999999.99','durationDays'=>366,'rankingLimit'=>2147483647,'sortOrder'=>1000000]);$max=$service->save('plan-super','BASIC',$boundaries);plan_check($max['price']==='99999999.99'&&$max['rankingLimit']===2147483647,'exact maximum values remain precise');
foreach(plan_rows($service) as $code=>$row){if($code==='TRIAL'||!$row['active'])continue;$latest=plan_rows($service);$service->save('plan-super',$code,plan_input($latest[$code],'off-'.$code,['active'=>false]));}
plan_check($quotes->options($owner,'plan-trial')['plans']===[]&&count($service->listing('plan-super'))===8,'all paid plans disabled yields legitimate empty options and retains directory');

$catalogFile=tempnam(sys_get_temp_dir(),'plan-catalog-');
try{
    $seed=json_decode(file_get_contents(__DIR__.'/../database/seeds/membership-plans-reference-20261124-v1.json'),true,32,JSON_THROW_ON_ERROR);
    $fresh=new PlanMemoryStore(plan_fixture());$referenceQuotes=new MembershipQuoteService($fresh,$catalogFile);
    $zeroSeed=$seed;$zeroSeed['plans'][1]['price']='0.00';file_put_contents($catalogFile,json_encode($zeroSeed,JSON_THROW_ON_ERROR));
    plan_check($referenceQuotes->quote($owner,'plan-trial','BASIC',$clock)['paymentAmount']==='0.00','reference catalog also supports zero-priced ordinary plan');
    $original=file_get_contents(__DIR__.'/../database/seeds/membership-plans-reference-20261124-v1.json');
    foreach(['permissions','price','trial','mode','timestamp'] as $kind){$badSeed=$seed;
        if($kind==='permissions')$badSeed['plans'][1]['permissions'][]='ADMIN_PLANS';
        elseif($kind==='price')$badSeed['plans'][1]['price']='1.001';
        elseif($kind==='trial')$badSeed['plans'][0]['permissions']=MembershipCatalog::REQUIRED;
        elseif($kind==='mode')$badSeed['catalogMode']='LOCAL_CONFIGURED';
        else $badSeed['observedAt']='2026-02-30T00:00:00Z';
        file_put_contents($catalogFile,json_encode($badSeed,JSON_THROW_ON_ERROR));
        plan_error(fn()=>$referenceQuotes->plans($owner),'MEMBERSHIP_CATALOG_INVALID',409,'initial reference full validation '.$kind);
    }
    file_put_contents($catalogFile,'corrupted');$configured=new MembershipQuoteService($store,$catalogFile);
    plan_check($configured->plans($owner)['catalogVersion']===$store->state['membershipCatalog']['catalogVersion'],'configured snapshot never reloads or depends on changed seed file');
    plan_check(file_get_contents(__DIR__.'/../database/seeds/membership-plans-reference-20261124-v1.json')===$original,'tests and saves preserve checked-in source reference bytes');
    foreach(['plans'=>fn()=>$quotes->plans($owner),'options'=>fn()=>$quotes->options($owner,'plan-trial'),'quote-error'=>fn()=>$quotes->quote($owner,'plan-trial','BASIC')] as $label=>$read){
        $beforeRead=$store->reads;$unchanged=$store->state;try{$read();}catch(AccountException $e){if($e->errorCode!=='PLAN_UNAVAILABLE')throw $e;}
        plan_check($store->reads===$beforeRead+1&&$store->state===$unchanged,'configured '.$label.' uses exactly one immutable root snapshot');
    }
}finally{if(is_file($catalogFile))unlink($catalogFile);}

if(isset($argv[1])){
    $base=rtrim($argv[1],'/');if(parse_url($base,PHP_URL_HOST)!=='127.0.0.1'||parse_url($base,PHP_URL_PORT)!==8898)throw new RuntimeException('HTTP requires dedicated127.0.0.1:8898');
    $disk=new JsonStore(plan_path());$disk->update(fn()=>plan_fixture());$httpBefore=$disk->read();
    function plan_http(string $method,string $path,?array $body=null,string $actor='super',?string $key=null):array{global $base;$headers=['Content-Type: application/json'];if($actor==='user')$headers[]='Authorization: Bearer plan-user';elseif($actor==='ledger')$headers[]='Cookie: dfh_ledger=read-only';elseif($actor!=='anonymous')$headers[]='Cookie: dfh_admin=plan-'.$actor;if($key!==null)$headers[]='Idempotency-Key: '.$key;$c=curl_init($base.$path);curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>10]);if($body!==null)curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($c));curl_close($c);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];}
    [$status,$body]=plan_http('GET','/api/admin/plans');plan_check($status===200&&$body['code']==='0'&&array_is_list($body['data'])&&count($body['data'])===7,'HTTP catalog uses bare array and source-shaped string envelope');$rows=array_column($body['data'],null,'planCode');
    foreach(['anonymous','user','ledger','other'] as $kind){[$status]=plan_http('PUT','/api/admin/plans/BASIC',plan_input($rows['BASIC'],'http-denied'),$kind);plan_check($status===($kind==='other'?403:401),'HTTP administrator authorization '.$kind);}
    [$status,$body]=plan_http('GET','/api/admin/auth/me',null,'plans');plan_check($status===200&&$body['data']['planCapabilities']['write']&&!$body['data']['planCapabilities']['trialRankingLimit'],'HTTP admin me plan capability without member management');
    [$status]=plan_http('POST','/api/admin/plans/BASIC',plan_input($rows['BASIC'],'http-method'));plan_check($status===405,'HTTP method must be PUT');
    [$status]=plan_http('PUT','/api/admin/plans/BASIC?keyword=x',plan_input($rows['BASIC'],'http-query'));plan_check($status===422,'HTTP write query cannot alter scope');
    $input=plan_input($rows['BASIC'],'http-save',['planName'=>'HTTP目录','price'=>'0.00','durationDays'=>9]);[$status,$body]=plan_http('PUT','/api/admin/plans/BASIC',$input,'plans',$input['requestId']);plan_check($status===200&&$body['data']['planName']==='HTTP目录'&&$body['data']['revision']===2,'HTTP save returns one persisted plan');$saved=$body['data'];
    [$status,$body]=plan_http('GET','/api/invites/plans',null,'user');$sourcePlans=$body['data'];plan_check($status===200&&array_is_list($sourcePlans)&&count($sourcePlans)===7&&is_float($sourcePlans[0]['price']),'HTTP source catalog remains a bare array with numeric prices');
    [$status,$body]=plan_http('GET','/api/invites/catalog',null,'user');$userPlans=array_column($body['data']['plans'],null,'planCode');plan_check($status===200&&$body['data']['catalogMode']==='LOCAL_CONFIGURED'&&$userPlans['BASIC']['price']==='0.00','HTTP local catalog consumes administrator save');
    [$status,$body]=plan_http('GET','/api/invites/plan-trial/renewal-quote?planCode=BASIC',null,'user');plan_check($status===200&&$body['data']['paymentAmount']==='0.00'&&$body['data']['catalogVersion']===$saved['catalogVersion'],'HTTP configured zero-price quote uses saved version');
    [$status,$body]=plan_http('PUT','/api/admin/plans/BASIC',$input,'plans');plan_check($status===200&&$body['data']['replayed'],'HTTP identical request replays before stale version check');
    [$status,$body]=plan_http('PUT','/api/admin/plans/PROFESSIONAL',plan_input($rows['PROFESSIONAL'],'http-stale'));plan_check($status===409&&$body['code']==='CATALOG_CHANGED','HTTP global version conflict explicit');
    [$status]=plan_http('PUT','/api/admin/plans/TRIAL',plan_input($rows['TRIAL'],'http-trial'),'plans');plan_check($status===403,'HTTP ordinary admin cannot write trial');
    [$status,$body]=plan_http('GET','/api/admin/plans');$current=array_column($body['data'],null,'planCode');[$status]=plan_http('PUT','/api/admin/plans/BASIC',plan_input($current['BASIC'],'http-off',['active'=>false]));plan_check($status===200,'HTTP inactive save persists');
    [$status,$body]=plan_http('GET','/api/invites/plan-trial/renewal-quote?planCode=BASIC',null,'user');plan_check($status===404&&$body['code']==='PLAN_UNAVAILABLE','HTTP inactive user target no longer quoted');
    plan_check(plan_protected($disk->read())===plan_protected($httpBefore),'HTTP catalog operations preserve all account business finance and export state');
}
echo 'PASSED '.$passed.' admin plan assertions.'.PHP_EOL;
