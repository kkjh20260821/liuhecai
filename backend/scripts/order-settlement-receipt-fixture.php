<?php
require_once __DIR__.'/data-center-settlement-fixture.php';
use app\support\{PlayConfig};
function order_settlement_receipt_fixture(array $state):array
{
    $state=data_center_settlement_fixture($state);
    $state['salespersons'][]=['id'=>'finance-person','name'=>'结算业务员','kind'=>'SALESPERSON','status'=>'ACTIVE','version'=>1,'rebateEnabled'=>false];
    foreach($state['orders'] as &$o)if(in_array($o['id'],['settlement-win','settlement-lose'],true)){$o['salespersonId']='finance-person';$o['salespersonName']='结算业务员';$o['rawText']=$o['id']==='settlement-win'?'原单中奖验证':'原单未中验证';}unset($o);
    $config=PlayConfig::context(['playConfigs'=>PlayConfig::defaults(),'shareRate'=>15,'rebateEnabled'=>false],'TE_MA');$config['oddsA']=0.01;$config['rebateRate']=0;$config['rebateEnabled']=false;
    $state['salespersons'][]=['id'=>'zero-person','name'=>'零派奖验证','kind'=>'SALESPERSON','status'=>'ACTIVE','version'=>1];
    $state['orders'][]=['id'=>'settlement-zero-payout','ownerId'=>'demo-account','salespersonId'=>'zero-person','salespersonName'=>'零派奖验证','lotteryCode'=>'MACAU','issueNumber'=>'2026801','playCode'=>'TE_MA','playName'=>'特码','status'=>'RECORDED','revision'=>0,'createdAt'=>date('Y-m-d').'T12:00:00+08:00','rawText'=>'特码07各0.01','totalAmount'=>'0.01','configSnapshot'=>$config,'items'=>[['id'=>'settlement-zero-payout-item','selection'=>[7],'number'=>7,'amount'=>'0.01','cents'=>1]]];
    foreach($state['orders'] as &$order)$order['createdAt']=date('Y-m-d').'T12:00:00+08:00';unset($order);
    return $state;
}
