<?php
use app\support\AccountDirectory;

/** Test-only historical records use one captured clock; never load this into preview state. */
function invitation_orders_fixture(array $state): array
{
    $parent=AccountDirectory::primary($state);$zone=new DateTimeZone('Asia/Shanghai');
    $anchor=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d');
    $end=new DateTimeImmutable($anchor.' 17:00:00',$zone);$previous=$end->modify('-1 day')->setTime(12,0);
    foreach(['a','b','grandchild','deleted'] as $name){
        $id='history-child-'.$name;
        $row=array_merge($parent,['id'=>$id,'login'=>$id.'@example.test','displayName'=>'历史统计 '.strtoupper($name),'parentId'=>$name==='grandchild'?'history-child-a':$parent['id'],'depth'=>$name==='grandchild'?2:1,'membershipStatus'=>'TRIAL','status'=>$name==='deleted'?'DELETED':'ACTIVE','passwordHash'=>password_hash('InviteHistory_123',PASSWORD_BCRYPT),'expiresAt'=>date(DATE_ATOM,time()+604800),'rewardRate'=>0,'revision'=>1]);
        AccountDirectory::save($state,$row);
        $count=$name==='a'?4:($name==='b'?2:1);$orders=[];
        for($i=0;$i<$count;$i++)$orders[]=['id'=>$id.'-order-'.$i,'ownerId'=>$id,'createdAt'=>$previous->modify('-'.$i.' days')->format(DATE_ATOM),'status'=>$i===3?'ERROR':'RECORDED','items'=>array_fill(0,49,['number'=>1,'amount'=>'1.00']),'totalAmount'=>'49.00','rawText'=>'PRIVATE HISTORY '.$name,'lotteryCode'=>$i%2?'HONGKONG':'MACAU'];
        $orders[]=['id'=>$id.'-deleted','ownerId'=>$id,'createdAt'=>$previous->format('Y-m-d H:i:s'),'status'=>'DELETED'];
        $state['accountBusiness'][$id]['orders']=$orders;
    }
    return $state;
}
