<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickTaskService,PlayConfig,IssueCatalog,OrderLedger,OrderReviewService,QuickParseException,ParserRuleConfig};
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
// Explicit 各号 prices every expanded number; the same amount with 各肖 prices each zodiac.
foreach(['鸡鼠龙各号5斤','六合彩 鸡鼠龙各号5斤','鸡鼠龙各号 ５ 斤','鸡鼠龙各号五斤 合计60斤','鸡鼠龙各号5元','鸡鼠龙各号5'] as $raw){
    $parsed=QuickParser::parse($state,$person,['rawText'=>$raw]);
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    $clause=$trace['parseResult']['clauses'][0];
    scopes_check($trace['saveable']&&$clause['amountScope']==='EACH_NUMBER'&&$clause['sourceSpan']['text']===$raw
        &&$parsed['preview']['betCount']===12&&$parsed['preview']['totalAmount']==60
        &&array_column($parsed['groups'][0]['items'],'cents')===array_fill(0,12,500)
        &&array_column($clause['expandedNumbers'],'number')===[10,22,34,46,7,19,31,43,3,15,27,39],$raw.' preserves raw text and prices each number');
}
foreach(["鸡鼠龙各号5斤\\","鸡鼠龙各号5斤\\\r\n"] as $raw){
    $parsed=QuickParser::parse($state,$person,['rawText'=>$raw]);
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    scopes_check($trace['saveable']&&$trace['parseResult']['clauses'][0]['amountScope']==='EACH_NUMBER'
        &&$parsed['preview']['normalizedText']==='鸡鼠龙各号5斤'&&trim($trace['normalizedText'])==='鸡鼠龙各号5斤'
        &&$trace['rawText']===$raw&&$trace['executableBetCount']===12&&$trace['executableTotal']===60
        &&count(array_filter($trace['parseResult']['tokens'],fn($token)=>$token['type']==='NOISE'&&$token['normalizedText']==='LINE_CONTINUATION'&&$token['sourceSpan']['text']==='\\'))===1,
        $raw.' omits terminal continuation symbol from display and retains raw provenance');
}
foreach(['16/28各5米','16 / 28 各 ５ 米','16/28各五米 合计10米'] as $raw){
    $parsed=QuickParser::parse($state,$person,['rawText'=>$raw]);
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    $items=$parsed['groups'][0]['items'];
    scopes_check($trace['saveable']&&$trace['parseResult']['clauses'][0]['amountScope']==='EACH_NUMBER'
        &&$trace['parseResult']['clauses'][0]['sourceSpan']['text']===$raw
        &&array_column($items,'number')===[16,28]&&array_column($items,'cents')===[500,500]
        &&$parsed['preview']['totalAmount']==10&&$trace['executableTotal']==10,$raw.' prices both slash-separated numbers');
}
foreach(['16/28各5米 合计5米','16/28各0米','16/28各5米米','16/28 5米'] as $badPrice){
    scopes_check(!QuickTraceService::analyze($state,$person,['rawText'=>$badPrice])['trace']['saveable'],'reject '.$badPrice);
}
$packedRaw='平龙20元包龙各数5';
$packed=QuickParser::parse($state,$person,['rawText'=>$packedRaw]);
$packedTrace=QuickTraceService::analyze($state,$person,['rawText'=>$packedRaw])['trace'];
$clauses=$packedTrace['parseResult']['clauses'];
scopes_check($packedTrace['saveable']&&$packedTrace['executableTotal']==40&&$packed['preview']['totalAmount']==40&&$packed['preview']['betCount']===5
    &&array_column($packed['groups'],'playCode')===['PING_TE_XIAO','TE_MA']&&array_column($clauses,'amountScope')===['EACH_ZODIAC','EACH_NUMBER'],
    'adjacent 平龙 and 包龙 have independent play and price scopes');
scopes_check(array_column(array_column($clauses,'sourceSpan'),'text')===['平龙20元','包龙各数5']
    &&array_map(fn($c)=>scopes_selector($c['selectors'][0]),$clauses)===[['龙',[1,2]],['龙',[6,7]]]
    &&array_column($clauses[1]['expandedNumbers'],'number')===[3,15,27,39],'both 龙 selectors retain their own source and expansion');
