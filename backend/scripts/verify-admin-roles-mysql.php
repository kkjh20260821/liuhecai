<?php
require __DIR__.'/bootstrap.php';
use app\support\{MySqlStore,AdminRoleService,AdminAuthService,AdminDomainService,AccountDirectory};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!preg_match('/^dafuhao_roles_[A-Za-z0-9_]+_validation$/D',getenv('DB_NAME')?:''))throw new RuntimeException('Dedicated local33307 role validation database required');
if(($argv[1]??'')==='--fresh'){$store=new MySqlStore();$auth=new AdminAuthService($store);$r=$auth->login(['username'=>'sql_role_one','password'=>'RoleSqlUpdated_123'],'192.0.2.5');if(!AdminAuthService::session($store->read(),$r['token']))throw new RuntimeException('Missing fresh session');echo 'FRESH_ROLE_OK';return;}
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Newly migrated empty app_state required');
$count=0;function armcheck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
putenv('DEMO_ADMIN_LOGIN=sql-root@example.test');putenv('DEMO_ADMIN_PASSWORD=RoleSqlRoot_123');
$store=new MySqlStore();$other=new MySqlStore();$root=(new AdminAuthService($store))->login(['username'=>'sql-root@example.test','password'=>'RoleSqlRoot_123'],'192.0.2.1')['token'];$roles=new AdminRoleService($store);
$input=['username'=>'sql_role_one','displayName'=>'SQL角色','password'=>'RoleSqlInitial_123','permissions'=>['ADMIN_MEMBERS','BUSINESS_DATA_CENTER']];
$before=$store->read();$accounts=(int)$pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
$pdo->exec("CREATE TRIGGER roles_test_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='roles-test-rejection'");
try{try{$roles->mutate($root,null,'create',$input,'sql-create-role','192.0.2.1');throw new RuntimeException('Expected SQL rejection');}catch(PDOException $e){armcheck(str_contains($e->getMessage(),'roles-test-rejection'),'actual app_state write fails after account projection');}
 armcheck($other->read()===$before,'failed create preserves credentials audit receipts and business state');armcheck((int)$pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn()===$accounts,'failed create rolls back normalized account mirror');
}finally{$pdo->exec('DROP TRIGGER roles_test_reject');}
$created=$roles->mutate($root,null,'create',$input,'sql-create-role','192.0.2.1');$id=$created['userId'];
armcheck((new AdminRoleService($other))->listing($root)===$roles->listing($root),'independent connection sees new role');
$q=$pdo->prepare('SELECT a.status,a.password_hash FROM accounts a JOIN runtime_account_links l ON l.account_id=a.id WHERE l.public_id=?');$q->execute([$id]);$row=$q->fetch();armcheck($row&&password_verify($input['password'],$row['password_hash']),'normalized linked account stores working hash');
$committed=$store->read();$replay=(new AdminRoleService($other))->mutate($root,null,'create',$input,'sql-create-role','192.0.2.1');ksort($replay);$expected=$created;ksort($expected);armcheck($replay===$expected&&$store->read()===$committed,'cross-connection replay creates no duplicate (JSON object key order ignored)');
$session=(new AdminAuthService($other))->login(['username'=>'sql_role_one','password'=>$input['password']],'192.0.2.2')['token'];$before=$store->read();
$pdo->exec("CREATE TRIGGER roles_test_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='roles-test-rejection'");
try{try{$roles->mutate($root,$id,'password',['newPassword'=>'RoleSqlUpdated_123','expectedRevision'=>1],'sql-reset-role','192.0.2.1');throw new RuntimeException('Expected SQL rejection');}catch(PDOException $e){armcheck(str_contains($e->getMessage(),'roles-test-rejection'),'actual reset SQL failure reached');}
 armcheck($other->read()===$before&&AdminAuthService::session($before,$session)!==null,'failed reset preserves old sessions and credential');$q->execute([$id]);armcheck(password_verify($input['password'],$q->fetch()['password_hash']),'failed reset rolls back normalized password');
}finally{$pdo->exec('DROP TRIGGER roles_test_reject');}
$roles->mutate($root,$id,'password',['newPassword'=>'RoleSqlUpdated_123','expectedRevision'=>1],'sql-reset-role','192.0.2.1');$q->execute([$id]);armcheck(password_verify('RoleSqlUpdated_123',$q->fetch()['password_hash'])&&AdminAuthService::session($other->read(),$session)===null,'reset updates normalized password and revokes session together');
$domain=(new AdminDomainService($store))->save($root,$id,['hostname'=>'sql-role.example.test','failureRedirectUrl'=>'https://example.test/','expectedRevision'=>0],'192.0.2.1');armcheck($other->read()['adminDomains'][$id]['revision']===$domain['revision'],'domain persists across SQL connections');
$proc=proc_open([PHP_BINARY,__FILE__,'--fresh'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);armcheck($exit===0&&$out==='FRESH_ROLE_OK'&&$err==='','fresh PHP process logs in with updated managed credential');
armcheck((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='roles_test_reject'")->fetchColumn()===0,'failure injection trigger removed');
echo "PASSED $count administrator role MySQL assertions\n";
