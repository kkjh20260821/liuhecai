<?php
require __DIR__.'/bootstrap.php';

$base=$argv[1]??'http://127.0.0.1:8788';
$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!preg_match('/^verification-finance-[A-Za-z0-9_-]+\.json$/D',basename($statePath))||realpath(dirname($statePath))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Use a localhost server and isolated backend/runtime/verification-finance-*.json state');
$store=new app\support\JsonStore($statePath);$marker='grant_test_'.bin2hex(random_bytes(6));$passed=0;$jars=[];
function verify_grant(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label."\n";$passed++;}
function grant_jar(): string {global $jars;return $jars[]=tempnam(sys_get_temp_dir(),'dfh-grant-');}
function grant_api(string $method,string $path,?array $data=null,?string $jar=null): array {
    global $base;$ch=curl_init($base.$path);$options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json']];
    if($jar){$options[CURLOPT_COOKIEJAR]=$jar;$options[CURLOPT_COOKIEFILE]=$jar;}if($data!==null)$options[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch,$options);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
}
function grant_payload(array $scopes=['MEMBERS'],int $start=-60,int $end=3600): array {return ['scopes'=>$scopes,'startsAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+$start),'expiresAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+$end)];}
$store->update(function(array $state)use($marker){$s=app\support\JsonStore::upgrade(app\support\JsonStore::seed());$template=$s['members'][0];$s['members']=[];for($i=0;$i<23;$i++)$s['members'][]=array_merge($template,['id'=>$marker.'_'.$i,'displayName'=>'测试会员 '.$i,'login'=>'member'.$i.'@example.test','balance'=>'0.00','parentName'=>'测试上级','createdAt'=>'2026-11-24 08:00:00']);return $s;});
$admin=grant_jar();$guest=grant_jar();$guest2=grant_jar();$scheduledGuest=grant_jar();$otherAdmin=grant_jar();
try {
    [$status]=grant_api('GET','/api/admin/accounting-access');verify_grant($status===401,'anonymous grant summary denied');
    [$status]=grant_api('POST','/api/admin/accounting-access',grant_payload());verify_grant($status===401,'anonymous grant creation denied');
    [$status]=grant_api('POST','/api/admin/auth/login',['username'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','password'=>getenv('DEMO_ADMIN_PASSWORD')?:'ChangeAdmin_12345'],$admin);verify_grant($status===200,'source-compatible admin username login');
    [$status,$body]=grant_api('GET','/api/admin/finance-members',null,$admin);verify_grant($status===200&&$body['data']['total']===23&&str_starts_with($body['data']['items'][0]['id'],$marker),'HTTP server matches clean isolated state');
    [$status,$body]=grant_api('GET','/api/admin/accounting-access',null,$admin);verify_grant($status===200&&$body['data']['outgoing']===[]&&$body['data']['incoming']===[],'fresh grant summary');
    foreach([[],['UNKNOWN'],['MEMBERS','MEMBERS'],['MEMBERS',[]],'MEMBERS'] as $bad){[$status]=grant_api('POST','/api/admin/accounting-access',array_merge(grant_payload(),['scopes'=>$bad]),$admin);verify_grant($status===422,'invalid scopes '.json_encode($bad));}
    foreach([['startsAt'=>'2026-02-30T00:00:00Z'],['startsAt'=>'2026-01-01'],['expiresAt'=>'2020-01-01T00:00:00Z'],['startsAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+7200)],['expiresAt'=>[]]] as $bad){[$status]=grant_api('POST','/api/admin/accounting-access',array_merge(grant_payload(),$bad),$admin);verify_grant($status===422,'invalid grant date rejected');}
    verify_grant(count($store->read()['accountingGrants'])===0,'validation failure creates no grant');
    [$status,$body]=grant_api('POST','/api/admin/accounting-access',grant_payload(),$admin);verify_grant($status===201&&count($body['data']['summary']['outgoing'])===1,'create members-only grant');
    $code=$body['data']['accessCode'];$id=$body['data']['grant']['id'];$row=$body['data']['grant'];
    verify_grant((bool)preg_match('/^[A-Z2-7]{4}(?:-[A-Z2-7]{4}){3}$/D',$code)&&$row['scopes']===['MEMBERS']&&$row['active'],'grant code fits source input and scopes');
    $s=$store->read();verify_grant(($s['accountingGrants'][$id]['codeHash']??'')===hash('sha256',$code)&&!str_contains(json_encode($s),$code),'code hash persists without plaintext code');
    [$status,$body]=grant_api('GET','/api/admin/accounting-access',null,$admin);verify_grant(!str_contains(json_encode($body),$code)&&!str_contains(json_encode($body),'codeHash'),'summary never returns code or hash');
    [$status,$body]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>strtolower($code)],$guest);verify_grant($status===200&&$body['data']['grantId']===$id&&$body['data']['scopes']===['MEMBERS'],'code login binds to exact grant');
    $s=$store->read();verify_grant(!array_filter(array_keys($s['accountingSessions']),fn($key)=>!str_starts_with($key,'sha256:')),'guest token stored only as hash');
    [$status,$body]=grant_api('GET','/api/accounting-access/public/members',null,$guest);verify_grant($status===200&&$body['data']['total']===23,'authorized members readable');
    foreach(['dashboard','payments'] as $endpoint){[$status]=grant_api('GET','/api/accounting-access/public/'.$endpoint,null,$guest);verify_grant($status===403,'ungranted '.$endpoint.' denied');}
    foreach(['GET','POST','DELETE'] as $method){[$status]=grant_api($method,'/api/admin/accounting-access'.($method==='DELETE'?'/'.$id:''),$method==='POST'?grant_payload():null,$guest);verify_grant($status===401,'guest cannot '.$method.' grants');}
    [$status]=grant_api('POST','/api/admin/members/'.$marker.'_0/wallet/recharge',['amount'=>'1.00'],$guest);verify_grant($status===401,'scoped visitor cannot mutate wallet');
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>$code],$guest2);verify_grant($status===200,'same grant has second independent guest session');
    $store->update(function($s)use($id){$s['accountingGrants'][$id]['scopes']=['PAYMENTS'];return $s;});
    [$status]=grant_api('GET','/api/accounting-access/public/members',null,$guest);verify_grant($status===403,'grant scope reduction applies to existing session');
    [$status]=grant_api('GET','/api/accounting-access/public/payments',null,$guest);verify_grant($status===403,'existing session cannot acquire newly added scope');
    $store->update(function($s)use($id){$s['accountingGrants'][$id]['scopes']=['MEMBERS'];return $s;});
    [$status,$body]=grant_api('POST','/api/admin/accounting-access',grant_payload(['OVERVIEW'],600,1200),$admin);$scheduled=$body['data'];verify_grant($status===201&&$scheduled['grant']['status']==='SCHEDULED','future grant status');
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>$scheduled['accessCode']],$scheduledGuest);verify_grant($status===403,'not-yet-active code rejected');
    $store->update(function($s)use($scheduled){$s['accountingGrants'][$scheduled['grant']['id']]['startsAt']=time()-1;return $s;});
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>$scheduled['accessCode']],$scheduledGuest);verify_grant($status===200,'code accepted after start boundary');
    $store->update(function($s)use($scheduled){$s['accountingGrants'][$scheduled['grant']['id']]['expiresAt']=time();return $s;});
    [$status]=grant_api('GET','/api/accounting-access/public/session',null,$scheduledGuest);verify_grant($status===401,'grant expiry invalidates existing session');
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>$scheduled['accessCode']],$scheduledGuest);verify_grant($status===403,'expired code cannot start new session');
    [$status,$body]=grant_api('GET','/api/admin/accounting-access',null,$admin);$expired=array_values(array_filter($body['data']['outgoing'],fn($g)=>$g['id']===$scheduled['grant']['id']));verify_grant($expired[0]['status']==='EXPIRED','expired status in owner summary');
    $store->update(function($s)use($id){$foreign=$s['accountingGrants'][$id];$foreign['id']='foreign';$foreign['ownerUsername']='another@example.test';$foreign['codeHash']=hash('sha256','UNUSED');$s['accountingGrants']['foreign']=$foreign;return $s;});
    [$status,$body]=grant_api('GET','/api/admin/accounting-access',null,$admin);verify_grant(!in_array('foreign',array_column($body['data']['outgoing'],'id'),true),'other owner grant hidden');
    [$status]=grant_api('DELETE','/api/admin/accounting-access/foreign',null,$admin);verify_grant($status===404&&$store->read()['accountingGrants']['foreign']['revokedAt']===null,'other owner grant cannot be revoked');
    [$status,$body]=grant_api('DELETE','/api/admin/accounting-access/'.$id,null,$admin);$revoked=array_values(array_filter($body['data']['outgoing'],fn($g)=>$g['id']===$id));verify_grant($status===200&&$revoked[0]['status']==='REVOKED','revoke changes authoritative grant state');
    verify_grant(!array_filter($store->read()['accountingSessions'],fn($s)=>($s['grantId']??null)===$id),'revocation removes all sessions for the grant');
    foreach([$guest,$guest2] as $jar){[$status]=grant_api('GET','/api/accounting-access/public/members',null,$jar);verify_grant($status===401,'revoked visitor immediately denied');}
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>$code],$guest);verify_grant($status===403,'revoked code cannot re-login');
    $auditCount=count($store->read()['adminAudit']);[$status]=grant_api('DELETE','/api/admin/accounting-access/'.$id,null,$admin);verify_grant($status===200&&count($store->read()['adminAudit'])===$auditCount,'repeat revoke idempotent without duplicate audit');
    [$status]=grant_api('DELETE','/api/admin/accounting-access/missing',null,$admin);verify_grant($status===404,'missing grant returns not found');
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>getenv('ACCOUNTING_DEMO_CODE')?:'LOCAL-LEDGER-DEMO'],$guest);verify_grant($status===200,'explicit demo code remains independent');
    [$status]=grant_api('GET','/api/accounting-access/public/payments',null,$guest);verify_grant($status===200,'demo code uses its configured scopes');
    grant_api('POST','/api/accounting-access/public/logout',[],$guest);[$status]=grant_api('GET','/api/accounting-access/public/session',null,$guest);verify_grant($status===401,'hashed guest session logout');
    $store->update(function($s){$s['accountingAttempts']=[];return $s;});
    for($i=0;$i<6;$i++){[$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>'INVALID-TEST-CODE'],$guest);verify_grant($status===403,'invalid-code failure counted');}
    [$status,$body]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>'INVALID-TEST-CODE'],$guest);verify_grant($status===429&&$body['code']==='ACCOUNTING_RATE_LIMITED','code attempts are rate limited');
    $store->update(function($s){foreach($s['accountingAttempts'] as &$a)$a['resetAt']=time()-1;unset($a);return $s;});
    [$status]=grant_api('POST','/api/accounting-access/public/login',['accessCode'=>getenv('ACCOUNTING_DEMO_CODE')?:'LOCAL-LEDGER-DEMO'],$guest);verify_grant($status===200,'expired rate window permits valid login');
    $s=$store->read();verify_grant($s['members'][0]['balance']==='0.00'&&count($s['payments'])===0,'grant operations never change wallet or payments');
    $store->update(function($s){unset($s['accountingGrants']['foreign']);return $s;});
    echo "PASSED $passed assertions. No access codes written to this log.\n";
} finally {foreach($jars as $jar)if(is_file($jar))unlink($jar);}
