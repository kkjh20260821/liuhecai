<?php
namespace app\support;

/** Administrator-owned trial invitations. Every mutation revalidates its actor under the root lock. */
final class AdminInviteService
{
    public function __construct(private JsonStore $store) {}
    private static function actor(array $state,string $token): array
    {
        $actor=AdminAuthService::session($state,$token);
        if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        $super=in_array('SUPER_ADMIN',$actor['roles']??[],true);
        if(!$super&&(!in_array('ADMIN',$actor['roles']??[],true)||!in_array('ADMIN_INVITES',$actor['permissions']??[],true)))throw new AccountException('FORBIDDEN','当前管理员没有邀请代理权限',403);
        return $actor+['_super'=>$super];
    }
    public function authorize(string $token): array {return self::actor($this->store->read(),$token);}
    private static function owner(array $state,array $actor): array
    {
        if(!$actor['_super']){
            $id=$actor['businessAccountId']??null;$row=is_string($id)?AccountDirectory::find($state,$id):null;
            if(!$row||($row['adminCredentialId']??null)!==$actor['id']||($row['status']??'')!=='ACTIVE')throw new AccountException('FORBIDDEN','管理员未配置可用的邀请组织',403);
            return $row;
        }
        // A disabled internal parent never shares a password or business session with the super administrator.
        $id='invite_owner_'.substr(hash('sha256',$actor['id']),0,24);$row=AccountDirectory::find($state,$id);
        if($row){if(!($row['internalAdminOwner']??false)||($row['adminCredentialId']??null)!==$actor['id'])throw new \RuntimeException('管理员邀请归属损坏');return $row;}
        return ['id'=>$id,'login'=>$id.'@internal.invalid','displayName'=>$actor['displayName']??$actor['login'],'passwordHash'=>'$internal$'.hash('sha256',$id),
            'parentId'=>null,'depth'=>0,'status'=>'DISABLED','roles'=>['ADMIN'],'permissions'=>[],'version'=>1,'revision'=>1,
            'membershipStatus'=>'DEMO','expiresAt'=>null,'rewardRate'=>100,'internalAdminOwner'=>true,'adminCredentialId'=>$actor['id']];
    }
    private static function children(array $state,string $owner): array
    {return array_values(array_filter(AccountDirectory::all($state),fn($row)=>($row['parentId']??null)===$owner&&($row['status']??'ACTIVE')!=='DELETED'&&!isset($row['adminCredentialId'])));}
    private static function trial(array $row): bool {return ($row['planCode']??(($row['membershipStatus']??'')==='TRIAL'?'TRIAL':''))==='TRIAL';}
    private static function text(mixed $value,string $label,int $max,bool $empty=false): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0"))throw new \InvalidArgumentException($label.'格式无效');
        $value=trim($value);if((!$empty&&$value==='')||mb_strlen($value)>$max)throw new \InvalidArgumentException($label.'长度无效');return $value;
    }
    private static function rate(mixed $value): float
    {
        if((!is_string($value)&&!is_int($value)&&!is_float($value))||!preg_match('/^(?:0|[1-9]\d{0,2})(?:\.\d{1,2})?$/D',(string)$value)||(float)$value>100)throw new \InvalidArgumentException('返利比例须为0至100，最多两位小数');return (float)$value;
    }
    private static function limit(array $owner): int
    {
        $configured=getenv('ADMIN_TRIAL_INVITE_LIMIT');
        $value=$owner['adminTrialInviteLimit']??(($configured===false||$configured==='')?5:$configured);
        if((!is_int($value)&&!is_string($value))||!preg_match('/^\d{1,4}$/D',(string)$value)||(int)$value>1000)throw new \RuntimeException('管理员试用名额配置无效');return (int)$value;
    }
    private static function catalog(array $state): array
    {
        $catalog=(new MembershipCatalog())->read($state);$trial=null;
        foreach($catalog['plans'] as $plan)if($plan['planCode']==='TRIAL'&&$plan['active']){$trial=$plan;break;}
        if($trial&&$trial['price']!=='0.00')throw new AccountException('TRIAL_PLAN_INVALID','试用套餐必须免费',409);
        return [$catalog,$trial];
    }
    private static function dto(array $row): array
    {
        $trial=self::trial($row);
        return ['id'=>$row['id'],'account'=>$row['login'],'displayName'=>$row['displayName'],'version'=>$row['planCode']??($trial?'TRIAL':'LEGACY'),'planName'=>$row['planName']??($trial?'试用套餐':'历史套餐'),
            'status'=>AccountDirectory::expired($row)?'EXPIRED':($trial?'TRIAL':'PAID'),'accountStatus'=>$row['status']??'ACTIVE',
            'rewardRate'=>(float)($row['rewardRate']??0),'remark'=>$row['remark']??'','invitedAt'=>$row['invitedAt']??$row['createdAt']??null,
            'expiresAt'=>$row['expiresAt']??null,'revision'=>(int)($row['revision']??1)];
    }
    public function listing(string $token,array $query=[]): array
    {
        if(array_diff(array_keys($query),['keyword']))throw new \InvalidArgumentException('邀请列表只接受keyword查询');
        $keyword=mb_strtolower(self::text($query['keyword']??'','关键词',120,true));$state=$this->store->read();$actor=self::actor($state,$token);$owner=self::owner($state,$actor);[$catalog,$trial]=self::catalog($state);
        $children=self::children($state,$owner['id']);$used=count(array_filter($children,[self::class,'trial']));$limit=self::limit($owner);
        usort($children,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??'')?:strcmp($a['id'],$b['id']));
        $rows=array_filter($children,fn($row)=>$keyword===''||str_contains(mb_strtolower($row['login'].' '.$row['displayName'].' '.($row['remark']??'')),$keyword));
        return ['invitedCount'=>count($children),'trialCount'=>count(array_filter($children,fn($row)=>self::trial($row)&&!AccountDirectory::expired($row))),
            'inviteLimit'=>$limit,'usedInviteCount'=>$used,'remainingInviteCount'=>max(0,$limit-$used),
            'canCreateTrialAccount'=>(bool)($owner['adminTrialCreationEnabled']??true)&&!AccountDirectory::expired($owner)&&$trial!==null,
            'currentRewardRate'=>self::rate($owner['rewardRate']??0),'walletAmount'=>number_format(((int)($state['walletBalances'][$owner['id']]??0))/100,2,'.',''),
            'availablePermissions'=>$trial['permissions']??[],'ownAccount'=>['account'=>$actor['login'],'displayName'=>$actor['displayName']??$actor['login']],
            'invites'=>array_values(array_map([self::class,'dto'],$rows)),'catalogVersion'=>$catalog['catalogVersion'],'trialPlan'=>$trial];
    }
    private static function exists(array $state,string $login): bool
    {
        foreach(array_merge(array_values(AccountDirectory::all($state)),array_values($state['adminCredentials']??[]))as$row)if(strcasecmp($row['login'],$login)===0)return true;
        foreach($state['inviteDrafts']??[]as$row)if(($row['account']??null)===$login&&!($row['consumedAt']??null)&&strtotime($row['expiresAt'])>time())return true;
        return false;
    }
    public function generated(string $token): array
    {
        $state=$this->store->read();$actor=self::actor($state,$token);self::owner($state,$actor);
        for($i=0;$i<8;$i++){$account='cc'.random_int(1000000000,9999999999).'@qq.com';if(!self::exists($state,$account))return ['account'=>$account];}
        throw new AccountException('ACCOUNT_GENERATION_BUSY','暂时无法生成账号，请重新尝试',503);
    }
    private static function audit(array &$state,array $actor,array $owner,array $target,string $action,string $ip,string $id): void
    {
        $at=gmdate(DATE_ATOM);$summary=$action==='MEMBER_INVITED'?'创建试用代理；套餐：TRIAL；返利：'.number_format((float)$target['rewardRate'],2,'.','').'%':'删除临时代理；恢复1个试用名额';
        $event=['id'=>$id,'actorId'=>$actor['id'],'ownerId'=>$owner['id'],'targetId'=>$target['id'],'createdAt'=>$at,
            'operatorAccount'=>$actor['login'],'operatorDisplayName'=>$actor['displayName']??$actor['login'],'actionCode'=>$action,
            'targetAccount'=>$target['login'],'targetDisplayName'=>$target['displayName'],'summary'=>$summary,'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];
        $state['adminInviteOperations'][]=$event;
        $state['adminAudit'][]=['id'=>$id,'actor'=>$actor['login'],'accountId'=>$target['id'],'action'=>$action,'createdAt'=>$at,'ipAddress'=>$event['ipAddress']];
    }
    public function mutate(string $token,?string $id,string $action,array $input,string $key,string $ip): array
    {
        $this->authorize($token);
        if(!in_array($action,['create','remark','delete'],true))throw new \InvalidArgumentException('邀请操作无效');
        if(!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$key))throw new \InvalidArgumentException('缺少或无效的Idempotency-Key');
        $allowed=$action==='create'?['account','name','password','confirmPassword','rewardRate','planCode','catalogVersion','planRevision']:($action==='remark'?['remark','expectedRevision']:['expectedRevision']);
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('邀请请求包含未知字段');
        if($action==='create'){
            $input['account']=self::text($input['account']??null,'账号',32);if(!preg_match('/^cc\d{3,20}@qq\.com$/D',$input['account']))throw new \InvalidArgumentException('账号主体必须是3至20位数字');
            $input['name']=self::text($input['name']??null,'代理名称',64);$password=$input['password']??null;
            if(!is_string($password)||!mb_check_encoding($password,'UTF-8')||mb_strlen($password)<8||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('登录密码至少8位且不超过72字节');
            if(($input['confirmPassword']??null)!==$password)throw new \InvalidArgumentException('两次密码不一致');unset($input['confirmPassword']);
            $input['rewardRate']=self::rate($input['rewardRate']??null);if(($input['planCode']??null)!=='TRIAL')throw new \InvalidArgumentException('后台邀请只能创建固定试用套餐');
            if(!is_string($input['catalogVersion']??null)||!is_int($input['planRevision']??null))throw new \InvalidArgumentException('缺少套餐目录版本，请刷新');
        }else{
            if(!is_int($input['expectedRevision']??null)||$input['expectedRevision']<1)throw new \InvalidArgumentException('缺少记录版本，请刷新');
            if($action==='remark')$input['remark']=self::text($input['remark']??null,'备注',500,true);
        }
        ksort($input);$digest=hash('sha256',json_encode([$action,$id,$input],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function($state)use($token,$id,$action,$input,$key,$ip,$digest,&$result){
            $actor=self::actor($state,$token);$owner=self::owner($state,$actor);$receiptKey=hash('sha256',$actor['id'].'|'.$key);$receipt=$state['adminInviteReceipts'][$receiptKey]??null;
            if($receipt){if(!password_verify($digest,$receipt['fingerprint']))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=$receipt['result'];return $state;}
            $at=gmdate(DATE_ATOM);$snapshot=null;$binding=null;$changed=true;
            if($action==='create'){
                [$catalog,$plan]=self::catalog($state);if(!$plan||!($owner['adminTrialCreationEnabled']??true)||AccountDirectory::expired($owner))throw new AccountException('TRIAL_CREATION_DISABLED','当前账号暂不支持创建试用账户',403);
                if($catalog['catalogVersion']!==$input['catalogVersion']||$plan['revision']!==$input['planRevision'])throw new AccountException('CATALOG_CHANGED','套餐配置已变化，请重新读取后确认',409);
                if(count(array_filter(self::children($state,$owner['id']),[self::class,'trial']))>=self::limit($owner))throw new AccountException('INVITE_LIMIT_REACHED','当前试用名额已用满',409);
                if($input['rewardRate']>self::rate($owner['rewardRate']??0))throw new \InvalidArgumentException('返利比例超过当前可分配上限');
                if(self::exists($state,$input['account']))throw new AccountException('INVITE_ACCOUNT_EXISTS','登录账号已被使用或预留',409);
                if(!AccountDirectory::find($state,$owner['id'])){$owner['createdAt']=$at;AccountDirectory::save($state,$owner);}
                $targetId='account_'.bin2hex(random_bytes(12));$eventId='invite_'.bin2hex(random_bytes(12));$snapshot=MembershipPurchaseService::snapshot($plan,$catalog);$bindingId='binding_'.bin2hex(random_bytes(12));
                $expiry=gmdate(DATE_ATOM,time()+$plan['durationDays']*86400);
                $target=['id'=>$targetId,'login'=>$input['account'],'displayName'=>$input['name'],'passwordHash'=>password_hash($input['password'],PASSWORD_BCRYPT),
                    'parentId'=>$owner['id'],'depth'=>($owner['depth']??0)+1,'status'=>'ACTIVE','roles'=>['BOSS'],'permissions'=>$plan['permissions'],
                    'version'=>1,'revision'=>1,'membershipRevision'=>1,'membershipStatus'=>'TRIAL','planCode'=>'TRIAL','planName'=>$plan['planName'],
                    'expiresAt'=>$expiry,'createdAt'=>$at,'invitedAt'=>$at,'rewardRate'=>$input['rewardRate'],'remark'=>'','activeMembershipBindingId'=>$bindingId];
                $binding=['bindingId'=>$bindingId,'accountId'=>$targetId,'sourceType'=>'INVITE_REGISTRATION','sourceId'=>$eventId,'planSnapshotId'=>$snapshot['snapshotId'],
                    'quotedAt'=>$at,'effectiveAt'=>$at,'expiryAtAtCommit'=>$expiry,'membershipRevision'=>1,'createdAt'=>$at];
                $state['membershipPlanSnapshots'][$snapshot['snapshotId']]??=$snapshot;$state['membershipBindings'][$bindingId]=$binding;
                AccountDirectory::save($state,$target);self::audit($state,$actor,$owner,$target,'MEMBER_INVITED',$ip,$eventId);
            }else{
                $target=AccountDirectory::find($state,(string)$id);
                if(!$target||isset($target['adminCredentialId'])||($target['parentId']??null)!==$owner['id']||($target['status']??'')==='DELETED')throw new AccountException('INVITE_NOT_FOUND','直属代理不存在',404);
                if(($target['revision']??1)!==$input['expectedRevision'])throw new AccountException('ACCOUNT_CHANGED','代理资料已变化，请重新读取',409);
                if($action==='remark'){
                    $changed=($target['remark']??'')!==$input['remark'];$target['remark']=$input['remark'];
                    if($changed)$state['adminAudit'][]=['id'=>'invite_remark_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'accountId'=>$target['id'],'action'=>'ADMIN_INVITE_REMARK_CHANGED','createdAt'=>$at,'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];
                }else{
                    if(!self::trial($target))throw new AccountException('TRIAL_REQUIRED','仅可删除临时代理',409);
                    if(self::children($state,$target['id']))throw new AccountException('ACCOUNT_HAS_CHILDREN','该代理仍有下级，请先处理下级',409);
                    if((int)($state['walletBalances'][$target['id']]??0)!==0||(int)($state['rewardBalances'][$target['id']]??0)!==0)throw new AccountException('ACCOUNT_HAS_FUNDS','该代理仍有资金，请先处理余额',409);
                    $target['status']='DELETED';$target['deletedAt']=$at;$target['version']++;AccountDirectory::revoke($state,$target);
                    self::audit($state,$actor,$owner,$target,'TEMPORARY_MEMBER_DELETED',$ip,'invite_'.bin2hex(random_bytes(12)));
                }
                if($changed){$target['revision']=($target['revision']??1)+1;AccountDirectory::save($state,$target);}
            }
            if($this->store instanceof MySqlStore&&$changed){
                if($snapshot)(new MembershipPurchaseRepository($this->store))->mirrorFreeInvitation($state,$snapshot,$binding);
                elseif($this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
            }
            $result=self::dto($target);$state['adminInviteReceipts'][$receiptKey]=['fingerprint'=>password_hash($digest,PASSWORD_BCRYPT),'result'=>$result,'createdAt'=>$at];return $state;
        });return $result;
    }
    public function operations(string $token,array $query=[]): array
    {
        $keys=['startDate','endDate','actionCode','operatorKeyword','targetKeyword','detailsKeyword','ipAddress','page','pageSize'];if(array_diff(array_keys($query),$keys))throw new \InvalidArgumentException('邀请记录查询包含未知参数');
        $state=$this->store->read();$actor=self::actor($state,$token);$owner=self::owner($state,$actor);$q=[];
        foreach(array_slice($keys,0,7)as$key)$q[$key]=self::text($query[$key]??'','查询字段',200,true);
        foreach(['startDate','endDate']as$key)if($q[$key]!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$q[$key])||!checkdate((int)substr($q[$key],5,2),(int)substr($q[$key],8,2),(int)substr($q[$key],0,4))))throw new \InvalidArgumentException('操作记录日期无效');
        if($q['startDate']!==''&&$q['endDate']!==''&&$q['startDate']>$q['endDate'])throw new \InvalidArgumentException('结束日期不能早于开始日期');
        if(!in_array($q['actionCode'],['','MEMBER_INVITED','TEMPORARY_MEMBER_DELETED'],true))throw new \InvalidArgumentException('操作类型无效');
        if($q['ipAddress']!==''&&!filter_var($q['ipAddress'],FILTER_VALIDATE_IP))throw new \InvalidArgumentException('来源IP格式无效');
        $page=$query['page']??1;$size=$query['pageSize']??20;
        if((!is_int($page)&&!is_string($page))||!preg_match('/^[1-9]\d{0,5}$/D',(string)$page)||(!is_int($size)&&!is_string($size))||!in_array((string)$size,['20','50','100'],true))throw new \InvalidArgumentException('分页参数无效');
        $rows=[];$tz=new \DateTimeZone('Asia/Shanghai');
        foreach($state['adminInviteOperations']??[]as$row){
            if(!$actor['_super']&&(($row['actorId']??null)!==$actor['id']||($row['ownerId']??null)!==$owner['id']))continue;
            $day=(new \DateTimeImmutable($row['createdAt']))->setTimezone($tz)->format('Y-m-d');
            if(($q['startDate']!==''&&$day<$q['startDate'])||($q['endDate']!==''&&$day>$q['endDate'])||($q['actionCode']!==''&&$row['actionCode']!==$q['actionCode'])||($q['ipAddress']!==''&&($row['ipAddress']??'')!==$q['ipAddress']))continue;
            foreach(['operatorKeyword'=>($row['operatorAccount'].' '.$row['operatorDisplayName']),'targetKeyword'=>($row['targetAccount'].' '.$row['targetDisplayName']),'detailsKeyword'=>$row['summary']]as$key=>$haystack)if($q[$key]!==''&&mb_stripos($haystack,$q[$key])===false)continue 2;
            $rows[]=array_intersect_key($row,array_flip(['id','createdAt','operatorAccount','operatorDisplayName','actionCode','targetAccount','targetDisplayName','summary','ipAddress']));
        }
        usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strcmp($b['id'],$a['id']));$total=count($rows);$page=min((int)$page,max(1,(int)ceil($total/(int)$size)));
        return ['items'=>array_slice($rows,($page-1)*(int)$size,(int)$size),'total'=>$total,'page'=>$page,'pageSize'=>(int)$size];
    }
}
