<?php
require __DIR__.'/bootstrap.php';
use app\support\{MySqlStore,AdminParserService,ParserRuleConfig,ParserRuleRuntime,QuickParser,AccountException,AccountStore,AccountDirectory,QuickTaskService};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!preg_match('/^dafuhao_parser_[A-Za-z0-9_]+_validation$/D',getenv('DB_NAME')?:''))throw new RuntimeException('Requires dedicated localhost33307 dafuhao_parser_*_validation database');
$token='parser-sql-super';
function parser_sql_rule(string $name='SQL规则'):array{return ['name'=>$name,'category'=>'PLAY_ALIAS','aliases'=>['验算玩法'],'conditionJson'=>'{}','resultType'=>'TE_MA','amountScope'=>'','priority'=>100,'enabled'=>true];}
if(($argv[1]??'')==='--fresh'){
 $state=(new MySqlStore())->read();$business=AccountStore::snapshot($state,AccountDirectory::primary($state)['id']);
 $preview=QuickParser::parse($business,$business['salespersons'][0],['rawText'=>'验算玩法 01 02 各10'])['preview'];
 if($preview['betCount']!==2||$preview['totalAmount']!=20||ParserRuleConfig::identity($business)['generation']!==1)throw new RuntimeException('Fresh parser did not load published snapshot');
 echo 'FRESH_PARSER_OK';return;
}
if(($argv[1]??'')==='--race'){
 try{(new AdminParserService(new MySqlStore()))->handle($token,'POST','rules',parser_sql_rule('并发规则'.$argv[3])+['expectedRevision'=>(int)$argv[2],'requestId'=>$argv[3]]);echo 'COMMITTED';}
 catch(AccountException $e){if($e->errorCode!=='PARSER_CONFIG_CHANGED')throw $e;echo 'CONFLICT';}return;
}
if(($argv[1]??'')==='--scheduled-fresh'){
 $state=(new MySqlStore())->read();$person=$state['salespersons'][0];$at=ParserRuleRuntime::effectiveTimestamp('2030-01-01T00:00:00.500Z');
 $early=QuickParser::parse(ParserRuleRuntime::pin($state,$at-0.001),$person,['rawText'=>'特码 01各10']);
 $active=QuickParser::parse(ParserRuleRuntime::pin($state,$at),$person,['rawText'=>'特码 01各10']);
 if($early['preview']['playCode']!=='TE_MA'||$active['preview']['playCode']!=='PING_MA'||$early['preview']['previewCheck']===$active['preview']['previewCheck'])throw new RuntimeException('Scheduled SQL reload crossed activation boundary');
 echo 'FRESH_SCHEDULED_PARSER_OK';return;
}
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Requires newly migrated empty database; does not reset existing data');
$count=0;function parser_sql_check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
$store=new MySqlStore();$store->update(function($s)use($token){$s['adminSessions'][$token]=['login'=>'parser-sql@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];return $s;});
$other=new MySqlStore();$service=new AdminParserService($store);$before=$store->read();$payload=parser_sql_rule()+['expectedRevision'=>0,'requestId'=>'sql-parser-rule'];
$pdo->exec("CREATE TRIGGER parser_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='parser-test-rejection'");
try{try{$service->handle($token,'POST','rules',$payload);throw new RuntimeException('Expected SQL failure');}catch(PDOException $e){parser_sql_check(str_contains($e->getMessage(),'parser-test-rejection'),'actual rule commit SQL failure reached');}
 parser_sql_check($other->read()==$before,'failed rule transaction preserves config audit receipts and business state');
}finally{$pdo->exec('DROP TRIGGER parser_reject');}
$rule=$service->handle($token,'POST','rules',$payload);$committed=$store->read();
parser_sql_check((new AdminParserService($other))->handle($token,'GET','')['revision']===1,'separate connection sees committed draft');
$mapping=(new AdminParserService($other))->handle($token,'GET','mappings');parser_sql_check($mapping['zodiacSnapshotInSync']&&$mapping['waveSnapshotInSync'],'JSON object key ordering does not break baseline synchronization');
parser_sql_check((new AdminParserService($other))->handle($token,'POST','rules',$payload)==$rule&&$other->read()==$committed,'replayed rule has no second revision or audit');
$gold=$service->handle($token,'POST','gold-tests',['expectedRevision'=>1,'requestId'=>'sql-parser-gold']);parser_sql_check($gold['publishable'],'current draft passes all gold');
$owner=AccountDirectory::primary($store->read())['id'];$businessStore=new AccountStore($store,$owner);$tasks=new QuickTaskService($businessStore);
$old=$tasks->preview(['rawText'=>'01各10']);$taskInput=['rawText'=>'01各10','taskId'=>'mysql-parser-old-task','sourceIssueNumber'=>$old['issueNumber'],'previewCheck'=>$old['previewCheck']];$tasks->enqueue($owner,$taskInput);$tasks->tick();
$publish=['force'=>false,'reason'=>'SQL发布验证','expectedRevision'=>2,'requestId'=>'sql-parser-publish'];$beforePublish=$store->read();
$pdo->exec("CREATE TRIGGER parser_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='parser-test-rejection'");
try{try{$service->handle($token,'POST','publish',$publish);throw new RuntimeException('Expected publication SQL failure');}catch(PDOException $e){parser_sql_check(str_contains($e->getMessage(),'parser-test-rejection'),'actual publication SQL failure reached');}
 parser_sql_check($other->read()==$beforePublish,'failed publication rolls back generation history gold receipts and audit');
}finally{$pdo->exec('DROP TRIGGER parser_reject');}
$published=$service->handle($token,'POST','publish',$publish);$after=$store->read();
parser_sql_check($published['generation']===1&&count($after['parserRuleConfig']['history'])===2,'publication commits one generation and immutable history entry');
parser_sql_check((new AdminParserService($other))->handle($token,'POST','publish',$publish)==$published&&$other->read()==$after,'publication retry does not increment generation');
$tasks->tick();parser_sql_check($tasks->detail($owner,'mysql-parser-old-task')['errorCode']==='QUICK_PREVIEW_CHANGED','persisted old queue rejects new publication identity');
$newPreview=$tasks->preview(['rawText'=>'验算玩法 01 02 各10']);$tasks->enqueue($owner,['rawText'=>'验算玩法 01 02 各10','taskId'=>'mysql-parser-new-task','sourceIssueNumber'=>$newPreview['issueNumber'],'previewCheck'=>$newPreview['previewCheck']]);
for($i=0;$i<3;$i++)$tasks->tick();parser_sql_check($tasks->detail($owner,'mysql-parser-new-task')['status']==='SUCCESS','published identity survives actual MySQL reloads through successful queue');
$recordedOrders=$store->read()['orders'];parser_sql_check(count($recordedOrders)===1&&$recordedOrders[0]['configSnapshot']['parserIdentity']['generation']===1,'recorded order carries immutable publication identity');
$proc=proc_open([PHP_BINARY,__FILE__,'--fresh'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);parser_sql_check(proc_close($proc)===0&&$out==='FRESH_PARSER_OK'&&$err==='','new PHP process executes persisted production snapshot');
$history=$after['parserRuleConfig']['history'];$rollback=$service->handle($token,'POST','versions/rules_baseline/rollback',['expectedRevision'=>3,'requestId'=>'sql-parser-rollback'],['reason'=>'回滚验证原始版本']);
parser_sql_check($rollback['generation']===2&&$store->read()['parserRuleConfig']['history']==$history,'rollback increments generation without editing historical versions');
$revision=$rollback['configRevision'];$children=[];
foreach(['sql-race-a','sql-race-b']as$id){$p=proc_open([PHP_BINARY,__FILE__,'--race',(string)$revision,$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pp,dirname(__DIR__));fclose($pp[0]);$children[]=[$p,$pp];}
$race=[];foreach($children as[$p,$pp]){$race[]=stream_get_contents($pp[1]);$err=stream_get_contents($pp[2]);fclose($pp[1]);fclose($pp[2]);parser_sql_check(proc_close($p)===0&&$err==='','race worker finished without internal error');}sort($race);
parser_sql_check($race===['COMMITTED','CONFLICT']&&$service->handle($token,'GET','')['revision']===$revision+1,'two real processes contend on the same revision; exactly one commits');
$end=$store->read();parser_sql_check($end['orders']==$recordedOrders,'rollback and competing rule edits preserve historical order');
foreach(['salespersons','payments','walletReceipts','members','accountBusiness']as$key)parser_sql_check(($end[$key]??null)==($before[$key]??null),'rule workflow preserves '.$key);
parser_sql_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='parser_reject'")->fetchColumn()===0,'injection trigger removed');
// Additional isolated fixture: exact JSON-column persistence and fresh-process activation, no reset.
$revision=$service->handle($token,'GET','')['revision'];
$schedulePayload=array_replace(parser_sql_rule('SQL定时规则'),['aliases'=>['特码'],'resultType'=>'PING_MA','effectiveTime'=>'2030-01-01T00:00:00.500Z','expectedRevision'=>$revision,'requestId'=>'sql-parser-schedule']);
$scheduled=$service->handle($token,'POST','rules',$schedulePayload);
$sqlConfig=$other->read()['parserRuleConfig'];$found=array_values(array_filter($sqlConfig['draft']['rules'],fn($r)=>$r['id']===$scheduled['id']));
parser_sql_check(count($found)===1&&$found[0]['effectiveTime']==='2030-01-01T00:00:00.500Z','independent SQL connection retains exact scheduled ISO milliseconds');
$store->update(function($s)use($found){$s['parserRuleConfig']['published']['rules']=$found;$s['parserRuleConfig']['generation']++;return $s;});
$proc=proc_open([PHP_BINARY,__FILE__,'--scheduled-fresh'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
parser_sql_check(proc_close($proc)===0&&$out==='FRESH_SCHEDULED_PARSER_OK'&&$err==='','new PHP process executes exact pre/post activation rules from SQL snapshot');
$at=ParserRuleRuntime::effectiveTimestamp($found[0]['effectiveTime']);$earlyTasks=new QuickTaskService(new AccountStore($other,$owner),fn()=>$at-0.001);
$preview=$earlyTasks->preview(['rawText'=>'特码 03各10']);$scheduledInput=['rawText'=>'特码 03各10','taskId'=>'mysql-parser-scheduled-task','sourceIssueNumber'=>$preview['issueNumber'],'previewCheck'=>$preview['previewCheck']];
$earlyTasks->enqueue($owner,$scheduledInput);$earlyTasks->tick();
$activeTasks=new QuickTaskService(new AccountStore(new MySqlStore(),$owner),fn()=>$at);$activeTasks->tick();
parser_sql_check($activeTasks->detail($owner,$scheduledInput['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED'&&$store->read()['orders']==$recordedOrders,'SQL queue cannot reuse earlier activation identity after connection restart');
parser_sql_check(!isset($other->read()['_parserRuntimeNow']),'SQL state never stores ephemeral parser clock');
echo "PASSED $count administrator parser MySQL assertions\n";
