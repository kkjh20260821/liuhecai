<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/security-validation-helpers.php';
use app\support\{SecurityStore,SecurityService,SecurityProcess,ResourceProbe,ResourceMonitor,JsonStore,AccountException};
if(PHP_OS_FAMILY!=='Windows'||getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Requires a fresh dedicated Windows localhost33307 *_validation MySQL');
$pdo=database_connection();
if(($argv[1]??'')==='--activity'){
    $file=$argv[2]??'';
    if(realpath(dirname($file))!==realpath(dirname(__DIR__).'/runtime')||!preg_match('/^resource-sql-[a-f0-9]{16}-[0-9]+$/D',basename($file)))throw new RuntimeException('Invalid activity marker');
    file_put_contents($file,(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
    $pdo->query('SELECT SLEEP(14)')->fetchColumn();exit;
}
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Never use an existing business database');
$store=new SecurityStore(null,$pdo);$independent=new SecurityStore(null,database_connection());$owner=SecurityProcess::owner();$now=microtime(true);
$root=JsonStore::seed();$root['adminSessions']['resources-root']=['login'=>'resource-root@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];
$root['adminSessions']['resources-staff']=['login'=>'resource-staff@example.test','roles'=>['ADMIN'],'expiresAt'=>time()+3600];
$service=new SecurityService($store,fn()=>$now,fn()=>$root,$owner);
foreach([['',401],['resources-staff',403]] as [$session,$status]){
    try{$service->handle($session,'GET','resources/history',[],['minutes'=>'15']);throw new RuntimeException('Access accepted');}
    catch(AccountException $e){security_validation_check($e->getCode()===$status,'SQL resource history enforces role status '.$status);}
}
security_validation_check(ResourceMonitor::history($independent,$now,15)['state']==='UNAVAILABLE','empty SQL monitor is unavailable');
$probe=new ResourceProbe();$deadline=microtime(true)+15;$raw=null;
try{do{$raw=$probe->tick();if($raw!==null)break;usleep(100000);}while(microtime(true)<$deadline);}finally{$probe->stop();}
security_validation_check($raw!==null&&$raw['targetPid']===getmypid(),'SQL monitor uses actual current-process native counters');
$monitor=new ResourceMonitor($store,$owner);$now=microtime(true);$sample=$monitor->sample($raw,$now);$monitor->persist($sample,$now);
$current=ResourceMonitor::current($independent,$owner,$now);
security_validation_check($current['instanceId']===$owner['uuid']&&$current['heapUsed']>0&&is_object($current['requests']['currentMinuteDetails']),'independent SQL connection reads actual persisted sample and object-shaped empty routes');
security_validation_check(count(ResourceMonitor::history($independent,$now+1,15)['points'])===1,'independent SQL connection reads minute history');
$before=security_validation_tables($pdo);$revision=(int)$pdo->query('SELECT revision FROM security_control WHERE id=1')->fetchColumn();
$service->handle('resources-root','GET','resources');$service->handle('resources-root','GET','resources/history',[],['minutes'=>'60']);$diag=ResourceMonitor::diagnostics($store,$owner,$now,database_connection());
security_validation_check($diag['database']['available']&&$diag['database']['rows']===[],'idle isolated SQL diagnosis is genuinely available with no active statements');
security_validation_check(security_validation_tables($pdo)===$before&&(int)$pdo->query('SELECT revision FROM security_control WHERE id=1')->fetchColumn()===$revision,'current history and diagnostics GET preserve every business table and monitoring revision');
$monitor->persist($sample,$now+1);
security_validation_check(count(ResourceMonitor::history($independent,$now+2,15)['points'])===1,'repeated SQL sampling retains one immutable point per instance-minute');
// New minute exercises UPDATE current then INSERT minute: either SQL failure must roll back all records.
security_validation_sql_failure($pdo,'security_records',fn()=>$monitor->persist($sample,$now+61),'resource current UPDATE transaction','UPDATE');
security_validation_sql_failure($pdo,'security_records',fn()=>$monitor->persist($sample,$now+61),'resource minute INSERT transaction','INSERT');
$other=$owner;$other['uuid']=bin2hex(random_bytes(16));
try{ResourceMonitor::current($independent,$other,$now);throw new RuntimeException('Inherited sample');}catch(AccountException $e){security_validation_check($e->getCode()===503,'restarted SQL collector cannot inherit previous instance current metrics');}
$otherMonitor=new ResourceMonitor($store,$other);$restarted=$sample;$restarted['instanceId']=$other['uuid'];$otherMonitor->persist($restarted,$now+2);
security_validation_check(count(ResourceMonitor::history($independent,$now+3,15)['points'])===2,'SQL history retains separate restart instances without filling gaps');
$store->put('resource_status',$owner['uuid'],['at'=>$now+3,'error'=>'explicit local collector failure'],$now+3);
security_validation_check(ResourceMonitor::history($independent,$now+4,15)['state']==='DEGRADED'&&ResourceMonitor::history($independent,$now+40,15)['state']==='STALE','SQL history exposes collector failures and expiry while retaining actual points');
$store->put('resource_minutes','expired',['snapshot'=>$current,'routesAt'=>SecurityService::iso($now-90000),'routes'=>[],'routeCount'=>0],$now-90000);
$monitor->persist($sample,$now+61);
security_validation_check($independent->get('resource_minutes','expired')===null,'SQL collector removes samples older than 24 hours');
$children=[];$markers=[];$ids=[];$prefix=dirname(__DIR__).'/runtime/resource-sql-'.bin2hex(random_bytes(8));
try{
    for($i=0;$i<21;$i++){$markers[]=$file=$prefix.'-'.$i;$children[]=security_validation_child(__FILE__,['--activity',$file]);}
    $deadline=microtime(true)+10;
    do{
        $ids=[];foreach($markers as $file)if(is_file($file)){$id=(int)file_get_contents($file);if($id>0)$ids[]=$id;}
        if(count($ids)===21){$active=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (".implode(',',$ids).") AND COMMAND IN ('Query','Execute') AND STATE='User sleep'")->fetchColumn();if($active===21)break;}
        usleep(50000);clearstatcache();
    }while(microtime(true)<$deadline);
    if(($active??0)!==21){
        echo json_encode(['markers'=>count($ids),'states'=>$ids?$pdo->query('SELECT COMMAND,STATE,COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID IN ('.implode(',',$ids).') GROUP BY COMMAND,STATE')->fetchAll():[]],JSON_THROW_ON_ERROR)."\n";
        foreach($children as [$process,$pipes])if(!proc_get_status($process)['running'])echo 'CHILD '.stream_get_contents($pipes[2])."\n";
    }
    security_validation_check(($active??0)===21,'21 controlled temporary SQL connections execute actual active statements');
    $before=security_validation_tables($pdo);$diag=ResourceMonitor::diagnostics($store,$owner,microtime(true),database_connection());$database=$diag['database'];
    security_validation_check($database['available']&&$database['truncated']&&count($database['rows'])===20,'actual SQL activity is bounded to 20 rows with explicit truncation');
    $allowed=['pid','state','waitType','waitEvent','queryMs','transactionMs'];$valid=true;
    foreach($database['rows'] as $row)$valid=$valid&&in_array($row['pid'],$ids,true)&&array_keys($row)===$allowed&&$row['transactionMs']===null&&$row['waitType']===null&&$row['queryMs']>=0;
    security_validation_check($valid,'SQL diagnostic exposes only controlled IDs state and duration without query text account host or credentials');
    security_validation_check(security_validation_tables($pdo)===$before,'active SQL diagnostic changes no business or monitoring table');
}finally{
    foreach($children as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}
    foreach($markers as $file)if(is_file($file))unlink($file);
}
security_validation_check((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()===0,'resource monitoring never initializes or writes app_state');
echo 'PASSED '.($GLOBALS['securityValidationCount']??0)." admin resource MySQL assertions.\n";
