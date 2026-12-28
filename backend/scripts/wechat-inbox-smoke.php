<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-wechat-'.bin2hex(random_bytes(6)).'.json';
$root=new app\support\JsonStore($path);$account=new app\support\AccountStore($root,'demo-account');$service=new app\support\WechatInboxService($account,'demo-account');$passed=0;
function inbox_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$root->update(function(array $state):array{
    $state['issueCatalog'] ??= app\support\IssueCatalog::seed();
    foreach(['MACAU','HONGKONG'] as $marketCode) {
        $market = &$state['issueCatalog']['markets'][$marketCode];
        foreach($market['items'] as &$issue) if($issue['issueNumber']===$market['current']) {
            $issue['openAt']=date(DATE_ATOM,time()-3600);
            $issue['drawAt']=date(DATE_ATOM,time()+3600);
        }
        unset($issue,$market);
    }
    return $state;
});
$account->update(function(array $state):array{
    $state['salespersons'][]=['id'=>'wx-group-owner','name'=>'客户群-李','status'=>'ACTIVE'];
    $state['salespersons'][]=['id'=>'ambiguous-a','name'=>'重复群名','status'=>'ACTIVE'];
    $state['salespersons'][]=['id'=>'ambiguous-b','name'=>'重复群名','status'=>'ACTIVE'];
    $state['salespersons'][]=['id'=>'disabled-person','name'=>'已停用','status'=>'DISABLED'];
    $state['salespersons'][]=['id'=>'deleted-person','name'=>'客户群-李','status'=>'DELETED'];
    return $state;
});
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','sender_id'=>'wxid_sales','salespersonId'=>'1','enabled'=>true]);
$message=['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','group_name'=>'报单群','sender_id'=>'wxid_sales','sender_name'=>'张三','msg_id'=>'7384920192837465123','msg_type'=>1,'content'=>'特码 01 各0.1','msg_time'=>time()];
$first=$service->ingest($message);inbox_check(!$first['duplicate']&&$first['message']['status']==='PENDING','消息进入待审核收件箱');
$duplicate=$service->ingest($message);inbox_check($duplicate['duplicate'],'重复消息返回原收件回执');
try{$service->ingest(array_merge($message,['content'=>'特码 02 各0.1']));throw new RuntimeException('accepted altered duplicate');}catch(app\support\QuickParseException $e){inbox_check($e->errorCode==='WECHAT_MESSAGE_CONFLICT','相同消息 ID 的变更内容被拒绝');}
$preview=$service->preview($first['message']['id'],['lotteryCode'=>'MACAU']);inbox_check($preview['preview']['betCount']===1,'审核预览只读解析消息原文');
$approved=$service->approve($first['message']['id'],['lotteryCode'=>'MACAU','reviewCheck'=>$preview['reviewCheck']]);inbox_check($approved['status']==='QUEUED','明确确认后才进入快记队列');
inbox_check(count($root->read()['orders'])===0,'确认入队不会绕过 worker 直接落单');
$worker=new app\support\QuickTaskService($account);$worker->tick();$worker->tick();$worker->tick();$done=$service->detail($first['message']['id']);
inbox_check($done['status']==='RECORDED'&&count($done['orderIds'])===1,'worker 成功后收件回执链接订单');
inbox_check(count($root->read()['orders'])===1,'消息全流程只生成一笔订单');
// Exercise market binding independently so these cases do not alter the older order-count assertions below.
$marketPath=dirname(__DIR__).'/runtime/verification-wechat-market-'.bin2hex(random_bytes(6)).'.json';
$marketRoot=new app\support\JsonStore($marketPath);
$marketAccount=new app\support\AccountStore($marketRoot,'demo-account');
$marketService=new app\support\WechatInboxService($marketAccount,'demo-account');
$marketRoot->update(function(array $state):array{
    foreach(['MACAU','HONGKONG'] as $marketCode) {
        $market = &$state['issueCatalog']['markets'][$marketCode];
        foreach($market['items'] as &$issue) if($issue['issueNumber']===$market['current']) {
            $issue['openAt']=date(DATE_ATOM,time()-3600);
            $issue['drawAt']=date(DATE_ATOM,time()+3600);
        }
        unset($issue,$market);
    }
    return $state;
});
$marketWatch=array_values(array_filter($marketService->discover(['wx_account'=>'market-wx','rooms'=>[['group_id'=>'market@chatroom','group_name'=>'示例业务员一']], 'startedAt'=>time()-10800],'sqlite')['items'],fn($g)=>$g['salespersonId']==='1'))[0];
inbox_check($marketService->bindings()['wechatAccounts']===['market-wx'],'网页版可选择当前业务账号已发现群的微信账号');
$marketSettings=fn($watch,$patch)=>array_values(array_filter($marketService->saveGroup(array_replace(array_intersect_key($watch,array_flip(['wx_account','salespersonId','group_id','generation'])),$patch))['items'],fn($g)=>$g['salespersonId']==='1'))[0];
try { $marketSettings($marketWatch,['autoSubmit'=>true]); throw new RuntimeException('enabled unconfigured market'); }
catch(app\support\QuickParseException $e) { inbox_check($e->errorCode==='WECHAT_LOTTERY_REQUIRED','未配置彩种时拒绝开启整群自动录单'); }
$marketWatch=$marketSettings($marketWatch,['lotteryCode'=>'MACAU']);
$marketWatch=$marketSettings($marketWatch,['autoSubmit'=>true]);
$marketWorker=new app\support\QuickTaskService($marketAccount);
$marketIngest=function($id,$content) use ($marketService,&$marketWatch) { return $marketService->ingest(['wx_account'=>'market-wx','group_id'=>'market@chatroom','group_name'=>'示例业务员一','sender_id'=>'wxid_market','msg_id'=>$id,'msg_type'=>1,'content'=>$content,'msg_time'=>time(),'watchGeneration'=>$marketWatch['generation']],'sqlite')['message']; };
sleep(1);
$macauMessage=$marketIngest('9000000000000000001','特码 01 各0.1');
inbox_check($macauMessage['status']==='QUEUED','明确配置澳门后自动入队');
$marketWorker->tick();$marketWorker->tick();$marketWorker->tick();
$macauDone=$marketService->detail($macauMessage['id']);
inbox_check($macauDone['status']==='RECORDED'&&$marketRoot->read()['orders'][0]['lotteryCode']==='MACAU','澳门群自动单落入澳门彩种');
$mismatch=$marketIngest('9000000000000000002','香港 特码 02 各0.1');
inbox_check($mismatch['status']==='FAILED'&&$mismatch['errorCode']==='WECHAT_LOTTERY_MISMATCH','固定澳门群拒绝香港下注');
$staleMarket=$marketIngest('9000000000000000006','特码 07 各0.1');
inbox_check($staleMarket['status']==='QUEUED','彩种变更前的任务进入队列');
$marketWatch=$marketSettings($marketWatch,['lotteryCode'=>'HONGKONG']);
$marketWorker->tick();
$staleMarketDone=$marketService->detail($staleMarket['id']);
inbox_check($staleMarketDone['status']==='FAILED'&&$staleMarketDone['errorCode']==='WECHAT_BINDING_CHANGED','队列执行前彩种变更使旧任务失效');
$marketWatch=$marketSettings($marketWatch,['autoSubmit'=>true]);
sleep(1);
$hongKongMessage=$marketIngest('9000000000000000003','特码 03 各0.1');
inbox_check($hongKongMessage['status']==='QUEUED','明确配置香港后自动入队');
$marketWorker->tick();$marketWorker->tick();$marketWorker->tick();
$hongKongDone=$marketService->detail($hongKongMessage['id']);
$hongKongOrders=array_values(array_filter($marketRoot->read()['orders'],fn($order)=>$order['quickTaskId']===$hongKongDone['taskId']));
inbox_check($hongKongDone['status']==='RECORDED'&&count($hongKongOrders)===1&&$hongKongOrders[0]['lotteryCode']==='HONGKONG','香港群自动单落入香港彩种');
$marketWatch=$marketSettings($marketWatch,['lotteryCode'=>'MIXED']);
$marketWatch=$marketSettings($marketWatch,['autoSubmit'=>true]);
sleep(1);
$mixedMessage=$marketIngest('9000000000000000004',implode(PHP_EOL,['澳门 特码 04 各0.1','香港 特码 05 各0.1']));
inbox_check($mixedMessage['status']==='QUEUED','港澳混合逐条标注后自动入队');
$marketWorker->tick();$marketWorker->tick();$marketWorker->tick();
$mixedDone=$marketService->detail($mixedMessage['id']);
$mixedOrders=array_values(array_filter($marketRoot->read()['orders'],fn($order)=>$order['quickTaskId']===$mixedDone['taskId']));
$mixedMarkets=array_column($mixedOrders,'lotteryCode');sort($mixedMarkets);
inbox_check($mixedDone['status']==='RECORDED'&&$mixedMarkets===['HONGKONG','MACAU'],'混合群按每条显式地区分别落单');
$missingRegion=$marketIngest('9000000000000000005','特码 06 各0.1');
inbox_check($missingRegion['status']==='FAILED'&&$missingRegion['errorCode']==='WECHAT_REGION_REQUIRED','港澳混合缺少地区标注时拒绝自动录单');
$marketWatch=$marketSettings($marketWatch,['lotteryCode'=>null]);
inbox_check(!$marketWatch['autoSubmit']&&$marketWatch['lotteryCode']===null,'清除群彩种时同步关闭自动录单');
try { $marketSettings($marketWatch,['autoSubmit'=>true]); throw new RuntimeException('re-enabled unconfigured market'); }
catch(app\support\QuickParseException $e) { inbox_check($e->errorCode==='WECHAT_LOTTERY_REQUIRED','清除归属后仍禁止自动录单'); }

