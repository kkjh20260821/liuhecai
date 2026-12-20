<?php
function opening_times_fixture(array $state):array
{
    $state['adminSessions']['opening-super']=['login'=>'opening-super@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];
    $state['adminSessions']['opening-org']=['login'=>'opening-org@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_ISSUES'],'businessAccountId'=>'org','expiresAt'=>time()+3600];
    $state['adminSessions']['opening-denied']=['login'=>'denied','roles'=>['ACCOUNTING'],'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];
    foreach(['org'=>null,'child'=>'org','grand'=>'child','outside'=>null] as $id=>$parent){
        $account=app\support\AccountDirectory::primary($state);$account['id']=$id;$account['login']=$id.'@example.test';$account['parentId']=$parent;$account['status']='ACTIVE';app\support\AccountDirectory::save($state,$account);
    }
    foreach(['MACAU','HONGKONG'] as $market){
        $state['issueCatalog']['markets'][$market]['current']='2026330';
        $state['issueCatalog']['markets'][$market]['items']=[
            ['issueNumber'=>'2026329','businessDate'=>'2026-11-25','drawAt'=>'2026-11-25 21:34:00','openAt'=>'2026-11-25 17:30:00','status'=>'CLOSED','numbers'=>[1,2,3,4,5,6],'special'=>7],
            ['issueNumber'=>'2026330','businessDate'=>'2026-11-26','drawAt'=>'2026-11-26 23:30:00','openAt'=>'2026-11-26 17:30:00','status'=>'OPEN','numbers'=>[],'special'=>null]
        ];
        $state['lotteryManagement'][$market]=['autoMode'=>false,'revision'=>0,'openTime'=>'17:30:00','drawTime'=>'23:30:00','managedIssues'=>['2026330'=>['accountOpening'=>true,'previousCurrent'=>'2026329','revision'=>1]]];
    }return $state;
}
