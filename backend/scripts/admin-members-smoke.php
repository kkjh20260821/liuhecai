<?php
require __DIR__.'/bootstrap.php';

use app\support\{AccountDirectory,AccountException,AdminMemberService,AuthService,JsonStore};

function member_test_path(): string {
    $path=getenv('DFH_STATE_PATH');
    if(getenv('DB_DRIVER')!=='json'||!$path||!preg_match('/^verification-(?:finance-)?admin-members-[A-Za-z0-9_-]+\.json$/D',basename($path))||realpath(dirname($path))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Require DB_DRIVER=json and isolated backend/runtime/verification-admin-members-*.json');
    return $path;
}
if(($argv[1]??'')==='--serve'){
    member_test_path();
    if(getenv('APP_HOST')!=='127.0.0.1'||getenv('APP_PORT')!=='8898')throw new RuntimeException('Member smoke server requires dedicated loopback port 8898');
    $argv=$_SERVER['argv']=[__FILE__,'start'];support\App::run();return;
}

$passed=0;
function member_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function member_error(callable $call,string $code,int $status,string $label): void {try{$call();}catch(AccountException $e){member_check($e->errorCode===$code&&$e->getCode()===$status,$label);return;}throw new RuntimeException('Accepted '.$label);}
function member_invalid(callable $call,string $label): void {try{$call();}catch(InvalidArgumentException){member_check(true,$label);return;}throw new RuntimeException('Accepted '.$label);}
function member_fixture(): array {
    $s=JsonStore::upgrade(JsonStore::seed());$primary=AccountDirectory::primary($s);$primary['membershipStatus']='DEMO';$primary['expiresAt']=null;$primary['passwordHash']=password_hash('MemberSmoke_123',PASSWORD_BCRYPT);$s['identity']=$primary;$s['accounts']=[];
    foreach(['a','b','c','deleted'] as $id){
        $a=array_merge($primary,['id'=>'member-'.$id,'login'=>'member-'.$id.'@example.test','displayName'=>'会员'.$id,'status'=>$id==='b'?'DISABLED':($id==='deleted'?'DELETED':'ACTIVE'),
            'parentId'=>$id==='c'?'member-a':$primary['id'],'membershipStatus'=>$id==='b'?'PAID':'TRIAL','expiresAt'=>gmdate(DATE_ATOM,time()+($id==='b'?-86400:604800)),
            'createdAt'=>'2026-01-01T00:00:00+08:00','rewardRate'=>null,'revision'=>1,'version'=>1]);
        AccountDirectory::save($s,$a);
    }
    $s['adminSessions']=[];
    foreach(['super','scoped','other-module','no-scope','empty','bad-scope','business-role','expired'] as $kind){
        $s['adminSessions']['member-admin-'.$kind]=['id'=>'admin-'.$kind,'login'=>$kind.'@example.test','roles'=>[$kind==='super'?'SUPER_ADMIN':($kind==='business-role'?'BOSS':'ADMIN')],
            'permissions'=>$kind==='other-module'?['ADMIN_FEEDBACK']:['ADMIN_MEMBERS'],'expiresAt'=>time()+($kind==='expired'?-1:3600)];
    }
    $s['adminSessions']['member-admin-scoped']['managedAccountIds']=['member-a','member-b'];
    $s['adminSessions']['member-admin-empty']['managedAccountIds']=[];
    $s['adminSessions']['member-admin-bad-scope']['managedAccountIds']=['a'=>true];
    $s['sessions']=[];$s['rememberedSessions']=[];
    foreach(['a','c'] as $kind){$a=$s['accounts']['member-'.$kind];
        $s['sessions']['sha256:'.hash('sha256','member-session-'.$kind)]=['sessionId'=>'sid-'.$kind,'accountId'=>$a['id'],'login'=>$a['login'],'identityVersion'=>1,'createdAt'=>gmdate(DATE_ATOM),'lastActiveAt'=>gmdate(DATE_ATOM),'expiresAt'=>time()+3600];
        $s['rememberedSessions']['sha256:'.hash('sha256','member-remember-'.$kind)]=['accountId'=>$a['id'],'login'=>$a['login'],'identityVersion'=>1,'expiresAt'=>time()+3600];
    }
    $good=$s['sessions']['sha256:'.hash('sha256','member-session-a')];
    $s['sessions']['expired-session']=array_merge($good,['expiresAt'=>time()-10]);
    $s['sessions']['stale-version']=array_merge($good,['identityVersion'=>0]);
    $s['sessions']['wrong-login']=array_merge($good,['login'=>'different@example.test']);
    $limit=max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6));$s['authAttempts']=[];
    foreach(['target','other','gate','password','legacy'] as $kind){
        $s['authAttempts']['attempt-'.$kind]=['count'=>$limit,'resetAt'=>time()+300];
        if($kind!=='legacy')$s['authAttempts']['attempt-'.$kind]+= ['kind'=>match($kind){'target','other'=>'login',default=>$kind},'accountId'=>$kind==='other'?'member-c':'member-a'];
    }
    $s['members']=[array_merge($s['members'][0],['id'=>'finance-same-login','login'=>'member-a@example.test','balance'=>'17.25'])];
    $s['walletBalances']=['member-a'=>12345];$s['walletLedger']=[['id'=>'untouched-wallet-marker']];$s['walletReceipts']=['untouched'=>['balance'=>'17.25']];
    $s['adminAudit']=[['id'=>'legacy-finance-audit']];$s['payments']=[['id'=>'legacy-finance-payment']];
    $s['quickTasks']=['queued-before-logout'=>['status'=>'QUEUED','ownerId'=>'member-a']];$s['adminMemberAudit']=[];$s['adminMemberReceipts']=[];
    return $s;
}
function member_protected(array $s): array {return array_intersect_key($s,array_flip(['members','payments','walletReceipts','adminAudit','walletBalances','walletLedger','quickTasks','orders','accountBusiness']));}
final class MemberTestStore extends JsonStore {
    public function __construct(public array $state){}
    public function read(): array {return $this->state;}
    public function update(callable $mutator): array {$next=$mutator($this->state);$this->state=$next;return $next;}
}
function member_setup(): array {$store=new MemberTestStore(member_fixture());return [$store,new AdminMemberService($store)];}
function member_payload(string $key,array $fields=[],int $revision=1): array {return ['requestId'=>'member-test-'.$key,'revision'=>$revision]+$fields;}

