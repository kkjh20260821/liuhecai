<?php
require __DIR__.'/bootstrap.php';

$sources=glob(dirname(__DIR__,2).'/docs/evidence/quick-preview-*-20261124.json');
$sources=array_merge($sources,glob(dirname(__DIR__,2).'/docs/evidence/zodiac-package-*-live-20261124.json'));
$samples=[];$configs=[];
foreach($sources as $source){
    $document=json_decode(file_get_contents($source),true,512,JSON_THROW_ON_ERROR);
    foreach($document['observations']??[] as $observation){
        if(isset($observation['input']['defaultLotteryCode']))continue; // trace uses a different public contract
        if($observation['sample']==='package-six-small'&&$observation['status']===500){
            echo "NOT COMPARED package-six-small: source returned HTTP 500; local rejection is verified separately.\n";continue;
        }
        $samples[]=$observation;$data=$observation['result']['data']??null;
        if(!$data||$data['playCode']==='MIXED')continue;
        $configs[$data['playCode']]=['A'=>['odds'=>$data['odds'],'rebateRate'=>$data['rebateRate']],
            'B'=>['odds'=>$data['oddsB'],'rebateRate'=>$data['rebateRate']]];
    }
}
if(count($samples)<50)throw new RuntimeException('Missing independently captured source previews');
$state=app\support\JsonStore::seed();
foreach(['MACAU'=>'2026327','HONGKONG'=>'2026123'] as $market=>$issue){
    $state['issueCatalog']['markets'][$market]['current']=$issue;
    $state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];
}
$person=['id'=>'manager','updatedAt'=>'source-fixture','playConfigs'=>app\support\PlayConfig::defaults()];
foreach($person['playConfigs'] as &$row){$observed=$configs[$row['playCode']][$row['variantCode']]??null;if($observed)$row=array_merge($row,$observed);}unset($row);
$fields=['lotteryCode','issueNumber','playCode','playName','numbers','combinations','selections','selectionOdds','selectionRebateRates','selectionAmounts','betCount','unitAmount','totalAmount','odds','oddsB','rebateRate','rebateAmount','shareRate','normalizedText','bookingIssues'];
$passed=0;$failures=[];
foreach($samples as $sample){
    try{
        $result=app\support\QuickParser::parse($state,$person,$sample['input'])['preview'];
        if($sample['status']!==200)throw new RuntimeException('Expected source rejection, local parser accepted');
        $expected=$sample['result']['data'];
        foreach($fields as $field)if(($result[$field]??null)!=($expected[$field]??null))throw new RuntimeException($field.' expected='.json_encode($expected[$field]??null,JSON_UNESCAPED_UNICODE).' got='.json_encode($result[$field]??null,JSON_UNESCAPED_UNICODE));
        if(!preg_match('/^[a-f0-9]{64}$/D',$result['previewCheck']))throw new RuntimeException('Invalid local preview identity');
    }catch(app\support\QuickParseException $e){if($sample['status']===200||$e->errorCode!==$sample['result']['code']){$failures[]=$sample['sample'].': '.$e->getMessage();continue;}}
    catch(Throwable $e){$failures[]=$sample['sample'].': '.$e->getMessage();continue;}
    $passed++;echo 'PASS '.$sample['sample'].PHP_EOL;
}
foreach($failures as $failure)echo 'FAIL '.$failure.PHP_EOL;
echo "Source preview fixtures: $passed/".count($samples)." passed; ".count($configs)." distinct plays.\n";
echo "Compared semantic/financial outputs with observed configuration. previewCheck hashes are intentionally local.\n";
exit($failures?1:0);
