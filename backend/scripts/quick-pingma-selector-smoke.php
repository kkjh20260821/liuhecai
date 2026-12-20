<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickParser,QuickTraceService,QuickTaskService,OrderLedger,OrderReviewService,QuickParseException,ParserRuleConfig,ReferenceSettlementCalculator,IssueSettlementService,OrderDisplayProjection};
$checks=0;$failures=[];
function pingcheck(bool $ok,string $label):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function pingspan(array $s):array{return [$s['start'],$s['end']];}
function pingselector(array $s):array{foreach(['number','zodiac','tail'] as $key)if(array_key_exists($key,$s))return [$key,$s[$key],pingspan($s['source'])];throw new RuntimeException('Unexpected selector');}
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=[];
foreach(['quick-pingma-selectors','quick-pingma-preview-followup','quick-pingma-boundaries','quick-pingma-scope-followup'] as $stem){$v=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$stem.'-live-20261128.json'),true,512,JSON_THROW_ON_ERROR);$issue=$v['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];$samples=array_merge($samples,$v['observations']);}
foreach($samples as $sample){
 $name=$sample['sample'];$expected=$sample['result']['data'];$input=$sample['input'];
 try{
  if(!isset($expected['parseResult'])){
   $preview=QuickParser::parse($state,$person,$input)['preview'];$keys=['playCode','playName','numbers','combinations','selections','selectionAmounts','betCount','unitAmount','totalAmount','selectionOdds'];
   pingcheck(array_intersect_key($preview,array_flip($keys))==array_intersect_key($expected,array_flip($keys)),$name.' exact source preview gameplay/odds/amounts; local configured rebates retained');continue;
  }
  $actual=QuickTraceService::analyze($state,$person,$input)['trace'];
  if(!$expected['executable']||$expected['executableBetCount']===0){
   pingcheck(!$actual['saveable']&&!$actual['executable'],$name.' no partial/zero-entry execution');
   try{QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);pingcheck(false,$name.' strict rejects unsupported mixed scope');}catch(QuickParseException){pingcheck(true,$name.' strict rejects unsupported mixed scope');}continue;
  }
  pingcheck([$actual['parseResult']['status'],$actual['executableBetCount'],$actual['executableTotal']]==[$expected['parseResult']['status'],$expected['executableBetCount'],$expected['executableTotal']],$name.' exact source status/count/total');
  pingcheck($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' source semantic command');
  $clauses=fn($v)=>array_map(fn($c)=>[$c['play'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],pingspan($c['sourceSpan']),array_map('pingselector',$c['selectors']),array_map('pingspan',$c['contextEvidence'])],$v['parseResult']['clauses']);
  pingcheck($clauses($actual)==$clauses($expected),$name.' source clause/selector/context spans');
  $expanded=fn($v)=>array_map(fn($c)=>array_map(fn($e)=>[$e['number'],$e['sourceSelector'],pingspan($e['source'])],$c['expandedNumbers']),$v['parseResult']['clauses']);pingcheck($expanded($actual)===$expanded($expected),$name.' ordered expansion and original spans');
  $warnings=fn($v)=>array_map(fn($w)=>[$w['type'],pingspan($w['sourceSpan'])],$v['parseResult']['warnings']);pingcheck($warnings($actual)===$warnings($expected),$name.' source warning types and spans');
  if($expected['parseResult']['status']==='CONFIRMED'){$p=QuickParser::parse($state,$person,['rawText'=>$input['rawText']])['preview'];pingcheck($actual['saveable']&&[$p['betCount'],$p['totalAmount']]==[$expected['executableBetCount'],$expected['executableTotal']],$name.' strict parser matches trace');}
  else{pingcheck(!$actual['saveable']&&count($actual['parseResult']['unresolvedBlocks'])===1,$name.' unexplained word remains uncommittable');}
 }catch(Throwable $e){pingcheck(false,$name.' exception '.$e->getMessage());}
}
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}
$path=dirname(__DIR__).'/runtime/verification-pingma-selector-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$state['salespersons'][0]=$person;$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$input=['taskId'=>'pingma-'.bin2hex(random_bytes(6)),'rawText'=>'平码鼠牛各10','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);pingcheck($task['status']==='SUCCESS'&&$order['playCode']==='PING_TE_XIAO'&&array_column($order['items'],'selection')===[['鼠'],['牛']]&&$order['totalAmount']==='20.00','actual queue maps zodiac alias to two PING_TE_XIAO items');
 pingcheck($order['configSnapshot']['oddsA']==2&&$order['configSnapshot']['oddsB']==1.8&&array_column($order['items'],'odds')==[2,2],'alias snapshots PING_TE_XIAO config not PING_MA odds7');
 $policy=['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS','rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET'];
 $result=ReferenceSettlementCalculator::calculate($order,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[1,2,3,4,5,8],'special'=>7],$policy);pingcheck($result['winCount']===1&&$result['totals']['stakeCents']===2000&&$result['totals']['payoutCents']===2000,'alias zodiac can win from special ball under existing seven-ball reference model');
 $review=new OrderReviewService($store);$text='平码1尾01各10';$trace=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$text]);$payload=['rawText'=>$text,'traceCheck'=>$trace['traceCheck'],'requestId'=>'ping-edit-'.bin2hex(random_bytes(6))];$receipt=$review->save('demo-account',$task['orderId'],'save-modification',$payload);$revised=OrderLedger::find($store->read(),'demo-account',$receipt['orderIds'][0]);pingcheck($revised['playCode']==='PING_MA'&&array_column($revised['items'],'selection')===[[1],[11],[21],[31],[41],[1]]&&$revised['totalAmount']==='60.00','source edit changes gameplay atomically and retains duplicate01');
 $result=ReferenceSettlementCalculator::calculate($revised,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[2,3,4,5,6,7],'special'=>1],$policy);pingcheck($result['winCount']===0&&$result['totals']['payoutCents']===0,'tail-expanded PING_MA does not win solely from special ball');
 $result=ReferenceSettlementCalculator::calculate($revised,['lotteryCode'=>'MACAU','issueNumber'=>$issue,'numbers'=>[1,2,3,4,5,6],'special'=>7],$policy);pingcheck($result['winCount']===2&&$result['totals']['payoutCents']===14000,'repeated01 pays two original PING_MA stakes when regular number wins');
 pingcheck($review->save('demo-account',$task['orderId'],'save-modification',$payload)===$receipt,'source edit retry is idempotent across gameplay mapping');
 $disabled=$person;foreach($disabled['playConfigs'] as &$c)if($c['playCode']==='PING_TE_XIAO')$c['allowed']=false;unset($c);try{QuickParser::parse($state,$disabled,['rawText'=>'平码鼠各10']);pingcheck(false,'alias cannot bypass disabled PING_TE_XIAO');}catch(QuickParseException $e){pingcheck($e->errorCode==='PLAY_DISABLED','alias cannot bypass disabled PING_TE_XIAO');}
 try{QuickParser::parse($state,$person,['rawText'=>'平码'.str_repeat('1尾',1001).'各10']);pingcheck(false,'tail expansion checks5000 limit before allocating wager items');}catch(QuickParseException $e){pingcheck(str_contains($e->getMessage(),'5000'),'tail expansion checks5000 limit before allocating wager items');}
 $old=$input;$old['taskId']='ping-old-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);$store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261128-v13';return $s;});$queue->tick();pingcheck($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old v13 task cannot silently change numeric expansion to zodiac wager');
 $alias=$input;$alias['taskId']='ping-settle-'.bin2hex(random_bytes(6));$alias['rawText']='平码鼠各10';unset($alias['previewCheck']);$queue->enqueue('demo-account',$alias);for($i=0;$i<3;$i++)$queue->tick();$aliasTask=$queue->detail('demo-account',$alias['taskId']);
 $store->update(function($s)use($issue){$s['adminSessions']['root']=['login'=>'root@fixture.test','roles'=>['SUPER_ADMIN'],'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issue)$row=array_replace($row,['businessDate'=>'2026-11-27','openAt'=>'2026-11-27T10:00:00+08:00','drawAt'=>'2026-11-27T20:00:00+08:00','status'=>'CLOSED','numbers'=>[2,3,4,5,6,8],'special'=>7]);unset($row);foreach($s['salespersons'] as &$p)if(isset($p['playConfigs']))foreach($p['playConfigs'] as &$c)$c['odds']=99;unset($p,$c);return $s;});
 $service=new IssueSettlementService($store);$service->configure('root','MACAU',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);$job=$service->submit('root','MACAU',$issue,'SETTLE');$service->tick();$service->tick();$done=$service->detail('root','MACAU',$job['id']);
 pingcheck($done['status']==='COMPLETED'&&$done['total']===2,'actual whole-issue task settles alias and tail-derived order together');
 $settledAlias=OrderLedger::find($store->read(),'demo-account',$aliasTask['orderId']);$settledTail=OrderLedger::find($store->read(),'demo-account',$revised['id']);
 pingcheck($settledAlias['payoutAmount']==='20.00'&&$settledTail['payoutAmount']==='0.00','whole-issue commit preserves distinct seven-ball zodiac and regular-number results');
 $sum=OrderDisplayProjection::summary([$settledAlias,$settledTail]);pingcheck($sum['amount']==='70.00'&&$sum['win']==='20.00'&&$sum['settlement']==='-44.60','final order readback consumes original snapshots and exact saved net');
 $undo=$service->submit('root','MACAU',$issue,'UNDO');$service->tick();$service->tick();$restored=OrderLedger::find($store->read(),'demo-account',$aliasTask['orderId']);pingcheck($service->detail('root','MACAU',$undo['id'])['status']==='COMPLETED'&&$restored['status']==='RECORDED'&&!isset($restored['payoutAmount'])&&$restored['playCode']==='PING_TE_XIAO','whole-issue undo restores original alias wager and pending financial state');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo ($failures?'FAILED ':'PASSED ').$checks.' pingma selector assertions'.PHP_EOL;exit($failures?1:0);
