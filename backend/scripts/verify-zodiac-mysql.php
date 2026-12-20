<?php
require __DIR__.'/bootstrap.php';
use app\support\{AdminZodiacService,ZodiacConfig,AccountException,MySqlStore,AccountStore,AccountDirectory,QuickParser};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!preg_match('/^dafuhao_zodiac_[A-Za-z0-9_]+_validation$/D',getenv('DB_NAME')?:''))throw new RuntimeException('Requires dedicated local33307 dafuhao_zodiac_*_validation database');
if(($argv[1]??'')==='--fresh'){
 $state=(new MySqlStore())->read();$config=ZodiacConfig::read($state,2026);
 if($config['yearZodiac']!=='龙'||$config['revision']!==1)throw new RuntimeException('Fresh process did not read saved configuration');
 $owner=AccountDirectory::primary($state)['id'];$business=AccountStore::snapshot($state,$owner);$parsed=QuickParser::parse($business,$business['salespersons'][0],['rawText'=>'马各100']);
 if($parsed['preview']['numbers']!==[11,23,35,47])throw new RuntimeException('Fresh parser did not use saved configuration');
 echo 'FRESH_ZODIAC_OK';return;
}
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Requires newly migrated empty database; never resets existing state');
$count=0;function sql_zodiac_check(bool $ok,string $label):void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
$store=new MySqlStore();$store->update(function($s){$s['adminSessions']['sql-zodiac']=['login'=>'mysql-zodiac@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];return $s;});
$other=new MySqlStore();$service=new AdminZodiacService($store);$before=$store->read();
sql_zodiac_check(!(new AdminZodiacService($other))->read('sql-zodiac',2026)['persisted'],'second connection sees unsaved annual baseline');
$pdo->exec("CREATE TRIGGER zodiac_test_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='zodiac-test-rejection'");
try {
 try{$service->save('sql-zodiac',2026,['yearZodiac'=>'龙','expectedRevision'=>0],'192.0.2.1');throw new RuntimeException('Expected actual SQL failure');}
 catch(PDOException $e){sql_zodiac_check(str_contains($e->getMessage(),'zodiac-test-rejection'),'actual SQL failure reached transaction rollback');}
 sql_zodiac_check($other->read()===$before,'failed commit preserves configuration audit and all business state');
}finally{$pdo->exec('DROP TRIGGER zodiac_test_reject');}
$saved=$service->save('sql-zodiac',2026,['yearZodiac'=>'龙','expectedRevision'=>0],'192.0.2.1');$after=$other->read();
sql_zodiac_check(ZodiacConfig::read($after,2026)===$saved,'new mapping visible across independent SQL connection');
sql_zodiac_check(count($after['adminAudit'])===1&&$after['adminAudit'][0]['action']==='ZODIAC_CONFIG_UPDATED','configuration and one audit event commit together');
sql_zodiac_check(array_diff_key($after,array_flip(['zodiacConfigs','adminAudit']))===array_diff_key($before,array_flip(['zodiacConfigs','adminAudit'])),'orders wallets and other state remain unchanged');
try{(new AdminZodiacService($other))->save('sql-zodiac',2026,['yearZodiac'=>'虎','expectedRevision'=>0],'192.0.2.2');throw new RuntimeException('Stale write accepted');}catch(AccountException $e){sql_zodiac_check($e->getCode()===409,'second connection stale writer is rejected');}
sql_zodiac_check($store->read()===$after,'rejected second writer leaves committed state intact');
$proc=proc_open([PHP_BINARY,__FILE__,'--fresh'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));
if(!is_resource($proc))throw new RuntimeException('Cannot start fresh PHP process');
fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
sql_zodiac_check($exit===0&&$stdout==='FRESH_ZODIAC_OK'&&$stderr==='','fresh PHP process resolves the saved mapping in parser');
sql_zodiac_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='zodiac_test_reject'")->fetchColumn()===0,'failure injection trigger removed');
echo "PASSED $count zodiac MySQL assertions\n";
