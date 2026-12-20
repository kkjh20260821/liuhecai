<?php
require __DIR__.'/bootstrap.php';

use app\support\RecordingStatus;

$passed=0;
function check(bool $ok,string $label): void { global $passed; if(!$ok) throw new RuntimeException('FAIL '.$label); $passed++; echo "PASS $label\n"; }
$oldUntil=getenv('RECORDING_BLOCKED_UNTIL');$oldMessage=getenv('RECORDING_BLOCK_MESSAGE');
try {
    putenv('RECORDING_BLOCKED_UNTIL');putenv('RECORDING_BLOCK_MESSAGE');
    $now=1700000000;check(RecordingStatus::current($now)['blocked']===false,'unset configuration is open');
    putenv('RECORDING_BLOCKED_UNTIL=' . ($now+60));putenv('RECORDING_BLOCK_MESSAGE=维护中');
    $active=RecordingStatus::current($now);check($active['blocked']===true&&$active['remainingSeconds']===60&&$active['message']==='维护中','future timestamp blocks with countdown');
    check(RecordingStatus::rejection($now)!==null,'rejection DTO is available');
    check(RecordingStatus::current($now+60)['blocked']===false,'expiry resumes recording');
    putenv('RECORDING_BLOCKED_UNTIL=not-a-timestamp');$invalid=RecordingStatus::current($now);check($invalid['blocked']===true&&$invalid['blockedUntil']===null,'invalid timestamp fails closed');
    $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'dfh-recording-worker-'.bin2hex(random_bytes(6)).'.json';
    putenv('RECORDING_BLOCKED_UNTIL='.(time()+60));$store=new \app\support\JsonStore($path);
    $store->update(function(array $state){$state['quickTasks']=['blocked'=>['status'=>'PENDING']];return $state;});
    $before=$store->read();(new \app\support\QuickTaskService($store))->tick();check($store->read()['quickTasks']===$before['quickTasks'],'queued worker leaves pending task untouched');
    @unlink($path);@unlink($path.'.security');
    echo "PASS recording-status smoke ($passed)\n";
} finally {
    if($oldUntil===false)putenv('RECORDING_BLOCKED_UNTIL');else putenv('RECORDING_BLOCKED_UNTIL='.$oldUntil);
    if($oldMessage===false)putenv('RECORDING_BLOCK_MESSAGE');else putenv('RECORDING_BLOCK_MESSAGE='.$oldMessage);
}
