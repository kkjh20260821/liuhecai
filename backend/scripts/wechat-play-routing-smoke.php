<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountStore,JsonStore,OrderLedger,OrderReviewService,PlayConfig,QuickParseException,QuickTaskService,WechatInboxService};
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-wechat-plays-'.bin2hex(random_bytes(6)).'.json';
$owner='demo-account';$root=new JsonStore($path);$account=new AccountStore($root,$owner);
$inbox=new WechatInboxService($account,$owner);$worker=new QuickTaskService($account);
$checks=0;
function checkPlay(bool $ok,string $name): void {
    global $checks;
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    echo 'PASS '.$name.PHP_EOL; $checks++;
}
function rejectPlay(callable $fn,string $code): void {
    try { $fn(); } catch(QuickParseException $e){checkPlay($e->errorCode===$code,$code.' / '.$e->getMessage());return;}
    throw new RuntimeException('Expected '.$code);
}
$root->update(function($s){
    $market=&$s['issueCatalog']['markets']['MACAU'];
    foreach($market['items'] as &$issue)if($issue['issueNumber']===$market['current']){
        $issue['openAt']=date(DATE_ATOM,time()-600);$issue['drawAt']=date(DATE_ATOM,time()+600);
    }
    return $s;
});
// Distinct custom prices prove the selected salesperson's settings are used, not the seed values.
$prices=['TE_MA'=>41,'PING_MA'=>6,'PING_TE_WEI'=>2.25,'SAN_ZHONG_SAN'=>501,'BU_ZHONG_4'=>1.75,'XIAO_LIAN_2'=>4.25,'WEI_LIAN_2'=>3.25];
$account->update(function($s)use($prices){
    $config=PlayConfig::defaults();
    foreach($config as &$c)if(isset($prices[$c['playCode']]))$c['odds']=$prices[$c['playCode']]+($c['variantCode']==='B'?0.5:0);
    $s['salespersons'][]=['id'=>'wx-plays','name'=>'玩法核对群','status'=>'ACTIVE','playConfigs'=>$config];return $s;
});
$room=['group_name'=>'玩法核对群','group_id'=>'plays@chatroom'];
$find=fn($response)=>array_values(array_filter($response['items'],fn($g)=>$g['salespersonId']==='wx-plays'))[0];
$watch=$find($inbox->discover(['wx_account'=>'w','rooms'=>[$room],'startedAt'=>time()-60],'sqlite'));
$change=function($patch)use(&$watch,$find,$inbox){
    $watch=$find($inbox->saveGroup(array_intersect_key($watch,array_flip(['wx_account','salespersonId','group_id','generation']))+$patch));
};
$send=function($text)use(&$watch,$inbox,$room){
    static $id=100;
    return $inbox->ingest($room+['wx_account'=>'w','sender_id'=>'member','msg_id'=>(string)++$id,'msg_type'=>1,'content'=>$text,'msg_time'=>time(),'watchGeneration'=>$watch['generation']],'sqlite')['message'];
};
$finish=function($row)use($worker,$inbox,$account,$owner){
    checkPlay($row['status']==='QUEUED','queued: '.($row['errorMessage']??$row['content']));
    for($i=0;$i<3;$i++)$worker->tick();
    $result=$inbox->detail($row['id']);
    checkPlay($result['status']==='RECORDED','recorded: '.($result['errorMessage']??$row['content']));
    $state=$account->read();return array_map(fn($id)=>OrderLedger::find($state,$owner,$id),$result['orderIds']);
};
rejectPlay(fn()=>$change(['fallbackPlayCode'=>'LIANMA']),'PLAY_INVALID');
$change(['lotteryCode'=>'MACAU','autoSubmit'=>true]);sleep(1);
$bare=$send('16/28各5米');
checkPlay($bare['status']==='PENDING' && $bare['reviewable'] && $bare['errorCode']==='PLAY_REQUIRED' && !$bare['taskId'],'unmarked receipt waits instead of recording TE_MA');
$manual=['lotteryCode'=>'MACAU','fallbackPlayCode'=>'PING_MA'];
$preview=$inbox->preview($bare['id'],$manual);
checkPlay($preview['preview']['selectionPlayCodes']===['PING_MA','PING_MA'] && $preview['preview']['selectionOdds']===[6,6],'manual preview shows per-selection play and odds');
$manual['reviewCheck']=$preview['reviewCheck'];
rejectPlay(fn()=>$inbox->approve($bare['id'],array_replace($manual,['fallbackPlayCode'=>'TE_MA'])),'QUICK_PREVIEW_CHANGED');
$orders=$finish($inbox->approve($bare['id'],$manual));
checkPlay($orders[0]['playCode']==='PING_MA' && array_column($orders[0]['items'],'odds')===[6,6],'manual review saves correct odds');
$trace=(new OrderReviewService($account))->trace($owner,['orderId'=>$orders[0]['id'],'rawText'=>$bare['content']]);
checkPlay(str_starts_with($trace['canonicalCommands'][0],'平码 '),'order review preserves original fallback');
foreach(['连码 01 02 03每组5','澳门 不中 01 02 03 04每组5','生肖连 蛇兔每组5','尾数连 2尾3尾每组5'] as $text){
    $r=$send($text);checkPlay($r['status']==='PENDING' && $r['errorCode']==='PLAY_SUBTYPE_REQUIRED' && !$r['taskId'],'needs subtype: '.$text);
}
$raw='特码 01各10 平码：02各20，平特尾 0尾1尾各5 连码 三中三 01 02 03每组5米 不中 四不中 01 02 03 04每组5米 生肖连 二肖连 蛇兔每组5米 尾数连 二尾连 1尾2尾每组5米';
$orders=$finish($send($raw));
checkPlay(array_column($orders,'playCode')===array_keys($prices),'seven distinct groups in one line');
foreach($orders as $order){
    $code=$order['playCode'];$expected=$code==='PING_TE_WEI'?[2.75,2.25]:[$prices[$code]];
    checkPlay($order['configSnapshot']['playCode']===$code && array_column($order['items'],'odds')===$expected,$code.' custom odds and variant');
}
$old=$send('平码 17各5');$change(['fallbackPlayCode'=>'SAN_ZHONG_ER']);
checkPlay(!$watch['autoSubmit'],'settings change closes auto-submit');$worker->tick();
checkPlay($inbox->detail($old['id'])['status']==='FAILED','stale task prevented');
$change(['autoSubmit'=>true]);sleep(1);
foreach(['连码 01 02 03每组5','01 02 03每组5'] as $raw){
    $orders=$finish($send($raw));
    checkPlay($orders[0]['playCode']==='SAN_ZHONG_ER' && $orders[0]['configSnapshot']['oddsA']===20 && $orders[0]['configSnapshot']['oddsB']===100,'group fallback selects 三中二 and snapshots both odds');
}
$orders=$finish($send('平码 01各10 特码 02各20'));
checkPlay(array_column($orders,'playCode')===['PING_MA','TE_MA'],'explicit switches override group default');
$account->update(function($s){
    foreach($s['salespersons'] as &$p)if($p['id']==='wx-plays')foreach($p['playConfigs'] as &$c){
        if($c['playCode']==='PING_MA')$c['allowed']=false;
        if($c['playCode']==='PING_TE_WEI' && $c['variantCode']==='B')$c['odds']=null;
    }
    return $s;
});
checkPlay($send('平码 01各5')['errorCode']==='PLAY_DISABLED','disabled play never falls back to TE_MA');
checkPlay($send('平特尾 0尾各5')['errorCode']==='PLAY_CONFIG_MISSING','missing variant B never borrows A');
echo "PASSED $checks WeChat play routing assertions.\n";
