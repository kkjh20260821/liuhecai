<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountStore,AccountDirectory,JsonStore,OrderLedger,PlayConfig,QuickTaskService,WechatAutoSubmitWorker,WechatInboxBodyStore,WechatInboxService};
putenv('DB_DRIVER=json');putenv('WECHAT_ASYNC_AUTO_SUBMIT_ENABLED=true');
$suffix=bin2hex(random_bytes(6));$path=dirname(__DIR__).'/runtime/verification-wechat-async-'.$suffix.'.json';putenv('DFH_STATE_PATH='.$path);
$root=new JsonStore($path);$owner=AccountDirectory::primary($root->read())['id'];$account=new AccountStore($root,$owner);$inbox=new WechatInboxService($account,$owner);$checks=0;
function async_check(bool $ok,string $name):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$name);$checks++;echo 'PASS '.$name.PHP_EOL;}
try{
    $root->update(static function(array $s):array{$market=&$s['issueCatalog']['markets']['MACAU'];foreach($market['items'] as &$issue)if($issue['issueNumber']===$market['current']){$issue['openAt']=date(DATE_ATOM,time()-600);$issue['drawAt']=date(DATE_ATOM,time()+600);}unset($issue);return $s;});
    $account->update(static function(array $s)use($suffix):array{$cfg=PlayConfig::defaults();$s['salespersons'][]=['id'=>'async-'.$suffix,'name'=>'异步核对群','status'=>'ACTIVE','playConfigs'=>$cfg];return $s;});
    $room=['group_name'=>'异步核对群','group_id'=>'async-'.$suffix.'@chatroom'];
    $discovered=$inbox->discover(['wx_account'=>'wx-async','rooms'=>[$room],'startedAt'=>time()-60],'sqlite');$watch=array_values(array_filter($discovered['items'],fn($g)=>$g['salespersonId']==='async-'.$suffix))[0]??null;
    if(!$watch)throw new RuntimeException('Group discovery failed');
    $saved=$inbox->saveGroup(['wx_account'=>'wx-async','salespersonId'=>'async-'.$suffix,'group_id'=>$watch['group_id'],'generation'=>$watch['generation'],'lotteryCode'=>'MACAU','fallbackPlayCode'=>'TE_MA','autoSubmit'=>true]);
    $watch=array_values(array_filter($saved['items'],fn($g)=>$g['salespersonId']==='async-'.$suffix))[0];
    sleep(1);
    $message=['wx_account'=>'wx-async','group_id'=>$watch['group_id'],'group_name'=>$watch['group_name'],'sender_id'=>'member-1','sender_name'=>'测试发送人','msg_id'=>(string)(1700000000000+hexdec(substr($suffix,0,6))),'msg_type'=>1,'content'=>'特码 01 各0.1','raw_xml'=>'<msg>local-test</msg>','msg_time'=>time(),'watchGeneration'=>$watch['generation']];
    $received=$inbox->ingest($message,'sqlite')['message'];
    async_check($received['status']==='QUEUED'&&$received['taskId']===null,'HTTP-style receipt returns before parser task is created');
    $stored=$root->read()['wechatInbox'][$received['id']];
    async_check(!array_key_exists('content',$stored)&&!array_key_exists('raw_xml',$stored),'main JSON contains receipt metadata but no message body or XML');
    async_check(WechatInboxBodyStore::content($owner,$stored)=== $message['content']&&WechatInboxBodyStore::rawXml($owner,$stored)===$message['raw_xml'],'SQLite durable body stores exact text and raw XML');
    $duplicate=$inbox->ingest($message,'sqlite');async_check($duplicate['duplicate']&&$duplicate['message']['content']===$message['content'],'duplicate delivery reuses original body and receipt');
    $auto=new WechatAutoSubmitWorker($root);$auto->tick();$queued=$inbox->detail($received['id']);
    async_check($queued['status']==='QUEUED'&&is_string($queued['taskId'])&&empty($queued['automaticQueued']),'independent consumer creates one validated quick task');
    $quick=new QuickTaskService($account);for($i=0;$i<4;$i++)$quick->tick();$done=$inbox->detail($received['id']);
    async_check($done['status']==='RECORDED'&&count($done['orderIds'])===1,'queued automatic message creates exactly one order');
    async_check(count($root->read()['orders'])===1,'business JSON retains the order and no duplicate');
    $auto->tick();$quick->tick();async_check(count($root->read()['orders'])===1,'worker retries are idempotent');
    $next=$message;$next['msg_id']=(string)((int)$message['msg_id']+10000);
    $beforeRecall=$inbox->ingest($next,'sqlite')['message'];
    $withdraw=$message;$withdraw['msg_id']=(string)((int)$next['msg_id']+1);$withdraw['msg_type']=10000;$withdraw['content']='撤回';$withdraw['recallTarget']=$next['msg_id'];
    $revoked=$inbox->ingest($withdraw,'sqlite')['message'];$auto->tick();$quick->tick();
    async_check($revoked['status']==='RECALLED'&&$inbox->detail($beforeRecall['id'])['status']==='RECALLED'&&count($root->read()['orders'])===1,'recall before task creation prevents order recording');
    $legacyId=hash('sha256','legacy-'.$suffix);$legacyDigest=hash('sha256','legacy-body');
    $root->update(static function(array $state)use($legacyId,$legacyDigest):array{$state['wechatInbox'][$legacyId]=['id'=>$legacyId,'payloadDigest'=>$legacyDigest,'content'=>'legacy-body'];return $state;});
    (new app\support\JsonRetentionService($root))->tick();$legacy=$root->read()['wechatInbox'][$legacyId];
    async_check(!array_key_exists('content',$legacy)&&WechatInboxBodyStore::content($owner,$legacy,WechatInboxBodyStore::pathFor($root))==='legacy-body','background retention migrates legacy message bodies');
    echo "PASSED $checks async WeChat assertions.\n";
}finally{
    WechatInboxBodyStore::closeAll();
    foreach([$path,$path.'.wechat-inbox.sqlite',$path.'.wechat-inbox.sqlite-shm',$path.'.wechat-inbox.sqlite-wal'] as $file)if(is_file($file))@unlink($file);
}