[$store,$svc]=member_setup();$before=$store->read();$all=$svc->listing('member-admin-super');$map=array_column($all,null,'userId');
member_check(array_is_list($all)&&count($all)===4&&!isset($map['member-deleted'])&&!isset($map['finance-same-login']),'canonical bare array excludes deleted and legacy finance members');
member_check($store->read()===$before,'directory reads do not mutate state');
member_check($map['member-a']['online']&&$map['member-a']['activeSessions']===1&&!$map['member-b']['online'],'online requires current status version login and unexpired session');
member_check($map['member-a']['walletBalance']==='123.45'&&$map['member-b']['walletBalance']===null&&$map['member-a']['totalRecharge']===null,'real wallet cents and unknown totals do not use legacy balance');
member_check($map['member-a']['periodRecordedOrders']===null&&!$map['member-a']['periodUsageComplete']&&$map['member-a']['rewardRate']===null,'unknown usage and reward rate remain unknown');
member_check($map['member-a']['failedLoginCount']===max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6))&&$map['member-a']['lockedUntil']!==null,'only indexed login buckets contribute target lock');
member_check(!str_contains(json_encode($all),'passwordHash')&&!str_contains(json_encode($all),'$2y$')&&!str_contains(json_encode($all),'member-session-a'),'DTO has no password hash or session token');
member_check(count($svc->listing('member-admin-super',['keyword'=>'MEMBER-A@EXAMPLE.TEST','_'=>'123']))===2,'keyword includes visible parent account case insensitively');
member_invalid(fn()=>$svc->listing('member-admin-super',['page'=>1]),'unknown list parameters rejected');
member_error(fn()=>$svc->listing('member-admin-super',['accountingGrantId'=>'grant']),'FORBIDDEN',403,'ledger grant cannot select canonical accounts');
$scoped=array_column($svc->listing('member-admin-scoped'),null,'userId');$relations=array_column($svc->relations('member-admin-scoped'),null,'userId');
member_check(count($scoped)===2&&$scoped['member-a']['parentAccount']===null&&$scoped['member-a']['totalChildren']===0,'explicit managed scope hides external parent and children');
member_check($relations['member-a']['parentUserId']===null&&$relations['member-a']['parentRewardRate']===null&&!$relations['member-a']['capabilities']['rewardRate'],'relations cannot expose or modify external parent');
member_check($svc->me('member-admin-super')['memberScope']['mode']==='ALL'&&$svc->me('member-admin-scoped')['memberScope']['mode']==='EXPLICIT','me distinguishes full and explicit scope');
foreach(['other-module','no-scope','bad-scope'] as $kind){$me=$svc->me('member-admin-'.$kind);member_check($me['memberScope']['mode']==='NONE'&&!in_array(true,$me['memberCapabilities'],true),'other admin can enter shell without member powers '.$kind);member_error(fn()=>$svc->listing('member-admin-'.$kind),'FORBIDDEN',403,'no inferred all-account scope '.$kind);}
member_check($svc->listing('member-admin-empty')===[],'explicit empty scope is empty');
foreach(['expired','missing'] as $kind)member_error(fn()=>$svc->me('member-admin-'.$kind),'AUTH_REQUIRED',401,'invalid administrator session '.$kind);
member_error(fn()=>$svc->me('member-admin-business-role'),'FORBIDDEN',403,'business role in admin session still rejected');
member_error(fn()=>$svc->mutate('member-admin-scoped','member-c','force-logout',member_payload('outside')),'MEMBER_NOT_FOUND',404,'scoped write cannot disclose external target');
member_error(fn()=>$svc->mutate('member-admin-super','member-deleted','force-logout',member_payload('deleted')),'MEMBER_NOT_FOUND',404,'deleted target cannot be mutated');
member_error(fn()=>$svc->mutate('member-admin-super','member-a','display-name',member_payload('stale',['displayName'=>'changed'],2)),'ACCOUNT_CHANGED',409,'stale revision rejected');
member_check($store->read()===$before,'rejected permissions and revisions leave whole state unchanged');

