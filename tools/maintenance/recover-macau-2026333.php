<?php
/** Offline, one-issue maintenance planner. Does not open StoreFactory or change a live state file. */
require_once dirname(__DIR__,2).'/backend/vendor/autoload.php';

function recover_macau333(array $before,string $at):array
{
    $jobId='purge_29af92024856b24cb2ba210e';$scope='MACAU:2026333';$issue='2026333';
    $job=$before['issueDeletionJobs'][$jobId]??null;
    if(!is_array($job)||$job['lotteryCode']!=='MACAU'||$job['issueNumber']!==$issue||$job['status']!=='COMPLETED'||empty($job['catalogRemoved'])||$job['completed']!==4||$job['total']!==4||count($job['units'])!==4)throw new RuntimeException('Expected completed exact four-unit deletion audit');
    if(isset($before['issueDeletionRecoveries'][$jobId]))throw new RuntimeException('This deletion already has a recovery receipt; inspect instead of repeating');
    if(($before['issueDeletionFences'][$scope]['jobId']??null)!==$jobId||($before['issueDeletionSlots'][$scope]??null)!==$jobId)throw new RuntimeException('Deletion fence/slot has changed');
    if(($before['issueCatalog']['markets']['MACAU']['current']??null)!==null)throw new RuntimeException('Current issue has changed; do not overwrite a newer current pointer');
    if(\app\support\IssueDeletionScope::findRow($before,'MACAU',$issue)!==null)throw new RuntimeException('Target issue already exists');
    foreach(['quickTasks','settlementOperations','issueDeletionJobs','currentDocumentRuns','quickImageCases'] as $key){
        foreach($before[$key]??[] as $row)if(in_array($row['status']??'', ['QUEUED','RUNNING','PENDING','PROCESSING','PREVIEW'],true))throw new RuntimeException('Wait for active work: '.$key);
    }
    $snapshot=$job['catalogSnapshot']??[];$row=$snapshot['row']??null;$policy=$snapshot['management']??null;
    if(!is_array($row)||$row['issueNumber']!==$issue||$row['status']!=='CLOSED'||!empty($row['numbers'])||($row['special']??null)!==null||($snapshot['current']??null)!==$issue||!is_array($policy))throw new RuntimeException('Deleted issue snapshot is incomplete or unexpectedly settled');
    $next=$before;$orders=[];$receipts=[];$cents=0;
    foreach($job['units'] as $unit){
        if($unit['owner']!=='demo-account'||!in_array($unit['collection'],['orders','lastRequestIds'],true)||\app\support\ParserRuleConfig::digest($unit['record'])!==$unit['hash'])throw new RuntimeException('Unexpected scope or damaged audit record');
        if($unit['collection']==='orders'){
            $original=$unit['record'];
            if(!$unit['list']||!is_int($unit['key'])||$original['ownerId']!=='demo-account'||$original['lotteryCode']!=='MACAU'||$original['issueNumber']!==$issue||$original['status']!=='RECORDED'||!empty($original['settledAt']))throw new RuntimeException('Only original recorded orders can be recovered');
            if(!preg_match('/^(\d+)\.(\d{2})$/D',$original['totalAmount'],$money))throw new RuntimeException('Invalid exact original amount');
            $cents+=(int)$money[1]*100+(int)$money[2];$sum=0;
            foreach($original['items'] as $item){if(!isset($item['cents'])||!is_int($item['cents']))throw new RuntimeException('Missing exact original item cents');$sum+=$item['cents'];}
            if($sum!==((int)$money[1]*100+(int)$money[2]))throw new RuntimeException('Original header/item amounts disagree');
            foreach(\app\support\IssueDeletionScope::buckets($before) as $business)foreach($business['orders']??[] as $existing){
                if($existing['id']===$original['id']||($existing['requestId']??null)===$original['requestId'])throw new RuntimeException('Order or original request identity already exists');
            }
            $orders[]=$unit;
        }else{
            if($unit['list']||!is_string($unit['key'])||array_key_exists($unit['key'],$before['lastRequestIds']??[]))throw new RuntimeException('Original receipt key conflicts');
            $receipts[]=$unit;
        }
    }
    if(count($orders)!==2||count($receipts)!==2||$cents!==15000)throw new RuntimeException('Expected two original orders totaling exactly 150.00');
    foreach($receipts as $unit){
        $reply=$unit['record']['response']??null;$saved=$reply['order']??$reply['data']['order']??null;
        if(!is_array($saved))throw new RuntimeException('Receipt order snapshot missing');
        $matches=array_values(array_filter($orders,fn($u)=>$u['record']['id']===($saved['id']??null)));
        if(count($matches)!==1||\app\support\ParserRuleConfig::digest($saved)!==$matches[0]['hash'])throw new RuntimeException('Receipt does not identify an exact restored order');
    }
    usort($orders,fn($a,$b)=>$a['key']<=>$b['key']);
    foreach($orders as $unit){array_splice($next['orders'],min($unit['key'],count($next['orders'])),0,[$unit['record']]);}
    foreach($receipts as $unit)$next['lastRequestIds'][$unit['key']]=$unit['record'];
    $next['issueCatalog']['markets']['MACAU']['items'][]=$row;
    $next['issueCatalog']['markets']['MACAU']['current']=$issue;
    $policy['revision']=($policy['revision']??0)+1;
    $next['lotteryManagement']['MACAU']['managedIssues'][$issue]=$policy;
    $next['lotteryManagement']['MACAU']['revision']++;
    unset($next['issueDeletionFences'][$scope],$next['issueDeletionSlots'][$scope]);
    $next['lotterySync']['MACAU']['state']='WAITING';
    $next['lotterySync']['MACAU']['message']='已定向恢复澳门333期与原单，等待下一轮采集';
    $next['lotterySync']['MACAU']['nextAttemptAt']=0;
    unset($next['lotterySync']['MACAU']['leaseToken'],$next['lotterySync']['MACAU']['leaseExpiresAt']);
    $receipt=['id'=>'recover_macau_2026333_20261129','jobId'=>$jobId,'scope'=>$scope,'recoveredAt'=>$at,'actor'=>'LOCAL_DEPLOYMENT_OPERATOR','jobDigest'=>\app\support\ParserRuleConfig::digest($job),
        'orderIds'=>array_column(array_column($orders,'record'),'id'),'recordHashes'=>array_column($job['units'],'hash'),'totalCents'=>$cents,'restoredOrders'=>2,'restoredReceipts'=>2,'settlementTriggered'=>false];
    $next['issueDeletionRecoveries'][$jobId]=$receipt;
    $next['adminAudit'][]=['id'=>$receipt['id'],'actor'=>$receipt['actor'],'action'=>'ISSUE_DELETION_OFFLINE_RECOVERY','entityId'=>$jobId,'createdAt'=>$at,'context'=>$receipt];
    \app\support\IssueCatalog::validate($next['issueCatalog'],true);
    $allowed=['orders','lastRequestIds','issueCatalog','lotteryManagement','issueDeletionFences','issueDeletionSlots','lotterySync','issueDeletionRecoveries','adminAudit'];
    foreach(array_unique([...array_keys($before),...array_keys($next)]) as $key)if(!in_array($key,$allowed,true)&&($before[$key]??null)!==($next[$key]??null))throw new RuntimeException('Unrelated state changed: '.$key);
    $removed=$next['orders'];$restoredIds=array_column(array_column($orders,'record'),'id');$removed=array_values(array_filter($removed,fn($r)=>!in_array($r['id'],$restoredIds,true)));
    if($removed!==$before['orders'])throw new RuntimeException('Unrelated orders changed');
    if($next['issueDeletionJobs']!==$before['issueDeletionJobs'])throw new RuntimeException('Original deletion audit changed');
    \app\support\IssueDeletionGuard::enforce($next,$next);
    return [$next,$receipt];
}

if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    if($argc!==4)throw new RuntimeException('Usage: php recover-macau-2026333.php stopped-state.json candidate.json plan.json');
    $before=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
    if(file_exists($argv[2])||file_exists($argv[3]))throw new RuntimeException('Preserve existing candidates and reports');
    [$next,$receipt]=recover_macau333($before,gmdate(DATE_ATOM));
    $encoded=json_encode($next,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    file_put_contents($argv[2],$encoded);
    $plan=$receipt+['inputSha256'=>hash_file('sha256',$argv[1]),'candidateSha256'=>hash('sha256',$encoded),'beforeOrders'=>count($before['orders']),'afterOrders'=>count($next['orders']),'changedKeys'=>array_values(array_filter(array_unique([...array_keys($before),...array_keys($next)]),fn($key)=>($before[$key]??null)!==($next[$key]??null)))];
    file_put_contents($argv[3],json_encode($plan,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
    echo json_encode(['candidateCreated'=>true,'restoredOrders'=>2,'restoredReceipts'=>2,'amount'=>'150.00','current'=>'2026333','originalDeletionAuditPreserved'=>true,'settlementTriggered'=>false]).PHP_EOL;
}
