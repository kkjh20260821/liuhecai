<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,LotteryHistoryImport,AccountException};
$document=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/verification/lottery-live-20261129/normalized-ten-issues.json'),true,512,JSON_THROW_ON_ERROR);
$state=JsonStore::seed();$now=strtotime('2026-11-29T18:00:00+08:00');$passed=0;
function history_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
[$after,$summary]=LotteryHistoryImport::merge($state,$document,$now);
foreach(['orders','salespersons','feedback','accountBusiness','settlementOperations','issueSettings'] as $key)history_check(($after[$key]??null)===($state[$key]??null),'preserve '.$key);
foreach(['MACAU','HONGKONG'] as $market){
 history_check($after['issueCatalog']['markets'][$market]['current']===$state['issueCatalog']['markets'][$market]['current'],'preserve current '.$market);
 foreach($document['markets'][$market]['rows'] as $input){$rows=array_values(array_filter($after['issueCatalog']['markets'][$market]['items'],fn($r)=>$r['issueNumber']===$input['issueNumber']));history_check(count($rows)===1&&count($rows[0]['numbers'])===6&&$rows[0]['special']===$input['special'],'exact issue and special '.$input['issueNumber']);}
}
[$again]=LotteryHistoryImport::merge($after,$document,$now);history_check($again===$after,'idempotent replay does not change audit revisions or results');
$bad=$document;$bad['markets']['HONGKONG']['rows'][0]['special']=50;
try{LotteryHistoryImport::merge($state,$bad,$now);throw new RuntimeException('Bad number accepted');}catch(InvalidArgumentException){history_check(true,'second-market invalid input rejects whole proposed import');}
$conflict=$document;$conflict['markets']['MACAU']['rows'][6]['special']=1;
try{LotteryHistoryImport::merge($state,$conflict,$now);throw new RuntimeException('Conflict accepted');}catch(AccountException $e){history_check($e->errorCode==='HISTORY_CONFLICT','existing draw conflict rejected');}
history_check($after['issueCatalog']['markets']['HONGKONG']['items'][1]===$state['issueCatalog']['markets']['HONGKONG']['items'][1],'existing settled draw preserves original normal-number order');
echo 'PASSED '.$passed.' history import assertions'.PHP_EOL;
