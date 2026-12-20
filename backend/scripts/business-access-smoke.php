<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/business-access-fixture.php';
use app\support\{JsonStore,AccountDirectory,AuthService,BusinessAccess,AccountException,InvitationService};
$path=dirname(__DIR__).'/runtime/verification-business-access-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path);$store->update(fn($state)=>business_access_fixture($state));$auth=new AuthService($store);$passed=0;
function policy_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function policy_reject(array $account,string $path,string $method='GET'):void{
    try{BusinessAccess::assertAllowed($account,$path,$method);}catch(AccountException $e){policy_check($e->errorCode==='PERMISSION_REQUIRED'&&$e->getCode()===403,$method.' '.$path.' denied');return;}
    throw new RuntimeException('Unexpected access '.$method.' '.$path);
}
function policy_login(AuthService $auth,string $kind):string{
    $gate=$auth->access(getenv('DEMO_ACCESS_CODE')?:'local-demo-gate','policy-'.$kind);preg_match('/dfh_gate=([^;]+)/',$gate['headers']['Set-Cookie'][0],$match);
    $result=$auth->login(['username'=>'policy-'.$kind.'@example.test','password'=>'PolicyTest_123'],$match[1],'','policy-'.$kind,'policy-smoke');
    policy_check($result['status']===200,'real login '.$kind);return $result['data']['token'];
}
$token=policy_login($auth,'sales');$account=AuthService::account($auth->session($token));
BusinessAccess::assertAllowed($account,'/salespersons','POST');policy_check(true,'sales write allowed');
foreach(['/data-center/snapshot','/account/devices','/account/payments','/client-downloads','/invites/rebates','/invites/rewards'] as $endpoint)policy_reject($account,$endpoint);
foreach(['/invites','/invites/plans','/invites/wallet-recipients','/current-issue','/account/membership','/feedback'] as $endpoint){BusinessAccess::assertAllowed($account,$endpoint,'GET');policy_check(true,'shared read '.$endpoint);}
BusinessAccess::assertAllowed($account,'/invites/policy-child-1/wallet-transfer','POST');policy_check(true,'shared wallet transfer kept outside invitation navigation gate');
$svc=new InvitationService($store);$before=$store->read();$recipients=$svc->walletRecipients('policy-sales');
policy_check(count($recipients['items'])===12,'all 12 direct recipients returned beyond invitation page size');
policy_check(!in_array('policy-child-13',array_column($recipients['items'],'id'),true),'grandchild absent');
policy_check(count($svc->walletRecipients('policy-data')['items'])===0,'other owner cannot list sibling recipients');
policy_check(!str_contains(json_encode($recipients),'password'),'recipient response excludes credential fields');
policy_check($store->read()===$before,'recipient reads do not write');
$store->update(function($state){$row=AccountDirectory::find($state,'policy-sales');$row['permissions']=[];$row['displayName']='授权已撤销';AccountDirectory::save($state,$row);return $state;});
$current=AuthService::account($auth->session($token));$remaining=$current['permissions'];sort($remaining);policy_check($remaining===['ADMIN_REPLENISHMENT','FREQUENCY_RANK','SALESPERSON_VIEW']&&$current['displayName']==='授权已撤销','existing session drops all explicit permissions, keeps only documented legacy entitlements, and refreshes display name');
policy_reject($current,'/salespersons','POST');
$store->update(function($state){$row=AccountDirectory::find($state,'policy-sales');$row['roles']=['SUPER_ADMIN'];AccountDirectory::save($state,$row);return $state;});
$current=AuthService::account($auth->session($token));policy_check($current['roles']===['SUPER_ADMIN'],'same session projects role changes');
BusinessAccess::assertAllowed($current,'/data-center/snapshot','GET');policy_check(true,'super admin bypasses module flags');
$store->update(function($state){$row=AccountDirectory::find($state,'policy-sales');$row['status']='DISABLED';AccountDirectory::save($state,$row);return $state;});
policy_check($auth->session($token)===null,'disabled identity still invalidates session');
$expired=['roles'=>['ADMIN'],'permissions'=>[],'trialExpired'=>true];
foreach(['/invites/rewards','/invites/self/renewal-options','/invites/policy-child-1/orders'] as $endpoint){BusinessAccess::assertAllowed($expired,$endpoint,'GET');policy_check(true,'expired wallet flow '.$endpoint);}
policy_reject($expired,'/invites/rebates');policy_reject($expired,'/invites/account-drafts','POST');
echo 'Business access smoke: '.$passed.' passed'.PHP_EOL;
