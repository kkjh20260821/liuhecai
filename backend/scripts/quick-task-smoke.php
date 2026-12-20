<?php
require __DIR__.'/bootstrap.php';

// Only an owned temporary store is used; no network calls or preview data mutations.
putenv('DB_DRIVER=json');
$statePath=dirname(__DIR__).'/runtime/verification-quick-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($statePath);$service=new app\support\QuickTaskService($store);$passed=0;
function check_quick(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function payload_quick(string $raw):array{
    global $store,$service;
    $data=['taskId'=>bin2hex(random_bytes(16)),'rawText'=>$raw,'salespersonId'=>null,'fallbackLotteryCode'=>'MACAU','sourceLotteryCode'=>'MACAU',
        'sourceIssueNumber'=>app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber'],'autoRegionDetect'=>true];
    $data['previewCheck']=$service->preview($data)['previewCheck'];return $data;
}
function finish_quick(array $data):array{global $service;for($i=0;$i<3;$i++)$service->tick();return $service->detail('demo-account',$data['taskId']);}
$data=payload_quick("特码 01 各0.1\n平码 02 各0.2");
check_quick(count($store->read()['orders'])===0,'preview has no order side effects');
$task=$service->enqueue('demo-account',$data);check_quick($task['status']==='PENDING','task received and persisted before processing');
$service->tick();check_quick($service->detail('demo-account',$data['taskId'])['status']==='PROCESSING','processing transition persisted');
$service->tick();check_quick($service->detail('demo-account',$data['taskId'])['status']==='PREVIEW'&&count($store->read()['orders'])===0,'preview phase does not partially insert orders');
$service=new app\support\QuickTaskService(new app\support\JsonStore($statePath));$service->tick();$done=$service->detail('demo-account',$data['taskId']);
check_quick($done['status']==='SUCCESS'&&count($done['orderIds'])===2,'worker resumes persisted phase and commits mixed plays');
$orders=$store->read()['orders'];check_quick(array_sum(array_map(fn($o)=>(int)round($o['totalAmount']*100),$orders))===30,'0.10 plus 0.20 persists exact cents');
check_quick(array_column($done['history'],'status')===['PENDING','PROCESSING','PREVIEW','SUCCESS'],'complete task transition history');
$replayed=$service->enqueue('demo-account',$data);$service->tick();check_quick($replayed['orderIds']===$done['orderIds']&&count($store->read()['orders'])===2,'same task retry cannot duplicate orders');
try{$service->enqueue('demo-account',array_merge($data,['rawText'=>'特码 03 各10']));throw new RuntimeException('accepted changed payload');}catch(app\support\QuickParseException $e){check_quick($e->errorCode==='IDEMPOTENCY_CONFLICT','same task with changed payload rejected');}
try{$service->detail('other-account',$data['taskId']);throw new RuntimeException('cross-account task readable');}catch(app\support\QuickParseException $e){check_quick($e->getCode()===404,'task receipt owner isolation');}
check_quick($service->listing('other-account',null)===[],'task list owner isolation');
$changed=payload_quick('特码 03 各10');$service->enqueue('demo-account',$changed);
$store->update(function($s){$s['salespersons'][0]['updatedAt']='configuration-changed';return $s;});
$failed=finish_quick($changed);check_quick($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_PREVIEW_CHANGED'&&count($store->read()['orders'])===2,'changed config rejects entire task');
$mixed=payload_quick("澳门 特码 04 各10\n香港 特码 05 各20");$service->enqueue('demo-account',$mixed);$service->tick();$service->tick();
$store->update(function($s){$current=$s['issueCatalog']['markets']['HONGKONG']['current'];foreach($s['issueCatalog']['markets']['HONGKONG']['items'] as &$row)if($row['issueNumber']===$current)$row['status']='CLOSED';return $s;});
$service->tick();$failed=$service->detail('demo-account',$mixed['taskId']);check_quick($failed['errorCode']==='ISSUE_CLOSED'&&count($store->read()['orders'])===2,'one closed market rolls back every mixed-market order');
$bad=array_merge($changed,['taskId'=>bin2hex(random_bytes(16)),'rawText'=>'特码 50 各10']);unset($bad['previewCheck']);
$service->enqueue('demo-account',$bad);$failed=finish_quick($bad);check_quick($failed['status']==='FAILED'&&$failed['errorCode']==='QUICK_BET_NEW_UNSUPPORTED','unsupported text is a persisted failed task');
check_quick(count($store->read()['orders'])===2,'failed parsing never changes orders');
$new=payload_quick('特码 06 各10');$service->enqueue('demo-account',$new);
$store->update(function($s){$s['issueCatalog']['markets']['MACAU']['current']='2099001';$s['issueCatalog']['markets']['MACAU']['items'][]=['issueNumber'=>'2099001','status'=>'OPEN'];return $s;});
$failed=finish_quick($new);check_quick($failed['errorCode']==='ISSUE_CHANGED','issue transition after enqueue rejects old input');
check_quick(!isset($done['input'],$done['requestHash'],$done['ownerId']),'public receipt does not expose internal request state');
$before=$store->read();$service->tick();check_quick($store->read()===$before,'terminal queue is stable on repeated worker ticks');
echo "PASSED $passed task assertions. Isolated state: ".basename($statePath).PHP_EOL;
