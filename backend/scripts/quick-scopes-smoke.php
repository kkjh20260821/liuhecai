<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickTaskService,PlayConfig,IssueCatalog,OrderLedger,OrderReviewService,QuickParseException};
putenv('DB_DRIVER=json');
$passed=0;$failures=[];
function scopes_check(bool $ok,string $label):void {global $passed,$failures;if(!$ok){$failures[]=$label;echo "FAIL $label\n";}else{$passed++;echo "PASS $label\n";}}
function scopes_span(array $span):array{return [$span['start'],$span['end']];}
function scopes_selector(array $selector):array {
    return [isset($selector['members'])?array_map('scopes_selector',$selector['members']):($selector['number']??$selector['zodiac']??$selector['tail']),scopes_span($selector['source'])];
}
function scopes_clauses(array $clauses):array {
    return array_map(fn($c)=>[
        $c['play'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],$c['status'],scopes_span($c['sourceSpan']),
        array_map('scopes_selector',$c['selectors']),
        array_map(fn($r)=>[$r['number'],$r['sourceSelector'],scopes_span($r['source'])],$c['expandedNumbers']),
        array_map('scopes_span',$c['contextEvidence']??[]),
        array_map(fn($r)=>[$r['type'],scopes_span($r['sourceSpan'])],$c['warnings'])
    ],$clauses);
}
$state=JsonStore::seed();$fixtures=0;$documents=[];
$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);
foreach(['quick-scopes-live-20261125.json','quick-scopes-followup-live-20261125.json'] as $file){
    $documents[]=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);
}
// Set account-specific pricing from observed single-play responses before checking mixed-play output.
foreach($documents as $document)foreach($document['observations'] as $sample){
    if(isset($sample['input']['defaultLotteryCode']))continue;
    $expected=$sample['result']['data'];
    foreach($person['playConfigs'] as &$config)if($config['playCode']===$expected['playCode']){
        $config['odds']=$config['variantCode']==='B'?$expected['oddsB']:$expected['odds'];$config['rebateRate']=$expected['rebateRate'];
    }unset($config);
    $person['shareRate']=$expected['shareRate'];$person['rebateEnabled']=true;
}
$fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText'];
foreach($documents as $document){
    $issue=$document['issue']['result']['data']['issueNumber'];
    $state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
    foreach($document['observations'] as $sample){
        $fixtures++;$expected=$sample['result']['data'];
        try{
            if(isset($sample['input']['defaultLotteryCode'])){
                $analyzed=QuickTraceService::analyze($state,$person,$sample['input']);$actual=$analyzed['trace'];
                $project=fn($r)=>[$r['executableTotal'],$r['executableBetCount'],$r['parseResult']['status'],$r['parseResult']['blockCount'],$r['parseResult']['recognizedBetCount'],$r['parseResult']['recognizedAmount']];
                scopes_check($project($actual)===$project($expected),$sample['sample'].' status, totals and recognized amounts');
                scopes_check(scopes_clauses($actual['parseResult']['clauses'])===scopes_clauses($expected['parseResult']['clauses']),$sample['sample'].' clauses, selectors, expansion, context and source ranges');
                scopes_check($actual['canonicalCommands']===$expected['canonicalCommands'],$sample['sample'].' canonical commands');
                $replayed=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);
                $items=fn($groups)=>array_map(fn($group)=>[$group['playCode'],array_map(fn($item)=>[$item['label'],$item['cents']],$group['items'])],$groups);
                scopes_check($items($replayed['groups'])===$items($analyzed['groups']),$sample['sample'].' canonical commands replay identical selections and amounts');
            }else{
                $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];
                $different=array_values(array_filter($fields,fn($field)=>($actual[$field]??null)!=($expected[$field]??null)));
                scopes_check(!$different,$sample['sample'].' source preview fields'.($different?' mismatch='.implode(',',$different):''));
            }
        }catch(Throwable $error){scopes_check(false,$sample['sample'].': '.$error->getMessage());}
    }
}
scopes_check($fixtures===20,'all 10 preview and 10 trace captures checked');
if($failures){echo 'FAILED '.count($failures)." source checks\n";exit(1);}

