<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,PlayConfig,IssueCatalog,QuickTaskService,OrderLedger,QuickParseException,ParserRuleRuntime,ParserRuleConfig,OrderReviewService};

$checks=0;$failures=[];
function total_check(bool $ok,string $label):void {global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function total_span(array $span):array{return [$span['start'],$span['end']];}
function total_selector(array $s):array{
    if(isset($s['bankers'])||isset($s['drags']))return ['drag',array_map('total_selector',$s['bankers']??[]),array_map('total_selector',$s['drags']??[]),total_span($s['source'])];
    if(isset($s['members']))return ['members',array_map('total_selector',$s['members']),total_span($s['source'])];
    return [$s['number']??$s['zodiac']??$s['tail']??$s['property']??null,total_span($s['source'])];
}
function total_clauses(array $clauses):array{return array_map(fn($c)=>[
    $c['play'],$c['region'],$c['status'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],
    total_span($c['sourceSpan']),array_map('total_selector',$c['selectors']),array_map('total_span',$c['contextEvidence']),array_map(fn($w)=>[$w['type'],total_span($w['sourceSpan'])],$c['warnings']),total_declared($c['declaredTotal']),$c['declaredTotalMatched']
],$clauses);}
function total_declared(?array $v):?array {if($v===null)return null;return [$v['amount'],total_span($v['source']),array_map(fn($c)=>[$c['amount'],total_span($c['source']),total_span($c['scope']),$c['kind'],$c['calculatedAmount'],$c['matched']],$v['checks'])];}
$root=dirname(__DIR__,2);$samples=[];$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);
$markets=[];
foreach(['quick-declared-total-live-20261127.json','quick-declared-total-followup-live-20261127.json','quick-declared-total-boundaries-live-20261127.json'] as $file){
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
            total_check($project($actual)===$project($expected),$name.' trace totals/status');
            if($project($actual)!==$project($expected))echo json_encode(['expectedTotals'=>$project($expected),'actualTotals'=>$project($actual)],JSON_UNESCAPED_UNICODE).PHP_EOL;
            $a=total_clauses($actual['parseResult']['clauses']);$e=total_clauses($expected['parseResult']['clauses']);
            total_check($a===$e,$name.' clauses/selection/context UTF16 ranges');
            if($a!==$e)echo json_encode(['expected'=>$e,'actual'=>$a],JSON_UNESCAPED_UNICODE).PHP_EOL;
            total_check($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' canonical commands');
            $mismatchWarnings=fn($v)=>array_map(fn($w)=>[$w['type'],total_span($w['sourceSpan'])],array_values(array_filter($v['parseResult']['warnings'],fn($w)=>$w['type']==='DECLARED_TOTAL_MISMATCH')));
            total_check($mismatchWarnings($actual)===$mismatchWarnings($expected),$name.' mismatch warning source ranges');
            $markers=fn($v)=>array_map(fn($t)=>total_span($t['sourceSpan']),array_values(array_filter($v['parseResult']['tokens'],fn($t)=>$t['type']==='TOTAL_MARKER')));
            total_check($markers($actual)===$markers($expected),$name.' consumed declaration marker ranges');
            $unresolved=fn($v)=>array_map(fn($b)=>[$b['reason'],total_span($b['sourceSpan'])],$v['parseResult']['unresolvedBlocks']);
            total_check($unresolved($actual)===$unresolved($expected),$name.' unresolved boundaries');
            // Canonical commands independently re-enter the strict parser.
            if($actual['canonicalCommands']){
                $replay=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);
                total_check($replay['preview']['betCount']===$actual['executableBetCount']&&$replay['preview']['totalAmount']===$actual['executableTotal'],$name.' strict canonical replay');
            }
        }else{
            $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];if($sample['status']!==200)throw new RuntimeException('Expected source rejection');
            $fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText','bookingIssues'];
            $different=array_values(array_filter($fields,fn($f)=>($actual[$f]??null)!=($expected[$f]??null)));
            total_check(!$different,$name.' preview source fields'.($different?' differences='.implode(',',$different):''));
        }
    }catch(QuickParseException $e){total_check($sample['status']!==200&&$e->errorCode===$sample['result']['code'],$name.' expected source rejection');}catch(Throwable $e){total_check(false,$name.' exception '.$e->getMessage());}
}
total_check(count($samples)===26,'all26 independently captured preview/trace cases used');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}

