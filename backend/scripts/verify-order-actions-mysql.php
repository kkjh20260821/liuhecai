<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function action_db_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function action_db_reject(callable $call,string $label):void {try{$call();}catch(PDOException $e){action_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Expected constraint rejection: '.$label);}
$pdo=database_connection();$tag='actions_'.bin2hex(random_bytes(8));$pdo->beginTransaction();
try{
    $stmt=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$stmt->execute([$tag.'@example.test','Action fixture']);$account=$pdo->lastInsertId();$stmt->execute([$tag.'other@example.test','Other fixture']);$other=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO order_actions(owner_account_id,action_key,operation,before_orders,after_orders,created_at) VALUES (?,?,'delete-selected','[]','[]',UTC_TIMESTAMP(6))");$args=[$account,$tag];$stmt->execute($args);$action=$pdo->lastInsertId();
    action_db_reject(fn()=>$stmt->execute($args),'action key unique per owner');
    action_db_reject(fn()=>$pdo->exec("UPDATE order_actions SET operation='UNKNOWN' WHERE id=$action"),'invalid action type rejected');
    $stmt=$pdo->prepare("INSERT INTO order_action_receipts(owner_account_id,action_id,operation,request_key,payload_sha256,response_payload,created_at) VALUES (?,?,'delete-selected',?,UNHEX(?),'{}',UTC_TIMESTAMP(6))");$args=[$account,$action,$tag,hash('sha256',$tag)];$stmt->execute($args);
    action_db_reject(fn()=>$stmt->execute($args),'request key unique within owner and operation');
    action_db_reject(fn()=>$stmt->execute([$other,$action,$tag,hash('sha256',$tag)]),'receipt cannot reference another owner action');
}finally{$pdo->rollBack();}
$store=new app\support\MySqlStore();$before=$store->read();
try{
    $store->update(fn($s)=>app\support\JsonStore::upgrade(app\support\JsonStore::seed()));
    $tasks=new app\support\QuickTaskService($store);$input=['taskId'=>$tag,'rawText'=>'特码 01 01 各0.1','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
    $tasks->enqueue('action-fixture',$input);for($i=0;$i<3;$i++)$tasks->tick();$done=$tasks->detail('action-fixture',$tag);$id=$done['orderId'];
    $first=new app\support\OrderMutationService($store);$other=new app\support\OrderMutationService(new app\support\MySqlStore());
    $original=app\support\OrderLedger::find($store->read(),'action-fixture',$id);
    $input=['requestId'=>$tag,'expectedRevision'=>0];$saved=$other->deleteItem('action-fixture',$id,$original['items'][0]['id'],$input);
    $changed=app\support\OrderLedger::find($store->read(),'action-fixture',$id);
    action_db_check($changed['totalAmount']==='0.10'&&$changed['items'][0]['id']===$original['items'][1]['id'],'cross-connection deletion preserves exact amount and surviving identity');
    action_db_check($first->deleteItem('action-fixture',$id,$original['items'][0]['id'],$input)==$saved,'lost-response receipt visible across connections');
    $insert=['requestId'=>$tag.'insert','rawText'=>"特码 02 各0.1\n平码 03 各0.2"];$result=$other->insertAfter('action-fixture',$id,$insert);
    action_db_check(count(app\support\OrderLedger::visible($store->read(),'action-fixture'))===3&&$result['totalAmount']===0.3,'insertion and receipt commit all groups');
    $issue=$original['issueNumber'];$page=app\support\OrderQuery::page(app\support\OrderLedger::visible($store->read(),'action-fixture'),[],'MACAU',$issue);
    $scope=['lotteryCode'=>'MACAU','issueNumber'=>$issue,'expectedViewRevision'=>$page['viewRevision'],'requestId'=>$tag.'scope'];
    $count=$first->deleteCurrent('action-fixture',$scope);
    action_db_check($count===3&&app\support\OrderLedger::visible($store->read(),'action-fixture')===[],'scope deletion hides all matching records atomically');
    action_db_check($other->deleteCurrent('action-fixture',$scope)===$count,'scope receipt replays after state revision changes');
    action_db_check(count($store->read()['orders'])===3&&count($store->read()['orderActions'])===3,'tombstones and audit survive deletion');
    action_db_check(app\support\OrderLedger::submission($store->read(),'action-fixture',$original['requestId'])['status']==='REMOVED','removed submission distinguishable from missing');
    $snapshot=$store->read();
    try{$other->deleteSelected('other-owner',['orderIds'=>[$id]]);throw new RuntimeException('cross-owner accepted');}catch(app\support\QuickParseException $e){action_db_check($e->errorCode==='ORDER_NOT_FOUND','cross-owner mutation rejected');}
    action_db_check($store->read()===$snapshot,'rejection preserves complete MySQL state');
}finally{$store->update(fn($s)=>$before);}
action_db_check($store->read()===$before,'validation state restored');
echo "PASSED $passed order action MySQL assertions.\n";
