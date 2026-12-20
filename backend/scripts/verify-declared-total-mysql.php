<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountStore,MySqlStore,QuickTaskService,IssueCatalog,ParserRuleConfig,ParserRuleRuntime,OrderReviewService};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a fresh dedicated loopback *_validation database');
$pdo=database_connection();
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh validation database');
$passed=0;
function total_sql_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
$root=new MySqlStore();$owner=AccountDirectory::primary($root->read())['id'];$store=new AccountStore($root,$owner);$queue=new QuickTaskService($store);
$raw='特码01各0.1 02各0.2 合计0.30';$input=['taskId'=>'declared-total-sql-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
$before=ParserRuleConfig::digest($root->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];
total_sql_check(ParserRuleConfig::digest($root->read())===$before,'declared-total preview does not persist defaults');
$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
total_sql_check($task['status']==='SUCCESS'&&$task['betCount']===2&&$task['totalAmount']===0.3,'MySQL task computes two exact decimal items');
$sqlRow=$pdo->query('SELECT raw_text,total_amount,config_snapshot FROM orders')->fetch();
total_sql_check($sqlRow['raw_text']===$raw&&$sqlRow['total_amount']==='0.30'&&json_decode($sqlRow['config_snapshot'],true)['parserIdentity']['engineVersion']===ParserRuleRuntime::VERSION,'SQL order preserves original declaration, exact total and v7 identity');
$sqlItems=$pdo->query('SELECT selection,gross_amount FROM order_items ORDER BY line_no')->fetchAll();
total_sql_check(array_map(fn($row)=>json_decode($row['selection'],true),$sqlItems)===[[1],[2]]&&array_column($sqlItems,'gross_amount')===['0.10','0.20'],'normalized item selections preserve exact decimal amounts');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
total_sql_check((int)$other->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1&&$other->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='0.30','independent connection observes committed order and two items');
$reopened=new QuickTaskService(new AccountStore(new MySqlStore(),$owner));
total_sql_check($reopened->enqueue($owner,$input)['orderIds']===$task['orderIds']&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'new store reuses original task receipt without duplicate order');
$review=new OrderReviewService($store);$replacement='特码01各10 02各20 合计30';$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$replacement]);
total_sql_check($quote['saveable']&&$quote['executableTotal']===30,'declared-total replacement quote is executable');
$payload=['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'declared-total-sql-review-'.bin2hex(random_bytes(6))];
$before=ParserRuleConfig::digest($root->read());$trigger='fail_declared_total_second';$failed=false;
try{
    $pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON order_items FOR EACH ROW BEGIN IF NEW.line_no=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='total second-item fault'; END IF; END");
    try{$review->save($owner,$task['orderId'],'save-modification',$payload);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'total second-item fault');}
    total_sql_check($failed&&ParserRuleConfig::digest($root->read())===$before,'second-item SQL failure rolls back replacement state, audit and receipt');
    total_sql_check($pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='0.30'&&$pdo->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='0.30'&&(int)$pdo->query('SELECT COUNT(*) FROM order_items')->fetchColumn()===2,'fault preserves original normalized header and all two items');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $trigger");}
$saved=$review->save($owner,$task['orderId'],'save-modification',$payload);
total_sql_check($saved['totalAmount']===30&&$saved['betCount']===2&&$pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='30.00'&&$pdo->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='30.00','same replacement retry commits all two new amounts');
$retried=$review->save($owner,$task['orderId'],'save-modification',$payload);
if(ParserRuleConfig::digest($retried)!==ParserRuleConfig::digest($saved))echo json_encode(['first'=>$saved,'retry'=>$retried],JSON_UNESCAPED_UNICODE).PHP_EOL;
total_sql_check(ParserRuleConfig::digest($retried)===ParserRuleConfig::digest($saved)&&count($root->read()['orderRevisions'])===1,'lost save receipt cannot create another revision or SQL order');
$bad='特码01各10 02各20 合计31';$quote=$review->trace($owner,['orderId'=>$saved['orderIds'][0],'rawText'=>$bad]);$before=ParserRuleConfig::digest($root->read());
total_sql_check(!$quote['saveable']&&$quote['executable']&&$quote['executableTotal']===30&&$quote['parseResult']['status']==='AMBIGUOUS'&&ParserRuleConfig::digest($root->read())===$before,'mismatch retains actual amount and blocks saving and no database mutation');
$badTask=$input;$badTask['taskId']='mismatch-sql-'.bin2hex(random_bytes(6));$badTask['rawText']=$bad;$badTask['previewCheck']=$queue->preview($badTask)['previewCheck'];
$queue->enqueue($owner,$badTask);for($i=0;$i<3;$i++)$queue->tick();$failed=$queue->detail($owner,$badTask['taskId']);
total_sql_check($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_TOTAL_REVIEW_REQUIRED'&&$failed['orderIds']===[]&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1&&$pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='30.00','SQL worker rejects mismatched declaration with no extra normalized order');
echo 'PASSED '.$passed.' declared-total MySQL assertions'.PHP_EOL;
