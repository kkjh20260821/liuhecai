<?php
use app\support\AccountDirectory;

/** Dedicated browser samples; never used by seed-demo or a day-to-day preview. */
function membership_renewal_fixture(array $state): array
{
    $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Shanghai'));
    $parent=array_merge(AccountDirectory::primary($state),[
        'membershipStatus'=>'PAID','planCode'=>'ENTERPRISE','planName'=>'专业版',
        'expiresAt'=>$now->modify('+5 days')->format(DATE_ATOM),'rewardRate'=>20,
    ]);
    AccountDirectory::save($state,$parent);
    $state['walletBalances'][$parent['id']]=250000;
    foreach(['child','grandchild','unknown','disabled','deleted'] as $name){
        $id='renewal-'.$name;
        $row=array_merge($parent,[
            'id'=>$id,'login'=>$id.'@example.test','displayName'=>'续费测试 '.$name,
            'parentId'=>$name==='grandchild'?'renewal-child':$parent['id'],'depth'=>$name==='grandchild'?2:1,
            'passwordHash'=>password_hash('RenewalTest_123',PASSWORD_BCRYPT),
            'planCode'=>$name==='unknown'?'LEGACY_UNKNOWN':'BASIC','planName'=>$name==='unknown'?'旧套餐':'基础版',
            'expiresAt'=>$now->modify('+1 day')->format(DATE_ATOM),'rewardRate'=>5,
            'status'=>match($name){'disabled'=>'DISABLED','deleted'=>'DELETED',default=>'ACTIVE'},
            'revision'=>1,
        ]);
        AccountDirectory::save($state,$row);
        $state['walletBalances'][$id]=0;
    }
    return $state;
}
