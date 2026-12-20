<?php
require __DIR__.'/bootstrap.php';
use app\support\{MySqlStore,AnnouncementService,AnnouncementException};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
$passed=0;
function ann_db_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function ann_db_constraint(callable $action,string $label):void{try{$action();}catch(PDOException $e){ann_db_check(in_array((int)($e->errorInfo[1]??0),[1062,1452,3819],true),$label);return;}throw new RuntimeException('Constraint accepted '.$label);}
$pdo=database_connection();$tag='ann_'.bin2hex(random_bytes(8));$pdo->beginTransaction();
try{
    $insert=$pdo->prepare("INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,'validation-only','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$insert->execute([$tag.'@example.test','Announcement fixture']);$owner=$pdo->lastInsertId();
    $ann=$pdo->prepare("INSERT INTO announcements(public_id,author_account_id,title,body,kind,state,audience,reminder,starts_at,created_at,updated_at) VALUES (?,?,'title','body','NORMAL','DRAFT','ALL','ONCE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");$ann->execute([$tag,$owner]);$id=$pdo->lastInsertId();
    ann_db_constraint(fn()=>$ann->execute([$tag,$owner]),'announcement public ID unique');
    ann_db_constraint(fn()=>$ann->execute([$tag.'other',0]),'author must exist');
    ann_db_constraint(fn()=>$pdo->exec("UPDATE announcements SET ends_at=starts_at WHERE id=$id"),'end must follow start');
    ann_db_constraint(fn()=>$pdo->exec("UPDATE announcements SET state='FAKE' WHERE id=$id"),'invalid lifecycle state rejected');
    $pdo->exec("INSERT INTO announcement_recipients VALUES ($id,$owner)");
    ann_db_constraint(fn()=>$pdo->exec("INSERT INTO announcement_recipients VALUES ($id,$owner)"),'recipient unique within announcement');
    $pdo->exec("INSERT INTO announcement_recipient_snapshots(announcement_id,account_id,username,display_name) VALUES ($id,$owner,'saved@example.test','Saved identity')");
    ann_db_constraint(fn()=>$pdo->exec("INSERT INTO announcement_recipient_snapshots(announcement_id,account_id,username,display_name) VALUES ($id,0,'absent@example.test','Not a recipient')"),'display snapshot must reference a real targeted recipient');
    ann_db_constraint(fn()=>$pdo->exec("UPDATE announcement_recipient_snapshots SET membership_status='FAKE' WHERE announcement_id=$id"),'snapshot membership status constrained');
    $pdo->exec("INSERT INTO announcement_reads(announcement_id,account_id,session_acknowledgments) VALUES ($id,$owner,'{}')");
    ann_db_constraint(fn()=>$pdo->exec("UPDATE announcement_reads SET first_shown_at='2026-11-24 02:00:00',last_shown_at='2026-11-24 01:00:00' WHERE announcement_id=$id"),'shown timestamp order enforced');
    $image=$pdo->prepare("INSERT INTO announcement_images(public_id,announcement_id,position,file_name,content_type,byte_size,content_sha256,image_bytes) VALUES (?,?,0,'image.png','image/png',1,UNHEX(?),'x')");$image->execute([$tag,$id,hash('sha256','x')]);
    ann_db_constraint(fn()=>$image->execute([$tag.'other',$id,hash('sha256','x')]),'image position unique');
    ann_db_constraint(fn()=>$pdo->exec("UPDATE announcement_images SET byte_size=5242881 WHERE announcement_id=$id"),'oversized image constraint');
    $pdo->exec("DELETE FROM announcements WHERE id=$id");
    ann_db_check((int)$pdo->query("SELECT (SELECT COUNT(*) FROM announcement_recipients WHERE announcement_id=$id)+(SELECT COUNT(*) FROM announcement_reads WHERE announcement_id=$id)+(SELECT COUNT(*) FROM announcement_images WHERE announcement_id=$id)")->fetchColumn()===0,'delete cascades recipients reads and image bytes');
    ann_db_check((int)$pdo->query("SELECT COUNT(*) FROM announcement_recipient_snapshots WHERE announcement_id=$id")->fetchColumn()===0,'deletion also clears targeted display snapshots');
}finally{$pdo->rollBack();}
$store=new MySqlStore();$before=$store->read();
try{
    $store->update(function($s){$s['announcements']=[];$s['announcementRequests']=[];$s['announcementReads']=[];$s['announcementAudit']=[];return $s;});
    $admin=['kind'=>'admin','id'=>'admin@example.test','roles'=>['SUPER_ADMIN'],'session'=>'admin-db'];$user=['kind'=>'user','id'=>'demo-account','session'=>'user-db'];
    $service=new AnnouncementService($store);$other=new AnnouncementService(new MySqlStore());
    $input=['title'=>'MySQL persistence','body'=>'Exact content 😀','startsAt'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'audience'=>'SELECTED','recipients'=>['user:demo-account']];
    $saved=$service->save($admin,null,$input,$tag);$id=$saved['item']['id'];
    ann_db_check($other->detail($admin,$id,true)['item']['body']===$input['body'],'draft visible across connections');
    ann_db_check($other->save($admin,null,$input,$tag)==$saved,'write receipt survives connection change');
    $live=$other->transition($admin,$id,'publish',['revision'=>1],$tag.'publish');
    ann_db_check($service->detail($user,$id)['item']['active'],'publish and recipient snapshot commit together');
    $service->acknowledge($user,$id,false);$other->acknowledge($user,$id,true);
    $receipt=$service->receipts($admin,$id,[])['items'][0];ann_db_check($receipt['firstShownAt']!==null&&$receipt['readAt']!==null,'shown and read receipts independently persist');
    $unchanged=$store->read();
    try{$service->transition($admin,$id,'withdraw',['revision'=>1],$tag.'stale');throw new RuntimeException('stale accepted');}
    catch(AnnouncementException $e){ann_db_check($e->errorCode==='ANNOUNCEMENT_CHANGED','stale write rejected under transaction');}
    ann_db_check($store->read()===$unchanged,'rejection rolls back content audit and request receipt');
    $result=$other->transition($admin,$id,'delete',['revision'=>2],$tag.'delete');
    ann_db_check($service->listing($user,[])['total']===0&&$service->transition($admin,$id,'delete',['revision'=>2],$tag.'delete')==$result,'deletion and minimal retry receipt persist together');
}finally{$store->update(fn($s)=>$before);}
ann_db_check($store->read()===$before,'validation state restored');echo "PASSED $passed MySQL announcement assertions.\n";