$p=member_payload('name',['displayName'=>' 新会员姓名 ']);$r=$svc->mutate('member-admin-super','member-a','display-name',$p);$after=$store->read();
member_check($r['member']['displayName']==='新会员姓名'&&$r['member']['revision']===2&&$after['accounts']['member-a']['version']===1,'name trims and advances revision without auth version');
member_check((new AuthService($store))->session('member-session-a')['displayName']==='新会员姓名','existing session immediately sees canonical renamed identity');
member_check($svc->mutate('member-admin-super','member-a','display-name',$p)['replayed']&&$store->read()===$after,'same request replays without revision audit or state changes');
member_error(fn()=>$svc->mutate('member-admin-super','member-a','display-name',array_merge($p,['displayName'=>'different'])),'IDEMPOTENCY_CONFLICT',409,'request id binds exact normalized operation');
member_check(count($after['adminMemberAudit'])===2&&member_protected($after)===member_protected($before),'rename produces account and batch audit without financial or business mutation');

foreach(['status','password','force-logout'] as $op){
    [$st,$service]=member_setup();$protected=member_protected($st->read());$fields=match($op){'status'=>['status'=>'DISABLED','reason'=>'测试停用'],'password'=>['newPassword'=>'六个汉字测试'],default=>[]};
    $input=member_payload($op,$fields);$r=$service->mutate('member-admin-super','member-a',$op,$input);$now=$st->read();
    member_check($now['accounts']['member-a']['version']===2&&$now['accounts']['member-a']['revision']===2&&$r['revokedSessions']===4,'version revision and all target sessions changed '.$op);
    member_check((new AuthService($st))->session('member-session-a')===null&&count($now['rememberedSessions'])===1&&(new AuthService($st))->session('member-session-c')!==null,'target sessions and remembered login revoked without other account '.$op);
    member_check(member_protected($now)===$protected&&!$r['queueRevocationPerformed'],'financial records and queued tasks unchanged '.$op);
    if($op==='password'){
        member_check(password_verify('六个汉字测试',$now['accounts']['member-a']['passwordHash']),'Unicode password actually authenticates bcrypt');
        member_check($service->mutate('member-admin-super','member-a',$op,$input)['replayed'],'same password replay verified with slow proof');
        member_error(fn()=>$service->mutate('member-admin-super','member-a',$op,array_merge($input,['newPassword'=>'other-password'])),'IDEMPOTENCY_CONFLICT',409,'different password cannot replay receipt');
        $text=json_encode($now,JSON_UNESCAPED_UNICODE);member_check(!str_contains($text,'六个汉字测试')&&!str_contains($text,hash('sha256','六个汉字测试'))&&!str_contains(json_encode($now['adminMemberAudit']),'passwordHash'),'state audit and receipts omit plaintext and fast password hash');
    }
}

