<?php
require __DIR__.'/bootstrap.php';
use app\support\AdminAuthService;
use app\support\AdminMemberService;
use app\support\AdminAuditLog;
use app\support\JsonStore;

$path=__DIR__.'/../runtime/verification-admin-password-'.bin2hex(random_bytes(8)).'.json';
$initialLogin=getenv('DEMO_ADMIN_LOGIN');$initialPassword=getenv('DEMO_ADMIN_PASSWORD');
putenv('DEMO_ADMIN_LOGIN=password-test@example.test');putenv('DEMO_ADMIN_PASSWORD=Initial_Test_123');
$count=0;
function apcheck(bool $yes,string $message):void {global $count;if(!$yes)throw new RuntimeException('FAIL '.$message);$count++;echo "PASS $message\n";}
function apreject(callable $fn,int $status,string $message):void {try{$fn();}catch(InvalidArgumentException $e){apcheck($status===422,$message);return;}catch(app\support\AccountException $e){apcheck($e->getCode()===$status,$message);return;}throw new RuntimeException('Expected rejection: '.$message);}
try {
 $store=new JsonStore($path);$auth=new AdminAuthService($store);$input=['username'=>'password-test@example.test','password'=>'Initial_Test_123'];
 apreject(fn()=>$auth->login(array_replace($input,['password'=>'wrong-password']),'192.0.2.1'),403,'wrong bootstrap password rejected');
 apcheck(empty($store->read()['adminCredentials']),'failed login does not initialize credentials');
 $one=$auth->login($input,'192.0.2.1');$two=$auth->login($input,'192.0.2.2');
 $state=$store->read();$credential=$state['adminCredentials'][hash('sha256',$input['username'])];
 apcheck(password_verify($input['password'],$credential['passwordHash'])&&!str_contains(json_encode($state),$input['password']),'only a password hash is persisted');
 apcheck(AdminAuthService::session($state,$one['token'])!==null&&AdminAuthService::session($state,$two['token'])!==null,'two independent administrator sessions work');
 $oldSession=$state['adminSessions'][$one['token']];
 apreject(fn()=>$auth->changePassword('missing',['currentPassword'=>'Initial_Test_123','newPassword'=>'Updated_Test_456'],'192.0.2.1'),401,'anonymous change rejected');
 apreject(fn()=>$auth->changePassword($one['token'],['currentPassword'=>'bad-current','newPassword'=>'Updated_Test_456'],'192.0.2.1'),422,'wrong current password rejected');
 apcheck($store->read()['adminCredentials'][hash('sha256',$input['username'])]===$credential,'wrong current password leaves credential unchanged');
 foreach(['short','Initial_Test_123',str_repeat('密',25),[],null,"bad\0password"] as $i=>$bad)apreject(fn()=>$auth->changePassword($one['token'],['currentPassword'=>'Initial_Test_123','newPassword'=>$bad],'192.0.2.1'),422,'invalid password case '.$i.' rejected');
 apreject(fn()=>$auth->changePassword($one['token'],['currentPassword'=>'Initial_Test_123','newPassword'=>'Updated_Test_456','login'=>'someone-else'],'192.0.2.1'),422,'cannot choose another administrator');
 apcheck(count($store->read()['adminSessions'])===2,'validation failures keep both sessions');
 $store->update(function($s){$s['sessions']['business-fixture']=['login'=>'business@example.test'];$s['accountingSessions']['guest-fixture']=['login'=>'guest'];$s['adminSessions']['other-admin']=['login'=>'other@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+1000];return $s;});
 $result=$auth->changePassword($one['token'],['currentPassword'=>'Initial_Test_123','newPassword'=>'Updated_Test_456'],'192.0.2.8');
 $state=$store->read();
 apcheck($result===['changed'=>true,'reauthenticationRequired'=>true],'success returns explicit reauthentication result');
 apcheck(AdminAuthService::session($state,$one['token'])===null&&AdminAuthService::session($state,$two['token'])===null,'change revokes every session of this administrator');
 apcheck(isset($state['adminSessions']['other-admin'],$state['sessions']['business-fixture'],$state['accountingSessions']['guest-fixture']),'other administrators business sessions and guest sessions are preserved');
 apcheck($state['adminCredentials'][hash('sha256',$input['username'])]['version']===2,'credential version increments once');
 apreject(fn()=>$auth->changePassword($two['token'],['currentPassword'=>'Initial_Test_123','newPassword'=>'Racing_Test_789'],'192.0.2.2'),401,'second old-session mutation cannot overwrite the new password');
 apreject(fn()=>$auth->login($input,'192.0.2.1'),403,'old password cannot log in');
 $other=new AdminAuthService(new JsonStore($path));$fresh=$other->login(array_replace($input,['password'=>'Updated_Test_456']),'192.0.2.3');
 apcheck(AdminAuthService::session($store->read(),$fresh['token'])!==null,'new service instance reads persistent new password');
 putenv('DEMO_ADMIN_PASSWORD=Env_Reset_Attempt_123');
 apreject(fn()=>$other->login(array_replace($input,['password'=>'Env_Reset_Attempt_123']),'192.0.2.4'),403,'environment change cannot reset a persisted password');
 $other->login(array_replace($input,['password'=>'Updated_Test_456']),'192.0.2.4');
 apcheck(true,'saved password remains usable after environment change');
 $store->update(function($s)use($oldSession,$one){$s['adminSessions'][$one['token']]=$oldSession;return $s;});
 apcheck(AdminAuthService::session($store->read(),$one['token'])===null,'stale credential version is rejected even if an old row reappears');
 apreject(fn()=>(new AdminMemberService($store))->me($one['token']),401,'member service shares version validation');
 $audit=(new AdminAuditLog($store))->read(['actionCode'=>'ADMIN_PASSWORD_CHANGED']);
 apcheck($audit['total']===1&&$audit['items'][0]['targetType']==='ADMIN'&&$audit['items'][0]['ipAddress']==='192.0.2.8','one safe administrator event is visible in audit');
 $auditJson=json_encode($audit);apcheck(!str_contains($auditJson,'passwordHash')&&!str_contains($auditJson,'Initial_Test')&&!str_contains($auditJson,'Updated_Test')&&!str_contains($auditJson,'$2y$'),'response and audit expose no credential material');
 $limit=max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6));
 for($i=0;$i<$limit;$i++)apreject(fn()=>$auth->changePassword($fresh['token'],['currentPassword'=>'wrong-password','newPassword'=>'Another_Test_123'],'192.0.2.9'),422,'failed current-password attempt '.($i+1));
 apreject(fn()=>$auth->changePassword($fresh['token'],['currentPassword'=>'Updated_Test_456','newPassword'=>'Another_Test_123'],'192.0.2.9'),429,'repeated current-password failures are throttled');
 apcheck(AdminAuthService::session($store->read(),$fresh['token'])!==null,'throttle does not revoke valid sessions');
 $auth->changePassword($fresh['token'],['currentPassword'=>'Updated_Test_456','newPassword'=>'😀😀😀'],'192.0.2.10');
 apcheck(isset($auth->login(array_replace($input,['password'=>'😀😀😀']),'192.0.2.10')['token']),'UTF-16 minimum length matches source client while byte limit remains enforced');
 echo "PASSED $count assertions\n";
} finally {
 putenv($initialLogin===false?'DEMO_ADMIN_LOGIN':'DEMO_ADMIN_LOGIN='.$initialLogin);putenv($initialPassword===false?'DEMO_ADMIN_PASSWORD':'DEMO_ADMIN_PASSWORD='.$initialPassword);
 if(is_file($path))unlink($path);
}
