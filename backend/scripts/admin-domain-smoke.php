<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminRoleService,AdminAuthService,AdminDomainService,DomainRouting,AccountException,AccountDirectory};
$path=sys_get_temp_dir().'/dfh-domain-'.bin2hex(random_bytes(8)).'.json';$count=0;
function adcheck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
function adreject(callable $fn,int $status,string $label):void{try{$fn();throw new RuntimeException('Accepted '.$label);}catch(AccountException $e){adcheck($e->getCode()===$status,$label);}catch(InvalidArgumentException $e){adcheck($status===422,$label);}}
putenv('DEMO_ADMIN_LOGIN=domain-root@example.test');putenv('DEMO_ADMIN_PASSWORD=DomainRoot_12345');putenv('DOMAIN_PLATFORM_HOSTS=localhost,127.0.0.1,::1');putenv('DOMAIN_TARGET_ADDRESSES');putenv('DOMAIN_BINDABLE_IPS');
try{
 adreject(fn()=>DomainRouting::binding([],'unconfigured.example.test'),403,'unconfigured Host rejected before the first binding exists');
 $store=new JsonStore($path);$root=(new AdminAuthService($store))->login(['username'=>'domain-root@example.test','password'=>'DomainRoot_12345'],'192.0.2.1')['token'];$roles=new AdminRoleService($store);$domain=new AdminDomainService($store);
 $input=['username'=>'domain_one','displayName'=>'域名甲','password'=>'DomainInit_12345','permissions'=>[]];
 $owner=$roles->mutate($root,null,'create',$input,'domain-owner-one','192.0.2.1');$id=$owner['userId'];$other=$roles->mutate($root,null,'create',array_replace($input,['username'=>'domain_two']),'domain-owner-two','192.0.2.1');
 foreach(['user:pass@example.test','a b.example.test','agent.example.test\\bad','https://user@example.test','a..test','localhost']as $i=>$host)adreject(fn()=>AdminDomainService::hostname($host),422,'invalid hostname '.$i.' rejected');
 adcheck(AdminDomainService::hostname('https://Agent.Example.Test:8443/path?q=1')==='agent.example.test','hostname normalizes protocol port path and case');
 foreach(['javascript:alert(1)','http://example.test/','https://user:pass@example.test/']as $i=>$redirect)adreject(fn()=>$domain->save($root,$id,['hostname'=>'agent.example.test','failureRedirectUrl'=>$redirect],'192.0.2.1'),422,'invalid failure redirect '.$i.' rejected');
 adreject(fn()=>$domain->save($root,$id,['hostname'=>'192.0.2.10','failureRedirectUrl'=>'https://example.test/'],'192.0.2.1'),422,'unconfigured direct IP rejected');
 adreject(fn()=>$domain->save('missing',$id,[],'192.0.2.1'),401,'anonymous domain mutation rejected');
 $saved=$domain->save($root,$id,['hostname'=>'agent.example.test','failureRedirectUrl'=>'https://example.test/','expectedRevision'=>0],'192.0.2.1');
 adcheck($saved['status']==='PENDING'&&$saved['revision']===1&&!isset($saved['challenge']),'save is pending and public binding omits probe challenge');
 adreject(fn()=>$domain->save($root,$other['userId'],['hostname'=>'agent.example.test','failureRedirectUrl'=>'https://example.test/'],'192.0.2.1'),409,'same hostname cannot bind two administrators');
 adreject(fn()=>DomainRouting::binding($store->read(),'agent.example.test'),403,'pending domain cannot authorize business access');
 $probe=DomainRouting::probe($store->read(),'agent.example.test');adcheck($probe['adminId']===$id&&strlen($probe['challenge'])===48,'pending binding can return unique probe identity');
 $failed=$domain->verify($root,$id,['expectedRevision'=>1],'192.0.2.1');adcheck($failed['status']==='ERROR'&&str_contains($failed['lastError'],'尚未配置'),'unconfigured infrastructure never produces active success');
 putenv('DOMAIN_TARGET_ADDRESSES=192.0.2.10');$calls=0;
 $wrongDns=new AdminDomainService($store,fn()=>['198.51.100.10'],function()use(&$calls){$calls++;throw new RuntimeException('Must not connect');});
 $bad=$wrongDns->verify($root,$id,['expectedRevision'=>$failed['revision']],'192.0.2.1');adcheck($bad['status']==='ERROR'&&$calls===0,'DNS outside configured targets is rejected before HTTPS');
 $transport=function($host,$address,$requestPath)use($store,&$calls){$calls++;if($requestPath==='/')return ['status'=>200,'contentType'=>'text/html','body'=>'<meta name="dfh-app" content="dafuhao-rebuild">'];return ['status'=>200,'body'=>json_encode(['code'=>0,'data'=>DomainRouting::probe($store->read(),$host)])];};
 $verified=new AdminDomainService($store,fn()=>['192.0.2.10'],$transport);$active=$verified->verify($root,$id,['expectedRevision'=>$bad['revision']],'192.0.2.1');
 adcheck($active['status']==='ACTIVE'&&count($active['checks'])===4&&$calls===2,'synthetic DNS and HTTPS adapter require homepage and matching API challenge');
 $binding=DomainRouting::binding($store->read(),'agent.example.test:443');DomainRouting::assertAccount($store->read(),$binding,AccountDirectory::find($store->read(),$id));adcheck(true,'active domain admits its administrator business root');
 adreject(fn()=>DomainRouting::assertAccount($store->read(),$binding,AccountDirectory::find($store->read(),$other['userId'])),403,'active domain rejects other administrator tree');
 adreject(fn()=>DomainRouting::assertAccount($store->read(),$binding,AccountDirectory::primary($store->read())),403,'active domain rejects unrelated primary account');
 $store->update(function($s)use($id){AccountDirectory::save($s,['id'=>'domain-child','login'=>'child@example.test','displayName'=>'child','parentId'=>$id,'status'=>'ACTIVE']);return $s;});
 DomainRouting::assertAccount($store->read(),$binding,AccountDirectory::find($store->read(),'domain-child'));adcheck(true,'new descendant is immediately in domain scope');
 $stale=$store->read();adreject(fn()=>$domain->unbind($root,$id,['expectedRevision'=>1],'192.0.2.1'),409,'stale unbind is rejected');adcheck($store->read()===$stale,'stale unbind leaves full state intact');
 $modified=false;$racing=new AdminDomainService($store,fn()=>['192.0.2.10'],function($host,$address,$path)use($transport,$domain,$root,$id,&$modified){if(!$modified){$modified=true;$domain->save($root,$id,['hostname'=>'replacement.example.test','failureRedirectUrl'=>'https://example.test/'],'192.0.2.1');}return $transport($host,$address,$path);});
 adreject(fn()=>$racing->verify($root,$id,['expectedRevision'=>$active['revision']],'192.0.2.1'),409,'old verification cannot activate a replacement binding');
 adcheck($roles->listing($root)[0]['domainBinding']['status']==='PENDING','replacement stays pending after racing check');
 adreject(fn()=>DomainRouting::binding($store->read(),'agent.example.test'),403,'replaced hostname does not become an unrestricted platform entry');
 $latest=$roles->listing($root)[0];$unbound=$domain->unbind($root,$id,['expectedRevision'=>$latest['domainRevision']],'192.0.2.1');
 adcheck($unbound['unbound']&&$roles->listing($root)[0]['domainBinding']===null,'unbind clears current binding and retains revision');
 adreject(fn()=>DomainRouting::binding($store->read(),'replacement.example.test'),403,'unbound hostname cannot serve unrestricted business data');
 adcheck(DomainRouting::binding($store->read(),'127.0.0.1:5180')===null,'canonical platform remains available');
 foreach(['good.test@evil.test','good.test/path','good.test?evil','good.test#evil']as $i=>$host)adreject(fn()=>DomainRouting::host($host),403,'invalid Host shape '.$i.' rejected');
 adcheck(count(array_filter($store->read()['adminAudit'],fn($a)=>str_starts_with($a['action'],'ADMIN_DOMAIN_')))===6,'domain transitions produce persisted audit events');
 echo "PASSED $count domain assertions (network transport is an explicit synthetic adapter)\n";
}finally{if(is_file($path))unlink($path);}
