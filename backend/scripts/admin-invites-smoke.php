<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminInviteService,AdminAuthService,AdminRoleService,AuthService,AccountDirectory,AccountException,MembershipEntitlements,AdminPlanService,MembershipCatalog,AdminMemberService};
if(($argv[1]??'')==='--compete'){
 $path=$argv[2];if(!str_starts_with(basename($path),'dfh-admin-invites-'))throw new RuntimeException('Isolated fixture required');$store=new JsonStore($path);$token=array_key_first($store->read()['adminSessions']);$service=new AdminInviteService($store);$list=$service->listing($token);
 try{$service->mutate($token,null,'create',['account'=>$argv[3],'name'=>'并发名额','password'=>'InviteTest_12345','confirmPassword'=>'InviteTest_12345','rewardRate'=>0,'planCode'=>'TRIAL','catalogVersion'=>$list['catalogVersion'],'planRevision'=>$list['trialPlan']['revision']],'race-'.hash('sha256',$argv[3]),'192.0.2.5');echo 'CREATED';}catch(AccountException $e){echo $e->errorCode;}return;
}
$path=sys_get_temp_dir().'/dfh-admin-invites-'.bin2hex(random_bytes(8)).'.json';$count=0;
function aicheck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
function aireject(callable $fn,int $status,string $label):void{try{$fn();throw new RuntimeException('Accepted '.$label);}catch(AccountException $e){aicheck($e->getCode()===$status,$label);}catch(InvalidArgumentException $e){aicheck($status===422,$label);}}
function aitoken(array $r,string $name):string{foreach($r['headers']['Set-Cookie']??[]as$c)if(str_starts_with($c,$name.'='))return explode(';',substr($c,strlen($name)+1))[0];throw new RuntimeException('Missing cookie');}
putenv('DEMO_ADMIN_LOGIN=invite-root@example.test');putenv('DEMO_ADMIN_PASSWORD=InviteRoot_12345');putenv('DEMO_ACCESS_CODE=local-demo-gate');putenv('ADMIN_TRIAL_INVITE_LIMIT=5');
try{
 $store=new JsonStore($path);$auth=new AdminAuthService($store);$service=new AdminInviteService($store);$token=$auth->login(['username'=>'invite-root@example.test','password'=>'InviteRoot_12345'],'192.0.2.1')['token'];$original=$store->read();
 $list=$service->listing($token);aicheck($list['invitedCount']===0&&$list['remainingInviteCount']===5&&$list['trialPlan']['durationDays']===3,'clean administrator sees actual trial catalog and five slots');
 $generated=$service->generated($token);aicheck(preg_match('/^cc\d{3,20}@qq\.com$/D',$generated['account'])===1,'generated candidate has editable source shape');aicheck($store->read()===$original,'all invitation reads including generation do not persist an owner or reservation');
 putenv('ADMIN_TRIAL_INVITE_LIMIT=0');aicheck($service->listing($token)['remainingInviteCount']===0,'explicit zero environment limit is honored');putenv('ADMIN_TRIAL_INVITE_LIMIT=5');
 aireject(fn()=>$service->listing('missing'),401,'anonymous listing denied');
 $input=['account'=>'cc800000001@qq.com','name'=>'试用代理甲','password'=>'InviteTest_12345','confirmPassword'=>'InviteTest_12345','rewardRate'=>20,'planCode'=>'TRIAL','catalogVersion'=>$list['catalogVersion'],'planRevision'=>$list['trialPlan']['revision']];
 foreach([['account'=>'cc12@qq.com'],['account'=>'notemail'],['name'=>''],['password'=>'短密码','confirmPassword'=>'短密码'],['password'=>str_repeat('密',25),'confirmPassword'=>str_repeat('密',25)],['confirmPassword'=>'wrong'],['planCode'=>'BASIC'],['rewardRate'=>101],['rewardRate'=>true],['ownerId'=>'demo-account'],['planRevision'=>'1']]as$i=>$bad)aireject(fn()=>$service->mutate($token,null,'create',array_replace($input,$bad),'bad-invite-'.$i,'192.0.2.1'),422,'invalid create '.$i.' rejected');
 aireject(fn()=>$service->mutate($token,null,'create',$input,'','192.0.2.1'),422,'missing idempotency key denied');aicheck($store->read()===$original,'all failed input checks preserve root state');
 $created=$service->mutate($token,null,'create',$input,'create-invite-one','192.0.2.1');$id=$created['id'];$state=$store->read();$row=AccountDirectory::find($state,$id);$owner=AccountDirectory::find($state,$row['parentId']);
 aicheck($created['version']==='TRIAL'&&$created['revision']===1&&$created['rewardRate']===20.0,'created DTO represents trial identity');
 aicheck($owner['internalAdminOwner']&&$owner['status']==='DISABLED'&&$owner['id']!==AccountDirectory::primary($state)['id'],'super invitation gets separate non-login parent');
 aicheck($state['adminCredentials']===$original['adminCredentials'],'super credential remains independent and unchanged');
 aicheck($service->listing($token)['remainingInviteCount']===4,'successful create consumes exactly one slot');
 foreach(['walletBalances','walletLedger','membershipPurchases','membershipPurchaseReceipts','payments','orders','salespersons']as$key)aicheck(($state[$key]??null)===($original[$key]??null),'free trial preserves '.$key);
 aicheck(!str_contains(json_encode($state),'InviteTest_12345'),'no cleartext password in state, receipts or audit');
 $effective=MembershipEntitlements::resolve($state,$id);aicheck($effective['mode']==='BOUND'&&$effective['rankingLimit']===$list['trialPlan']['rankingLimit']&&$effective['permissions']===$list['trialPlan']['permissions'],'trial has a real immutable entitlement binding');
 aicheck(strtotime($row['expiresAt'])-strtotime($row['createdAt'])===3*86400,'expiry comes from current catalog duration');
 $replay=$service->mutate($token,null,'create',$input,'create-invite-one','192.0.2.1');aicheck(json_encode($replay)===json_encode($created)&&$store->read()===$state,'lost create response replays without duplicate quota, identity or audit');
 aireject(fn()=>$service->mutate($token,null,'create',array_replace($input,['password'=>'Another_12345','confirmPassword'=>'Another_12345']),'create-invite-one','192.0.2.1'),409,'same request cannot change password');
 aireject(fn()=>$service->mutate($token,null,'create',$input,'duplicate-account','192.0.2.1'),409,'duplicate account rejected under lock');
 $business=new AuthService($store);$gate=aitoken($business->access('local-demo-gate','192.0.2.2'),'dfh_gate');$login=$business->login(['username'=>$created['account'],'password'=>'InviteTest_12345'],$gate,'','192.0.2.2','invite-smoke');aicheck($login['status']===200,'new trial can use real business authentication');$businessToken=aitoken($login,'dfh_session');
 $members=(new AdminMemberService($store))->listing($token);aicheck(in_array($id,array_column($members,'userId'),true)&&!in_array($owner['id'],array_column($members,'userId'),true),'member directory shows invited user and hides internal owner');
 $updated=$service->mutate($token,$id,'remark',['remark'=>'内部新备注','expectedRevision'=>1],'remark-invite-one','192.0.2.1');aicheck($updated['remark']==='内部新备注'&&$updated['revision']===2,'remark persists with revision');
 $before=$store->read();aireject(fn()=>$service->mutate($token,$id,'remark',['remark'=>'旧草稿','expectedRevision'=>1],'stale-remark-key','192.0.2.1'),409,'stale remark rejected');aicheck($store->read()===$before,'stale remark does not mutate audit or receipt');
 aicheck(count($service->listing($token,['keyword'=>'内部新备注'])['invites'])===1,'remark keyword search is functional');
 $plans=new AdminPlanService($store);$trial=$plans->listing($token)[0];$fields=array_intersect_key($trial,array_flip(MembershipCatalog::FIELDS));$fields['rankingLimit']=888;$plans->save($token,'TRIAL',$fields+['revision'=>$trial['revision'],'catalogVersion'=>$trial['catalogVersion']],'invite-update-trial');
 aicheck(MembershipEntitlements::resolve($store->read(),$id)['rankingLimit']===$list['trialPlan']['rankingLimit'],'later catalog change leaves existing trial snapshot intact');
 aireject(fn()=>$service->mutate($token,null,'create',array_replace($input,['account'=>'cc800000002@qq.com']),'stale-catalog-key','192.0.2.1'),409,'stale trial catalog cannot consume a new slot');
 $roles=new AdminRoleService($store);$admin=$roles->mutate($token,null,'create',['username'=>'invite_scoped','displayName'=>'下级管理员','password'=>'InviteRole_12345','permissions'=>['ADMIN_INVITES','ADMIN_MEMBERS']],'create-invite-role','192.0.2.1');$other=$auth->login(['username'=>'invite_scoped','password'=>'InviteRole_12345'],'192.0.2.3')['token'];$ownList=$service->listing($other);
 aicheck($ownList['invites']===[]&&$ownList['currentRewardRate']===0.0&&$ownList['trialPlan']['rankingLimit']===888,'invite-only role reads own trial catalog without unrelated accounts');
 aireject(fn()=>$service->mutate($other,$id,'delete',['expectedRevision'=>2],'cross-org-delete','192.0.2.3'),404,'foreign administrator cannot delete another root child');
 $otherInput=array_replace($input,['account'=>'cc800000003@qq.com','rewardRate'=>0,'catalogVersion'=>$ownList['catalogVersion'],'planRevision'=>$ownList['trialPlan']['revision']]);$otherChild=$service->mutate($other,null,'create',$otherInput,'create-scoped-child','192.0.2.3');
 aicheck(AccountDirectory::find($store->read(),$otherChild['id'])['parentId']===$admin['userId'],'ordinary administrator attaches child to existing business root');
 aireject(fn()=>$service->mutate($other,null,'create',array_replace($otherInput,['account'=>'cc800000004@qq.com','rewardRate'=>1]),'rate-above-owner','192.0.2.3'),422,'zero allocation ceiling cannot be exceeded');
 $history=$service->operations($other);aicheck($history['total']===1&&$history['items'][0]['targetAccount']===$otherInput['account'],'ordinary history contains only its own successful operations');
 aicheck($service->operations($token,['targetKeyword'=>'试用代理甲','actionCode'=>'MEMBER_INVITED','ipAddress'=>'192.0.2.1'])['total']===1,'combined target action and exact IP history filters work');
 foreach([['startDate'=>'2026-02-30'],['startDate'=>'2026-11-25','endDate'=>'2026-11-24'],['page'=>0],['pageSize'=>7],['actionCode'=>'DELETE'],['ipAddress'=>'bad'],['ownerId'=>'foreign']]as$i=>$query)aireject(fn()=>$service->operations($token,$query),422,'invalid history query '.$i.' rejected');
 $store->update(function($s)use($id){$s['walletBalances'][$id]=100;return $s;});aireject(fn()=>$service->mutate($token,$id,'delete',['expectedRevision'=>2],'funded-trial-delete','192.0.2.1'),409,'trial with funds cannot be stranded by deletion');
 $store->update(function($s)use($id){$s['walletBalances'][$id]=0;$s['accountBusiness'][$id]['orders']=[['id'=>'retained-trial-order','status'=>'OPEN']];return $s;});
 $deleted=$service->mutate($token,$id,'delete',['expectedRevision'=>2],'delete-trial-one','192.0.2.1');aicheck($deleted['accountStatus']==='DELETED'&&$business->session($businessToken)===null,'soft deletion immediately revokes existing login');
 aicheck($store->read()['accountBusiness'][$id]['orders'][0]['id']==='retained-trial-order','deletion preserves historical business records');aicheck($service->listing($token)['remainingInviteCount']===5,'deleted trial restores quota');
 $committed=$store->read();aicheck(json_encode($service->mutate($token,$id,'delete',['expectedRevision'=>2],'delete-trial-one','192.0.2.1'))===json_encode($deleted)&&$store->read()===$committed,'delete retry restores no second slot and creates no second event');
 $history=$service->operations($token,['targetKeyword'=>$input['account']]);aicheck($history['total']===2&&count(array_unique(array_column($history['items'],'targetAccount')))===1,'deleted user remains identifiable in immutable creation and deletion history');
 $store->update(function($s)use($otherChild){$row=AccountDirectory::find($s,$otherChild['id']);$row['membershipStatus']='PAID';$row['planCode']='BASIC';AccountDirectory::save($s,$row);return $s;});
 aicheck($service->listing($other)['remainingInviteCount']===5,'conversion frees a trial slot without deleting user');aireject(fn()=>$service->mutate($other,$otherChild['id'],'delete',['expectedRevision'=>1],'delete-paid-child','192.0.2.3'),409,'converted paid account cannot be deleted');
 // Two separate PHP processes compete for the only available slot.
 $store->update(function($s)use($owner){$row=AccountDirectory::find($s,$owner['id']);$row['adminTrialInviteLimit']=1;AccountDirectory::save($s,$row);return $s;});$jobs=[];
 foreach(['cc800000010@qq.com','cc800000011@qq.com']as$account){$p=proc_open([PHP_BINARY,__FILE__,'--compete',$path,$account],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));fclose($pipes[0]);$jobs[]=[$p,$pipes];}
 $results=[];foreach($jobs as[$p,$pipes]){$results[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);aicheck(proc_close($p)===0&&$err==='','concurrent writer exits cleanly');}sort($results);aicheck($results===['CREATED','INVITE_LIMIT_REACHED'],'root lock admits exactly one concurrent trial at the quota boundary');
 $fresh=(new AdminInviteService(new JsonStore($path)))->listing($token);aicheck($fresh['remainingInviteCount']===0&&count($fresh['invites'])===1,'fresh store sees one persisted quota winner');
 $baseline=$store->read();$winner=$fresh['invites'][0];
 $store->update(function($s)use($winner){$child=AccountDirectory::find($s,$winner['id']);$child['id']='guard-grandchild';$child['login']='guard-grandchild@example.test';$child['parentId']=$winner['id'];AccountDirectory::save($s,$child);return $s;});
 aireject(fn()=>$service->mutate($token,$winner['id'],'delete',['expectedRevision'=>1],'delete-parent-trial','192.0.2.1'),409,'trial with an active child cannot be deleted');$store->update(fn($s)=>$baseline);
 foreach(['adminTrialCreationEnabled'=>false,'expiresAt'=>'2000-01-01T00:00:00+00:00']as$field=>$value){
  $store->update(function($s)use($owner,$field,$value){$row=AccountDirectory::find($s,$owner['id']);$row[$field]=$value;AccountDirectory::save($s,$row);return $s;});
  aicheck(!$service->listing($token)['canCreateTrialAccount'],'creation capability reflects '.$field);
  aireject(fn()=>$service->mutate($token,null,'create',array_replace($otherInput,['account'=>'cc800000099@qq.com']),'disabled-create-key','192.0.2.1'),403,'blocked creation rechecked for '.$field);$store->update(fn($s)=>$baseline);
 }
 $store->update(function($s)use($admin){foreach($s['adminCredentials']as&$credential)if(($credential['businessAccountId']??null)===$admin['userId'])$credential['permissions']=[];return $s;});
 aireject(fn()=>$service->listing($other),403,'revoked invite permission takes effect on existing session');$store->update(fn($s)=>$baseline);
 $store->update(function($s)use($owner){for($i=0;$i<25;$i++)$s['adminInviteOperations'][]=['id'=>'history-fixture-'.str_pad((string)$i,3,'0',STR_PAD_LEFT),'actorId'=>'fixture','ownerId'=>$owner['id'],'createdAt'=>$i===0?'2026-11-24T15:59:59+00:00':'2026-11-24T16:00:00+00:00','operatorAccount'=>'filter@example.test','operatorDisplayName'=>'过滤管理员','targetAccount'=>'history-fixture@example.test','targetDisplayName'=>'筛选目标','actionCode'=>'MEMBER_INVITED','summary'=>'分页核对','ipAddress'=>'192.0.2.77'];return $s;});
 $first=$service->operations($token,['targetKeyword'=>'history-fixture','startDate'=>'2026-11-25','endDate'=>'2026-11-25','pageSize'=>20]);$second=$service->operations($token,['targetKeyword'=>'history-fixture','startDate'=>'2026-11-25','endDate'=>'2026-11-25','page'=>2,'pageSize'=>20]);
 aicheck($first['total']===24&&count($first['items'])===20&&count($second['items'])===4&&!array_intersect(array_column($first['items'],'id'),array_column($second['items'],'id')),'Shanghai midnight and stable two-page history partition');
 aicheck($service->operations($token,['targetKeyword'=>'history-fixture','endDate'=>'2026-11-24'])['total']===1,'last second before Shanghai midnight belongs to preceding day');
 aicheck($service->operations($token,['targetKeyword'=>'history-fixture','operatorKeyword'=>'过滤','detailsKeyword'=>'分页','ipAddress'=>'192.0.2.77','pageSize'=>50])['total']===25,'operator details target and IP filters combine');
 aicheck($service->operations($other,['targetKeyword'=>'history-fixture'])['total']===0,'ordinary history cannot expose foreign actor events');
 echo "PASSED $count administrator invitation assertions\n";
}finally{if(is_file($path))unlink($path);}
