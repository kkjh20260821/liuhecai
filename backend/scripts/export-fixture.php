<?php
/** Test-only fixture factory; not included by application runtime. */
function export_fixture(int $count=251): array
{
    $state=app\support\JsonStore::upgrade(app\support\JsonStore::seed());
    $state['orders']=[];$person=$state['salespersons'][0];
    $context=app\support\PlayConfig::context($person,'TE_MA');
    $issue=app\support\IssueCatalog::current($state,'MACAU')['issueNumber'];
    for($i=1;$i<=$count;$i++){
        $state['orders'][]=app\support\OrderLedger::normalize(['id'=>'export_order_'.$i,'ownerId'=>'demo-account','requestId'=>'fixture_'.$i,
            'salespersonId'=>'manager','salespersonName'=>'管理员补货','lotteryCode'=>'MACAU','issueNumber'=>$issue,'playCode'=>'TE_MA','playName'=>'特码',
            'rawText'=>$i===1?"长原文专用 苹果\n".str_repeat('复式核对 emoji😀 号码与金额，请按原文逐项回读。',8):($i===2?' \t=HYPERLINK("example")':($i===3?'#1. special 7 10元':'导出样本 '.$i)),
            'createdAt'=>'2026-11-24 12:00:00','totalAmount'=>'10.00','combinationCount'=>1,'status'=>$i===1?'SETTLED':'RECORDED',
            'configSnapshot'=>$context,'items'=>[['selection'=>[7],'number'=>7,'amount'=>'10.00','cents'=>1000,'odds'=>47,'rebateRate'=>4,
                'rebateAmount'=>'0.40','winAmount'=>$i===1?'470.00':null]],'winAmount'=>$i===1?'470.00':null]);
    }
    return $state;
}
