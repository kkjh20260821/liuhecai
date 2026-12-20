<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickParser,QuickTraceService,PlayConfig,IssueCatalog,QuickTaskService,OrderLedger,QuickParseException,ParserRuleRuntime,ParserRuleConfig};

$checks=0;$failures=[];
function title_check(bool $ok,string $label):void {global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;if(!$ok)$failures[]=$label;}
function title_span(array $span):array{return [$span['start'],$span['end']];}
function title_selector(array $s):array{
    if(isset($s['members']))return ['members',array_map('title_selector',$s['members']),title_span($s['source'])];
    return [$s['number']??$s['zodiac']??$s['tail']??$s['property']??null,title_span($s['source'])];
}
function title_clauses(array $clauses):array{return array_map(fn($c)=>[
    $c['play'],$c['region'],$c['status'],$c['amountScope'],$c['unitAmount'],$c['betCount'],$c['totalAmount'],
    title_span($c['sourceSpan']),array_map('title_selector',$c['selectors']),array_map('title_span',$c['contextEvidence'])
],$clauses);}
$root=dirname(__DIR__,2);$samples=[];$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);
$markets=[];
foreach(['quick-shared-title-live-20261127.json','quick-shared-title-followup-live-20261127.json','quick-shared-title-precedence-live-20261127.json','quick-shared-title-boundaries-live-20261127.json'] as $file){
    $d=json_decode(file_get_contents($root.'/docs/evidence/'.$file),true,512,JSON_THROW_ON_ERROR);
    $markets['MACAU']=$d['issue']['result']['data']['issueNumber'];
    foreach($d['observations'] as $sample){
        $samples[]=$sample;$data=$sample['result']['data'];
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
    $name=$sample['sample'];$expected=$sample['result']['data'];
    try{
        if(isset($sample['input']['defaultLotteryCode'])){
            $out=QuickTraceService::analyze($state,$person,$sample['input']);$actual=$out['trace'];
            $project=fn($v)=>[$v['executableTotal'],$v['executableBetCount'],$v['parseResult']['status'],$v['parseResult']['unrecognizedCount']];
            title_check($project($actual)===$project($expected),$name.' trace totals/status');
            if($project($actual)!==$project($expected))echo json_encode(['expectedTotals'=>$project($expected),'actualTotals'=>$project($actual)],JSON_UNESCAPED_UNICODE).PHP_EOL;
            $a=title_clauses($actual['parseResult']['clauses']);$e=title_clauses($expected['parseResult']['clauses']);
            title_check($a===$e,$name.' clauses/selection/context UTF16 ranges');
            if($a!==$e)echo json_encode(['expected'=>$e,'actual'=>$a],JSON_UNESCAPED_UNICODE).PHP_EOL;
            title_check($actual['canonicalCommands']===$expected['canonicalCommands'],$name.' canonical commands');
            $unresolved=fn($v)=>array_map(fn($b)=>[$b['reason'],title_span($b['sourceSpan'])],$v['parseResult']['unresolvedBlocks']);
            title_check($unresolved($actual)===$unresolved($expected),$name.' unresolved boundaries');
            // Canonical commands independently re-enter the strict parser.
            if($actual['canonicalCommands']){
                $replay=QuickParser::parse($state,$person,['rawText'=>implode("\n",$actual['canonicalCommands'])]);
                title_check($replay['preview']['betCount']===$actual['executableBetCount']&&$replay['preview']['totalAmount']===$actual['executableTotal'],$name.' strict canonical replay');
            }
        }else{
            $actual=QuickParser::parse($state,$person,$sample['input'])['preview'];
            $fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText','bookingIssues'];
            $different=array_values(array_filter($fields,fn($f)=>($actual[$f]??null)!=($expected[$f]??null)));
            title_check(!$different,$name.' preview source fields'.($different?' differences='.implode(',',$different):''));
        }
    }catch(Throwable $e){title_check(false,$name.' exception '.$e->getMessage());}
}
title_check(count($samples)===27,'all27 independently captured preview/trace cases used');
if($failures){echo 'FAILED '.count($failures).'/'.$checks.PHP_EOL;exit(1);}

// Local authoritative-state verification: no source tasks, orders, or config writes.
$state['salespersons'][0]=$person;$path=dirname(__DIR__).'/runtime/verification-shared-title-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
try{
    $queue=new QuickTaskService($store);$raw="澳门\n特码 01各10\n香港\n特码 02各20";
    $input=['taskId'=>'shared-title-'.bin2hex(random_bytes(6)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$markets['MACAU']];
    $before=$store->read();$input['previewCheck']=$queue->preview($input)['previewCheck'];
    title_check($store->read()===$before,'multi-region preview does not mutate any state');
    $queue->enqueue('demo-account',$input);
    for($i=0;$i<3;$i++)$queue->tick();
    $task=$queue->detail('demo-account',$input['taskId']);
    title_check($task['status']==='SUCCESS'&&$task['betCount']===2&&$task['totalAmount']===30&&count($task['orderIds'])===2,'queue records both region groups');
    $orders=array_map(fn($id)=>OrderLedger::find($store->read(),'demo-account',$id),$task['orderIds']);
    title_check(array_column($orders,'lotteryCode')===['MACAU','HONGKONG']&&array_column($orders,'issueNumber')===[$markets['MACAU'],$markets['HONGKONG']],'persisted orders use each authoritative market issue');
    title_check(array_map(fn($o)=>array_column($o['items'],'cents'),$orders)===[[1000],[2000]]&&array_column($orders,'rawText')===[$raw,$raw],'persisted exact amounts and complete original headers');
    title_check($queue->enqueue('demo-account',$input)['orderIds']===$task['orderIds']&&count($store->read()['orders'])===2,'repeated task receipt never duplicates region orders');
    title_check(($orders[0]['configSnapshot']['parserIdentity']['engineVersion']??null)===ParserRuleRuntime::VERSION,'persisted order identity records new header engine');
    $only=QuickTraceService::analyze($state,$person,['rawText'=>'香港'])['trace'];
    title_check(!$only['executable']&&!$only['saveable']&&$only['parseResult']['status']==='UNSUPPORTED','header-only input cannot become an executable order');
    title_check(count($store->read()['orders'])===2,'read-only header analysis preserves authoritative order count');
    $pending=QuickTraceService::analyze($state,$person,['rawText'=>"😀\r\n香港\r\n特码 ０１各１０"])['trace'];
    title_check($pending['parseResult']['unrecognizedCount']===0&&count($pending['parseResult']['unresolvedBlocks'])===1&&!$pending['saveable'],'zero lexical unknown count never authorizes an unresolved boundary');
    $store->update(function($s){$s['issueCatalog']['markets']['HONGKONG']['items'][0]['status']='CLOSED';return $s;});
    $closed=$input;$closed['taskId']='closed-title-'.bin2hex(random_bytes(6));$closed['previewCheck']=$queue->preview($closed)['previewCheck'];$queue->enqueue('demo-account',$closed);
    for($i=0;$i<3;$i++)$queue->tick();
    $rejected=$queue->detail('demo-account',$closed['taskId']);
    title_check($rejected['status']==='FAILED'&&$rejected['errorCode']==='ISSUE_CLOSED'&&count($store->read()['orders'])===2,'closed second market cannot leave a first-market order');
    $store->update(function($s){$s['issueCatalog']['markets']['HONGKONG']['items'][0]['status']='OPEN';return $s;});
    $stale=$input;$stale['taskId']='old-title-'.bin2hex(random_bytes(6));unset($stale['previewCheck']);$queue->enqueue('demo-account',$stale);
    $store->update(function($s)use($stale){$s['quickTasks'][hash('sha256','demo-account:'.$stale['taskId'])]['parserIdentity']['engineVersion']='literal-mapped-runtime-20261127-v4';return $s;});
    $queue->tick();$expired=$queue->detail('demo-account',$stale['taskId']);
    title_check($expired['status']==='FAILED'&&$expired['errorCode']==='QUICK_PREVIEW_CHANGED'&&count($store->read()['orders'])===2,'old queued engine without preview check cannot acquire new header semantics');
    $snapshot=ParserRuleConfig::published($state);$snapshot['rules']=[];
    foreach([['REGION_ALIAS','港彩','HONG_KONG'],['PLAY_ALIAS','三连','SAN_ZHONG_SAN']] as [$category,$alias,$target])$snapshot['rules'][]=['id'=>'title-'.$category,'category'=>$category,'aliases'=>[$alias],'resultType'=>$target,'conditionJson'=>'{}','amountScope'=>'','priority'=>100,'enabled'=>true,'effectiveTime'=>''];
    $aliased=QuickTraceService::analyze(ParserRuleConfig::withSnapshot($state,$snapshot),$person,['rawText'=>"港彩\n三连\n01 02 03各10"])['trace'];
    title_check($aliased['saveable']&&$aliased['executableTotal']===10&&$aliased['parseResult']['clauses'][0]['region']==='HONG_KONG'&&$aliased['parseResult']['clauses'][0]['play']==='SAN_ZHONG_SAN','published literal aliases compose with region/play headers');
    $header=array_values(array_filter($aliased['parseResult']['tokens'],fn($t)=>in_array($t['type'],['REGION','PLAY'],true)));
    title_check(array_column(array_column($header,'sourceSpan'),'text')===['港彩','三连']&&$aliased['parseResult']['clauses'][0]['contextEvidence'][0]===['start'=>0,'end'=>2,'text'=>'港彩'],'aliased header evidence retains original UTF16 source text');
}finally{
    foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);
}
echo 'PASSED '.$checks.' shared-title assertions'.PHP_EOL;
exit($failures?1:0);