$explicit=QuickTraceService::analyze($state,$person,['rawText'=>"平特肖龙20元\n特码龙各数5"])['trace'];
scopes_check($packedTrace['canonicalCommands']===$explicit['canonicalCommands']&&count($packedTrace['canonicalCommands'])===2,'mixed shorthand has the same canonical commands as explicit plays');
foreach(['平龙20元 包龙各数5','平龙20元，包 龙 各号5斤',"平龙20元\n包龙各数5米",'平龙20元包龙各数5 合计40元'] as $raw){
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    scopes_check($trace['saveable']&&$trace['canonicalCommands']===$explicit['canonicalCommands'],$raw.' keeps both prices');
}
foreach([['平龙20元',1,20],['包龙各数5',4,20],['平虎10元包马各号2米',6,20],['龙包5',4,5]] as [$raw,$count,$total]){
    $trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
    scopes_check($trace['saveable']&&$trace['executableBetCount']===$count&&$trace['executableTotal']==$total,$raw.' correct count and price');
}
$rotated=$state;$rotated['zodiacConfigs'][2026]=['yearZodiac'=>'龙','revision'=>1];
$custom=ParserRuleConfig::published($rotated);
$mapped=QuickParser::parse(ParserRuleConfig::withSnapshot($rotated,$custom),$person,['rawText'=>$packedRaw]);
scopes_check(array_column($mapped['groups'][1]['items'],'number')===[1,13,25,37,49]&&$mapped['preview']['totalAmount']==45,'包龙 follows the published annual mapping');
$custom['numberSetMappings'][]=['propertyKey'=>'龙','displayName'=>'龙','enabled'=>false,'aliases'=>[]];
scopes_check(!QuickTraceService::analyze(ParserRuleConfig::withSnapshot($rotated,$custom),$person,['rawText'=>$packedRaw])['trace']['saveable'],'包龙 cannot override disabled mapping');
foreach(['平龙20元包龙各数','平龙20元包龙各数0','平龙20元包龙5','平龙20元包龙各数5 合计25元','平龙20元包龙各数5米米'] as $badPrice){
    scopes_check(!QuickTraceService::analyze($state,$person,['rawText'=>$badPrice])['trace']['saveable'],'reject '.$badPrice);
}
foreach(['PING_TE_XIAO','TE_MA'] as $disabledCode){
    $restricted=$person;
    foreach($restricted['playConfigs'] as &$config)if($config['playCode']===$disabledCode)$config['allowed']=false;unset($config);
    try{QuickParser::parse($state,$restricted,['rawText'=>$packedRaw]);scopes_check(false,'disabled '.$disabledCode);}
    catch(QuickParseException $e){scopes_check($e->errorCode==='PLAY_DISABLED','mixed shorthand checks '.$disabledCode.' permission');}
}
$perZodiac=QuickParser::parse($state,$person,['rawText'=>'鸡鼠龙各肖5斤']);
scopes_check($perZodiac['segments'][0]['amountScope']==='EACH_ZODIAC'&&$perZodiac['preview']['totalAmount']==15,'各肖 still prices three zodiac packages');
$mixed=QuickParser::parse($state,$person,['rawText'=>'鸡鼠龙各号5斤，马各号2斤']);
scopes_check($mixed['preview']['betCount']===17&&$mixed['preview']['totalAmount']==70,'second price applies to all five numbers of the year zodiac');
$mismatch=QuickTraceService::analyze($state,$person,['rawText'=>'鸡鼠龙各号5斤 合计15斤'])['trace'];
scopes_check(!$mismatch['saveable'],'mismatched 斤 total does not override per-number stakes');
$tailSequence=QuickParser::parse($state,$person,['rawText'=>'平特尾 10 每注10'])['preview'];scopes_check($tailSequence['betCount']===2&&$tailSequence['totalAmount']==20,'source-confirmed compact tails split 1 and0 instead of rejecting a fictional tail10');
// Current source confirms pure PING_MA zodiac aliases; mixed numeric/zodiac selectors still reject.
foreach(['特码 01 各尾10','平码 鼠07 各肖10','特码 01 每注0','特码 01 每注0.001','鸡鼠龙各号0斤','鸡鼠龙各号5公斤','鸡5斤','平特肖 鸡鼠龙各号5斤'] as $invalid){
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
$input=['taskId'=>'scope-'.bin2hex(random_bytes(8)),'rawText'=>$packedRaw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];
$input['previewCheck']=$queue->preview($input)['previewCheck'];
$queue->enqueue('demo-account',$input);$queue->tick();$queue->tick();$queue->tick();
$done=$queue->detail('demo-account',$input['taskId']);
$orders=array_map(fn($id)=>OrderLedger::find($store->read(),'demo-account',$id),$done['orderIds']);
scopes_check($done['status']==='SUCCESS'&&$done['betCount']===5&&$done['totalAmount']===40&&count($orders)===2,'queue saves 平龙 and 包龙 as two orders');
scopes_check(array_map(fn($o)=>array_column($o['items'],'cents'),$orders)===[[2000],[500,500,500,500]]
    &&array_column($orders[1]['items'],'number')===[3,15,27,39],'stored 龙 prices and numbers match preview');
echo "PASSED $passed scopes assertions; ".count($failures).' failed. Fixture: '.basename($path)."\n";
exit($failures?1:0);
