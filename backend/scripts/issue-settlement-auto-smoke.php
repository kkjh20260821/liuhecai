<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/issue-settlement-fixture.php';
use app\support\{JsonStore,IssueSettlementService,ReferenceSettlementCalculator};
$path=dirname(__DIR__).'/runtime/verification-issue-settlement-auto-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$count=0;$clock=fn()=>strtotime('2026-11-28T12:00:00+08:00');
function autocheck(bool $ok,string $message):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$message);$count++;echo 'PASS '.$message.PHP_EOL;}
try{
 $store->update('issue_settlement_fixture');$service=new IssueSettlementService($store,$clock);$service->configure('root','MACAU',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);
 $service->tick();$s=$store->read();$tasks=array_values($s['settlementOperations']);$task=$tasks[0]??null;
 autocheck($task!==null&&$task['trigger']==='AUTO_DRAW'&&$task['status']==='RUNNING'&&$task['total']===3,'due configured draw automatically queues one cross-account task');
 $service->tick();$s=$store->read();$done=$s['settlementOperations'][$task['id']];
 autocheck($done['status']==='COMPLETED'&&$done['completed']===3&&$s['issueCatalog']['markets']['MACAU']['items'][0]['status']==='SETTLED','automatic task settles orders and issue atomically');
 $service->tick();autocheck(count($store->read()['settlementOperations'])===1,'completed draw is not automatically queued twice');
 $undo=$service->submit('root','MACAU','2026801','UNDO');$service->tick();$service->tick();$service->tick();$s=$store->read();
 autocheck($s['settlementOperations'][$undo['id']]['status']==='COMPLETED'&&($s['settlementIssueStates']['MACAU:2026801']['autoSettlementSuppressed']??false)&&count($s['settlementOperations'])===2,'intentional undo suppresses automatic re-settlement');

 $store->update('issue_settlement_fixture');$store->update(function($s){$s['orders']=[$s['orders'][0]];$s['orders'][0]['lotteryCode']='HONGKONG';$s['accountBusiness']['settlement-child']['orders']=[];return $s;});$service=new IssueSettlementService($store,$clock);$service->tick();
 autocheck(($store->read()['settlementOperations']??[])===[],'missing market policy never guesses odds or creates a task');
 $service->configure('root','HONGKONG',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);$service->tick();$service->tick();$s=$store->read();$hong=array_values($s['settlementOperations'])[0]??null;
 autocheck($hong!==null&&$hong['lotteryCode']==='HONGKONG'&&$hong['status']==='COMPLETED','each market settles only after its own policy is configured');

 $store->update('issue_settlement_fixture');$store->update(function($s){unset($s['orders'][0]['configSnapshot']['rebateEnabled']);return $s;});$service=new IssueSettlementService($store,$clock);$service->configure('root','MACAU',['expectedRevision'=>0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>'GROSS']);$service->tick();$service->tick();$s=$store->read();$review=array_values($s['settlementOperations'])[0]??null;
 autocheck($review!==null&&$review['status']==='REVIEW_WAIT'&&$review['reviewCount']===1&&$s['orders'][0]['status']==='RECORDED','invalid historical snapshot enters review without partial ledger writes');
 $service->tick();autocheck(count($store->read()['settlementOperations'])===1,'review-wait task is not automatically retried');
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$count.' automatic settlement assertions'.PHP_EOL;
