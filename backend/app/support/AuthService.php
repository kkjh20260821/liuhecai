<?php
namespace app\support;

/** Business authentication and device sessions share the store's transaction boundary. */
final class AuthService
{
    public function __construct(private JsonStore $store) {}

    private static function key(string $token): string { return 'sha256:'.hash('sha256',$token); }
    private static function timeString(int $time): string { return date(DATE_ATOM,$time); }
    private static function failure(int $status,string $code,string $message,array $headers=[]): array
    { return compact('status','code','message','headers')+['data'=>null]; }
    private static function success(array $data,array $cookies=[]): array
    { return ['status'=>200,'data'=>$data,'headers'=>$cookies?['Set-Cookie'=>$cookies]:[]]; }
    public static function cookie(string $name,string $value,?int $maxAge=null): string
    {
        return $name.'='.$value.'; Path=/; HttpOnly; SameSite=Lax'.($maxAge!==null?'; Max-Age='.$maxAge:'').
            (getenv('COOKIE_SECURE')==='true'?'; Secure':'');
    }
    private static function migrate(array &$s): void
    {
        $now=time();
        foreach(($s['sessions']??[]) as $key=>$row){
            unset($s['sessions'][$key]);
            if(!is_array($row)||($row['expiresAt']??0)<=$now)continue;
            $row['sessionId']??='sid_'.bin2hex(random_bytes(16));
            $row['lastActiveAt']??=$row['createdAt']??self::timeString($now);
            $s['sessions'][str_starts_with($key,'sha256:')?$key:self::key($key)]=$row;
        }
        foreach(['gateSessions','rememberedSessions'] as $bucket){
            foreach(($s[$bucket]??[]) as $key=>$row){
                unset($s[$bucket][$key]);
                $expires=is_array($row)?($row['expiresAt']??0):$row;
                if($expires>$now)$s[$bucket][str_starts_with($key,'sha256:')?$key:self::key($key)]=$row;
            }
        }
        foreach(($s['authAttempts']??[]) as $key=>$row)if(($row['resetAt']??0)<=$now)unset($s['authAttempts'][$key]);
    }
    private static function attemptKey(string $kind,string $ip,string $login=''): string
    { return hash('sha256',$kind.'|'.$ip.'|'.mb_strtolower($login)); }
    private static function limited(array $s,string $key): ?array
    {
        $row=$s['authAttempts'][$key]??[];
        $limit=max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6));
        if(($row['count']??0)<$limit||($row['resetAt']??0)<=time())return null;
        return self::failure(429,'AUTH_RATE_LIMITED','验证次数过多，请稍后重试',['Retry-After'=>(string)max(1,$row['resetAt']-time())]);
    }
    private static function failedAttempt(array &$s,string $key,?string $accountId=null): void
    {
        $row=$s['authAttempts'][$key]??['count'=>0,'resetAt'=>time()+max(30,(int)(getenv('AUTH_FAILURE_WINDOW_SECONDS')?:300))];
        $row['count']++;
        if($accountId!==null){$row['kind']='login';$row['accountId']=$accountId;}
        $s['authAttempts'][$key]=$row;
    }
    public function access(string $code,string $ip,?string $host=null): array
    {
        $key=self::attemptKey('gate',$ip);
        $shared=hash_equals(MemberEntryCode::shared(),$code);
        $digest=$salt=null;
        if(!$shared && $code!=='' && strlen($code)<=72){
            // Keep the slow lookup outside the store lock; recheck the rate limit and binding inside.
            $snapshot=$this->store->read();
            if($blocked=self::limited($snapshot,$key))return $blocked;
            $salt=$snapshot['memberEntrySalt']??null;
            if($salt!==null)$digest=MemberEntryCode::derive($code,$salt);
            unset($snapshot);
        }
        $result=[];
        $this->store->update(function(array $s)use($key,$shared,$salt,$digest,$host,&$result){
            self::migrate($s);
            if($result=self::limited($s,$key))return $s;
            $binding=$host===null?null:DomainRouting::binding($s,$host);
            $owner=$digest!==null && ($s['memberEntrySalt']??null)===$salt?MemberEntryCode::owner($s,$digest):null;
            $member=$owner!==null?AccountDirectory::find($s,$owner):null;
            if(!$shared && (!$member || ($member['status']??'ACTIVE')!=='ACTIVE')){
                self::failedAttempt($s,$key);$result=self::failure(401,'ACCESS_DENIED','入口口令错误');return $s;
            }
            if($member)DomainRouting::assertAccount($s,$binding,$member);
            unset($s['authAttempts'][$key]);$token=bin2hex(random_bytes(32));
            $s['gateSessions'][self::key($token)]=$shared?time()+600:[
                'expiresAt'=>time()+600,'accountId'=>$owner,'revision'=>MemberEntryCode::revision($s,$owner)];
            $default=$binding['username']??self::identity($s)['login'];
            $result=self::success(['accepted'=>true,'username'=>$member['login']??$default,'accountBound'=>!$shared],[self::cookie('dfh_gate',$token,600)]);return $s;
        });
        return $result;
    }
    public function resetGate(string $gate): array
    {
        $this->store->update(function(array $s)use($gate){self::migrate($s);unset($s['gateSessions'][self::key($gate)]);return $s;});
        return self::success(['reset'=>true],[self::cookie('dfh_gate','',0)]);
    }
    private static function identity(array $s): array { return AccountDirectory::primary($s); }
    private static function passwordMatches(array $identity,string $password): bool
    {
        return $identity['passwordHash']!==null?password_verify($password,$identity['passwordHash']):
            hash_equals(getenv('DEMO_PASSWORD')?:'ChangeMe_12345',$password);
    }
    public static function account(array $session): array
    {
        return ['id'=>$session['accountId']??'demo-account','login'=>$session['login'],'username'=>$session['login'],
            'displayName'=>$session['displayName']??'演示账号','roles'=>$session['roles']??['BOSS'],
            'permissions'=>$session['permissions']??AccountDirectory::PERMISSIONS,'trialExpired'=>$session['trialExpired']??false,
            'planCode'=>$session['planCode']??null,'planName'=>$session['planName']??null,
            'entitlementMode'=>$session['entitlementMode']??'LEGACY_IDENTITY','bindingId'=>$session['bindingId']??null,
            'entitlementRevision'=>$session['entitlementRevision']??null,'rankingLimit'=>$session['rankingLimit']??null,
            'entitlementActive'=>$session['entitlementActive']??true];
    }
    public function login(array $input,string $gate,string $rememberToken,string $ip,string $userAgent,bool $remembered=false): array
    {
        $login=trim((string)($input['username']??$input['login']??''));
        $password=(string)($input['password']??'');
        if(strlen($login)>254||strlen($password)>1024)return self::failure(422,'VALIDATION','账号或密码长度无效');
        $remember=$remembered||($input['remember']??false)===true;$result=[];
        $this->store->update(function(array $s)use($login,$password,$gate,$rememberToken,$ip,$userAgent,$remembered,$remember,&$result){
            self::migrate($s);$gateKey=self::key($gate);
            $ticket=$s['gateSessions'][$gateKey]??null;
            $expires=is_array($ticket)?($ticket['expiresAt']??0):$ticket;
            if($gate===''||!is_int($expires)||$expires<=time()){
                $result=self::failure(403,'GATE_REQUIRED','入口验证已失效，请重新验证');return $s;
            }
            $attempt=self::attemptKey('login',$ip,$login);
            if($result=self::limited($s,$attempt))return $s;
            $identity=AccountDirectory::byLogin($s,$login);$grant=$s['rememberedSessions'][self::key($rememberToken)]??null;
            $valid=$identity!==null&&MemberEntryCode::permits($s,$ticket,$identity['id'])&&($identity['status']??'ACTIVE')==='ACTIVE'&&($remembered?($grant&&hash_equals($grant['login'],$login)&&($grant['identityVersion']??1)===$identity['version']):self::passwordMatches($identity,$password));
            if(!$valid){
                self::failedAttempt($s,$attempt,$identity['id']??null);
                $result=self::failure(401,$remembered?'AUTH_REMEMBERED_EXPIRED':'AUTH_INVALID',$remembered?'账号记忆已失效，请输入密码':'账号或密码错误');
                return $s;
            }
            $newPasswordHash=$identity['passwordHash']===null;
            if($newPasswordHash)$identity['passwordHash']=password_hash($password,PASSWORD_BCRYPT);
            $identity['lastLoginAt']=self::timeString(time());$identity['lastActiveAt']=$identity['lastLoginAt'];AccountDirectory::save($s,$identity);
            if($newPasswordHash&&$this->store instanceof MySqlStore&&$this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($s);
            unset($s['authAttempts'][$attempt],$s['gateSessions'][$gateKey]);
            $now=time();$token=bin2hex(random_bytes(32));$sessionId='sid_'.bin2hex(random_bytes(16));
            $cookies=[self::cookie('dfh_session',$token),self::cookie('dfh_gate','',0)];$rememberKey=null;
            // Rotate a persistent login grant when it is used, and when a password login replaces it.
            if($rememberToken!=='')unset($s['rememberedSessions'][self::key($rememberToken)]);
            if($remember){
                $newRemember=bin2hex(random_bytes(32));$rememberKey=self::key($newRemember);
                $ttl=max(900,(int)(getenv('REMEMBER_TTL_SECONDS')?:2592000));
                $s['rememberedSessions'][$rememberKey]=['accountId'=>$identity['id'],'login'=>$login,'identityVersion'=>$identity['version'],'expiresAt'=>$now+$ttl,'sessionId'=>$sessionId];
                $cookies[]=self::cookie('dfh_remember',$newRemember,$ttl);
            }else $cookies[]=self::cookie('dfh_remember','',0);
            $row=['sessionId'=>$sessionId,'accountId'=>$identity['id'],'login'=>$login,'displayName'=>$identity['displayName'],
                'createdAt'=>self::timeString($now),'lastActiveAt'=>self::timeString($now),'expiresAt'=>$now+max(900,(int)(getenv('SESSION_TTL_SECONDS')?:43200)),
                'userAgent'=>mb_substr($userAgent,0,512),'ipAddress'=>$ip,'rememberKey'=>$rememberKey,
                'trialExpired'=>AccountDirectory::expired($identity),'identityVersion'=>$identity['version'],'roles'=>$identity['roles']??['BOSS'],'permissions'=>$identity['permissions']??AccountDirectory::PERMISSIONS];
            $entitlement=MembershipEntitlements::resolve($s,$identity['id'],$now);
            $row['planCode']=$identity['planCode']??null;$row['planName']=$identity['planName']??null;
            $row['permissions']=$entitlement['permissions'];$row['entitlementMode']=$entitlement['mode'];$row['bindingId']=$entitlement['bindingId'];
            $row['entitlementRevision']=$entitlement['entitlementRevision'];$row['rankingLimit']=$entitlement['rankingLimit'];$row['entitlementActive']=$entitlement['active'];
            $s['sessions'][self::key($token)]=$row;
            $result=self::success(['account'=>self::account($row),'token'=>$token],$cookies);return $s;
        });return $result;
    }
    private static function find(array $s,string $token): ?array
    {
        if($token==='')return null;
        $row=$s['sessions'][self::key($token)]??$s['sessions'][$token]??null;
        if(!$row||($row['expiresAt']??0)<=time())return null;
        $identity=AccountDirectory::find($s,$row['accountId']??'demo-account');
        if(!$identity||($identity['status']??'ACTIVE')!=='ACTIVE'||($row['identityVersion']??1)!==$identity['version']||$row['login']!==$identity['login'])return null;
        $entitlement=MembershipEntitlements::resolve($s,$identity['id'],time());
        $row['planCode']=$identity['planCode']??null;$row['planName']=$identity['planName']??null;
        $row['trialExpired']=AccountDirectory::expired($identity);
        $row['roles']=$identity['roles']??['BOSS'];
        $row['permissions']=$entitlement['permissions'];$row['entitlementMode']=$entitlement['mode'];$row['bindingId']=$entitlement['bindingId'];
        $row['entitlementRevision']=$entitlement['entitlementRevision'];$row['rankingLimit']=$entitlement['rankingLimit'];$row['entitlementActive']=$entitlement['active'];
        $row['displayName']=$identity['displayName']??$identity['login'];
        return $row;
    }

    /** Pure authentication + current entitlement resolution for root transactions. */
    public static function resolveSnapshot(array $state,string $token,?int $now=null): ?array
    {
        if($token==='')return null;
        $key='sha256:'.hash('sha256',$token);$row=$state['sessions'][$key]??$state['sessions'][$token]??null;
        if(!is_array($row)||($row['expiresAt']??0)<=($now??time()))return null;
        $identity=AccountDirectory::find($state,$row['accountId']??'demo-account');
        if(!$identity||($identity['status']??'ACTIVE')!=='ACTIVE'||($row['identityVersion']??1)!==$identity['version']||($row['login']??'')!==($identity['login']??''))return null;
        $entitlement=MembershipEntitlements::resolve($state,$identity['id'],$now);
        $fresh=$row;$fresh['planCode']=$identity['planCode']??null;$fresh['planName']=$identity['planName']??null;$fresh['trialExpired']=AccountDirectory::expired($identity);$fresh['roles']=$identity['roles']??['BOSS'];
        $fresh['permissions']=$entitlement['permissions'];$fresh['entitlementMode']=$entitlement['mode'];$fresh['bindingId']=$entitlement['bindingId'];
        $fresh['entitlementRevision']=$entitlement['entitlementRevision'];$fresh['rankingLimit']=$entitlement['rankingLimit'];$fresh['entitlementActive']=$entitlement['active'];
        return ['session'=>$fresh,'account'=>self::account($fresh),'entitlements'=>$entitlement];
    }
    public function session(string $token): ?array
    {
        $row=self::find($this->store->read(),$token);
        if(!$row)return null;
        if(!isset($row['sessionId'])||strtotime($row['lastActiveAt']??'1970-01-01')<time()-60){
            $this->store->update(function(array $s)use($token,&$row){
                self::migrate($s);$row=self::find($s,$token);
                if($row){
                    $row['lastActiveAt']=self::timeString(time());$s['sessions'][self::key($token)]=$row;
                    $identity=AccountDirectory::find($s,$row['accountId']??'demo-account');$identity['lastActiveAt']=$row['lastActiveAt'];AccountDirectory::save($s,$identity);
                }return $s;
            });
        }
        return $row;
    }
    public function logout(string $token,string $rememberToken,bool $forget): array
    {
        $this->store->update(function(array $s)use($token,$rememberToken,$forget){
            self::migrate($s);$row=self::find($s,$token);
            if($forget){unset($s['rememberedSessions'][self::key($rememberToken)]);if($row['rememberKey']??null)unset($s['rememberedSessions'][$row['rememberKey']]);}
            unset($s['sessions'][self::key($token)]);return $s;
        });
        $cookies=[self::cookie('dfh_session','',0),self::cookie('dfh_gate','',0)];
        if($forget)$cookies[]=self::cookie('dfh_remember','',0);
        return self::success(['loggedOut'=>true,'forgotten'=>$forget],$cookies);
    }
    public function devices(string $token): array
    {
        $s=$this->store->update(function(array $s){self::migrate($s);return $s;});$current=self::find($s,$token);
        if(!$current)return self::failure(401,'AUTH_REQUIRED','请先登录');
        $items=[];
        foreach(($s['sessions']??[]) as $row){
            if(($row['expiresAt']??0)<=time()||$row['login']!==$current['login'])continue;
            $items[]=['sessionId'=>$row['sessionId'],'userAgent'=>$row['userAgent']??'',
                'ipAddress'=>$row['ipAddress']??'','loginAt'=>$row['createdAt']??null,
                'lastActiveAt'=>$row['lastActiveAt']??null,'expiresAt'=>self::timeString($row['expiresAt']),
                'current'=>$row['sessionId']===$current['sessionId']];
        }
        usort($items,fn($a,$b)=>($b['current']<=>$a['current'])?:strcmp($b['lastActiveAt']??'',$a['lastActiveAt']??''));
        return self::success($items);
    }
    public function removeDevice(string $token,string $id): array
    {
        $result=[];
        $this->store->update(function(array $s)use($token,$id,&$result){
            self::migrate($s);$current=self::find($s,$token);
            if(!$current){$result=self::failure(401,'AUTH_REQUIRED','请先登录');return $s;}
            if($id==='current'||$id===$current['sessionId']){$result=self::failure(422,'CURRENT_DEVICE','当前设备不能移除');return $s;}
            foreach($s['sessions'] as $key=>$row)if($row['sessionId']===$id&&$row['login']===$current['login']){
                if($row['rememberKey']??null)unset($s['rememberedSessions'][$row['rememberKey']]);
                unset($s['sessions'][$key]);$result=self::success(['removed'=>true]);return $s;
            }
            $result=self::failure(404,'DEVICE_NOT_FOUND','设备不存在或会话已失效');return $s;
        });return $result;
    }
    public function entryCode(string $token,?array $input,string $ip): array
    {
        if($input===null){
            $s=$this->store->read();$session=self::find($s,$token);
            if(!$session)return self::failure(401,'AUTH_REQUIRED','请先登录');
            $id=$session['accountId']??'demo-account';
            return self::success(['configured'=>MemberEntryCode::configured($s,$id),'revision'=>MemberEntryCode::revision($s,$id)]);
        }
        $result=[];
        $this->store->update(function(array $s)use($token,$input,$ip,&$result){
            self::migrate($s);$session=self::find($s,$token);
            if(!$session){$result=self::failure(401,'AUTH_REQUIRED','请先登录');return $s;}
            $id=$session['accountId']??'demo-account';$account=AccountDirectory::find($s,$id);
            $attempt=self::attemptKey('password',$ip,$session['login']);
            if($result=self::limited($s,$attempt))return $s;
            if(array_diff(array_keys($input),['currentPassword','entryCode','revision']) || !is_int($input['revision']??null)
                || !is_string($input['currentPassword']??null) || strlen($input['currentPassword'])>1024){
                $result=self::failure(422,'VALIDATION','入口口令设置参数无效');return $s;
            }
            if(!self::passwordMatches($account,$input['currentPassword'])){
                self::failedAttempt($s,$attempt);$result=self::failure(422,'CURRENT_PASSWORD_INVALID','当前登录密码不正确');return $s;
            }
            if($input['revision']!==MemberEntryCode::revision($s,$id)){
                $result=self::failure(409,'ENTRY_CODE_CHANGED','入口口令已变更，请关闭后重新打开');return $s;
            }
            $code=MemberEntryCode::validate($input['entryCode']??null);
            if(hash_equals($input['currentPassword'],$code))throw new \InvalidArgumentException('入口口令须与登录密码不同');
            MemberEntryCode::change($s,$id,$code);
            $account['revision']=($account['revision']??1)+1;
            $account['updatedAt']=self::timeString(time());AccountDirectory::save($s,$account);
            unset($s['authAttempts'][$attempt]);
            $s['auditEvents'][]=['action'=>'ENTRY_CODE_CHANGED','accountId'=>$id,'createdAt'=>self::timeString(time())];
            if($this->store instanceof MySqlStore&&$this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($s);
            $result=self::success(['configured'=>true,'revision'=>MemberEntryCode::revision($s,$id)]);return $s;
        });
        return $result;
    }

    public function changePassword(string $token,array $input,string $ip): array
    {
        if(!$this->session($token))return self::failure(401,'AUTH_REQUIRED','请先登录');
        $old=(string)($input['currentPassword']??'');$new=(string)($input['newPassword']??'');
        if(mb_strlen($new)<6||strlen($new)>72||str_contains($new,"\0"))return self::failure(422,'VALIDATION','新密码至少 6 个字符，UTF-8 长度不能超过 72 字节');
        if(hash_equals($old,$new))return self::failure(422,'VALIDATION','新密码不能与旧密码相同');
        $result=[];
        $this->store->update(function(array $s)use($token,$old,$new,$ip,&$result){
            self::migrate($s);$session=self::find($s,$token);
            if(!$session){$result=self::failure(401,'AUTH_REQUIRED','请先登录');return $s;}
            $identity=AccountDirectory::find($s,$session['accountId']??'demo-account');$attempt=self::attemptKey('password',$ip,$session['login']);
            if($result=self::limited($s,$attempt))return $s;
            if(!self::passwordMatches($identity,$old)){
                self::failedAttempt($s,$attempt);$result=self::failure(422,'CURRENT_PASSWORD_INVALID','旧密码不正确');return $s;
            }
            $identity['passwordHash']=password_hash($new,PASSWORD_BCRYPT);$identity['version']++;
            $identity['passwordChangedAt']=self::timeString(time());AccountDirectory::save($s,$identity);AdminIdentity::syncPasswordFromBusiness($s,$identity);unset($s['authAttempts'][$attempt]);
            foreach(['sessions','rememberedSessions'] as $bucket)foreach(($s[$bucket]??[]) as $key=>$row)if($row['login']===$session['login'])unset($s[$bucket][$key]);
            $s['auditEvents'][]=['action'=>'PASSWORD_CHANGED','accountId'=>$identity['id'],'createdAt'=>self::timeString(time())];
            if($this->store instanceof MySqlStore&&$this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($s);
            $result=self::success(['changed'=>true,'reauthenticationRequired'=>true],[self::cookie('dfh_session','',0),self::cookie('dfh_remember','',0),self::cookie('dfh_gate','',0)]);return $s;
        });return $result;
    }
}
