<?php
function continuous_intake_browser_fixture(array $state):array
{
    $state['intakePolicy']=['mode'=>'CONTINUOUS','markets'=>['MACAU'=>['rollover'=>'DAILY'],'HONGKONG'=>['rollover'=>'CATALOG']]];
    foreach(['MACAU','HONGKONG'] as $market){
        $draw=(new DateTimeImmutable('+2 hours',new DateTimeZone('Asia/Shanghai')))->format(DATE_ATOM);
        $state['issueCatalog']['markets'][$market]['current']='2026801';
        $state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>'2026801','businessDate'=>substr($draw,0,10),'openAt'=>(new DateTimeImmutable('+1 hour',new DateTimeZone('Asia/Shanghai')))->format(DATE_ATOM),'drawAt'=>$draw,'status'=>'CLOSED','numbers'=>[],'special'=>null]];
        $state['lotteryManagement'][$market]=['revision'=>1,'autoMode'=>false,'openTime'=>'17:30:00','drawTime'=>'21:30:00','managedIssues'=>['2026801'=>['revision'=>1,'accountOpening'=>true,'previousCurrent'=>null]]];
    }
    $state['orders']=[];return $state;
}
