<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-wechat-recall-'.bin2hex(random_bytes(6)).'.json';
$root=new app\support\JsonStore($path);
$owner='demo-account';
$account=new app\support\AccountStore($root,$owner);
$service=new app\support\WechatInboxService($account,$owner);
$passed=0;
function recall_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$root->update(function(array $state):array{
    $state['issueCatalog'] ??= app\support\IssueCatalog::seed();
    $market=&$state['issueCatalog']['markets']['MACAU'];
    foreach($market['items'] as &$issue)if($issue['issueNumber']===$market['current']){
        $issue['openAt']=date(DATE_ATOM,time()-3600);$issue['drawAt']=date(DATE_ATOM,time()+3600);
    }
    return $state;
});
$account->update(function(array $state):array{
    $state['salespersons'][]=['id'=>'wx-sales-owner','name'=>'客户群-李','status'=>'ACTIVE'];
    $state['salespersons'][]=['id'=>'wx-sales-other','name'=>'客户群-王','status'=>'ACTIVE'];
    return $state;
});
$worker=new app\support\QuickTaskService($account);
$wx='wxid_self';$room='recall@chatroom';$person='wx-sales-owner';
$service->saveBinding(['wx_account'=>$wx,'group_id'=>$room,'sender_id'=>'wxid_author','salespersonId'=>$person,'enabled'=>true]);
$discover=fn($rooms)=>$service->discover(['wx_account'=>$wx,'rooms'=>$rooms,'startedAt'=>time()-10800],'sqlite')['items'];
$watch=array_values(array_filter($discover([['group_id'=>$room,'group_name'=>'客户群-李']]),fn($g)=>$g['salespersonId']===$person))[0];
$watch=array_values(array_filter($service->saveGroup(array_intersect_key($watch,array_flip(['wx_account','salespersonId','group_id','generation']))+['lotteryCode'=>'MACAU','fallbackPlayCode'=>'PING_MA','autoSubmit'=>true])['items'],fn($g)=>$g['salespersonId']===$person))[0];
sleep(1);

$base=['wx_account'=>$wx,'group_id'=>$room,'group_name'=>'客户群-李','sender_id'=>'wxid_author','sender_name'=>'张三','msg_type'=>1,'msg_time'=>time()];
$original=$service->ingest(array_merge($base,['msg_id'=>'9000000000000000001','content'=>'特码 01 各0.1','watchGeneration'=>$watch['generation']]),'sqlite');
recall_check($original['message']['status']==='QUEUED','自动录单消息进入队列');
for($i=0;$i<3;$i++)$worker->tick();
$originalDone=$service->detail($original['message']['id']);
recall_check($originalDone['status']==='RECORDED'&&count($originalDone['orderIds'])===1,'自动录单完成并关联一笔订单');
$orderId=$originalDone['orderIds'][0];
recall_check(app\support\OrderLedger::find($root->read(),$owner,$orderId)['status']==='RECORDED','订单为有效记录');

$recallRow=['wx_account'=>$wx,'group_id'=>$room,'group_name'=>'客户群-李','sender_id'=>'wxid_author','sender_name'=>'张三',
    'msg_type'=>10000,'msg_time'=>time(),'content'=>'[撤回] 目标消息 9000000000000000001','msg_id'=>'9000000000000000099',
    'recallTarget'=>'9000000000000000001','watchGeneration'=>$watch['generation']];
$recalled=$service->ingest($recallRow,'sqlite');
recall_check($recalled['message']['status']==='RECALLED','撤回事件在入站同一事务内自动撤销原单');
$after=$service->detail($original['message']['id']);
recall_check($after['status']==='RECALLED'&&($after['recallReceiptId']??null)===($recalled['message']['id']??''),'原收件回执标记已撤回并记录撤回凭据');
$order=app\support\OrderLedger::find($root->read(),$owner,$orderId,true);
recall_check($order['status']==='DELETED'&&($order['deletedReason']??null)==='RECALLED'&&($order['recallReceiptId']??null)!=='','订单以 RECALLED 原因删除并带撤回凭据');
recall_check(count(app\support\OrderLedger::visible($root->read(),$owner))===0,'有效订单列表不再包含已撤销订单');