$raw="😀\r\n特码 ０１ 每注１０.２５ ０２ 每注２０.５０";
$trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
scopes_check(array_column($trace['parseResult']['clauses'],'totalAmount')===[10.25,20.5],'fullwidth multi-amount clauses keep separate prices');
scopes_check($trace['parseResult']['clauses'][1]['selectors'][0]['source']===['start'=>18,'end'=>20,'text'=>'０２'],'later clause source remains original UTF-16 after emoji and CRLF');
$tailSequence=QuickParser::parse($state,$person,['rawText'=>'平特尾 10 每注10'])['preview'];scopes_check($tailSequence['betCount']===2&&$tailSequence['totalAmount']==20,'source-confirmed compact tails split 1 and0 instead of rejecting a fictional tail10');
// Current source confirms pure PING_MA zodiac aliases; mixed numeric/zodiac selectors still reject.
foreach(['特码 01 各尾10','平码 鼠07 各肖10','特码 01 每注0','特码 01 每注0.001'] as $invalid){
    try{QuickParser::parse($state,$person,['rawText'=>$invalid]);scopes_check(false,'reject '.$invalid);}catch(QuickParseException){scopes_check(true,'reject '.$invalid);}
}
$bad=QuickTraceService::analyze($state,$person,['rawText'=>'特码 01 每注10 50 每注20']);
scopes_check(!$bad['trace']['executable']&&!$bad['groups'],'invalid later amount group cannot leak earlier line items into a save plan');
$restricted=$person;
foreach($restricted['playConfigs'] as &$config)if($config['playCode']==='TE_MA')$config['allowed']=false;unset($config);
try{QuickParser::parse($state,$restricted,['rawText'=>'平特肖 鼠 各肖10 牛 各肖20']);scopes_check(false,'mixed fallback permission');}catch(QuickParseException $e){scopes_check($e->errorCode==='PLAY_DISABLED','mixed zodiac fallback checks destination play permission');}

$path=dirname(__DIR__).'/runtime/verification-scopes-'.bin2hex(random_bytes(6)).'.json';
$state['salespersons'][0]=$person;$store=new JsonStore($path);$store->update(fn($s)=>$state);$queue=new QuickTaskService($store);
$input=['taskId'=>'scope-'.bin2hex(random_bytes(8)),'rawText'=>'平特肖 鼠 各肖10 牛 各肖20','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];
$before=$store->read();$input['previewCheck']=$queue->preview($input)['previewCheck'];
scopes_check($store->read()===$before,'preview leaves store unchanged');
$queue->enqueue('demo-account',$input);$queue->tick();$queue->tick();
$queue=new QuickTaskService(new JsonStore($path));$queue->tick();$done=$queue->detail('demo-account',$input['taskId']);
scopes_check($done['status']==='SUCCESS'&&$done['betCount']===5&&$done['totalAmount']===30&&count($done['orderIds'])===2,'queue persists mixed zodiac fallback as two orders');
$orders=array_map(fn($id)=>OrderLedger::find($store->read(),'demo-account',$id),$done['orderIds']);
scopes_check(array_map(fn($o)=>array_column($o['items'],'cents'),$orders)===[[1000],[500,500,500,500]],'authoritative stored amounts match source grouping');
scopes_check($queue->enqueue('demo-account',$input)['orderIds']===$done['orderIds']&&count($store->read()['orders'])===2,'queue replay does not duplicate orders');
$reviews=new OrderReviewService($store);$id=$done['orderId'];
$ambiguous='三中三 01 02 03 04 每组10';$quoted=$reviews->trace('demo-account',['orderId'=>$id,'rawText'=>$ambiguous]);
$before=$store->read();
try{$reviews->save('demo-account',$id,'save-modification',['rawText'=>$ambiguous,'traceCheck'=>$quoted['traceCheck']]);scopes_check(false,'ambiguous modification blocked');}catch(QuickParseException $e){scopes_check($e->errorCode==='TRACE_UNRESOLVED'&&$store->read()===$before,'ambiguous modification preserves old orders and audit');}
$replacement='三中三 01 02 03 每组10 04 05 06 每组20';$quoted=$reviews->trace('demo-account',['orderId'=>$id,'rawText'=>$replacement]);
$saved=$reviews->save('demo-account',$id,'save-modification',['rawText'=>$replacement,'traceCheck'=>$quoted['traceCheck'],'requestId'=>'scope-review-0001']);
$order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);
scopes_check($saved['totalAmount']===30&&$saved['betCount']===2&&array_column($order['items'],'cents')===[1000,2000],'explicit combination groups atomically replace both original orders');
scopes_check(count(OrderLedger::visible($store->read(),'demo-account'))===1&&count($store->read()['orderRevisions'])===1,'whole source replacement retains one visible order and one audit');
echo "PASSED $passed scopes assertions; ".count($failures).' failed. Fixture: '.basename($path)."\n";
exit($failures?1:0);
