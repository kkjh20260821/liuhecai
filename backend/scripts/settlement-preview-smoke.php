<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,QuickTaskService,IssueCatalog,AccountDirectory,ReferenceSettlementService,ReferenceSettlementCalculator,ParserRuleConfig,QuickParseException};
$path=dirname(__DIR__).'/runtime/verification-settlement-preview-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$passed=0;
function preview_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function preview_reject(callable $run,string $code):void{try{$run();throw new RuntimeException('Unexpected acceptance '.$code);}catch(QuickParseException $e){preview_check($e->errorCode===$code,'reject '.$code);}catch(InvalidArgumentException $e){preview_check($code==='VALIDATION','reject invalid input');}}
try{
    $store->update(function($s){$s['salespersons'][0]['shareRate']=15;$issue=$s['issueCatalog']['markets']['MACAU']['current'];foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issue){$row['numbers']=[];$row['special']=null;$row['winningNumbers']=[];}return $s;});
    $owner=AccountDirectory::primary($store->read())['id'];$queue=new QuickTaskService($store);$issue=IssueCatalog::current($store->read(),'MACAU')['issueNumber'];
    $input=['taskId'=>'preview-'.bin2hex(random_bytes(6)),'rawText'=>'特码07 08各10','sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>$issue];$input['previewCheck']=$queue->preview($input)['previewCheck'];$queue->enqueue($owner,$input);for($i=0;$i<3;$i++)$queue->tick();$task=$queue->detail($owner,$input['taskId']);
    preview_check($task['status']==='SUCCESS','actual quick recording creates the order used by preview');$id=$task['orderId'];$service=new ReferenceSettlementService($store);$before=$store->read();$ctx=$service->context($owner,$id);
    preview_check($ctx['savedDraw']===null&&$ctx['drawCheck']===null&&$ctx['terms']['shareRate']===15&&$store->read()===$before,'context reads original terms without filling defaults or changing state');
    $body=['expectedRevision'=>$ctx['orderRevision'],'modelVersion'=>$ctx['modelVersion'],'oddsMode'=>'GROSS','drawMode'=>'MANUAL','numbers'=>[1,2,3,4,5,10,7]];$out=$service->preview($owner,$id,$body);
    preview_check($out['money']===['stake'=>'20.00','payout'=>'470.00','rebate'=>'0.80','playerNet'=>'450.80','operatorNet'=>'-450.80','allocatedShare'=>'-67.62','retained'=>'-383.18'],'owner preview computes exact signed original-snapshot amounts');
    preview_check($out['drawSource']['kind']==='MANUAL'&&$out['items'][0]['label']==='07'&&array_column($out['items'],'itemId')===$ctx['itemIds'],'response binds manual draw and actual normalized item identities');
    preview_check($out['totals']['payoutCents']==='47000'&&$out['items'][0]['payoutCents']==='47000'&&$store->read()===$before,'cent values are decimal strings and preview has zero state writes');
    $net=$body;$net['oddsMode']='NET';preview_check($service->preview($owner,$id,$net)['money']['payout']==='480.00','explicit NET changes only winning principal');
    preview_reject(fn()=>$service->context('other-owner',$id),'ORDER_NOT_FOUND');preview_reject(fn()=>$service->preview('other-owner',$id,$body),'ORDER_NOT_FOUND');preview_reject(fn()=>$service->context($owner,'missing'),'ORDER_NOT_FOUND');
    $bad=$body;$bad['oddsA']=1;preview_reject(fn()=>$service->preview($owner,$id,$bad),'VALIDATION');$bad=$body;$bad['expectedRevision']++;preview_reject(fn()=>$service->preview($owner,$id,$bad),'ORDER_CHANGED');
    $bad=$body;$bad['modelVersion']='old';preview_reject(fn()=>$service->preview($owner,$id,$bad),'SETTLEMENT_MODEL_CHANGED');$bad=$body;$bad['numbers'][6]=1;preview_reject(fn()=>$service->preview($owner,$id,$bad),'VALIDATION');
    $saved=$body;unset($saved['numbers']);$saved['drawMode']='SAVED';preview_reject(fn()=>$service->preview($owner,$id,$saved),'DRAW_NOT_AVAILABLE');
    $bad=$body;$bad['expectedDrawCheck']=str_repeat('a',64);preview_reject(fn()=>$service->preview($owner,$id,$bad),'VALIDATION');
    preview_check($store->read()===$before,'failed previews cannot mutate business or task receipt');
    $store->update(function($s)use($issue){foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issue){$row['numbers']=[1,2,3,4,5,10];$row['special']=7;unset($row['winningNumbers']);}return $s;});
    $ctx=$service->context($owner,$id);$saved['expectedDrawCheck']=$ctx['drawCheck'];$before=$store->read();$out=$service->preview($owner,$id,$saved);
    preview_check($out['drawSource']['kind']==='CATALOG'&&$out['money']['payout']==='470.00'&&$store->read()===$before,'saved draw must come from the exact original issue and leaves catalog untouched');
    $bad=$saved;$bad['numbers']=$body['numbers'];preview_reject(fn()=>$service->preview($owner,$id,$bad),'VALIDATION');$bad=$saved;$bad['expectedDrawCheck']=str_repeat('b',64);preview_reject(fn()=>$service->preview($owner,$id,$bad),'DRAW_CHANGED');
    $store->update(function($s)use($issue){foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issue)$row['special']=8;return $s;});preview_reject(fn()=>$service->preview($owner,$id,$saved),'DRAW_CHANGED');
    $hkIssue=IssueCatalog::current($store->read(),'HONGKONG')['issueNumber'];$hk=['taskId'=>'hk-preview-'.bin2hex(random_bytes(6)),'rawText'=>'香港 特码07各10','sourceLotteryCode'=>'HONGKONG','sourceIssueNumber'=>$hkIssue];$hk['previewCheck']=$queue->preview($hk)['previewCheck'];$queue->enqueue($owner,$hk);for($i=0;$i<3;$i++)$queue->tick();$hkTask=$queue->detail($owner,$hk['taskId']);$hkContext=$service->context($owner,$hkTask['orderId']);
    preview_check($hkContext['lotteryCode']==='HONGKONG'&&$hkContext['savedDraw']===null,'Hong Kong context never picks the same-number Macau saved result');
    $hkBody=$body;$hkBody['expectedRevision']=$hkContext['orderRevision'];preview_check($service->preview($owner,$hkTask['orderId'],$hkBody)['money']['payout']==='470.00','Hong Kong wager uses its own original snapshot for manual preview');
    $store->update(function($s){$s['orders'][0]['revision']++;return $s;});preview_reject(fn()=>$service->preview($owner,$id,$body),'ORDER_CHANGED');
    $ctx=$service->context($owner,$id);$body['expectedRevision']=$ctx['orderRevision'];$store->update(function($s){$s['_entitlements']=['active'=>true,'rankingLimit'=>0];return $s;});preview_reject(fn()=>$service->context($owner,$id),'ORDER_VIEW_LIMIT_EXCEEDED');preview_reject(fn()=>$service->preview($owner,$id,$body),'ORDER_VIEW_LIMIT_EXCEEDED');
    $store->update(function($s){unset($s['_entitlements'],$s['orders'][0]['configSnapshot']['shareRate']);return $s;});$before=$store->read();preview_reject(fn()=>$service->preview($owner,$id,$body),'VALIDATION');preview_check($store->read()===$before,'missing original terms require review and never use current seller defaults');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$passed.' settlement preview service assertions'.PHP_EOL;
