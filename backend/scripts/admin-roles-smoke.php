<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminRoleService,AdminAuthService,AuthService,AdminMemberService,AccountDirectory,AccountException,BusinessAccess,AdminIdentity};
$path=sys_get_temp_dir().'/dfh-roles-'.bin2hex(random_bytes(8)).'.json';$count=0;
function archeck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
function arreject(callable $fn,int $status,string $label):void{try{$fn();throw new RuntimeException('Accepted '.$label);}catch(AccountException $e){archeck($e->getCode()===$status,$label);}catch(InvalidArgumentException $e){archeck($status===422,$label);}}
function artoken(array $result,string $name):string{foreach($result['headers']['Set-Cookie']??[] as $cookie)if(str_starts_with($cookie,$name.'='))return explode(';',substr($cookie,strlen($name)+1))[0];throw new RuntimeException('Missing session cookie');}
function arbusiness(AuthService $auth,string $login,string $password):array{$gate=$auth->access('local-demo-gate','192.0.2.11');return $auth->login(['username'=>$login,'password'=>$password],artoken($gate,'dfh_gate'),'','192.0.2.11','role-smoke');}
putenv('DEMO_ADMIN_LOGIN=roles-root@example.test');putenv('DEMO_ADMIN_PASSWORD=RoleRoot_12345');putenv('DEMO_ACCESS_CODE=local-demo-gate');
try{
 $store=new JsonStore($path);$auth=new AdminAuthService($store);$business=new AuthService($store);$roles=new AdminRoleService($store);
 $root=$auth->login(['username'=>'roles-root@example.test','password'=>'RoleRoot_12345'],'192.0.2.1')['token'];$original=$store->read();
 arreject(fn()=>$roles->listing('missing'),401,'anonymous listing rejected');
 $input=['username'=>'role_one','displayName'=>'管理员甲','password'=>'RoleInit_12345','permissions'=>['ADMIN_MEMBERS','BUSINESS_DATA_CENTER']];
 foreach([['username'=>'a'],['username'=>'bad@example.test'],['displayName'=>''],['permissions'=>['SUPER_ADMIN']],['permissions'=>['ADMIN_MEMBERS','ADMIN_MEMBERS']],['password'=>'short'],['password'=>str_repeat('密',25)],['roles'=>['SUPER_ADMIN']]] as $i=>$bad)arreject(fn()=>$roles->mutate($root,null,'create',array_replace($input,$bad),'invalid-role-'.$i,'192.0.2.1'),422,'invalid create '.$i.' rejected');
 archeck($store->read()===$original,'validation failures preserve entire state');
 $created=$roles->mutate($root,null,'create',$input,'create-role-one','192.0.2.1');$id=$created['userId'];
 archeck($created['revision']===1&&$created['status']==='ENABLED'&&$created['permissions']===$input['permissions'],'created DTO matches source fields and revision');
 archeck(!str_contains(json_encode($store->read()),$input['password']),'state and receipt never persist cleartext password');
 $committed=$store->read();archeck($roles->mutate($root,null,'create',$input,'create-role-one','192.0.2.1')===$created&&$store->read()===$committed,'lost-response retry returns exact receipt without duplicate account or audit');
 arreject(fn()=>$roles->mutate($root,null,'create',array_replace($input,['password'=>'Different_12345']),'create-role-one','192.0.2.1'),409,'same request key cannot change password');
 arreject(fn()=>$roles->mutate($root,null,'create',array_replace($input,['username'=>'ROLE_ONE']),'create-duplicate','192.0.2.1'),409,'case-folded duplicate username rejected');
 $other=$roles->mutate($root,null,'create',array_replace($input,['username'=>'role_two','displayName'=>'管理员乙']),'create-role-two','192.0.2.1');
 archeck(count($roles->listing($root))===2,'listing excludes protected root administrator');
 $cred=$store->read()['adminCredentials'][hash('sha256','role_one')];$identity=AccountDirectory::find($store->read(),$id);
 archeck($identity['adminCredentialId']===$id&&$cred['businessAccountId']===$id&&$identity['passwordHash']===$cred['passwordHash'],'explicit business root shares hashed credential');
 $one=$auth->login(['username'=>'role_one','password'=>$input['password']],'192.0.2.2')['token'];
 arreject(fn()=>$roles->listing($one),403,'ordinary administrator cannot read roles');
 arreject(fn()=>$roles->mutate($one,null,'create',$input,'create-forbidden','192.0.2.2'),403,'ordinary administrator cannot create roles');
 $logged=arbusiness($business,'role_one',$input['password']);archeck($logged['status']===200,'new administrator can log into business system');$businessToken=artoken($logged,'dfh_session');
 $account=AuthService::account($business->session($businessToken));BusinessAccess::assertAllowed($account,'/data-center/snapshot','GET');archeck(true,'granted business module authorized');
 arreject(fn()=>BusinessAccess::assertAllowed($account,'/bets/manual','POST'),403,'ungranted business module denied');
 $store->update(function($s)use($id,$other){foreach([['child-a',$id],['grandchild-a','child-a'],['child-b',$other['userId']]] as [$child,$parent])AccountDirectory::save($s,['id'=>$child,'login'=>$child.'@example.test','displayName'=>$child,'parentId'=>$parent,'depth'=>1,'status'=>'ACTIVE','version'=>1,'revision'=>1,'roles'=>['BOSS'],'permissions'=>[],'passwordHash'=>password_hash('ChildTest_12345',PASSWORD_BCRYPT),'expiresAt'=>null]);return $s;});
 $members=new AdminMemberService($store);$visible=array_column($members->listing($one),'userId');sort($visible);
 archeck($visible===['child-a','grandchild-a'],'member scope follows current descendants and excludes other administrator tree');
 archeck(!in_array($id,array_column($members->listing($root),'userId'),true),'role business roots cannot be edited through member management');
 $update=['displayName'=>'管理员甲新版','status'=>'ENABLED','permissions'=>['ADMIN_MEMBERS','BUSINESS_SALESPERSONS'],'expectedRevision'=>1];
 $updated=$roles->mutate($root,$id,'update',$update,'update-role-one','192.0.2.1');
 archeck($updated['revision']===2&&AdminAuthService::session($store->read(),$one)===null&&$business->session($businessToken)===null,'permission update increments revision and revokes both login systems');
 archeck(AccountDirectory::find($store->read(),$id)['displayName']===$update['displayName'],'linked display name updated');
 arreject(fn()=>$roles->mutate($root,$id,'update',$update,'stale-role-update','192.0.2.1'),409,'stale writer rejected');
 $current=$store->read();$same=$roles->mutate($root,$id,'update',array_replace($update,['expectedRevision'=>2]),'same-role-update','192.0.2.1');
 archeck($same['revision']===2&&count($store->read()['adminAudit'])===count($current['adminAudit']),'same configuration does not invalidate sessions or audit twice');
 $one=$auth->login(['username'=>'role_one','password'=>$input['password']],'192.0.2.2')['token'];$businessToken=artoken(arbusiness($business,'role_one',$input['password']),'dfh_session');
 $reset=$roles->mutate($root,$id,'password',['newPassword'=>'RoleReset_12345','expectedRevision'=>2],'reset-role-one','192.0.2.1');
 archeck($reset['revision']===3&&AdminAuthService::session($store->read(),$one)===null&&$business->session($businessToken)===null,'reset revokes all linked sessions');
 arreject(fn()=>$auth->login(['username'=>'role_one','password'=>$input['password']],'192.0.2.2'),403,'old administrator password rejected');
 archeck(arbusiness($business,'role_one',$input['password'])['status']===401,'old business password rejected');
 $one=$auth->login(['username'=>'role_one','password'=>'RoleReset_12345'],'192.0.2.2')['token'];$businessToken=artoken(arbusiness($business,'role_one','RoleReset_12345'),'dfh_session');
 $auth->changePassword($one,['currentPassword'=>'RoleReset_12345','newPassword'=>'RoleSelf_12345'],'192.0.2.2');
 archeck($business->session($businessToken)===null&&arbusiness($business,'role_one','RoleSelf_12345')['status']===200,'administrator self-password update reaches business login');
 $one=$auth->login(['username'=>'role_one','password'=>'RoleSelf_12345'],'192.0.2.2')['token'];$businessToken=artoken(arbusiness($business,'role_one','RoleSelf_12345'),'dfh_session');
 archeck($business->changePassword($businessToken,['currentPassword'=>'RoleSelf_12345','newPassword'=>'RoleBusiness_12345'],'192.0.2.2')['status']===200,'business password change succeeds');
 archeck(AdminAuthService::session($store->read(),$one)===null,'business password update revokes administrator session');
 $one=$auth->login(['username'=>'role_one','password'=>'RoleBusiness_12345'],'192.0.2.2')['token'];
 $revision=$roles->listing($root)[0]['revision'];
 $disabled=$roles->mutate($root,$id,'update',array_replace($update,['status'=>'DISABLED','expectedRevision'=>$revision]),'disable-role-one','192.0.2.1');
 archeck(AdminAuthService::session($store->read(),$one)===null&&AccountDirectory::find($store->read(),$id)['status']==='DISABLED','disabled role invalidates administrator and business identity');
 arreject(fn()=>$auth->login(['username'=>'role_one','password'=>'RoleBusiness_12345'],'192.0.2.2'),403,'disabled admin cannot log in');
 archeck(arbusiness($business,'role_one','RoleBusiness_12345')['status']===401,'disabled business identity cannot log in');
 arreject(fn()=>$roles->mutate($root,'admin:roles-root@example.test','update',$update,'root-protected','192.0.2.1'),403,'protected super administrator cannot be edited');
 $roles->mutate($root,$id,'update',array_replace($update,['expectedRevision'=>$disabled['revision']]),'enable-role-one','192.0.2.1');
 archeck((new AdminAuthService(new JsonStore($path)))->login(['username'=>'role_one','password'=>'RoleBusiness_12345'],'192.0.2.3')['token']!=='','new store instance reads re-enabled persisted credential');
 $final=$store->read();foreach(['orders','salespersons','payments','feedback','members','walletReceipts','adminCredentials'] as $key)if($key!=='adminCredentials')archeck(($final[$key]??null)===($original[$key]??null),'preserves existing '.$key);
 archeck($final['adminCredentials'][hash('sha256','roles-root@example.test')]===$original['adminCredentials'][hash('sha256','roles-root@example.test')],'protected root credential unchanged');
 archeck(!str_contains(json_encode($final['adminAudit']),'passwordHash')&&!str_contains(json_encode($final['adminRoleReceipts']),'RoleReset_12345'),'audit and idempotency records contain no password or password hash fields');
 echo "PASSED $count administrator role assertions\n";
}finally{if(is_file($path))unlink($path);}
