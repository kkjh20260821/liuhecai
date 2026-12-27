<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,PlayConfig,IssueCatalog,QuickTaskService,OrderLedger,QuickParseException,ParserRuleRuntime,ParserRuleConfig,OrderReviewService};

$checks=0;$failures=[];
function compound_check(bool $ok,string $label):void {global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function compound_span(array $span):array{return [$span['start'],$span['end']];}
function compound_selector(array $s):array{
    if(isset($s['bankers'])||isset($s['drags']))return ['drag',array_map('compound_selector',$s['bankers']??[]),array_map('compound_selector',$s['drags']??[]),compound_span($s['source'])];
    if(isset($s['members']))return ['members',array_map('compound_selector',$s['members']),compound_span($s['source'])];
    return [$s['number']??$s['zodiac']??$s['tail']??$s['property']??null,compound_span($s['source'])];
}
function compound_clauses(array $clauses):array{return array_map(fn($c)=>[
    $c['play'],$c['region'],$c['status'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],
    compound_span($c['sourceSpan']),array_map('compound_selector',$c['selectors']),array_map('compound_span',$c['contextEvidence']),array_map(fn($w)=>[$w['type'],compound_span($w['sourceSpan'])],$c['warnings'])
],$clauses);}
$root=dirname(__DIR__,2);$samples=[];$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);
$markets=[];
foreach(['quick-compound-live-20261127.json','quick-compound-followup-live-20261127.json','quick-compound-boundaries-live-20261127.json','quick-compound-late-boundaries-live-20261127.json'] as $file){
    $d=json_decode(file_get_contents($root.'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);
    $markets['MACAU']=$d['issue']['result']['data']['issueNumber'];
    foreach($d['observations'] as $sample){
        $samples[]=$sample;if($sample['status']!==200)continue;$data=$sample['result']['data'];
        if(isset($sample['input']['defaultLotteryCode']))continue;
        $market=QuickParser::market($data['lotteryCode']);$markets[$market]=$data['issueNumber'];
        foreach($data['bookingIssues']??[] as $code=>$issue)$markets[QuickParser::market($code)]=$issue;
        if($data['playCode']==='MIXED')continue;
        foreach($person['playConfigs'] as &$config)if($config['playCode']===$data['playCode']){
            $config['odds']=$config['variantCode']==='B'?$data['oddsB']:$data['odds'];$config['rebateRate']=$data['rebateRate'];
        }unset($config);$person['shareRate']=$data['shareRate'];$person['rebateEnabled']=true;
    }
}
foreach($markets as $market=>$issue)$state['issueCatalog']['markets'][$market]=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
foreach($samples as $sample){
    $name=$sample['sample'];$expected=$sample['result']['data']??null;
    try{
        if(isset($sample['input']['defaultLotteryCode'])){
            $out=QuickTraceService::analyze($state,$person,$sample['input']);$actual=$out['trace'];
            $project=fn($v)=>[$v['executableTotal'],$v['executableBetCount'],$v['parseResult']['status'],$v['parseResult']['unrecognizedCount']];
            compound_check($project($actual)===$project($expected),$name.' trace totals/status');
            if($project($actual)!==$project($expected))echo json_encode(['expectedTotals'=>$project($expected),'actualTotals'=>$project($actual)],JSON_UNESCAPED_UNICODE).PHP_EOL;
            $a=compound_clauses($actual['parseResult']['clauses']);$e=compound_clauses($expected['parseResult']['clauses']);
            compound_check($a===$e,$name.' clauses/selection/context UTF16 ranges');
            if($a!==$e)echo json_encode(['expected'=>$e,'actual'=>$a],JSON_UNESCAPED_UNICODE).PHP_EOL;
            compound_check($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' canonical commands');
            $unresolved=fn($v)=>array_map(fn($b)=>[$b['reason'],compound_span($b['sourceSpan'])],$v['parseResult']['unresolvedBlocks']);
            compound_check($unresolved($actual)===$unresolved($expected),$name.' unresolved boundaries');
            // Canonical commands independently re-enter the strict parser.
            if($actual['canonicalCommands']){
                $replay=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);
                compound_check($replay['preview']['betCount']===$actual['executableBetCount']&&$replay['preview']['totalAmount']===$actual['executableTotal'],$name.' strict canonical replay');
            }
        }else{
            $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];if($sample['status']!==200)throw new RuntimeException('Expected source rejection');
            $fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText','bookingIssues'];
            $different=array_values(array_filter($fields,fn($f)=>($actual[$f]??null)!=($expected[$f]??null)));
            compound_check(!$different,$name.' preview source fields'.($different?' differences='.implode(',',$different):''));
        }
    }catch(QuickParseException $e){compound_check($sample['status']!==200&&$e->errorCode===$sample['result']['code'],$name.' expected source rejection');}catch(Throwable $e){compound_check(false,$name.' exception '.$e->getMessage());}
}
compound_check(count($samples)===28,'all28 independently captured preview/trace cases used');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}

