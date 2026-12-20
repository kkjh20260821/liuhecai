<?php
namespace app\support;

final class AdminRoleService
{
    public const PERMISSIONS=['ADMIN_OVERVIEW','ADMIN_DATA_CENTER','ADMIN_MEMBERS','ADMIN_INVITES','ADMIN_PLANS','ADMIN_PAYMENTS','ADMIN_ISSUES','ADMIN_AUDIT',
        'BUSINESS_DATA_CENTER','BUSINESS_SALESPERSONS','BUSINESS_ORDER_REVIEW','BUSINESS_ISSUES','BUSINESS_ACCOUNT','BUSINESS_INVITES','BUSINESS_DOWNLOAD'];
    public function __construct(private JsonStore $store) {}
    public static function actor(array $state,string $token): array
    {
        $actor=AdminAuthService::session($state,$token);
        if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AccountException('FORBIDDEN','仅超级管理员可管理角色',403);
        return $actor;
    }
    public function authorize(string $token): array {return self::actor($this->store->read(),$token);}
    private static function dto(array $state,array $row): array
    {
        return ['userId'=>$row['id'],'username'=>$row['login'],'displayName'=>$row['displayName']??$row['login'],
            'status'=>$row['status']??'ENABLED','permissions'=>$row['permissions'],'lastLoginAt'=>$row['lastLoginAt']??null,
            'revision'=>$row['revision']??1,'domainRevision'=>(int)($state['adminDomainVersions'][$row['id']]??0),'domainBinding'=>AdminDomainService::publicBinding($state['adminDomains'][$row['id']]??null)];
    }
    public function listing(string $token): array
    {
        $state=$this->store->read();self::actor($state,$token);$rows=[];
        foreach($state['adminCredentials']??[] as $row)if(in_array('ADMIN',$row['roles'],true)&&!in_array('SUPER_ADMIN',$row['roles'],true))$rows[]=self::dto($state,$row);
        usort($rows,fn($a,$b)=>strcmp($a['username'],$b['username']));return $rows;
    }
    public static function target(array $state,string $id): array
    {
        foreach($state['adminCredentials']??[] as $row)if($row['id']===$id){
            if(in_array('SUPER_ADMIN',$row['roles'],true)||!in_array('ADMIN',$row['roles'],true))throw new AccountException('ADMIN_PROTECTED','超级管理员不允许从角色管理修改',403);
            return $row;
        }
        throw new AccountException('ADMIN_NOT_FOUND','管理员不存在',404);
    }
    private static function text(mixed $value,string $label,int $max): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||trim($value)===''||mb_strlen(trim($value))>$max||preg_match('/[\x00-\x1f\x7f]/u',$value))throw new \InvalidArgumentException($label.'无效');
        return trim($value);
    }
    public static function password(mixed $value): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||strlen(mb_convert_encoding($value,'UTF-16LE','UTF-8'))<16||strlen($value)>72||str_contains($value,"\0"))throw new \InvalidArgumentException('密码须至少8位且不超过72字节');
        return $value;
    }
    private static function permissions(mixed $value): array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>count(self::PERMISSIONS))throw new \InvalidArgumentException('页面权限无效');
        foreach($value as $p)if(!is_string($p)||!in_array($p,self::PERMISSIONS,true))throw new \InvalidArgumentException('未知页面权限');
        if(count(array_unique($value))!==count($value))throw new \InvalidArgumentException('页面权限重复');
        return array_values(array_intersect(self::PERMISSIONS,$value));
    }
    public function mutate(string $token,?string $id,string $operation,array $input,string $requestKey,string $ip): array
    {
        $this->authorize($token);
        if(!in_array($operation,['create','update','password'],true))throw new \InvalidArgumentException('角色操作无效');
        if(!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestKey))throw new \InvalidArgumentException('缺少或无效的 Idempotency-Key');
        $allowed=match($operation){'create'=>['username','displayName','password','permissions'],'update'=>['displayName','status','permissions','expectedRevision'],'password'=>['newPassword','expectedRevision']};
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('角色请求包含未知字段');
        $payload=[];
        if($operation==='create'){
            $payload['username']=self::text($input['username']??null,'登录账号',32);
            if(!preg_match('/^[A-Za-z0-9_.-]{3,32}$/D',$payload['username']))throw new \InvalidArgumentException('账号须为3至32位字母、数字、下划线、点或横线');
            $payload['password']=self::password($input['password']??null);
        }
        if($operation!=='password'){$payload['displayName']=self::text($input['displayName']??null,'管理员姓名',64);$payload['permissions']=self::permissions($input['permissions']??null);}
        if($operation==='update'){if(!in_array($input['status']??null,['ENABLED','DISABLED'],true))throw new \InvalidArgumentException('账号状态无效');$payload['status']=$input['status'];}
        if($operation==='password')$payload['newPassword']=self::password($input['newPassword']??null);
        if(array_key_exists('expectedRevision',$input)){
            if(!is_int($input['expectedRevision'])||$input['expectedRevision']<1)throw new \InvalidArgumentException('记录版本无效');$payload['expectedRevision']=$input['expectedRevision'];
        }
        $digest=hash('sha256',json_encode([$id,$operation,$payload],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function($state)use($token,$id,$operation,$payload,$requestKey,$digest,$ip,&$result){
            $actor=self::actor($state,$token);$receiptKey=hash('sha256',$actor['login'].'|'.$requestKey);$receipt=$state['adminRoleReceipts'][$receiptKey]??null;
            if($receipt){if(!password_verify($digest,$receipt['fingerprint']))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=$receipt['result'];return $state;}
            $now=gmdate(DATE_ATOM);$before=null;$changed=true;
            if($operation==='create'){
                foreach($state['adminCredentials']??[] as $candidate)if(strcasecmp($candidate['login'],$payload['username'])===0)throw new AccountException('ADMIN_EXISTS','登录账号已存在',409);
                foreach(AccountDirectory::all($state) as $candidate)if(strcasecmp($candidate['login'],$payload['username'])===0)throw new AccountException('ADMIN_EXISTS','登录账号已存在',409);
                $newId='admin_'.bin2hex(random_bytes(12));$hash=password_hash($payload['password'],PASSWORD_BCRYPT);
                $row=['id'=>$newId,'login'=>$payload['username'],'displayName'=>$payload['displayName'],'roles'=>['ADMIN'],'permissions'=>$payload['permissions'],
                    'status'=>'ENABLED','passwordHash'=>$hash,'version'=>1,'revision'=>1,'createdAt'=>$now,'updatedAt'=>$now,'lastLoginAt'=>null,'businessAccountId'=>$newId];
                $business=['id'=>$newId,'login'=>$row['login'],'displayName'=>$row['displayName'],'passwordHash'=>$hash,'version'=>1,'revision'=>1,'status'=>'ACTIVE',
                    'parentId'=>null,'depth'=>0,'roles'=>['ADMIN'],'permissions'=>array_values(array_unique(array_merge($row['permissions'],AccountDirectory::PERMISSIONS))),
                    'membershipStatus'=>'DEMO','expiresAt'=>null,'rewardRate'=>0,'createdAt'=>$now,'adminCredentialId'=>$newId];
                AccountDirectory::save($state,$business);
            }else{
                $row=self::target($state,(string)$id);$before=$row;
                if(isset($payload['expectedRevision'])&&$payload['expectedRevision']!==($row['revision']??1))throw new AccountException('ADMIN_CHANGED','管理员配置已变化，请重新读取',409);
                if($operation==='password'){$row['passwordHash']=password_hash($payload['newPassword'],PASSWORD_BCRYPT);$row['passwordChangedAt']=$now;}
                else{foreach(['displayName','status','permissions'] as $field)$row[$field]=$payload[$field];$changed=$row!==$before;}
                if($changed){$row['version']++;$row['revision']=($row['revision']??1)+1;$row['updatedAt']=$now;AdminIdentity::syncBusiness($state,$row);AdminIdentity::revoke($state,$row);}
            }
            $state['adminCredentials'][hash('sha256',$row['login'])]=$row;
            if($changed){
                $fields=['displayName','status','permissions','revision'];$projection=fn($r)=>$r?array_intersect_key($r,array_flip($fields)):null;
                $state['adminAudit'][]=['id'=>'role_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'entityId'=>$row['id'],
                    'action'=>match($operation){'create'=>'ADMIN_CREATED','update'=>'ADMIN_PERMISSION_CHANGED','password'=>'ADMIN_PASSWORD_RESET'},
                    'before'=>$projection($before),'after'=>$projection($row),'createdAt'=>$now,'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];
                if($this->store instanceof MySqlStore&&$this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
            }
            $result=self::dto($state,$row);$state['adminRoleReceipts'][$receiptKey]=['fingerprint'=>password_hash($digest,PASSWORD_BCRYPT),'result'=>$result,'createdAt'=>$now];
            return $state;
        });return $result;
    }
}
