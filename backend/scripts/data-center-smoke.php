<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/data-center-fixture.php';
$path=dirname(__DIR__).'/runtime/verification-data-center-'.bin2hex(random_bytes(6)).'.json';
$store=new app\support\JsonStore($path);$store->update(fn($s)=>data_center_fixture($s));
$service=new app\support\DataCenterService(new app\support\AccountStore($store,'demo-account'));$passed=0;
function dc_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;$passed++;}
function dc_reject(callable $call,string $label,?string $code=null):void {try{$call();}catch(InvalidArgumentException|app\support\QuickParseException $e){dc_check($code===null||($e->errorCode??null)===$code,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$data=$service->snapshot('demo-account');$issue=$data['issueNumber'];
dc_check(count($data['groups'])===8&&count($data['rows'])===49,'8 groups and complete 49 numbers');
$first=$data['rows'][0];dc_check($first['amount']==='13.00'&&$first['betCount']===13&&$first['averageOdds']===48.0,'weighted historic odds and 13 source items');
dc_check($first['profitLoss']===null&&$first['projectedProfitLoss']===null&&$data['amountBasis']==='RECORDED'&&!$data['riskAvailable'],'unknown risk is not zero or raw amount');
dc_check($data['rows'][1]['amount']==='20.00','distinct number aggregate');
$totals=array_column($data['groups'],'recordedAmount','code');dc_check($totals===['TEMA'=>'33.00','PINGMA'=>'0.30','PINGTEWEI'=>'2.00','PINGTEXIAO'=>'3.00','LIANMA'=>'60.00','BUZHONG'=>'4.00','XIAOLIAN'=>'5.00','WEILIAN'=>'6.00'],'all eight groups use exact recorded cents, exclude foreign/deleted/old/other lottery');
dc_check($data['groups'][0]['grossAmount']===null&&$data['groups'][0]['netAmount']===null,'unverified share and replenishment remain unknown');
$person=$service->snapshot('demo-account',['salespersonId'=>'dc-person']);dc_check($person['rows'][0]['amount']==='1.00'&&$person['rows'][0]['averageOdds']===60.0,'salesperson scope retains its snapshot odds');
$manager=$service->snapshot('demo-account',['allSalespeople'=>'false']);dc_check($manager['rows'][0]['amount']==='12.00','explicit manager-only scope');
dc_check($service->snapshot('demo-account',['lotteryCode'=>'HONG_KONG'])['rows'][0]['amount']==='999.00','source Hong Kong spelling adapter');
foreach(['PINGMA'=>49,'PINGTEWEI'=>10,'PINGTEXIAO'=>12,'LIANMA'=>56,'BUZHONG'=>1,'XIAOLIAN'=>1,'WEILIAN'=>1] as $code=>$count){$r=$service->snapshot('demo-account',['playCode'=>$code]);dc_check(count($r['rows'])===$count,'complete classification '.$code);}
$tails=$service->snapshot('demo-account',['playCode'=>'PINGTEWEI']);dc_check($tails['rows'][0]['selection']==='0尾'&&$tails['rows'][0]['amount']==='2.00','tail zero has a named row');
$q=['playCode'=>'TE_MA','selection'=>'01','viewRevision'=>$data['viewRevision']];$page1=$service->sources('demo-account',$q);$page2=$service->sources('demo-account',$q+['page'=>'2']);
dc_check($page1['total']===13&&count($page1['items'])===10&&$page1['hasMore']&&$page1['totalAmount']==='13.00','source first page and full aggregate');
dc_check(count($page2['items'])===3&&!$page2['hasMore']&&!array_intersect(array_column($page1['items'],'itemId'),array_column($page2['items'],'itemId')),'second page has remainder without duplicates');
dc_check($page1['items'][0]['shareAmount']===null&&$page1['items'][0]['rebateRate']===4,'source projection preserves unknown share and known snapshot rebate');
dc_check($service->sources('demo-account',['playCode'=>'PING_TE_WEI','selection'=>'0尾'])['totalAmount']==='2.00','tail source query normalization');
dc_check($service->sources('demo-account',['playCode'=>'XIAO_LIAN_2','selection'=>'蛇,马'])['totalAmount']==='5.00','zodiac combination canonical source lookup');
foreach([['playCode'=>'UNKNOWN'],['lotteryCode'=>'UNKNOWN'],['salespersonId'=>[]],['allSalespeople'=>'x']] as $invalid)dc_reject(fn()=>$service->snapshot('demo-account',$invalid),'invalid scope rejected');
dc_reject(fn()=>$service->snapshot('demo-account',['issueNumber'=>'1900001']),'old issue rejected','ISSUE_CHANGED');
dc_reject(fn()=>$service->snapshot('demo-account',['salespersonId'=>'foreign-person']),'unknown salesperson rejected','SALESPERSON_NOT_FOUND');
foreach([['page'=>'0'],['pageSize'=>'201'],['selection'=>'50'],['selection'=>[]],['selection'=>'1,2']] as $invalid)dc_reject(fn()=>$service->sources('demo-account',array_merge($q,$invalid)),'invalid source query rejected');
$before=$data['viewRevision'];$store->update(function($s){$s['orders'][0]['items'][0]['amount']='1.10';$s['orders'][0]['totalAmount']='1.10';return $s;});
dc_check($service->snapshot('demo-account')['viewRevision']!==$before,'same-count edit changes snapshot revision');
dc_reject(fn()=>$service->sources('demo-account',$q),'changed snapshot rejects further source reads','DATA_CENTER_CHANGED');
echo "PASSED $passed assertions; isolated fixture: ".basename($path).PHP_EOL;
