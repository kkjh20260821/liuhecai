<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountStore,MySqlStore,QuickTaskService,IssueCatalog,ParserRuleConfig,OrderReviewService,OrderLedger,QuickParseException,ReferenceSettlementCalculator};
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Fresh dedicated loopback validation database required');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Fresh database required');$count=0;
function isql(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo 'PASS '.$label.PHP_EOL;}
$root=new MySqlStore();$owner=AccountDirectory::primary($root->read())['id'];$store=new AccountStore($root,$owner);$queue=new QuickTaskService($store);$issue=IssueCatalog::current($store->read(),'MACAU')['issueNumber'];
$bad='三中三 假复式 01 02 03 04各10';$review=new OrderReviewService($store);$before=ParserRuleConfig::digest($root->read());$quote=$review->trace($owner,['rawText'=>$bad]);$candidate=$quote['parseResult']['interpretations'][0]??null;
isql($candidate&&$candidate['totalAmount']===40&&$candidate['betCount']===4&&!$quote['saveable']&&ParserRuleConfig::digest($root->read())===$before,'candidate search read leaves app_state and SQL unchanged');
$input=['taskId'=>'interpret-bad-'.bin2hex(random_bytes(6)),'rawText'=>$bad,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();
isql($queue->detail($owner,$input['taskId'])['status']==='FAILED'&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0,'original typo cannot create SQL order');
$input=['taskId'=>'interpret-good-'.bin2hex(random_bytes(6)),'rawText'=>$candidate['interpretedText'],'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
isql($task['status']==='SUCCESS'&&$pdo->query('SELECT total_amount FROM orders')->fetchColumn()==='40.00','explicit interpretation persists40 principal');
isql($pdo->query('SELECT gross_amount FROM order_items ORDER BY line_no')->fetchAll(PDO::FETCH_COLUMN)===array_fill(0,4,'10.00'),'four actual SQL combination items each10');
$other=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
isql($other->query('SELECT raw_text FROM orders')->fetchColumn()===$candidate['interpretedText']&&$other->query('SELECT SUM(gross_amount) FROM order_items')->fetchColumn()==='40.00','independent connection reads explicit source and40 total');
$reopen=new QuickTaskService(new AccountStore(new MySqlStore(),$owner));isql($reopen->enqueue($owner,$input)['orderIds']===$task['orderIds'],'restart replays one original task receipt');
$bad='三中三 复式假 01 02 03 04各20';$before=ParserRuleConfig::digest($root->read());$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$bad]);$candidate=$quote['parseResult']['interpretations'][0];
isql(!$quote['saveable']&&$candidate['totalAmount']===80&&ParserRuleConfig::digest($root->read())===$before,'order-bound candidate80 does not change stored40');
try{$review->save($owner,$task['orderId'],'save-modification',['rawText'=>$bad,'traceCheck'=>$quote['traceCheck']]);isql(false,'original suggestion is not an authorization');}catch(QuickParseException $e){isql($e->errorCode==='TRACE_UNRESOLVED'&&ParserRuleConfig::digest($root->read())===$before,'original suggestion is not an authorization');}
$good=$candidate['interpretedText'];$quote=$review->trace($owner,['orderId'=>$task['orderId'],'rawText'=>$good]);$payload=['rawText'=>$good,'traceCheck'=>$quote['traceCheck'],'requestId'=>'interpret-edit-'.bin2hex(random_bytes(6))];$failed=false;
try{
 $pdo->exec("CREATE TRIGGER fail_interpret_second BEFORE INSERT ON order_items FOR EACH ROW BEGIN IF NEW.line_no=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='interpret second item fault'; END IF; END");
 try{$review->save($owner,$task['orderId'],'save-modification',$payload);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'interpret second item fault');}
 isql($failed&&ParserRuleConfig::digest($root->read())===$before,'second SQL item failure rolls back raw/items/audit/receipt');
 isql($other->query('SELECT total_amount FROM orders')->fetchColumn()==='40.00'&&$other->query('SELECT gross_amount FROM order_items ORDER BY line_no')->fetchAll(PDO::FETCH_COLUMN)===array_fill(0,4,'10.00'),'independent connection retains original40 on failure');
}finally{$pdo->exec('DROP TRIGGER IF EXISTS fail_interpret_second');}
$saved=$review->save($owner,$task['orderId'],'save-modification',$payload);isql($saved['totalAmount']===80&&$other->query('SELECT gross_amount FROM order_items ORDER BY line_no')->fetchAll(PDO::FETCH_COLUMN)===array_fill(0,4,'20.00'),'same request after fault commits four20 items');
isql(ParserRuleConfig::digest($review->save($owner,$task['orderId'],'save-modification',$payload))===ParserRuleConfig::digest($saved)&&count($root->read()['orderRevisions'])===1,'repeated response has one revision and receipt');
$order=OrderLedger::find((new AccountStore(new MySqlStore(),$owner))->read(),$owner,$saved['orderIds'][0]);$result=ReferenceSettlementCalculator::calculate($order,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[1,2,3,8,9,10],'special'=>49],['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS','rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET']);
isql($result['money']['stake']==='80.00'&&$result['winCount']===1,'reopened explicit SQL order settlement uses80 principal and one win');
echo 'PASSED '.$count.' interpretation MySQL assertions'.PHP_EOL;
