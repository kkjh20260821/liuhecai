<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickParser,QuickTraceService,QuickTaskService,OrderReviewService,OrderLedger,QuickParseException,ParserRuleConfig,ReferenceSettlementCalculator};
$checks=0;$failures=[];
function barecheck(bool $ok,string $label):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function barespan(array $s):array{return [$s['start'],$s['end']];}
function bareselector(array $s):array{if(isset($s['left']))return ['intersection',array_map('bareselector',$s['left']),array_map('bareselector',$s['right']),barespan($s['source'])];foreach(['number','zodiac','tail','wave','numberSet'] as $k)if(array_key_exists($k,$s))return [$k,$s[$k],barespan($s['source'])];throw new RuntimeException('Unknown selector');}
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=[];
foreach(['quick-property-bare-amounts','quick-property-bare-followup','quick-bare-numeric-controls'] as $stem){$file=dirname(__DIR__,2).'/docs/evidence/'.$stem.'-live-20261128.json';$d=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);$issue=$d['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];$samples=array_merge($samples,$d['observations']);}
$compared=0;
foreach($samples as $sample){
 $name=$sample['sample'];if($name==='bare-other-play')continue; // Explicitly retained source gap: PING_MA zodiac shorthand.
 try{
  $expected=$sample['result']['data'];$input=$sample['input'];
  if(!isset($expected['parseResult'])){barecheck(QuickParser::parse($state,$person,$input)['preview']['totalAmount']==$expected['totalAmount'],$name.' source preview total');continue;}
  $actual=QuickTraceService::analyze($state,$person,$input)['trace'];$compared++;
  barecheck([$actual['parseResult']['status'],$actual['executableBetCount'],$actual['executableTotal']]==[$expected['parseResult']['status'],$expected['executableBetCount'],$expected['executableTotal']],$name.' source status/count/total');
  barecheck($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' exact canonical package allocation');
  $clauses=fn($v)=>array_map(fn($c)=>[$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],barespan($c['sourceSpan']),array_map('bareselector',$c['selectors'])],$v['parseResult']['clauses']);
  barecheck($clauses($actual)==$clauses($expected),$name.' source clause scopes/selectors/original spans');
  $warnings=fn($v)=>array_map(fn($w)=>[$w['type'],barespan($w['sourceSpan'])],$v['parseResult']['warnings']);
  barecheck($warnings($actual)===$warnings($expected),$name.' source warning types and source spans');
  $blocks=fn($v)=>array_map(fn($b)=>[$b['reason'],$b['statedAmount'],$b['knownTotal'],$b['amountScope'],barespan($b['sourceSpan'])],$v['parseResult']['unresolvedBlocks']);
  barecheck($blocks($actual)===$blocks($expected),$name.' source unresolved amount boundaries');
  if($expected['parseResult']['status']==='CONFIRMED'){
   $preview=QuickParser::parse($state,$person,['rawText'=>$input['rawText']])['preview'];
   barecheck($actual['saveable']&&[$preview['betCount'],$preview['totalAmount']]==[$expected['executableBetCount'],$expected['executableTotal']],$name.' actual strict parser agrees');
  }else{
   barecheck(!$actual['saveable'],$name.' explanatory partial result cannot save');
   try{QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);barecheck(false,$name.' strict parser rejects partial amount');}catch(QuickParseException){barecheck(true,$name.' strict parser rejects partial amount');}
  }
 }catch(Throwable $e){barecheck(false,$name.' exception '.$e->getMessage());}
}
barecheck($compared===24,'all24 in-scope source traces compared plus one preview; one PING_MA-zodiac gap retained');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}
$path=dirname(__DIR__).'/runtime/verification-bare-price-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$state['salespersons'][0]=$person;$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$raw='特码红波10蓝波20';$input=['taskId'=>'bare-price-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$before=ParserRuleConfig::digest($store->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];barecheck(ParserRuleConfig::digest($store->read())===$before,'bare-price preview does not write business state');
 $queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);
 barecheck($task['status']==='SUCCESS'&&count($order['items'])===33&&$order['totalAmount']==='30.00','actual queue persists33 items and30 total');
 barecheck(array_column(array_slice($order['items'],0,17),'cents')===array_merge(array_fill(0,14,59),array_fill(0,3,58))&&array_column(array_slice($order['items'],17),'cents')===array_fill(0,16,125),'independent10/20 package cents persist in original order');
 barecheck($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds'],'same request preserves one receipt');
 $review=new OrderReviewService($store);$replacement='特码01 02 10';$trace=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);$payload=['rawText'=>$replacement,'traceCheck'=>$trace['traceCheck'],'requestId'=>'bare-edit-'.bin2hex(random_bytes(6))];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);$revised=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);
 barecheck(array_column($revised['items'],'cents')===[500,500]&&$revised['totalAmount']==='10.00','original-source modification applies numeric package not per-number amount');
 $result=ReferenceSettlementCalculator::calculate($revised,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[2,3,4,5,6,7],'special'=>1],['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS','rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET']);
 barecheck($result['totals']['stakeCents']===1000&&$result['winCount']===1,'settlement consumes revised exact10 stake with one winning item');
 $before=count($store->read()['orders']);$bad=$input;$bad['taskId']='bare-bad-'.bin2hex(random_bytes(6));$bad['rawText']='特码红波01各10';unset($bad['previewCheck']);$queue->enqueue('demo-account',$bad);for($i=0;$i<3;$i++)$queue->tick();barecheck($queue->detail('demo-account',$bad['taskId'])['status']==='FAILED'&&count($store->read()['orders'])===$before,'partial amount never commits even through actual queue');
 $disabled=ParserRuleConfig::published($state);foreach($disabled['numberSetMappings'] as &$row)if($row['displayName']==='大单')$row['enabled']=false;unset($row);
 try{QuickParser::parse(ParserRuleConfig::withSnapshot($state,$disabled),$person,['rawText'=>'特码大单10']);barecheck(false,'disabled bare property cannot decompose');}catch(QuickParseException){barecheck(true,'disabled bare property cannot decompose');}
 foreach(['特码红波0','特码红波0.01','特码红波10.01','特码红波十.01'] as $invalid){try{QuickParser::parse($state,$person,['rawText'=>$invalid]);barecheck(false,'invalid or partial amount remains blocked: '.$invalid);}catch(QuickParseException){barecheck(true,'invalid or partial amount remains blocked: '.$invalid);}}
 barecheck(QuickParser::parse($state,$person,['rawText'=>'特码红波各10.01'])['preview']['totalAmount']==170.17,'explicit per-number decimal remains exact');
 try{QuickTraceService::analyze($state,$person,['rawText'=>'特码红波01各10','annotations'=>[['start'=>6,'end'=>9,'text'=>'各10']]]);barecheck(false,'price ambiguity cannot be waived as a note');}catch(QuickParseException $e){barecheck($e->errorCode==='QUICK_BET_REVIEW_INVALID','price ambiguity cannot be waived as a note');}
 $old=$input;$old['taskId']='bare-old-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);$store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261128-v12';return $s;});$queue->tick();barecheck($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','queued v12 cannot silently acquire unmarked package semantics');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo ($failures?'FAILED ':'PASSED ').$checks.' bare-price assertions'.PHP_EOL;exit($failures?1:0);
