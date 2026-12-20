<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/data-center-fixture.php';

use app\support\AccountDirectory;
use app\support\AccountStore;
use app\support\JsonStore;
use app\support\QuickParseException;
use app\support\TemaReplenishmentService;

$path=dirname(__DIR__).'/runtime/verification-replenishment-'.bin2hex(random_bytes(6)).'.json';
$root=new JsonStore($path);$root->update(fn($state)=>data_center_fixture($state));
$service=new TemaReplenishmentService(new AccountStore($root,'demo-account'));
$other=new TemaReplenishmentService(new AccountStore($root,'replenishment-other'));
$passed=0;
function replenishment_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function replenishment_reject(callable $call,string $label,string $code):void{
    try{$call();}catch(QuickParseException $error){replenishment_check($error->errorCode===$code,$label);return;}
    catch(InvalidArgumentException $error){replenishment_check(true,$label);return;}
    throw new RuntimeException('FAIL accepted '.$label);
}

$state=$root->read();$identity=AccountDirectory::primary($state);$identity['id']='replenishment-other';$identity['login']='replenishment-other@example.test';$identity['displayName']='隔离业务账号';AccountDirectory::save($state,$identity);$root->update(fn($old)=>array_replace($old,$state));
$snapshot=(new app\support\DataCenterService(new AccountStore($root,'demo-account')))->snapshot('demo-account');
replenishment_check($snapshot['replenishmentAvailable']===true&&$snapshot['riskAvailable']===false,'eligible local account may record a current TEMA plan while unsupported risk remains disabled');
$requestId='00000000-0000-4000-8000-000000000001';
$payload=['requestId'=>$requestId,'salespersonId'=>null,'lotteryCode'=>'MACAU','issueNumber'=>$snapshot['issueNumber'],'odds'=>'47',
    'replenishmentMode'=>'AVERAGE','replenishmentValue'=>'12.00','items'=>[['number'=>2,'amount'=>'8'],['number'=>1,'amount'=>'1.00']],
    'viewSalespersonId'=>'','viewRevision'=>$snapshot['viewRevision']];
$before=$root->read();$submitted=$service->submit('demo-account',$payload);
replenishment_check($submitted['replayed']===false&&$submitted['totalAmount']==='9.00'&&$submitted['affectsWallet']===false&&$submitted['settlementStatus']==='UNVERIFIED','submission records an explicit local operation without wallet or settlement effects');
$replay=$service->submit('demo-account',$payload);
replenishment_check($replay['replayed']===true&&$replay['id']===$submitted['id'],'identical retry returns one stable receipt');
$changed=$payload;$changed['items'][0]['amount']='4.00';
replenishment_reject(fn()=>$service->submit('demo-account',$changed),'request ID cannot be reused with a changed payload','IDEMPOTENCY_CONFLICT');
$listed=$service->records('demo-account',['lotteryCode'=>'MACAU','issueNumber'=>$snapshot['issueNumber']]);
replenishment_check($listed['total']===1&&$listed['items'][0]['numbers']==='1,2'&&$listed['items'][0]['numberAmounts']==='1:1.00,2:8.00','current-issue records preserve normalized numbers and per-number amounts');
replenishment_check($service->records('replenishment-other',['lotteryCode'=>'MACAU','issueNumber'=>$snapshot['issueNumber']])['total']===0,'operation log is tenant isolated');
$after=(new app\support\DataCenterService(new AccountStore($root,'demo-account')))->snapshot('demo-account');
replenishment_check($after['rows'][0]['replenishmentAmount']==='1.00'&&$after['rows'][1]['replenishmentAmount']==='8.00','read model reflects persisted per-number local operation amount');
replenishment_check($after['groups'][0]['replenishmentAmount']==='9.00'&&$after['viewRevision']!==$snapshot['viewRevision'],'aggregate operation amount changes snapshot revision');
replenishment_reject(fn()=>$service->submit('demo-account',array_replace($payload,['requestId'=>'00000000-0000-4000-8000-000000000003','items'=>[['number'=>1,'amount'=>'999.00']],'viewRevision'=>$after['viewRevision']])),'server rejects amounts that do not match the current supported local calculation','REPLENISHMENT_PLAN_MISMATCH');
replenishment_reject(fn()=>$service->submit('demo-account',array_replace($payload,['requestId'=>'00000000-0000-4000-8000-000000000004'])),'stale data-center revision is rejected before recording','DATA_CENTER_CHANGED');
replenishment_reject(fn()=>$service->submit('demo-account',array_replace($payload,['requestId'=>'00000000-0000-4000-8000-000000000002','replenishmentMode'=>'MAX_LOSS'])),'maximum-loss is rejected without verified projected profit/loss','RISK_DATA_UNAVAILABLE');
replenishment_check(count($root->read()['temaReplenishments'])===1&&count($before['temaReplenishments']??[])===0,'rejected requests create no second log entry');
echo 'PASSED '.$passed.' assertions; isolated JSON fixture: '.basename($path).PHP_EOL;
