<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminLotteryService,IssueSchedule,IssueCatalog,AccountStore,AccountException,QuickParser,OrderLedger};
$path=dirname(__DIR__).'/runtime/verification-lottery-manual-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$now=strtotime('2026-11-26T18:00:00+08:00');$count=0;
function lmcheck(bool $ok,string $message):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$message);$count++;echo "PASS $message\n";}
function lmreject(callable $fn,int $status,string $message):void{try{$fn();}catch(InvalidArgumentException $e){lmcheck($status===422,$message);return;}catch(AccountException $e){lmcheck($e->getCode()===$status,$message);return;}throw new RuntimeException('Expected rejection '.$message);}
$store->update(function($s){foreach(['root'=>['SUPER_ADMIN'],'reader'=>['ADMIN'],'ledger'=>['ACCOUNTING']] as $id=>$roles)$s['adminSessions'][$id]=['login'=>$id.'@example.test','roles'=>$roles,'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];return $s;});
$service=new AdminLotteryService($store,function()use(&$now){return $now;});$call=fn($method,$path,$input=[],$query=[])=>$service->handle('root',$method,$path,$input,$query,'192.0.2.1');$baseline=$store->read();
lmreject(fn()=>$service->handle('','GET','current',[],[],'192.0.2.1'),401,'anonymous current denied');lmreject(fn()=>$service->handle('ledger','GET','current',[],[],'192.0.2.1'),403,'ledger current denied');
$settings=$call('GET','settings/MACAU');lmcheck($settings['revision']===0&&!$settings['autoMode'],'first settings read is explicit manual without state migration');
lmcheck($store->read()===$baseline,'current/settings/first reads do not write defaults');
$newSettings=['autoMode'=>false,'openTime'=>'17:30:00','drawTime'=>'21:34:00','expectedRevision'=>0,'requestId'=>'settings-manual-0001'];
lmreject(fn()=>$service->handle('reader','PUT','settings/MACAU',$newSettings,[],'192.0.2.1'),403,'ordinary issue admin cannot change global schedule');
lmreject(fn()=>$call('PUT','settings/MACAU',array_replace($newSettings,['autoMode'=>true])),503,'unimplemented automatic mode cannot be falsely enabled');
$saved=$call('PUT','settings/MACAU',$newSettings);lmcheck($saved['revision']===1&&$saved['schedulingAvailable'],'manual settings commit');
lmcheck($call('PUT','settings/MACAU',$newSettings)===$saved,'settings response retry is idempotent');
lmreject(fn()=>$call('PUT','settings/MACAU',array_replace($newSettings,['requestId'=>'settings-stale-0001'])),409,'stale management revision rejected');
$next=$call('GET','next-opening');lmcheck($next['issueNumber']===''&&$next['drawAt']===null&&!$next['suggestionAvailable'],'next opening does not fabricate calendar numbers or Hong Kong dates');
$oldCurrent=$next['currentIssueNumber'];$input=['issueNumber'=>'2026331','drawAt'=>'2026-11-27T21:34:00+08:00','expectedCurrentIssue'=>$oldCurrent,'expectedRevision'=>$next['revision'],'requestId'=>'manual-next-0001'];
$opened=$call('POST','next-opening',$input);lmcheck($opened['issueNumber']==='2026331'&&$opened['status']==='CLOSED'&&$opened['revision']===1,'new future issue is durably scheduled closed');
lmcheck($call('POST','next-opening',$input)===$opened&&count(array_filter($store->read()['issueCatalog']['markets']['MACAU']['items'],fn($r)=>$r['issueNumber']==='2026331'))===1,'lost opening response cannot create duplicate issue');
$state=$store->read();$future=IssueSchedule::project($state,'MACAU',strtotime('2026-11-27T17:29:59+08:00'));$at=IssueSchedule::project($state,'MACAU',strtotime('2026-11-27T17:30:00+08:00'));
lmcheck($future['current']===$oldCurrent&&$at['current']==='2026331','account current transitions exactly at its actual opening boundary');
$row=fn($catalog)=>array_values(array_filter($catalog['items'],fn($r)=>$r['issueNumber']==='2026331'))[0];lmcheck($row($at)['status']==='OPEN'&&$row(IssueSchedule::project($state,'MACAU',strtotime('2026-11-27T21:34:00+08:00')))['status']==='CLOSED','draw boundary closes admission without needing a timer write');
$late=$state;$late['issueSettings']['macau']='18:45:00';lmcheck(IssueSchedule::project($late,'MACAU',strtotime('2026-11-27T18:00:00+08:00'))['current']===$oldCurrent,'second account with later preference retains previous period');
$accounts=$state;$account=app\support\AccountDirectory::primary($accounts);$account['id']='schedule-late';$account['login']='schedule-late@example.test';$account['parentId']=app\support\AccountDirectory::primary($accounts)['id'];app\support\AccountDirectory::save($accounts,$account);$accounts['accountBusiness']['schedule-late']['issueSettings']=['macau'=>'18:45:00'];
$primaryView=AccountStore::snapshot($accounts,app\support\AccountDirectory::primary($accounts)['id']);$lateView=AccountStore::snapshot($accounts,'schedule-late');
lmcheck(IssueSchedule::project($primaryView,'MACAU',strtotime('2026-11-27T18:00:00+08:00'))['current']==='2026331'&&IssueSchedule::project($lateView,'MACAU',strtotime('2026-11-27T18:00:00+08:00'))['current']===$oldCurrent,'real account snapshots carry global policy and isolated personal opening preferences');
$noPreference=$accounts;$noPreference['lotteryManagement']['MACAU']['openTime']='16:00:00';unset($noPreference['accountBusiness']['schedule-late']['issueSettings']);$inherited=AccountStore::snapshot($noPreference,'schedule-late');
lmcheck(!$inherited['_personalIssueOpeningConfigured']&&IssueSchedule::project($inherited,'MACAU',strtotime('2026-11-27T16:30:00+08:00'))['current']==='2026331','account without a saved preference inherits platform opening rather than a fabricated demo preference');
lmcheck(IssueSchedule::opening('2026-11-27T02:00:00+08:00','17:30:00')==='2026-11-26T17:30:00+08:00','overnight schedule opens on previous date by declared local rule');
lmcheck(IssueSchedule::project($state,'HONGKONG',$now)===IssueSchedule::project($baseline,'HONGKONG',$now),'Macau changes do not alter Hong Kong calendar');
$next=$call('GET','next-opening');$issue=$oldCurrent;$raw=IssueCatalog::current($baseline,'MACAU');$edit=['openAt'=>'2026-11-23T17:30:00+08:00','drawAt'=>'2026-11-23T21:34:00+08:00','numbers'=>['01','02','03','04','05','06','07'],'expectedRevision'=>$state['lotteryManagement']['MACAU']['managedIssues'][$issue]['revision']??0,'requestId'=>'edit-manual-0001'];
$editRevision=$edit['expectedRevision'];$edited=$call('PUT','issues/'.$issue,$edit);lmcheck(count($edited['winningNumbers'])===7&&$edited['status']==='CLOSED','manual seven-ball result and times commit without settlement');
lmcheck($call('PUT','issues/'.$issue,$edit)===$edited,'result edit response retry preserves revision');
lmreject(fn()=>$call('PUT','issues/'.$issue,array_replace($edit,['requestId'=>'edit-stale-0001'])),409,'stale issue edit rejected');
foreach([[1,1,2,3,4,5,6],[1,2,3],[0,2,3,4,5,6,7]] as $numbers)lmreject(fn()=>$call('PUT','issues/'.$issue,array_replace($edit,['numbers'=>$numbers,'expectedRevision'=>$editRevision+1,'requestId'=>bin2hex(random_bytes(8))])),422,'invalid seven-ball edit rejected');
$cleared=$call('PUT','issues/'.$issue,array_replace($edit,['numbers'=>[],'expectedRevision'=>$editRevision+1,'requestId'=>'clear-manual-0001']));lmcheck($cleared['winningNumbers']===[]&&$cleared['revision']===$editRevision+2,'explicit empty result clears all balls');
$current=$call('PUT','issues/'.$issue.'/current',['expectedRevision'=>$editRevision+2,'requestId'=>'set-current-0001']);lmcheck($call('GET','current')['issueNumber']===$issue,'set current confirmation changes global target');
$before=$store->read();$set=fn($s)=>$s;lmcheck(($before['orders']??[])===($baseline['orders']??[])&&($before['payments']??[])===($baseline['payments']??[])&&($before['accountBusiness']??[])===($baseline['accountBusiness']??[]),'manual maintenance leaves orders financial state and other account business unchanged');
$settled=array_values(array_filter($before['issueCatalog']['markets']['HONGKONG']['items'],fn($r)=>$r['status']==='SETTLED'))[0];lmreject(fn()=>$call('PUT','issues/'.$settled['issueNumber'],$edit,['lotteryCode'=>'HONG_KONG']),409,'settled imported history cannot be overwritten');
$list=$call('GET','issues',[],['page'=>'1','pageSize'=>'1']);lmcheck(count($list['items'])===1&&$list['total']>=3&&$list['pageSize']===1,'actual issue pagination is independent of source twenty-row page');
lmreject(fn()=>$call('GET','issues',[],['pageSize'=>'101']),422,'excessive page size rejected');
$store->update(function($s)use($issue){$s['accountBusiness']['settlement-guard-fixture']['orders'][]=['lotteryCode'=>'MACAU','issueNumber'=>$issue,'status'=>'RECORDED','settledAt'=>'2026-11-26T10:00:00+08:00'];return $s;});
$revision=$store->read()['lotteryManagement']['MACAU']['managedIssues'][$issue]['revision'];try{$call('PUT','issues/'.$issue,array_replace($edit,['expectedRevision'=>$revision,'requestId'=>'settlement-guard-edit']));throw new RuntimeException('Settlement guard accepted');}catch(AccountException $e){lmcheck($e->errorCode==='ISSUE_SETTLED','settlement timestamp in another account protects result even before parent status is normalized');}
// Existing installations may still use the configured directory without persisting issueCatalog.
$store->update(function($s){unset($s['issueCatalog'],$s['lotteryManagement'],$s['lotteryManagementReceipts']);return $s;});$legacy=$store->read();$configured=IssueCatalog::seed();
foreach(['MACAU','HONGKONG'] as $market){
    $query=['lotteryCode'=>$market];$current=$call('GET','current',[],$query);$list=$call('GET','issues',[], $query+['pageSize'=>'1']);$statuses=$call('GET','issues/status',[],$query+['pageSize'=>'1']);$next=$call('GET','next-opening',[],$query);$settings=$call('GET','settings/'.$market);
    lmcheck($current['issueNumber']===$configured['markets'][$market]['current']&&$next['currentIssueNumber']===$current['issueNumber']&&$list['total']===count($configured['markets'][$market]['items'])&&count($statuses)===1&&$settings['revision']===0,'legacy '.$market.' current, pagination, status, settings and preparation read the configured directory');
}
lmcheck($store->read()===$legacy,'legacy directory reads never persist fallback catalog or management defaults');
$call('PUT','settings/MACAU',$newSettings);
lmcheck($store->read()['issueCatalog']===$configured&&$store->read()['orders']===$legacy['orders']&&$store->read()['accountBusiness']===$legacy['accountBusiness'],'first explicit legacy maintenance persists configured directory and preserves business data');
echo "PASSED $count manual lottery assertions; ".basename($path)."\n";
