<?php
require __DIR__.'/bootstrap.php';

use app\support\{JsonStore,AccountStore,AccountDirectory,ParserRuleConfig,ParserRuleRuntime,QuickParser,QuickTraceService,QuickTaskService,AdminParserService,AdminRegressionService,QuickParseException,AccountException,IssueCatalog};

// Deterministic, isolated parser clocks. No sleeps, source requests, preview mutations or seed reset.
putenv('DB_DRIVER=json');$passed=0;$paths=[];$sequence=0;
function schedule_check(bool $ok,string $message): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$message);$passed++;echo 'PASS '.$message.PHP_EOL;}
function schedule_reject(callable $run,string $code,string $message): void {
    try{$run();}catch(QuickParseException|AccountException $e){schedule_check($e->errorCode===$code,$message);return;}
    throw new RuntimeException('Expected '.$code.': '.$message);
}
function schedule_store(array $state): JsonStore {
    global $paths;$path=dirname(__DIR__).'/runtime/verification-parser-scheduling-'.bin2hex(random_bytes(8)).'.json';$paths[]=$path;
    $store=new JsonStore($path);$store->update(fn($s)=>$state);return $store;
}
function schedule_write(AdminParserService $service,string $path,array $body=[]): array {
    global $sequence;return $service->handle('schedule-admin','POST',$path,$body+['expectedRevision'=>$service->handle('schedule-admin','GET','')['revision'],'requestId'=>'schedule-parser-'.++$sequence]);
}
function schedule_regression(AdminRegressionService $service,string $path,array $body=[],array $query=[]): array {
    global $sequence;if(in_array($path,['','run-period'],true))$body['expectedRevision']=$service->handle('schedule-admin','GET','')['revision'];
    return $service->handle('schedule-admin','POST',$path,$body+['requestId'=>'schedule-regression-'.++$sequence],$query);
}

