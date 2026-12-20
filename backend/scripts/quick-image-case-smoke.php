<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$suffix=bin2hex(random_bytes(6));$statePath=dirname(__DIR__).'/runtime/verification-image-case-'.$suffix.'.json';
$storage=dirname(__DIR__).'/runtime/verification-image-files-'.$suffix;
$store=new app\support\JsonStore($statePath);$owner=app\support\AccountDirectory::primary($store->read())['id'];
$child=array_merge(app\support\AccountDirectory::primary($store->read()),['id'=>'image-child-'.$suffix,'login'=>'image-child-'.$suffix.'@example.test','displayName'=>'图片隔离测试']);
$store->update(function(array $state)use($child){app\support\AccountDirectory::save($state,$child);return $state;});
$png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j2ioAAAAASUVORK5CYII=';
$service=new app\support\QuickImageCaseService($store,$storage);$passed=0;
function check_image_case(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$input=['sourceType'=>'PASTE','sourceKey'=>'paste:test-'.$suffix,'wechatAccountKey'=>null,'conversationName'=>null,'salespersonId'=>'manager','fallbackLotteryCode'=>'MACAU','contentType'=>'image/png','imageBase64'=>$png];
$row=$service->create($owner,$input);
check_image_case($row['status']==='RECEIVED'&&$row['ocrText']===null&&$row['sizeBytes']>0,'paste image is retained as manual-review case with OCR unknown');
check_image_case(count($service->list($owner))===1&&count($service->list($child['id']))===0,'image case listing is account isolated');
$image=$service->image($owner,$row['id']);
check_image_case($image['contentType']==='image/png'&&base64_encode($image['bytes'])===$png,'image bytes and verified MIME read back unchanged');
$retry=$service->create($owner,$input);
check_image_case($retry['id']===$row['id']&&count($service->list($owner))===1,'sourceKey retries are idempotent');
try{$service->create($owner,array_merge($input,['contentType'=>'image/jpeg']));throw new RuntimeException('MIME mismatch accepted');}
catch(InvalidArgumentException){check_image_case(true,'declared content type must match detected file bytes');}
try{$service->create($owner,array_merge($input,['sourceKey'=>'oversize','imageBase64'=>str_repeat('A',28*1024*1024)]));throw new RuntimeException('oversize upload accepted');}
catch(InvalidArgumentException){check_image_case(true,'large encoded uploads are rejected before decoding');}
try{$service->detail($child['id'],$row['id']);throw new RuntimeException('cross-account image read');}
catch(app\support\QuickParseException $e){check_image_case($e->getCode()===404,'case detail cannot cross account partition');}
try{$service->image($child['id'],$row['id']);throw new RuntimeException('cross-account file read');}
catch(app\support\QuickParseException $e){check_image_case($e->getCode()===404,'image bytes cannot cross account partition');}
echo "PASSED $passed image-case assertions. Isolated state: ".basename($statePath).PHP_EOL;
