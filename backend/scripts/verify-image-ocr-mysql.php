<?php
require __DIR__.'/bootstrap.php';
use app\support\{MySqlStore,AccountStore,AccountDirectory,MembershipCatalog,QuickImageCaseService,ImageOcrWorker,AccountWorker,OrderLedger};
if(PHP_OS_FAMILY!=='Windows'||getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Requires a fresh dedicated Windows localhost33307 *_validation MySQL');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Never reset an existing database');
putenv('IMAGE_OCR_ENGINE=windows');putenv('IMAGE_OCR_LANGUAGE=zh-Hans-CN');
$store=new MySqlStore();$store->update(function($s){$s['identity']=AccountDirectory::primary($s);$s['identity']['permissions']=MembershipCatalog::FEATURES;return $s;});
$suffix=bin2hex(random_bytes(6));$storage=dirname(__DIR__).'/runtime/verification-ocr-mysql-'.$suffix;$business=new AccountStore($store,'demo-account');
$service=new QuickImageCaseService($business,$storage);$file=dirname(__DIR__,2).'/docs/verification/ocr-print-fixture.png';$passed=0;
function om_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$input=['sourceType'=>'PASTE','sourceKey'=>'mysql-ocr-'.$suffix,'salespersonId'=>'1','fallbackLotteryCode'=>'MACAU','contentType'=>'image/png','imageBase64'=>base64_encode(file_get_contents($file))];
$case=$service->create('demo-account',$input);$id=$case['id'];
$other=new MySqlStore();$otherBusiness=new AccountStore($other,'demo-account');$otherService=new QuickImageCaseService($otherBusiness,$storage);
om_check($otherService->detail('demo-account',$id)['status']==='OCR_QUEUED','independent SQL connection sees the persisted image queue');
$business->update(function($s)use($id){$s['quickImageCases'][$id]['status']='OCR_PROCESSING';$s['quickImageCases'][$id]['leaseToken']='dead-mysql-worker';$s['quickImageCases'][$id]['leaseUntil']=time()-1;return $s;});
$images=new ImageOcrWorker($other);$tasks=new AccountWorker($other);$started=microtime(true);
do{$images->tick();$tasks->tick();$result=$service->detail('demo-account',$id);if(in_array($result['status'],['RESOLVED','REVIEW_REQUIRED','OCR_FAILED'],true))break;usleep(100000);}while(microtime(true)-$started<25);
om_check($result['status']==='RESOLVED'&&$result['ocrText']==='特码 08 各 10','restarted SQL worker reclaims expired lease and performs real OCR');
$order=OrderLedger::find($business->read(),'demo-account',$result['orderId']);
om_check($order['totalAmount']==='10.00'&&$order['items'][0]['selection']===[8],'durable SQL-backed order preserves actual recognized amount and number');
$query=$pdo->prepare('SELECT o.total_amount FROM orders o JOIN runtime_order_links l ON l.order_id=o.id WHERE l.public_id=?');$query->execute([$order['id']]);
om_check((string)$query->fetchColumn()==='10.00','normalized order projection agrees with authoritative persisted OCR task');
$state=$business->read();$count=count($state['orders']);$business->update(function($s)use($id){$s['quickImageCases'][$id]['status']='OCR_PROCESSING';$s['quickImageCases'][$id]['ocrPhase']='RECORDING';$s['quickImageCases'][$id]['orderId']=null;return $s;});
$fresh=new MySqlStore();$restarted=new ImageOcrWorker($fresh);$restarted->tick();
om_check($service->detail('demo-account',$id)['orderId']===$order['id']&&count($business->read()['orders'])===$count,'fresh SQL worker reattaches a committed task after a case-link crash');
$retry=$otherService->create('demo-account',$input);om_check($retry['id']===$id&&count($business->read()['orders'])===$count,'source retry across SQL connections cannot create another order or case');
om_check($business->read()['quickImageCases'][$id]['ocrRawText']!=='','raw engine output remains persisted for review');
$dto=$otherService->linkedOrder('demo-account',$id);
om_check($dto['id']===$order['id']&&$dto['amount']==='10.00'&&$otherService->forOrder('demo-account',$order['id'])['id']===$id,'independent SQL connection reads case-to-order and order-to-image linkage with authoritative amount');
$bad=$service->create('demo-account',array_merge($input,['sourceKey'=>'mysql-ocr-review-'.$suffix,'imageBase64'=>base64_encode(file_get_contents(dirname(__DIR__,2).'/docs/verification/ocr-unclassified-fixture.png'))]));$badId=$bad['id'];
$started=microtime(true);do{$restarted->tick();$tasks->tick();$review=$service->detail('demo-account',$badId);if(in_array($review['status'],['RESOLVED','REVIEW_REQUIRED','OCR_FAILED'],true))break;usleep(100000);}while(microtime(true)-$started<25);
om_check($review['status']==='REVIEW_REQUIRED'&&$review['orderId']===null,'unclassified real OCR persists a review state without SQL order creation');
$beforeSuggestion=(string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn();$suggestion=$otherService->repair('demo-account',$badId,[]);
// AccountStore adds the current entitlement resolvedAt on every read; compare
// the persisted SQL bytes instead of that time-dependent read projection.
om_check(isset($suggestion['text'],$suggestion['fragments'])&&$suggestion['method']==='PARSER_NORMALIZATION'&&(string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn()===$beforeSuggestion,'SQL repair suggestion is genuinely read only without touching tasks orders or image state');
om_check($service->repair('demo-account',$badId,[])===$suggestion,'suggestion result is stable across independent SQL connections');
$repair=['rawText'=>'特码 09 各 12','requestId'=>'mysql-image-repair-'.$suffix];$repairBefore=$business->read();$trigger=false;
try{
    $pdo->exec("CREATE TRIGGER verification_image_repair_failure BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='verification image repair failure'");$trigger=true;
    try{$service->repair('demo-account',$badId,$repair);throw new RuntimeException('Faulted repair accepted');}catch(PDOException $e){om_check(str_contains($e->getMessage(),'verification image repair failure'),'real SQL fault rejects repair before a task can be queued');}
    om_check($business->read()===$repairBefore,'failed repair leaves original OCR text case and receipts intact');
}finally{if($trigger)$pdo->exec('DROP TRIGGER verification_image_repair_failure');}
$otherService->repair('demo-account',$badId,$repair);$started=microtime(true);
do{$restarted->tick();$tasks->tick();$fixed=$service->detail('demo-account',$badId);if(in_array($fixed['status'],['RESOLVED','REVIEW_REQUIRED','OCR_FAILED'],true))break;usleep(100000);}while(microtime(true)-$started<25);
$fixedOrder=OrderLedger::find($business->read(),'demo-account',$fixed['orderId']);
om_check($fixed['status']==='RESOLVED'&&$fixed['manuallyCorrected']&&$fixedOrder['totalAmount']==='12.00','independent SQL connection confirms corrected text and linked saved order');
$count=count($business->read()['orders']);$service->repair('demo-account',$badId,$repair);$restarted->tick();
om_check(count($business->read()['orders'])===$count,'repair response retry across SQL connections creates no additional order');
om_check(($state['payments']??[])===($business->read()['payments']??[])&&($state['walletLedger']??[])===($business->read()['walletLedger']??[]),'OCR recording does not invent payment or settlement journal');
echo "PASSED $passed real OCR MySQL assertions.\n";
