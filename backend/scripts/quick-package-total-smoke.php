<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,PlayConfig,QuickTaskService,OrderLedger,QuickParseException,ParserRuleConfig,OrderReviewService};

$checks=0;$failures=[];
function package_check(bool $ok,string $label):void {global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function package_span(array $s):array{return [$s['start'],$s['end']];}
function package_selector(array $s):array{
    if(isset($s['bankers']))return ['drag',array_map('package_selector',$s['bankers']),array_map('package_selector',$s['drags']),package_span($s['source'])];
    if(isset($s['members']))return ['members',array_map('package_selector',$s['members']),package_span($s['source'])];
    return [$s['number']??$s['zodiac']??$s['tail']??$s['property']??null,package_span($s['source'])];
}
function package_clauses(array $clauses):array{return array_map(fn($c)=>[
    $c['play'],$c['region'],$c['status'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],package_span($c['sourceSpan']),
    array_map('package_selector',$c['selectors']),array_map('package_span',$c['contextEvidence']),array_map(fn($w)=>[$w['type'],package_span($w['sourceSpan'])],$c['warnings']),$c['declaredTotalMatched']
],$clauses);}
$root=dirname(__DIR__,2);$samples=[];$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$markets=[];
foreach(['quick-package-total-live-20261127.json','quick-package-total-followup-live-20261127.json','quick-package-total-boundaries-live-20261127.json'] as $file){
    $d=json_decode(file_get_contents($root.'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);$markets['MACAU']=$d['issue']['result']['data']['issueNumber'];
    foreach($d['observations'] as $sample){
        $samples[]=$sample;$data=$sample['result']['data'];if(isset($sample['input']['defaultLotteryCode']))continue;
        $markets[QuickParser::market($data['lotteryCode'])]=$data['issueNumber'];foreach($data['bookingIssues']??[] as $code=>$issue)$markets[QuickParser::market($code)]=$issue;
        if($data['playCode']==='MIXED')continue;
        foreach($person['playConfigs'] as &$config)if($config['playCode']===$data['playCode']){$config['odds']=$config['variantCode']==='B'?$data['oddsB']:$data['odds'];$config['rebateRate']=$data['rebateRate'];}unset($config);
        $person['shareRate']=$data['shareRate'];$person['rebateEnabled']=true;
    }
}
foreach($markets as $market=>$issue)$state['issueCatalog']['markets'][$market]=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
foreach($samples as $sample){
    $name=$sample['sample'];$expected=$sample['result']['data'];$trace=isset($sample['input']['defaultLotteryCode']);
    if(in_array($name,['package-baoe','baoe-trace','three-decimal-trace'],true)){
        $input=['rawText'=>$sample['input']['rawText']];$out=QuickTraceService::analyze($state,$person,$input)['trace'];
        package_check(!$out['saveable']&&!$out['executable'],'documented unsupported syntax cannot execute: '.$name);
        try{QuickParser::parse($state,$person,$input);package_check(false,'strict unsupported syntax rejects '.$name);}catch(QuickParseException $e){package_check(true,'strict unsupported syntax rejects '.$name);}continue;
    }
    try{
        if(!$trace){
            $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];
            $fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText','bookingIssues'];
            $different=array_values(array_filter($fields,fn($f)=>($actual[$f]??null)!=($expected[$f]??null)));
            package_check(!$different,$name.' preview source projection'.($different?' differences='.implode(',',$different):''));
        }else{
            $actual=QuickTraceService::analyze($state,$person,$sample['input'])['trace'];
            $project=fn($v)=>[$v['executableTotal'],$v['executableBetCount'],$v['parseResult']['status'],$v['parseResult']['unrecognizedCount'],$v['parseResult']['blockCount']];
            package_check($project($actual)===$project($expected),$name.' trace totals/status');
            if($project($actual)!==$project($expected))echo json_encode(['expected'=>$project($expected),'actual'=>$project($actual)],JSON_UNESCAPED_UNICODE).PHP_EOL;
            $a=package_clauses($actual['parseResult']['clauses']);$e=package_clauses($expected['parseResult']['clauses']);
            package_check($a===$e,$name.' clause scope/selection/context UTF16 ranges');
            if($a!==$e)echo json_encode(['expected'=>$e,'actual'=>$a],JSON_UNESCAPED_UNICODE).PHP_EOL;
            package_check($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' canonical commands');
            $markers=fn($v)=>array_map(fn($t)=>[$t['type'],package_span($t['sourceSpan'])],array_values(array_filter($v['parseResult']['tokens'],fn($t)=>in_array($t['type'],['PACKAGE_MARKER','TOTAL_MARKER'],true))));
            package_check($markers($actual)===$markers($expected),$name.' consumed package/total marker ranges');
            if($actual['canonicalCommands']){
                $replay=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);
                package_check($replay['preview']['betCount']===$actual['executableBetCount']&&$replay['preview']['totalAmount']===$actual['executableTotal'],$name.' strict canonical replay');
            }
        }
    }catch(Throwable $e){package_check(false,$name.' exception '.$e->getMessage());}
}
package_check(count($samples)===31,'all31 independently captured cases checked; three conservative diagnostic divergences explicit');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}

