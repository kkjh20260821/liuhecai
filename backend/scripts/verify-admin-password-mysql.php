<?php
require __DIR__.'/bootstrap.php';
use app\support\{AdminAuthService,AccountException,MySqlStore};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!preg_match('/^dafuhao_admin_password_[A-Za-z0-9_]+_validation$/D',getenv('DB_NAME')?:''))throw new RuntimeException('Use a dedicated local33307 dafuhao_admin_password_*_validation database');
putenv('DEMO_ADMIN_LOGIN=mysql-password@example.test');putenv('DEMO_ADMIN_PASSWORD=Sql_Initial_123');
$input=['username'=>'mysql-password@example.test','password'=>'Sql_Initial_123'];
if(($argv[1]??'')==='--fresh'){
 $auth=new AdminAuthService(new MySqlStore());
 $result=$auth->login(array_replace($input,['password'=>'Sql_Updated_456']),'192.0.2.5');
 if(!isset($result['token']))throw new RuntimeException('Fresh login failed');
 echo 'FRESH_ADMIN_PASSWORD_OK';return;
}
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Requires a newly migrated empty database; existing data is never reset');
$count=0;function sql_password_check(bool $ok,string $label):void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
$store=new MySqlStore();$auth=new AdminAuthService($store);$one=$auth->login($input,'192.0.2.1');$two=$auth->login($input,'192.0.2.2');
$other=new MySqlStore();$before=$store->read();$key=hash('sha256',$input['username']);
sql_password_check(password_verify($input['password'],$other->read()['adminCredentials'][$key]['passwordHash']),'independent SQL connection reads saved password hash');
sql_password_check(AdminAuthService::session($other->read(),$two['token'])!==null,'independent SQL connection sees both administrator sessions');
$pdo->exec("CREATE TRIGGER admin_password_test_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='admin-password-test-rejection'");
try{
 try{$auth->changePassword($one['token'],['currentPassword'=>'Sql_Initial_123','newPassword'=>'Sql_Updated_456'],'192.0.2.1');throw new RuntimeException('Expected SQL rejection');}
 catch(PDOException $e){sql_password_check(str_contains($e->getMessage(),'admin-password-test-rejection'),'actual SQL state write failure reached transaction rollback');}
 sql_password_check($other->read()===$before,'failed commit preserves password sessions attempts and audit together');
}finally{$pdo->exec('DROP TRIGGER admin_password_test_reject');}
$result=$auth->changePassword($one['token'],['currentPassword'=>'Sql_Initial_123','newPassword'=>'Sql_Updated_456'],'192.0.2.1');$after=$other->read();
sql_password_check($result['changed']&&password_verify('Sql_Updated_456',$after['adminCredentials'][$key]['passwordHash']),'new password commits and is visible across SQL connections');
sql_password_check(AdminAuthService::session($after,$one['token'])===null&&AdminAuthService::session($after,$two['token'])===null,'same commit revokes both sessions');
sql_password_check(count($after['adminAudit'])===1&&$after['adminAudit'][0]['action']==='ADMIN_PASSWORD_CHANGED','same commit records one password-free audit event');
$mutable=array_flip(['adminCredentials','adminSessions','adminAuthAttempts','adminAudit']);
sql_password_check(array_diff_key($after,$mutable)===array_diff_key($before,$mutable),'all business and financial root state is unchanged');
try{(new AdminAuthService($other))->login($input,'192.0.2.3');throw new RuntimeException('Old password accepted');}catch(AccountException $e){sql_password_check($e->getCode()===403,'old password denied on independent connection');}
$proc=proc_open([PHP_BINARY,__FILE__,'--fresh'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));
if(!is_resource($proc))throw new RuntimeException('Cannot start fresh process');
fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
sql_password_check($exit===0&&$stdout==='FRESH_ADMIN_PASSWORD_OK'&&$stderr==='','fresh PHP process authenticates using persisted new password');
sql_password_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='admin_password_test_reject'")->fetchColumn()===0,'failure injection trigger removed');
echo "PASSED $count admin password MySQL assertions\n";
