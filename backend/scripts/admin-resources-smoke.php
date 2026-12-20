<?php
require __DIR__.'/bootstrap.php';
use app\support\{SecurityStore,SecurityService,ResourceProbe,ResourceMonitor,SecurityProcess,JsonStore,AccountException};
$id=bin2hex(random_bytes(6));$runtime=dirname(__DIR__).'/runtime';$store=new SecurityStore($runtime.'/verification-resources-'.$id);$owner=SecurityProcess::owner();$now=microtime(true);$passed=0;
function resource_check(bool $ok,string $message):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$message);$passed++;echo "PASS $message\n";}
function resource_reject(callable $fn,int $status,string $message):void{try{$fn();}catch(AccountException $e){resource_check($e->getCode()===$status,$message);return;}throw new RuntimeException('FAIL accepted '.$message);}
$root=JsonStore::seed();$root['adminSessions']['resource-super']=['login'=>'resources-super@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];
$root['adminSessions']['resource-staff']=['login'=>'resources-staff@example.test','roles'=>['ADMIN'],'expiresAt'=>time()+3600];
$service=new SecurityService($store,function()use(&$now){return $now;},fn()=>$root,$owner);
resource_reject(fn()=>$service->handle('','GET','resources'),401,'anonymous caller cannot read system resource identity');
resource_reject(fn()=>$service->handle('resource-staff','GET','resources'),403,'ordinary administrator cannot read global system metrics');
resource_reject(fn()=>$service->handle('resource-super','POST','resources'),405,'resource endpoint has no write operation');
resource_reject(fn()=>$service->handle('resource-super','GET','resources'),503,'missing first sample is unavailable instead of fabricated zero metrics');
resource_check(ResourceMonitor::history($store,$now,15)['state']==='UNAVAILABLE','empty history reports no collector rather than healthy retention');
$probe=new ResourceProbe();$started=microtime(true);$maximum=0;$raw=null;
do{$t=hrtime(true);$raw=$probe->tick();$maximum=max($maximum,(hrtime(true)-$t)/1e6);if($raw!==null)break;usleep(100000);}while(microtime(true)-$started<15);
resource_check($raw!==null&&$raw['targetPid']===getmypid()&&$raw['memoryTotal']>0&&$raw['memoryFree']<=$raw['memoryTotal']&&$raw['processors']>0,'actual OS probe reads this process and real system memory and CPU counters');
resource_check($maximum<500,'asynchronous native counter probe never waits for system sampling in the worker tick');
$monitor=new ResourceMonitor($store,$owner);$sample=$monitor->sample($raw,microtime(true));
resource_check($sample['systemCpu']===null&&$sample['processCpu']===null,'first CPU sample without a baseline remains unknown');
resource_check($sample['heapUsed']>0&&$sample['diskTotal']>0&&$sample['runtime']==='PHP'&&$sample['pools'][0]['active']===null,'runtime memory and application disk are real while unsupported pool metrics stay unknown');
usleep(200000);$raw2=null;$started=microtime(true);do{$raw2=$probe->tick();if($raw2!==null)break;usleep(100000);}while(microtime(true)-$started<15);
$sample2=$monitor->sample($raw2,microtime(true));
resource_check(is_float($sample2['systemCpu'])&&$sample2['systemCpu']>=0&&$sample2['systemCpu']<=1&&is_float($sample2['processCpu']),'second actual counter read yields bounded CPU deltas');
$now=microtime(true);$monitor->persist($sample2,$now);$view=$service->handle('resource-super','GET','resources');
resource_check($view['instanceId']===$owner['uuid']&&is_object($view['requests']['currentMinuteDetails']),'stored current sample round-trips and empty route maps retain object shape');
$before=file_get_contents($runtime.'/verification-resources-'.$id.'/resource_current/'.$owner['uuid'].'.json');
$service->handle('resource-super','GET','resources');$history=$service->handle('resource-super','GET','resources/history',[],['minutes'=>'15']);
resource_check(count($history['points'])===1&&$before===file_get_contents($runtime.'/verification-resources-'.$id.'/resource_current/'.$owner['uuid'].'.json'),'current and history reads do not rewrite sample data');
$monitor->persist($sample2,$now+1);resource_check(count(ResourceMonitor::history($store,$now+2,15)['points'])===1,'multiple sampling ticks in the same minute retain one immutable history point');
resource_check(ResourceMonitor::history($store,$now+2,15)['state']==='OK','recent successful collector reports healthy retention');
$store->put('resource_status',$owner['uuid'],['at'=>$now+2,'error'=>'test collector failure'],$now+2);
resource_check(ResourceMonitor::history($store,$now+3,15)['state']==='DEGRADED','recent collector error is explicit while retained history remains available');
resource_check(ResourceMonitor::history($store,$now+30,15)['state']==='STALE'&&count(ResourceMonitor::history($store,$now+30,15)['points'])===1,'stopped collector reports stale without discarding observed points');
$old=$store->get('resource_minutes',intdiv((int)$now,60)*60 .'.'.$owner['uuid']);
resource_check($old['snapshot']['sampledAt']===$sample2['sampledAt'],'historical trigger sample is not overwritten by later reads or ticks');
$snapshot=$view;$snapshot['sampledAt']=SecurityService::iso($now-40);$store->put('resource_current',$owner['uuid'],$snapshot,$now-40);
resource_check(ResourceMonitor::current($store,$owner,$now)['stale'],'stale current samples are marked rather than presented as live');
$other=$owner;$other['uuid']=bin2hex(random_bytes(16));resource_reject(fn()=>ResourceMonitor::current($store,$other,$now),503,'new worker instance cannot inherit a different worker current sample');
$monitor2=new ResourceMonitor($store,$other);$snapshot['instanceId']=$other['uuid'];$snapshot['sampledAt']=SecurityService::iso($now);$monitor2->persist($snapshot,$now);
resource_check(count(ResourceMonitor::history($store,$now+2,15)['points'])===2,'history retains restart instances separately at the same minute');
$expired=$snapshot;$expired['sampledAt']=SecurityService::iso($now-90000);$store->put('resource_minutes','expired',['snapshot'=>$expired,'routesAt'=>SecurityService::iso($now-90000),'routes'=>[],'routeCount'=>0],$now-90000);
$monitor->persist($sample2,$now+61);resource_check($store->get('resource_minutes','expired')===null,'collector removes only expired monitoring history after retention');
$diagnostic=$service->handle('resource-super','GET','resources/diagnostics');resource_check(!$diagnostic['database']['available']&&$diagnostic['database']['rows']===[]&&str_contains($diagnostic['database']['note'],'未配置'),'unconfigured SQL diagnosis states unavailable and does not invent activity');
try{$service->handle('resource-super','GET','resources/history',[],['minutes'=>'10080']);throw new RuntimeException('Wrong window accepted');}catch(InvalidArgumentException){resource_check(true,'unsupported resource history window is rejected');}
try{$service->handle('resource-super','GET','resources',[],['ownerId'=>'another']);throw new RuntimeException('Wrong scope accepted');}catch(InvalidArgumentException){resource_check(true,'caller cannot select another process or arbitrary system target');}
echo "PASSED $passed resource assertions; max native poll ".round($maximum,2)."ms; isolated directory verification-resources-$id\n";
