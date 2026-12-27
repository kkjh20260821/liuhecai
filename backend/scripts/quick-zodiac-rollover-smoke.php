<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,ParserRuleConfig,ParserRuleRuntime,QuickParser,ZodiacConfig};
putenv('DB_DRIVER=json');$count=0;
function rollover_check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo 'PASS '.$label.PHP_EOL;}
function rollover_item(array $items,string $key):?array{foreach($items as $item)if(($item['key']??$item['propertyKey']??null)===$key)return $item;return null;}
$state=JsonStore::seed();
foreach(['MACAU'=>'2026365','HONGKONG'=>'2026364'] as $market=>$issue){$state['issueCatalog']['markets'][$market]['current']=$issue;$state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];}
$state['parserRuleConfig']=ParserRuleConfig::get($state);$publishedHash=ParserRuleConfig::hash($state['parserRuleConfig']['published']);$draftHash=ParserRuleConfig::hash($state['parserRuleConfig']['draft']);
$person=$state['salespersons'][0];$orderHash=ParserRuleConfig::digest($state['orders']??[]);
foreach(['MACAU'=>'2027001','HONGKONG'=>'2026365'] as $market=>$issue){$state['issueCatalog']['markets'][$market]['current']=$issue;$state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];}
rollover_check((int)$state['parserRuleConfig']['published']['reference']['year']===2026,'published parser snapshot remains immutable at its original year');
rollover_check(ParserRuleRuntime::zodiac($state,'2027001')['yearZodiac']==='羊','active issue gets its automatic annual zodiac');
rollover_check(QuickParser::selectorNumbers('龙','2027001',$state)===[4,16,28,40],'direct selector expansion uses the new issue year');
$dragon=QuickParser::parse($state,$person,['rawText'=>'包龙各数5']);
rollover_check($dragon['preview']['betCount']===4&&$dragon['preview']['totalAmount']==20&&$dragon['preview']['numbers']===[4,16,28,40],'dragon wager parses with the current annual numbers');
$wild=QuickParser::parse($state,$person,['rawText'=>'包野肖各数50']);
$annual=ZodiacConfig::conditions($state,2027);$wildSet=rollover_item($annual['items'],'野兽');
rollover_check($wild['preview']['betCount']===count($wildSet['numbers'])&&$wild['preview']['totalAmount']==count($wildSet['numbers'])*50&&$wild['preview']['numbers']===$wildSet['numbers'],'wild-zodiac group and parser use the same rotated numbers');
$picker2026=ParserRuleRuntime::conditions($state,2026);$picker2027=ParserRuleRuntime::conditions($state,2027);
rollover_check($picker2027['ruleSetVersion']!==$picker2026['ruleSetVersion']&&rollover_item($picker2027['items'],'野兽')['numbers']===$wildSet['numbers'],'quick picker version and annual group update together');
$annualSnapshot=ParserRuleRuntime::forYear($state,$state['parserRuleConfig']['published'],2027);
$coverage=[];foreach($annualSnapshot['reference']['zodiacMappings'] as $row)foreach($row['numbers'] as $number)$coverage[$number]=($coverage[$number]??0)+1;
rollover_check(count($coverage)===49&&count(array_filter($coverage,fn($n)=>$n===1))===49,'annual zodiac groups cover 01–49 exactly once');
$custom=$state;$mappings=&$custom['parserRuleConfig']['published']['numberSetMappings'];
foreach($mappings as &$row){if(($row['propertyKey']??'')==='家禽'){$row['numbers']=[1,2];$row['updatedAt']='2026-12-27T00:00:00+00:00';}if(($row['propertyKey']??'')==='野兽')$row['enabled']=false;}unset($row);unset($mappings);
$customSnapshot=ParserRuleRuntime::forYear($custom,$custom['parserRuleConfig']['published'],2027);$customMap=ParserRuleRuntime::numberSets($customSnapshot);
rollover_check($customMap['家禽']===[1,2]&&!isset($customMap['野兽']),'explicit custom numbers and disabled annual aliases are preserved');
$customPicker=ParserRuleRuntime::conditions($custom,2027);
rollover_check(rollover_item($customPicker['items'],'家禽')['numbers']===[1,2]&&!rollover_item($customPicker['items'],'野兽'),'quick picker preserves custom and disabled mapping state');
$savedYear=$state;$savedYear['zodiacConfigs'][2027]=['yearZodiac'=>'鼠','revision'=>3];
rollover_check(ParserRuleRuntime::zodiac($savedYear,'2027001')['yearZodiac']==='鼠'&&QuickParser::selectorNumbers('龙','2027001',$savedYear)===[9,21,33,45],'explicit administrator year mapping overrides the automatic default');
$sameYear=$state;$sameYear['zodiacConfigs'][2026]=['yearZodiac'=>'龙','revision'=>1];
rollover_check(ParserRuleRuntime::zodiac($sameYear,'2026365')['yearZodiac']==='龙'&&QuickParser::selectorNumbers('龙','2026365',$sameYear)===[1,13,25,37,49],'saved zodiac change refreshes same-year runtime mapping');
$mixed=QuickParser::parse($state,$person,['rawText'=>"澳门\n龙各数5\n香港\n龙各数5"]);
$byMarket=[];foreach($mixed['groups'] as $group)$byMarket[$group['lotteryCode']]=$group;
rollover_check(($byMarket['MACAU']['issueNumber']??null)==='2027001'&&$byMarket['MACAU']['configSnapshot']['zodiacConfig']['yearZodiac']==='羊'&&array_column($byMarket['MACAU']['items'],'number')===[4,16,28,40],'Macau parse uses the Macau issue year');
rollover_check(($byMarket['HONGKONG']['issueNumber']??null)==='2026365'&&$byMarket['HONGKONG']['configSnapshot']['zodiacConfig']['yearZodiac']==='马'&&array_column($byMarket['HONGKONG']['items'],'number')===[3,15,27,39],'Hong Kong parse independently uses the Hong Kong issue year');
rollover_check(ParserRuleConfig::hash($state['parserRuleConfig']['published'])===$publishedHash&&ParserRuleConfig::hash($state['parserRuleConfig']['draft'])===$draftHash,'runtime annual derivation does not mutate published rules or draft');
rollover_check(ParserRuleConfig::digest($state['orders']??[])===$orderHash,'runtime annual derivation leaves stored order history unchanged');
echo 'PASSED '.$count.' zodiac rollover assertions'.PHP_EOL;