$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'auto@chatroom','sender_id'=>'wxid_auto','salespersonId'=>'1','enabled'=>true,'autoSubmit'=>true]);
$discover=fn($rooms)=>$service->discover(['wx_account'=>'wxid_self','rooms'=>$rooms,'startedAt'=>time()-10800],'sqlite')['items'];
$find=fn($rows,$person)=>array_values(array_filter($rows,fn($g)=>$g['salespersonId']===$person))[0];
$room=['group_id'=>'auto@chatroom','group_name'=>' 示例业务员一 '];
$list=$discover([$room,['group_id'=>'unrelated@chatroom','group_name'=>'无关群']]);
$watch=$find($list,'1');
inbox_check(!in_array('manager',array_column($list,'salespersonId'),true) && !in_array('deleted-person',array_column($list,'salespersonId'),true),'排除主账号和已删除业务员');
inbox_check($watch['group_id']==='auto@chatroom' && !$watch['autoSubmit'] && $watch['mode']==='enabled','同名匹配默认监听，旧成员开关不升级');
inbox_check($find($list,'ambiguous-a')['matchStatus']==='ambiguous','同名业务员暂停匹配');
$settings=fn($watch,$patch)=>$find($service->saveGroup(array_replace(array_intersect_key($watch,array_flip(['wx_account','salespersonId','group_id','generation'])),$patch))['items'],'1');
$autoMsg=array_replace($message,['group_name'=>'示例业务员一','group_id'=>'auto@chatroom','sender_id'=>'wxid_auto','msg_id'=>'7384920192837465124']);
$manualFirst=$service->ingest(array_replace($autoMsg,['msg_id'=>'200','watchGeneration'=>$watch['generation']]),'sqlite')['message'];
inbox_check($manualFirst['status']==='PENDING' && $manualFirst['salespersonId']==='1','首次消息进入人工审核');
inbox_check(!in_array('disabled-person',array_column($list,'salespersonId'),true),'停用业务员不监听');
try { $service->ingest(array_replace($autoMsg,['msg_id'=>'201','watchGeneration'=>$watch['generation'],'watchOwner'=>'2']),'callback');throw new RuntimeException('accepted other owner'); }
catch (app\support\QuickParseException $e){inbox_check($e->errorCode==='GROUP_INACTIVE','禁止待发消息转给同名新业务员');}
try { $settings($watch,['autoSubmit'=>true]); throw new RuntimeException('enabled auto-submit without a market'); }
catch(app\support\QuickParseException $e) { inbox_check($e->errorCode==='WECHAT_LOTTERY_REQUIRED','旧群未配置彩种不能自动录单'); }
$watch=$settings($watch,['lotteryCode'=>'MACAU']);
$bulk=$service->saveGroup(['wx_account'=>'wxid_self','all'=>true,'autoSubmit'=>true])['items'];
inbox_check($find($bulk,'1')['autoSubmit'] && count(array_filter($bulk,fn($g)=>$g['autoSubmit']))===1,'批量开启只处理已配置彩种的群');
$bulk=$service->saveGroup(['wx_account'=>'wxid_self','all'=>true,'autoSubmit'=>false])['items'];
inbox_check(!array_filter($bulk,fn($g)=>$g['autoSubmit']),'批量关闭后没有群自动录单');
$watch=$settings($find($bulk,'1'),['autoSubmit'=>true]);
sleep(1);
$autoMsg['msg_time']=time();$autoMsg['watchGeneration']=$watch['generation'];
$automatic=$service->ingest($autoMsg,'sqlite');
inbox_check($automatic['message']['status']==='QUEUED','自动录单绑定在入站时进入快记队列');
$worker->tick();$worker->tick();$worker->tick();$automaticDone=$service->detail($automatic['message']['id']);
inbox_check($automaticDone['status']==='RECORDED'&&count($automaticDone['orderIds'])===1,'自动录单完成后关联订单');

