<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickParser,QuickTraceService,QuickTaskService,OrderReviewService,OrderLedger,QuickParseException,ParserRuleConfig};
$checks=0;$failures=[];
function propcheck(bool $ok,string $label):void{global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function propspan(array $s):array{return [$s['start'],$s['end']];}
function propselector(array $s):array{if(isset($s['left']))return ['intersection',array_map('propselector',$s['left']),array_map('propselector',$s['right']),propspan($s['source'])];foreach(['number','zodiac','tail','wave','numberSet'] as $field)if(array_key_exists($field,$s))return [$field,$s[$field],propspan($s['source'])];throw new RuntimeException('Unknown selector');}
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$samples=[];
foreach(['quick-property-composition','quick-property-scopes','quick-property-composition-boundaries'] as $stem){$d=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$stem.'-live-20261128.json'),true,512,JSON_THROW_ON_ERROR);$issue=$d['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];$samples=array_merge($samples,$d['observations']);}
foreach($samples as $sample){$expected=$sample['result']['data'];$name=$sample['sample'];$input=$sample['input'];try{
 $actual=QuickTraceService::analyze($state,$person,$input)['trace'];
 if($expected['executable']&&$expected['executableBetCount']>0&&$expected['parseResult']['status']==='CONFIRMED'){
  propcheck([$actual['executableTotal'],$actual['executableBetCount'],$actual['parseResult']['status']]==[$expected['executableTotal'],$expected['executableBetCount'],'CONFIRMED'],$name.' source total/count/status');
  propcheck($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' exact source canonical commands');
  $clauses=fn($v)=>array_map(fn($c)=>[$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],propspan($c['sourceSpan']),array_map('propselector',$c['selectors'])],$v['parseResult']['clauses']);propcheck($clauses($actual)==$clauses($expected),$name.' source scope and recursive selector original spans');
  $expanded=fn($v)=>array_map(fn($c)=>array_map(fn($n)=>[$n['number'],$n['sourceSelector'],propspan($n['source'])],$c['expandedNumbers']),$v['parseResult']['clauses']);propcheck($expanded($actual)===$expanded($expected),$name.' ordered number expansion and provenance');
  $warnings=fn($v)=>array_map(fn($w)=>[$w['type'],propspan($w['sourceSpan'])],$v['parseResult']['warnings']);propcheck($warnings($actual)===$warnings($expected),$name.' duplicate provenance');
  $parsed=QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);propcheck($parsed['preview']['betCount']===$expected['executableBetCount']&&$parsed['preview']['totalAmount']==$expected['executableTotal'],$name.' actual parser agrees with source trace');
  $replay=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);propcheck($replay['preview']['totalAmount']==$expected['executableTotal']&&$replay['preview']['betCount']===$expected['executableBetCount'],$name.' canonical numeric monetary replay');
 }else{
  propcheck(!$actual['saveable']&&(!$actual['executable']||$actual['parseResult']['status']==='AMBIGUOUS'),$name.' no automatic write for unconfirmed/zero-entry input');
  try{QuickParser::parse($state,$person,['rawText'=>$input['rawText']]);propcheck(false,$name.' strict parser refuses');}catch(QuickParseException){propcheck(true,$name.' strict parser refuses');}
 }
}catch(Throwable $e){propcheck(false,$name.' exception '.$e->getMessage());}}
propcheck(count($samples)===26,'all26 source observations checked with explicit partial-diagnostic exceptions');
try{QuickParser::parse($state,$person,['rawText'=>'特码'.str_repeat('红波',295).'各10']);propcheck(false,'property expansion obeys existing5000-entry limit before item allocation');}catch(QuickParseException $e){propcheck(str_contains($e->getMessage(),'5000'),'property expansion obeys existing5000-entry limit before item allocation');}
// Local wild-zodiac syntax: the prefix selects a group, the price marker sets the scope.
$wildRaw='包野肖各数50';
$wildNumbers=[2,3,4,5,7,11,14,15,16,17,19,23,26,27,28,29,31,35,38,39,40,41,43,47];
foreach([$wildRaw,'野肖各数50','特码 包 野肖 各号 50斤','包野兽各数50元'] as $raw){
    $result=QuickTraceService::analyze($state,$person,['rawText'=>$raw]);
    $trace=$result['trace'];$clause=$trace['parseResult']['clauses'][0];
    propcheck($trace['saveable']&&$clause['amountScope']==='EACH_NUMBER'&&$clause['sourceSpan']['text']===$raw
        &&$trace['executableBetCount']===24&&$trace['executableTotal']==1200
        &&array_column($clause['expandedNumbers'],'number')===$wildNumbers
        &&array_column($result['groups'][0]['items'],'cents')===array_fill(0,24,5000),$raw.' prices every wild zodiac number');
}
$package=QuickParser::parse($state,$person,['rawText'=>'野肖包50']);
propcheck($package['segments'][0]['amountScope']==='PACKAGE_TOTAL'&&$package['preview']['totalAmount']==50,'postfix 包 remains a package price');
$wildConfig=ParserRuleConfig::published($state);
$wildIndex=array_search('野兽',array_column($wildConfig['numberSetMappings'],'propertyKey'),true);
if($wildIndex===false)throw new RuntimeException('Wild zodiac mapping missing');
$wildConfig['numberSetMappings'][$wildIndex]['numbers']=[3,7];
$custom=QuickParser::parse(ParserRuleConfig::withSnapshot($state,$wildConfig),$person,['rawText'=>$wildRaw]);
propcheck(array_column($custom['groups'][0]['items'],'number')===[3,7]&&$custom['preview']['totalAmount']==100,'野肖 follows the published number set');
$wildConfig['numberSetMappings'][$wildIndex]['enabled']=false;
propcheck(!QuickTraceService::analyze(ParserRuleConfig::withSnapshot($state,$wildConfig),$person,['rawText'=>$wildRaw])['trace']['saveable'],'disabled 野兽 cannot be restored by 包野肖');
foreach(['包野肖50','包野肖包50','包野肖各数0','包野肖各数50 合计50'] as $bad){
    propcheck(!QuickTraceService::analyze($state,$person,['rawText'=>$bad])['trace']['saveable'],$bad.' cannot be booked');
}
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}
$path=dirname(__DIR__).'/runtime/verification-property-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$state['salespersons'][0]=$person;$store->update(fn($s)=>$state);
try{
 $queue=new QuickTaskService($store);$raw='特码红波蓝波各10';$input=['taskId'=>'property-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$before=ParserRuleConfig::digest($store->read());$input['previewCheck']=$queue->preview($input)['previewCheck'];propcheck(ParserRuleConfig::digest($store->read())===$before,'property preview is read only');$queue->enqueue('demo-account',$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail('demo-account',$input['taskId']);$order=OrderLedger::find($store->read(),'demo-account',$task['orderId']);propcheck($task['status']==='SUCCESS'&&$order['rawText']===$raw&&count($order['items'])===33&&array_sum(array_column($order['items'],'cents'))===2000,'actual task persists33 ordered property items and exact20 total');propcheck($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds'],'property task retry reuses receipt');
 $wildInput=['taskId'=>'wild-'.bin2hex(random_bytes(6)),'rawText'=>$wildRaw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];
 $wildInput['previewCheck']=$queue->preview($wildInput)['previewCheck'];$queue->enqueue('demo-account',$wildInput);
 for($i=0;$i<3;$i++)$queue->tick();
 $wildTask=$queue->detail('demo-account',$wildInput['taskId']);
 $wildOrder=OrderLedger::find($store->read(),'demo-account',$wildTask['orderId']);
 propcheck($wildTask['status']==='SUCCESS'&&$wildOrder['rawText']===$wildRaw&&$wildOrder['totalAmount']==='1200.00'
     &&array_column($wildOrder['items'],'number')===$wildNumbers&&array_column($wildOrder['items'],'cents')===array_fill(0,24,5000),'queue stores 24 wild zodiac numbers at 50 each');
 $review=new OrderReviewService($store);$replacement='特码红波大单各10';$trace=$review->trace('demo-account',['orderId'=>$task['orderId'],'rawText'=>$replacement]);$payload=['rawText'=>$replacement,'traceCheck'=>$trace['traceCheck'],'requestId'=>'property-edit-'.bin2hex(random_bytes(6))];$saved=$review->save('demo-account',$task['orderId'],'save-modification',$payload);$order=OrderLedger::find($store->read(),'demo-account',$saved['orderIds'][0]);propcheck(array_column($order['items'],'selection')===[[29],[35],[45]]&&$order['totalAmount']==='30.00','actual modification commits wave and parity intersection');propcheck($review->save('demo-account',$task['orderId'],'save-modification',$payload)===$saved,'property edit retry preserves one result');
 $disabled=ParserRuleConfig::published($state);foreach($disabled['numberSetMappings'] as &$row)if($row['displayName']==='大单')$row['enabled']=false;unset($row);foreach(['特码大单各10','特码红波大单各10','特码大 单各10'] as $bad){try{QuickParser::parse(ParserRuleConfig::withSnapshot($state,$disabled),$person,['rawText'=>$bad]);propcheck(false,'disabled property does not decompose into enabled pieces');}catch(QuickParseException){propcheck(true,'disabled property does not decompose into enabled pieces');}}
 $disabled=ParserRuleConfig::published($state);foreach($disabled['numberSetMappings'] as &$row)if($row['displayName']==='大')$row['enabled']=false;unset($row);propcheck(QuickParser::parse(ParserRuleConfig::withSnapshot($state,$disabled),$person,['rawText'=>'特码大单各10'])['preview']['totalAmount']==130,'disabled short property does not mask independently enabled longer property');
 $old=$input;$old['taskId']='property-old-'.bin2hex(random_bytes(6));unset($old['previewCheck']);$queue->enqueue('demo-account',$old);$store->update(function($s)use($old){$s['quickTasks'][hash('sha256','demo-account:'.$old['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261128-v11';return $s;});$queue->tick();propcheck($queue->detail('demo-account',$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED','old queue cannot silently acquire property scopes');
}finally{foreach([$path,$path.'.security'] as $f)if(is_file($f))unlink($f);}
echo ($failures?'FAILED ':'PASSED ').$checks.' property composition assertions'.PHP_EOL;exit($failures?1:0);
