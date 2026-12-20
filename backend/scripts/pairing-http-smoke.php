<?php
require __DIR__.'/bootstrap.php';
$base=$argv[1]??'http://127.0.0.1:8789';$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!str_starts_with(basename($statePath),'verification-pairing-'))throw new RuntimeException('Require localhost, DB_DRIVER=json and an isolated verification-pairing-* state file');
$store=new app\support\JsonStore($statePath);$jar=tempnam(sys_get_temp_dir(),'dfh-pair-');$passed=0;
function pairing_http_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function pairing_http(string $method,string $path,?array $data=null,bool $cookie=true):array{global $base,$jar;$headers=[];$ch=curl_init($base.$path);$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json']];if($cookie)$opts[CURLOPT_COOKIEFILE]=$opts[CURLOPT_COOKIEJAR]=$jar;if($data!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);curl_setopt_array($ch,$opts);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];}
function pairing_sign_in():void{global $base;$jarPath=null;[$gate]=pairing_http('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate']);if($gate!==200)throw new RuntimeException('gate failed');[$status]=pairing_http('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345']);if($status!==200)throw new RuntimeException('login failed');}
try{
    [$status]=pairing_http('POST','/api/wechat-pairing/sessions',['label'=>'匿名创建拒绝','platform'=>'WINDOWS'],false);pairing_http_check($status===401,'anonymous creation rejected');
    pairing_sign_in();
    [$status,$body]=pairing_http('POST','/api/wechat-pairing/sessions',['label'=>'HTTP验证设备','platform'=>'WINDOWS']);$created=$body['data']??[];$id=$created['pairingId']??'';$token=$created['token']??'';
    pairing_http_check($status===201&&$id!==''&&strlen($token)===64,'authenticated create returns one-time token');
    $saved=$store->read()['pairingSessions'][$id]??[];pairing_http_check(($saved['tokenHash']??'')===hash('sha256',$token)&&!isset($saved['token']),'only token hash is persisted');
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/details",['token'=>$token],false);pairing_http_check($status===200&&$body['data']['state']==='PENDING'&&$body['data']['device']['label']==='HTTP验证设备','anonymous token reads pending device details');
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/details",['token'=>'bad'],false);pairing_http_check($status===401&&$body['code']==='PAIRING_INVALID','wrong token is rejected');
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/approve",['token'=>$token],false);pairing_http_check($status===200&&$body['data']['state']==='APPROVED','public approval consumes valid capability');
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/approve",['token'=>$token],false);pairing_http_check($status===200&&$body['data']['state']==='APPROVED','approval retry is idempotent');
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/consume",['token'=>$token],false);pairing_http_check($status===200&&$body['data']['state']==='CONSUMED','one-time consume completes device pairing');
    [$status]=pairing_http('POST',"/api/wechat-pairing/sessions/$id/details",['token'=>$token],false);pairing_http_check($status===409,'consumed details denied');
    [$status,$body]=pairing_http('POST','/api/wechat-pairing/sessions',['label'=>'过期设备','platform'=>'ANDROID']);$expired=$body['data'];
    $store->update(function(array $s)use($expired){$s['pairingSessions'][$expired['pairingId']]['expiresAt']=time()-1;return $s;});
    [$status,$body]=pairing_http('POST',"/api/wechat-pairing/sessions/{$expired['pairingId']}/approve",['token'=>$expired['token']],false);pairing_http_check($status===410&&$body['code']==='PAIRING_EXPIRED','expired approval denied');
    pairing_http_check(($store->read()['pairingSessions'][$expired['pairingId']]['state']??'')==='EXPIRED','expired state persists after approval attempt');
    echo "PASSED $passed pairing HTTP assertions. Isolated state: ".basename($statePath)."\n";
}finally{if(is_file($jar))unlink($jar);}
