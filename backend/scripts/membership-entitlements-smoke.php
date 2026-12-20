<?php
require __DIR__.'/bootstrap.php';

use app\support\{AccountStore,AuthService,JsonStore,MembershipEntitlements,MembershipCatalog,PairingService,AccountException};

$path=dirname(__DIR__).'/runtime/verification-membership-entitlements-'.bin2hex(random_bytes(5)).'.json';
$store=new JsonStore($path);$token='entitlement-token-0001';$hash='sha256:'.hash('sha256',$token);$now=time();$passed=0;
function me_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;$passed++;}
function me_reject(callable $fn,string $code,string $label):void{try{$fn();}catch(AccountException $e){me_check($e->errorCode===$code,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}

$store->update(function(array $s)use($hash,$now){
    $identity=app\support\AccountDirectory::primary($s);$identity['permissions']=['AUTO_PROCESS'];$identity['membershipRevision']=1;$identity['expiresAt']=date(DATE_ATOM,$now+3600);$s['identity']=$identity;
    $s['sessions'][$hash]=['sessionId'=>'sid_entitlement','accountId'=>'demo-account','login'=>$identity['login'],'displayName'=>$identity['displayName'],'identityVersion'=>$identity['version'],'expiresAt'=>$now+3600,'roles'=>['BOSS'],'permissions'=>['AUTO_PROCESS']];
    $snapshotId='snap_entitlement_1';$canonical=['planCode'=>'BASIC','planName'=>'基础版','price'=>'399.00','durationDays'=>31,'active'=>true,'sortOrder'=>10,'rankingLimit'=>399,'permissions'=>['ADMIN_REPLENISHMENT','AUTO_PROCESS','FREQUENCY_RANK','IMAGE_BET'],'catalogVersion'=>'catalog_v1','planRevision'=>1,'sourceMode'=>'LOCAL_CONFIGURED','observedAt'=>date(DATE_ATOM,$now)];$content=['snapshotId'=>$snapshotId]+$canonical;$content['createdAt']=date(DATE_ATOM,$now);$content['contentHash']=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));$s['membershipPlanSnapshots']=[$snapshotId=>$content];
    $s['membershipBindings']=['bind_entitlement_1'=>['bindingId'=>'bind_entitlement_1','accountId'=>'demo-account','sourceType'=>'USER_PURCHASE','sourceId'=>'sub_entitlement_1','planSnapshotId'=>$snapshotId,'quotedAt'=>date(DATE_ATOM,$now),'effectiveAt'=>date(DATE_ATOM,$now),'expiryAtAtCommit'=>date(DATE_ATOM,$now+3600),'membershipRevision'=>1,'createdAt'=>date(DATE_ATOM,$now)]];
    $identity['activeMembershipBindingId']='bind_entitlement_1';$s['identity']=$identity;return $s;
});
$state=$store->read();$ent=MembershipEntitlements::resolve($state,'demo-account',$now);me_check($ent['mode']==='BOUND'&&$ent['active']&&$ent['permissions']===['ADMIN_REPLENISHMENT','AUTO_PROCESS','FREQUENCY_RANK','IMAGE_BET'],'bound snapshot is active and exact');me_check($ent['rankingLimit']===399,'bound ranking limit is read from snapshot');
$auth=AuthService::resolveSnapshot($state,$token,$now);me_check($auth!==null&&$auth['account']['permissions']===['ADMIN_REPLENISHMENT','AUTO_PROCESS','FREQUENCY_RANK','IMAGE_BET'],'existing cookie resolves current binding');
$business=(new AccountStore($store,'demo-account'))->read();me_check($business['_entitlements']['bindingId']==='bind_entitlement_1','business snapshot carries binding');me_reject(fn()=>MembershipEntitlements::assertSnapshotFeature($business,'WECHAT_AUTOMATION'),'MEMBERSHIP_FEATURE_REQUIRED','missing feature is denied by service guard');
$expired=$store->update(function(array $s){$s['identity']['expiresAt']=date(DATE_ATOM,time()-1);return $s;});$expiredEnt=MembershipEntitlements::resolve($expired,'demo-account');me_check($expiredEnt['expired']&&!$expiredEnt['active'],'identity expiry is authoritative');
$legacy=$expired;$legacy['identity']['activeMembershipBindingId']=null;$legacy['identity']['expiresAt']=null;$legacy['identity']['permissions']=['AUTO_PROCESS'];$legacyEnt=MembershipEntitlements::resolve($legacy,'demo-account');me_check($legacyEnt['mode']==='LEGACY_IDENTITY'&&in_array('SALESPERSON_VIEW',$legacyEnt['features'],true),'legacy implicit features preserve old unbound behavior');
$bad=$legacy;$bad['identity']['activeMembershipBindingId']='missing-binding';me_reject(fn()=>MembershipEntitlements::resolve($bad,'demo-account'),'MEMBERSHIP_ENTITLEMENT_INVALID','broken binding fails closed');
echo "PASSED $passed assertions; isolated fixture: ".basename($path).PHP_EOL;
