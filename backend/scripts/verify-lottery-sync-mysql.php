<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/security-validation-helpers.php';require __DIR__.'/lottery-sync-fixture.php';
use app\support\{MySqlStore,LotterySyncService,AdminLotteryService,AdminLotterySources,IssueCatalog};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Requires owned fresh loopback33307 *_validation MySQL');
$pdo=database_connection();putenv('LOTTERY_SYNC_ENABLED=true');
if(($argv[1]??'')==='--read'){
    $state=(new MySqlStore())->read();echo json_encode(['current'=>IssueCatalog::current($state,'MACAU'),'config'=>$state['lotteryManagement']['MACAU'],'active'=>$state['lotterySources']['MACAU']['active'],'runtime'=>$state['lotterySync']['MACAU']],JSON_THROW_ON_ERROR);exit;
}
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Never use an existing business database');
$store=new MySqlStore();$now=strtotime('2026-11-26T19:00:00+08:00');$store->update(fn($s)=>lottery_sync_fixture($s,$now));lottery_sync_source($store);
$body=lottery_sync_payload();$worker=new LotterySyncService($store,fn()=>$body,function()use(&$now){return $now;});$worker->tick();lottery_sync_mode($store,true,$now);
$business=$store->read();
foreach([['draw_results','INSERT'],['issues','INSERT'],['app_state','UPDATE']] as [$table,$event]){
    $now+=121;$before=null;
    $failed=new LotterySyncService($store,function()use($pdo,$table,$event,&$before,$body){
        $before=security_validation_tables($pdo);
        $pdo->exec("CREATE TRIGGER verification_lottery_sync_failure BEFORE $event ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='lottery-sync-sql-failure'");return $body;
    },fn()=>$now);
    try{
        try{$failed->tick();throw new RuntimeException('Expected SQL rejection');}
        catch(PDOException $e){security_validation_check(str_contains($e->getMessage(),'lottery-sync-sql-failure'),$table.' application reaches actual SQL failure');}
        security_validation_check(security_validation_tables($pdo)===$before,$table.' failure rolls back directory result metadata logs source adoption and policy');
    }finally{$pdo->exec('DROP TRIGGER IF EXISTS verification_lottery_sync_failure');}
}
$now+=121;$worker->tick();$state=$store->read();
security_validation_check($state['issueCatalog']['markets']['MACAU']['current']==='2026330','worker recovers expired failed SQL lease and commits explicit next period');
$query=$pdo->query("SELECT i.issue_number,i.result_version,r.regular_numbers,r.special_number,r.source_ref FROM issues i JOIN draw_results r ON r.issue_id=i.id AND r.version=i.result_version WHERE i.lottery_code='MACAU' AND i.issue_number='2026329'");$row=$query->fetch();
security_validation_check(json_decode($row['regular_numbers'],true)===[1,2,3,4,5,6]&&(int)$row['special_number']===7&&str_starts_with($row['source_ref'],'LOTTERY_SOURCE:source_'),'normalized seven-ball result and real source reference commit together');
security_validation_check($pdo->query("SELECT current_issue_number FROM runtime_issue_catalog_state WHERE lottery_code='MACAU'")->fetchColumn()==='2026330','normalized directory stores the actual scheduled target');
$fresh=(new MySqlStore())->read();security_validation_check($fresh['lotterySources']['MACAU']['active']==$state['lotterySources']['MACAU']['active'],'independent SQL connection reads adopted source and result atomically');
$versions=(int)$pdo->query('SELECT COUNT(*) FROM draw_results')->fetchColumn();$policy=$fresh['lotteryManagement']['MACAU'];$nextRows=(int)$pdo->query("SELECT COUNT(*) FROM issues WHERE lottery_code='MACAU' AND issue_number='2026330'")->fetchColumn();
$now+=31;(new LotterySyncService(new MySqlStore(),fn()=>$body,fn()=>$now))->tick();
security_validation_check((int)$pdo->query('SELECT COUNT(*) FROM draw_results')->fetchColumn()===$versions,'duplicate snapshot does not insert another SQL result version');
security_validation_check((new MySqlStore())->read()['lotteryManagement']['MACAU']==$policy&&$nextRows===1,'duplicate application preserves policy revisions and unique period');
$tables=security_validation_tables($pdo);$admin=new AdminLotteryService(new MySqlStore(),fn()=>$now);$admin->current('sync-root','MACAU');$admin->listing('sync-root','MACAU',[]);(new AdminLotterySources(new MySqlStore()))->listing('sync-root','MACAU');
security_validation_check(security_validation_tables($pdo)===$tables,'post-adoption admin and source GETs do not mutate any SQL tables');
$now+=31;$during=new LotterySyncService($store,function()use($now,$body){lottery_sync_mode(new MySqlStore(),false,$now,'MACAU','stop-independent');return $body;},fn()=>$now);$during->tick();$fresh=(new MySqlStore())->read();
security_validation_check(!$fresh['lotteryManagement']['MACAU']['autoMode']&&$fresh['lotterySync']['MACAU']['state']==='WAITING','independent connection mode change fences in-flight application');
$new=security_validation_child(__FILE__,['--read']);$read=json_decode(security_validation_finish($new),true,512,JSON_THROW_ON_ERROR);
security_validation_check($read['current']['issueNumber']==='2026330'&&$read['active']['sourceName']==='Main'&&!$read['config']['autoMode'],'new PHP process reconstructs source directory policy and stopped mode');
foreach(['orders','accountBusiness','salespersons','payments','walletBalances','walletLedger','issueSettings'] as $key)security_validation_check(($fresh[$key]??null)==($business[$key]??null),'SQL sync preserves '.$key);
echo 'PASSED '.($GLOBALS['securityValidationCount']??0)." lottery sync MySQL assertions.\n";
