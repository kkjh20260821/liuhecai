<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountStore,MySqlStore,QuickTaskService,IssueCatalog,ParserRuleConfig,ParserRuleRuntime,OrderReviewService};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a fresh dedicated loopback *_validation database');
$pdo=database_connection();
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh validation database');
$passed=0;
function compound_sql_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
$root=new MySqlStore();$owner=AccountDirectory::primary($root->read())['id'];$store=new AccountStore($root,$owner);$queue=new QuickTaskService($store);
$raw='三中三 复式01 01 02 03 04各10';$input=['taskId'=>'compound-sql-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
$before=ParserRuleConfig::digest($root->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];
compound_sql_check(ParserRuleConfig::digest($root->read())===$before,'compound preview does not persist defaults');
$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
compound_sql_check($task['status']==='SUCCESS'&&$task['betCount']===4&&$task['totalAmount']===40,'MySQL task computes four deduplicated combinations');
$sqlRow=$pdo->query('SELECT raw_text,total_amount,config_snapshot FROM orders')->fetch();
compound_sql_check($sqlRow['raw_text']===$raw&&$sqlRow['total_amount']==='40.00'&&json_decode($sqlRow['config_snapshot'],true)['parserIdentity']['engineVersion']===ParserRuleRuntime::VERSION,'SQL order preserves original duplicate text, exact total and v6 identity');
$sqlItems=$pdo->query('SELECT selection,gross_amount FROM order_items ORDER BY line_no')->fetchAll();
compound_sql_check(array_map(fn($row)=>json_decode($row['selection'],true),$sqlItems)===[[1,2,3],[1,2,4],[1,3,4],[2,3,4]]&&array_column($sqlItems,'gross_amount')===array_fill(0,4,'10.00'),'normalized item selection and decimal cents match authoritative pool plan');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
compound_sql_check((int)$other->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1&&$other->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='40.00','independent connection observes committed order and four items');
$reopened=new QuickTaskService(new AccountStore(new MySqlStore(),$owner));
compound_sql_check($reopened->enqueue($owner,$input)['orderIds']===$task['orderIds']&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'new store reuses original task receipt without duplicate order');
$review=new OrderReviewService($store);$replacement='三中三 复试05 06 07 08各20';$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$replacement]);
compound_sql_check($quote['saveable']&&$quote['executableTotal']===80,'compound replacement quote is executable');
$payload=['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'compound-sql-review-'.bin2hex(random_bytes(6))];
$before=ParserRuleConfig::digest($root->read());$trigger='fail_compound_fourth';$failed=false;
try{
    $pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON order_items FOR EACH ROW BEGIN IF NEW.line_no=4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='compound fourth-item fault'; END IF; END");
    try{$review->save($owner,$task['orderId'],'save-modification',$payload);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'compound fourth-item fault');}
    compound_sql_check($failed&&ParserRuleConfig::digest($root->read())===$before,'fourth-item SQL failure rolls back replacement state, audit and receipt');
    compound_sql_check($pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='40.00'&&$pdo->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='40.00'&&(int)$pdo->query('SELECT COUNT(*) FROM order_items')->fetchColumn()===4,'fault preserves original normalized header and all four items');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $trigger");}
$saved=$review->save($owner,$task['orderId'],'save-modification',$payload);
compound_sql_check($saved['totalAmount']===80&&$saved['betCount']===4&&$pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='80.00'&&$pdo->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='80.00','same replacement retry commits all four new amounts');
$retried=$review->save($owner,$task['orderId'],'save-modification',$payload);
if(ParserRuleConfig::digest($retried)!==ParserRuleConfig::digest($saved))echo json_encode(['first'=>$saved,'retry'=>$retried],JSON_UNESCAPED_UNICODE).PHP_EOL;
compound_sql_check(ParserRuleConfig::digest($retried)===ParserRuleConfig::digest($saved)&&count($root->read()['orderRevisions'])===1,'lost save receipt cannot create another revision or SQL order');
$bad='三中三01 02 03 04各10 复式05 06 07 08各20';$quote=$review->trace($owner,['orderId'=>$saved['orderIds'][0],'rawText'=>$bad]);$before=ParserRuleConfig::digest($root->read());
compound_sql_check(!$quote['saveable']&&!$quote['executable']&&$quote['executableTotal']===0&&ParserRuleConfig::digest($root->read())===$before,'late marker has zero execution plan and no database mutation');
echo 'PASSED '.$passed.' compound MySQL assertions'.PHP_EOL;
