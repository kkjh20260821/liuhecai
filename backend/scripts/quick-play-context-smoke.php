<?php
require __DIR__.'/bootstrap.php';

putenv('DB_DRIVER=json');
$statePath=dirname(__DIR__).'/runtime/verification-quick-play-context-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($statePath);
$service=new app\support\QuickTaskService($store);
$checks=0;$failures=[];
function play_context_check(bool $ok,string $label):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
$state=$store->read();$person=$state['salespersons'][0];$issue=app\support\IssueCatalog::current($state,'MACAU')['issueNumber'];
foreach([
 ['PING_MA','16/28各5米','PING_MA',[7,7]],
 ['PING_TE_WEI','1尾2尾各5米','PING_TE_WEI',[1.8,1.8]],
 ['PING_TE_XIAO','鼠牛各5米','PING_TE_XIAO',[2,2]],
 ['SAN_ZHONG_SAN','01 02 03每组5米','SAN_ZHONG_SAN',[600]],
 ['BU_ZHONG_4','01 02 03 04每组5米','BU_ZHONG_4',[1.8]],
 ['XIAO_LIAN_2','蛇兔每组5米','XIAO_LIAN_2',[4]],
 ['WEI_LIAN_2','1尾2尾每组5米','WEI_LIAN_2',[3]],
] as [$fallback,$raw,$expected,$odds]){
 try{$preview=app\support\QuickParser::parse($state,$person,['rawText'=>$raw,'fallbackPlayCode'=>$fallback])['preview'];play_context_check($preview['playCode']===$expected&&$preview['selectionOdds']===$odds,"$fallback fallback preserves type-specific odds for $raw");}
 catch(Throwable $e){play_context_check(false,"$fallback fallback exception: ".$e->getMessage());}
}
try{$preview=app\support\QuickParser::parse($state,$person,['rawText'=>'特码 16各5米','fallbackPlayCode'=>'PING_MA'])['preview'];play_context_check($preview['playCode']==='TE_MA'&&$preview['selectionOdds']===[47],'explicit text play overrides selected fallback');}
catch(Throwable $e){play_context_check(false,'explicit override exception: '.$e->getMessage());}
try{app\support\QuickParser::parse($state,$person,['rawText'=>'16/28各5米','fallbackPlayCode'=>'UNKNOWN']);play_context_check(false,'invalid fallback play rejected');}
catch(app\support\QuickParseException $e){play_context_check($e->errorCode==='PLAY_INVALID','invalid fallback play rejected');}
$input=['taskId'=>bin2hex(random_bytes(16)),'rawText'=>'16/28各5米','salespersonId'=>null,'fallbackLotteryCode'=>'MACAU','fallbackPlayCode'=>'PING_MA','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue,'autoRegionDetect'=>true];
$input['previewCheck']=$service->preview($input)['previewCheck'];
$trace=app\support\QuickTraceService::analyze($state,$person,['rawText'=>$input['rawText'],'defaultLotteryCode'=>'MACAU','fallbackPlayCode'=>'PING_MA']);
play_context_check($trace['groups'][0]['playCode']==='PING_MA'&&$trace['trace']['canonicalCommands']===['平码 16 28 每注 5元'],'preview trace follows selected fallback');
$service->enqueue('demo-account',$input);for($i=0;$i<4;$i++)$service->tick();$task=$service->detail('demo-account',$input['taskId']);$order=app\support\OrderLedger::find($store->read(),'demo-account',$task['orderId']);
play_context_check($task['status']==='SUCCESS'&&$order['playCode']==='PING_MA'&&array_column($order['items'],'odds')===[7,7],'queued entry persists selected play and its odds snapshot');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}
echo "PASSED $checks quick play-context assertions. Isolated state: ".basename($statePath).PHP_EOL;
