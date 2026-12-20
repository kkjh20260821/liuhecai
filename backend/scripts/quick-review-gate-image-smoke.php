<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountDirectory,AccountStore,QuickImageCaseService,ImageOcrWorker,AccountWorker,MembershipCatalog,OrderLedger,ParserRuleConfig};
$stamp=bin2hex(random_bytes(6));$path=dirname(__DIR__).'/runtime/verification-review-image-'.$stamp.'.json';$files=dirname(__DIR__).'/runtime/verification-review-image-files-'.$stamp;$root=new JsonStore($path);$checks=0;
function gateimage(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;}
try{
 $root->update(function($s){$s['identity']=AccountDirectory::primary($s);$s['identity']['permissions']=MembershipCatalog::FEATURES;return $s;});$store=new AccountStore($root,'demo-account');$images=new QuickImageCaseService($store,$files);
 $case=$images->create('demo-account',['sourceType'=>'PASTE','sourceKey'=>'review-gate-'.$stamp,'salespersonId'=>'manager','fallbackLotteryCode'=>'MACAU','contentType'=>'image/png','imageBase64'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=']);$id=$case['id'];
 // Synthetic recognized text isolates the real record phase; this is not a recognition-engine assertion.
 $store->update(function($s)use($id){$s['quickImageCases'][$id]['ocrText']='三中三01 02 03 04各10';$s['quickImageCases'][$id]['ocrPhase']='RECORDING';$s['quickImageCases'][$id]['status']='OCR_PROCESSING';return $s;});$worker=new ImageOcrWorker($root);$tasks=new AccountWorker($root);
 for($i=0;$i<5;$i++){$worker->tick();$tasks->tick();}$row=$images->detail('demo-account',$id);gateimage($row['status']==='REVIEW_REQUIRED'&&$row['orderId']===null&&$row['orderIds']===[]&&count($store->read()['orders'])===0,'real image record phase keeps implicit pool in review with no order');
 $before=ParserRuleConfig::digest($store->read());$advice=$images->repair('demo-account',$id,[]);gateimage(!$advice['saveable']&&$advice['betCount']===4&&$advice['totalAmount']==40&&ParserRuleConfig::digest($store->read())===$before,'image repair suggestion explains four40 tentative combinations without writing');
 $images->repair('demo-account',$id,['requestId'=>'review-image-fix-'.$stamp,'rawText'=>'三中三复式01 02 03 04各10']);for($i=0;$i<5;$i++){$worker->tick();$tasks->tick();}$fixed=$images->detail('demo-account',$id);$order=OrderLedger::find($store->read(),'demo-account',$fixed['orderId']);gateimage($fixed['status']==='RESOLVED'&&count($order['items'])===4&&$order['totalAmount']==='40.00','explicit image text correction records through same guarded queue');
 $before=count($store->read()['orders']);$images->repair('demo-account',$id,['requestId'=>'review-image-fix-'.$stamp,'rawText'=>'三中三复式01 02 03 04各10']);$worker->tick();$tasks->tick();gateimage(count($store->read()['orders'])===$before,'image correction replay does not duplicate a guarded order');
}finally{
 $resolved=realpath($files);$runtime=realpath(dirname(__DIR__).'/runtime');
 if($resolved!==false){
  if(dirname($resolved)!==$runtime||basename($resolved)!=='verification-review-image-files-'.$stamp)throw new RuntimeException('Unexpected fixture cleanup path');
  $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
  foreach($entries as $entry){$target=$entry->getPathname();if(!str_starts_with($target,$resolved.DIRECTORY_SEPARATOR))throw new RuntimeException('Fixture cleanup escaped root');if($entry->isDir())rmdir($target);else unlink($target);}
  rmdir($resolved);
 }
 foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);
}
echo 'PASSED '.$checks.' image recording review gate assertions (synthetic OCR text; real queue)'.PHP_EOL;
