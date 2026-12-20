<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountStore,AccountDirectory,MembershipCatalog,QuickImageCaseService,ImageOcrWorker,AccountWorker,OrderLedger,QuickParseException};
if(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('Requires the real Windows OCR engine');
putenv('IMAGE_OCR_ENGINE=windows');putenv('IMAGE_OCR_LANGUAGE=zh-Hans-CN');
$suffix=bin2hex(random_bytes(6));$store=new JsonStore(dirname(__DIR__).'/runtime/verification-ocr-'.$suffix.'.json');
$store->update(function($s){$s['identity']=AccountDirectory::primary($s);$s['identity']['permissions']=MembershipCatalog::FEATURES;return $s;});
$storage=dirname(__DIR__).'/runtime/verification-ocr-files-'.$suffix;$business=new AccountStore($store,'demo-account');
$service=new QuickImageCaseService($business,$storage);$images=new ImageOcrWorker($store);$tasks=new AccountWorker($store);$passed=0;$maxTick=0;
function ocr_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function ocr_wait(string $id):array {global $images,$tasks,$service;$started=microtime(true);do{$images->tick();$tasks->tick();$case=$service->detail('demo-account',$id);if(in_array($case['status'],['RESOLVED','REVIEW_REQUIRED','OCR_FAILED'],true))return $case;usleep(100000);}while(microtime(true)-$started<25);throw new RuntimeException('Image did not reach terminal state');}
$file=dirname(__DIR__,2).'/docs/verification/ocr-print-fixture.png';if(!is_file($file))throw new RuntimeException('Missing printed OCR fixture');
$input=['sourceType'=>'PASTE','sourceKey'=>'ocr-real-'.$suffix,'salespersonId'=>'1','fallbackLotteryCode'=>'MACAU','contentType'=>'image/png','imageBase64'=>base64_encode(file_get_contents($file))];
$case=$service->create('demo-account',$input);ocr_check($case['status']==='OCR_QUEUED','real configured engine receives a persistent queued image');
$started=microtime(true);
do{$tick=hrtime(true);$images->tick();$maxTick=max($maxTick,(hrtime(true)-$tick)/1e6);$tasks->tick();$case=$service->detail('demo-account',$case['id']);if(in_array($case['status'],['RESOLVED','REVIEW_REQUIRED','OCR_FAILED'],true))break;usleep(100000);}while(microtime(true)-$started<25);
ocr_check($case['status']==='RESOLVED','real Windows OCR parses and commits its linked order');
ocr_check($case['ocrText']==='特码 08 各 10'&&$case['ocrEngine']==='windows','recognized text preserves printed number and amount after word geometry joining');
$orders=OrderLedger::visible($business->read(),'demo-account');$order=current(array_filter($orders,fn($o)=>$o['id']===$case['orderId']));
ocr_check($order&&$order['totalAmount']==='10.00'&&$order['items'][0]['selection']===[8]&&$order['salespersonId']==='1','authoritative saved items match the actual source image');
ocr_check($maxTick<500,'OCR subprocess polling never blocks the HTTP worker for recognition');
$before=$business->read();$retry=$service->create('demo-account',$input);$service->recognize('demo-account',$case['id']);for($i=0;$i<4;$i++){$images->tick();$tasks->tick();}
ocr_check($retry['id']===$case['id']&&count($business->read()['orders'])===count($before['orders']),'lost image response and recognize retries cannot duplicate a resolved order');
try{$service->create('demo-account',array_merge($input,['salespersonId'=>'2']));throw new RuntimeException('Changed source accepted');}catch(QuickParseException $e){ocr_check($e->errorCode==='IDEMPOTENCY_CONFLICT','same source key cannot change salesperson or image');}
$state=$business->read();$row=$state['quickImageCases'][$case['id']];ocr_check(!empty($row['ocrRawText'])&&$row['sourceIssueNumber']===$order['issueNumber'],'raw OCR output and original booking issue remain auditable');
$orderCount=count($state['orders']);$id=$case['id'];
$business->update(function($s)use($id){$s['quickImageCases'][$id]['status']='OCR_PROCESSING';$s['quickImageCases'][$id]['ocrPhase']='RECORDING';$s['quickImageCases'][$id]['orderId']=null;return $s;});
$images=new ImageOcrWorker($store);$recovered=ocr_wait($id);
ocr_check($recovered['orderId']===$order['id']&&count($business->read()['orders'])===$orderCount,'restart after order commit reattaches deterministic task without duplicate recording');
$missing=$service->create('demo-account',array_merge($input,['sourceKey'=>'missing-'.$suffix]));$original=$business->read()['quickImageCases'][$missing['id']]['filePath'];unlink($original);
$failed=ocr_wait($missing['id']);ocr_check($failed['status']==='OCR_FAILED'&&$failed['orderId']===null&&count($business->read()['orders'])===$orderCount,'missing original fails without creating any order');
file_put_contents($original,file_get_contents($file));$service->recognize('demo-account',$missing['id']);$retried=ocr_wait($missing['id']);
ocr_check($retried['status']==='RESOLVED'&&count($business->read()['orders'])===$orderCount+1,'OCR failure can retry the same case after restoring its real original');
$unknown=$service->create('demo-account',array_merge($input,['sourceKey'=>'unknown-'.$suffix,'imageBase64'=>base64_encode(file_get_contents(dirname(__DIR__,2).'/docs/verification/ocr-unclassified-fixture.png'))]));
$review=ocr_wait($unknown['id']);ocr_check($review['status']==='REVIEW_REQUIRED'&&trim($review['ocrText'])!==''&&$review['orderId']===null&&count($business->read()['orders'])===$orderCount+1,'real recognized non-betting text requires review instead of inventing an order');
$beforeSuggestion=$business->read();$bodyless=$service->repair('demo-account',$unknown['id'],[]);$again=$service->repair('demo-account',$unknown['id'],[]);
ocr_check(isset($bodyless['text'],$bodyless['fragments'])&&$bodyless===$again&&$business->read()===$beforeSuggestion,'bodyless source-style repair returns suggestions without changing cases tasks or orders');
$repair=['requestId'=>'repair-'.$suffix,'rawText'=>'特码 09 各 12'];$service->repair('demo-account',$unknown['id'],$repair);$repaired=ocr_wait($unknown['id']);
$repairedOrder=OrderLedger::find($business->read(),'demo-account',$repaired['orderId']);
ocr_check($repaired['status']==='RESOLVED'&&$repaired['manuallyCorrected']&&$repairedOrder['totalAmount']==='12.00'&&$repairedOrder['items'][0]['selection']===[9],'explicit corrected text commits one linked repair order with exact amount');
$count=count($business->read()['orders']);$service->repair('demo-account',$unknown['id'],$repair);$images->tick();$tasks->tick();ocr_check(count($business->read()['orders'])===$count,'repair response loss reuses its request receipt and never records twice');
try{$service->repair('demo-account',$unknown['id'],array_merge($repair,['rawText'=>'特码 01 各 5']));throw new RuntimeException('Changed repair accepted');}catch(QuickParseException $e){ocr_check($e->errorCode==='IDEMPOTENCY_CONFLICT','same image repair request cannot change the confirmed text');}
$leased=$service->create('demo-account',array_merge($input,['sourceKey'=>'lease-'.$suffix]));$leasedId=$leased['id'];
$business->update(function($s)use($leasedId){$s['quickImageCases'][$leasedId]['status']='OCR_PROCESSING';$s['quickImageCases'][$leasedId]['leaseToken']='expired-worker';$s['quickImageCases'][$leasedId]['leaseUntil']=time()-1;return $s;});
$images=new ImageOcrWorker($store);$reclaimed=ocr_wait($leasedId);ocr_check($reclaimed['status']==='RESOLVED','new worker reclaims an expired processing lease and completes real OCR');
$child=AccountDirectory::primary($store->read());$child['id']='ocr-child';$child['login']='ocr-child@example.test';$store->update(function($s)use($child){AccountDirectory::save($s,$child);return $s;});
$other=new QuickImageCaseService(new AccountStore($store,$child['id']),$storage);
try{$other->detail($child['id'],$id);throw new RuntimeException('Other owner read case');}catch(QuickParseException $e){ocr_check($e->getCode()===404,'another account cannot read OCR results or linked order IDs');}
$business->update(function($s)use($id){foreach($s['orders'] as &$o)if(in_array($o['id'],$s['quickImageCases'][$id]['orderIds'],true))$o['status']='DELETED';unset($o);return $s;});
ocr_check($service->detail('demo-account',$id)['status']==='ORDER_REMOVED','deleted linked orders are reflected by the image inbox read model');
$multi=$service->create('demo-account',array_merge($input,['sourceKey'=>'multiline-'.$suffix,'imageBase64'=>base64_encode(file_get_contents(dirname(__DIR__,2).'/docs/verification/ocr-multiline-fixture.png'))]));
$multiResult=ocr_wait($multi['id']);ocr_check($multiResult['status']==='RESOLVED'&&count($multiResult['orderIds'])===2,'real multiline image commits its two play groups as linked orders');
$multiOrders=array_map(fn($id)=>OrderLedger::find($business->read(),'demo-account',$id),$multiResult['orderIds']);
ocr_check(array_column($multiOrders,'totalAmount')===['20.00','2.00']&&array_column($multiOrders[0]['items'],'selection')===[[8],[9]],'word joining preserves independent numbers and exact per-play totals');
$denied=$service->create('demo-account',array_merge($input,['sourceKey'=>'permission-'.$suffix]));
$store->update(function($s){$s['identity']['permissions']=array_values(array_diff($s['identity']['permissions'],['IMAGE_BET']));return $s;});
$deniedResult=ocr_wait($denied['id']);ocr_check($deniedResult['status']==='OCR_FAILED'&&$deniedResult['orderId']===null,'worker rechecks image permission after queuing');
echo "PASSED $passed real OCR assertions; max image tick ".round($maxTick,2)."ms; isolated state $suffix\n";
