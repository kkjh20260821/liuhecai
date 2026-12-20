<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountStore,MySqlStore,QuickTaskService,IssueCatalog,ParserRuleConfig,ParserRuleRuntime};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a fresh dedicated loopback *_validation database');
$pdo=database_connection();
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh validation database');
$passed=0;
function title_sql_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
$root=new MySqlStore();$owner=AccountDirectory::primary($root->read())['id'];$store=new AccountStore($root,$owner);$queue=new QuickTaskService($store);
$raw="澳门\n特码 01各10\n香港\n特码 02各20";
$input=['taskId'=>'title-sql-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
$before=ParserRuleConfig::digest($root->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];
title_sql_check(ParserRuleConfig::digest($root->read())===$before,'preview does not persist defaults or header metadata');
$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
title_sql_check($task['status']==='SUCCESS'&&count($task['orderIds'])===2&&$task['totalAmount']===30,'MySQL task commits two region groups');
$stmt=$pdo->prepare('SELECT l.public_id,i.lottery_code,i.issue_number,o.raw_text,o.total_amount,o.config_snapshot FROM runtime_order_links l JOIN orders o ON o.id=l.order_id JOIN issues i ON i.id=o.issue_id WHERE l.public_id IN (?,?) ORDER BY i.lottery_code');
$stmt->execute($task['orderIds']);$rows=$stmt->fetchAll();
title_sql_check(count($rows)===2&&array_column($rows,'lottery_code')===['HONGKONG','MACAU']&&array_column($rows,'total_amount')===['20.00','10.00']&&array_column($rows,'raw_text')===[$raw,$raw],'relational orders preserve exact raw headers, regions and amounts');
foreach($rows as $row)title_sql_check($row['issue_number']===IssueCatalog::current($store->read(),$row['lottery_code'])['issueNumber']&&json_decode($row['config_snapshot'],true)['parserIdentity']['engineVersion']===ParserRuleRuntime::VERSION,'relational '.$row['lottery_code'].' issue and semantic engine match snapshot');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
title_sql_check((int)$other->query('SELECT COUNT(*) FROM orders')->fetchColumn()===2&&$other->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='30.00','independent connection sees committed normalized rows');
$reopened=new QuickTaskService(new AccountStore(new MySqlStore(),$owner));
title_sql_check($reopened->enqueue($owner,$input)['orderIds']===$task['orderIds']&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===2,'new store replays original receipt without duplicate SQL orders');

$fault=$input;$fault['taskId']='title-fault-'.bin2hex(random_bytes(6));$queue->enqueue($owner,$fault);$queue->tick();$queue->tick();
title_sql_check($queue->detail($owner,$fault['taskId'])['status']==='PREVIEW','fault task reaches durable precommit stage');
$stateBefore=ParserRuleConfig::digest($root->read());$hkIssue=(int)$pdo->query("SELECT id FROM issues WHERE lottery_code='HONGKONG' AND issue_number='".IssueCatalog::current($store->read(),'HONGKONG')['issueNumber']."'")->fetchColumn();
$trigger='fail_shared_title_hk';$failed=false;
try{
    $pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON orders FOR EACH ROW BEGIN IF NEW.issue_id=$hkIssue THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared-title SQL fault'; END IF; END");
    try{$queue->tick();}catch(PDOException $e){$failed=str_contains($e->getMessage(),'shared-title SQL fault');}
    title_sql_check($failed&&ParserRuleConfig::digest($root->read())===$stateBefore,'second-region SQL fault rolls back task receipt and app_state');
    title_sql_check((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===2&&(int)$pdo->query('SELECT COUNT(*) FROM order_items')->fetchColumn()===2&&(int)$pdo->query('SELECT COUNT(*) FROM runtime_order_links')->fetchColumn()===2,'second-region fault rolls back first-region order, items and public links');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $trigger");}
$queue->tick();$recovered=$queue->detail($owner,$fault['taskId']);
title_sql_check($recovered['status']==='SUCCESS'&&count($recovered['orderIds'])===2&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===4,'same durable task retries atomically after removing injected fault');
title_sql_check($queue->enqueue($owner,$fault)['orderIds']===$recovered['orderIds']&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===4,'lost recovered receipt cannot duplicate either market');
echo 'PASSED '.$passed.' shared-title MySQL assertions'.PHP_EOL;
