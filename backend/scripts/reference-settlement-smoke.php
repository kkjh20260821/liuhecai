<?php
require __DIR__.'/bootstrap.php';
use app\support\{ReferenceSettlementCalculator as Calc,PlayRules,PlayConfig};
$passed=0;
function settlement_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
$policy=['version'=>Calc::VERSION,'oddsMode'=>'GROSS','rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET'];
$draw=['lotteryCode'=>'MACAU','issueNumber'=>'2026331','numbers'=>[1,2,3,4,5,10],'special'=>7];
function sample_order(string $code,array $selection,string $amount='10.00'):array{
    $config=PlayConfig::context(['playConfigs'=>PlayConfig::defaults(),'shareRate'=>15,'rebateEnabled'=>true],$code);$config['zodiacConfig']=['yearZodiac'=>'马','year'=>2026,'revision'=>1];
    return ['id'=>'test-'.$code,'playCode'=>$code,'lotteryCode'=>'MACAU','issueNumber'=>'2026331','status'=>'RECORDED','totalAmount'=>$amount,'configSnapshot'=>$config,'items'=>[['selection'=>$selection,'amount'=>$amount]]];
}
$cases=[['TE_MA',[7],47000,'A'],['PING_MA',[1],7000,'A'],['PING_TE_WEI',[0],2000,'B'],['PING_TE_XIAO',['马'],1800,'B'],['SAN_ZHONG_SAN',[1,2,3],600000,'A'],['SAN_ZHONG_ER',[1,2,6],20000,'A'],['ER_ZHONG_ER',[1,2],60000,'A'],['TE_CHUAN',[1,7],100000,'A'],['ER_ZHONG_TE',[1,7],100000,'A']];
foreach([4=>1800,5=>2000,6=>2500,7=>3000,8=>3500,9=>4000,10=>5000,11=>5500,12=>7000,13=>8500,14=>10500,15=>13000] as $n=>$payout)$cases[]=['BU_ZHONG_'.$n,range(20,19+$n),$payout,'A'];
foreach([2=>3500,3=>9000,4=>28000,5=>90000] as $n=>$payout)$cases[]=['XIAO_LIAN_'.$n,array_slice(['马','蛇','龙','兔','虎'],0,$n),$payout,'B'];
foreach([2=>3000,3=>7000,4=>16000,5=>47000] as $n=>$payout)$cases[]=['WEI_LIAN_'.$n,array_slice([0,1,2,3,4],0,$n),$payout,'B'];
foreach($cases as [$code,$selection,$payout,$variant]){
    $order=sample_order($code,$selection);$before=$order;$out=Calc::calculate($order,$draw,$policy);$totals=$out['totals'];
    settlement_check($out['winCount']===1&&$totals['payoutCents']===$payout&&$out['items'][0]['variantCode']===$variant,$code.' independently specified winning fixture');
    settlement_check($totals['playerNetCents']+$totals['operatorNetCents']===0&&$totals['allocatedShareCents']+$totals['retainedCents']===$totals['operatorNetCents']&&$order===$before,$code.' exact signed conservation and immutable input');
}
settlement_check(count($cases)===29&&count(array_unique(array_column($cases,0)))===count(PlayRules::definitions()),'all29 plays exercised');
$out=Calc::calculate(sample_order('SAN_ZHONG_ER',[1,2,3]),$draw,$policy);settlement_check($out['items'][0]['variantCode']==='B'&&$out['totals']['payoutCents']===100000,'three-of-three uses only full-hit B, never A+B');
$out=Calc::calculate(sample_order('ER_ZHONG_TE',[1,2]),$draw,$policy);settlement_check($out['items'][0]['variantCode']==='B'&&$out['totals']['payoutCents']===20000,'two-special regular pair uses B tier');
foreach([['TE_MA',[1]],['PING_MA',[7]],['SAN_ZHONG_SAN',[1,2,7]],['SAN_ZHONG_ER',[1,6,7]],['TE_CHUAN',[1,2]],['ER_ZHONG_ER',[1,7]],['ER_ZHONG_TE',[7,8]],['BU_ZHONG_4',[7,20,21,22]],['PING_TE_WEI',[6]],['PING_TE_XIAO',['牛']],['XIAO_LIAN_2',['马','牛']],['WEI_LIAN_2',[0,6]]] as [$code,$selection]){
    $out=Calc::calculate(sample_order($code,$selection),$draw,$policy);settlement_check($out['winCount']===0&&$out['totals']['payoutCents']===0,$code.' losing boundary');
}
$order=sample_order('TE_MA',[7],'0.01');$order['configSnapshot']['oddsA']='1.5000';$order['configSnapshot']['rebateRate']='0';$order['configSnapshot']['shareRate']='50';$out=Calc::calculate($order,$draw,$policy);
settlement_check($out['totals']['payoutCents']===2&&$out['totals']['operatorNetCents']===-1&&$out['totals']['allocatedShareCents']===-1&&$out['totals']['retainedCents']===0,'half-cent payout and negative share round away from zero');
$order=sample_order('TE_MA',[7]);$net=$policy;$net['oddsMode']='NET';$out=Calc::calculate($order,$draw,$net);settlement_check($out['totals']['payoutCents']===48000,'explicit net odds returns winning principal exactly once');
$order=sample_order('PING_TE_WEI',[1]);$drawRepeated=$draw;$drawRepeated['numbers']=[1,11,21,31,41,10];$out=Calc::calculate($order,$drawRepeated,$policy);settlement_check($out['winCount']===1&&$out['totals']['payoutCents']===1800,'repeated winning tail pays one selection once');
$order=sample_order('TE_MA',[7],'9999999.99');$order['configSnapshot']['oddsA']='99999999.9999';$out=Calc::calculate($order,$draw,$policy);settlement_check(is_int($out['totals']['payoutCents'])&&$out['totals']['payoutCents']===99999999899900000,'large decimal product stays exact without float multiplication');
$root=dirname(__DIR__,2);$example=json_decode(file_get_contents($root.'/tools/verification/reference-settlement-example.json'),true,512,JSON_THROW_ON_ERROR);$out=Calc::calculate($example['order'],$example['draw'],$example['policy']);
settlement_check($out['money']===['stake'=>'20.00','payout'=>'470.00','rebate'=>'0.80','playerNet'=>'450.80','operatorNet'=>'-450.80','allocatedShare'=>'-67.62','retained'=>'-383.18'],'documented win-plus-loss example has exact final money');
$badCases=[];$o=sample_order('TE_MA',[7]);$o['totalAmount']='11.00';$badCases[]=[$o,$draw,$policy];$o=sample_order('PING_TE_XIAO',['马']);unset($o['configSnapshot']['zodiacConfig']);$badCases[]=[$o,$draw,$policy];$o=sample_order('TE_MA',[7]);unset($o['configSnapshot']['shareRate']);$badCases[]=[$o,$draw,$policy];$o=sample_order('TE_MA',[7]);$o['items'][0]['cents']=1;$badCases[]=[$o,$draw,$policy];$d=$draw;$d['special']=1;$badCases[]=[sample_order('TE_MA',[7]),$d,$policy];$d=$draw;$d['issueNumber']='2026332';$badCases[]=[sample_order('TE_MA',[7]),$d,$policy];$p=$policy;unset($p['oddsMode']);$badCases[]=[sample_order('TE_MA',[7]),$draw,$p];
foreach($badCases as $i=>[$order,$d,$p]){try{Calc::calculate($order,$d,$p);throw new RuntimeException('unexpected acceptance');}catch(InvalidArgumentException $e){settlement_check(true,'invalid or missing settlement context rejects '.$i);}}
echo 'PASSED '.$passed.' reference settlement assertions'.PHP_EOL;
