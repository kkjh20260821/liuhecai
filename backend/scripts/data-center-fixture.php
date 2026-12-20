<?php
/** Non-settled local records for read-model verification only. */
function data_center_fixture(array $state): array
{
    $state['orders']=[];
    $state['salespersons']=[['id'=>'manager','name'=>'管理员/补货','shortName'=>'管理'],['id'=>'dc-person','name'=>'来源验证业务员','shortName'=>'来源']];
    $macau=app\support\IssueCatalog::current($state,'MACAU')['issueNumber'];$hongkong=app\support\IssueCatalog::current($state,'HONGKONG')['issueNumber'];$serial=0;
    $add=function(string $play,array $selection,string $amount,string $person='manager',?float $odds=null)use(&$state,&$serial,$macau):void {
        $code=app\support\PlayRules::codes()[$play];$id='dc-order-'.str_pad((string)++$serial,3,'0',STR_PAD_LEFT);
        $config=app\support\PlayConfig::context(['shareRate'=>30],$code);if($odds!==null)$config['oddsA']=$odds;
        $item=['id'=>$id.'-item','selection'=>$selection,'amount'=>$amount];
        if(count($selection)===1)$item['number']=$selection[0];
        $state['orders'][]=['id'=>$id,'requestId'=>$id,'ownerId'=>'demo-account','revision'=>0,'salespersonId'=>$person,'salespersonName'=>$person==='manager'?'管理员/补货':'来源验证业务员',
            'lotteryCode'=>'MACAU','issueNumber'=>$macau,'status'=>'RECORDED','createdAt'=>'2026-11-24 10:00:00','playName'=>$play,'playCode'=>$code,
            'rawText'=>'来源测试 '.$id,'selectionText'=>implode(',',$selection),'totalAmount'=>$amount,'configSnapshot'=>$config,'items'=>[$item]];
    };
    for($i=0;$i<12;$i++)$add('特码',[1],'1.00');
    $add('特码',[1],'1.00','dc-person',60);$add('特码',[2],'20.00');
    $add('平码',[49],'0.10');$add('平码',[49],'0.20');$add('平特尾',[0],'2.00');$add('平特肖',['马'],'3.00');
    for($a=2;$a<=11;$a++)for($b=$a+1;$b<=12;$b++)$add('三中三',[1,$a,$b],'1.00');
    $add('二全中',[1,2],'5.00');$add('四不中',[1,2,3,4],'4.00');$add('二肖连',['马','蛇'],'5.00');$add('二尾连',[0,1],'6.00');
    foreach(['foreign','deleted','old','hongkong'] as $type){$copy=$state['orders'][0];$copy['id']='dc-excluded-'.$type;$copy['items'][0]['id']=$copy['id'].'-item';$copy['totalAmount']=$copy['items'][0]['amount']='999.00';
        if($type==='foreign')$copy['ownerId']='other-account';if($type==='deleted')$copy['status']='DELETED';if($type==='old')$copy['issueNumber']='1900001';if($type==='hongkong'){$copy['lotteryCode']='HONGKONG';$copy['issueNumber']=$hongkong;}$state['orders'][]=$copy;
    }
    return $state;
}
