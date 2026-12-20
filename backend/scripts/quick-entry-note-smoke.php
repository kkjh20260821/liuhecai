<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickTaskService,OrderReviewService,OrderLedger,PlayConfig,QuickParseException,ParserRuleConfig,ParserRuleRuntime};
$checks=0;$failures=[];
function notecheck(bool $ok,string $label):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function notespan(array $s):array{return [$s['start'],$s['end']];}
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=[];
foreach(['quick-exclusion-observation','quick-entry-note-observation','quick-entry-note-boundaries','quick-entry-note-followup','quick-entry-note-duplicates'] as $name){$data=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$name.'-live-20261128.json'),true,512,JSON_THROW_ON_ERROR);$issue=$data['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];$samples=array_merge($samples,$data['observations']);}
foreach($samples as $sample){$input=$sample['input'];$expected=$sample['result']['data']??null;$name=$sample['sample'];
 try{
  if(isset($input['defaultLotteryCode'])){
   $actual=QuickTraceService::analyze($state,$person,$input)['trace'];
   notecheck([$actual['executableTotal'],$actual['executableBetCount'],$actual['executable'],$actual['parseResult']['status']]==[$expected['executableTotal'],$expected['executableBetCount'],$expected['executable'],$expected['parseResult']['status']],$name.' source execution and amount');
   notecheck($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' source canonical commands');
   $edits=fn($v)=>array_map(fn($e)=>[$e['type'],$e['originalText'],$e['normalizedText'],notespan($e['sourceSpan'])],$v['parseResult']['normalizationEdits']);
   notecheck($actual['normalizedText']===$expected['normalizedText']&&$edits($actual)===$edits($expected),$name.' note and range normalization/provenance');
   if($expected['executable']){
    $selectors=fn($v)=>array_map(fn($c)=>array_map(fn($s)=>[$s['number']??null,notespan($s['source'])],$c['selectors']),$v['parseResult']['clauses']);
    notecheck($selectors($actual)===$selectors($expected),$name.' source selector values and original UTF16 spans');
    $clauses=fn($v)=>array_map(fn($c)=>notespan($c['sourceSpan']),$v['parseResult']['clauses']);notecheck($clauses($actual)===$clauses($expected),$name.' source clause original boundaries');
    $parsed=QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);notecheck($parsed['preview']['totalAmount']==$expected['executableTotal']&&$parsed['preview']['betCount']===$expected['executableBetCount'],$name.' actual recording parser matches trace');
   }else{try{QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);notecheck(false,$name.' cannot record');}catch(QuickParseException){notecheck(true,$name.' cannot record');}}
  }elseif($expected){
   $actual=QuickParser::parse($state,$person,$input)['preview'];$fields=['betCount','totalAmount','numbers','selectionAmounts','combinations','normalizedText'];notecheck(!array_filter($fields,fn($f)=>$actual[$f]!=$expected[$f]),$name.' source preview fields');
  }else{try{QuickParser::parse($state,$person,$input);notecheck(false,$name.' source rejected preview');}catch(QuickParseException){notecheck(true,$name.' source rejected preview');}}
 }catch(Throwable $e){notecheck(false,$name.' exception '.$e->getMessage());}
}
notecheck(count($samples)===27,'all27 source observations checked');
foreach(['REJECT_WORD'=>'QUICK_RULE_REJECTED','REVIEW_WORD'=>'QUICK_RULE_REVIEW_REQUIRED'] as $category=>$error){
 $snapshot=ParserRuleConfig::published($state);$snapshot['rules']=[['id'=>'note-policy','name'=>'note-policy','category'=>$category,'aliases'=>['不要'],'conditionJson'=>'{}','resultType'=>$category==='REJECT_WORD'?'UNSUPPORTED':'AMBIGUOUS','amountScope'=>'','priority'=>100,'enabled'=>true]];$guarded=ParserRuleConfig::withSnapshot($state,$snapshot);
 try{QuickParser::parse($guarded,$person,['rawText'=>'不要特码01各10']);notecheck(false,$category.' cannot be hidden by note normalization');}catch(QuickParseException $e){notecheck($e->errorCode===$error,$category.' cannot be hidden by note normalization');}
}
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}
$path=dirname(__DIR__).'/runtime/verification-entry-note-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$state['salespersons'][0]=$person;$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$raw='不要特码01各10不要01各20';$input=['taskId'=>'note-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$before=ParserRuleConfig::digest($store->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];notecheck(ParserRuleConfig::digest($store->read())===$before,'note preview has no business write');
 $queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);
 notecheck($task['status']==='SUCCESS'&&$order['rawText']===$raw&&array_column($order['items'],'selection')===[[1],[1]]&&array_column($order['items'],'cents')===[1000,2000],'actual task retains original note and independently priced duplicate');
 notecheck($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds'],'note task receipt replays without duplicate order');
 $review=new OrderReviewService($store);$replacement='特码01不要02各十';$trace=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);$payload=['rawText'=>$replacement,'traceCheck'=>$trace['traceCheck'],'requestId'=>'note-review-'.bin2hex(random_bytes(6))];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);$order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);
 notecheck($order['rawText']===$replacement&&array_column($order['items'],'selection')===[[1],[2]]&&$order['totalAmount']==='20.00','note reparse replaces exact original selections and amount');
 notecheck($review->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved,'note replacement receipt is stable');
 foreach(['特码01 02不要02各10','特码01各10不要02','特码01至05除03各10'] as $bad){$trace=QuickTraceService::analyze($store->read(),$person,['rawText'=>$bad])['trace'];notecheck(!$trace['executable']&&!$trace['saveable']&&$trace['executableTotal']===0,'unsafe note cannot be saved '.$bad);}
 $old=$input;$old['taskId']='old-note-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);$store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261128-v10';return $s;});$queue->tick();notecheck($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old queued engine cannot silently adopt note handling');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo ($failures?'FAILED ':'PASSED ').$checks.' entry note assertions'.PHP_EOL;exit($failures?1:0);