$postfixRaw='蛇兔虎猴鼠猪复式四连每组30';
$postfix=QuickParser::parse($state,$person,['rawText'=>$postfixRaw]);
$postfixTrace=QuickTraceService::analyze($state,$person,['rawText'=>$postfixRaw])['trace'];
$postfixClause=$postfixTrace['parseResult']['clauses'][0];$postfixItems=$postfix['groups'][0]['items'];
compound_check($postfix['preview']['playCode']==='XIAO_LIAN_4'&&$postfix['preview']['betCount']===15&&$postfix['preview']['totalAmount']==450
    &&$postfixTrace['saveable']&&$postfixClause['amountScope']==='EACH_COMBINATION'&&$postfixClause['unitAmount']==30
    &&$postfixClause['betCount']===15&&$postfixClause['totalAmount']==450,'postfix 四连 prices six choose four at 30 per group');
$expectedPools=['蛇兔虎猴','蛇兔虎鼠','蛇兔虎猪','蛇兔猴鼠','蛇兔猴猪','蛇兔鼠猪','蛇虎猴鼠','蛇虎猴猪','蛇虎鼠猪','蛇猴鼠猪',
    '兔虎猴鼠','兔虎猴猪','兔虎鼠猪','兔猴鼠猪','虎猴鼠猪'];
compound_check(array_map(fn($item)=>implode('',$item['selection']),$postfixItems)===$expectedPools
    &&array_column($postfixItems,'cents')===array_fill(0,15,3000),'exact 15 unique four-zodiac selections and unit amounts');
$tokens=array_column($postfixTrace['parseResult']['tokens'],'sourceSpan','type');
compound_check($postfixClause['sourceSpan']['text']===$postfixRaw&&array_column(array_column($postfixClause['selectors'],'source'),'text')===['蛇','兔','虎','猴','鼠','猪']
    &&compound_span($tokens['POOL_MARKER'])===[6,8]&&compound_span($tokens['PLAY'])===[8,10]&&$tokens['PLAY']['text']==='四连','postfix play and pool marker preserve original spans');
$replay=QuickTraceService::analyze($state,$person,['rawText'=>implode("\n",$postfixTrace['canonicalCommands'])]);
compound_check($replay['trace']['saveable']&&$replay['groups'][0]['items']===$postfixItems,'canonical replay keeps the explicit pool and all 15 selections');
foreach([['蛇、兔、虎、猴、鼠、猪 复式 四连 每组 ３０元',15,450],['鼠牛虎兔龙复式四肖连每注2米',5,10],['蛇兔虎猴复式四连每组10',1,10],
    [$postfixRaw.' 合计450元',15,450],[$postfixRaw."\n16/28各5米",17,460]] as [$raw,$count,$total]){
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    compound_check($trace['saveable']&&$trace['executableBetCount']===$count&&$trace['executableTotal']==$total,'postfix pricing '.str_replace("\n",' / ',$raw));
}
foreach(['蛇兔虎复式四连每组30','蛇兔虎蛇复式四连每组30','蛇兔虎猴鼠猪四连每组30','蛇兔虎猴复式四连每组0','蛇兔虎猴复式四连每组',
    '蛇兔虎猴狗猫复式四连每组30','01 02 03 04复式四连每组30','特码'.$postfixRaw,$postfixRaw.' 合计30元'] as $bad){
    compound_check(!QuickTraceService::analyze($state,$person,['rawText'=>$bad])['trace']['saveable'],'reject '.$bad);
}
$restricted=$person;
foreach($restricted['playConfigs'] as &$config)if($config['playCode']==='XIAO_LIAN_4')$config['allowed']=false;unset($config);
try{QuickParser::parse($state,$restricted,['rawText'=>$postfixRaw]);compound_check(false,'disabled 四肖连 rejected');}
catch(QuickParseException $e){compound_check($e->errorCode==='PLAY_DISABLED','postfix shorthand checks 四肖连 permission');}

