<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickParser,QuickTraceService,QuickTaskService,OrderReviewService,OrderLedger,ParserRuleConfig,QuickParseException,QuickInterpretationSearch,ReferenceSettlementCalculator};
$checks=0;$failures=[];
function icheck(bool $ok,string $message):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$message.PHP_EOL;if(!$ok)$failures[]=$message;}
function iproject(array $candidate):array{return [$candidate['interpretedText'],array_map(fn($c)=>[$c['sourceSpan']['start'],$c['sourceSpan']['end'],$c['replacement'],$c['reason']],$candidate['corrections']),$candidate['betCount'],$candidate['totalAmount'],array_map(fn($c)=>[$c['play'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],array_map(fn($s)=>[$s['number']??null,$s['source']['start'],$s['source']['end']],$c['selectors'])],$candidate['clauses'])];}
$root=dirname(__DIR__,2);$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=0;$candidates=0;
foreach(['quick-interpretations-live-20261128.json','quick-interpretation-edits-live-20261128.json'] as $name){
 $source=json_decode(file_get_contents($root.'/docs/evidence/'.$name),true,512,JSON_THROW_ON_ERROR);$issue=$source['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
 foreach($source['observations'] as $sample){
  $samples++;$expected=$sample['result']['data']['parseResult']['interpretations'];$candidates+=count($expected);
  try{
   $before=$state;$actual=QuickTraceService::analyze($state,$person,$sample['input'])['trace'];$found=$actual['parseResult']['interpretations'];
   icheck(array_map('iproject',$found)==array_map('iproject',$expected),$sample['sample'].' observed correction/span/selection/count/total projection');
   if(array_map('iproject',$found)!=array_map('iproject',$expected))echo json_encode(['expected'=>array_map('iproject',$expected),'actual'=>array_map('iproject',$found)],JSON_UNESCAPED_UNICODE).PHP_EOL;
   icheck($before===$state&&$actual['parseResult']['interpretationSearchComplete']===false,$sample['sample'].' read-only and complete-source-search not claimed');
   foreach($found as $candidate){$quote=QuickTraceService::analyze($state,$person,['rawText'=>$candidate['interpretedText']])['trace'];icheck($quote['saveable']&&$quote['executableTotal']===$candidate['totalAmount']&&$quote['executableBetCount']===$candidate['betCount'],$sample['sample'].' explicit candidate replay exact amount');}
  }catch(Throwable $e){icheck(false,$sample['sample'].' exception '.$e->getMessage());}
 }
}
icheck($samples===22&&$candidates===7,'all22 source observations include7 nonempty candidate cases');
$base='三中三 假复式 01 02 03 04各10';$correct='三中三 复式 01 02 03 04各10';
$trace=QuickTraceService::analyze($state,$person,['rawText'=>$base])['trace'];
icheck(!$trace['saveable']&&count($trace['parseResult']['interpretations'])===1,'suggestion never grants original text save eligibility');
try{QuickParser::parse($state,$person,['rawText'=>$base]);icheck(false,'strict original typo rejected');}catch(QuickParseException){icheck(true,'strict original typo rejected');}
$snapshot=ParserRuleConfig::published($state);$snapshot['rules'][]=['id'=>'deny-candidate','name'=>'拒绝复式','category'=>'REJECT_WORD','aliases'=>['复式'],'conditionJson'=>'{}','resultType'=>'UNSUPPORTED','amountScope'=>'','priority'=>1,'enabled'=>true,'effectiveTime'=>''];
$blocked=ParserRuleConfig::withSnapshot($state,$snapshot);
icheck(QuickTraceService::analyze($blocked,$person,['rawText'=>$base])['trace']['parseResult']['interpretations']===[],'published rejection cannot be removed by candidate');
$snapshot['rules'][array_key_last($snapshot['rules'])]['aliases']=['假'];$blocked=ParserRuleConfig::withSnapshot($state,$snapshot);
icheck(QuickTraceService::analyze($blocked,$person,['rawText'=>$base])['trace']['parseResult']['interpretations']===[],'cannot suggest deleting an original configured rejection word');
$disabled=$person;$disabled['playConfigs']=array_map(function($c){if($c['playCode']==='SAN_ZHONG_SAN')$c['allowed']=false;return $c;},$person['playConfigs']);
icheck(QuickTraceService::analyze($state,$disabled,['rawText'=>$base])['trace']['parseResult']['interpretations']===[],'disabled actual play configuration prevents suggestion');
$offset="特码01各10\r\n".$base;$quote=QuickTraceService::analyze($state,$person,['rawText'=>$offset])['trace'];$c=$quote['parseResult']['interpretations'][0]??null;
icheck($c&&$c['corrections'][0]['sourceSpan']['start']===QuickTraceService::units("特码01各10\r\n三中三 ")&&$c['totalAmount']===50,'UTF16 original CRLF positions and whole-document money preserved');
$attempts=0;$long=str_repeat('假',QuickInterpretationSearch::MAX_CHARACTERS+1).$base;
icheck(QuickInterpretationSearch::find($long,['saveable'=>false],function()use(&$attempts){$attempts++;throw new RuntimeException;})===[]&&$attempts===0,'overlength search performs no candidate parser calls');
$many=implode("\n",array_fill(0,130,$base));$attempts=0;
QuickInterpretationSearch::find(mb_substr($many,0,2000),['saveable'=>false],function()use(&$attempts){$attempts++;throw new QuickParseException('fixture refusal');});
icheck($attempts<=QuickInterpretationSearch::MAX_ATTEMPTS,'bounded attempts independent of wall-clock timing');
$state['salespersons'][0]=$person;$path=dirname(__DIR__).'/runtime/verification-interpretations-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$input=['taskId'=>'original-'.bin2hex(random_bytes(8)),'rawText'=>$base,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();
 icheck($queue->detail('demo-account',$input['taskId'])['status']==='FAILED'&&count($store->read()['orders'])===0,'original typo task remains failed with no orders');
 $input=['taskId'=>'explicit-'.bin2hex(random_bytes(8)),'rawText'=>$correct,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);
 icheck($task['status']==='SUCCESS'&&$task['totalAmount']===40&&$task['betCount']===4,'explicit loaded interpretation records four combinations40');
 $review=new OrderReviewService($store);$before=$store->read();$original=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$base]);
 icheck($before===$store->read()&&!$original['saveable']&&count($original['parseResult']['interpretations'])===1,'order-bound suggestion read leaves saved original and ledger unchanged');
 try{$review->save('demo-account',$task['orderId'],'save-modification',['rawText'=>$base,'traceCheck'=>$original['traceCheck']]);icheck(false,'cannot save original with suggestion traceCheck');}catch(QuickParseException $e){icheck($e->errorCode==='TRACE_UNRESOLVED'&&$before===$store->read(),'cannot save original with suggestion traceCheck');}
 $replacement='三中三 复式 01 02 03 04各20';$quote=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);$payload=['requestId'=>'edit-'.bin2hex(random_bytes(8)),'rawText'=>$replacement,'traceCheck'=>$quote['traceCheck']];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);
 icheck($saved['totalAmount']===80&&$review->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved,'explicit original edit80 and same-request receipt replay');
 $order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);$settlement=ReferenceSettlementCalculator::calculate($order,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[1,2,3,8,9,10],'special'=>49],['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS','rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET']);
 icheck($settlement['money']['stake']==='80.00','explicit candidate-derived order settlement uses actual80 principal');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo ($failures?'FAILED '.count($failures).'/':'PASSED ').$checks.' interpretation source/state assertions'.PHP_EOL;exit($failures?1:0);
