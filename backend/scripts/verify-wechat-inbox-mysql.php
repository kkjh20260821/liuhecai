<?php
require __DIR__.'/bootstrap.php';
if (getenv('DB_DRIVER') !== 'mysql' || !str_ends_with(getenv('DB_NAME') ?: '', '_validation')) throw new RuntimeException('Use a fresh isolated MySQL validation database');
$pdo=database_connection();
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Expected fresh database');
$root=new app\support\MySqlStore();$account=new app\support\AccountStore($root,'demo-account');$service=new app\support\WechatInboxService($account,'demo-account');$passed=0;
function mysql_inbox_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$service->saveBinding(['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','sender_id'=>'wxid_sales','salespersonId'=>'1','enabled'=>true]);
$message=['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','group_name'=>'报单群','sender_id'=>'wxid_sales','sender_name'=>'张三','msg_id'=>'7384920192837465123','msg_type'=>1,'content'=>'特码 01 各0.1','msg_time'=>time()];
$first=$service->ingest($message);mysql_inbox_check(!$first['duplicate']&&$first['message']['status']==='PENDING','MySQL 入站落库');
mysql_inbox_check((int)$pdo->query('SELECT COUNT(*) FROM wechat_inbox')->fetchColumn()===1,'MySQL 收件表有一条消息');
$duplicate=$service->ingest($message);mysql_inbox_check($duplicate['duplicate']&&(int)$pdo->query('SELECT COUNT(*) FROM wechat_inbox')->fetchColumn()===1,'MySQL 重复入站保持一条');
try{$service->ingest(array_merge($message,['content'=>'特码 02 各0.1']));throw new RuntimeException('accepted altered duplicate');}catch(app\support\QuickParseException $e){mysql_inbox_check($e->errorCode==='WECHAT_MESSAGE_CONFLICT','MySQL 拒绝变更内容的重复消息');}
$preview=$service->preview($first['message']['id'],['lotteryCode'=>'MACAU']);$approved=$service->approve($first['message']['id'],['lotteryCode'=>'MACAU','reviewCheck'=>$preview['reviewCheck']]);
mysql_inbox_check($approved['status']==='QUEUED'&&(int)$pdo->query('SELECT COUNT(*) FROM wechat_inbox WHERE status="QUEUED"')->fetchColumn()===1,'MySQL 收件和任务入队同一事务');
$worker=new app\support\QuickTaskService($account);$worker->tick();$worker->tick();$worker->tick();$done=$service->detail($first['message']['id']);
mysql_inbox_check($done['status']==='RECORDED'&&count($done['orderIds'])===1,'MySQL worker 回写订单关联');
mysql_inbox_check((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'MySQL 只生成一笔订单');
$root->update(function($state){
    $state['issueCatalog']??=app\support\IssueCatalog::seed();
    $market=&$state['issueCatalog']['markets']['MACAU'];
    foreach ($market['items'] as &$issue) if($issue['issueNumber']===$market['current']) {
        $issue['openAt']=date(DATE_ATOM,time()-600);
        $issue['drawAt']=date(DATE_ATOM,time()+600);
    }
    return $state;
});
$message['group_name']='示例业务员一';
$watch=$service->discover(['wx_account'=>'wxid_self','rooms'=>[['group_id'=>$message['group_id'],'group_name'=>$message['group_name']]]],'sqlite')['items'][0];
$watch=$service->saveGroup(array_replace($watch,['lotteryCode'=>'MACAU','fallbackPlayCode'=>'PING_MA','autoSubmit'=>true]))['items'][0];
mysql_inbox_check($pdo->query("SELECT fallback_play_code FROM wechat_salesperson_watch WHERE salesperson_id='1' AND group_id='123456@chatroom'")->fetchColumn()==='PING_MA','MySQL 保存群默认玩法');
mysql_inbox_check((int)$pdo->query('SELECT COUNT(*) FROM wechat_salesperson_watch WHERE auto_submit=1 AND started_at IS NOT NULL AND salesperson_id="1" AND group_id="123456@chatroom"')->fetchColumn()===1,'MySQL 实际群 ID、业务员、起始时间及整群开关');
sleep(1);$message['watchGeneration']=$watch['generation'];$message['msg_time']=time();
$binding=['wx_account'=>'wxid_self','group_id'=>'123456@chatroom','sender_id'=>'wxid_sales','salespersonId'=>'1','enabled'=>true,'autoSubmit'=>true];
$service->saveBinding($binding);
$service->saveBinding(array_replace($binding,['wx_account'=>'wxid_second','autoSubmit'=>false]));
mysql_inbox_check((int)$pdo->query('SELECT COUNT(*) FROM wechat_salesman_bind')->fetchColumn()===2,'MySQL 同群同发送人按微信账号分开保存');
$message['msg_id']='7384920192837465124';
$auto=$service->ingest($message,'sqlite')['message'];
mysql_inbox_check($auto['status']==='QUEUED' && $pdo->query('SELECT last_receipt FROM wechat_watch_group')->fetchColumn()===$auto['id'],'MySQL 自动入队并记录监听群进度');
for($i=0;$i<10;$i++)$service->ingest($message,'sqlite');
$worker->tick();$worker->tick();$worker->tick();
$auto=$service->detail($auto['id']);
$check=$pdo->prepare("SELECT COUNT(*) FROM wechat_inbox w JOIN runtime_order_links l ON l.owner_public_id=w.tenant_id AND l.public_id=JSON_UNQUOTE(JSON_EXTRACT(w.order_ids,'$[0]')) JOIN orders o ON o.id=l.order_id WHERE w.receipt_id=? AND w.status='RECORDED' AND o.status='RECORDED' AND o.order_number<>''");
$check->execute([$auto['id']]);
mysql_inbox_check($auto['status']==='RECORDED' && count($auto['orderIds'])===1 && (int)$check->fetchColumn()===1,'MySQL 收件关联已落库订单号');
mysql_inbox_check((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===2 && $auto['duplicates']===10,'MySQL 十次重复投递只新增一笔订单');
echo "PASSED $passed MySQL inbox assertions.\n";
