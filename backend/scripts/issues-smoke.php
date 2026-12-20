<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/issues-fixture.php';

use app\support\AccountStore;
use app\support\IssueReadService;
use app\support\JsonStore;
use app\support\QuickParseException;

$path=dirname(__DIR__).'/runtime/verification-issues-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$store->update(fn(array $state)=>issues_fixture($state));
$service=new IssueReadService(new AccountStore($store,'demo-account'));
$other=new IssueReadService(new AccountStore($store,'issues-other'));
$passed=0;
function issues_check(bool $ok,string $label):void {
    global $passed;
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;$passed++;
}
function issues_reject(callable $call,string $label,int $status=422,string $errorCode='VALIDATION'):void {
    try{$call();}catch(QuickParseException $e){issues_check($e->getCode()===$status&&$e->errorCode===$errorCode,$label);return;}
    throw new RuntimeException('FAIL accepted '.$label);
}
function issues_row(array $data,string $issue):array {
    foreach($data['items'] as $row)if($row['issueNumber']===$issue)return $row;
    throw new RuntimeException('Missing fixture issue '.$issue);
}

$first=$service->listing('demo-account');
issues_check($first['total']===25&&$first['page']===1&&$first['pageSize']===20&&count($first['items'])===20&&$first['hasMore'],'default first page contains 20 of 25 issues');
issues_check($first['items'][0]['issueNumber']==='2026012'&&$first['items'][0]['current']&&count(array_filter($first['items'],fn($r)=>$r['current']))===1,'current issue and descending issue order');
$second=$service->listing('demo-account',['page'=>'2']);
issues_check(count($second['items'])===5&&!$second['hasMore']&&!array_intersect(array_column($first['items'],'issueNumber'),array_column($second['items'],'issueNumber')),'second page covers five disjoint older issues');
$empty=$service->listing('demo-account',['page'=>3]);
issues_check($empty['items']===[]&&$empty['total']===25&&$empty['page']===3,'past last page preserves total and requested page');
issues_check(count($service->listing('demo-account',['pageSize'=>100])['items'])===25,'page size upper boundary');
issues_check($service->listing('demo-account',['page'=>1000000])['items']===[],'page upper boundary');
$row=$first['items'][0];
issues_check($row['betCount']===3&&$row['orderCount']===2,'three active owned subitems in two orders, excluding foreign and deleted');
issues_check($row['status']==='OPEN'&&$row['statusCode']==='OPEN'&&$first['items'][1]['status']==='CLOSED'&&$first['items'][2]['status']==='SETTLED','raw status codes retained');
issues_check($row['winningNumbers']===[]&&$row['numbers']===[]&&$row['special']===null,'undrawn current result stays empty');
issues_check($row['openAt']==='2026-01-12T16:45:20+08:00'&&$row['scheduleSource']==='IMPORTED_CATALOG','explicit imported open time preserved');
issues_check($first['items'][1]['openAt']==='2026-01-11 17:30:00'&&$first['items'][1]['scheduleSource']==='LOCAL_DEFAULT','missing open time uses fixed local default');
$history=issues_row($first,'2026001');
issues_check($history['winningNumbers'][0]===['number'=>'01','zodiac'=>'蛇','element'=>'金','color'=>'blue'],'historical result metadata wins over year-derived defaults');
$oldYear=issues_row($first,'2025365');
issues_check($oldYear['winningNumbers'][0]['zodiac']==='蛇'&&$oldYear['winningNumbers'][0]['number']==='01'&&count($oldYear['winningNumbers'])===7&&$oldYear['special']===7,'legacy result metadata derives from issue year, not current year');
issues_check($oldYear['betCount']===1&&$oldYear['orderCount']===1,'settled history retains owned active subitems');
issues_check($first['betCountBasis']==='LOCAL_ACCOUNT_ACTIVE_ORDER_ITEMS'&&!$first['sourceBetCountScopeKnown'],'local counting scope does not claim unknown source scope');
$store->update(function(array $state){foreach($state['orders'] as &$order){$order['totalAmount']='0.00';foreach($order['items'] as &$item)$item['amount']='999999999.99';unset($item);}unset($order);return $state;});
issues_check($service->listing('demo-account')['items'][0]['betCount']===3,'item count does not depend on monetary amount');
foreach(['MACAU','macau','MaCaU'] as $alias)issues_check($service->listing('demo-account',['lotteryCode'=>$alias])['lotteryCode']==='MACAU','Macau case alias '.$alias);
foreach(['HONGKONG','HONG_KONG','hongkong','hong_kong','Hong_Kong'] as $alias){$hk=$service->listing('demo-account',['lotteryCode'=>$alias]);issues_check($hk['total']===3&&$hk['lotteryCode']==='HONGKONG'&&$hk['items'][0]['betCount']===1,'Hong Kong isolated normalized alias '.$alias);}
$statuses=$service->listing('demo-account',['pageSize'=>2],true);
issues_check(array_is_list($statuses)&&count($statuses)===2&&$statuses[0]['betCount']===0&&$statuses[0]['orderCount']===0,'status endpoint is row array and skips counts');
issues_check($service->listing('demo-account',['includeBetCount'=>'false'])['items'][0]['betCount']===0,'explicit count opt-out returns zero');
// A malformed active ledger item would fail normalization if the count path were entered.
$store->update(function(array $state){$state['orders'][0]['items']='counting-must-be-skipped';return $state;});
set_error_handler(static function($severity,$message,$file,$line){throw new ErrorException($message,0,$severity,$file,$line);});
try{
    $without=$service->listing('demo-account',['includeBetCount'=>false]);
    $statusWithout=$service->listing('demo-account',[],true);
    issues_check(!$without['betCountIncluded']&&$without['items'][0]['betCount']===0&&$statusWithout[0]['betCount']===0,'count opt-out and status do not touch ledger normalization');
}finally{restore_error_handler();}
$store->update(fn(array $state)=>issues_fixture($state));

