<?php
require __DIR__.'/bootstrap.php';

$path=dirname(__DIR__).'/runtime/verification-admin-daily-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($path);
$primary=app\support\AccountDirectory::primary($store->read());$owner=$primary['id'];
$child=array_merge($primary,['id'=>'activity-child','login'=>'activity-child@example.test','displayName'=>'分区子账号','parentId'=>$owner]);
$day='2026-11-26';
$store->update(function(array $state)use($owner,$child,$day){
    app\support\AccountDirectory::save($state,$child);
    $mk=static fn(string $id,string $at,string $status,array $durations=[])=>['taskId'=>$id,'ownerId'=>$owner,'status'=>$status,'createdAt'=>$at,'parseDurationSamplesMs'=>$durations];
    $state['quickTasks']=[
        'a'=>$mk('known-macau',$day.'T09:15:00+08:00','SUCCESS',[100,500,5000]),
        'b'=>$mk('unknown-failed',$day.'T09:25:00+08:00','FAILED'),
        'c'=>$mk('mixed-market',$day.'T10:01:00+08:00','SUCCESS',[0]),
        'd'=>$mk('different-day','2026-11-25T23:59:00+08:00','FAILED'),
        'e'=>$mk('invalid-time','not-a-date','FAILED'),
    ];
    $state['orders']=[
        ['id'=>'a-order','ownerId'=>$owner,'quickTaskId'=>'known-macau','lotteryCode'=>'MACAU','status'=>'RECORDED'],
        ['id'=>'b-hk','ownerId'=>$owner,'quickTaskId'=>'mixed-market','lotteryCode'=>'HONG_KONG','status'=>'RECORDED'],
        ['id'=>'c-mo','ownerId'=>$owner,'quickTaskId'=>'mixed-market','lotteryCode'=>'MACAU','status'=>'RECORDED'],
    ];
    $childTask=$mk('partition-task',$day.'T11:01:00+08:00','PENDING');$childTask['ownerId']=$child['id'];
    $state['accountBusiness'][$child['id']]=[
        'quickTasks'=>['kid'=>$childTask],
        'orders'=>[['id'=>'kid-order','ownerId'=>$child['id'],'quickTaskId'=>'partition-task','lotteryCode'=>'HONG_KONG','status'=>'RECORDED']],
    ];
    return $state;
});
$service=new app\support\AdminDailyTaskActivity($store);$passed=0;
function check_activity(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$all=$service->read(['day'=>$day,'region'=>'ALL','interval'=>'10']);
check_activity($all['scope']['source']==='local quick-task records'&&$all['scope']['completeDayCoverage']===false,'source and partial coverage are explicit');
check_activity($all['summary']['taskCount']===4&&$all['summary']['statusCounts']['SUCCESS']===2&&$all['summary']['statusCounts']['FAILED']===1&&$all['summary']['statusCounts']['PENDING']===1,'retained current task statuses only');
check_activity($all['summary']['parseDurationSampleCount']===4&&(float)$all['summary']['parseDurationP50Ms']===100.0&&(float)$all['summary']['parseDurationP95Ms']===5000.0,'raw timing samples use nearest-rank percentiles');
check_activity(count($all['buckets'])===12&&$all['buckets'][0]['start']===550&&$all['buckets'][1]['taskCount']===1&&$all['buckets'][2]['taskCount']===0&&$all['buckets'][5]['taskCount']===1,'ten minute windows are ordered and zero-filled only between observed events');
check_activity(count($all['hourly'])===3&&count($all['accounts'])===2,'hourly activity and account-separated child state are included');
$macau=$service->read(['day'=>$day,'region'=>'MACAU','interval'=>'60']);
check_activity($macau['summary']['taskCount']===1&&$macau['summary']['statusCounts']['SUCCESS']===1,'only proven single-market task is attributed to Macau');
$hongKong=$service->read(['day'=>$day,'region'=>'HONG_KONG','interval'=>'60']);
check_activity($hongKong['summary']['taskCount']===1&&$hongKong['summary']['statusCounts']['PENDING']===1,'account-partitioned Hong Kong task attribution');
$unknown=$service->read(['day'=>$day,'region'=>'ALL','interval'=>'60']);
check_activity($unknown['summary']['taskCount']===4&&$unknown['scope']['parserIdentityVerified']===false,'unattributed and mixed tasks remain only in all-scope result');
$invalid=[];foreach([['day'=>'2026-02-30'],['day'=>'2026-11-27'],['region'=>'BOGUS'],['interval'=>'5'],['day'=>$day,'ownerId'=>$owner]] as $query){try{$service->read($query);}catch(InvalidArgumentException){$invalid[]=$query;}}
check_activity(count($invalid)===5,'invalid and arbitrary scope filters are rejected');
check_activity($service->read(['day'=>'2026-11-24'])['available']===false,'empty local coverage is not mislabeled as message-zero telemetry');
echo "PASSED $passed local activity assertions. Isolated state: ".basename($path).PHP_EOL;
