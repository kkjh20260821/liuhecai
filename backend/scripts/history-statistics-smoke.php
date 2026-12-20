<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/history-statistics-fixture.php';putenv('DB_DRIVER=json');
use app\support\{JsonStore,OrderHistory,OrderQuery,OrderLedger,OrderExportService,OrderViewPolicy,OrderReviewService,QuickParseException};
$passed=0;
function hs_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function hs_reject(callable $call,string $code,string $label):void{try{$call();}catch(QuickParseException $e){hs_check($e->errorCode===$code,$label);return;}throw new RuntimeException('Unexpected acceptance '.$label);}
$state=history_statistics_fixture();$periods=OrderHistory::periods($state,'demo-account','MACAU');
$issue=$state['orders'][0]['issueNumber'];$q=['lotteryCode'=>'MACAU','issueNumber'=>$issue,'periodScope'=>'HISTORY'];
hs_check($periods['currentIssueNumber']==='2026999','history catalog does not move intake current');
hs_check(current(array_filter($periods['items'],fn($p)=>$p['issueNumber']===$issue))['betCount']===3,'period count excludes another owner');
hs_reject(fn()=>OrderHistory::issue($state,['issueNumber'=>$issue],'MACAU'),'ISSUE_CHANGED','ordinary workbench retains rollover guard');
hs_check(OrderHistory::issue($state,$q,'MACAU')===$issue,'explicit selected history resolves catalog issue');
hs_reject(fn()=>OrderHistory::issue($state,['issueNumber'=>'1999999','periodScope'=>'HISTORY'],'MACAU'),'ISSUE_NOT_FOUND','unknown history rejected');
hs_reject(fn()=>OrderHistory::issue($state,$q,'HONGKONG'),'ISSUE_NOT_FOUND','historical market cannot borrow another market issue');
$page=OrderQuery::page(OrderLedger::visible($state,'demo-account'),$q,'MACAU',$issue,2);
hs_check(count($page['items'])===2&&$page['total']===3,'historical per-issue viewing limit retained');
hs_check($page['summary']===['amount'=>'30.00','rebate'=>'1.20','win'=>'470.00','settlement'=>'441.20'],'historical summary uses saved money from all matching owned orders');
$path=dirname(__DIR__).'/runtime/verification-history-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);$service=new OrderExportService($store);
$before=$store->read();$data=$service->imageData('demo-account',$q);hs_check($store->read()===$before,'historical export data read is immutable');
hs_check(count($data['rows'])===3,'historical export traverses only requested issue and owner');
$payload=['exportType'=>'TABLE','orderIds'=>array_column($data['rows'],'id'),'context'=>$q,'expectedViewRevision'=>$data['viewRevision'],'requestId'=>'history-export-0001'];
$receipt=$service->record('demo-account',$payload);hs_check($receipt['newlyCounted']===3,'historical export registration supported');
hs_check($service->membership('demo-account')['exportUsed']===0,'history exports do not consume new current issue quota');
hs_check($service->record('demo-account',$payload)===$receipt,'historical export retry uses original receipt');
$saved=$store->read();hs_check(count($saved['exportedOrders'][hash('sha256','demo-account:MACAU:'.$issue)])===3,'history export charged to original issue bucket');
hs_reject(fn()=>$service->record('demo-account',array_replace($payload,['requestId'=>'history-foreign-0001','orderIds'=>['foreign-history-order']])),'ORDER_NOT_FOUND','known foreign order remains isolated');
$changed=$payload;$changed['context']['issueNumber']='2026999';$changed['requestId']='history-changed-0001';
hs_reject(fn()=>$service->record('demo-account',$changed),'EXPORT_VIEW_CHANGED','changed historical context invalidates revision');
$store->update(function($s){$s['orders'][0]['rawText']='updated historical source';return $s;});
hs_reject(fn()=>$service->record('demo-account',array_replace($payload,['requestId'=>'history-stale-0001'])),'EXPORT_VIEW_CHANGED','historical changed data rejects stale export');
$limited=$state;$limited['_entitlements']=['active'=>true,'rankingLimit'=>2];
OrderViewPolicy::assertOrder($limited,'demo-account',$limited['orders'][2],true);
hs_check(true,'historical child read uses own issue viewing window under a cap');
hs_reject(fn()=>OrderViewPolicy::assertOrder($limited,'demo-account',$limited['orders'][0],true),'ORDER_VIEW_LIMIT_EXCEEDED','historical child read cannot escape cap');
hs_reject(fn()=>OrderViewPolicy::assertOrder($limited,'demo-account',$limited['orders'][2]),'ORDER_VIEW_LIMIT_EXCEEDED','mutation policy still uses current issue');
// Direct window checks remain independent from an account's current intake pointer.
$visible=OrderViewPolicy::window(OrderLedger::visible($state,'demo-account'),'MACAU',$issue,2);
hs_check(count($visible)===2&&$visible[0]['issueNumber']===$issue,'history window does not look in current issue');
hs_check(count((new OrderReviewService($store))->items('demo-account','export_order_1'))===1,'historical order child items remain readable');
echo "PASSED $passed history statistics assertions.\n";
