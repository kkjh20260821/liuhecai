<?php
use app\support\AccountDirectory;

/** Local isolated Playwright fixture; excluded from normal startup. */
function admin_members_browser_fixture(array $state): array
{
    $base=AccountDirectory::primary($state);$now=time();
    foreach(['life-a','life-b','future','expired','locked-a','locked-b','revision','disabled'] as $key){
        $id='am-'.$key;
        $row=array_merge($base,[
            'id'=>$id,'login'=>$id.'@example.test','displayName'=>'会员样例 '.$key,
            'passwordHash'=>password_hash('MemberTest_123',PASSWORD_BCRYPT),'version'=>1,'revision'=>1,
            'parentId'=>$key==='life-b'?'am-life-a':$base['id'],'depth'=>$key==='life-b'?2:1,
            'status'=>$key==='disabled'?'DISABLED':'ACTIVE','membershipStatus'=>$key==='expired'?'TRIAL':'PAID',
            'planCode'=>'BASIC','planName'=>'基础版','rewardRate'=>0,'createdAt'=>gmdate(DATE_ATOM,$now-864000),
            'expiresAt'=>gmdate(DATE_ATOM,$now+($key==='expired'?-86400:864000)),
        ]);
        AccountDirectory::save($state,$row);$state['walletBalances'][$id]=12345;
    }
    $state['members'][]=array_merge($state['members'][0],[
        'id'=>'finance-same-email','login'=>'am-life-a@example.test','displayName'=>'独立财务样本','balance'=>'77.00',
    ]);
    foreach(['am-locked-a','am-locked-b'] as $id){
        $key=hash('sha256','login|127.0.0.1|'.$id.'@example.test');
        $state['authAttempts'][$key]=['kind'=>'login','accountId'=>$id,'count'=>6,'resetAt'=>$now+3600];
    }
    $state['adminSessions']['am-scoped-admin']=['login'=>'scoped@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_MEMBERS'],'managedAccountIds'=>['am-future'],'expiresAt'=>$now+3600];
    $state['adminSessions']['am-feedback-admin']=['login'=>'feedback@example.test','roles'=>['ADMIN'],'permissions'=>[],'expiresAt'=>$now+3600];
    return $state;
}
