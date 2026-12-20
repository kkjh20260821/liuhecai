<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickTaskService,OrderLedger,OrderMutationService,OrderReviewService,OrderQuery,IssueCatalog,QuickParseException};

$passed=0;
function zodiac_check(bool $ok,string $label):void { global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n"; }
function zodiac_reject(callable $action,string $message,string $label):void {
    try{$action();}catch(QuickParseException $e){zodiac_check(str_contains($e->getMessage(),$message),$label);return;}
    throw new RuntimeException('Unexpected acceptance: '.$label);
}
$state=JsonStore::seed();
foreach(['MACAU'=>'2026327','HONGKONG'=>'2026123'] as $market=>$issue){$state['issueCatalog']['markets'][$market]['current']=$issue;$state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];}
$person=$state['salespersons'][0];
$evidence=dirname(__DIR__,2).'/docs/evidence/';
$sourceCases=[];
foreach(['quick-trace-boundaries-live-20261124.json','zodiac-package-followup-live-20261124.json'] as $file){
    foreach(json_decode(file_get_contents($evidence.$file),true,512,JSON_THROW_ON_ERROR)['observations'] as $sample)
        if(in_array($sample['sample'],['zodiac','package-six-fraction-trace'],true))$sourceCases[]=$sample;
}
zodiac_check(count($sourceCases)===2,'both independent package trace captures are present');
foreach($sourceCases as $sample){
    $expected=$sample['result']['data'];$actual=QuickTraceService::analyze($state,$person,$sample['input'])['trace'];
    zodiac_check($actual['canonicalCommands']===$expected['canonicalCommands'],$sample['sample'].' canonical amount groups match source');
    zodiac_check($actual['executableTotal']===$expected['executableTotal']&&$actual['executableBetCount']===$expected['executableBetCount'],$sample['sample'].' totals and count match source');
    $a=$actual['parseResult']['clauses'][0];$e=$expected['parseResult']['clauses'][0];
    zodiac_check($a['amountScope']===$e['amountScope']&&$a['unitAmount']===$e['unitAmount'],$sample['sample'].' clause uses per-zodiac package amount');
    foreach(['selectors','expandedNumbers'] as $field){
        $project=fn($rows)=>array_map(fn($row)=>[$row['number']??$row['zodiac'],$row['sourceSelector']??null,$row['source']['start'],$row['source']['end']],$rows);
        zodiac_check($project($a[$field])===$project($e[$field]),$sample['sample'].' '.$field.' preserve source identity and UTF-16 spans');
    }
}
$raw='六肖 鼠牛虎兔龙马 各10.01';
$trace=QuickTraceService::analyze($state,$person,['rawText'=>"😀\r\n香港 ".$raw])['trace'];
zodiac_check($trace['parseResult']['clauses'][0]['selectors'][0]['source']['start']===10,'emoji, CRLF and explicit region keep original selector offset');
zodiac_check($trace['parseResult']['clauses'][0]['region']==='HONG_KONG'&&$trace['executableTotal']===60.06,'explicit region preserves package amount');
zodiac_reject(fn()=>QuickParser::parse($state,$person,['rawText'=>'六肖 鼠牛虎兔龙马 各0.01']),'至少0.01','source HTTP 500 case locally rejects zero-valued items explicitly');
$future=$state;$future['issueCatalog']['markets']['MACAU']=['current'=>'2027001','items'=>[['issueNumber'=>'2027001','status'=>'OPEN']]];
$futurePreview=QuickParser::parse($future,$person,['rawText'=>$raw])['preview'];
zodiac_check(QuickParser::selectorNumbers('马','2027001',$future)===[2,14,26,38], 'annual default advances to goat year instead of reusing the 2026 horse mapping');
zodiac_check($futurePreview['betCount']===24&&$futurePreview['totalAmount']===60.06,'annual mapping changes package count while conserving six zodiac amounts');
zodiac_reject(fn()=>QuickParser::parse($future,$person,['rawText'=>'金各10']),'不受支持','unobserved future five-element mapping remains unavailable');

$path=dirname(__DIR__).'/runtime/verification-zodiac-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$store->update(fn($s)=>$state);
$queue=new QuickTaskService($store);$actions=new OrderMutationService($store);$reviews=new OrderReviewService($store);
$input=['taskId'=>'zodiac_'.bin2hex(random_bytes(12)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>'2026327'];
$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue('demo-account',$input);
$queue->tick();$queue->tick();
zodiac_check(!$store->read()['orders'],'package preview stage writes no partial order');
$queue=new QuickTaskService(new JsonStore($path));$queue->tick();$done=$queue->detail('demo-account',$input['taskId']);
zodiac_check($done['status']==='SUCCESS'&&$done['betCount']===25&&$done['totalAmount']===60.06,'restarted queue commits 25 items and exactly 60.06');
$id=$done['orderId'];$order=OrderLedger::find($store->read(),'demo-account',$id);
zodiac_check(array_sum(array_column($order['items'],'cents'))===6006&&$order['totalAmount']==='60.06','persisted order and item cents agree');
zodiac_check($order['items'][0]['amount']==='2.51'&&$order['items'][1]['amount']==='2.50'&&$order['items'][20]['amount']==='2.01','four- and five-number remainder positions survive persistence');
zodiac_check($queue->enqueue('demo-account',$input)['orderIds']===$done['orderIds']&&count($store->read()['orders'])===1,'retry returns same package order');
$page=OrderQuery::page(OrderLedger::visible($store->read(),'demo-account'),[],'MACAU','2026327');
zodiac_check($page['summary']['amount']==='60.06','authoritative query reads package total');
$actions->deleteItem('demo-account',$id,$order['items'][0]['id'],['requestId'=>'package-delete-0001','expectedRevision'=>0]);
$changed=OrderLedger::find($store->read(),'demo-account',$id);
zodiac_check($changed['totalAmount']==='57.55'&&$changed['items'][0]['id']===$order['items'][1]['id'],'removing remainder item subtracts exact 2.51 and preserves remaining IDs');
$trial=$reviews->trace('demo-account',['orderId'=>$id,'rawText'=>$raw]);
zodiac_check($trial['sourceHasDeletions']&&$trial['executableTotal']===60.06,'reparse exposes deleted source items before regeneration');
$saved=$reviews->save('demo-account',$id,'save-modification',['rawText'=>$raw,'traceCheck'=>$trial['traceCheck'],'requestId'=>'package-restore-0001','acknowledgeSourceDeletions'=>true]);
zodiac_check($saved['totalAmount']===60.06&&count($reviews->items('demo-account',$id))===25,'explicit reparse regenerates package with conserved amount');
$insert=$actions->insertAfter('demo-account',$id,['rawText'=>'一肖 鼠 各10','requestId'=>'package-insert-0001']);
zodiac_check($insert['totalAmount']===40&&$insert['betCount']===4,'insertion shares observed one-zodiac per-number semantics');
$before=$store->read()['orders'];$bad=['taskId'=>'package-small-0001','rawText'=>'六肖 鼠牛虎兔龙马 各0.01','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>'2026327'];
$queue->enqueue('demo-account',$bad);$queue->tick();$queue->tick();
zodiac_check($queue->detail('demo-account',$bad['taskId'])['status']==='FAILED'&&$store->read()['orders']===$before,'zero-allocation task records failure without partial orders');
echo "PASSED $passed zodiac package assertions. Fixture: ".basename($path)."\n";