$settings=$service->settings('macau');
issues_check($settings['openTime']==='17:30:00'&&$settings['dailyOpenTime']==='17:30'&&$settings['currentOpenTime']==='16:45:20'&&$settings['drawTime']==='21:34:00','settings separates preference from imported current schedule');
issues_check(!$settings['schedulingAvailable']&&!$settings['autoMode']&&!$settings['pending']&&$settings['effectiveIssueNumber']===null&&$settings['effectiveAfterIssue']===null,'no fabricated scheduler or future effective promise');
$catalogBefore=$store->read()['issueCatalog'];$rowsBefore=$service->listing('demo-account',['pageSize'=>100])['items'];
$saved=$service->saveSettings('MaCaU',['openTime'=>'19:22:35','expectedRevision'=>$settings['revision']]);
issues_check($saved['revision']===$settings['revision']+1&&$saved['openTime']==='19:22:35'&&$saved['dailyOpenTime']==='19:22:35','second precision input and revision persisted');
issues_check($saved['message']==='个人开盘时间已保存；自动开盘尚未接入，当前期安排仍以导入目录为准。'&&!$saved['schedulingAvailable']&&!$saved['pending'],'save explicitly describes personal preference only');
issues_check($store->read()['issueCatalog']===$catalogBefore&&$service->listing('demo-account',['pageSize'=>100])['items']===$rowsBefore,'saving preference does not alter history, imported schedules or issue states');
$hkSettings=$service->settings('HONG_KONG');
issues_check($hkSettings['lotteryCode']==='HONGKONG'&&$hkSettings['openTime']==='19:22:35'&&$hkSettings['drawTime']==='21:30:00'&&$hkSettings['source']==='MACAU_INHERITED'&&$hkSettings['currentOpenTime']==='17:30:00','Hong Kong inherits Macau preference, preserves its current schedule');
$idempotent=$service->saveSettings('MACAU',['openTime'=>'19:22:35']);
issues_check($idempotent['revision']===$saved['revision'],'same value without expected revision is idempotent');
issues_reject(fn()=>$service->saveSettings('MACAU',['openTime'=>'20:00','expectedRevision'=>$settings['revision']]),'stale revision rejected',409,'ISSUE_SETTINGS_CHANGED');
$legacy=$service->saveSettings('MACAU',['dailyOpenTime'=>'20:15','expectedRevision'=>(string)$saved['revision']]);
issues_check($legacy['openTime']==='20:15:00'&&$service->listing('demo-account')['dailyOpenTime']==='20:15'&&$store->read()['issueSettings']['macau']==='20:15','legacy minute input and stored readback remain compatible');
$same=$service->saveSettings('MACAU',['openTime'=>'20:15:00']);
issues_check($same['revision']===$legacy['revision']&&$same['dailyOpenTime']==='20:15','equivalent seconds input does not change legacy stored value or revision');
foreach(['HONGKONG','HONG_KONG','hongkong','hong_kong'] as $alias)issues_reject(fn()=>$service->saveSettings($alias,['openTime'=>'18:00']),'Hong Kong save rejected '.$alias,422,'ISSUE_SETTINGS_INHERITED');
foreach(['page'=>[0,-1,'1.0','01',1000001,[],null,true],'pageSize'=>[0,101,'1e2',[],null],'includeBetCount'=>['bad',[],null],'lotteryCode'=>['UNKNOWN',' MACAU ',[],null]] as $field=>$values)
    foreach($values as $value)issues_reject(fn()=>$service->listing('demo-account',[$field=>$value]),'invalid query '.$field.' '.json_encode($value));
foreach([[],['openTime'=>[]],['openTime'=>null],['openTime'=>1234],['openTime'=>'24:00'],['openTime'=>'19:60'],['openTime'=>'19:20:60'],['openTime'=>'9:20'],['openTime'=>'19:20 '],['dailyOpenTime'=>[]],['openTime'=>'12:00','dailyOpenTime'=>'13:00'],['openTime'=>'12:00','expectedRevision'=>[]],['openTime'=>'12:00','expectedRevision'=>null],['openTime'=>'12:00','expectedRevision'=>-1],['openTime'=>'12:00','expectedRevision'=>'1.0']] as $input)
    issues_reject(fn()=>$service->saveSettings('MACAU',$input),'invalid settings '.json_encode($input));
issues_reject(fn()=>$service->settings([]),'array settings lottery rejected');
issues_reject(fn()=>$service->settings('unknown'),'unknown settings lottery rejected');
issues_check($other->listing('issues-other')['items'][0]['betCount']===4&&$service->listing('demo-account')['items'][0]['betCount']===3,'per-account projections and owner filter isolate counts');
issues_check($other->settings('MACAU')['openTime']==='09:15:00','another account does not inherit primary preference');
$primaryBefore=$service->settings('MACAU');$other->saveSettings('MACAU',['openTime'=>'11:12:13']);
issues_check($service->settings('MACAU')===$primaryBefore&&$other->settings('HONGKONG')['openTime']==='11:12:13','preference changes and Hong Kong inheritance remain account-local');
issues_check($store->read()['issueCatalog']===$catalogBefore,'all settings and rejected operations preserve imported catalog');
echo 'PASSED '.$passed.' assertions; isolated fixture: '.basename($path).PHP_EOL;
