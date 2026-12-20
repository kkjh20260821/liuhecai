<?php
use app\support\AccountDirectory;
function business_access_fixture(array $state): array
{
    $base=AccountDirectory::primary($state);
    $modules=['data'=>'DATA_CENTER','sales'=>'SALESPERSONS','review'=>'ORDER_REVIEW','issues'=>'ISSUES','invites'=>'INVITES','account'=>'ACCOUNT','download'=>'DOWNLOAD'];
    foreach($modules+['none'=>'','broken-review'=>'','broken-issues'=>'','staff'=>'','super'=>'','boss'=>''] as $key=>$module){
        $permissions=$module?['BUSINESS_'.$module,'ORDER_REVIEW','AUTO_PROCESS','WECHAT_AUTOMATION']:[];
        if($key==='broken-review')$permissions=['BUSINESS_ORDER_REVIEW'];
        if($key==='broken-issues')$permissions=['BUSINESS_ISSUES'];
        $roles=match($key){'staff'=>['STAFF'],'super'=>['SUPER_ADMIN'],'boss'=>['BOSS'],'broken-issues'=>['ADMIN'],default=>['ADMIN','BOSS']};
        $row=array_merge($base,['id'=>'policy-'.$key,'login'=>'policy-'.$key.'@example.test','displayName'=>'权限验证 '.$key,
            'passwordHash'=>password_hash('PolicyTest_123',PASSWORD_BCRYPT),'parentId'=>$base['id'],'depth'=>1,
            'roles'=>$roles,'permissions'=>$permissions,'membershipStatus'=>'DEMO','expiresAt'=>null]);
        AccountDirectory::save($state,$row);$state['walletBalances'][$row['id']]=10000;
    }
    for($i=1;$i<=13;$i++){
        $row=array_merge($base,['id'=>'policy-child-'.$i,'login'=>'policy-child-'.$i.'@example.test','displayName'=>'直属 '.$i,
            'parentId'=>$i===13?'policy-child-1':'policy-sales','depth'=>$i===13?3:2,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS]);
        AccountDirectory::save($state,$row);
    }
    return $state;
}
