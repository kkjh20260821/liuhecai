<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function quick_db_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function quick_db_constraint(callable $operation,string $label):void{try{$operation();}catch(PDOException $e){quick_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Expected constraint failure: '.$label);}
$pdo=database_connection();$tag='quick_'.bin2hex(random_bytes(10));
$pdo->beginTransaction();
try{
    $stmt=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$stmt->execute([$tag.'@example.test','Quick fixture']);$account=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO quick_tasks(owner_account_id,task_key,status,raw_text,request_payload,payload_sha256,parser_version,transition_history,created_at,updated_at) VALUES (?,?,'PENDING','fixture','{}',UNHEX(?),'test','[]',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
    $args=[$account,$tag,hash('sha256',$tag)];$stmt->execute($args);$task=$pdo->lastInsertId();
    quick_db_constraint(fn()=>$stmt->execute($args),'task ID is unique within owner');
    quick_db_constraint(fn()=>$pdo->exec("UPDATE quick_tasks SET status='UNKNOWN' WHERE id=$task"),'invalid task state rejected');
    quick_db_constraint(fn()=>$pdo->exec("UPDATE quick_tasks SET total_amount=-1 WHERE id=$task"),'negative task amount rejected');
    quick_db_constraint(fn()=>$pdo->exec("UPDATE quick_tasks SET bet_count=5001 WHERE id=$task"),'task count limit enforced');
    quick_db_constraint(fn()=>$pdo->exec("INSERT INTO quick_task_orders(task_id,order_id,group_order) VALUES ($task,18446744073709551615,0)"),'order link must reference persisted order');
}finally{$pdo->rollBack();}
$store=new app\support\MySqlStore();$before=$store->read();
try{
    $store->update(fn($s)=>app\support\JsonStore::upgrade(app\support\JsonStore::seed()));
    $service=new app\support\QuickTaskService($store);
    $input=['taskId'=>$tag,'rawText'=>"特码 01 各0.1\n平码 02 各0.2",'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber'],'fallbackLotteryCode'=>'MACAU'];
    $input['previewCheck']=$service->preview($input)['previewCheck'];$service->enqueue('mysql-fixture',$input);
    $other=new app\support\QuickTaskService(new app\support\MySqlStore());
    quick_db_check($other->detail('mysql-fixture',$tag)['status']==='PENDING','new task visible across MySQL connections');
    $other->tick();$service->tick();$other->tick();$done=$service->detail('mysql-fixture',$tag);
    quick_db_check($done['status']==='SUCCESS'&&count($done['orderIds'])===2,'cross-connection worker completes mixed order transaction');
    quick_db_check(count($store->read()['orders'])===2&&$done['totalAmount']===0.3,'task receipt and exact total agree with committed orders');
    $other->enqueue('mysql-fixture',$input);$other->tick();quick_db_check(count($store->read()['orders'])===2,'duplicate enqueue remains idempotent across connections');
    $snapshot=$store->read();
    try{$service->enqueue('mysql-fixture',array_merge($input,['rawText'=>'特码 02 各50']));throw new RuntimeException('conflict accepted');}catch(app\support\QuickParseException $e){quick_db_check($e->errorCode==='IDEMPOTENCY_CONFLICT','conflicting task rejected');}
    quick_db_check($store->read()===$snapshot,'conflict preserves entire MySQL state');
}finally{$store->update(fn($s)=>$before);}
quick_db_check($store->read()===$before,'validation state restored');
echo "PASSED $passed MySQL assertions.\n";
