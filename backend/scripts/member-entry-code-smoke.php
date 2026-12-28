<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,AccountException,AdminMemberService,AuthService,JsonStore,MemberEntryCode};
putenv('DB_DRIVER=json');putenv('DEMO_ACCESS_CODE=entry-fixture-shared');
$path=dirname(__DIR__).'/runtime/verification-entry-code-'.bin2hex(random_bytes(8)).'.json';
$checks=0;
function entry_check(bool $ok,string $label):void {
    global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;
}
function entry_cookie(array $response,string $name):string {
    foreach($response['headers']['Set-Cookie']??[] as $line)if(str_starts_with($line,$name.'='))return explode(';',substr($line,strlen($name)+1))[0];
    throw new RuntimeException('Expected cookie '.$name);
}
function entry_exception(callable $request,string $code):void {
    try{$request();throw new RuntimeException('Expected rejection: '.$code);}
    catch(AccountException $e){entry_check($code===$e->errorCode,$code);}
    catch(InvalidArgumentException $e){entry_check($code==='VALIDATION',$code);}
}
try {
    $store=new JsonStore($path);$auth=new AuthService($store);$admin=new AdminMemberService($store);
    $password='fixture-'.bin2hex(random_bytes(8));$first='甲-'.bin2hex(random_bytes(8));$second='乙-'.bin2hex(random_bytes(8));$third='丙-'.bin2hex(random_bytes(8));
    $store->update(function($s)use($password){
        $primary=AccountDirectory::primary($s);$primary['passwordHash']=password_hash($password,PASSWORD_BCRYPT);
        AccountDirectory::save($s,$primary);
        foreach(['a','b','c'] as $id)AccountDirectory::save($s,array_replace($primary,['id'=>$id,'login'=>$id.'@example.test']));
        $s['adminSessions']['manager']=['login'=>'local-manager','roles'=>['ADMIN'],'permissions'=>['ADMIN_MEMBERS'],'managedAccountIds'=>['a','b'],'expiresAt'=>time()+300];
        return $s;
    });
    $shared=MemberEntryCode::shared();$access=fn($code)=>$auth->access($code,'fixture','localhost');
    $ticket=fn($code)=>entry_cookie($access($code),'dfh_gate');
    $login=fn($gate,$id,$remember='')=>$auth->login(['username'=>$id.'@example.test','password'=>$password,'remember'=>true],$gate,$remember,'fixture','fixture',$remember!=='');
    $input=['entryCode'=>$first,'revision'=>1,'requestId'=>'entry-set-001'];
    $set=fn($id,$data)=>$admin->mutate('manager',$id,'entry-code',$data);
    $oldShared=$ticket($shared);$initial=$login($ticket($shared),'a');$remember=entry_cookie($initial,'dfh_remember');
    entry_check($initial['status']===200,'legacy login before configuration');
    entry_exception(fn()=>$set('c',$input),'MEMBER_NOT_FOUND');
    foreach(['','short',' 123456',str_repeat('中',25),$shared] as $bad)entry_exception(fn()=>$set('a',array_replace($input,['entryCode'=>$bad])),'VALIDATION');
    $result=$set('a',$input);
    entry_check($result['member']['entryCodeConfigured'] && $result['member']['revision']===2,'admin assignment and revision');
    entry_check($set('a',$input)['replayed'],'idempotent admin retry');
    entry_exception(fn()=>$set('a',array_replace($input,['entryCode'=>$second])),'IDEMPOTENCY_CONFLICT');
    entry_exception(fn()=>$set('b',array_replace($input,['requestId'=>'entry-set-002'])),'ENTRY_CODE_UNAVAILABLE');
    $set('b',['entryCode'=>$second,'revision'=>1,'requestId'=>'entry-set-003']);
    entry_check($login($oldShared,'a')['status']===401,'older shared grant cannot enter a personalized account');
    entry_check($login($ticket($shared),'a',$remember)['status']===401,'remembered login checks gate ownership');
    entry_check($login($ticket($shared),'c')['status']===200,'unconfigured member retains shared access');
    $bound=$access($first);$gate=entry_cookie($bound,'dfh_gate');
    entry_check($bound['data']['accountBound'] && $bound['data']['username']==='a@example.test','assigned username');
    entry_check($login($gate,'b')['status']===401 && $login($gate,'c')['status']===401,'bound ticket cannot switch to a different member');
    entry_check($auth->login(['username'=>'a@example.test','password'=>'wrong'],$gate,'','fixture','fixture')['status']===401,'still requires correct login password');
    $valid=$login($gate,'a',$remember);entry_check($valid['status']===200,'matching remembered identity succeeds');
    entry_check($login($gate,'a')['status']===403,'successful login consumes ticket');
    $session=$valid['data']['token'];$pending=$ticket($first);
    entry_check($auth->entryCode('',null,'fixture')['status']===401,'unauthenticated settings rejected');
    $info=$auth->entryCode($session,null,'fixture')['data'];
    entry_check($info===['configured'=>true,'revision'=>1],'only state and revision returned');
    $change=['entryCode'=>$third,'currentPassword'=>$password,'revision'=>$info['revision']];
    entry_check($auth->entryCode($session,array_replace($change,['currentPassword'=>'wrong']),'fixture')['status']===422,'current password required');
    entry_check($auth->entryCode($session,$change,'fixture')['data']['revision']===2,'member rotates own code');
    entry_check($auth->entryCode($session,$change,'fixture')['status']===409,'stale self edit rejected');
    entry_check($login($pending,'a')['status']===403 && $access($first)['status']===401,'rotation invalidates pending and old codes');
    entry_check($login($ticket($third),'a')['status']===200,'new code and unchanged password work');
    entry_check($login($ticket($second),'b')['status']===200,'different member unaffected');
    $stored=json_encode([$store->read(),$admin->listing('manager'),$result],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    foreach([$first,$second,$third] as $code)entry_check(!str_contains($stored,$code),'no plaintext in stored state, audit or DTOs');
    $pending=$ticket($third);
    $set('a',['revision'=>3,'restoreShared'=>true,'requestId'=>'entry-restore-001']);
    entry_check($login($pending,'a')['status']===403 && $access($third)['status']===401,'restore revokes previous code and ticket');
    entry_check($login($ticket($shared),'a')['status']===200,'admin can restore shared access');
    $store->update(function($s){$s['accounts']['b']['status']='DISABLED';return $s;});
    entry_check($access($second)['status']===401,'disabled member does not receive a gate');
    echo "PASSED $checks member entry assertions.\n";
} finally { if(is_file($path))unlink($path); }