for($i=0;$i<10;$i++)$again=$service->ingest($autoMsg,'sqlite');
inbox_check($again['message']['orderIds']===$automaticDone['orderIds']&&count($root->read()['orders'])===2,'十次重推仍指向同一笔自动订单');
inbox_check($service->ingest(array_replace($autoMsg,['msg_id'=>'11','msg_time'=>time()-7200]),'sqlite')['message']['status']==='PENDING','开启前消息不自动补录');
inbox_check($service->ingest(array_replace($autoMsg,['msg_id'=>'12']))['message']['status']==='PENDING','手工导入不自动提交');
inbox_check($service->ingest(array_replace($autoMsg,['wx_account'=>'other','group_name'=>'未匹配群']))['message']['status']==='IGNORED','微信账号绑定隔离');
$ignored=$service->ingest(array_merge($message,['group_id'=>'unbound@chatroom','sender_id'=>'wxid_unbound','msg_id'=>'7384920192837465125']));
inbox_check($ignored['message']['status']==='IGNORED','未绑定消息进入忽略状态');
$ignoredAfter=$service->ignore($ignored['message']['id']);
inbox_check($ignoredAfter['status']==='IGNORED','人工忽略接口保持终态');
$autoMatch=$service->ingest(array_merge($message,['group_id'=>'auto-match@chatroom','group_name'=>'客户群-李','sender_id'=>'wxid_member','msg_id'=>'7384920192837465126']));
$autoBinding=array_values(array_filter($service->bindings()['items'],fn($item)=>$item['group_id']==='auto-match@chatroom'))[0]??null;
inbox_check($autoMatch['message']['status']==='PENDING'&&$autoMatch['message']['salespersonId']==='wx-group-owner'&&$autoMatch['message']['bindingMode']==='EXACT_GROUP_NAME','群名唯一匹配启用业务员并进入人工审核');
inbox_check(($autoBinding['autoSubmit']??true)===false&&($autoBinding['matchMode']??null)==='EXACT_GROUP_NAME','自动匹配默认不自动录单');
$unmatched=$service->ingest(array_merge($message,['group_id'=>'unmatched@chatroom','group_name'=>'不存在业务员','sender_id'=>'wxid_unmatched','msg_id'=>'7384920192837465127']));
inbox_check($unmatched['message']['status']==='IGNORED'&&str_contains($unmatched['message']['errorMessage'],'未匹配'),'无同名业务员时不创建错误绑定');
$ambiguous=$service->ingest(array_merge($message,['group_id'=>'ambiguous@chatroom','group_name'=>'重复群名','sender_id'=>'wxid_ambiguous','msg_id'=>'7384920192837465128']));
inbox_check($ambiguous['message']['status']==='IGNORED'&&str_contains($ambiguous['message']['errorMessage'],'多个同名'),'重名业务员产生歧义并要求人工配置');
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'manual@chatroom','sender_id'=>'wxid_manual','salespersonId'=>'1','enabled'=>true]);
$manual=$service->ingest(array_merge($message,['group_id'=>'manual@chatroom','group_name'=>'客户群-李','sender_id'=>'wxid_manual','msg_id'=>'7384920192837465129']));
inbox_check($manual['message']['salespersonId']==='1'&&$manual['message']['bindingMode']==='MANUAL','群名自动匹配不覆盖既有人工绑定');
$late=$service->ingest(array_merge($message,['group_id'=>'late-name@chatroom','group_name'=>'','sender_id'=>'wxid_late','msg_id'=>'7384920192837465130']));
$lateRetry=$service->ingest(array_merge($message,['group_id'=>'late-name@chatroom','group_name'=>'客户群-李','sender_id'=>'wxid_late','msg_id'=>'7384920192837465130']));
inbox_check($late['message']['status']==='IGNORED'&&$lateRetry['duplicate']&&$lateRetry['message']['status']==='PENDING'&&$lateRetry['message']['salespersonId']==='wx-group-owner','来源后补群名时重试精确匹配');
$secondSender=$service->ingest(array_merge($message,['group_id'=>'auto-match@chatroom','group_name'=>'客户群-李','sender_id'=>'wxid_other','msg_id'=>'7384920192837465131']));
inbox_check($secondSender['message']['salespersonId']==='wx-group-owner','同一群的新发送人也按群名匹配');
$renamed=$service->ingest(array_merge($message,['group_id'=>'auto-match@chatroom','group_name'=>'示例业务员一','sender_id'=>'wxid_member','msg_id'=>'7384920192837465132']));
inbox_check($renamed['message']['salespersonId']===null&&!$renamed['message']['reviewable'],'已自动绑定的群改名时暂停归属，等待人工核对');
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'auto-match@chatroom','sender_id'=>'wxid_member','salespersonId'=>'wx-group-owner','enabled'=>true]);
$verifiedBinding=$service->detail($renamed['message']['id']);
inbox_check($verifiedBinding['reviewable']&&$verifiedBinding['bindingMode']==='MANUAL','人工核对后可保留同一业务员并恢复审核');
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'unmatched@chatroom','sender_id'=>'wxid_unmatched','salespersonId'=>'1','enabled'=>true]);
$recovered=$service->detail($unmatched['message']['id']);
inbox_check($recovered['reviewable']&&$recovered['status']==='PENDING'&&$recovered['salespersonId']==='1','人工绑定后可审核原未匹配消息');
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'unbound@chatroom','sender_id'=>'wxid_unbound','salespersonId'=>'1','enabled'=>true]);
inbox_check(!$service->detail($ignored['message']['id'])['reviewable'],'人工忽略后保存绑定不会重新开启审核');
$image=$service->ingest(array_merge($message,['group_id'=>'auto-match@chatroom','group_name'=>'客户群-李','sender_id'=>'wxid_image','msg_id'=>'7384920192837465133','msg_type'=>3,'content'=>'']));
inbox_check($image['message']['salespersonId']==='wx-group-owner'&&!$image['message']['reviewable']&&$image['message']['taskId']===null,'非文本群消息也关联业务员，但不会进入录单');
$bindAuto=['wx_account'=>'wxid_self','group_id'=>'auto@chatroom','sender_id'=>'wxid_auto','salespersonId'=>'1','enabled'=>true,'autoSubmit'=>true];
$pending=$service->ingest(array_replace($autoMsg,['msg_id'=>'13']),'callback')['message'];
$watch=$settings($watch,['autoSubmit'=>false]);
$watch=$settings($watch,['autoSubmit'=>true]);
$worker->tick();
inbox_check($service->detail($pending['id'])['errorCode']==='WECHAT_BINDING_CHANGED','关闭再开启整群录单后阻止旧任务');
sleep(1);
$autoMsg['msg_time']=time();
inbox_check($service->ingest(array_replace($autoMsg,['msg_id'=>'301']),'callback')['message']['status']==='PENDING','旧代次待发消息不自动录单');
$autoMsg['watchGeneration']=$watch['generation'];
$service->saveBinding(array_replace($bindAuto,['sender_id'=>'second','salespersonId'=>'2']));
$second=$service->ingest(array_replace($autoMsg,['msg_id'=>'302','sender_id'=>'second']),'callback')['message'];
$worker->tick();$worker->tick();$worker->tick();
inbox_check($second['salespersonId']==='1' && $service->detail($second['id'])['status']==='RECORDED','群内另一发送人也录单，旧绑定不能改归属');
inbox_check(count($service->listing(null,'wxid_self',null,'2')['items'])===0,'按业务员筛选不串群');
$autoMsg['msg_time']=time();
putenv('RECORDING_BLOCKED_UNTIL='.(time()+60));
try { inbox_check($service->ingest(array_replace($autoMsg,['msg_id'=>'14']),'callback')['message']['errorCode']==='ORDER_RECORDING_PAUSED','系统暂停期间不会自动入队'); }
finally { putenv('RECORDING_BLOCKED_UNTIL'); }
try { $service->saveBinding(array_replace($bindAuto,['group_id'=>'screen_'.str_repeat('1',32).'@chatroom']));throw new RuntimeException('enabled screen'); }
catch (InvalidArgumentException $e) { inbox_check(true,'历史窗口消息禁止打开自动录单'); }
$pending=$service->ingest(array_replace($autoMsg,['msg_id'=>'15']),'callback')['message'];
$root->update(function($state){
    $market=&$state['issueCatalog']['markets']['MACAU'];
    foreach ($market['items'] as &$issue) if ($issue['issueNumber']===$market['current']) $issue['status']='CLOSED';
    return $state;
});
$worker->tick();
inbox_check($service->detail($pending['id'])['status']==='FAILED' && count($root->read()['orders'])===3,'任务入队后封盘阻止录单');
inbox_check($service->ingest(array_replace($autoMsg,['msg_id'=>'16']),'sqlite')['message']['status']==='FAILED','封盘后入站不会生成订单');
$list=$discover([array_replace($room,['group_id'=>'other@chatroom'])]);
inbox_check($find($list,'1')['matchStatus']==='ambiguous' && !$find($list,'1')['autoSubmit'],'同名微信群停用自动录单');
try { $service->ingest(array_replace($autoMsg,['msg_id'=>'305']),'sqlite');throw new RuntimeException('accepted duplicate name'); }
catch (app\support\QuickParseException $e){inbox_check($e->errorCode==='GROUP_INACTIVE','群名冲突阻止入站');}
$list=$discover([['group_id'=>'other@chatroom','group_name'=>'已改名']]);
inbox_check($find($list,'1')['group_id']==='auto@chatroom' && !$find($list,'1')['autoSubmit'],'改名后恢复唯一匹配但不重开自动录单');
$account->update(function($s){foreach($s['salespersons'] as &$p) if($p['id']==='1') $p['name']='改名测试';return $s;});
inbox_check($find($service->groups('wxid_self')['items'],'1')['matchStatus']==='waiting','业务员改名失效');
echo "PASSED $passed inbox assertions. Isolated state: ".basename($path).PHP_EOL;
