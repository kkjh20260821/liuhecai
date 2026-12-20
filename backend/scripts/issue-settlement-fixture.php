<?php
use app\support\{AccountDirectory,PlayConfig,IssueCatalog};
function issue_settlement_fixture(array $s):array
{
    $owner=AccountDirectory::primary($s)['id'];$config=PlayConfig::context(['playConfigs'=>PlayConfig::defaults(),'shareRate'=>15,'rebateEnabled'=>true],'TE_MA');
    $make=fn($id,$who,$num)=>['id'=>$id,'ownerId'=>$who,'salespersonId'=>'manager','salespersonName'=>'管理员/补货','lotteryCode'=>'MACAU','issueNumber'=>'2026801','playCode'=>'TE_MA','playName'=>'特码','status'=>'RECORDED','revision'=>0,'createdAt'=>'2026-11-27T12:00:00+08:00','totalAmount'=>'10.00','configSnapshot'=>$config,'items'=>[['id'=>$id.'-item','selection'=>[$num],'number'=>$num,'amount'=>'10.00','cents'=>1000]]];
    $s['orders']=[$make('settlement-win',$owner,7),$make('settlement-lose',$owner,8)];
    $s['accounts']['settlement-child']=['id'=>'settlement-child','login'=>'settlement-child@example.test','displayName'=>'结算验证下级','passwordHash'=>password_hash('Fixture_12345',PASSWORD_BCRYPT),'parentId'=>$owner,'status'=>'ACTIVE','roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS,'depth'=>1,'version'=>1,'revision'=>1,'membershipStatus'=>'DEMO'];
    $s['accountBusiness']['settlement-child']=['salespersons'=>[['id'=>'manager','name'=>'管理员/补货','shortName'=>'管理','kind'=>'MANAGER','version'=>1]],'orders'=>[$make('settlement-child-win','settlement-child',7)]];
    foreach(IssueCatalog::MARKETS as $market){$s['issueCatalog']['markets'][$market]['current']='2026802';$s['issueCatalog']['markets'][$market]['items']=[
        ['issueNumber'=>'2026801','businessDate'=>'2026-11-27','openAt'=>'2026-11-27T10:00:00+08:00','drawAt'=>'2026-11-27T20:00:00+08:00','status'=>'CLOSED','numbers'=>[1,2,3,4,5,10],'special'=>7],
        ['issueNumber'=>'2026802','businessDate'=>'2026-11-28','openAt'=>'2026-11-28T10:00:00+08:00','drawAt'=>'2026-11-28T20:00:00+08:00','status'=>'OPEN','numbers'=>[],'special'=>null]
    ];}
    foreach(['root'=>['SUPER_ADMIN'],'reader'=>['ADMIN']] as $id=>$roles)$s['adminSessions'][$id]=['login'=>$id.'@fixture.test','roles'=>$roles,'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];
    unset($s['settlementPolicies'],$s['settlementOperations'],$s['settlementIssueStates']);return $s;
}
