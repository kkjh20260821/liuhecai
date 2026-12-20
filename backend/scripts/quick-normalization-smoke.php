<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickTaskService,PlayConfig,IssueCatalog,OrderLedger,OrderReviewService,QuickParseException};
putenv('DB_DRIVER=json');
$passed=0;$failures=[];
function normalization_check(bool $ok,string $label):void {global $passed,$failures;if(!$ok){$failures[]=$label;echo "FAIL $label\n";}else{$passed++;echo "PASS $label\n";}}
function normalization_span(array $span):array{return [$span['start'],$span['end']];}
function normalization_clauses(array $clauses):array {
    return array_map(fn($clause)=>[
        $clause['play'],$clause['amountScope'],$clause['unitAmount'],$clause['betCount'],$clause['totalAmount'],normalization_span($clause['sourceSpan']),
        array_map(fn($row)=>[$row['number']??$row['zodiac']??$row['tail'],normalization_span($row['source'])],$clause['selectors']),
        array_map(fn($row)=>[$row['number'],$row['sourceSelector'],normalization_span($row['source'])],$clause['expandedNumbers'])
    ],$clauses);
}
$state=JsonStore::seed();$fixtures=0;
$fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText'];
foreach(['quick-normalization-live-20261125.json','quick-normalization-followup-live-20261125.json'] as $file){
    $document=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);
    $issue=$document['issue']['result']['data']['issueNumber'];
    $state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
    foreach($document['observations'] as $sample){
        $fixtures++;$expected=$sample['result']['data'];$person=$state['salespersons'][0];
        try{
            if(isset($sample['input']['defaultLotteryCode'])){
                $actual=QuickTraceService::analyze($state,$person,$sample['input'])['trace'];
                normalization_check([$actual['executableTotal'],$actual['executableBetCount'],$actual['parseResult']['status'],$actual['normalizedText']]===[$expected['executableTotal'],$expected['executableBetCount'],$expected['parseResult']['status'],$expected['normalizedText']],$sample['sample'].' status, amount, count and normalized text');
                normalization_check(normalization_clauses($actual['parseResult']['clauses'])===normalization_clauses($expected['parseResult']['clauses']),$sample['sample'].' selectors and source ranges');
                normalization_check($actual['canonicalCommands']===$expected['canonicalCommands'],$sample['sample'].' canonical commands');
                $edits=fn($rows)=>array_map(fn($row)=>[$row['type'],$row['originalText'],$row['normalizedText'],normalization_span($row['sourceSpan'])],$rows);
                normalization_check($edits($actual['parseResult']['normalizationEdits'])===$edits($expected['parseResult']['normalizationEdits']),$sample['sample'].' normalization edits');
            }else{
                $person['playConfigs']=PlayConfig::defaults();unset($person['configs']);
                foreach($person['playConfigs'] as &$config)if($config['playCode']===$expected['playCode']){
                    $config['odds']=$config['variantCode']==='B'?$expected['oddsB']:$expected['odds'];$config['rebateRate']=$expected['rebateRate'];
                }unset($config);
                $person['shareRate']=$expected['shareRate'];$person['rebateEnabled']=true;
                $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];
                $different=array_values(array_filter($fields,fn($field)=>($actual[$field]??null)!=($expected[$field]??null)));
                normalization_check(!$different,$sample['sample'].' source preview fields'.($different?' mismatch='.implode(',',$different):''));
            }
        }catch(Throwable $error){normalization_check(false,$sample['sample'].': '.$error->getMessage());}
    }
}
normalization_check($fixtures===11,'all 9 preview and 2 trace captures were checked');
if($failures){echo 'FAILED '.count($failures)." source checks\n";exit(1);}

$raw="😀\r\n特码 ０１ 01 每个号码１０.２５\n辛苦了";
$person=$state['salespersons'][0];$trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
normalization_check($trace['parseResult']['clauses'][0]['selectors'][0]['source']===['start'=>7,'end'=>9,'text'=>'０１'],'UTF-16 range remains bound to original width after emoji and CRLF');
normalization_check(count(array_filter($trace['parseResult']['warnings'],fn($row)=>$row['type']==='DUPLICATE_NUMBER'))===1,'mixed-width duplicate remains two items with a warning');
$annotations=array_column($trace['parseResult']['unresolvedBlocks'],'sourceSpan');
$reviewed=QuickTraceService::analyze($state,$person,['rawText'=>$raw,'annotations'=>$annotations])['trace'];
normalization_check($reviewed['saveable']&&$reviewed['executableTotal']===20.5,'exact original note annotations work after width conversion');
foreach(['特码 ５０ 各10','特码 01 每个号码０','特码 01 每个数０.００１','特码 01 各１０．２５'] as $invalid){
    try{QuickParser::parse($state,$person,['rawText'=>$invalid]);normalization_check(false,'reject '.$invalid);}catch(QuickParseException){normalization_check(true,'reject '.$invalid);}
}
$path=dirname(__DIR__).'/runtime/verification-normalization-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$store->update(fn($s)=>$state);$queue=new QuickTaskService($store);
$input=['taskId'=>'width-'.bin2hex(random_bytes(8)),'rawText'=>'特码 ０１ ０２ 每个号码１０.２５','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($state,'MACAU')['issueNumber']];
$before=$store->read();$input['previewCheck']=$queue->preview($input)['previewCheck'];
normalization_check($store->read()===$before,'preview leaves authoritative store unchanged');
$queue->enqueue('demo-account',$input);$queue->tick();$queue->tick();
$queue=new QuickTaskService(new JsonStore($path));$queue->tick();$done=$queue->detail('demo-account',$input['taskId']);
normalization_check($done['status']==='SUCCESS'&&$done['betCount']===2&&$done['totalAmount']===20.5,'queue resumes and commits two items with exact amount');
$order=OrderLedger::find($store->read(),'demo-account',$done['orderId']);
normalization_check($order['rawText']===$input['rawText']&&array_sum(array_column($order['items'],'cents'))===2050,'persisted source text and item cents are preserved');
normalization_check($queue->enqueue('demo-account',$input)['orderIds']===$done['orderIds']&&count($store->read()['orders'])===1,'replayed task returns the original order');
$reviews=new OrderReviewService($store);$replacement='特码 ０２ 每个数１５.５０';$quoted=$reviews->trace('demo-account',['orderId'=>$done['orderId'],'rawText'=>$replacement]);
$saved=$reviews->save('demo-account',$done['orderId'],'save-modification',['rawText'=>$replacement,'traceCheck'=>$quoted['traceCheck'],'requestId'=>'width-review-0001']);
normalization_check($saved['totalAmount']===15.5&&OrderLedger::find($store->read(),'demo-account',$done['orderId'])['rawText']===$replacement,'source modification persists width input with recalculated amount');
echo "PASSED $passed normalization assertions; ".count($failures).' failed. Fixture: '.basename($path)."\n";
exit($failures?1:0);
