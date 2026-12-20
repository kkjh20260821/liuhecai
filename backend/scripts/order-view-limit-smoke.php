<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/order-view-limit-fixture.php';
use app\support\{JsonStore,AccountStore,OrderQuery,OrderLedger,OrderViewPolicy,OrderExportService,WorkbenchReadSnapshot,QuickParseException,IssueCatalog};
$path=dirname(__DIR__).'/runtime/verification-order-view-limit-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$store->update(fn($state)=>view_limit_fixture($state));$owner='demo-account';$business=new AccountStore($store,$owner);$passed=0;
function vl_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function vl_page(AccountStore $store,array $query=[]): array {$state=$store->read();return OrderQuery::page(OrderLedger::visible($state,'demo-account'),$query,'MACAU',IssueCatalog::current($state,'MACAU')['issueNumber'],OrderViewPolicy::limit($state,'demo-account'));}
function vl_reject(callable $fn,string $code,string $label): void {try{$fn();}catch(QuickParseException $e){vl_check($e->errorCode===$code,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$state=$business->read();$issue=IssueCatalog::current($state,'MACAU')['issueNumber'];$first=vl_page($business,['pageSize'=>2]);
vl_check(OrderViewPolicy::limit($state,$owner)===3,'cap comes from a valid purchased entitlement');
$membership=(new OrderExportService($business))->membership($owner);
vl_check($membership['rankingLimit']===3&&$membership['exportLimit']===1888,'subscription reads the same purchased cap while export metering stays independent');
vl_check(array_column($first['items'],'id')===['export_order_6','export_order_5']&&$first['total']===6&&$first['visibleTotal']===3&&$first['viewLimited'],'shared newest window is applied before pagination');
vl_check($first['summary']['amount']==='60.00','summary includes all matching records beyond the viewing window');
$second=vl_page($business,['page'=>2,'pageSize'=>2]);vl_check(array_column($second['items'],'id')===['export_order_4']&&!$second['hasMore']&&$second['viewRevision']===$first['viewRevision'],'second page ends at shared cap with stable revision');
vl_check(vl_page($business,['page'=>3,'pageSize'=>2])['items']===[],'direct page cannot read hidden older orders');
$person=vl_page($business,['salespersonId'=>'1']);vl_check(array_column($person['items'],'id')===['export_order_5']&&$person['total']===3&&$person['summary']['amount']==='30.00','salespeople share one window rather than receiving separate quotas');
$keyword=vl_page($business,['keyword'=>'窗口样本 1']);vl_check($keyword['items']===[]&&$keyword['total']===1&&$keyword['visibleTotal']===0&&$keyword['summary']['amount']==='10.00','keyword filter cannot recover an order outside the shared window');
$zero=OrderQuery::page(OrderLedger::visible($state,$owner),[],'MACAU',$issue,0);vl_check($zero['items']===[]&&$zero['visibleTotal']===0&&$zero['summary']['amount']==='60.00','zero cap preserves aggregate but exposes no rows');
$exports=new OrderExportService($business);$images=$exports->imageData($owner,['lotteryCode'=>'MACAU']);vl_check(array_column($images['rows'],'id')===['export_order_6','export_order_5','export_order_4'],'image export reads only the current view window');
$review=new app\support\OrderReviewService($business);
vl_reject(fn()=>$review->items($owner,'export_order_1'),'ORDER_VIEW_LIMIT_EXCEEDED','hidden order item read cannot bypass cap');
vl_check(count($review->items($owner,'export_order_6'))===1,'visible order items remain readable');
$before=$store->read();vl_reject(fn()=>$exports->record($owner,['exportType'=>'TABLE','orderIds'=>['export_order_1'],'requestId'=>'hidden-export-attempt']),'ORDER_VIEW_LIMIT_EXCEEDED','direct export IDs cannot bypass viewing cap');vl_check($store->read()===$before,'rejected hidden export changes neither receipts nor quota');
$payload=['exportType'=>'TABLE','orderIds'=>['export_order_6'],'requestId'=>'visible-export-attempt','context'=>['lotteryCode'=>'MACAU'],'expectedViewRevision'=>$first['viewRevision']];
$receipt=$exports->record($owner,$payload);vl_check($receipt['newlyCounted']===1,'visible export succeeds with independent export metering');
$signs=new WorkbenchReadSnapshot($business);$query=['lotteryCode'=>'MACAU','issueNumber'=>$issue];$old=$signs->orders($query,$owner);
$store->update(fn($s)=>view_limit_bind($s,$owner,1,'two'));$changed=vl_page($business);$new=$signs->orders($query,$owner);
vl_check($changed['visibleTotal']===1&&$changed['viewRevision']!==$first['viewRevision']&&$new['access']['viewLimit']===1&&$new['revision']!==$old['revision'],'purchased downgrade updates list and workbench signatures together');
vl_reject(fn()=>$exports->record($owner,array_merge($payload,['requestId'=>'stale-view-export'])),'EXPORT_VIEW_CHANGED','old export revision is rejected after downgrade');
vl_check($exports->record($owner,$payload)===$receipt,'lost-response retry retains original committed export receipt');
$old=$new;$store->update(function($s){$s['exportLimits']['demo-account']=99;return $s;});$new=$signs->orders($query,$owner);
vl_check($new===$old,'changing export quota cannot change viewing rights or workbench signature');
$store->update(function($s){$s['identity']['activeMembershipBindingId']=null;return $s;});$legacy=vl_page($business);
vl_check($legacy['viewLimit']===null&&$legacy['visibleTotal']===6&&!$legacy['viewLimited'],'legacy unbound accounts preserve an explicitly unconfigured cap');
$store->update(fn($s)=>view_limit_bind($s,$owner,3,'three'));$before=vl_page($business,['salespersonId'=>'1']);
$store->update(function($s){$order=$s['orders'][5];$order['id']='new-other-person';$order['requestId']='new-other-person';$s['orders'][]=$order;return $s;});$after=vl_page($business,['salespersonId'=>'1']);
vl_check($before['viewRevision']!==$after['viewRevision'],'new orders from another salesperson invalidate a filtered shared-window revision');
$store->update(function($s){
    $child=app\support\AccountDirectory::primary($s);$child['id']='view-child';$child['login']='view-child@example.test';
    app\support\AccountDirectory::save($s,$child);
    $orders=[];foreach([1,2] as $i){$order=$s['orders'][0];$order['id']='child-order-'.$i;$order['ownerId']='view-child';$orders[]=$order;}
    $s['accountBusiness']['view-child']=['salespersons'=>$s['salespersons'],'orders'=>$orders];
    return view_limit_bind($s,'view-child',1,'child');
});
$child=(new AccountStore($store,'view-child'))->read();$childPage=OrderQuery::page(OrderLedger::visible($child,'view-child'),[],'MACAU',$issue,OrderViewPolicy::limit($child,'view-child'));
vl_check(array_column($childPage['items'],'id')===['child-order-2']&&$childPage['total']===2&&$childPage['summary']['amount']==='20.00','second account receives its own membership window and aggregate');
vl_check(vl_page($business)['visibleTotal']===3&&OrderViewPolicy::limit($business->read(),$owner)===3,'child entitlement cannot change primary viewing rights');
try{OrderViewPolicy::limit($child,$owner);throw new RuntimeException('Mismatched owner accepted');}catch(app\support\AccountException $e){vl_check($e->errorCode==='ACCOUNT_NOT_FOUND','business projection cannot be reused for another owner');}
$invites=new app\support\InvitationService($store);$draft=$invites->draft($owner);
$input=['draftId'=>$draft['draftId'],'name'=>'普通注册上限验收','password'=>'TrialCapTest_123','confirmPassword'=>'TrialCapTest_123','planCode'=>'TRIAL','rewardRate'=>0];
$before=$store->read();$trial=$invites->register($owner,$input);$trialState=(new AccountStore($store,$trial['id']))->read();
$catalog=(new app\support\MembershipCatalog())->read($store->read());$trialPlan=current(array_filter($catalog['plans'],fn($p)=>$p['planCode']==='TRIAL'));
vl_check($trialState['_entitlements']['mode']==='BOUND'&&OrderViewPolicy::limit($trialState,$trial['id'])===$trialPlan['rankingLimit'],'ordinary trial registration binds the current catalog viewing entitlement');
vl_check(strtotime($trialState['_account']['expiresAt'])-strtotime($trialState['_account']['createdAt'])===$trialPlan['durationDays']*86400&&$invites->listing($owner)['summary']['trialDays']===$trialPlan['durationDays'],'advertised and committed trial duration use the same catalog');
$after=$store->read();$bindings=count($after['membershipBindings']);
vl_check($invites->register($owner,$input)===$trial&&count($store->read()['membershipBindings'])===$bindings,'lost trial registration response reuses the original membership binding');
vl_check(($before['walletLedger']??[])===($after['walletLedger']??[])&&($before['payments']??[])===($after['payments']??[]),'free trial binding creates no payment or wallet journal');
echo "PASSED $passed assertions; isolated fixture: ".basename($path).PHP_EOL;
