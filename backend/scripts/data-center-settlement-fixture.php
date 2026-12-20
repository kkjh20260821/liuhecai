<?php
require_once __DIR__.'/issue-settlement-fixture.php';
use app\support\{AccountDirectory,PlayRules,PlayConfig,ZodiacConfig};
function data_center_settlement_fixture(array $s):array
{
    $s=issue_settlement_fixture($s);$owner=AccountDirectory::primary($s)['id'];$s['issueCatalog']['markets']['MACAU']['current']='2026801';$s['issueCatalog']['markets']['HONGKONG']['current']='2026801';
    $person=$s['salespersons'][0];$person['id']='receipt-person';$person['name']='回执业务员';$s['salespersons'][]=$person;
    foreach(PlayRules::definitions() as $name=>$rule){
        $code=PlayRules::codes()[$name];if($code==='TE_MA')continue;
        $selection=match($rule['kind']){'生肖'=>array_map(fn($n)=>ZodiacConfig::number($n,'马'),range(1,$rule['size'])),'尾数'=>range(1,$rule['size']),default=>str_starts_with($code,'BU_ZHONG_')?range(20,19+$rule['size']):($code==='TE_CHUAN'?[1,7]:range(1,$rule['size']))};
        $config=PlayConfig::context(['playConfigs'=>PlayConfig::defaults(),'shareRate'=>30,'rebateEnabled'=>true],$code);$config['zodiacConfig']=['year'=>2026,'yearZodiac'=>'马','revision'=>0];$id='receipt-'.$code;
        $item=['id'=>$id.'-item','selection'=>$selection,'amount'=>'5.00','cents'=>500];if($rule['size']===1)$item['number']=$selection[0];
        $s['orders'][]=['id'=>$id,'ownerId'=>$owner,'salespersonId'=>'receipt-person','salespersonName'=>'回执业务员','lotteryCode'=>'MACAU','issueNumber'=>'2026801','playCode'=>$code,'playName'=>$name,'status'=>'RECORDED','revision'=>0,'createdAt'=>'2026-11-27T13:00:00+08:00','totalAmount'=>'5.00','configSnapshot'=>$config,'items'=>[$item]];
    }
    return $s;
}
