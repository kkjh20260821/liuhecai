<?php
require dirname(__DIR__).'/maintenance/recover-macau-2026333.php';
$path=dirname(__DIR__,2).'/backend/runtime/local-public/private/recover-333-20261129/planning-snapshot.json';
$state=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);$count=0;$id='purge_29af92024856b24cb2ba210e';
function recovery_check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo 'PASS '.$label.PHP_EOL;}
function recovery_reject(array $state,string $label):void{try{recover_macau333($state,'2026-11-29T12:40:00+00:00');}catch(RuntimeException){recovery_check(true,$label);return;}throw new RuntimeException('Accepted invalid recovery: '.$label);}
[$after,$receipt]=recover_macau333($state,'2026-11-29T12:40:00+00:00');
recovery_check(count($after['orders'])===count($state['orders'])+2&&$receipt['totalCents']===15000,'restore two exact orders and 150.00');
foreach($state['issueDeletionJobs'][$id]['units'] as $unit){
 if($unit['collection']==='orders'){$row=array_values(array_filter($after['orders'],fn($r)=>$r['id']===$unit['record']['id']));recovery_check(count($row)===1&&$row[0]===$unit['record'],'original header items config and request ID unchanged');}
 else recovery_check($after['lastRequestIds'][$unit['key']]===$unit['record'],'original idempotent receipt restored');
}
foreach(['settlementOperations','settlementPolicies','walletLedger','walletBalances','payments','accountBusiness','issueSettings'] as $key)recovery_check(($after[$key]??null)===($state[$key]??null),'preserve '.$key);
recovery_check($after['issueCatalog']['markets']['HONGKONG']===$state['issueCatalog']['markets']['HONGKONG'],'Hong Kong catalog unchanged');
recovery_check($after['issueDeletionJobs']===$state['issueDeletionJobs'],'original completed deletion audit immutable');
recovery_reject($after,'replay cannot duplicate restored orders');
$bad=$state;$bad['issueDeletionJobs'][$id]['units'][0]['record']['totalAmount']='999.00';recovery_reject($bad,'damaged original money/hash rejected');
$bad=$state;$bad['orders'][]=$state['issueDeletionJobs'][$id]['units'][0]['record'];recovery_reject($bad,'existing order/request collision rejected');
$bad=$state;$u=$state['issueDeletionJobs'][$id]['units'][2];$bad['lastRequestIds'][$u['key']]=['different'=>true];recovery_reject($bad,'existing receipt collision rejected');
$bad=$state;$bad['issueCatalog']['markets']['MACAU']['current']='2026334';recovery_reject($bad,'new current pointer is never overwritten');
$bad=$state;$bad['issueDeletionJobs'][$id]['status']='RUNNING';recovery_reject($bad,'unfinished deletion cannot be recovered');
$bad=$state;$bad['issueDeletionFences']['MACAU:2026333']['jobId']='different';recovery_reject($bad,'changed deletion scope rejected');
echo 'PASSED '.$count.' targeted recovery checks'.PHP_EOL;
