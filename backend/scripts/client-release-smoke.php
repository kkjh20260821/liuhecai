<?php
require __DIR__.'/bootstrap.php';
use app\support\ClientReleaseService;
$dir=dirname(__DIR__).'/runtime/verification-releases-'.bin2hex(random_bytes(8));
mkdir($dir,0700,true);
$service=new ClientReleaseService($dir);$passed=0;
function release_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo "PASS $label\n";}
function release_config(array $rows): void {global $dir;file_put_contents($dir.'/manifest.json',json_encode($rows,JSON_THROW_ON_ERROR));}
function portable_available(): bool {global $service;return $service->manifest()['releases'][1]['available'];}
release_check(count(array_filter($service->manifest()['releases'],fn($row)=>$row['available']))===0,'no manifest exposes no available packages');
file_put_contents($dir.'/portable.zip',base64_decode('UEsFBgAAAAAAAAAAAAAAAAAAAAAAAA=='));
release_config(['windows/portable'=>['file'=>'portable.zip','version'=>'1.0.0']]);
$manifest=$service->manifest();
release_check(portable_available() && $manifest['releases'][1]['sizeBytes']===22,'configured existing package exposes version and exact size');
release_check(!str_contains(json_encode($manifest),$dir) && $manifest['releases'][1]['url']==='/api/client-downloads/windows/portable','manifest exposes a fixed API route without local path');
release_check($service->download('windows/portable') instanceof \support\Response,'existing package creates a streaming download response');
$actualHash=hash_file('sha512',$dir.'/portable.zip');
release_config(['windows/portable'=>['file'=>'portable.zip','version'=>'1.0.0','sha512'=>base64_encode(hex2bin($actualHash))]]);
$windows=$service->windowsManifest();
release_check(($windows['portable']['sha512']??null)===base64_encode(hex2bin($actualHash)),'valid base64 SHA-512 is preserved in the source-shaped Windows metadata');
release_config(['windows/portable'=>['file'=>'portable.zip','version'=>'1.0.0','sha512'=>$actualHash]]);
release_check(($service->windowsManifest()['portable']['sha512']??null)===base64_encode(hex2bin($actualHash)),'valid hexadecimal SHA-512 is normalized to the source Base64 format');
foreach (['not-a-hash', str_repeat('0',128), base64_encode(str_repeat('x',64)), base64_encode(str_repeat('x',63))] as $badHash) {
    release_config(['windows/portable'=>['file'=>'portable.zip','version'=>'1.0.0','sha512'=>$badHash]]);
    release_check(!portable_available(),'invalid SHA-512 metadata is rejected');
}
release_check($service->download('../portable.zip')===null && $service->download('linux/setup')===null,'unknown and traversal IDs have no release');
foreach (['../portable.zip','..\\portable.zip','https://example.test/portable.zip',"portable.zip\r\nHeader:bad",'manifest.json'] as $bad) {
    release_config(['windows/portable'=>['file'=>$bad,'version'=>'1.0.0']]);
    release_check(!portable_available(),'invalid package filename or extension rejected: '.json_encode($bad));
}
release_config(['windows/portable'=>['file'=>'portable.zip','version'=>'1.0.0','enabled'=>false]]);
release_check(!portable_available(),'disabled release is not advertised or served');
release_config(['windows/portable'=>['file'=>'missing.zip','version'=>'1.0.0']]);
release_check(!portable_available(),'missing file cannot become a successful download');
release_config(['windows/portable'=>['file'=>'portable.zip','version'=>"v1\r\nInjected"]]);
release_check(!portable_available(),'invalid version metadata is rejected');
file_put_contents($dir.'/empty.zip','');
release_config(['windows/portable'=>['file'=>'empty.zip','version'=>'1.0.0']]);
release_check(!portable_available(),'zero-byte package is unavailable');
echo "PASSED $passed client release assertions. Fixture: ".basename($dir)."\n";
