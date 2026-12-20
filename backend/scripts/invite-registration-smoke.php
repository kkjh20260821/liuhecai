<?php
require __DIR__.'/bootstrap.php';

use app\support\AccountDirectory;
use app\support\AccountException;
use app\support\InvitationService;
use app\support\JsonStore;
use app\support\MembershipCatalog;
use app\support\MembershipPurchaseService;

function ircheck(bool $ok,string $name): void
{
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    echo "PASS $name\n";
}

function makeInviteFixture(string $path, int $walletCents=100000): array
{
    $store=new JsonStore($path);
    $state=$store->read();
    $parent=AccountDirectory::primary($state);
    $parent=array_replace($parent,[
        'id'=>'invite-parent', 'login'=>'invite-parent@example.test', 'displayName'=>'邀请上级',
        'passwordHash'=>password_hash('ParentPassword1',PASSWORD_BCRYPT), 'version'=>1, 'revision'=>1,
        'rewardRate'=>20.0, 'depth'=>0, 'status'=>'ACTIVE', 'membershipStatus'=>'DEMO', 'expiresAt'=>null,
        'roles'=>['BOSS'], 'permissions'=>AccountDirectory::PERMISSIONS,
    ]);
    $state['identity']=$parent;
    $state['accounts']=[];
    $state['walletBalances']=[$parent['id']=>$walletCents,'membership-revenue'=>0];
    $state['walletVersions']=[$parent['id']=>0,'membership-revenue'=>0];
    $token='invite-session-token';
    $state['sessions']=['sha256:'.hash('sha256',$token)=>[
        'sessionId'=>'sid_invite', 'accountId'=>$parent['id'], 'login'=>$parent['login'],
        'displayName'=>$parent['displayName'], 'identityVersion'=>1, 'roles'=>['BOSS'],
        'permissions'=>AccountDirectory::PERMISSIONS, 'expiresAt'=>time()+3600,
    ]];
    $store->update(fn()=>$state);
    return [$store,$token,$parent];
}

$path=__DIR__.'/../runtime/invite-registration-'.bin2hex(random_bytes(5)).'.json';
[$store,$token,$parent]=makeInviteFixture($path);
$invites=new InvitationService($store);
$purchase=new MembershipPurchaseService($store);
$catalog=(new MembershipCatalog())->read($store->read());
$basic=null;foreach($catalog['plans'] as $plan)if($plan['planCode']==='BASIC')$basic=$plan;
if(!$basic)throw new RuntimeException('BASIC plan missing');

$draft=$invites->draft($parent['id']);
$request=[
    'draftId'=>$draft['draftId'], 'name'=>'正式下级', 'password'=>'ChildPass123', 'confirmPassword'=>'ChildPass123',
    'rewardRate'=>5, 'planCode'=>'BASIC', 'catalogVersion'=>$catalog['catalogVersion'],
    'planRevision'=>$basic['revision'], 'requestId'=>'invite-register-001',
];
$before=$store->read()['walletBalances'][$parent['id']];
$created=$purchase->registerInvited($token,$request);
$afterState=$store->read();
$child=AccountDirectory::find($afterState,$created['id']);
ircheck(is_array($child)&&$child['membershipStatus']==='PAID','paid invite creates active paid account');
ircheck($child['login']===$draft['account']&&password_verify('ChildPass123',$child['passwordHash']),'account login and password are usable');
ircheck($created['purchase']['action']==='INVITE_REGISTRATION'&&$created['purchase']['paymentMethod']==='ACCOUNT_WALLET','receipt records local-wallet invite action');
ircheck($afterState['walletBalances'][$parent['id']]===($before-39900+5985),'wallet debits gross price then credits spread reward');
ircheck(($afterState['membershipBindings'][$created['purchase']['bindingId']]['sourceType']??null)==='INVITE_REGISTRATION','binding preserves invite source');

$balance=$afterState['walletBalances'][$parent['id']];
$replay=$purchase->registerInvited($token,$request);
$replayState=$store->read();
ircheck($replay['id']===$created['id']&&$replay['purchase']['replayed']===true,'same registration request replays one receipt');
ircheck($replayState['walletBalances'][$parent['id']] === $balance && count($replayState['membershipPurchases'])===1,'registration replay is idempotent');

$staleDraft=$invites->draft($parent['id']);
$stale=$request; $stale['draftId']=$staleDraft['draftId']; $stale['requestId']='invite-register-stale'; $stale['catalogVersion']='stale-catalog-version';
try { $purchase->registerInvited($token,$stale); throw new RuntimeException('stale catalog was accepted'); }
catch (AccountException $e) { ircheck($e->errorCode==='CATALOG_CHANGED','catalog version change rejects before account creation'); }
$unchanged=$store->read();
ircheck(!isset($unchanged['inviteDrafts'][$staleDraft['draftId']]['consumedAt'])||$unchanged['inviteDrafts'][$staleDraft['draftId']]['consumedAt']===null,'catalog rejection keeps draft available');

$poorPath=__DIR__.'/../runtime/invite-registration-poor-'.bin2hex(random_bytes(5)).'.json';
[$poorStore,$poorToken,$poorParent]=makeInviteFixture($poorPath,1000);
$poorInvites=new InvitationService($poorStore);$poorDraft=$poorInvites->draft($poorParent['id']);
$poorRequest=$request; $poorRequest['draftId']=$poorDraft['draftId']; $poorRequest['requestId']='invite-register-poor';
try { (new MembershipPurchaseService($poorStore))->registerInvited($poorToken,$poorRequest); throw new RuntimeException('insufficient wallet was accepted'); }
catch (AccountException $e) { ircheck($e->errorCode==='INSUFFICIENT_FUNDS','insufficient wallet rejects without debit'); }
$poorState=$poorStore->read();
ircheck(count($poorState['accounts'])===0&&$poorState['walletBalances'][$poorParent['id']]===1000,'insufficient wallet leaves account and balance untouched');

@unlink($path);@unlink($poorPath);
echo "PASSED invite-registration assertions\n";