// Isolated JSON persistence and gate checks; source calls never create orders.
$state['salespersons'][0]=$person;$path=dirname(__DIR__).'/runtime/verification-compound-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
try{
    $queue=new QuickTaskService($store);$raw='三中三 复式01 01 02 03 04各10';
    $input=['taskId'=>'compound-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$markets['MACAU']];
    $before=$store->read();$quoted=$queue->preview($input);$input['previewCheck']=$quoted['previewCheck'];
    compound_check($quoted['betCount']===4&&$quoted['totalAmount']===40&&$store->read()===$before,'pool dedup preview is exact and read-only');
    $queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$done=$queue->detail('demo-account',$input['taskId']);
    compound_check($done['status']==='SUCCESS'&&$done['betCount']===4&&$done['totalAmount']===40&&count($done['orderIds'])===1,'declared pool persists one four-combination order');
    $order=OrderLedger::find($store->read(),'demo-account',$done['orderId']);
    compound_check(array_column($order['items'],'label')===['01,02,03','01,02,04','01,03,04','02,03,04']&&array_column($order['items'],'cents')===[1000,1000,1000,1000]&&$order['rawText']===$raw,'authoritative combinations dedup calculation while preserving raw duplicate');
    compound_check($queue->enqueue('demo-account',$input)['orderIds']===$done['orderIds']&&count($store->read()['orders'])===1,'same task receipt cannot double a compound order');
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];$clause=$trace['parseResult']['clauses'][0];
    compound_check($trace['saveable']&&count($clause['selectors'])===5&&count(array_filter($clause['warnings'],fn($w)=>$w['type']==='COMPOUND_POOL_DUPLICATE_REMOVED'))===1,'trace retains five original selectors and exact duplicate warning');
    compound_check(array_column(array_column($clause['selectors'],'source'),'text')===['01','01','02','03','04'],'original duplicate source occurrences survive combination dedup');
    $reviews=new OrderReviewService($store);$replacement='三中三 复试05 06 07 08各20';$quoted=$reviews->trace('demo-account',['orderId'=>$done['orderId'],'rawText'=>$replacement]);
    compound_check($quoted['saveable']&&$quoted['executableTotal']===80,'declared variant authorizes an exact replacement quote');
    $payload=['rawText'=>$replacement,'traceCheck'=>$quoted['traceCheck'],'requestId'=>'compound-replace-'.bin2hex(random_bytes(6))];
    $saved=$reviews->save('demo-account',$done['orderId'],'save-modification',$payload);
    compound_check($saved['totalAmount']===80&&$saved['betCount']===4,'verified replacement changes all four combination amounts atomically');
    compound_check($reviews->save('demo-account',$done['orderId'],'save-modification',$payload)===$saved&&count($store->read()['orderRevisions'])===1,'lost replacement receipt replays without a second revision');
    $late='三中三 01 02 03 04各10 复式05 06 07 08各20';$quoted=$reviews->trace('demo-account',['orderId'=>$saved['orderIds'][0],'rawText'=>$late]);$before=$store->read();
    compound_check(!$quoted['saveable']&&!$quoted['executable']&&$quoted['executableTotal']===0&&count($quoted['parseResult']['clauses'])===2,'late marker retains diagnostics but clears whole execution');
    try{$reviews->save('demo-account',$saved['orderIds'][0],'save-modification',['rawText'=>$late,'traceCheck'=>$quoted['traceCheck']]);compound_check(false,'late marker save rejected');}
    catch(QuickParseException $e){compound_check($e->errorCode==='TRACE_UNRESOLVED'&&$store->read()===$before,'late marker save cannot mutate prior order or audit');}
    $implicit=QuickTraceService::analyze($state,$person,['rawText'=>'三中三 01 02 03 04各10'])['trace'];
    compound_check(!$implicit['saveable']&&$implicit['parseResult']['status']==='AMBIGUOUS'&&$implicit['executableTotal']===40,'unmarked pool remains tentative after declared-pool support');
    try{QuickParser::parse($state,$person,['rawText'=>'三中三复式01拖01 02 03各10']);compound_check(false,'banker overlap rejected');}
    catch(QuickParseException){compound_check(true,'declaration cannot bypass banker/drag overlap validation');}
    $stale=$input;$stale['taskId']='old-compound-'.bin2hex(random_bytes(6));unset($stale['previewCheck']);$queue->enqueue('demo-account',$stale);
    $store->update(function($s)use($stale){$s['quickTasks'][hash('sha256','demo-account:'.$stale['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261127-v5';return $s;});$queue->tick();
    compound_check($queue->detail('demo-account',$stale['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','v5 queued work cannot acquire v6 pool semantics');
    $postfixInput=['taskId'=>'zodiac-'.bin2hex(random_bytes(6)),'rawText'=>$postfixRaw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$markets['MACAU']];
    $postfixInput['previewCheck']=$queue->preview($postfixInput)['previewCheck'];$queue->enqueue('demo-account',$postfixInput);
    for($i=0;$i<3;$i++)$queue->tick();$done=$queue->detail('demo-account',$postfixInput['taskId']);
    compound_check($done['status']==='SUCCESS'&&count($done['orderIds'])===1&&$done['betCount']===15&&$done['totalAmount']===450,'postfix 四连 persists one 15-combination order');
    $order=OrderLedger::find($store->read(),'demo-account',$done['orderId']);
    compound_check($order['rawText']===$postfixRaw&&$order['playCode']==='XIAO_LIAN_4'&&array_column($order['items'],'selection')===array_column($postfixItems,'selection')
        &&array_column($order['items'],'cents')===array_fill(0,15,3000),'persisted 四肖连 selections and cents match preview');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$checks.' compound source and state assertions'.PHP_EOL;
exit($failures?1:0);
