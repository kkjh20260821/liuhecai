<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-pairing-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($path);$service=new app\support\PairingService($store);$passed=0;
function pairing_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function pairing_expect(callable $fn,string $code):void{try{$fn();throw new RuntimeException('expected '.$code);}catch(app\support\PairingException $e){pairing_check($e->errorCode===$code,$code.' rejected');}}
try {
    $created=$service->create('owner-a',['label'=>'桌面采集一','platform'=>'WINDOWS']);
    pairing_check(str_starts_with($created['pairingId'],'pair_'),'pairing id generated');
    pairing_check(strlen($created['token'])===64,'opaque token returned once');
    $details=$service->details($created['pairingId'],$created['token']);
    pairing_check($details['state']==='PENDING'&&$details['device']['label']==='桌面采集一','pending details expose device');
    pairing_expect(fn()=>$service->details($created['pairingId'],'wrong'),'PAIRING_INVALID');
    $approved=$service->approve($created['pairingId'],$created['token']);
    pairing_check($approved['state']==='APPROVED'&&$approved['approvedAt']!==null,'approve transitions pending to approved');
    pairing_check($service->approve($created['pairingId'],$created['token'])['state']==='APPROVED','approve retry is idempotent');
    pairing_expect(fn()=>$service->consume($created['pairingId'],'wrong'),'PAIRING_INVALID');
    $consumed=$service->consume($created['pairingId'],$created['token']);
    pairing_check($consumed['state']==='CONSUMED'&&$consumed['consumedAt']!==null,'consume transitions approved to consumed');
    pairing_expect(fn()=>$service->details($created['pairingId'],$created['token']),'PAIRING_CONSUMED');
    $foreign=$service->create('owner-b',['label'=>'另一台','platform'=>'ANDROID']);
    pairing_expect(fn()=>$service->approve($foreign['pairingId'],$foreign['token'],'owner-a'),'FORBIDDEN');
    $store->update(function(array $state)use($foreign){$state['pairingSessions'][$foreign['pairingId']]['expiresAt']=time()-1;return $state;});
    pairing_expect(fn()=>$service->details($foreign['pairingId'],$foreign['token']),'PAIRING_EXPIRED');
    echo "PASSED $passed pairing assertions. Isolated state: ".basename($path)."\n";
} finally { if(is_file($path)) unlink($path); }