[$st,$service]=member_setup();$r=$service->mutate('member-admin-super','member-a','unlock',member_payload('unlock'));$remaining=$st->read()['authAttempts'];
member_check($r['clearedAttempts']===1&&!isset($remaining['attempt-target'])&&count($remaining)===4,'unlock clears only indexed target login bucket');
member_check(isset($remaining['attempt-other'],$remaining['attempt-gate'],$remaining['attempt-password'],$remaining['attempt-legacy'])&&!$r['legacyLockStateKnown'],'other shared password and legacy lock buckets stay intact');

[$st,$service]=member_setup();$future=strtotime($st->read()['accounts']['member-a']['expiresAt']);$r=$service->mutate('member-admin-super','member-a','extend-expiry',member_payload('future',['days'=>2]));
member_check(strtotime($r['member']['expiresAt'])===$future+172800,'future expiry extends exactly 24 hours per day');
$start=time();$r=$service->mutate('member-admin-super','member-b','extend-expiry',member_payload('expired',['days'=>1]));
member_check(strtotime($r['member']['expiresAt'])>=$start+86400&&strtotime($r['member']['expiresAt'])<=time()+86400&&$r['member']['membershipStatus']==='PAID','expired disabled paid member renews from current time');
$r=$service->mutate('member-admin-super','demo-account','extend-expiry',member_payload('demo',['days'=>1]));
member_check($r['affectedMembers']===0&&$r['skippedMembers']===1&&$r['member']['revision']===1&&$r['skipped'][0]['reason']==='DEMO_NO_EXPIRY','unlimited demo skipped explicitly without fake paid expiry');
[$st,$service]=member_setup();$baseline=$st->read();$service->listing('member-admin-super',['keyword'=>'no-results']);$bulk=['requestId'=>'member-bulk-frozen','days'=>3];$r=$service->mutate('member-admin-super',null,'extend-all-expiry',$bulk);$frozen=$st->read();
member_check($r['targetCount']===4&&$r['affectedMembers']===3&&$r['skippedMembers']===1,'bulk includes trial expired disabled accounts independent of search');
$st->update(function($s){$new=$s['accounts']['member-c'];$new['id']='member-new';$new['login']='new@example.test';AccountDirectory::save($s,$new);return $s;});$retryBefore=$st->read();$retry=$service->mutate('member-admin-super',null,'extend-all-expiry',$bulk);
member_check($retry['replayed']&&$retry['targetCount']===4&&$st->read()===$retryBefore,'bulk receipt freezes targets and cannot extend twice or add new member');
member_check(member_protected($st->read())===member_protected($baseline),'bulk does not mutate financial or queued state');
[$st,$service]=member_setup();$st->state['accounts']['member-c']['expiresAt']='2026-02-30T00:00:00+08:00';$broken=$st->read();
member_error(fn()=>$service->mutate('member-admin-super',null,'extend-all-expiry',$bulk),'MEMBER_EXPIRY_UNKNOWN',409,'invalid final target expiry aborts entire bulk');
member_check($st->read()===$broken,'late bulk error rolls back earlier targets audits and receipt');
[$st,$service]=member_setup();$r=$service->mutate('member-admin-scoped',null,'extend-all-expiry',$bulk);
member_check($r['targetCount']===2&&$r['affectedMembers']===2&&$st->read()['accounts']['member-c']['revision']===1,'ordinary administrator bulk limited to explicit managed range');
$st->state['adminSessions']['member-admin-scoped']['managedAccountIds']=['member-a'];
member_error(fn()=>$service->mutate('member-admin-scoped',null,'extend-all-expiry',$bulk),'MEMBER_NOT_FOUND',404,'bulk replay rechecks current management range');

