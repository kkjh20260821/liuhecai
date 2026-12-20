<?php
require __DIR__.'/bootstrap.php';
$base=rtrim($argv[1]??'http://127.0.0.1:8897','/');$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!str_contains(basename($statePath),'verification-client-diag-'))throw new RuntimeException('Require localhost, DB_DRIVER=json and an isolated verification-client-diag-* state file');
$store=new app\support\JsonStore($statePath);$jar=tempnam(sys_get_temp_dir(),'dfh-diag-');$passed=0;
function diag_http_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function diag_http(string $method,string $path,?array $body=null,bool $cookie=true):array{global $base,$jar;$ch=curl_init($base.$path);$options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json']];if($cookie)$options[CURLOPT_COOKIEFILE]=$options[CURLOPT_COOKIEJAR]=$jar;if($body!==null)$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);curl_setopt_array($ch,$options);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);return[$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];}
try{
    [$status]=diag_http('POST','/api/diagnostics/client',['events'=>[]],false);diag_http_check($status===401,'anonymous telemetry rejected');
    [$status]=diag_http('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate']);if($status!==200)throw new RuntimeException('gate failed');
    [$status]=diag_http('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345']);if($status!==200)throw new RuntimeException('login failed');
    $event=['traceId'=>'trace-0123456789ab','route'=>'/bet-details','page'=>'/bet-details','method'=>'GET','status'=>0,'durationMs'=>12,'outcome'=>'REQUEST_NETWORK_ERROR','at'=>gmdate('Y-m-d\TH:i:s.000\Z'),'timings'=>['ttfbMs'=>3]];
    [$status,$body]=diag_http('POST','/api/diagnostics/client',['events'=>[$event]]);$id=$body['data']['acceptedEventIds'][0]??'';
    diag_http_check($status===200&&$body['data']['accepted']===1&&$body['data']['durableTraceIds']===[$event['traceId']],'client event returns source-compatible durable receipt');
    [$again,$retry]=diag_http('POST','/api/diagnostics/client',['events'=>[$event]]);
    $state=$store->read();$accountKey=array_key_first($state['clientDiagnostics']??[]);$saved=$accountKey?$state['clientDiagnostics'][$accountKey]:[];
    diag_http_check($again===200&&($retry['data']['acceptedEventIds'][0]??null)===$id&&count($saved)===1,'replay returns receipt without adding a stored row');
    [$status,$bad]=diag_http('POST','/api/diagnostics/client',['events'=>[['traceId'=>'bad']]]);diag_http_check($status===422&&$bad['code']==='VALIDATION','malformed event is rejected');
    $image=['eventId'=>'event-0123456789ab','operationId'=>'operation-0123456789','instanceId'=>'instance-0123456789','stage'=>'frame','outcome'=>'SUCCESS','at'=>gmdate('Y-m-d\TH:i:s.000\Z'),'elapsedMs'=>12,'durationMs'=>4,'metrics'=>['frames'=>1]];
    [$status,$imageBody]=diag_http('POST','/api/diagnostics/image-export',['events'=>[$image]]);
    diag_http_check($status===200&&($imageBody['data']['acceptedIds'][0]??null)===$image['eventId'],'image export event returns accepted event id');
    echo "PASSED $passed client diagnostics HTTP assertions. Isolated state: ".basename($statePath)."\n";
}finally{if(is_file($jar))unlink($jar);if(str_starts_with(basename($statePath),'verification-client-diag-')&&is_file($statePath))unlink($statePath);}
