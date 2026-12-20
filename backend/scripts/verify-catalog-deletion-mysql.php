<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/issue-deletion-fixture.php';
use app\support\{MySqlStore,IssueDeletionService,IssueCatalog,AdminLotteryService,IssueSettlementService,ReferenceSettlementCalculator,ParserRuleConfig,AccountException};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use fresh isolated validation database');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Expected fresh database');$count=0;
function catsql(bool $value,string $message):void{global $count;if(!$value)throw new RuntimeException('FAIL '.$message);$count++;echo 'PASS '.$message.PHP_EOL;}
$store=new MySqlStore();$store->update(function($s){$s=issue_deletion_fixture($s);$s['issueCatalog']['markets']['MACAU']['current']='2026801';return $s;});$clock=fn()=>strtotime('2026-11-28T12:00:00+08:00');
$nullable=$pdo->query("SELECT IS_NULLABLE FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='runtime_issue_catalog_state' AND column_name='current_issue_number'")->fetchColumn();catsql($nullable==='YES','migration026 permits explicit missing current without inventing a replacement');
$settle=new IssueSettlementService($store,$clock);$settle->configure('root','MACAU',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);$settled=$settle->submit('root','MACAU','2026801','SETTLE');$settle->tick();$settle->tick();$audit=$store->read()['settlementOperations'][$settled['id']];catsql($audit['status']==='COMPLETED'&&$audit['total']>0,'actual multi-owner settlement completes before whole-issue removal');
$wallets=$pdo->query('SELECT account_id,available_balance,frozen_balance FROM wallets ORDER BY account_id')->fetchAll(PDO::FETCH_ASSOC);$other=$store->read()['issueCatalog']['markets']['HONGKONG'];
$issueId=(int)$pdo->query("SELECT id FROM issues WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn();catsql((int)$pdo->query("SELECT COUNT(*) FROM draw_results WHERE issue_id=$issueId")->fetchColumn()>0,'actual saved draw exists before cleanup');
$svc=new IssueDeletionService($store,$clock,2);$job=$svc->submit('root','MACAU','2026801','catalog-mysql-key-0001');$svc->tick();$trigger='catalog_delete_final_fault';
try{
 $pdo->exec("CREATE TRIGGER $trigger BEFORE DELETE ON draw_results FOR EACH ROW BEGIN IF OLD.issue_id=$issueId THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='final catalog fault'; END IF; END");
 for($i=0;$i<100;$i++){$svc->tick();$state=$store->read();$task=$state['issueDeletionJobs'][$job['id']];if($task['status']==='FAILED')break;}
 catsql($task['status']==='FAILED'&&$task['completed']<$task['total'],'fault in final draw removal does not commit completed task or final batch cursor');
 catsql(in_array('2026801',array_column($state['issueCatalog']['markets']['MACAU']['items'],'issueNumber'),true),'activity catalog row survives failed final transaction');
 catsql($pdo->query("SELECT current_issue_number FROM runtime_issue_catalog_state WHERE lottery_code='MACAU'")->fetchColumn()==='2026801','SQL current pointer rolls back with failed finalization');
 catsql((int)$pdo->query("SELECT COUNT(*) FROM draw_results WHERE issue_id=$issueId")->fetchColumn()>0,'draw rows roll back with failed task completion');
 catsql((int)$pdo->query("SELECT COUNT(*) FROM runtime_issue_catalog_entries WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()===1,'SQL catalog membership remains after failure');
}finally{$pdo->exec('DROP TRIGGER IF EXISTS '.$trigger);}
$cursor=$task['completed'];$svc->action('root',$job['id'],'retry');for($i=0;$i<100;$i++){$svc->tick();$task=$svc->listing('root','MACAU')[0];if($task['status']==='COMPLETED')break;}
catsql($task['status']==='COMPLETED'&&$task['completed']===$task['total']&&$cursor>0,'retry resumes already committed batches and completes catalog removal');
$reopened=new MySqlStore();$state=$reopened->read();
catsql(!in_array('2026801',array_column($state['issueCatalog']['markets']['MACAU']['items'],'issueNumber'),true),'fresh normalized read cannot recover removed issue from seed or old SQL rows');
catsql($state['issueCatalog']['markets']['MACAU']['current']===null&&$pdo->query("SELECT current_issue_number FROM runtime_issue_catalog_state WHERE lottery_code='MACAU'")->fetchColumn()===null,'JSON and normalized SQL both hold current=NULL');
catsql((int)$pdo->query("SELECT COUNT(*) FROM draw_results WHERE issue_id=$issueId")->fetchColumn()===0,'all published draw versions removed from SQL');
catsql((int)$pdo->query("SELECT COUNT(*) FROM runtime_issue_catalog_entries WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()===0,'normalized active membership removed');
catsql((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE issue_id=$issueId")->fetchColumn()===0,'target normalized orders are absent');
catsql($state['settlementOperations'][$settled['id']]===$audit,'nonzero settled financial audit preserved byte-for-byte');
catsql($pdo->query('SELECT account_id,available_balance,frozen_balance FROM wallets ORDER BY account_id')->fetchAll(PDO::FETCH_ASSOC)===$wallets,'actual wallet balances remain unchanged');
catsql($state['issueCatalog']['markets']['HONGKONG']===$other,'other market normalized schedule and draw remain unchanged');
catsql($state['issueCatalog']['markets']['MACAU']['referenceIssueNumber']==='2026801'&&ParserRuleConfig::identity($state)!=='','rule reference survives with no active current');
$service=new IssueDeletionService($reopened,$clock);catsql($service->submit('root','MACAU','2026801','catalog-mysql-key-0001')['id']===$job['id'],'original request replays the same receipt after a store restart');
$admin=new AdminLotteryService($reopened,$clock);$next=$admin->next('root','MACAU');$saved=$admin->handle('root','POST','next-opening',['issueNumber'=>'2026888','drawAt'=>'2026-11-30T21:30:00+08:00','expectedCurrentIssue'=>null,'expectedRevision'=>$next['revision'],'requestId'=>'mysql-catalog-restore-0001'],['lotteryCode'=>'MACAU'],'127.0.0.1');catsql($saved['issueNumber']==='2026888'&&(new MySqlStore())->read()['issueCatalog']['markets']['MACAU']['current']==='2026888','explicit new issue restores schedule persistently');
catsql((int)$pdo->query("SELECT COUNT(*) FROM draw_results WHERE issue_id=$issueId")->fetchColumn()===0,'later maintenance does not reproject cleared draw');
echo 'PASSED '.$count.' catalog deletion MySQL assertions'.PHP_EOL;
