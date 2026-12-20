<?php
use app\support\AccountDirectory;

/** Isolated Playwright identities; never loaded by a normal application boot. */
function membership_access_fixture(array $state): array
{
    $base=AccountDirectory::primary($state);
    foreach(['trial','paid','recover','active'] as $kind){
        $id='access-'.$kind;
        $row=array_merge($base,[
            'id'=>$id,'login'=>$id.'@example.test','displayName'=>'访问验证 '.$kind,
            'passwordHash'=>password_hash('AccessTest_123',PASSWORD_BCRYPT),
            'parentId'=>$base['id'],'depth'=>1,'membershipStatus'=>$kind==='trial'?'TRIAL':'PAID',
            'planCode'=>$kind==='trial'?'TRIAL':'ENTERPRISE','planName'=>$kind==='trial'?'试用套餐':'专业版',
            'expiresAt'=>date(DATE_ATOM,time()+($kind==='active'?86400:-86400)),'rewardRate'=>0,
        ]);
        AccountDirectory::save($state,$row);
        $state['walletBalances'][$id]=123456;
    }
    $child=array_merge($base,[
        'id'=>'access-child','login'=>'access-child@example.test','displayName'=>'到期账号的直属下级',
        'parentId'=>'access-paid','depth'=>2,'membershipStatus'=>'TRIAL','planCode'=>'TRIAL','planName'=>'试用套餐',
        'expiresAt'=>date(DATE_ATOM,time()+86400),'rewardRate'=>0,
    ]);
    AccountDirectory::save($state,$child);
    return $state;
}