try {
    $instant=ParserRuleRuntime::effectiveTimestamp('2030-01-01T00:00:00.500Z');$before=$instant-0.001;$after=$instant;
    schedule_check($instant===ParserRuleRuntime::effectiveTimestamp('2030-01-01T08:00:00.500+08:00'),'timezone offsets refer to the same millisecond');
    foreach(['2030-02-30T00:00:00Z','2030-01-01T24:00:00Z','2030-01-01T00:00:60Z','2030-01-01T00:00:00+14:01','2030-01-01T00:00:00+99:00','2030-01-01T00:00:00','not-a-date',0,false,[]] as $invalid){
        try{ParserRuleRuntime::effectiveTimestamp($invalid);throw new RuntimeException('Invalid time accepted');}
        catch(InvalidArgumentException){schedule_check(true,'invalid calendar/time/zone/type rejected');}
    }
    $state=JsonStore::seed();$config=ParserRuleConfig::get($state);
    $rule=['id'=>'scheduled-play','name'=>'定时平码','category'=>'PLAY_ALIAS','aliases'=>['特码'],'conditionJson'=>'{}','resultType'=>'PING_MA','amountScope'=>'','priority'=>100,'enabled'=>true,'effectiveTime'=>'2030-01-01T00:00:00.500Z','description'=>'隔离定时回归'];
    $config['published']['rules']=[$rule];$state['parserRuleConfig']=$config;$person=$state['salespersons'][0];
    $raw='特码 01 02各10';$early=ParserRuleRuntime::pin($state,$before);$active=ParserRuleRuntime::pin($state,$after);
    $first=QuickParser::parse($early,$person,['rawText'=>$raw]);$second=QuickParser::parse($active,$person,['rawText'=>$raw]);
    schedule_check($first['preview']['playCode']==='TE_MA'&&$second['preview']['playCode']==='PING_MA','rule activates exactly at millisecond boundary, never at rounded second');
    schedule_check($first['preview']['totalAmount']===20&&$second['preview']['totalAmount']===20&&$first['preview']['previewCheck']!==$second['preview']['previewCheck'],'unchanged money cannot reuse preview with changed play');
    schedule_check(ParserRuleConfig::identity($early)['snapshotHash']===ParserRuleConfig::identity($active)['snapshotHash']&&ParserRuleConfig::identity($early)['activationHash']!==ParserRuleConfig::identity($active)['activationHash'],'immutable snapshot hash stays stable while activation identity changes');
    $traceBefore=QuickTraceService::analyze($early,$person,['rawText'=>$raw])['trace'];$traceAfter=QuickTraceService::analyze($active,$person,['rawText'=>$raw])['trace'];
    schedule_check($traceBefore['traceCheck']!==$traceAfter['traceCheck']&&$traceBefore['ruleSetVersion']!==$traceAfter['ruleSetVersion'],'source trace proof and displayed rule version change at activation');
    $disabled=$active;$disabled['parserRuleConfig']['published']['rules'][0]['enabled']=false;
    schedule_check(QuickParser::parse($disabled,$person,['rawText'=>$raw])['preview']['playCode']==='TE_MA','disabled scheduled rule never activates');

    // Queue at all three durable stages, with and without a client preview proof.
    foreach([0,1,2] as $ticks)foreach([false,true] as $withPreview){
        $store=schedule_store($state);$owner=AccountDirectory::primary($state)['id'];$account=new AccountStore($store,$owner);$now=$before;
        $queue=new QuickTaskService($account,function()use(&$now){return $now;});
        $input=['taskId'=>'scheduled-task-'.++$sequence,'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($account->read(),'MACAU')['issueNumber']];
        if($withPreview)$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue($owner,$input);
        for($i=0;$i<$ticks;$i++)$queue->tick();$now=$after;
        $restarted=new QuickTaskService(new AccountStore(new JsonStore($paths[array_key_last($paths)]),$owner),fn()=>$after);$restarted->tick();
        $failed=$restarted->detail($owner,$input['taskId']);
        schedule_check($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_PREVIEW_CHANGED'&&$store->read()['orders']===[],'activation rejects stage '.$ticks.' queue '.($withPreview?'with':'without').' preview after restart');
        schedule_check(!isset($store->read()['_parserRuntimeNow']),'ephemeral parser clock never persists into queue root');
    }
    // Old preview submitted only after activation is also rejected on processing.
    $store=schedule_store($state);$owner=AccountDirectory::primary($state)['id'];$queue=new QuickTaskService(new AccountStore($store,$owner),fn()=>$after);
    $input=['taskId'=>'scheduled-old-preview','rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($state,'MACAU')['issueNumber'],'previewCheck'=>$first['preview']['previewCheck']];
    $queue->enqueue($owner,$input);$queue->tick();$queue->tick();
    schedule_check($queue->detail($owner,$input['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED'&&$store->read()['orders']===[],'post-activation enqueue cannot reuse pre-activation preview');
    $input['taskId']='scheduled-fresh-preview';$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();
    $order=$store->read()['orders'][0];schedule_check($queue->detail($owner,$input['taskId'])['status']==='SUCCESS'&&$order['playCode']==='PING_MA'&&$order['configSnapshot']['parserIdentity']['activationHash']===ParserRuleConfig::identity($active)['activationHash'],'fresh preview commits actual activated play with exact identity');

    $adminState=JsonStore::seed();$adminState['adminCredentials'][hash('sha256','schedule@example.test')]=['login'=>'schedule@example.test','id'=>'schedule-admin','version'=>1,'passwordHash'=>password_hash('Isolated_only_123',PASSWORD_BCRYPT),'roles'=>['SUPER_ADMIN'],'permissions'=>[],'status'=>'ENABLED'];
    $adminState['adminSessions']['schedule-admin']=['login'=>'schedule@example.test','credentialVersion'=>1,'roles'=>['SUPER_ADMIN'],'permissions'=>[],'expiresAt'=>time()+3600];
    $store=schedule_store($adminState);$now=$before;$admin=new AdminParserService($store,function()use(&$now){return $now;});
    $draft=array_diff_key($rule,['id'=>true]);schedule_write($admin,'rules',$draft);$gold=schedule_write($admin,'gold-tests');
    schedule_check($gold['publishable']&&$gold['binding']['activationHash']===ParserRuleRuntime::activationHash(['rules'=>[$rule]],$before),'gold binding captures current activation set');
    $now=$after;schedule_reject(fn()=>schedule_write($admin,'publish',['force'=>false,'reason'=>'边界验证']),'PARSER_GOLD_REQUIRED','activation boundary invalidates cached publication gold');
    schedule_write($admin,'gold-tests');$publication=schedule_write($admin,'publish',['force'=>false,'reason'=>'重新核对后发布']);
    schedule_check($publication['generation']===1&&QuickParser::parse(ParserRuleRuntime::pin($store->read(),$after),$person,['rawText'=>$raw])['preview']['playCode']==='PING_MA','fresh gold authorizes scheduled publication without changing historical snapshots');
    schedule_check(!isset($store->read()['_parserRuntimeNow']),'admin parser clock is never stored in business root');
    $saved=$store->read();foreach(['2030-02-30T00:00:00Z','2030-01-01T00:00:00+15:00'] as $invalid){
        try{schedule_write($admin,'rules',array_replace($draft,['effectiveTime'=>$invalid]));throw new RuntimeException('Invalid API date accepted');}
        catch(InvalidArgumentException){schedule_check($store->read()===$saved,'invalid admin date leaves all state and receipts unchanged');}
    }

    // Long-running regression uses the original activation instant and becomes historical after the boundary.
    $now=$before;$regression=new AdminRegressionService($store,function()use(&$now){return $now;});
    $caseInput=['rawText'=>$raw,'lotteryCode'=>'MACAU','issueNumber'=>'2026001'];
    $caseOne=schedule_regression($regression,'',$caseInput);$caseTwo=schedule_regression($regression,'',$caseInput);
    schedule_regression($regression,'run-period',['issueNumber'=>'2026001'],['progressId'=>'schedule-period-first']);$regression->tick();
    $now=$after;$restarted=new AdminRegressionService(new JsonStore($paths[array_key_last($paths)]),fn()=>$after);$restarted->tick();
    $job=$restarted->handle('schedule-admin','GET','progress/schedule-period-first');
    schedule_check($job['state']==='COMPLETED'&&$job['completed']===2&&$job['stale']===1,'regression resumes at captured instant and flags post-boundary result stale');
    schedule_check($job['items'][0]['actual']['clauses'][0]['play']==='TE_MA'&&$job['items'][1]['actual']['clauses'][0]['play']==='TE_MA','all regression cases execute original activation snapshot across restart');
    $detail=$restarted->handle('schedule-admin','GET',$caseOne['id']);schedule_check($detail['latestStale'],'earlier regression result also reads as stale after activation');
    $fresh=schedule_regression($restarted,$caseTwo['id'].'/inspect',['referenceYear'=>$caseTwo['referenceYear'],'yearZodiac'=>$caseTwo['yearZodiac']]);
    schedule_check($fresh['actual']['clauses'][0]['play']==='PING_MA'&&$fresh['parserIdentity']['activationHash']!==$job['items'][0]['parserIdentity']['activationHash'],'new regression inspection uses activated rule and new identity');
    schedule_check(!isset($store->read()['_parserRuntimeNow'])&&$store->read()['orders']===[],'regression clock and cases never mutate business orders');
    echo "PASSED $passed parser scheduling assertions".PHP_EOL;
} finally {foreach($paths as $path)if(is_file($path))unlink($path);}