foreach([0,3651,1.5,'2',true,null] as $days)member_invalid(fn()=>$service->mutate('member-admin-super','member-a','extend-expiry',member_payload('invalid',['days'=>$days])),'strict integer days '.json_encode($days));
foreach(['short',str_repeat('密',25),"abc\0def"] as $password)member_invalid(fn()=>$service->mutate('member-admin-super','member-a','password',member_payload('invalid',['newPassword'=>$password])),'password Unicode byte and NUL boundary '.strlen($password));
member_invalid(fn()=>$service->mutate('member-admin-super','member-a','status',member_payload('invalid',['status'=>'DISABLED','reason'=>' '])),'status reason required');
member_invalid(fn()=>$service->mutate('member-admin-super','member-a','unlock',['requestId'=>'member-no-revision']),'single operation revision required');
member_invalid(fn()=>$service->mutate('member-admin-super','member-a','unlock',member_payload('invalid',[],0)),'zero revision rejected');
member_invalid(fn()=>$service->mutate('member-admin-super','member-a','unlock',member_payload('invalid',['walletBalance'=>'999'])),'unrecognized writable fields rejected');
member_invalid(fn()=>$service->mutate('member-admin-super','member-a','unlock',member_payload('invalid'),'different-header'),'header and body request ids must agree');
member_invalid(fn()=>$service->mutate('member-admin-super',null,'extend-all-expiry',member_payload('invalid',['days'=>1])),'bulk cannot take single-account revision');
[$st,$service]=member_setup();member_check($service->mutate('member-admin-super','member-a','unlock',['revision'=>1],'header-only-key')['requestId']==='header-only-key','header-only idempotency request accepted');

[$st,$service]=member_setup();$auth=new AuthService($st);$gate=$auth->access(getenv('DEMO_ACCESS_CODE')?:'local-demo-gate','fresh-login-ip');preg_match('/dfh_gate=([^;]+)/',$gate['headers']['Set-Cookie'][0],$match);
$bad=$auth->login(['username'=>'member-a@example.test','password'=>'incorrect'],$match[1],'','fresh-login-ip','Member smoke');$attempt=$st->read()['authAttempts'][hash('sha256','login|fresh-login-ip|member-a@example.test')];
member_check($bad['status']===401&&$attempt['kind']==='login'&&$attempt['accountId']==='member-a','new failed login records target index for safe unlock');
$login=$auth->login(['username'=>'member-a@example.test','password'=>'MemberSmoke_123'],$match[1],'','fresh-login-ip','Member smoke');$actual=$st->read()['accounts']['member-a'];
member_check($login['status']===200&&isset($actual['lastLoginAt'],$actual['lastActiveAt'])&&$actual['revision']===1,'successful login records activity without changing profile revision');

