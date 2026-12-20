<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/export-fixture.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
use app\support\{MySqlStore,OrderExportService,QuickParseException};
$passed=0;
function export_db_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function export_db_constraint(callable $action,string $label):void{try{$action();}catch(PDOException $e){export_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Constraint did not reject '.$label);}
$pdo=database_connection();$tag='exports_'.bin2hex(random_bytes(8));$pdo->beginTransaction();
try{
    $insert=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
    $insert->execute([$tag.'@example.test','Export fixture']);$owner=$pdo->lastInsertId();$insert->execute([$tag.'other@example.test','Other fixture']);$other=$pdo->lastInsertId();
    $event=$pdo->prepare("INSERT INTO order_exports(owner_account_id,export_key,export_type,order_snapshot,newly_counted,created_at) VALUES (?,?,'IMAGE','[]',1,UTC_TIMESTAMP(6))");
    $event->execute([$owner,$tag]);$id=$pdo->lastInsertId();
    export_db_constraint(fn()=>$event->execute([$owner,$tag]),'export key unique within owner');
    $usage=$pdo->prepare("INSERT INTO order_export_usage(owner_account_id,lottery_code,issue_number,order_key,first_export_id,exported_at) VALUES (?,'MACAU','2026327',?,?,UTC_TIMESTAMP(6))");
    $usage->execute([$owner,'order-fixture',$id]);
    export_db_constraint(fn()=>$usage->execute([$owner,'order-fixture',$id]),'usage unique per owner market issue and order');
    export_db_constraint(fn()=>$usage->execute([$other,'order-fixture',$id]),'usage cannot reference another owner export');
    export_db_constraint(fn()=>$pdo->exec("UPDATE order_export_usage SET lottery_code='UNKNOWN' WHERE first_export_id=$id"),'market constraint rejects unknown lottery');
    export_db_constraint(fn()=>$pdo->exec("UPDATE order_export_usage SET issue_number='bad' WHERE first_export_id=$id"),'issue format constraint enforced');
    $receipt=$pdo->prepare("INSERT INTO order_export_receipts(owner_account_id,request_key,export_id,payload_sha256,response_payload,created_at) VALUES (?,?,?,UNHEX(?),'{}',UTC_TIMESTAMP(6))");
    $receipt->execute([$owner,$tag,$id,hash('sha256',$tag)]);
    export_db_constraint(fn()=>$receipt->execute([$owner,$tag,$id,hash('sha256',$tag)]),'receipt key unique per owner');
    export_db_constraint(fn()=>$receipt->execute([$other,$tag,$id,hash('sha256',$tag)]),'receipt cannot reference another owner event');
}finally{$pdo->rollBack();}
$store=new MySqlStore();$before=$store->read();
try{
    $fixture=export_fixture(3);$fixture['exportLimits']['demo-account']=2;$store->update(fn($s)=>$fixture);
    $service=new OrderExportService($store);$secondStore=new MySqlStore();$second=new OrderExportService($secondStore);
    $input=['requestId'=>$tag,'exportType'=>'IMAGE','orderIds'=>['export_order_1']];$result=$service->record('demo-account',$input);
    export_db_check($second->membership('demo-account')['exportUsed']===1,'usage committed and visible across connections');
    export_db_check($second->record('demo-account',$input)==$result,'lost response receipt visible across connections');
    $second->record('demo-account',['exportType'=>'TABLE','requestId'=>$tag.'two','orderIds'=>['export_order_1','export_order_2']]);
    export_db_check($service->membership('demo-account')['exportUsed']===2,'overlapping export only adds new order');
    $unchanged=$store->read();
    try{$second->record('demo-account',['exportType'=>'IMAGE','orderIds'=>['export_order_3']]);throw new RuntimeException('limit accepted');}
    catch(QuickParseException $e){export_db_check($e->errorCode==='ORDER_EXPORT_QUOTA_EXCEEDED','quota checked under transaction');}
    export_db_check($store->read()===$unchanged,'rejected quota leaves usage receipts audit and orders unchanged');
    export_db_check(count($store->read()['orderExports'])===2&&count($store->read()['exportReceipts'])===2,'event and receipt commit together');
}finally{$store->update(fn($s)=>$before);}
export_db_check($store->read()===$before,'validation database state restored');
echo "PASSED $passed MySQL order export assertions.\n";
