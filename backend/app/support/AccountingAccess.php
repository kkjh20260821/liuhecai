<?php
namespace app\support;

/** Temporary read access to the local ledger; no grants to unrelated ledgers. */
final class AccountingAccess
{
    public const SCOPES=['OVERVIEW','MEMBERS','PAYMENTS'];
    private const LEDGER='local-ledger';
    public function __construct(private JsonStore $store) {}

    private static function key(string $token): string { return 'sha256:'.hash('sha256',$token); }
    private static function iso(int $time): string { return gmdate('Y-m-d\TH:i:s\Z',$time); }
    private static function timestamp(mixed $value,string $field): int
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$value))throw new \InvalidArgumentException($field.' 必须包含日期、时间和时区');
        try {$date=new \DateTimeImmutable($value);}catch(\Exception $e){throw new \InvalidArgumentException($field.' 无效');}
        $errors=\DateTimeImmutable::getLastErrors();
        if($errors&&($errors['warning_count']||$errors['error_count']))throw new \InvalidArgumentException($field.' 无效');
        return $date->getTimestamp();
    }
    private static function status(array $grant,int $now): string
    {
        if($grant['revokedAt']!==null)return 'REVOKED';
        if($grant['expiresAt']<=$now)return 'EXPIRED';
        return $grant['startsAt']>$now?'SCHEDULED':'ACTIVE';
    }
    private static function publicGrant(array $grant,int $now): array
    {
        $status=self::status($grant,$now);
        return ['id'=>$grant['id'],'ownerUsername'=>$grant['ownerUsername'],'ownerDisplayName'=>$grant['ownerDisplayName'],
            'scopes'=>$grant['scopes'],'startsAt'=>self::iso($grant['startsAt']),'expiresAt'=>self::iso($grant['expiresAt']),
            'createdAt'=>self::iso($grant['createdAt']),'revokedAt'=>$grant['revokedAt']!==null?self::iso($grant['revokedAt']):null,
            'lastUsedAt'=>isset($grant['lastUsedAt'])?self::iso($grant['lastUsedAt']):null,'active'=>$status==='ACTIVE','status'=>$status,'codeHint'=>$grant['codeHint']];
    }
    private static function summaryFromState(array $state,string $owner): array
    {
        $rows=array_values(array_filter($state['accountingGrants']??[],fn($g)=>$g['ownerUsername']===$owner&&$g['ledgerId']===self::LEDGER));
        usort($rows,fn($a,$b)=>($b['createdAt']<=>$a['createdAt'])?:strcmp($b['id'],$a['id']));
        return ['availableAdmins'=>[],'outgoing'=>array_map(fn($g)=>self::publicGrant($g,time()),$rows),'incoming'=>[]];
    }
    public function summary(string $owner): array {return self::summaryFromState($this->store->read(),$owner);}

    public function create(string $owner,array $input): array
    {
        $scopes=$input['scopes']??null;
        if(!is_array($scopes)||!array_is_list($scopes)||count($scopes)<1||count($scopes)>3)throw new \InvalidArgumentException('至少选择一项查账范围');
        foreach($scopes as $scope)if(!is_string($scope)||!in_array($scope,self::SCOPES,true))throw new \InvalidArgumentException('查账范围无效');
        if(count(array_unique($scopes))!==count($scopes))throw new \InvalidArgumentException('查账范围不能重复');
        $scopes=array_values(array_intersect(self::SCOPES,$scopes));
        $starts=self::timestamp($input['startsAt']??null,'生效时间');$expires=self::timestamp($input['expiresAt']??null,'截止时间');
        if($expires<=$starts||$expires<=time())throw new \InvalidArgumentException('截止时间必须晚于生效时间和当前时间');
        $result=[];
        $this->store->update(function(array $state)use($owner,$scopes,$starts,$expires,&$result){
            // Sixteen random base32 characters carry 80 bits; separators match the observed 19-character UI limit.
            do {
                $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$raw='';for($i=0;$i<16;$i++)$raw.=$alphabet[random_int(0,31)];
                $code=implode('-',str_split($raw,4));$hash=hash('sha256',$code);
            } while(array_filter($state['accountingGrants']??[],fn($g)=>hash_equals($g['codeHash'],$hash)));
            $id='grant_'.bin2hex(random_bytes(16));$now=time();
            $grant=['id'=>$id,'ledgerId'=>self::LEDGER,'ownerUsername'=>$owner,'ownerDisplayName'=>$owner,'scopes'=>$scopes,
                'codeHash'=>$hash,'codeHint'=>'****-****-****-'.substr($raw,-4),'startsAt'=>$starts,'expiresAt'=>$expires,'createdAt'=>$now,'revokedAt'=>null];
            $state['accountingGrants'][$id]=$grant;
            $state['adminAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actor'=>$owner,'action'=>'ACCOUNTING_GRANT_CREATED','entityId'=>$id,'scopes'=>$scopes,'createdAt'=>self::iso($now)];
            $result=['summary'=>self::summaryFromState($state,$owner),'accessCode'=>$code,'grant'=>self::publicGrant($grant,$now)];return $state;
        });
        return $result;
    }

    public function revoke(string $owner,string $id): array
    {
        $result=[];
        $this->store->update(function(array $s)use($owner,$id,&$result){
            $grant=$s['accountingGrants'][$id]??null;
            if(!$grant||$grant['ownerUsername']!==$owner||$grant['ledgerId']!==self::LEDGER)throw new \DomainException('授权不存在',404);
            if($grant['revokedAt']===null){
                $s['accountingGrants'][$id]['revokedAt']=time();
                $s['adminAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actor'=>$owner,'action'=>'ACCOUNTING_GRANT_REVOKED','entityId'=>$id,'createdAt'=>self::iso(time())];
            }
            foreach($s['accountingSessions']??[] as $key=>$session)if(($session['grantId']??null)===$id)unset($s['accountingSessions'][$key]);
            $result=self::summaryFromState($s,$owner);return $s;
        });
        return $result;
    }

    private static function failure(int $status,string $code,string $message,array $headers=[]): array {return compact('status','code','message','headers')+['data'=>null];}
    private static function sessionFromState(array $s,string $token): ?array
    {
        if($token==='')return null;
        $row=$s['accountingSessions'][self::key($token)]??null;$now=time();
        if(!$row||$row['expiresAt']<=$now)return null;
        if(isset($row['grantId'])){
            $grant=$s['accountingGrants'][$row['grantId']]??null;
            if(!$grant||$grant['ledgerId']!==self::LEDGER||self::status($grant,$now)!=='ACTIVE')return null;
            $result=self::publicGrant($grant,$now);
            $result['grantId']=$grant['id'];unset($result['id'],$result['codeHint']);
            $result['scopes']=array_values(array_intersect($grant['scopes'],$row['scopes']));
        }elseif(isset($row['demoCodeHash'])){
            $demo=(string)getenv('ACCOUNTING_DEMO_CODE');
            if($demo===''||!hash_equals(hash('sha256',strtoupper($demo)),$row['demoCodeHash']))return null;
            $result=['grantId'=>null,'ownerUsername'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','ownerDisplayName'=>'演示账本',
                'scopes'=>array_values(array_intersect(self::SCOPES,$row['scopes'])),'startsAt'=>self::iso($row['createdAt']),'expiresAt'=>self::iso($row['expiresAt']),'demo'=>true];
        }else return null;
        $result['sessionExpiresAt']=self::iso($row['expiresAt']);$result['expiresIn']=$row['expiresAt']-$now;return $result;
    }
    public function session(string $token): ?array {return self::sessionFromState($this->store->read(),$token);}

    public function login(array $input,string $ip,string $oldToken=''): array
    {
        $value=$input['accessCode']??'';
        if(!is_string($value)||strlen($value)>32)return self::failure(422,'VALIDATION','授权码格式无效');
        $code=strtoupper(trim($value));$codeHash=hash('sha256',$code);$result=[];
        $this->store->update(function(array $s)use($code,$codeHash,$ip,$oldToken,&$result){
            $now=time();$attemptKey=hash('sha256',$ip);
            foreach($s['accountingAttempts']??[] as $key=>$a)if($a['resetAt']<=$now)unset($s['accountingAttempts'][$key]);
            $attempt=$s['accountingAttempts'][$attemptKey]??['count'=>0,'resetAt'=>$now+300];
            if($attempt['count']>=6){$result=self::failure(429,'ACCOUNTING_RATE_LIMITED','验证次数过多，请稍后重试',['Retry-After'=>(string)max(1,$attempt['resetAt']-$now)]);return $s;}
            $grant=null;
            if(preg_match('/^[A-Z0-9-]{1,19}$/D',$code))foreach($s['accountingGrants']??[] as $g)if(hash_equals($g['codeHash'],$codeHash)&&$g['ledgerId']===self::LEDGER&&self::status($g,$now)==='ACTIVE'){$grant=$g;break;}
            $demo=(string)getenv('ACCOUNTING_DEMO_CODE');$isDemo=$demo!==''&&hash_equals(strtoupper($demo),$code);
            if(!$grant&&!$isDemo){$attempt['count']++;$s['accountingAttempts'][$attemptKey]=$attempt;$result=self::failure(403,'ACCOUNTING_INVALID','授权码无效、未生效或已失效');return $s;}
            unset($s['accountingAttempts'][$attemptKey]);
            if($oldToken!=='')unset($s['accountingSessions'][self::key($oldToken)],$s['accountingSessions'][$oldToken]);
            foreach($s['accountingSessions']??[] as $key=>$row)if(($row['expiresAt']??0)<=$now)unset($s['accountingSessions'][$key]);
            $token=bin2hex(random_bytes(32));
            $row=['createdAt'=>$now,'expiresAt'=>min($now+3600,$grant['expiresAt']??PHP_INT_MAX),'scopes'=>$grant['scopes']??self::SCOPES];
            if($grant){$row['grantId']=$grant['id'];$s['accountingGrants'][$grant['id']]['lastUsedAt']=$now;}
            else $row['demoCodeHash']=$codeHash;
            $s['accountingSessions'][self::key($token)]=$row;
            $result=['status'=>200,'data'=>self::sessionFromState($s,$token),'headers'=>['Set-Cookie'=>AuthService::cookie('dfh_ledger',$token)]];return $s;
        });
        return $result;
    }
    public function logout(string $token): array
    {
        $this->store->update(function(array $s)use($token){unset($s['accountingSessions'][self::key($token)],$s['accountingSessions'][$token]);return $s;});
        return ['status'=>200,'data'=>['loggedOut'=>true],'headers'=>['Set-Cookie'=>AuthService::cookie('dfh_ledger','',0)]];
    }
}
