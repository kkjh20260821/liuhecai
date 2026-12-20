<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function feedback_db_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function feedback_db_constraint(callable $operation,string $label): void {try{$operation();}catch(PDOException $e){feedback_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Expected constraint failure: '.$label);}
$pdo=database_connection();$tag='schema_'.bin2hex(random_bytes(12));
$pdo->beginTransaction();
try{
    $stmt=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$stmt->execute([$tag.'@example.test','Feedback schema fixture']);$account=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO feedback_tickets(owner_account_id,assigned_admin_id,category,title,body,status,created_at,updated_at) VALUES (?,?,'PROBLEM','fixture','body','OPEN',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$stmt->execute([$account,$account]);$ticket=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO feedback_ticket_metadata(ticket_id,public_id,organization_version) VALUES (?,?,1)");$stmt->execute([$ticket,$tag]);
    feedback_db_constraint(fn()=>$pdo->exec("UPDATE feedback_ticket_metadata SET organization_version=0 WHERE ticket_id=$ticket"),'organization version must be positive');
    $stmt=$pdo->prepare("INSERT INTO feedback_messages(ticket_id,author_account_id,body,sequence_no,created_at) VALUES (?,?,'body',1,UTC_TIMESTAMP(6))");$stmt->execute([$ticket,$account]);$message=$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO feedback_message_metadata(message_id,public_id,kind,side,actor_name) VALUES (?,?,'MESSAGE','USER','fixture')");$stmt->execute([$message,$tag]);
    feedback_db_constraint(fn()=>$pdo->exec("UPDATE feedback_message_metadata SET side='GUEST' WHERE message_id=$message"),'message role constraint');
    feedback_db_constraint(fn()=>$pdo->exec("UPDATE feedback_message_metadata SET kind='UNKNOWN' WHERE message_id=$message"),'message action constraint');
    $stmt=$pdo->prepare("INSERT INTO feedback_reads(ticket_id,reader_account_id,reader_side,read_version,updated_at) VALUES (?,?,'ADMIN',1,UTC_TIMESTAMP(6))");$stmt->execute([$ticket,$account]);
    feedback_db_constraint(fn()=>$stmt->execute([$ticket,$account]),'read marker uniqueness');
    $stmt=$pdo->prepare("INSERT INTO feedback_attachments(public_id,message_id,file_name,content_type,storage_key,byte_size,content_sha256,created_at) VALUES (?,?,?,'image/png',?,68,UNHEX(?),UTC_TIMESTAMP(6))");$fileId=bin2hex(random_bytes(16));$stmt->execute([$fileId,$message,'fixture.png',$fileId,hash('sha256','fixture')]);$attachment=$pdo->lastInsertId();
    feedback_db_constraint(fn()=>$pdo->exec("UPDATE feedback_attachments SET byte_size=5242881 WHERE id=$attachment"),'attachment size boundary');
    feedback_db_constraint(fn()=>$pdo->exec("UPDATE feedback_attachments SET content_type='text/html' WHERE id=$attachment"),'attachment MIME constraint');
    $stmt=$pdo->prepare("INSERT INTO feedback_request_receipts(actor_account_id,actor_side,request_id,payload_sha256,operation,result,created_at) VALUES (?,'ADMIN',?,UNHEX(?),'reply','{}',UTC_TIMESTAMP(6))");$args=[$account,$tag,hash('sha256',$tag)];$stmt->execute($args);
    feedback_db_constraint(fn()=>$stmt->execute($args),'request receipt uniqueness');
}finally{$pdo->rollBack();}

$store=new app\support\MySqlStore();$before=$store->read();
$user=['kind'=>'user','id'=>$tag,'login'=>$tag.'@example.test','name'=>'DB fixture'];
$admin=['kind'=>'admin','id'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','login'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','name'=>'管理员'];
try{
    $service=new app\support\FeedbackService($store);
    $payload=['requestId'=>$tag.'_create','category'=>'PROBLEM','title'=>'MySQL feedback fixture','body'=>'Initial message'];
    $created=$service->create($user,$payload);$id=$created['thread']['id'];
    $otherStore=new app\support\MySqlStore();$other=new app\support\FeedbackService($otherStore);
    feedback_db_check($other->detail($id,$admin)['thread']['unread'],'new ticket visible and unread across MySQL connections');
    feedback_db_check($other->create($user,$payload)['thread']['id']===$id,'create receipt persists across connections');
    $reply=['requestId'=>$tag.'_reply','version'=>1,'body'=>'Resolved on MySQL','markProcessed'=>true];
    $other->reply($id,$admin,$reply);
    feedback_db_check($service->detail($id,$user)['thread']['status']==='CONFIRM','processed reply persists authoritative status');
    $snapshot=$store->read();
    try{$service->reply($id,$user,['requestId'=>$tag.'_stale','version'=>1,'body'=>'stale']);throw new RuntimeException('stale reply accepted');}
    catch(app\support\FeedbackException $e){feedback_db_check($e->errorCode==='FEEDBACK_CHANGED','stale MySQL write rejected');}
    feedback_db_check($store->read()===$snapshot,'conflict rolls back the entire MySQL transaction');
    $service->read($id,$user,['version'=>2]);feedback_db_check(!$other->detail($id,$user)['thread']['unread'],'read marker persists across connections');
    $detail=$other->action($id,$user,['requestId'=>$tag.'_resolve','version'=>2,'action'=>'RESOLVE']);
    $item=array_intersect_key($detail['thread'],array_flip(['id','version','organizationVersion']));
    $service->organize($admin,['requestId'=>$tag.'_archive','action'=>'ARCHIVE','items'=>[$item]]);
    feedback_db_check($other->detail($id,$user)['thread']['archivedAt']!==null,'archive preserves user history');
    $restored=$other->action($id,$user,['requestId'=>$tag.'_reopen','version'=>3,'action'=>'REOPEN']);
    feedback_db_check($restored['thread']['status']==='PROCESSING'&&$restored['thread']['archivedAt']===null&&$restored['thread']['organizationVersion']===3,'reopening archived ticket restores current queue');
}finally{$store->update(fn($s)=>$before);}
feedback_db_check($store->read()===$before,'MySQL fixture state restored');
echo "PASSED $passed assertions.\n";
