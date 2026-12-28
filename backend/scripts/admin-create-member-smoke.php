<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountException,AdminAuthService,AdminMemberService,JsonStore,MemberAccountName};
putenv('DB_DRIVER=json');
$path=dirname(__DIR__).'/runtime/verification-admin-create-member-'.bin2hex(random_bytes(8)).'.json';
$checks=0;
function cmcheck(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function cmreject(callable $fn,string $code):void {global $checks;try{$fn();throw new RuntimeException('Expected '.$code.' but call succeeded');}catch(AccountException $e){if($e->errorCode!==$code)throw new RuntimeException($code.' expected, got '.$e->errorCode.' / '.$e->getMessage());$checks++;echo 'PASS '.$code.PHP_EOL;}catch(InvalidArgumentException $e){if($code!=='VALIDATION')throw new RuntimeException($code.' expected, got VALIDATION / '.$e->getMessage());$checks++;echo 'PASS '.$code.PHP_EOL;}}
try {
    $store=new JsonStore($path);$auth=new AdminAuthService($store);$service=new AdminMemberService($store);
    putenv('DEMO_ADMIN_LOGIN=creator@example.test');putenv('DEMO_ADMIN_PASSWORD=Creator_12345');
    $token=$auth->login(['username'=>'creator@example.test','password'=>'Creator_12345'],'192.0.2.1')['token'];
    $store->update(function($s){$p=AccountDirectory::primary($s);$p['rewardRate']=100;AccountDirectory::save($s,$p);return $s;});
    $base=AccountDirectory::primary($store->read());
    $input=['account'=>'NewM001@example.com','displayName'=>'新会员甲','password'=>'CreateTest_123','confirmPassword'=>'CreateTest_123','planCode'=>'BASIC','catalogVersion'=>(new app\support\MembershipCatalog())->read($store->read())['catalogVersion'],'rewardRate'=>'3.25','reason'=>'运营开号','requestId'=>'create-member-001'];
    $seq=0;$lastRequestId='';
    $body=function($patch=[])use(&$seq,&$lastRequestId,$input){$seq++;$base=array_replace($input,$patch);$lastRequestId='create-member-'.str_pad((string)$seq,3,'0',STR_PAD_LEFT);$base['requestId']=$lastRequestId;return $base;};
    cmreject(fn()=>$service->create('wrong-token',$body()),'AUTH_REQUIRED');
    $store->update(function($s){$s['adminSessions']['fixture-scoped']=['id'=>'fixture-scoped','login'=>'scoped@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_MEMBERS'],'managedAccountIds'=>['demo-account'],'expiresAt'=>time()+3600];return $s;});
    cmcheck($service->me('fixture-scoped')['memberCapabilities']['create']===false,'scoped administrator has no direct creation capability');
    cmreject(fn()=>$service->create('fixture-scoped',$body()),'FORBIDDEN');
    cmreject(fn()=>$service->create($token,$body(['catalogVersion'=>'stale-catalog'])),'CATALOG_CHANGED');
    foreach([
        ['account'=>'bad-email'],['account'=>'a@b'],['account'=>'新会员@example.com'],['account'=>'new..dot@example.com'],
        ['displayName'=>'  '],['displayName'=>str_repeat('长',65)],['password'=>'short1'],['password'=>str_repeat('密',25)],
        ['confirmPassword'=>'different'],['planCode'=>'TRIAL'],['planCode'=>'not-exist'],['rewardRate'=>'101'],['rewardRate'=>'abc'],['rewardRate'=>true],
        ['parentAccountId'=>'ghost-id','expected'=>'MEMBER_NOT_FOUND'],['reason'=>str_repeat('长',201),'expected'=>'VALIDATION'],
    ] as $bad){$expected=$bad['expected']??'VALIDATION';unset($bad['expected']);
        try{$service->create($token,$body($bad));throw new RuntimeException('accepted with key='.json_encode(array_keys($bad),JSON_UNESCAPED_UNICODE));}
        catch(AccountException $e){if($e->errorCode!==$expected)throw new RuntimeException($expected.' expected, got '.$e->errorCode.' / '.$e->getMessage());$checks++;echo 'PASS '.$expected.PHP_EOL;}
        catch(InvalidArgumentException $e){if($expected!=='VALIDATION')throw new RuntimeException($expected.' expected, got VALIDATION / '.$e->getMessage());$checks++;echo 'PASS '.$expected.PHP_EOL;}}
    cmcheck(($store->read()['accounts']??[])===[],'all invalid create attempts leave root state untouched');
    $created=$service->create($token,$body());
    $state=$store->read();$row=AccountDirectory::find($state,$created['member']['userId']);
    cmcheck($row['login']==='newm001@example.com'&&$row['membershipStatus']==='PAID'&&$row['planCode']==='BASIC'&&$row['parentId']===$base['id'],'admin create stores normalized formal member under platform parent');
    cmcheck($row['depth']===($base['depth']??0)+1&&$row['rewardRate']===3.25&&$row['remark']==='运营开号','profile carries parent depth, reward rate and reason');
    cmcheck(isset($row['activeMembershipBindingId'])&&isset($state['membershipBindings'][$row['activeMembershipBindingId']]),'immutable membership binding recorded');
    cmcheck($created['member']['accountStatus']==='ENABLED'&&$created['member']['capabilities']['displayName']===true,'created member DTO is manageable');
    cmcheck(($state['walletBalances'][$row['id']]??0)===0,'creating a member never touches wallet');
    // $lastRequestId was set by the body() call that produced the successful create.
    $replayId=$lastRequestId;
    $replay=$service->create($token,array_replace($input,['requestId'=>$replayId]));
    cmcheck(isset($replay['replayed'])&&$replay['replayed']===true&&json_encode(array_diff_key($replay,['replayed'=>true]))===json_encode(array_diff_key($created,['replayed'=>true])),'lost response replays without a duplicate identity');
    $replayInput2=array_replace($input,['requestId'=>$replayId,'displayName'=>'别人']);
    try{$service->create($token,$replayInput2);throw new RuntimeException('idempotency conflict accepted');}
    catch(AccountException $e){if($e->errorCode!=='IDEMPOTENCY_CONFLICT')throw new RuntimeException('IDEMPOTENCY_CONFLICT expected, got '.$e->errorCode);$checks++;echo 'PASS IDEMPOTENCY_CONFLICT'.PHP_EOL;}
    $dupInput=array_replace($input,['requestId'=>'create-member-duplicate','account'=>'newm001@example.com']);
    try{$service->create($token,$dupInput);throw new RuntimeException('duplicate account accepted');}
    catch(AccountException $e){if($e->errorCode!=='INVITE_ACCOUNT_EXISTS')throw new RuntimeException('INVITE_ACCOUNT_EXISTS expected, got '.$e->errorCode);$checks++;echo 'PASS INVITE_ACCOUNT_EXISTS'.PHP_EOL;}
    $business=new app\support\AuthService($store);
    $login=$business->login(['username'=>'newm001@example.com','password'=>'CreateTest_123'],'','' ,'192.0.2.2','create-smoke');
    cmcheck($login['status']===403,'new member still requires an entry gate');
    $shared=app\support\MemberEntryCode::shared();
    $auth=$business->access($shared,'192.0.2.2');
    foreach($auth['headers']['Set-Cookie']??[] as $c)if(str_starts_with($c,'dfh_gate='))$gate=substr($c,9,(int)strpos($c,';')-9);
    $login=$business->login(['username'=>'newm001@example.com','password'=>'CreateTest_123'],$gate,'','192.0.2.2','create-smoke');
    cmcheck($login['status']===200,'new member can log in through the shared entry');
    $self=AccountDirectory::byLogin($store->read(),'newm001@example.com');
    $list=$service->listing($token);cmcheck(in_array($self['id'],array_column($list,'userId'),true),'member list contains the new account');
    $child=$service->create($token,$body(['account'=>'Child001@example.com','displayName'=>'下级会员','rewardRate'=>'1.5','parentAccountId'=>$self['id']]));
    $childRow=AccountDirectory::find($store->read(),$child['member']['userId']);
    cmcheck($childRow['parentId']===$self['id'],'created member can act as parent for a nested account');
    cmreject(fn()=>$service->create($token,$body(['account'=>'OverRate@example.com','rewardRate'=>'5','parentAccountId'=>$self['id']])),'RATE_ABOVE_OWNER');
    $encoded=json_encode($store->read(),JSON_UNESCAPED_UNICODE);
    cmcheck(!str_contains($encoded,'CreateTest_123'),'no cleartext password persisted');
    cmcheck(count(array_filter($store->read()['adminMemberAudit']??[],fn($e)=>($e['action']??'')==='MEMBER_CREATED_BY_ADMIN'))>=2,'audit entries written');
    echo "PASSED $checks admin member creation assertions\n";
} finally { if(is_file($path))unlink($path); }
