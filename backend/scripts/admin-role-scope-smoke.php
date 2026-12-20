<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminRoleService,AdminAuthService,AdminScopedReadStore,AdminFinance,AdminModuleSnapshot,AdminIssueOverview,AdminMemberService,InvitationService,AccountDirectory,AccountException};
$path=sys_get_temp_dir().'/dfh-role-scope-'.bin2hex(random_bytes(8)).'.json';$count=0;
function scopeCheck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
putenv('DEMO_ADMIN_LOGIN=scope-root@example.test');putenv('DEMO_ADMIN_PASSWORD=ScopeRoot_12345');
try{
 $store=new JsonStore($path);$auth=new AdminAuthService($store);$roles=new AdminRoleService($store);
 $root=$auth->login(['username'=>'scope-root@example.test','password'=>'ScopeRoot_12345'],'192.0.2.1')['token'];
 $permissions=['ADMIN_OVERVIEW','ADMIN_MEMBERS','ADMIN_DATA_CENTER','ADMIN_INVITES','ADMIN_PAYMENTS','ADMIN_ISSUES','ADMIN_AUDIT'];
 $a=$roles->mutate($root,null,'create',['username'=>'scope_one','displayName'=>'范围甲','password'=>'ScopeRole_12345','permissions'=>$permissions],'scope-role-one','192.0.2.1')['userId'];
 $b=$roles->mutate($root,null,'create',['username'=>'scope_two','displayName'=>'范围乙','password'=>'ScopeRole_12345','permissions'=>$permissions],'scope-role-two','192.0.2.1')['userId'];
 $token=$auth->login(['username'=>'scope_one','password'=>'ScopeRole_12345'],'192.0.2.2')['token'];
 $store->update(function($s)use($a,$b){
  foreach([['scope-child-a',$a],['scope-grandchild-a','scope-child-a'],['scope-child-b',$b]]as[$id,$parent])AccountDirectory::save($s,['id'=>$id,'login'=>$id.'@example.test','displayName'=>$id,'parentId'=>$parent,'status'=>'ACTIVE','depth'=>1,'version'=>1,'revision'=>1,'roles'=>['BOSS'],'permissions'=>[],'expiresAt'=>null]);
  $s['orders']=[['id'=>'platform-order','status'=>'OPEN','lotteryCode'=>'MACAU']];
  foreach([$a,'scope-child-a','scope-grandchild-a',$b,'scope-child-b']as$id){
   $s['accountBusiness'][$id]['orders']=[['id'=>$id.'-order','status'=>'OPEN','lotteryCode'=>'MACAU']];
   $s['members'][]=['id'=>$id,'login'=>$id,'displayName'=>$id,'status'=>'ACTIVE','createdAt'=>'2026-01-01'];
   $s['payments'][]=['id'=>$id.'-payment','memberId'=>$id,'memberLogin'=>$id,'createdAt'=>'2026-01-01T00:00:00Z','status'=>'POSTED','transactionType'=>'RECHARGE','amountCents'=>100,'channel'=>'MANUAL'];
  }
  $s['adminAudit'][]=['id'=>'own-event','actor'=>'scope_one','action'=>'STATUS_ACTIVE'];$s['adminAudit'][]=['id'=>'foreign-event','actor'=>'scope_two','action'=>'STATUS_ACTIVE'];return $s;
 });
 $original=$store->read();$projected=new AdminScopedReadStore($store,$token,'ADMIN_DATA_CENTER');$s=$projected->read();
 $expected=[$a,'scope-child-a','scope-grandchild-a'];sort($expected);$actual=array_keys(AccountDirectory::all($s));sort($actual);scopeCheck($actual===$expected,'directory contains only root and current descendants');
 $snapshot=(new AdminModuleSnapshot($projected))->read('data-center');$summary=array_column($snapshot['summary'],'value','key');
 scopeCheck($summary['visibleAccounts']===3&&$summary['orderCount']===3,'three real nonempty buckets counted once each');
 scopeCheck(array_sum(array_column($snapshot['rows'],'orderCount'))===3,'table count equals summary without root duplicate');
 scopeCheck(!str_contains(json_encode($snapshot),$b)&&!str_contains(json_encode($snapshot),'platform-order'),'data center omits unrelated roots and platform orders');
 $finance=new AdminFinance(new AdminScopedReadStore($store,$token,'ADMIN_PAYMENTS'));$payments=$finance->payments([]);
 scopeCheck($payments['total']===3&&$payments['grossAmount']==='3.00','nonempty ledger filters payments and aggregate totals');
 $ids=array_column($payments['items'],'memberId');sort($ids);scopeCheck($ids===$expected,'ledger rows belong only to current organization');
 $dashboard=(new AdminFinance(new AdminScopedReadStore($store,$token,'ADMIN_OVERVIEW')))->dashboard();scopeCheck($dashboard['memberCount']===3&&$dashboard['paymentCount']===3,'overview uses same filtered membership and ledger');
 $issues=(new AdminIssueOverview(new AdminScopedReadStore($store,$token,'ADMIN_ISSUES')))->read();scopeCheck(array_sum(array_column($issues['markets'],'orderCount'))===3,'issue counts exclude unrelated orders and root duplicates');
 $audit=(new AdminScopedReadStore($store,$token,'ADMIN_AUDIT'))->read()['adminAudit'];scopeCheck(array_column($audit,'id')===['own-event'],'audit projection cannot expose other actors');
 $invites=new InvitationService(new AdminScopedReadStore($store,$token,'ADMIN_INVITES'));$list=$invites->adminList([]);$ids=array_column($list['items'],'id');sort($ids);
 scopeCheck($ids===['scope-child-a','scope-grandchild-a'],'invites include descendants but omit protected role root');
 scopeCheck($store->read()===$original,'all scoped reads preserve complete root state');
 try{(new InvitationService($store))->adminStatus('scope_one','scope-child-b',['status'=>'DISABLED','revision'=>1],$token);throw new RuntimeException('accepted cross-org write');}catch(AccountException $e){scopeCheck($e->getCode()===403&&$store->read()===$original,'cross-org invite write denied without mutation');}
 (new InvitationService($store))->adminStatus('scope_one','scope-child-a',['status'=>'DISABLED','revision'=>1],$token);
 scopeCheck(AccountDirectory::find($store->read(),'scope-child-a')['status']==='DISABLED'&&AccountDirectory::find($store->read(),'scope-child-b')['status']==='ACTIVE','authorized write affects only selected descendant');
 $store->update(function($s)use($b){$row=AccountDirectory::find($s,'scope-grandchild-a');$row['parentId']=$b;AccountDirectory::save($s,$row);return $s;});
 scopeCheck((new AdminModuleSnapshot($projected))->read('data-center')['summary'][1]['value']===2,'moving a descendant changes read scope immediately');
 scopeCheck(count((new AdminMemberService($store))->listing($token))===1,'member management follows updated organization');
 try{(new AdminScopedReadStore($store,$token,'ADMIN_PLANS'))->read();throw new RuntimeException('accepted ungranted read');}catch(AccountException $e){scopeCheck($e->getCode()===403,'ungranted permission cannot read through scoped adapter');}
 $resolver=new ReflectionMethod(app\support\AdminDomainService::class,'resolve');$resolved=$resolver->invoke(null,'localhost',hrtime(true)/1e9+2.5);scopeCheck(is_array($resolved),'bounded native DNS subprocess completes for loopback hostname');
 echo "PASSED $count organization scope assertions\n";
}finally{if(is_file($path))unlink($path);}