$duplicate=$service->ingest($recallRow,'sqlite');
recall_check($duplicate['duplicate']===true&&$duplicate['message']['status']==='RECALLED','重复撤回投递幂等');
$receipts=count($root->read()['orderActionReceipts']);
recall_check($receipts===1,'撤回只生成一条撤销回执');

$second=app\support\OrderLedger::find($root->read(),$owner,$orderId,true);
recall_check(($second['revision']??0)===$order['revision'],'重复撤回不再改动订单版本');

// A recall whose target is not in this inbox must be recorded, not dropped.
$unmatched=$service->ingest(array_replace($recallRow,['msg_id'=>'9000000000000000098','recallTarget'=>'1234567890123456789']),'sqlite');
recall_check($unmatched['message']['status']==='RECALL_UNMATCHED','无法定位原单的撤回事件单独留痕');
recall_check(app\support\OrderLedger::active(app\support\OrderLedger::find($root->read(),$owner,$orderId,true))===false,'未匹配撤回不影响已撤销结果');

// A recall with no parsable target still ingests (the client must not retry forever).
$noTarget=$service->ingest(array_replace($recallRow,['msg_id'=>'9000000000000000097','recallTarget'=>'']),'sqlite');
recall_check($noTarget['message']['status']==='RECALL_UNMATCHED','缺少目标 ID 的撤回事件被收件而不是反复拒绝');
recall_check($noTarget['message']['msg_type']===10000,'缺少目标 ID 的撤回事件仍保留系统消息类型');

// Manual import of a recall needs an explicit operator decision.
$manual=$service->ingest(array_merge($base,['msg_id'=>'9000000000000000002','content'=>'特码 02 各0.1']),'');
$preview=$service->preview($manual['message']['id'],['lotteryCode'=>'MACAU']);
$service->approve($manual['message']['id'],['lotteryCode'=>'MACAU','reviewCheck'=>$preview['reviewCheck']]);
for($i=0;$i<3;$i++)$worker->tick();
$manualDone=$service->detail($manual['message']['id']);
recall_check($manualDone['status']==='RECORDED'&&count($manualDone['orderIds'])===1,'手工消息可正常录单');
$manualRecall=$service->ingest(array_replace($recallRow,['msg_id'=>'9000000000000000096','recallTarget'=>'9000000000000000002']),'');
recall_check($manualRecall['message']['status']==='PENDING','手工导入的撤回事件等待人工确认');
$manualTargetBefore=$service->detail($manualDone['id']);
$applied=$service->recall($manualRecall['message']['id']);
recall_check($applied['status']==='RECALLED'&&count($applied['orderIds'])===1,'人工确认后撤销原单');
recall_check(app\support\OrderLedger::find($root->read(),$owner,$manualDone['orderIds'][0],true)['status']==='DELETED','人工确认撤销落地到订单');
recall_check($service->detail($manualDone['id'])['status']==='RECALLED','人工确认后原收件回执同步标记');

// A settled order cannot be revoked silently; it stays a pending decision.
$third=$service->ingest(array_merge($base,['msg_id'=>'9000000000000000003','content'=>'特码 03 各0.1']),'');
$preview=$service->preview($third['message']['id'],['lotteryCode'=>'MACAU']);
$service->approve($third['message']['id'],['lotteryCode'=>'MACAU','reviewCheck'=>$preview['reviewCheck']]);
for($i=0;$i<3;$i++)$worker->tick();
$thirdDone=$service->detail($third['message']['id']);
$root->update(function($s)use($thirdDone){foreach($s['orders'] as &$o)if($o['id']===$thirdDone['orderIds'][0]){$o['status']='SETTLED';$o['settledAt']=date(DATE_ATOM);}unset($o);return $s;});
$blocked=$service->ingest(array_replace($recallRow,['msg_id'=>'9000000000000000095','recallTarget'=>'9000000000000000003']),'sqlite');
recall_check($blocked['message']['status']==='RECALL_PENDING'&&($blocked['message']['errorCode']??null)==='ORDER_STATE_CHANGED','已结算订单不会被自动撤销，留待人工处理');
recall_check(app\support\OrderLedger::find($root->read(),$owner,$thirdDone['orderIds'][0],true)['status']==='SETTLED','已结算订单状态未被改动');

echo "PASSED $passed recall assertions. Isolated state: ".basename($path).PHP_EOL;