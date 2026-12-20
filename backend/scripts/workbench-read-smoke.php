<?php
require __DIR__.'/bootstrap.php';
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-workbench-read-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($path);$owner=app\support\AccountDirectory::primary($store->read())['id'];
$market='MACAU';$issue=app\support\IssueCatalog::current($store->read(),$market)['issueNumber'];
$service=new app\support\WorkbenchReadSnapshot($store);$passed=0;
function check_workbench(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$query=['lotteryCode'=>$market,'issueNumber'=>$issue];
$first=$service->orders($query,$owner);
check_workbench(preg_match('/^[a-f0-9]{64}$/D',$first['revision'])===1&&$first['scope']['readOnly']===true,'account-scoped read-only signature');
check_workbench($first['access']['scope']==='LOCAL_ACCOUNT'&&$first['access']['viewLimit']===null,'legacy account does not invent a view cap from export quota');
check_workbench($first['access']['displayScope']['macauIssue']===app\support\IssueCatalog::current($store->read(),'MACAU')['issueNumber']
    &&$first['access']['displayScope']['hongKongIssue']===app\support\IssueCatalog::current($store->read(),'HONGKONG')['issueNumber'],'display scope follows the local two-market issue catalog');
check_workbench(preg_match('/^[a-f0-9]{64}$/D',$first['rule']['revision'])===1,'local rule state is represented only by a stable digest');
$stable=$service->orders($query,$owner);check_workbench($stable===$first,'unchanged account/order/rule state yields a stable snapshot');
$store->update(function(array $state)use($owner,$market,$issue){
    $state['orders'][]=['id'=>'workbench-order','ownerId'=>$owner,'salespersonId'=>'manager','salespersonName'=>'管理员/补货',
        'lotteryCode'=>$market,'issueNumber'=>$issue,'playName'=>'特码','totalAmount'=>'1.00','status'=>'RECORDED','createdAt'=>date(DATE_ATOM),
        'items'=>[['cents'=>100,'amount'=>'1.00','selection'=>[7]]]];
    return $state;
});
$changedOrders=$service->orders($query,$owner);
check_workbench($changedOrders['revision']!==$first['revision']&&$changedOrders['rule']===$first['rule'],'order-ledger changes invalidate snapshot without rewriting rules');
$store->update(function(array $state){$state['salespersons'][0]['updatedAt']='workbench-rule-revision';return $state;});
$changedRules=$service->orders($query,$owner);
check_workbench($changedRules['revision']!==$changedOrders['revision']&&$changedRules['rule']['revision']!==$changedOrders['rule']['revision'],'play-rule profile changes invalidate snapshot signature');
$store->update(function(array $state)use($owner){$state['exportLimits'][$owner]=1777;return $state;});
$changedLimit=$service->orders($query,$owner);
check_workbench($changedLimit===$changedRules,'export quota changes cannot rewrite view access or its signature');
try{$service->orders($query+['accountingGrantId'=>'other'], $owner);throw new RuntimeException('extra scope accepted');}catch(InvalidArgumentException){check_workbench(true,'arbitrary scope parameters rejected');}
try{$service->orders(['lotteryCode'=>'MACAU','issueNumber'=>'2026326'],$owner);throw new RuntimeException('stale issue accepted');}catch(app\support\QuickParseException $e){check_workbench($e->errorCode==='ISSUE_CHANGED'&&$e->getCode()===409,'stale period rejected');}
try{$service->orders(['lotteryCode'=>'MACAU','issueNumber'=>$issue,'salespersonId'=>'missing'],$owner);throw new RuntimeException('missing salesperson accepted');}catch(app\support\QuickParseException $e){check_workbench($e->errorCode==='SALESPERSON_NOT_FOUND','missing salesperson rejected');}
echo "PASSED $passed workbench snapshot assertions. Isolated state: ".basename($path).PHP_EOL;
