<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountStore,MySqlStore,QuickTaskService,IssueCatalog,ParserRuleConfig,ParserRuleRuntime,OrderReviewService};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a fresh dedicated loopback *_validation database');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh validation database');$passed=0;
function sequence_sql_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
$root=new MySqlStore();$owner=AccountDirectory::primary($root->read())['id'];$store=new AccountStore($root,$owner);$queue=new QuickTaskService($store);
$raw='特码01至03包十点零一 合计十点零一';$input=['taskId'=>'sequence-sql-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];
$before=ParserRuleConfig::digest($root->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];
sequence_sql_check(ParserRuleConfig::digest($root->read())===$before,'package preview has no persistent side effects');
$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
sequence_sql_check($task['status']==='SUCCESS'&&$task['betCount']===3&&$task['totalAmount']===10.01,'MySQL task commits one exact package total');
$row=$pdo->query('SELECT raw_text,total_amount,config_snapshot FROM orders')->fetch();
sequence_sql_check($row['raw_text']===$raw&&$row['total_amount']==='10.01'&&json_decode($row['config_snapshot'],true)['parserIdentity']['engineVersion']===ParserRuleRuntime::VERSION,'SQL preserves raw package and current parser identity');
$items=$pdo->query('SELECT selection,gross_amount FROM order_items ORDER BY line_no')->fetchAll();
sequence_sql_check(array_map(fn($r)=>json_decode($r['selection'],true),$items)===[[1],[2],[3]]&&array_column($items,'gross_amount')===['3.34','3.34','3.33'],'normalized item cents preserve remainder order');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
sequence_sql_check((int)$other->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1&&$other->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='10.01','independent connection sees package conservation');
$reopened=new QuickTaskService(new AccountStore(new MySqlStore(),$owner));
sequence_sql_check($reopened->enqueue($owner,$input)['orderIds']===$task['orderIds']&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'reopened store replays task receipt');
$review=new OrderReviewService($store);$replacement='特码040506包二十点零二';$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$replacement]);
$payload=['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'sequence-sql-review-'.bin2hex(random_bytes(6))];$before=ParserRuleConfig::digest($root->read());$trigger='fail_sequence_second';$failed=false;
try{
    $pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON order_items FOR EACH ROW BEGIN IF NEW.line_no=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Sequence second-item fault'; END IF; END");
    try{$review->save($owner,$task['orderId'],'save-modification',$payload);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'Sequence second-item fault');}
    sequence_sql_check($failed&&ParserRuleConfig::digest($root->read())===$before,'second-item SQL fault rolls back state, audit and receipt');
    sequence_sql_check($pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='10.01'&&array_column($pdo->query('SELECT gross_amount FROM order_items ORDER BY line_no')->fetchAll(),'gross_amount')===['3.34','3.34','3.33'],'SQL failure preserves all original remainder items');
}finally{$pdo->exec("DROP TRIGGER IF EXISTS $trigger");}
$saved=$review->save($owner,$task['orderId'],'save-modification',$payload);
sequence_sql_check($saved['totalAmount']===20.02&&$pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='20.02'&&array_column($pdo->query('SELECT gross_amount FROM order_items ORDER BY line_no')->fetchAll(),'gross_amount')===['6.68','6.67','6.67'],'same request retry commits new exact distribution');
$retry=$review->save($owner,$task['orderId'],'save-modification',$payload);
sequence_sql_check(ParserRuleConfig::digest($retry)===ParserRuleConfig::digest($saved)&&count($root->read()['orderRevisions'])===1,'replacement receipt retry has exactly one revision');
$bad=$input;$bad['taskId']='sequence-mismatch-'.bin2hex(random_bytes(6));$bad['rawText']='特码01 02 03包十 合计三十';$bad['previewCheck']=$queue->preview($bad)['previewCheck'];
$queue->enqueue($owner,$bad);for($i=0;$i<3;$i++)$queue->tick();$failed=$queue->detail($owner,$bad['taskId']);
sequence_sql_check($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_TOTAL_REVIEW_REQUIRED'&&$failed['orderIds']===[]&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'worker rejects package declaration mismatch without SQL order');
$replacement='三中三复式01至04包十点零一';$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$replacement]);
$saved=$review->save($owner,$task['orderId'],'save-modification',['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'sequence-compound-'.bin2hex(random_bytes(6))]);
$active=$pdo->prepare('SELECT o.id FROM orders o JOIN runtime_order_links l ON l.order_id=o.id WHERE l.public_id=?');$active->execute([$saved['orderIds'][0]]);
$items=$pdo->prepare('SELECT i.gross_amount FROM order_items i JOIN runtime_order_links l ON l.order_id=i.order_id WHERE l.public_id=? ORDER BY i.line_no');$items->execute([$saved['orderIds'][0]]);
sequence_sql_check($saved['totalAmount']===10.01&&$saved['betCount']===4&&$active->fetchColumn()!==false&&$items->fetchAll(PDO::FETCH_COLUMN)===['2.51','2.50','2.50','2.50'],'different play replacement persists exact four-combination allocation');
$invalid=['taskId'=>'sequence-invalid-'.bin2hex(random_bytes(6)),'rawText'=>'特码5001各10','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];$queue->enqueue($owner,$invalid);for($i=0;$i<3;$i++)$queue->tick();$invalidTask=$queue->detail($owner,$invalid['taskId']);sequence_sql_check($invalidTask['status']==='FAILED'&&(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='RECORDED'")->fetchColumn()===1,'out-of-range compact selection never adds normalized order');

echo 'PASSED '.$passed.' number-sequence MySQL assertions'.PHP_EOL;