$state['salespersons'][0]=$person;$path=dirname(__DIR__).'/runtime/verification-declared-total-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
try{
    $queue=new QuickTaskService($store);$raw='特码01各0.1 02各0.2 合计0.30';
    $input=['taskId'=>'declared-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$markets['MACAU']];
    $before=$store->read();$preview=$queue->preview($input);$input['previewCheck']=$preview['previewCheck'];
    total_check($preview['totalAmount']===0.3&&$store->read()===$before,'decimal declaration preview is exact and read-only');
    $queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);
    total_check($task['status']==='SUCCESS'&&$task['totalAmount']===0.3&&$task['betCount']===2,'matched declaration commits two exact cents items');
    $order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);
    total_check($order['rawText']===$raw&&array_column($order['items'],'cents')===[10,20]&&$order['totalAmount']==='0.30','authoritative order preserves raw declaration without overriding line cents');
    total_check($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds']&&count($store->read()['orders'])===1,'matched task receipt never duplicates orders');
    $bad=$input;$bad['taskId']='bad-total-'.bin2hex(random_bytes(6));$bad['rawText']='特码01各10 合计99';$bad['previewCheck']=$queue->preview($bad)['previewCheck'];
    total_check($queue->preview($bad)['totalAmount']===10,'preview keeps source-compatible computed money despite mismatched declaration');
    $queue->enqueue('demo-account',$bad);for($i=0;$i<3;$i++)$queue->tick();$failed=$queue->detail('demo-account',$bad['taskId']);
    total_check($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_TOTAL_REVIEW_REQUIRED'&&$failed['orderIds']===[]&&count($store->read()['orders'])===1,'worker rejects total mismatch without an order');
    $reviews=new OrderReviewService($store);$quote=$reviews->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>'特码01各10 合计20']);$before=$store->read();
    total_check(!$quote['saveable']&&$quote['executableTotal']===10&&$quote['parseResult']['clauses'][0]['declaredTotalMatched']===false,'trace retains computed line amount and marks mismatch unsaveable');
    try{$reviews->save('demo-account',$task['orderId'],'save-modification',['rawText'=>'特码01各10 合计20','traceCheck'=>$quote['traceCheck']]);total_check(false,'mismatch modification rejected');}
    catch(QuickParseException $e){total_check($e->errorCode==='TRACE_UNRESOLVED'&&$store->read()===$before,'mismatch cannot mutate order, receipt or audit');}
    $replacement='特码01各10 02各20 合计30';$quote=$reviews->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);
    $payload=['rawText'=>$replacement,'traceCheck'=>$quote['traceCheck'],'requestId'=>'total-review-'.bin2hex(random_bytes(6))];$saved=$reviews->save('demo-account',$task['orderId'],'save-modification',$payload);
    total_check($saved['totalAmount']===30&&array_column(OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0])['items'],'cents')===[1000,2000],'matched replacement commits actual lines only');
    total_check($reviews->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved&&count($store->read()['orderRevisions'])===1,'lost total-check save receipt replays original audit');
    $zero=QuickTraceService::analyze($state,$person,['rawText'=>'特码01各10 合计0'])['trace'];
    total_check(!$zero['saveable']&&$zero['parseResult']['clauses'][0]['declaredTotal']['amount']===0,'zero declaration is checked rather than hidden');
    $previousWrong=QuickTraceService::analyze($state,$person,['rawText'=>'特码01各10 合计99 总计10'])['trace'];
    total_check(!$previousWrong['saveable']&&count($previousWrong['parseResult']['clauses'][0]['declaredTotal']['checks'])===2,'later matching declaration cannot erase earlier mismatch');
    $emoji="😀\r\n特码０１各１０ 合计９９";$emojiTrace=QuickTraceService::analyze($state,$person,['rawText'=>$emoji])['trace'];
    $range=$emojiTrace['parseResult']['clauses'][0]['declaredTotal']['source'];
    total_check($range['text']==='９９'&&mb_convert_encoding(substr(mb_convert_encoding($emoji,'UTF-16LE','UTF-8'),$range['start']*2,($range['end']-$range['start'])*2),'UTF-8','UTF-16LE')==='９９','emoji CRLF fullwidth total source maps to original UTF16 range');
    $note=$emojiTrace['parseResult']['unresolvedBlocks'][0]['sourceSpan'];
    $reviewed=QuickTraceService::analyze($state,$person,['rawText'=>$emoji,'annotations'=>[$note]])['trace'];
    total_check(!$reviewed['saveable']&&!$reviewed['parseResult']['unresolvedBlocks']&&$reviewed['parseResult']['status']==='AMBIGUOUS','confirming an unrelated note cannot suppress total mismatch');
    $malformed=QuickTraceService::analyze($state,$person,['rawText'=>'特码01各0.1 合计0.100'])['trace'];
    total_check(!$malformed['saveable']&&$malformed['executableTotal']===0.1&&count($malformed['parseResult']['unresolvedBlocks'])===1,'extra precision remains an unresolved declaration without changing valid cents');
    $old=$input;$old['taskId']='old-total-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);
    $store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261127-v6';return $s;});$queue->tick();
    total_check($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old engine task cannot acquire declaration semantics');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$checks.' declared-total source and state assertions'.PHP_EOL;exit($failures?1:0);
