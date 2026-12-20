<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$passed=0;
function trace_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function trace_reject(callable $call,string $code,string $label):void {try{$call();throw new RuntimeException('Unexpected acceptance: '.$label);}catch(app\support\QuickParseException $e){trace_check($e->errorCode===$code,$label.' ['.$e->errorCode.']');}}
$state=app\support\JsonStore::seed();
foreach(['MACAU'=>'2026327','HONGKONG'=>'2026123'] as $market=>$issue){$state['issueCatalog']['markets'][$market]['current']=$issue;$state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];}
$person=$state['salespersons'][0];$sourcePassed=0;
foreach(glob(dirname(__DIR__,2).'/docs/evidence/quick-trace-*-20261124.json') as $file){
    $document=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    foreach($document['observations']??[] as $sample){
        $expected=$sample['result']['data']??null;
        if($sample['status']!==200){trace_reject(fn()=>app\support\QuickTraceService::analyze($state,$person,$sample['input']),$sample['result']['code'],'source '.$sample['sample']);$sourcePassed++;continue;}
        $actual=app\support\QuickTraceService::analyze($state,$person,$sample['input'])['trace'];
        foreach(['executable','executableTotal','executableBetCount'] as $field)trace_check($actual[$field]===$expected[$field],'source '.$sample['sample'].' '.$field);
        trace_check($actual['parseResult']['status']===$expected['parseResult']['status'],'source '.$sample['sample'].' status');$sourcePassed++;
    }
}
trace_check($sourcePassed===13,'13 source trace projections, including zodiac-package expansion');
$raw="😀\r\n特码 01 01 各10\n辛苦了";
$trace=app\support\QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
trace_check($trace['parseResult']['clauses'][0]['sourceSpan']['start']===4,'UTF-16 span preserves emoji and CRLF');
trace_check($trace['parseResult']['clauses'][0]['selectors'][1]['source']['start']===10,'duplicate selector points at its own source occurrence');
trace_check(count(array_filter($trace['parseResult']['warnings'],fn($w)=>$w['type']==='DUPLICATE_NUMBER'))===1,'duplicate retained with warning');
trace_check($trace['executable'] && !$trace['saveable'] && $trace['executableTotal']===20,'partial explanation does not authorize saving unresolved content');
$annotations=array_map(fn($b)=>$b['sourceSpan'],$trace['parseResult']['unresolvedBlocks']);
$reviewed=app\support\QuickTraceService::analyze($state,$person,['rawText'=>$raw,'annotations'=>$annotations])['trace'];
trace_check($reviewed['saveable'] && $reviewed['executableTotal']===20,'exact boundary annotations remove only unresolved notes');
trace_reject(fn()=>app\support\QuickTraceService::analyze($state,$person,['rawText'=>$raw.'x','annotations'=>[array_merge($annotations[1],['text'=>'旧文本'])]]),'QUICK_BET_REVIEW_INVALID','stale annotation rejected');
trace_reject(fn()=>app\support\QuickTraceService::analyze($state,$person,['rawText'=>$raw,'annotations'=>[$annotations[0],$annotations[0]]]),'QUICK_BET_REVIEW_INVALID','duplicate annotation rejected');
trace_reject(fn()=>app\support\QuickTraceService::analyze($state,$person,['rawText'=>$raw,'annotations'=>[['start'=>0,'end'=>1,'text'=>'😀']]]),'QUICK_BET_REVIEW_INVALID','surrogate-half annotation rejected');
$path=dirname(__DIR__).'/runtime/verification-trace-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($path);$store->update(fn($s)=>$state);
$tasks=new app\support\QuickTaskService($store);$service=new app\support\OrderReviewService($store);
function trace_order(string $raw):array {global $tasks,$store;$payload=['taskId'=>bin2hex(random_bytes(16)),'rawText'=>$raw,'fallbackLotteryCode'=>'MACAU','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber']];$payload['previewCheck']=$tasks->preview($payload)['previewCheck'];$task=$tasks->enqueue('demo-account',$payload);for($i=0;$i<3;$i++)$tasks->tick();return $tasks->detail('demo-account',$task['taskId']);}
$done=trace_order("特码 01 各10\n平码 02 各20");$id=$done['orderId'];$original=$store->read();
$prepared=$service->trace('demo-account',['orderId'=>$id,'rawText'=>"特码 01 各20\n平码 02 各30"]);
trace_check($store->read()===$original,'trace has no mutation side effects');
trace_check(count($prepared['scopeOrderIds'])===2 && $prepared['originalTotal']===30,'trace binds every original source-batch order');
trace_reject(fn()=>$service->trace('other',['orderId'=>$id,'rawText'=>'特码 01 各10']),'ORDER_NOT_FOUND','cross-owner trace rejected');
trace_reject(fn()=>$service->items('other',$id),'ORDER_NOT_FOUND','cross-owner items rejected');
trace_reject(fn()=>$service->reviews('other',$id),'ORDER_NOT_FOUND','cross-owner reviews rejected');
$input=['rawText'=>"特码 01 各20\n平码 02 各30",'traceCheck'=>$prepared['traceCheck'],'requestId'=>'review-test-0001'];
$saved=$service->save('demo-account',$id,'save-modification',$input);
trace_check($saved['totalAmount']===50 && count($store->read()['orders'])===2 && count($store->read()['orderRevisions'][0]['before'])===2,'mixed order replacement is atomic and retains before/after audit');
trace_check($service->save('demo-account',$id,'save-modification',$input)===$saved && count($store->read()['orderRevisions'])===1,'lost-response retry reuses the original receipt');
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',array_merge($input,['rawText'=>'特码 02 各40'])),'IDEMPOTENCY_CONFLICT','changed retry rejected');
trace_reject(fn()=>$service->save('other',$id,'save-modification',$input),'ORDER_NOT_FOUND','cross-owner mutation rejected');
trace_reject(fn()=>$service->save('demo-account',$id,'reparse',array_merge($input,['requestId'=>'review-single-0001'])),'SOURCE_BATCH_REQUIRED','partial batch replacement rejected');
$input['requestId']='review-stale-0001';
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',$input),'TRACE_CHANGED','stale order revision rejected');
$fresh=$service->trace('demo-account',['orderId'=>$id,'rawText'=>'特码 01 各80']);
$store->update(function($s){$s['salespersons'][0]['updatedAt']='different-config';return $s;});
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',['rawText'=>'特码 01 各80','traceCheck'=>$fresh['traceCheck']]),'TRACE_CHANGED','configuration changes invalidate trace');
$bad=$service->trace('demo-account',['orderId'=>$id,'rawText'=>"特码 01 各10\n特码 50 各20"]);
$before=$store->read();
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',['rawText'=>$bad['rawText'],'traceCheck'=>$bad['traceCheck']]),'TRACE_UNRESOLVED','partial valid trace cannot silently replace orders');
trace_check($store->read()===$before,'rejected replacement leaves every state bucket unchanged');
$fresh=$service->trace('demo-account',['orderId'=>$id,'rawText'=>"澳门 特码 03 各10\n香港 平码 04 各20"]);
$store->update(function($s){$s['issueCatalog']['markets']['HONGKONG']['items'][0]['status']='CLOSED';return $s;});
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',['rawText'=>$fresh['rawText'],'traceCheck'=>$fresh['traceCheck']]),'TRACE_CHANGED','market close after trace invalidates binding');
$fresh=$service->trace('demo-account',['orderId'=>$id,'rawText'=>"澳门 特码 03 各10\n香港 平码 04 各20"]);
trace_reject(fn()=>$service->save('demo-account',$id,'save-modification',['rawText'=>$fresh['rawText'],'traceCheck'=>$fresh['traceCheck']]),'ISSUE_CLOSED','one closed destination rejects the whole batch');
$store->update(function($s){$s['issueCatalog']['markets']['HONGKONG']['items'][0]['status']='OPEN';foreach($s['orders'] as &$row){$row['status']='ERROR';$row['rawText']="特码 01 各10\n辛苦了";}return $s;});
$raw="特码 01 各10\n辛苦了";$annotations=[['start'=>10,'end'=>13,'text'=>'辛苦了']];
$fresh=$service->trace('demo-account',['orderId'=>$id,'rawText'=>$raw,'annotations'=>$annotations]);
$review=['rawText'=>$raw,'originalRawText'=>$raw,'annotations'=>$annotations,'traceCheck'=>$fresh['traceCheck'],'ruleSetVersion'=>$fresh['ruleSetVersion'],'issueNumber'=>$fresh['issueNumber'],'totalAmount'=>$fresh['executableTotal'],'betCount'=>$fresh['executableBetCount']];
trace_reject(fn()=>$service->save('demo-account',$id,'text-review',array_merge($review,['totalAmount'=>999])),'TRACE_CHANGED','tampered reviewed total rejected');
$saved=$service->save('demo-account',$id,'text-review',$review);
trace_check(count(app\support\OrderLedger::visible($store->read(),'demo-account'))===1 && $saved['totalAmount']===10 && count($service->reviews('demo-account',$saved['orderIds'][0]))===1,'ERROR review persists exact annotations and all replacements together');
trace_check(count($store->read()['orderRevisions'])===2,'failed mutations do not create audit history');
echo "PASSED $passed trace and review assertions. Isolated fixture: ".basename($path).PHP_EOL;
