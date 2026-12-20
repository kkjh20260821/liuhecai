<?php
namespace app\support;

/** Trial registration and organization changes commit with identities and receipts. */
final class InvitationService
{
    public function __construct(private JsonStore $store) {}
    private static function config(string $name,int $default,int $max): int
    {
        $raw=getenv($name);if($raw===false||$raw==='')return $default;
        if(!preg_match('/^\d{1,5}$/D',$raw)||(int)$raw>$max)throw new \RuntimeException('Invalid '.$name);
        return (int)$raw;
    }
    private static function current(array $s,string $owner,bool $write=false): array
    {
        $row=AccountDirectory::find($s,$owner);
        if(!$row||($row['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('AUTH_REQUIRED','账号不存在或已停用',401);
        if($write)AccountDirectory::writable($row);
        return $row;
    }
    private static function children(array $s,string $owner): array
    {
        return array_values(array_filter(AccountDirectory::all($s),fn($r)=>($r['parentId']??null)===$owner&&($r['status']??'ACTIVE')!=='DELETED'));
    }
    private static function direct(array $s,string $owner,string $id): array
    {
        foreach(self::children($s,$owner) as $r)if($r['id']===$id)return $r;
        throw new AccountException('INVITE_NOT_FOUND','邀请账号不存在',404);
    }
    private static function limits(array $s,array $owner): array
    {
        $children=self::children($s,$owner['id']);$limit=self::config('DEMO_INVITE_LIMIT',5,1000);
        $used=count(array_filter($children,fn($r)=>($r['membershipStatus']??'')==='TRIAL'));
        $catalog=(new MembershipCatalog())->read($s);$registrationPlans=array_values(array_filter($catalog['plans'],fn($p)=>($p['planCode']??'')!=='TRIAL'&&($p['active']??false)));
        $trial=current(array_filter($catalog['plans'],fn($p)=>$p['planCode']==='TRIAL'));
        return ['invitedCount'=>count($children),'trialCount'=>count(array_filter($children,fn($r)=>$r['membershipStatus']==='TRIAL'&&!AccountDirectory::expired($r))),
            'inviteLimit'=>$limit,'usedInviteCount'=>$used,'remainingInviteCount'=>max(0,$limit-$used),
            'canCreateTrialAccount'=>($owner['depth']??0)<=self::config('DEMO_TRIAL_MAX_PARENT_DEPTH',1,10)&&!AccountDirectory::expired($owner),
            'walletAmount'=>number_format(((int)($s['walletBalances'][$owner['id']]??0))/100,2,'.',''),
            'demoBillingEnabled'=>getenv('BILLING_DEMO_MODE')==='true',
            'trialDays'=>$trial['durationDays'],'availableRate'=>$owner['rewardRate']??0,
            'paidRegistrationAvailable'=>count($registrationPlans)>0,'paidRegistrationMethod'=>'ACCOUNT_WALLET','registrationPlans'=>$registrationPlans];
    }
    private static function text(mixed $v,string $label,int $max,bool $empty=false): string
    {
        if(!is_string($v)||!mb_check_encoding($v,'UTF-8'))throw new \InvalidArgumentException($label.'格式无效');
        $v=trim($v);if((!$empty&&$v==='')||mb_strlen($v)>$max)throw new \InvalidArgumentException($label.'长度无效');return $v;
    }
    private static function rate(mixed $v,float $limit): float
    {
        if((!is_string($v)&&!is_int($v)&&!is_float($v))||!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D',(string)$v)||(float)$v>$limit)throw new \InvalidArgumentException('返利比例不能超过上级分配比例');
        return (float)$v;
    }
    private static function revision(array $row,array $input): void
    {
        if(!is_int($input['revision']??null)||$input['revision']!==($row['revision']??1))throw new AccountException('ACCOUNT_CHANGED','账号资料已变化，请刷新后重试');
    }
    private static function audit(array &$s,string $owner,string $id,string $action): void
    { $s['accountAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actorId'=>$owner,'accountId'=>$id,'action'=>$action,'createdAt'=>date(DATE_ATOM)]; }
    public function listing(string $owner,array $query=[]): array
    {
        $s=$this->store->read();$current=self::current($s,$owner);$rows=array_merge([$current],self::children($s,$owner));
        $keyword=mb_strtolower(self::text($query['keyword']??'','关键词',120,true));$filter=$query['status']??'all';
        if(!in_array($filter,['all','trial','paid','expired'],true))throw new \InvalidArgumentException('状态无效');
        $rows=array_map([AccountDirectory::class,'publicRow'],$rows);
        $counts=['all'=>count($rows),'trial'=>0,'paid'=>0,'expired'=>0];
        foreach($rows as $r){$type=match($r['membershipStatus']){'TRIAL'=>'trial','EXPIRED'=>'expired',default=>'paid'};$counts[$type]++;}
        $rows=array_values(array_filter($rows,function($r)use($keyword,$filter){
            $type=match($r['membershipStatus']){'TRIAL'=>'trial','EXPIRED'=>'expired',default=>'paid'};
            return ($keyword===''||str_contains(mb_strtolower($r['login'].' '.$r['displayName'].' '.($r['remark']??'')),$keyword))&&($filter==='all'||$filter===$type);
        }));
        $page=$query['page']??1;if(!is_scalar($page)||!preg_match('/^[1-9]\d{0,5}$/D',(string)$page))throw new \InvalidArgumentException('页码无效');
        $pages=max(1,(int)ceil(count($rows)/10));$page=min((int)$page,$pages);
        $limits=self::limits($s,$current);
        return ['summary'=>$limits+['catalogVersion'=>(new MembershipCatalog())->read($s)['catalogVersion']],'self'=>AccountDirectory::publicRow($current),'items'=>array_slice($rows,($page-1)*10,10),
            'total'=>count($rows),'page'=>$page,'pageSize'=>10,'pages'=>$pages,'counts'=>$counts];
    }
    /** Complete account-scoped read for client filtering; legacy queries keep listing(). */
    public function snapshot(string $owner): array
    {
        $state=$this->store->read();$current=self::current($state,$owner);
        $summary=self::limits($state,$current)+['catalogVersion'=>(new MembershipCatalog())->read($state)['catalogVersion']];
        $self=AccountDirectory::publicRow($current);$items=array_map([AccountDirectory::class,'publicRow'],array_merge([$current],self::children($state,$owner)));
        return ['complete'=>true,'summary'=>$summary,'self'=>$self,'items'=>$items,
            // Source client aliases; local DTOs remain authoritative for this rebuild.
            'ownAccount'=>$self,'invites'=>array_values(array_filter($items,fn($row)=>$row['id']!==$self['id'])),
            'availablePermissions'=>$current['permissions']??[],'currentRewardRate'=>(float)($self['rewardRate']??0),
            'invitedCount'=>$summary['invitedCount'],'trialCount'=>$summary['trialCount'],'inviteLimit'=>$summary['inviteLimit'],
            'usedInviteCount'=>$summary['usedInviteCount'],'remainingInviteCount'=>$summary['remainingInviteCount'],
            'canCreateTrialAccount'=>$summary['canCreateTrialAccount'],'walletAmount'=>$summary['walletAmount']];
    }
    /** Shared recharge picker: complete direct list without the rebate tree. */
    public function walletRecipients(string $owner): array
    {
        $state=$this->store->read();$current=self::current($state,$owner);
        return ['self'=>AccountDirectory::publicRow($current),'items'=>array_map([AccountDirectory::class,'publicRow'],self::children($state,$owner))];
    }
    public function draft(string $owner): array
    {
        $result=[];$this->store->update(function(array $s)use($owner,&$result){
            $current=self::current($s,$owner,true);$limits=self::limits($s,$current);
            if(!$limits['canCreateTrialAccount']&&!$limits['paidRegistrationAvailable'])throw new AccountException('PAID_REGISTRATION_UNAVAILABLE','当前层级需付费开通，支付功能尚未接入',501);
            if(!$limits['remainingInviteCount']&&!$limits['paidRegistrationAvailable'])throw new AccountException('INVITE_LIMIT_REACHED','试用名额已用满');
            foreach($s['inviteDrafts']??[] as $id=>$d){
                if(!$d['consumedAt']&&strtotime($d['expiresAt'])<=time()){unset($s['inviteDrafts'][$id]);continue;}
                if($d['ownerId']===$owner&&!$d['consumedAt']){$result=array_intersect_key($d,array_flip(['draftId','account','expiresAt']));return $s;}
            }
            $reserved=array_column($s['inviteDrafts']??[],'account');
            do{$login='cc'.random_int(1000000000,9999999999).'@qq.com';}while(AccountDirectory::byLogin($s,$login)||in_array($login,$reserved,true));
            $result=['draftId'=>'draft_'.bin2hex(random_bytes(16)),'account'=>$login,'expiresAt'=>date(DATE_ATOM,time()+600)];
            $s['inviteDrafts'][$result['draftId']]=$result+['ownerId'=>$owner,'consumedAt'=>null];return $s;
        });return $result;
    }
    public function register(string $owner,array $input): array
    {
        $name=self::text($input['name']??null,'代理名称',64);$draft=self::text($input['draftId']??null,'领取账号',100);
        $password=$input['password']??null;
        if(!is_string($password)||!mb_check_encoding($password,'UTF-8')||strlen($password)<8||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('密码须为 8–72 字节');
        if(($input['confirmPassword']??null)!==$password)throw new \InvalidArgumentException('两次密码不一致');
        if(($input['planCode']??'')!=='TRIAL')throw new AccountException('PAID_REGISTRATION_UNAVAILABLE','付费开通尚未接入，未扣款',501);
        $rate=self::rate($input['rewardRate']??0,100);$hash=hash('sha256',json_encode([$name,$rate,'TRIAL'],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function(array $s)use($owner,$draft,$password,$name,$rate,$hash,&$result){
            $current=self::current($s,$owner,true);$d=$s['inviteDrafts'][$draft]??null;
            if(!$d||$d['ownerId']!==$owner)throw new AccountException('INVITE_ACCOUNT_DRAFT_NOT_FOUND','请重新领取登录账号',404);
            if($d['consumedAt']){
                if(!hash_equals($d['requestHash'],$hash)||!password_verify($password,$d['passwordProof']))throw new AccountException('INVITE_ACCOUNT_DRAFT_REQUEST_MISMATCH','该账号已按其他内容注册，请核对列表');
                $result=AccountDirectory::publicRow(AccountDirectory::find($s,$d['accountId']));return $s;
            }
            if(strtotime($d['expiresAt'])<=time())throw new AccountException('INVITE_ACCOUNT_DRAFT_EXPIRED','登录账号领取已过期，请重新领取');
            $limits=self::limits($s,$current);
            if(!$limits['canCreateTrialAccount'])throw new AccountException('PAID_REGISTRATION_UNAVAILABLE','当前层级需付费开通，支付功能尚未接入',501);
            if(!$limits['remainingInviteCount'])throw new AccountException('INVITE_LIMIT_REACHED','试用名额已用满');
            self::rate($rate,(float)($current['rewardRate']??0));
            if(AccountDirectory::byLogin($s,$d['account']))throw new AccountException('INVITE_ACCOUNT_EXISTS','登录账号已被使用');
            $catalog=(new MembershipCatalog())->read($s);$plan=current(array_filter($catalog['plans'],fn($p)=>$p['planCode']==='TRIAL'));
            $snapshot=MembershipPurchaseService::snapshot($plan,$catalog);$bindingId='binding_'.bin2hex(random_bytes(12));$at=date(DATE_ATOM);
            $expiry=date(DATE_ATOM,time()+$plan['durationDays']*86400);
            $row=['id'=>'account_'.bin2hex(random_bytes(12)),'login'=>$d['account'],'displayName'=>$name,'passwordHash'=>password_hash($password,PASSWORD_BCRYPT),
                'parentId'=>$owner,'depth'=>($current['depth']??0)+1,'version'=>1,'revision'=>1,'status'=>'ACTIVE','roles'=>['BOSS'],
                'permissions'=>$plan['permissions'],'planCode'=>'TRIAL','planName'=>$plan['planName'],'membershipRevision'=>1,'activeMembershipBindingId'=>$bindingId,
                'membershipStatus'=>'TRIAL','expiresAt'=>$expiry,'rewardRate'=>$rate,'remark'=>'','createdAt'=>$at];
            $binding=['bindingId'=>$bindingId,'accountId'=>$row['id'],'sourceType'=>'INVITE_REGISTRATION','sourceId'=>$draft,
                'planSnapshotId'=>$snapshot['snapshotId'],'quotedAt'=>$at,'effectiveAt'=>$at,'expiryAtAtCommit'=>$expiry,'membershipRevision'=>1,'createdAt'=>$at];
            $s['membershipPlanSnapshots'][$snapshot['snapshotId']]??=$snapshot;$s['membershipBindings'][$bindingId]=$binding;
            AccountDirectory::save($s,$row);
            if($this->store instanceof MySqlStore)(new MembershipPurchaseRepository($this->store))->mirrorFreeInvitation($s,$snapshot,$binding);
            $s['inviteDrafts'][$draft]=$d+['accountId'=>$row['id'],'requestHash'=>$hash,'passwordProof'=>$row['passwordHash']];
            $s['inviteDrafts'][$draft]['consumedAt']=date(DATE_ATOM);
            self::audit($s,$owner,$row['id'],'TRIAL_REGISTERED');$result=AccountDirectory::publicRow($row);return $s;
        });return $result;
    }
    public function change(string $owner,string $id,string $operation,array $input): array
    {
        $result=[];$this->store->update(function(array $s)use($owner,$id,$operation,$input,&$result){
            $current=self::current($s,$owner,true);$row=self::direct($s,$owner,$id);self::revision($row,$input);
            if($operation==='remark')$row['remark']=self::text($input['remark']??'','备注',500,true);
            elseif($operation==='rate'){
                $rate=self::rate($input['rewardRate']??null,(float)($current['rewardRate']??0));
                foreach(self::children($s,$id) as $child)if(($child['rewardRate']??0)>$rate)throw new AccountException('RATE_BELOW_CHILD','比例不能低于其现有下级比例');
                $row['rewardRate']=$rate;
            }elseif($operation==='delete'){
                if($row['membershipStatus']!=='TRIAL')throw new AccountException('TRIAL_REQUIRED','仅可删除试用账号');
                if(self::children($s,$id))throw new AccountException('ACCOUNT_HAS_CHILDREN','该账号仍有下级，请先处理下级账号');
                $row['status']='DELETED';$row['deletedAt']=date(DATE_ATOM);$row['version']++;AccountDirectory::revoke($s,$row);
            }else throw new \InvalidArgumentException('操作无效');
            $row['revision']++;AccountDirectory::save($s,$row);self::audit($s,$owner,$id,strtoupper($operation));$result=AccountDirectory::publicRow($row);return $s;
        });return $result;
    }
    public function organization(string $owner): array
    {
        $s=$this->store->read();$current=self::current($s,$owner);$rows=[];$pending=[$owner];$seen=[$owner=>true];
        while($pending){$id=array_shift($pending);foreach(self::children($s,$id) as $child){if(isset($seen[$child['id']]))continue;$seen[$child['id']]=true;$pending[]=$child['id'];$rows[]=AccountDirectory::publicRow($child);}}
        foreach($rows as &$row)$row['editable']=($row['parentId']??null)===$owner&&!AccountDirectory::expired($current)&&(float)($row['rewardRate']??0)<(float)($current['rewardRate']??0);unset($row);
        $self=AccountDirectory::publicRow($current);$direct=count(self::children($s,$owner));$total=count($rows);
        // Keep the local tree fields and expose the published source aliases.
        return ['self'=>$self,'items'=>$rows,'directCount'=>$direct,'total'=>$total,
            'ownRate'=>(float)($self['rewardRate']??0),'nodes'=>$rows,'totalCount'=>$total];
    }
    public function adminList(array $query): array
    {
        $search=mb_strtolower(self::text($query['keyword']??'','关键词',120,true));$rows=[];
        foreach(AccountDirectory::all($this->store->read()) as $row)if(!isset($row['adminCredentialId'])&&($search===''||str_contains(mb_strtolower($row['login'].' '.$row['displayName']),$search)))$rows[]=AccountDirectory::publicRow($row);
        $page=$query['page']??1;if(!is_scalar($page)||!preg_match('/^[1-9]\d{0,5}$/D',(string)$page))throw new \InvalidArgumentException('页码无效');
        $pages=max(1,(int)ceil(count($rows)/20));$page=min((int)$page,$pages);
        return ['items'=>array_slice($rows,($page-1)*20,20),'total'=>count($rows),'page'=>$page,'pages'=>$pages];
    }
    public function adminStatus(string $actor,string $id,array $input,?string $token=null): array
    {
        if(!in_array($input['status']??null,['ACTIVE','DISABLED'],true))throw new \InvalidArgumentException('状态无效');
        $result=[];$this->store->update(function(array $s)use($actor,$id,$input,$token,&$result){
            if($token!==null){
                $session=AdminAuthService::session($s,$token);if(!$session)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
                if(!in_array('SUPER_ADMIN',$session['roles']??[],true)&&(!in_array('ADMIN_INVITES',$session['permissions']??[],true)||!in_array($id,AdminIdentity::descendants($s,(string)($session['businessAccountId']??'')),true)))throw new AccountException('FORBIDDEN','账号不在当前管理员邀请范围',403);
            }
            $row=AccountDirectory::find($s,$id);if(!$row||($row['status']??'ACTIVE')==='DELETED')throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在或已删除',404);
            if(isset($row['adminCredentialId']))throw new AccountException('FORBIDDEN','请通过角色管理修改管理员',403);
            self::revision($row,$input);$row['status']=$input['status'];$row['version']++;$row['revision']++;
            AccountDirectory::revoke($s,$row);AccountDirectory::save($s,$row);self::audit($s,$actor,$id,'STATUS_'.$row['status']);$result=AccountDirectory::publicRow($row);return $s;
        });return $result;
    }
}