if(isset($argv[1])){
    $base=rtrim($argv[1],'/');$path=member_test_path();
    if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||parse_url($base,PHP_URL_PORT)!==8898)throw new RuntimeException('HTTP tests require independent localhost:8898');
    $disk=new JsonStore($path);$disk->update(fn()=>JsonStore::upgrade(member_fixture()));$httpBefore=$disk->read();
    function member_http(string $method,string $path,?array $body=null,string $actor='super',?string $key=null): array {
        global $base;$h=['Content-Type: application/json','Accept: application/json'];
        if($actor==='business')$h[]='Authorization: Bearer member-session-a';elseif($actor==='ledger')$h[]='Cookie: dfh_ledger=readonly-grant';elseif($actor!=='anonymous')$h[]='Cookie: dfh_admin=member-admin-'.$actor;
        if($key!==null)$h[]='Idempotency-Key: '.$key;
        $c=curl_init($base.$path);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$h,CURLOPT_TIMEOUT=>10]);if($body!==null)curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($c));curl_close($c);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
    }
    [$status,$body]=member_http('GET','/api/admin/members');member_check($status===200&&$body['code']==='0'&&array_is_list($body['data'])&&count($body['data'])===4,'HTTP canonical route returns source-shaped string envelope and bare list');
    [$status,$body]=member_http('GET','/api/admin/finance-members');member_check($status===200&&$body['data']['items'][0]['id']==='finance-same-login'&&$body['data']['items'][0]['balance']==='17.25','legacy finance route keeps own paginated identity balance');
    [$status,$body]=member_http('GET','/api/admin/auth/me',null,'other-module');member_check($status===200&&$body['data']['memberScope']['mode']==='NONE','HTTP other module admin retains shell identity');
    foreach(['anonymous','business','ledger'] as $actor){[$status]=member_http('PUT','/api/admin/members/member-a/display-name',member_payload('http-deny',['displayName'=>'denied']),$actor);member_check($status===401,'HTTP write requires independent administrator cookie '.$actor);}
    [$status]=member_http('GET','/api/admin/members',null,'other-module');member_check($status===403,'HTTP other module administrator cannot list accounts');
    [$status]=member_http('POST','/api/admin/members/member-c/force-logout',member_payload('http-outside'),'scoped');member_check($status===404,'HTTP scoped outsider concealed');
    [$status]=member_http('GET','/api/admin/members/member-a/force-logout');member_check($status===405,'HTTP method enforced');
    [$status]=member_http('PUT','/api/admin/members/member-a/display-name',['displayName'=>'missing']);member_check($status===422,'HTTP missing revision and request rejected');
    [$status]=member_http('POST','/api/admin/members/member-a/unlock',member_payload('http-bad'),'super','header-mismatch');member_check($status===422,'HTTP inconsistent idempotency header rejected');
    [$status]=member_http('POST','/api/admin/members/extend-all-expiry?keyword=a',['days'=>1,'requestId'=>'member-http-bulk']);member_check($status===422,'HTTP bulk cannot receive search scope');
    [$status]=member_http('GET','/api/admin/members?accountingGrantId=grant');member_check($status===403,'HTTP ledger selection denied for canonical lifecycle');
    $p=member_payload('http-name',['displayName'=>'HTTP姓名']);[$status,$body]=member_http('PUT','/api/admin/members/member-a/display-name',$p);member_check($status===200&&$body['data']['member']['revision']===2,'HTTP name mutation persists');
    [$status,$body]=member_http('PUT','/api/admin/members/member-a/display-name',$p,'super',$p['requestId']);member_check($status===200&&$body['data']['replayed'],'HTTP network retry replays receipt');
    [$status]=member_http('PUT','/api/admin/members/member-a/status',member_payload('http-status',['status'=>'DISABLED','reason'=>'HTTP test']));member_check($status===409,'HTTP stale profile produces conflict');
    [$status,$body]=member_http('PUT','/api/admin/members/member-a/status',member_payload('http-status-current',['status'=>'DISABLED','reason'=>'HTTP test'],2));member_check($status===200&&$body['data']['member']['accountStatus']==='DISABLED'&&!$body['data']['member']['online'],'HTTP disabled target no longer online');
    [$status]=member_http('GET','/api/auth/me',null,'business');member_check($status===401,'HTTP revoked business session is rejected by auth service');
    [$status,$body]=member_http('POST','/api/admin/members/extend-all-expiry',['days'=>1,'requestId'=>'member-http-bulk']);member_check($status===200&&$body['data']['affectedMembers']===3,'HTTP bulk reaches real account state');
    member_check(member_protected($disk->read())===member_protected($httpBefore),'HTTP lifecycle leaves all finance wallets business and queues intact');
}
echo 'PASSED '.$passed.' admin member assertions.'.PHP_EOL;
