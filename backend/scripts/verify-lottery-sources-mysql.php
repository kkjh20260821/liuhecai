<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/security-validation-helpers.php';
use app\support\{MySqlStore,AdminLotterySources,AccountException};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Requires fresh dedicated loopback33307 *_validation MySQL');
$pdo=database_connection();
if(($argv[1]??'')==='--read'){$s=(new MySqlStore())->read();echo json_encode(['sources'=>count($s['lotterySources']['MACAU']['sources']??[]),'logs'=>count($s['lotterySources']['MACAU']['logs']??[])],JSON_THROW_ON_ERROR);exit;}
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Never use an existing business database');
$store=new MySqlStore();$store->update(function($s){$s['adminSessions']['source-root']=['login'=>'root@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];return $s;});
$capture=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/lottery-provider-runtime-2026-11-26.json'),true,512,JSON_THROW_ON_ERROR);$body=json_encode($capture['responses'][0]['response']);$clock=fn()=>strtotime('2026-11-26T19:00:00+08:00');
$service=new AdminLotterySources($store,fn()=>$body,$clock);$other=new AdminLotterySources(new MySqlStore(),fn()=>$body,$clock);
$before=security_validation_tables($pdo);$service->listing('source-root','MACAU');security_validation_check(security_validation_tables($pdo)===$before,'SQL source GET does not initialize configurations receipts audit or projections');
$input=['name'=>'MySQL来源','endpoint'=>'https://181649.com/49api/lottery-last?lotteryType=2','format'=>'UNITE49','priority'=>20,'enabled'=>false,'revision'=>0,'requestId'=>'mysql-source-create-0001'];
$row=$service->save('source-root','MACAU',null,$input,'192.0.2.1');$id=$row['id'];
security_validation_check($other->listing('source-root','MACAU')['sources'][0]['id']===$id,'independent SQL connection reads persisted configuration');
security_validation_check($other->save('source-root','MACAU',null,$input,'192.0.2.1')==$row&&count($service->listing('source-root','MACAU')['sources'])===1,'create receipt survives separate SQL connections without a duplicate source');
security_validation_check($other->save('source-root','MACAU',null,array_replace($input,['requestId'=>'mysql-another-create-id']),'192.0.2.1')['id']===$id,'JSON object key order after MySQL storage does not break source deduplication');
function source_mysql_fault(PDO $pdo,callable $action,string $label):void{
    $before=security_validation_tables($pdo);$pdo->exec("CREATE TRIGGER verification_lottery_source_failure BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='lottery-source-sql-failure'");
    try{try{$action();throw new RuntimeException('Expected SQL failure');}catch(PDOException $e){security_validation_check(str_contains($e->getMessage(),'lottery-source-sql-failure'),$label.' reaches actual SQL rejection');}security_validation_check(security_validation_tables($pdo)===$before,$label.' rolls back all configuration receipts audit and business projections');}
    finally{$pdo->exec('DROP TRIGGER verification_lottery_source_failure');}
}
$update=array_replace($input,['name'=>'已更新来源','revision'=>1,'requestId'=>'mysql-source-update-0001']);
source_mysql_fault($pdo,fn()=>$service->save('source-root','MACAU',$id,$update,'192.0.2.1'),'source save');
$updated=$other->save('source-root','MACAU',$id,$update,'192.0.2.1');security_validation_check($updated['revision']===2,'previous SQL failure leaves retry ID reusable for successful commit');
$store->update(function($s){$s['lotteryManagement']['MACAU']=['autoMode'=>true];return $s;});
source_mysql_fault($pdo,fn()=>$service->test('source-root','MACAU',$id,'192.0.2.1'),'source test record');
$before=security_validation_tables($pdo,['app_state']);$business=$store->read();$result=$other->test('source-root','MACAU',$id,'192.0.2.1');$after=$store->read();
security_validation_check($result['status']==='COMPLETE'&&count($service->listing('source-root','MACAU')['logs'])===3,'test result is committed and independently readable after SQL rollback retry');
security_validation_check(security_validation_tables($pdo,['app_state'])===$before,'test appends only compatible source state without changing normalized business or monitoring tables');
foreach(['issueCatalog','orders','accountBusiness','salespersons','quickTasks','payments','walletLedger','walletBalances','issueSettings'] as $key)security_validation_check(($business[$key]??null)===($after[$key]??null),'SQL test preserves '.$key);
$during=new AdminLotterySources($store,function()use($other,$id,$updated,$body){$other->save('source-root','MACAU',$id,array_replace(array_intersect_key($updated,array_flip(['name','endpoint','format','priority','enabled','revision'])),['name'=>'网络期间新版本','requestId'=>'mysql-concurrent-update']), '192.0.2.1');return $body;},$clock);
$count=count($service->listing('source-root','MACAU')['logs']);try{$during->test('source-root','MACAU',$id,'192.0.2.1');throw new RuntimeException('Stale SQL test accepted');}catch(AccountException $e){security_validation_check($e->getCode()===409,'independent SQL change during transport rejects outdated test commit');}
security_validation_check(count($service->listing('source-root','MACAU')['logs'])===$count+1,'only the concurrent configuration log is added after rejected test');
$child=security_validation_child(__FILE__,['--read']);$loaded=json_decode(security_validation_finish($child),true,512,JSON_THROW_ON_ERROR);security_validation_check($loaded['sources']===1&&$loaded['logs']===$count+1,'fresh PHP process reconstructs durable source list and history');
security_validation_check($service->listing('source-root','HONG_KONG')['sources']===[],'SQL source namespace is separate for Hong Kong');
echo 'PASSED '.($GLOBALS['securityValidationCount']??0)." lottery source MySQL assertions.\n";
