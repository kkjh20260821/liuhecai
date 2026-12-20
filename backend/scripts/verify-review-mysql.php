<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function review_db_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function review_db_reject(callable $call,string $label):void {try{$call();}catch(PDOException $e){review_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Expected constraint rejection: '.$label);}
$pdo=database_connection();$tag='review_'.bin2hex(random_bytes(8));$pdo->beginTransaction();
try{
    $stmt=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$stmt->execute([$tag.'@example.test','Review fixture']);$account=$pdo->lastInsertId();
    $stmt->execute([$tag.'other@example.test','Other fixture']);$otherAccount=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO issues(lottery_code,issue_number,business_date,open_at,status) VALUES ('MACAU',?,CURRENT_DATE(),UTC_TIMESTAMP(6),'OPEN')");$stmt->execute([$tag]);$issue=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO orders(owner_account_id,issue_id,order_number,mode,status,total_amount,config_snapshot,ruleset_version,attribute_version,submitted_at) VALUES (?,?,?,'QUICK','RECORDED',10,'{}','test','test',UTC_TIMESTAMP(6))");$stmt->execute([$account,$issue,$tag]);$order=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO order_revisions(owner_account_id,target_order_id,revision_key,operation,before_orders,after_orders,trace_result,trace_check,created_at) VALUES (?,?,?,'save-modification','[]','[]','{}',?,UTC_TIMESTAMP(6))");$args=[$account,$order,$tag,hash('sha256',$tag)];$stmt->execute($args);$revision=$pdo->lastInsertId();
    review_db_reject(fn()=>$stmt->execute($args),'revision identity unique per owner');
    review_db_reject(fn()=>$stmt->execute([$otherAccount,$order,$tag,hash('sha256',$tag)]),'revision cannot reference another owner order');
    review_db_reject(fn()=>$pdo->exec("UPDATE order_revisions SET operation='DELETE_EVERYTHING' WHERE id=$revision"),'operation check enforced');
    $stmt=$pdo->prepare("INSERT INTO order_text_reviews(owner_account_id,order_id,revision_id,original_text,range_start,range_end,annotation_text,ruleset_version,created_at) VALUES (?,?,?,'😀 note',0,2,'😀','test',UTC_TIMESTAMP(6))");$args=[$account,$order,$revision];$stmt->execute($args);
    review_db_reject(fn()=>$stmt->execute($args),'duplicate annotation revision rejected');
    review_db_reject(fn()=>$pdo->exec("UPDATE order_text_reviews SET range_end=0 WHERE revision_id=$revision"),'empty annotation span rejected');
    review_db_reject(fn()=>$stmt->execute([$otherAccount,$order,$revision]),'cross-owner annotation reference rejected');
    $stmt=$pdo->prepare("INSERT INTO order_review_receipts(owner_account_id,target_order_id,request_key,payload_sha256,response_payload,created_at) VALUES (?,?,?,UNHEX(?),'{}',UTC_TIMESTAMP(6))");$args=[$account,$order,$tag,hash('sha256',$tag)];$stmt->execute($args);review_db_reject(fn()=>$stmt->execute($args),'receipt identity unique per owner and target');
}finally{$pdo->rollBack();}
$store=new app\support\MySqlStore();$before=$store->read();
try{
    $store->update(fn($s)=>app\support\JsonStore::upgrade(app\support\JsonStore::seed()));
    $tasks=new app\support\QuickTaskService($store);$input=['taskId'=>$tag,'rawText'=>"特码 01 各10\n平码 02 各20",'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
    $tasks->enqueue('review-fixture',$input);for($i=0;$i<3;$i++)$tasks->tick();$done=$tasks->detail('review-fixture',$tag);$id=$done['orderId'];
    $first=new app\support\OrderReviewService($store);$other=new app\support\OrderReviewService(new app\support\MySqlStore());
    $raw="特码 01 各0.1\n平码 02 各0.2";$trace=$first->trace('review-fixture',['orderId'=>$id,'rawText'=>$raw]);
    $input=['rawText'=>$raw,'traceCheck'=>$trace['traceCheck'],'requestId'=>$tag];$saved=$other->save('review-fixture',$id,'save-modification',$input);
    $state=$store->read();review_db_check($saved['totalAmount']===0.3&&count($state['orders'])===2,'cross-connection replacement persists exact cents');
    review_db_check(count($state['orderRevisions'])===1&&count($state['orderReviewReceipts'])===1,'orders audit and receipt committed together');
    review_db_check($first->save('review-fixture',$id,'save-modification',$input)==$saved,'other connection sees idempotent receipt (JSON object key order is insignificant)');
    $snapshot=$store->read();
    try{$first->save('review-fixture',$id,'save-modification',array_merge($input,['requestId'=>$tag.'stale']));throw new RuntimeException('stale accepted');}catch(app\support\QuickParseException $e){review_db_check($e->errorCode==='TRACE_CHANGED','stale trial rejected after concurrent update');}
    review_db_check($store->read()===$snapshot,'failed review transaction preserves every state bucket');
}finally{$store->update(fn($s)=>$before);}
review_db_check($store->read()===$before,'validation app_state restored');
echo "PASSED $passed review MySQL assertions.\n";
