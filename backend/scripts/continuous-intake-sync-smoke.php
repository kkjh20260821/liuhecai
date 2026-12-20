<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,ContinuousIntake,LotterySyncService,IssueCatalog};
putenv('DB_DRIVER=json');putenv('LOTTERY_SYNC_ENABLED=true');
$passed=0;function cis_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
$today=new DateTimeImmutable('today',new DateTimeZone('Asia/Shanghai'));$draw=$today->modify('-1 day')->setTime(21,30);$next=$draw->modify('+1 day');
// Near midnight this test uses yesterday's draw and today's upcoming draw.
if(time()>=$next->getTimestamp()){$draw=$draw->modify('+1 day');$next=$next->modify('+1 day');}
$year=$draw->format('Y');$issue=$year.'201';$future=$next->format('Y').'202';
$state=JsonStore::upgrade(JsonStore::seed());$state['intakePolicy']=['mode'=>'CONTINUOUS','markets'=>['MACAU'=>['rollover'=>'DAILY'],'HONGKONG'=>['rollover'=>'CATALOG']]];
$state['issueCatalog']['markets']['MACAU']['current']=$issue;$state['issueCatalog']['markets']['MACAU']['items']=[['issueNumber'=>$issue,'businessDate'=>$draw->format('Y-m-d'),'drawAt'=>$draw->format(DATE_ATOM),'openAt'=>$draw->modify('-1 day')->format(DATE_ATOM),'status'=>'CLOSED','numbers'=>[],'special'=>null]];
$state['lotteryManagement']['MACAU']=['revision'=>1,'autoMode'=>true,'openTime'=>'17:30:00','drawTime'=>'21:30:00','managedIssues'=>[]];
$state['lotteryManagement']['HONGKONG']=['revision'=>1,'autoMode'=>false,'openTime'=>'17:30:00','drawTime'=>'21:30:00','managedIssues'=>[]];
$source=['id'=>'continuous-source','name'=>'fixture','enabled'=>true,'priority'=>1,'ordinal'=>1,'revision'=>1,'format'=>'STANDARD_JSON','endpoint'=>'https://example.test/latest'];
$state['lotterySources']['MACAU']=['sources'=>[$source],'logs'=>[],'active'=>null];$state['orders']=[];
$path=dirname(__DIR__).'/runtime/verification-continuous-sync-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
cis_check(IssueCatalog::current($store->read(),'MACAU')['issueNumber']===$future,'next intake exists before previous result collection');
$body=json_encode(['lotteryCode'=>'MACAU','drawnIssueNumber'=>$issue,'drawDate'=>$draw->format('Y-m-d'),'nextIssueNumber'=>$future,'nextDrawDate'=>$next->format('Y-m-d'),'numbers'=>[1,2,3,4,5,6,7]],JSON_THROW_ON_ERROR);
$now=time();$calls=0;$worker=new LotterySyncService($store,function($url)use(&$calls,$body){$calls++;return $body;},function()use(&$now){return $now;});$worker->tick();$saved=$store->read();
cis_check(end($saved['lotterySources']['MACAU']['logs'])['status']==='SYNCED','late authoritative result applies after automatic intake rollover');
cis_check($saved['issueCatalog']['markets']['MACAU']['items'][0]['special']===7,'previous result stored on original issue');
cis_check(IssueCatalog::current($saved,'MACAU')['issueNumber']===$future&&IssueCatalog::current($saved,'MACAU')['status']==='OPEN','collection cannot close or roll back next intake');
$catalog=$saved['issueCatalog'];$now+=31;$worker->tick();$again=$store->read();
cis_check($again['issueCatalog']===$catalog&&end($again['lotterySources']['MACAU']['logs'])['status']==='COMPLETE','same source observation is idempotent');
cis_check($again['orders']===[]&&empty($again['settlementOperations']),'collection does not create orders or settlements');
echo "PASSED $passed continuous sync assertions.\n";
