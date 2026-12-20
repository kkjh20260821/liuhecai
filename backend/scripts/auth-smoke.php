<?php
require __DIR__.'/bootstrap.php';

$base=$argv[1]??'http://127.0.0.1:8788';
$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!str_starts_with(basename($statePath),'verification-auth-')){
    throw new RuntimeException('Auth tests require localhost and an isolated verification-auth-* JSON state');
}
$store=new app\support\JsonStore($statePath);
$passed=0;$clients=[];$originalPassword=getenv('DEMO_PASSWORD')?:'ChangeMe_12345';
$login=getenv('DEMO_LOGIN')?:'demo@example.test';$gate=getenv('DEMO_ACCESS_CODE')?:'local-demo-gate';
$newPassword='AuthTest_'.bin2hex(random_bytes(12));
function verify(bool $condition,string $label): void {global $passed;if(!$condition)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function client(string $name): string {global $clients;$jar=tempnam(sys_get_temp_dir(),'dfh-auth-');$clients[$name]=$jar;return $name;}
function http(string $client,string $method,string $path,?array $data=null,?string $bearer=null): array {
    global $base,$clients;$headers=[];$ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_COOKIEFILE=>$clients[$client],CURLOPT_COOKIEJAR=>$clients[$client],
        CURLOPT_TIMEOUT=>15,CURLOPT_USERAGENT=>'AuthRegression/'.$client,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json','Accept: application/json'],$bearer!==null?['Authorization: Bearer '.$bearer]:[]),
        CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$headers){$headers[]=trim($line);return strlen($line);}]);
    if($data!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);
    return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR),$headers];
}
function signIn(string $client,bool $remember=false,?string $password=null): array {
    global $gate,$login,$originalPassword;
    [$status]=http($client,'POST','/api/auth/access',['accessCode'=>$gate]);
    if($status!==200)throw new RuntimeException('Gate unavailable');
    return http($client,'POST','/api/auth/login',['username'=>$login,'password'=>$password??$originalPassword,'remember'=>$remember]);
}
try {
    $a=client('device-a');$b=client('device-b');$c=client('device-c');
    [$status]=http($a,'GET','/api/account/devices');verify($status===401,'anonymous device list denied');
    [$status]=http($a,'PUT','/api/auth/password',['currentPassword'=>'','newPassword'=>'']);verify($status===401,'anonymous password change denied before validation');
    [$status,$body]=http($a,'POST','/api/auth/access',['accessCode'=>$gate]);verify($status===200&&$body['data']['username']===$login,'source accessCode contract returns assigned username');
    [$status]=http($a,'POST','/api/auth/access/reset');verify($status===200,'gate reset acknowledged');
    [$status,$body]=http($a,'POST','/api/auth/login',['username'=>$login,'password'=>$originalPassword]);verify($status===403&&$body['code']==='GATE_REQUIRED','reset gate cannot log in');
    [$status,$body,$headers]=signIn($a);verify($status===200,'password login with source username field');$aToken=$body['data']['token'];
    verify(count(array_filter($headers,fn($h)=>str_starts_with(strtolower($h),'set-cookie:')))===3,'multiple authentication cookies emitted separately');
    verify(str_contains(implode("\n",$headers),'HttpOnly; SameSite=Lax'),'authentication cookies restrict script access');
    verify(isset($store->read()['sessions']['sha256:'.hash('sha256',$aToken)]),'HTTP server uses isolated verification state and hashes session token');
    [$status,$me]=http($a,'GET','/api/auth/me');verify($status===200&&isset($me['data']['id'],$me['data']['username'])&&!isset($me['data']['account']),'auth/me returns the source-shaped account DTO directly');
    [$status,$body]=http($a,'GET','/api/account/devices');$aId=$body['data'][0]['sessionId'];
    verify($status===200&&is_array($body['data'])&&count($body['data'])===1&&$body['data'][0]['current'],'source-shaped array shows the first session as current');
    verify(!str_contains(json_encode($body),$aToken),'device DTO never exposes bearer token');
    verify($body['data'][0]['userAgent']==='AuthRegression/device-a'&&$body['data'][0]['ipAddress']==='127.0.0.1'&&!empty($body['data'][0]['expiresAt']),'real device metadata recorded');
    [$status]=http($a,'GET','/api/auth/me',null,$aId);verify($status===401,'public device ID cannot authenticate as a token');
    [$status]=signIn($b,true);verify($status===200,'second device login');
    [$status,$body]=http($a,'GET','/api/account/devices');$others=array_values(array_filter($body['data'],fn($row)=>!$row['current']));$bId=$others[0]['sessionId'];
    verify(count($body['data'])===2&&count($others)===1,'two sessions have caller-relative current marker');
    [$status,$body]=http($a,'DELETE','/api/account/devices/'.$aId);verify($status===422&&$body['code']==='CURRENT_DEVICE','current session cannot remove itself');
    [$status]=http($a,'DELETE','/api/account/devices/'.$bId);verify($status===200,'other device revoked');
    [$status]=http($b,'GET','/api/auth/me');verify($status===401,'revoked browser immediately loses API access');
    http($b,'POST','/api/auth/access',['accessCode'=>$gate]);
    [$status,$body]=http($b,'POST','/api/auth/remembered/login',['username'=>$login]);verify($status===401&&$body['code']==='AUTH_REMEMBERED_EXPIRED','device removal also revokes its persistent login grant');
    [$status]=http($a,'DELETE','/api/account/devices/'.$bId);verify($status===404,'missing session removal is explicit');
    $store->update(function(array $s)use($login){
        $s['sessions']['sha256:'.hash('sha256','expired-test')]=['sessionId'=>'expired-test','login'=>$login,'expiresAt'=>time()-1];
        $s['sessions']['sha256:'.hash('sha256','foreign-test')]=['sessionId'=>'foreign-test','login'=>'different@example.test','expiresAt'=>time()+600];return $s;
    });
    [$status,$body]=http($a,'GET','/api/account/devices');verify($status===200&&count($body['data'])===1,'expired and other-account sessions omitted');
    [$status]=http($a,'DELETE','/api/account/devices/foreign-test');verify($status===404,'other-account device cannot be revoked');
    [$status]=http($a,'GET','/api/auth/me',null,'expired-test');verify($status===401,'expired token cannot access API');
    $legacyToken=bin2hex(random_bytes(24));
    $store->update(function(array $s)use($login,$legacyToken){$s['sessions'][$legacyToken]=['login'=>$login,'createdAt'=>date(DATE_ATOM),'expiresAt'=>time()+600];return $s;});
    [$status]=http($a,'GET','/api/auth/me',null,$legacyToken);verify($status===200,'existing browser session survives storage migration');
    $migrated=$store->read();verify(!isset($migrated['sessions'][$legacyToken])&&isset($migrated['sessions']['sha256:'.hash('sha256',$legacyToken)]['sessionId']),'legacy bearer key replaced by hash and public ID');
    [$status]=signIn($c,true);verify($status===200,'explicit remembered login grant issued');
    http($c,'POST','/api/auth/logout');
    [$status]=http($c,'GET','/api/auth/me');verify($status===401,'normal logout invalidates current session');
    http($c,'POST','/api/auth/access',['accessCode'=>$gate]);
    [$status]=http($c,'POST','/api/auth/remembered/login',['username'=>$login]);verify($status===200,'remembered login requires server-side grant');
    http($c,'POST','/api/auth/logout?forget=true');http($c,'POST','/api/auth/access',['accessCode'=>$gate]);
    [$status,$body]=http($c,'POST','/api/auth/remembered/login',['username'=>$login]);verify($status===401&&$body['code']==='AUTH_REMEMBERED_EXPIRED','forget logout invalidates persistent grant');
    [$status]=signIn($b,true);verify($status===200,'second device restored before password test');
    [$status,$body]=http($a,'PUT','/api/auth/password',['currentPassword'=>'incorrect','newPassword'=>$newPassword]);verify($status===422&&$body['code']==='CURRENT_PASSWORD_INVALID','wrong current password rejected');
    [$status]=http($a,'PUT','/api/auth/password',['currentPassword'=>$originalPassword,'newPassword'=>'short']);verify($status===422,'short new password rejected');
    [$status]=http($a,'PUT','/api/auth/password',['currentPassword'=>$originalPassword,'newPassword'=>str_repeat('密',25)]);verify($status===422,'bcrypt byte limit prevents silent password truncation');
    [$status]=http($a,'PUT','/api/auth/password',['currentPassword'=>$originalPassword,'newPassword'=>$originalPassword]);verify($status===422,'unchanged password rejected');
    [$status,$body]=http($a,'PUT','/api/auth/password',['currentPassword'=>$originalPassword,'newPassword'=>$newPassword]);verify($status===200&&$body['data']['reauthenticationRequired'],'password changed atomically');
    [$status]=http($a,'GET','/api/auth/me');verify($status===401,'password change revokes current session');
    [$status]=http($b,'GET','/api/auth/me');verify($status===401,'password change revokes other session');
    http($b,'POST','/api/auth/access',['accessCode'=>$gate]);
    [$status]=http($b,'POST','/api/auth/remembered/login',['username'=>$login]);verify($status===401,'password change revokes remembered grants');
    [$status]=signIn($a,false,$originalPassword);verify($status===401,'old password no longer authenticates');
    [$status]=signIn($a,false,$newPassword);verify($status===200,'new password authenticates after reloading state');
    $stored=$store->read();verify(password_verify($newPassword,$stored['identity']['passwordHash'])&&!str_contains(json_encode($stored),$newPassword),'only password hash persisted');
    [$status]=http($a,'PUT','/api/auth/password',['currentPassword'=>$newPassword,'newPassword'=>$originalPassword]);verify($status===200,'isolated account password restored');
    // Rate-limit testing uses an impossible local test identity and does not lock the demo login.
    http($c,'POST','/api/auth/access',['accessCode'=>$gate]);
    $attempts=max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6));
    for($i=0;$i<$attempts;$i++)http($c,'POST','/api/auth/login',['username'=>'missing-regression@example.test','password'=>'incorrect']);
    [$status,$body,$headers]=http($c,'POST','/api/auth/login',['username'=>'missing-regression@example.test','password'=>'incorrect']);
    verify($status===429&&$body['code']==='AUTH_RATE_LIMITED','repeated invalid logins throttled');
    verify((bool)array_filter($headers,fn($h)=>str_starts_with(strtolower($h),'retry-after:')),'throttle includes retry interval');
    echo "PASSED $passed authentication assertions. Isolated test state only.\n";
} finally {
    foreach($clients as $path)if(is_file($path))unlink($path);
}
