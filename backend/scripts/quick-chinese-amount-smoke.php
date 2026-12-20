<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,QuickAmount,PlayConfig,QuickTaskService,OrderLedger,OrderReviewService,QuickParseException};
$count=0;$failures=[];
function moneycheck(bool $ok,string $label):void{global $count,$failures;$count++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=[];
foreach(['quick-amount-writing-live-20261128.json','quick-amount-writing-followup-live-20261128.json','quick-chinese-amount-traces-live-20261128.json','quick-chinese-amount-boundaries-live-20261128.json','quick-chinese-amount-scales-live-20261128.json'] as $file){$d=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);$issue=$d['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];$samples=array_merge($samples,$d['observations']);}
$scope=fn($s)=>[$s['start'],$s['end']];
foreach($samples as $sample){$name=$sample['sample'];$expected=$sample['result']['data'];$input=$sample['input'];
 if(str_starts_with($name,'jiao')){try{QuickParser::parse($state,$person,$input);moneycheck(false,$name.' documented unsupported suffix refuses strict save');}catch(QuickParseException){moneycheck(true,$name.' documented unsupported suffix refuses strict save');}continue;}
 try{
  if(isset($input['defaultLotteryCode'])){
   $actual=QuickTraceService::analyze($state,$person,$input)['trace'];
   moneycheck([$actual['executableTotal'],$actual['executableBetCount'],$actual['parseResult']['status']]===[ $expected['executableTotal'],$expected['executableBetCount'],$expected['parseResult']['status']],$name.' trace amount/count/status');
   moneycheck($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' canonical money commands');
   $projection=fn($rows)=>array_map(fn($c)=>[$c['play'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],$scope($c['sourceSpan']),array_map(fn($s)=>[$s['number']??$s['members'][0]['number']??null,$scope($s['source'])],$c['selectors']),$c['declaredTotalMatched']],$rows);
   if($expected['executable'])moneycheck($projection($actual['parseResult']['clauses'])===$projection($expected['parseResult']['clauses']),$name.' original selectors and clause UTF16 ranges');
   $edits=fn($rows)=>array_map(fn($e)=>[$e['type'],$e['originalText'],$e['normalizedText'],$scope($e['sourceSpan'])],$rows);moneycheck($actual['normalizedText']===$expected['normalizedText']&&$edits($actual['parseResult']['normalizationEdits'])===$edits($expected['parseResult']['normalizationEdits']),$name.' Chinese display and observed normalization provenance');
   if($expected['executable']){
    $tokens=fn($rows)=>array_map(fn($t)=>[$t['normalizedValue']??$t['normalizedText'],$scope($t['sourceSpan'])],array_values(array_filter($rows,fn($t)=>$t['type']==='AMOUNT')));
    moneycheck($tokens($actual['parseResult']['tokens'])===$tokens($expected['parseResult']['tokens']),$name.' amount tokens preserve Chinese source boundaries');
    $warnings=fn($v)=>array_map(fn($w)=>[$w['type'],$scope($w['sourceSpan'])],$v['parseResult']['warnings']);moneycheck($warnings($actual)===$warnings($expected),$name.' decimal and declared-total review evidence');
   }else{try{QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);moneycheck(false,$name.' invalid full amount refuses strict parse');}catch(QuickParseException){moneycheck(true,$name.' invalid full amount refuses strict parse');}}
  }else{
   foreach($person['playConfigs'] as &$config)if($config['playCode']===$expected['playCode']){$config['odds']=$config['variantCode']==='B'?$expected['oddsB']:$expected['odds'];$config['rebateRate']=$expected['rebateRate'];}unset($config);$person['shareRate']=$expected['shareRate'];
   $actual=QuickParser::parse($state,$person,$input)['preview'];$fields=['numbers','combinations','selectionAmounts','betCount','unitAmount','totalAmount','normalizedText'];moneycheck(!array_filter($fields,fn($key)=>$actual[$key]!=$expected[$key]),$name.' preview money and selection shape');
  }
 }catch(Throwable $e){moneycheck(false,$name.' '.$e->getMessage());}
}
moneycheck(count($samples)===34,'all34 source observations covered, jiao divergence explicit');
foreach(['999999999999.99万','9999999999999','一二','十百','零点零零一','零'] as $bad){try{QuickAmount::cents($bad);moneycheck(false,'invalid/overflow value '.$bad);}catch(InvalidArgumentException){moneycheck(true,'invalid/overflow value '.$bad);}}
if($failures){echo 'FAILED '.count($failures).'/'.$count.PHP_EOL;exit(1);}
$path=dirname(__DIR__).'/runtime/verification-chinese-amount-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$state['salespersons'][0]=$person;$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$raw='特码03 01 02包十点零一 合计十点零一';$input=['taskId'=>'chinese-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$before=$store->read();$input['previewCheck']=$queue->preview($input)['previewCheck'];moneycheck($before===$store->read(),'Chinese preview is read only');$queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);moneycheck($task['status']==='SUCCESS'&&$order['rawText']===$raw&&array_column($order['items'],'cents')===[334,334,333],'queue persists exact Chinese package and ordered cent remainders');moneycheck($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds'],'same Chinese task receipt does not duplicate');
 $review=new OrderReviewService($store);$raw='二全中01 02各壹佰贰拾叁';$quote=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$raw]);$payload=['rawText'=>$raw,'traceCheck'=>$quote['traceCheck'],'requestId'=>'chinese-review-'.bin2hex(random_bytes(6))];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);$order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);moneycheck($order['rawText']===$raw&&$order['totalAmount']==='123.00'&&$order['items'][0]['selection']===[1,2],'reparse replacement retains financial Chinese amount in original order');moneycheck($review->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved,'Chinese replacement replay returns original receipt');
 $bad='特码01各十 合计二十';$quote=$review->trace('demo-account',['orderId'=>$saved['orderIds'][0],'rawText'=>$bad]);$before=$store->read();try{$review->save('demo-account',$saved['orderIds'][0],'save-modification',['rawText'=>$bad,'traceCheck'=>$quote['traceCheck'],'acknowledgeSourceDeletions'=>true]);moneycheck(false,'Chinese mismatch refuses replacement');}catch(QuickParseException $e){moneycheck($e->errorCode==='TRACE_UNRESOLVED'&&$before===$store->read(),'Chinese declaration mismatch preserves order and business state');}
 $old=$input;$old['taskId']='old-chinese-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);$store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261127-v8';return $s;});$queue->tick();moneycheck($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old engine task cannot silently acquire Chinese money syntax');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo ($failures?'FAILED ':'PASSED ').$count.' Chinese amount assertions'.PHP_EOL;exit($failures?1:0);
