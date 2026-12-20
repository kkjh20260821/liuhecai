<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/issue-settlement-fixture.php';
use app\support\{MySqlStore,IssueSettlementService,ReferenceSettlementCalculator,ParserRuleConfig};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated fresh loopback validation database');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Expected fresh database');$count=0;
function sqlscheck(bool $ok,string $msg):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$msg);$count++;echo 'PASS '.$msg.PHP_EOL;}
$store=new MySqlStore();$store->update('issue_settlement_fixture');$clock=fn()=>strtotime('2026-11-28T12:00:00+08:00');$service=new IssueSettlementService($store,$clock);
$service->configure('root','MACAU',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);sqlscheck((int)$pdo->query('SELECT revision FROM local_settlement_policies')->fetchColumn()===1,'explicit policy stored in same database');
$t=$service->submit('root','MACAU','2026801','SETTLE','sql-settlement-0001');$service->tick();sqlscheck($pdo->query('SELECT status FROM local_settlement_operations')->fetchColumn()==='RUNNING','job transition persists to SQL operation table');
$before=$store->read();$trigger='fail_settlement_second_account';
try{
 $pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON local_settlement_account_totals FOR EACH ROW BEGIN IF NEW.owner_public_id='settlement-child' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='settlement child total fault'; END IF; END");
 $service->tick();$failed=$service->detail('root','MACAU',$t['id']);
 sqlscheck($failed['status']==='FAILED'&&$store->read()['orders']===$before['orders']&&$store->read()['accountBusiness']===$before['accountBusiness'],'account-total SQL fault rolls back all accounts original order state');
 sqlscheck((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='SETTLED' OR payout_amount IS NOT NULL OR settlement_amount IS NOT NULL")->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM local_settlement_order_results')->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM local_settlement_account_totals')->fetchColumn()===0,'SQL failure leaves no partial money, result rows or totals');
 sqlscheck($pdo->query("SELECT status FROM issues WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()==='CLOSED','SQL issue also stays closed after failed transaction');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $trigger");}
$retry=$service->submit('root','MACAU','2026801','SETTLE');$service->tick();$service=new IssueSettlementService(new MySqlStore(),$clock);$service->tick();$done=$service->detail('root','MACAU',$t['id']);
sqlscheck($retry['id']===$t['id']&&$done['status']==='COMPLETED'&&$done['completed']===3,'same task resumes after removed fault and process reopen');
sqlscheck((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='SETTLED'")->fetchColumn()===3&&(int)$pdo->query("SELECT COUNT(*) FROM order_items WHERE status='SETTLED'")->fetchColumn()===3,'all normalized headers and items become settled together');
$money=$pdo->query('SELECT payout_amount,settlement_amount FROM orders ORDER BY order_number')->fetchAll();
sqlscheck(in_array('-9.60',array_column($money,'settlement_amount'),true)&&$pdo->query('SELECT SUM(payout_amount) FROM orders')->fetchColumn()==='940.00'&&$pdo->query('SELECT SUM(settlement_amount) FROM orders')->fetchColumn()==='911.20','negative losing settlement and aggregate payout remain exact SQL decimals');
sqlscheck((int)$pdo->query('SELECT COUNT(*) FROM local_settlement_order_results')->fetchColumn()===3&&(int)$pdo->query('SELECT COUNT(*) FROM local_settlement_account_totals')->fetchColumn()===2,'per-order original/result and two owner totals are durable');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);sqlscheck($other->query("SELECT status FROM local_settlement_operations WHERE action='SETTLE'")->fetchColumn()==='COMPLETED'&&$other->query("SELECT status FROM issues WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()==='SETTLED','independent connection confirms final operation and issue commit');
$before=ParserRuleConfig::digest($store->read());$replay=$service->submit('root','MACAU','2026801','SETTLE');$service->tick();sqlscheck($replay['id']===$t['id']&&ParserRuleConfig::digest($store->read())===$before,'completed retry has zero ledger and audit changes');
$u=$service->submit('root','MACAU','2026801','UNDO');$service->tick();$undoTrigger='fail_settlement_undo_header';
try{
 $pdo->exec("CREATE TRIGGER $undoTrigger BEFORE UPDATE ON orders FOR EACH ROW BEGIN IF OLD.status='SETTLED' AND NEW.status='RECORDED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='undo header fault'; END IF; END");$service->tick();
 sqlscheck($service->detail('root','MACAU',$u['id'])['status']==='FAILED'&&(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='SETTLED'")->fetchColumn()===3&&$pdo->query("SELECT status FROM issues WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()==='SETTLED','undo header SQL fault preserves entire original committed settlement');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $undoTrigger");}
$service->submit('root','MACAU','2026801','UNDO');$service->tick();$service->tick();sqlscheck($service->detail('root','MACAU',$u['id'])['status']==='COMPLETED'&&(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='RECORDED' AND payout_amount IS NULL AND settlement_amount IS NULL AND settled_at IS NULL")->fetchColumn()===3,'same undo retry restores all original financial nulls');
sqlscheck((int)$pdo->query('SELECT COUNT(*) FROM local_settlement_order_results')->fetchColumn()===3&&$pdo->query("SELECT status FROM local_settlement_operations WHERE action='SETTLE'")->fetchColumn()==='UNDONE','undo retains original detailed settlement audit');
sqlscheck($pdo->query("SELECT status FROM issues WHERE lottery_code='MACAU' AND issue_number='2026801'")->fetchColumn()==='CLOSED'&&$service->detail('root','MACAU',$u['id'])['accountTotals']['demo-account']['playerNetCents']==='-45080','issue closes with exact reversed accounting receipt');
$before=ParserRuleConfig::digest($store->read());$late=(new IssueSettlementService(new MySqlStore(),$clock))->submit('root','MACAU','2026801','SETTLE','sql-settlement-0001');sqlscheck($late['status']==='UNDONE'&&$late['id']===$t['id']&&ParserRuleConfig::digest($store->read())===$before,'persistent request key rejects a delayed pre-undo award replay after reopening store');
echo 'PASSED '.$count.' issue settlement MySQL assertions'.PHP_EOL;
