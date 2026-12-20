<?php
require __DIR__.'/bootstrap.php';
$base=rtrim($argv[1]??'http://127.0.0.1:8899','/');$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!str_starts_with(basename($statePath),'verification-wechat-http-'))throw new RuntimeException('Require localhost, JSON storage and isolated verification-wechat-http state');
$store=new app\support\JsonStore($statePath);$jar=tempnam(sys_get_temp_dir(),'dfh-wx-http-');$passed=0;
function http_inbox_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function http_inbox(string $method,string $path,?array $data=null,bool $cookie=true):array{global $base,$jar;$ch=curl_init($base.$path);$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json']];if($cookie)$opts[CURLOPT_COOKIEFILE]=$opts[CURLOPT_COOKIEJAR]=$jar;if($data!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);curl_setopt_array($ch,$opts);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];}
try{
    [$status,$gate]=http_inbox('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate']);http_inbox_check($status===200&&($gate['code']??null)==='0','HTTP gate accepted');
    [$status,$login]=http_inbox('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345']);http_inbox_check($status===200,'HTTP login accepted');
    [$status,$binding]=http_inbox('PUT','/api/wechat/bindings',['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','sender_id'=>'wxid_sales','salespersonId'=>'1','enabled'=>true]);http_inbox_check($status===200&&$binding['data']['enabled']===true,'HTTP binding saved');
    $message=['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','group_name'=>'报单群','sender_id'=>'wxid_sales','sender_name'=>'张三','msg_id'=>'7384920192837465123','msg_type'=>1,'content'=>'特码 01 各0.1','msg_time'=>time()];
    [$status,$received]=http_inbox('POST','/api/wechat/ingest',$message);$id=$received['data']['message']['id']??'';http_inbox_check($status===201&&$id!==''&&$received['data']['message']['status']==='PENDING','HTTP 消息入站成功');
    [$status,$duplicate]=http_inbox('POST','/api/wechat/ingest',$message);http_inbox_check($status===200&&$duplicate['data']['duplicate']===true,'HTTP 重复投递幂等');
    [$status,$page]=http_inbox('GET','/api/wechat/inbox');http_inbox_check($status===200&&count($page['data']['items'])===1,'HTTP 收件列表返回记录');
    [$status,$preview]=http_inbox('POST',"/api/wechat/inbox/$id/preview",['lotteryCode'=>'MACAU']);http_inbox_check($status===200&&$preview['data']['preview']['betCount']===1,'HTTP 预览成功');
    [$status,$approved]=http_inbox('POST',"/api/wechat/inbox/$id/approve",['lotteryCode'=>'MACAU','reviewCheck'=>$preview['data']['reviewCheck']]);http_inbox_check($status===202&&$approved['data']['status']==='QUEUED','HTTP 明确审核后进入队列');
    $done=null;for($i=0;$i<20;$i++){usleep(250000);[$status,$detail]=http_inbox('GET',"/api/wechat/inbox/$id");$done=$detail['data']??null;if(($done['status']??null)==='RECORDED')break;}
    http_inbox_check($status===200&&($done['status']??null)==='RECORDED'&&count($done['orderIds'])===1,'HTTP worker 回写订单关联');
    http_inbox_check(count($store->read()['orders'])===1,'HTTP 流程只生成一笔订单');

    // A recall imported by hand (no source signature) waits for an operator,
    // then revokes the order over the same public HTTP surface.
    $recall=['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','group_name'=>'报单群','sender_id'=>'wxid_sales','sender_name'=>'张三',
        'msg_id'=>'7384920192837465124','msg_type'=>10000,'msg_time'=>time(),'content'=>'[撤回] 目标消息 7384920192837465123',
        'recallTarget'=>'7384920192837465123'];
    [$status,$pending]=http_inbox('POST','/api/wechat/ingest',$recall);$recallId=$pending['data']['message']['id']??'';
    http_inbox_check($status===201&&($pending['data']['message']['status']??null)==='PENDING','HTTP 手工撤回事件等待确认');
    [$status,$detail]=http_inbox('GET',"/api/wechat/inbox/$recallId");
    http_inbox_check($status===200&&$detail['data']['msg_type']===10000&&$detail['data']['recallTarget']==='7384920192837465123','HTTP 撤回详情暴露撤回目标');
    [$status,$applied]=http_inbox('POST',"/api/wechat/inbox/$recallId/recall",[]);
    http_inbox_check($status===200&&($applied['data']['status']??null)==='RECALLED'&&count($applied['data']['orderIds']??[])===1,'HTTP 确认撤回撤销原单');
    [$status,$original]=http_inbox('GET',"/api/wechat/inbox/$id");
    http_inbox_check($status===200&&($original['data']['status']??null)==='RECALLED','HTTP 原收件回执标记已撤回');
    [$status,$replayed]=http_inbox('POST',"/api/wechat/inbox/$recallId/recall",[]);
    http_inbox_check($status===200&&($replayed['data']['status']??null)==='RECALLED','HTTP 重复确认撤回幂等');
    $stored=$store->read();
    http_inbox_check(count($stored['orders'])===1&&($stored['orders'][0]['status']??null)==='DELETED'&&($stored['orders'][0]['deletedReason']??null)==='RECALLED','HTTP 撤回将订单标记为 RECALLED 删除');
    echo "PASSED $passed WeChat inbox HTTP assertions. Isolated state: ".basename($statePath)."\n";
}finally{if(is_file($jar))unlink($jar);}
