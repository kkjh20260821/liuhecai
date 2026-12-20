<?php
/** Synthetic imported catalog for isolated verification, never a production seed or scheduler. */
function issues_fixture(array $state): array
{
    $macau=[];
    for($offset=0;$offset<25;$offset++){
        $date=(new DateTimeImmutable('2026-01-12',new DateTimeZone('Asia/Shanghai')))->modify('-'.$offset.' days');
        $issue=$date->format('Y').str_pad((string)((int)$date->format('z')+1),3,'0',STR_PAD_LEFT);
        $row=['issueNumber'=>$issue,'businessDate'=>$date->format('Y-m-d'),'drawAt'=>$date->format('Y-m-d').' 21:34:00',
            'status'=>$offset===0?'OPEN':($offset===1?'CLOSED':'SETTLED'),
            'numbers'=>$offset===0?[]:[1,2,3,4,5,6],'special'=>$offset===0?null:7];
        if($offset%2===0)$row['openAt']=$date->format('Y-m-d').'T16:45:20+08:00';
        if($issue==='2026001'){
            $row['winningNumbers']=array_map(fn($n)=>['number'=>str_pad((string)$n,2,'0',STR_PAD_LEFT),
                'zodiac'=>'蛇','element'=>'金','color'=>'blue'],range(1,7));
        }
        $macau[]=$row;
    }
    // Deliberately unsorted: the service, not fixture insertion order, determines pagination.
    $macau=array_reverse($macau);
    $hongkong=[];
    foreach(['2026003'=>'2026-01-10','2026001'=>'2026-01-03','2026002'=>'2026-01-06'] as $issue=>$date){
        $current=(string)$issue==='2026003';
        $hongkong[]=['issueNumber'=>(string)$issue,'businessDate'=>$date,'drawAt'=>$date.' 21:30:00',
            'status'=>$current?'OPEN':'SETTLED','numbers'=>$current?[]:[11,12,13,14,15,16],'special'=>$current?null:17];
    }
    $state['issueCatalog']=app\support\IssueCatalog::validate(['source'=>'isolated-issues-verification',
        'markets'=>['MACAU'=>['name'=>'澳门','current'=>'2026012','drawTime'=>'21:34:00','items'=>$macau],
            'HONGKONG'=>['name'=>'香港','current'=>'2026003','drawTime'=>'21:30:00','items'=>$hongkong]]]);
    $state['issueSettings']=['macau'=>'17:30','hongkong'=>'08:00'];
    $state['orders']=[];
    $add=function(string $id,int $count,string $owner='demo-account',string $status='RECORDED',string $lottery='MACAU',string $issue='2026012')use(&$state):array {
        $items=[];
        for($i=1;$i<=$count;$i++)$items[]=['id'=>$id.'-item-'.$i,'number'=>$i,'selection'=>[$i],'amount'=>$i===1?'0.10':'99999.99'];
        $order=['id'=>$id,'requestId'=>$id,'ownerId'=>$owner,'revision'=>0,'salespersonId'=>'manager','salespersonName'=>'管理员/补货',
            'lotteryCode'=>$lottery,'issueNumber'=>$issue,'status'=>$status,'createdAt'=>'2026-01-12 18:00:00',
            'playName'=>'特码','playCode'=>'TE_MA','rawText'=>'隔离开奖测试 '.$id,'selectionText'=>'01',
            'totalAmount'=>'123456.78','configSnapshot'=>['oddsA'=>48,'rebateRate'=>4],'items'=>$items];
        $state['orders'][]=$order;return $order;
    };
    $add('issues-main-a',2);$add('issues-main-b',1);
    $add('issues-deleted',5,'demo-account','DELETED');
    $foreign=$add('issues-foreign',4,'issues-other');
    $add('issues-hongkong',1,'demo-account','RECORDED','HONG_KONG','2026003');
    $add('issues-history',1,'demo-account','SETTLED','MACAU','2025365');
    $state['accounts']['issues-other']=['id'=>'issues-other','login'=>'issues-other@example.test','displayName'=>'开奖隔离账号',
        'status'=>'ACTIVE','revision'=>1,'version'=>1,'parentId'=>'demo-account','depth'=>1,'expiresAt'=>null,
        'membershipStatus'=>'DEMO','roles'=>['BOSS'],'permissions'=>\app\support\AccountDirectory::PERMISSIONS,'rewardRate'=>0,'passwordHash'=>null];
    $state['accountBusiness']['issues-other']=['orders'=>[$foreign],'issueSettings'=>['macau'=>'09:15','hongkong'=>'10:00']];
    return $state;
}