$state['salespersons'][0]=$person;$path=dirname(__DIR__).'/runtime/verification-package-total-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
try{
    $queue=new QuickTaskService($store);$raw='特码03 01 02包10.01 合计10.01';$input=['taskId'=>'package-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$markets['MACAU']];
    $before=$store->read();$input['previewCheck']=$queue->preview($input)['previewCheck'];package_check($store->read()===$before,'package preview is read-only');
    $queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);
    package_check($task['status']==='SUCCESS'&&$task['totalAmount']===10.01&&array_column($order['items'],'cents')===[334,334,333],'worker authoritative items conserve exact ordered remainder');
    package_check($order['rawText']===$raw&&$order['totalAmount']==='10.01'&&array_column($order['items'],'label')===['03','01','02'],'stored original and selector order preserved');
    package_check($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds']&&count($store->read()['orders'])===1,'package task receipt does not duplicate');
    $review=new OrderReviewService($store);$replacement='三中三复式01 02 03 04包10.01';$quote=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);
    $payload=['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'package-review-'.bin2hex(random_bytes(6))];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);
    $order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);
    package_check($saved['totalAmount']===10.01&&$saved['betCount']===4&&array_column($order['items'],'cents')===[251,250,250,250],'source replacement commits exact four-combination package');
    package_check($review->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved&&count($store->read()['orderRevisions'])===1,'package replacement receipt replay preserves one revision');
    $bad='特码01 02 03包10 合计30';$quote=$review->trace('demo-account',['orderId'=>$saved['orderIds'][0],'rawText'=>$bad]);$before=$store->read();
    package_check(!$quote['saveable']&&$quote['executableTotal']===10,'declared total checks distributed actual money');
    try{$review->save('demo-account',$saved['orderIds'][0],'save-modification',['rawText'=>$bad,'traceCheck'=>$quote['traceCheck'],'acknowledgeSourceDeletions'=>true]);package_check(false,'package mismatch save rejected');}catch(QuickParseException $e){package_check($e->errorCode==='TRACE_UNRESOLVED'&&$before===$store->read(),'package mismatch save leaves state unchanged');if($e->errorCode!=='TRACE_UNRESOLVED'||$before!==$store->read())echo json_encode(['errorCode'=>$e->errorCode,'unchanged'=>$before===$store->read(),'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE).PHP_EOL;}
    foreach(['特码01 02 03包0.01','特码01 02包10.001','三中三01 02 03 04包10'] as $invalid){
        try{QuickParser::parse($state,$person,['rawText'=>$invalid]);package_check(false,'invalid package rejected '.$invalid);}catch(QuickParseException $e){package_check(true,'invalid package rejected '.$invalid);}
    }
    $old=$input;$old['taskId']='old-package-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);
    $store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261127-v7';return $s;});$queue->tick();
    package_check($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old v7 task cannot acquire package semantics');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$checks.' package-total source/state assertions'.PHP_EOL;exit($failures?1:0);
