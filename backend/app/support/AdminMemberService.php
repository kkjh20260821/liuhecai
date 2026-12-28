<?php
namespace app\support;

/** Canonical login accounts only; legacy finance members and their receipts are separate. */
final class AdminMemberService
{
    public function __construct(private JsonStore $store) {}

    public static function capabilities(): array
    {
        return ['create'=>true,'displayName'=>true,'status'=>true,'forceLogout'=>true,'unlock'=>true,'password'=>true,'entryCode'=>true,'extendExpiry'=>true,
            'extendAllExpiry'=>true,'membership'=>true,'accountWalletRecharge'=>true,'accountWalletDebit'=>true,'temporaryRankingLimit'=>false,'wallet'=>true,'rewardRate'=>false];
    }

    private static function actor(array $state,string $token,bool $requireMembers=true): array
    {
        $row=AdminAuthService::session($state,$token);
        if($token===''||!is_array($row)||($row['expiresAt']??0)<=time())throw new AccountException('AUTH_REQUIRED','管理员会话无效',401);
        $roles=$row['roles']??[];$permissions=$row['permissions']??[];
        if(!is_array($roles)||!is_array($permissions))throw new AccountException('FORBIDDEN','管理权限配置无效',403);
        $all=in_array('SUPER_ADMIN',$roles,true);
        if(!$all&&!in_array('ADMIN',$roles,true))throw new AccountException('FORBIDDEN','当前身份不是管理员',403);
        $memberAccess=$all||(in_array('ADMIN_MEMBERS',$permissions,true)&&is_array($row['managedAccountIds']??null)&&array_is_list($row['managedAccountIds']));
        $ids=[];
        if(!$all&&$memberAccess)foreach($row['managedAccountIds'] as $id){
            if(!is_string($id)||$id===''){$memberAccess=false;$ids=[];break;}
            $ids[$id]=true;
        }
        if($requireMembers&&!$memberAccess)throw new AccountException('FORBIDDEN','当前管理员没有会员管理范围',403);
        if(!is_string($row['login']??null)||$row['login']==='')throw new AccountException('FORBIDDEN','管理员身份配置无效',403);
        return array_merge($row,['_all'=>$all,'_ids'=>$ids,'_memberAccess'=>$memberAccess]);
    }

    private static function scope(array $actor): array {return ['mode'=>!$actor['_memberAccess']?'NONE':($actor['_all']?'ALL':'EXPLICIT'),'sourceScopeKnown'=>false];}
    private static function visible(array $actor,array $account): bool
    {return !isset($account['adminCredentialId'])&&($account['status']??'ACTIVE')!=='DELETED'&&($actor['_all']||isset($actor['_ids'][$account['id']]));}
    private static function target(array $state,array $actor,string $id): array
    {
        $row=AccountDirectory::find($state,$id);
        if(!$row||!self::visible($actor,$row))throw new AccountException('MEMBER_NOT_FOUND','会员不存在',404);
        return $row;
    }

    private static function stamp(mixed $value): ?int
    {
        if(!is_string($value)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D',$value,$m))return null;
        if(!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[4]>23||(int)$m[5]>59||(int)$m[6]>59||preg_match('/[+-]14:(?!00)/',$value))return null;
        try{$date=new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai'));$errors=\DateTimeImmutable::getLastErrors();return $errors&&($errors['warning_count']||$errors['error_count'])?null:$date->getTimestamp();}catch(\Exception){return null;}
    }
    private static function time(mixed $value): ?string {$time=self::stamp($value);return $time===null?null:gmdate(DATE_ATOM,$time);}
    private static function rate(mixed $value): ?float
    {return (is_int($value)||is_float($value)||is_string($value))&&preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D',(string)$value)&&(float)$value<=100?(float)$value:null;}

    private static function dto(array $state,array $account,array $actor,int $now): array
    {
        $id=$account['id'];$active=0;$lastLogin=self::stamp($account['lastLoginAt']??null);$lastActive=self::stamp($account['lastActiveAt']??null);
        foreach($state['sessions']??[] as $session){
            if(!is_array($session)||($session['accountId']??'demo-account')!==$id||($session['login']??null)!==$account['login'])continue;
            $login=self::stamp($session['createdAt']??null);$activity=self::stamp($session['lastActiveAt']??null);
            if($login!==null)$lastLogin=max($lastLogin??$login,$login);
            if($activity!==null)$lastActive=max($lastActive??$activity,$activity);
            if(($account['status']??'ACTIVE')==='ACTIVE'&&($session['expiresAt']??0)>$now&&($session['identityVersion']??1)===($account['version']??1))$active++;
        }
        $failures=0;$locked=null;$limit=max(3,(int)(getenv('AUTH_FAILURE_LIMIT')?:6));
        foreach($state['authAttempts']??[] as $attempt){
            if(!is_array($attempt)||($attempt['kind']??null)!=='login'||($attempt['accountId']??null)!==$id||($attempt['resetAt']??0)<=$now)continue;
            $count=max(0,(int)($attempt['count']??0));$failures+=$count;
            if($count>=$limit)$locked=max($locked??0,(int)$attempt['resetAt']);
        }
        $directory=AccountDirectory::all($state);$parent=$directory[$account['parentId']??'']??null;
        if($parent&&!self::visible($actor,$parent))$parent=null;
        $descendants=[];$pending=[$id];$seen=[$id=>true];
        while($pending){$parentId=array_pop($pending);foreach($directory as $child){
            $childId=$child['id'];if(($child['parentId']??null)!==$parentId||isset($seen[$childId])||!self::visible($actor,$child))continue;
            $seen[$childId]=true;$descendants[]=$childId;$pending[]=$childId;
        }}
        $expiry=self::stamp($account['expiresAt']??null);$membership=$expiry!==null&&$expiry<=$now?'EXPIRED':($account['membershipStatus']??'DEMO');
        $wallet=$state['walletBalances'][$id]??null;
        return ['userId'=>$id,'entryCodeConfigured'=>MemberEntryCode::configured($state,$id),'account'=>$account['login'],'displayName'=>$account['displayName']??$account['login'],'remark'=>$account['remark']??'',
            'parentAccount'=>$parent['login']??null,'planCode'=>$account['planCode']??null,'planName'=>$account['planName']??null,
            'membershipStatus'=>$membership,'accountStatus'=>($account['status']??'ACTIVE')==='ACTIVE'?'ENABLED':'DISABLED',
            'online'=>$active>0,'activeSessions'=>$active,'failedLoginCount'=>$failures,'lockedUntil'=>$locked===null?null:gmdate(DATE_ATOM,$locked),
            'walletBalance'=>is_int($wallet)&&$wallet>=0?AdminFinance::money($wallet):null,'totalRecharge'=>null,'totalChildren'=>count($descendants),
            'rewardRate'=>self::rate($account['rewardRate']??null),'createdAt'=>self::time($account['createdAt']??null),'expiresAt'=>$expiry===null?null:gmdate(DATE_ATOM,$expiry),
            'lastLoginAt'=>$lastLogin===null?null:gmdate(DATE_ATOM,$lastLogin),'lastActiveAt'=>$lastActive===null?null:gmdate(DATE_ATOM,$lastActive),
            'periodRecordedOrders'=>null,'periodExportedOrders'=>null,'periodUsageComplete'=>false,'walletVersion'=>(int)($state['walletVersions'][$id]??0),'membershipRevision'=>(int)($account['membershipRevision']??$account['revision']??1),
            'planRankingLimit'=>null,'effectiveRankingLimit'=>null,'temporaryRankingLimit'=>null,'temporaryRankingLimitExpiresAt'=>null,
            'revision'=>$account['revision']??1,'capabilities'=>self::capabilities(),'scope'=>self::scope($actor),
            'dataScope'=>['wallet'=>'ACCOUNT_WALLET','children'=>'VISIBLE_MANAGED_ACCOUNTS','loginLocks'=>'INDEXED_LOGIN_ATTEMPTS','legacyLockStateKnown'=>false]];
    }

    private static function query(array $query): string
    {
        if(isset($query['accountingGrantId'])&&$query['accountingGrantId']!=='')throw new AccountException('FORBIDDEN','会员管控不接受财务授权账本',403);
        if(array_diff(array_keys($query),['keyword','_','accountingGrantId']))throw new \InvalidArgumentException('会员列表查询参数无效');
        $keyword=$query['keyword']??'';
        if(!is_string($keyword)||!mb_check_encoding($keyword,'UTF-8')||mb_strlen($keyword)>200)throw new \InvalidArgumentException('搜索关键词无效');
        if(isset($query['_'])&&(!is_string($query['_'])&&!is_int($query['_'])))throw new \InvalidArgumentException('时间戳参数无效');
        return mb_strtolower(trim($keyword));
    }
    public function me(string $token): array
    {
        $actor=self::actor($this->store->read(),$token,false);
        return ['id'=>$actor['id']??'admin:'.$actor['login'],'username'=>$actor['login'],'displayName'=>$actor['displayName']??$actor['login'],
            'roles'=>$actor['roles'],'permissions'=>$actor['permissions']??[],'readOnly'=>false,
            'memberCapabilities'=>$actor['_memberAccess']?array_replace(self::capabilities(),['create'=>$actor['_all']]):array_fill_keys(array_keys(self::capabilities()),false),'memberScope'=>self::scope($actor),
            'planCapabilities'=>AdminPlanService::capabilities($actor)];
    }
    public function listing(string $token,array $query=[]): array
    {
        $keyword=self::query($query);$state=$this->store->read();$actor=self::actor($state,$token);$out=[];$now=time();
        foreach(AccountDirectory::all($state) as $account){
            if(!self::visible($actor,$account))continue;$row=self::dto($state,$account,$actor,$now);
            if($keyword!==''&&!str_contains(mb_strtolower(implode(' ',[$row['account'],$row['displayName'],$row['parentAccount']??'',$row['remark']])),$keyword))continue;
            $out[]=$row;
        }
        return $out;
    }
    public function relations(string $token,array $query=[]): array
    {
        self::query($query);$state=$this->store->read();$actor=self::actor($state,$token);$out=[];$directory=AccountDirectory::all($state);
        foreach($directory as $account){
            if(!self::visible($actor,$account))continue;$parent=$directory[$account['parentId']??'']??null;
            if($parent&&!self::visible($actor,$parent))$parent=null;
            $out[]=['inviteId'=>'relationship:'.$account['id'],'userId'=>$account['id'],'parentUserId'=>$parent['id']??null,
                'account'=>$account['login'],'parentAccount'=>$parent['login']??null,'accountStatus'=>($account['status']??'ACTIVE')==='ACTIVE'?'ENABLED':'DISABLED',
                'rewardRate'=>self::rate($account['rewardRate']??null),'parentRewardRate'=>self::rate($parent['rewardRate']??null),
                'capabilities'=>['rewardRate'=>false],'scope'=>self::scope($actor),'relationSource'=>'LOCAL_ACCOUNT_PARENT'];
        }
        return $out;
    }

    private static function input(string $operation,array $input,string $header): array
    {
        $fields=match($operation){'display-name'=>['displayName'],'status'=>['status','reason'],'password'=>['newPassword'],'entry-code'=>['entryCode','restoreShared'],
            'force-logout','unlock'=>[],'extend-expiry','extend-all-expiry'=>['days'],default=>throw new \InvalidArgumentException('会员操作无效')};
        if(array_diff(array_keys($input),array_merge($fields,['revision','requestId'])))throw new \InvalidArgumentException('会员修改字段无效');
        $requestId=$input['requestId']??$header;
        if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId)||($header!==''&&$header!==$requestId))throw new \InvalidArgumentException('缺少或不一致的请求编号');
        $data=['requestId'=>$requestId];
        if($operation!=='extend-all-expiry'){
            if(!is_int($input['revision']??null)||$input['revision']<1)throw new \InvalidArgumentException('缺少有效会员 revision');
            $data['revision']=$input['revision'];
        }elseif(array_key_exists('revision',$input))throw new \InvalidArgumentException('全部延期不接受单个会员 revision');
        foreach($fields as $field)$data[$field]=$input[$field]??null;
        if($operation==='display-name'){
            if(!is_string($data['displayName'])||!mb_check_encoding($data['displayName'],'UTF-8'))throw new \InvalidArgumentException('会员姓名无效');
            $data['displayName']=trim($data['displayName']);if($data['displayName']===''||mb_strlen($data['displayName'])>64)throw new \InvalidArgumentException('会员姓名须为1至64字');
        }
        if($operation==='status'){
            if(!in_array($data['status'],['ENABLED','DISABLED'],true)||!is_string($data['reason'])||!mb_check_encoding($data['reason'],'UTF-8'))throw new \InvalidArgumentException('账号状态或原因无效');
            $data['reason']=trim($data['reason']);if($data['reason']===''||mb_strlen($data['reason'])>200)throw new \InvalidArgumentException('状态原因须为1至200字');
        }
        if($operation==='entry-code'){
            if(!is_bool($data['restoreShared']??false))throw new \InvalidArgumentException('恢复公共入口选项无效');
            $data['restoreShared']??=false;
            if($data['restoreShared']){
                if($data['entryCode']!==null)throw new \InvalidArgumentException('恢复公共入口时请勿填写口令');
            }else $data['entryCode']=MemberEntryCode::validate($data['entryCode']);
        }
        if($operation==='password'&&(!is_string($data['newPassword'])||!mb_check_encoding($data['newPassword'],'UTF-8')||mb_strlen($data['newPassword'])<6||strlen($data['newPassword'])>72||str_contains($data['newPassword'],"\0")))throw new \InvalidArgumentException('密码至少6个字符，UTF-8长度最多72字节');
        if(str_starts_with($operation,'extend-')&&(!is_int($data['days'])||$data['days']<1||$data['days']>3650))throw new \InvalidArgumentException('延长天数须为1至3650的整数');
        return $data;
    }

    private static function safeAccount(array $row): array
    {return array_intersect_key($row,array_flip(['id','displayName','status','version','revision','expiresAt','passwordChangedAt']));}

    /** All authorization, account changes, receipts and audit records share one root transaction. */
    public function mutate(string $token,?string $id,string $operation,array $input,string $header=''): array
    {
        $data=self::input($operation,$input,$header);$result=[];$bulk=$operation==='extend-all-expiry';
        if(($bulk&&$id!==null)||(!$bulk&&($id===null||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id))))throw new \InvalidArgumentException('会员编号无效');
        $this->store->update(function(array $state)use($token,$id,$operation,$data,$bulk,&$result){
            $actor=self::actor($state,$token);$safe=$data;unset($safe['newPassword'],$safe['entryCode']);
            $secret=$data['newPassword']??$data['entryCode']??null;
            $hash=hash('sha256',json_encode([$operation,$id,$safe],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $key=hash('sha256',$actor['login'].'|'.$data['requestId']);$receipt=$state['adminMemberReceipts'][$key]??null;
            if($receipt){
                if(!hash_equals($receipt['hash'],$hash)||($secret!==null&&!password_verify($secret,$receipt['passwordProof']??'')))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同');
                foreach($receipt['targetIds'] as $targetId)self::target($state,$actor,$targetId);
                $result=$receipt['response'];$result['replayed']=true;return $state;
            }
            $targets=[];
            if($bulk){foreach(AccountDirectory::all($state) as $account)if(self::visible($actor,$account))$targets[]=$account;}
            else{$target=self::target($state,$actor,$id);if(($target['revision']??1)!==$data['revision'])throw new AccountException('ACCOUNT_CHANGED','会员资料已变化，请刷新后重试');$targets[]=$target;}
            $now=time();$changed=[];$skipped=[];$revoked=0;$cleared=0;$proof=null;
            if($secret!==null)$proof=password_hash($secret,PASSWORD_BCRYPT);
            foreach($targets as $account){
                $before=self::safeAccount($account);$targetId=$account['id'];
                if(str_starts_with($operation,'extend-')){
                    if(($account['membershipStatus']??'DEMO')==='DEMO'&&($account['expiresAt']??null)===null){$skipped[]=['userId'=>$targetId,'reason'=>'DEMO_NO_EXPIRY'];continue;}
                    $expiry=self::stamp($account['expiresAt']??null);if($expiry===null)throw new AccountException('MEMBER_EXPIRY_UNKNOWN','会员有效期不完整，未执行延期');
                    $next=max($expiry,$now)+$data['days']*86400;if((int)gmdate('Y',$next)>9998)throw new \InvalidArgumentException('延期后日期超出支持范围');
                    $account['expiresAt']=gmdate(DATE_ATOM,$next);$account['membershipRevision']=(int)($account['membershipRevision']??$account['revision']??1)+1;
                }elseif($operation==='display-name')$account['displayName']=$data['displayName'];
                elseif($operation==='status')$account['status']=$data['status']==='ENABLED'?'ACTIVE':'DISABLED';
                elseif($operation==='password'){$account['passwordHash']=$proof;$account['passwordChangedAt']=gmdate(DATE_ATOM,$now);}
                elseif($operation==='entry-code'){
                    MemberEntryCode::change($state,$targetId,$data['entryCode']);
                }
                elseif($operation==='unlock'){
                    foreach($state['authAttempts']??[] as $attemptKey=>$attempt)if(($attempt['kind']??null)==='login'&&($attempt['accountId']??null)===$targetId){unset($state['authAttempts'][$attemptKey]);$cleared++;}
                }
                if(in_array($operation,['status','password','force-logout'],true)){
                    foreach($state['sessions']??[] as $session)if(($session['accountId']??'demo-account')===$targetId)$revoked++;
                    $account['version']=($account['version']??1)+1;AccountDirectory::revoke($state,$account);
                }
                $account['revision']=($account['revision']??1)+1;$account['updatedAt']=gmdate(DATE_ATOM,$now);AccountDirectory::save($state,$account);
                $change=['userId'=>$targetId,'previousExpiresAt'=>$before['expiresAt']??null,'expiresAt'=>$account['expiresAt']??null,'revision'=>$account['revision']];$changed[]=$change;
                $state['adminMemberAudit'][]=['id'=>'member_audit_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'accountId'=>$targetId,
                    'action'=>strtoupper(str_replace('-','_',$operation)),'requestId'=>$data['requestId'],'reason'=>$data['reason']??null,
                    'before'=>$before,'after'=>self::safeAccount($account),'createdAt'=>gmdate(DATE_ATOM,$now)];
            }
            $result=['requestId'=>$data['requestId'],'operation'=>$operation,'replayed'=>false,'affectedMembers'=>count($changed),'skippedMembers'=>count($skipped),
                'targetCount'=>count($targets),'skipped'=>$skipped,'changes'=>$changed,'revokedSessions'=>$revoked,'clearedAttempts'=>$cleared,
                'scope'=>self::scope($actor),'queueRevocationPerformed'=>false,'legacyLockStateKnown'=>false];
            if(!$bulk)$result['member']=self::dto($state,self::target($state,$actor,$id),$actor,$now);
            $receipt=['hash'=>$hash,'targetIds'=>array_column($targets,'id'),'response'=>$result,'createdAt'=>gmdate(DATE_ATOM,$now)];
            if($proof!==null)$receipt['passwordProof']=$proof;
            $state['adminMemberReceipts'][$key]=$receipt;
            // Even a skipped/empty operation has one frozen, auditable batch receipt.
            $state['adminMemberAudit'][]=['id'=>'member_batch_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'action'=>'MEMBER_OPERATION_COMPLETED',
                'operation'=>$operation,'requestId'=>$data['requestId'],'targetIds'=>$receipt['targetIds'],'affectedMembers'=>count($changed),
                'skipped'=>$skipped,'createdAt'=>gmdate(DATE_ATOM,$now)];
            if($changed&&$this->store instanceof MySqlStore&&$this->store->normalizedBillingReady())(new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
            return $state;
        });
        return $result;
    }

    private static function money(int $cents): string { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }
    private static function cents(mixed $v): int {
        if(!is_string($v)||!preg_match('/^(?:0|[1-9]\d{0,8})\.\d{2}$/D',$v))throw new \InvalidArgumentException('金额须为两位小数');
        [$a,$b]=explode('.',$v);$n=(int)$a*100+(int)$b;if($n<1||$n>100000000)throw new \InvalidArgumentException('金额超出范围');return $n;
    }
    private static function mutationInput(array $input,string $header,bool $membership=false): array {
        $allowed=$membership?['planCode','reason','revision','walletVersion','membershipRevision','requestId']:['amount','reason','revision','walletVersion','requestId'];
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('会员钱包字段无效');
        $key=$input['requestId']??$header;if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$key)||($header!==''&&$header!==$key))throw new \InvalidArgumentException('缺少或不一致的请求编号');
        if(!is_int($input['revision']??null)||$input['revision']<1||!is_int($input['walletVersion']??null)||$input['walletVersion']<0)throw new \InvalidArgumentException('缺少有效版本号');
        $out=['requestId'=>$key,'revision'=>$input['revision'],'walletVersion'=>$input['walletVersion'],'reason'=>trim((string)($input['reason']??''))];
        if(mb_strlen($out['reason'])>200)throw new \InvalidArgumentException('原因不能超过200字');
        if($membership){$code=$input['planCode']??null;if(!is_string($code)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$code)||!is_int($input['membershipRevision']??null)||$input['membershipRevision']<1)throw new \InvalidArgumentException('套餐编号或会员版本无效');$out['planCode']=$code;$out['membershipRevision']=$input['membershipRevision'];}
        else $out['amount']=self::cents($input['amount']??null);
        return $out;
    }
    private static function createInput(array $input,string $header): array
    {
        $allowed=['account','displayName','password','confirmPassword','planCode','catalogVersion','rewardRate','parentAccountId','reason'];
        if(array_diff(array_keys($input),array_merge($allowed,['requestId'])))throw new \InvalidArgumentException('创建会员字段无效或包含未知字段');
        $requestId=$input['requestId']??$header;
        if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId)||($header!==''&&$header!==$requestId))throw new \InvalidArgumentException('缺少或不一致的请求编号');
        $account=MemberAccountName::normalize($input['account']??null);
        $displayName=$input['displayName']??null;
        if(!is_string($displayName)||!mb_check_encoding($displayName,'UTF-8'))throw new \InvalidArgumentException('会员姓名无效');
        $displayName=preg_replace('/^\s+|\s+$/u','',$displayName);
        if($displayName===''||mb_strlen($displayName)>64)throw new \InvalidArgumentException('会员姓名须为1至64字');
        $password=$input['password']??null;
        if(!is_string($password)||!mb_check_encoding($password,'UTF-8')||mb_strlen($password)<6||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('密码至少6个字符，UTF-8长度最多72字节');
        if(($input['confirmPassword']??null)!==$password)throw new \InvalidArgumentException('两次密码不一致');
        $planCode=$input['planCode']??null;
        if(!is_string($planCode)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$planCode)||$planCode==='TRIAL')throw new \InvalidArgumentException('请选择有效的正式套餐');
        $catalogVersion=$input['catalogVersion']??null;
        if(!is_string($catalogVersion)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$catalogVersion))throw new \InvalidArgumentException('套餐版本无效，请重新读取');
        $reward=$input['rewardRate']??null;
        if($reward!==null&&(!is_int($reward)&&!is_float($reward)&&!is_string($reward)||!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D',(string)$reward)||(float)$reward>100))throw new \InvalidArgumentException('返利比例须为0至100，最多两位小数');
        $reason=$input['reason']??'';
        if(!is_string($reason)||!mb_check_encoding($reason,'UTF-8')||mb_strlen(trim($reason))>200)throw new \InvalidArgumentException('创建原因不能超过200字');
        $parent=$input['parentAccountId']??null;
        if($parent!==null&&(!is_string($parent)||$parent===''||strlen($parent)>100))throw new \InvalidArgumentException('上级会员编号无效');
        return ['requestId'=>$requestId,'account'=>$account,'displayName'=>$displayName,'password'=>$password,
            'planCode'=>$planCode,'catalogVersion'=>$catalogVersion,'rewardRate'=>$reward===null?0.0:(float)$reward,'parentAccountId'=>$parent?:null,'reason'=>trim($reason)];
    }

    /** Administrator-created formal member: no wallet debit, full-price plan snapshot bound immediately. */
    public function create(string $token,array $input,string $header=''): array
    {
        $data=self::createInput($input,$header);$result=[];
        $this->store->update(function(array $s)use($token,$data,&$result){
            $actor=self::actor($s,$token);
            if(!$actor['_all'])throw new AccountException('FORBIDDEN','仅平台总管理员可直接开通正式会员',403);
            $safe=$data;unset($safe['password']);
            $finger=hash('sha256',json_encode(['create',$data['account'],$safe],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $key=hash('sha256',$actor['login'].'|create|'.$data['requestId']);$old=$s['adminMemberReceipts'][$key]??null;
            if($old){
                if(!hash_equals($old['hash']??'',$finger)||($data['password']!==''&&!password_verify($data['password'],$old['passwordProof']??'')))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);
                foreach($old['targetIds']??[] as $targetId)self::target($s,$actor,$targetId);
                $result=array_merge($old['response'],['replayed'=>true]);return $s;
            }
            $parentId=$data['parentAccountId']??($actor['businessAccountId']??AccountDirectory::primary($s)['id']);
            $parent=self::target($s,$actor,$parentId);
            if(($parent['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('MEMBER_PARENT_DISABLED','上级会员已停用，请先恢复其登录',409);
            $login=$data['account'];
            foreach(array_merge(array_values(AccountDirectory::all($s)),array_values($s['adminCredentials']??[])) as $existing)if(strcasecmp($existing['login']??'',$login)===0)throw new AccountException('INVITE_ACCOUNT_EXISTS','登录账号已被使用',409);
            foreach($s['inviteDrafts']??[] as $draft)if(strcasecmp($draft['account']??'',$login)===0&&empty($draft['consumedAt'])&&strtotime($draft['expiresAt']??'')>time())throw new AccountException('INVITE_ACCOUNT_EXISTS','登录账号已被预留',409);
            $catalog=(new MembershipCatalog())->read($s);$plan=null;
            if($data['catalogVersion']!==$catalog['catalogVersion'])throw new AccountException('CATALOG_CHANGED','套餐配置已变化，请重新读取后确认',409);
            foreach($catalog['plans'] as $p)if($p['planCode']===$data['planCode']&&($p['active']??false)&&$p['planCode']!=='TRIAL'){$plan=$p;break;}
            if(!$plan)throw new AccountException('PLAN_UNAVAILABLE','套餐不存在或未启用',404);
            if((float)$data['rewardRate']>(float)($parent['rewardRate']??0))throw new AccountException('RATE_ABOVE_OWNER','返利比例超过上级可分配上限',422);
            $at=gmdate(DATE_ATOM);$id='account_'.bin2hex(random_bytes(12));
            $row=['id'=>$id,'login'=>$data['account'],'displayName'=>$data['displayName'],'passwordHash'=>password_hash($data['password'],PASSWORD_BCRYPT),
                'parentId'=>$parent['id'],'depth'=>($parent['depth']??0)+1,'status'=>'ACTIVE','roles'=>['BOSS'],'permissions'=>$plan['permissions'],
                'version'=>1,'revision'=>1,'membershipRevision'=>1,'membershipStatus'=>'PAID','planCode'=>$plan['planCode'],'planName'=>$plan['planName'],
                'expiresAt'=>gmdate(DATE_ATOM,time()+(int)$plan['durationDays']*86400),'rewardRate'=>$data['rewardRate'],'remark'=>$data['reason'],
                'createdAt'=>$at,'remarkCreatedBy'=>$actor['login'],'createdAtIp'=>null];
            $snapshot=MembershipPurchaseService::snapshot($plan,$catalog);
            $s['membershipPlanSnapshots'][$snapshot['snapshotId']]??=$snapshot;
            $bindingId='binding_'.bin2hex(random_bytes(12));
            $binding=$s['membershipBindings'][$bindingId]=['bindingId'=>$bindingId,'accountId'=>$id,'sourceType'=>'ADMIN_MEMBERSHIP','sourceId'=>$id,
                'planSnapshotId'=>$snapshot['snapshotId'],'quotedAt'=>$at,'effectiveAt'=>$at,'expiryAtAtCommit'=>$row['expiresAt'],'membershipRevision'=>1,'createdAt'=>$at];
            $row['activeMembershipBindingId']=$bindingId;AccountDirectory::save($s,$row);
            $auditId='member_create_'.bin2hex(random_bytes(12));
            $s['adminMemberAudit'][]=['id'=>$auditId,'actor'=>$actor['login'],'accountId'=>$id,'action'=>'MEMBER_CREATED_BY_ADMIN',
                'planCode'=>$plan['planCode'],'rewardRate'=>number_format($data['rewardRate'],2,'.',''),'reason'=>$data['reason'],'requestId'=>$data['requestId'],'createdAt'=>$at];
            $result=['requestId'=>$data['requestId'],'operation'=>'create','affectedMembers'=>1,'skippedMembers'=>0,'member'=>self::dto($s,$row,$actor,time()),
                'planCode'=>$plan['planCode'],'planName'=>$plan['planName'],'expiresAt'=>$row['expiresAt'],'replayed'=>false];
            $s['adminMemberReceipts'][$key]=['hash'=>$finger,'passwordProof'=>$row['passwordHash'],'targetIds'=>[$id],'response'=>$result,'createdAt'=>$at];
            if($this->store instanceof MySqlStore)(new MembershipPurchaseRepository($this->store))->mirrorAdminGrant($s,$snapshot,$binding);
            return $s;
        });return $result;
    }

    public function membershipOptions(string $token,string $id): array {
        $state=$this->store->read();$actor=self::actor($state,$token);$a=self::target($state,$actor,$id);$cat=(new MembershipCatalog())->read($state);$plans=[];
        foreach($cat['plans'] as $p)if($p['planCode']!=='TRIAL'&&(($p['active']??false)||$p['planCode']==($a['planCode']??'')))$plans[]=$p;
        return ['accountId'=>$id,'membershipRevision'=>(int)($a['membershipRevision']??$a['revision']??1),'walletVersion'=>(int)($state['walletVersions'][$id]??0),'plans'=>$plans,'catalogVersion'=>$cat['catalogVersion']];
    }
    public function walletAction(string $token,string $id,string $action,array $input,string $header=''): array
    {
        if(!in_array($action,['recharge','debit'],true))throw new InvalidArgumentException('钱包操作无效');
        $data=self::mutationInput($input,$header,false);$result=[];
        $this->store->update(function(array $s)use($token,$id,$action,$data,&$result){
            $actor=self::actor($s,$token);$a=self::target($s,$actor,$id);
            $finger=hash('sha256',json_encode([$id,$action,$data],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$key=hash('sha256',$actor['login'].'|wallet|'.$data['requestId']);$old=$s['adminWalletReceipts'][$key]??null;
            if($old){if(!hash_equals($old['hash'],$finger))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=array_merge($old['response'], ['replayed'=>true]);return $s;}
            if(($a['revision']??1)!==$data['revision']||(int)($s['walletVersions'][$id]??0)!==$data['walletVersion'])throw new AccountException('ACCOUNT_CHANGED','会员资料或钱包已变化，请刷新后重试',409);
            $before=(int)($s['walletBalances'][$id]??0);$after=$action==='recharge'?$before+$data['amount']:$before-$data['amount'];if($after<0)throw new AccountException('INSUFFICIENT_FUNDS','钱包余额不足',409);
            $type=$action==='recharge'?'ADMIN_RECHARGE':'ADMIN_DEBIT';$dir=$action==='recharge'?'CREDIT':'DEBIT';$ref='admin_wallet_'.bin2hex(random_bytes(10));$event=['id'=>'wallet_'.bin2hex(random_bytes(12)),'ownerId'=>$id,'type'=>$type,'direction'=>$dir,'amount'=>self::money($data['amount']),'balanceBefore'=>self::money($before),'balanceAfter'=>self::money($after),'referenceId'=>$ref,'description'=>$data['reason'],'createdAt'=>gmdate(DATE_ATOM),'origin'=>'LOCAL_ADMIN_WALLET'];
            $s['walletBalances'][$id]=$after;$s['walletVersions'][$id]=(int)($s['walletVersions'][$id]??0)+1;$s['walletLedger'][]=$event;$a['revision']=($a['revision']??1)+1;$a['updatedAt']=gmdate(DATE_ATOM);AccountDirectory::save($s,$a);
            $result=['requestId'=>$data['requestId'],'action'=>$action,'accountId'=>$id,'amount'=>self::money($data['amount']),'walletAmount'=>self::money($after),'walletVersion'=>$s['walletVersions'][$id],'revision'=>$a['revision'],'ledgerEntryId'=>$event['id'],'member'=>self::dto($s,$a,$actor,time()),'replayed'=>false];
            $s['adminWalletReceipts'][$key]=['hash'=>$finger,'response'=>$result];$s['adminMemberAudit'][]=['id'=>'wallet_audit_'.bin2hex(random_bytes(10)),'actor'=>$actor['login'],'accountId'=>$id,'action'=>strtoupper($action),'amount'=>self::money($data['amount']),'reason'=>$data['reason'],'requestId'=>$data['requestId'],'createdAt'=>gmdate(DATE_ATOM)];
            if($this->store instanceof MySqlStore)(new MembershipPurchaseRepository($this->store))->applyCurrentStateDelta($s);
            return $s;
        });return $result;
    }
    public function membership(string $token,string $id,array $input,string $header=''): array
    {
        $data=self::mutationInput($input,$header,true);$result=[];
        $this->store->update(function(array $s)use($token,$id,$data,&$result){
            $actor=self::actor($s,$token);$a=self::target($s,$actor,$id);$finger=hash('sha256',json_encode([$id,$data],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$key=hash('sha256',$actor['login'].'|membership|'.$data['requestId']);$old=$s['adminMembershipReceipts'][$key]??null;
            if($old){if(!hash_equals($old['hash']??'', $finger))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=array_merge($old['response'], ['replayed'=>true]);return $s;}
            if(($a['revision']??1)!==$data['revision']||(int)($s['walletVersions'][$id]??0)!==$data['walletVersion']||(int)($a['membershipRevision']??$a['revision']??1)!==$data['membershipRevision'])throw new AccountException('ACCOUNT_CHANGED','会员资料或钱包已变化，请刷新后重试',409);
            $cat=(new MembershipCatalog())->read($s);$plan=null;foreach($cat['plans'] as $p)if($p['planCode']===$data['planCode']&&((bool)$p['active']||$p['planCode']==($a['planCode']??''))&&$p['planCode']!=='TRIAL'){$plan=$p;break;}
            if(!$plan)throw new AccountException('PLAN_UNAVAILABLE','套餐不存在或未启用',404);$price=self::cents((string)$plan['price']);$before=(int)($s['walletBalances'][$id]??0);if($before<$price)throw new AccountException('INSUFFICIENT_FUNDS','会员钱包余额不足',409);
            $now=new \DateTimeImmutable('now',new \DateTimeZone('Asia/Shanghai'));$quotedAt=$now->format('Y-m-d\\TH:i:s.uP');$expires=$now->modify('+'.(int)$plan['durationDays'].' days');$ref='admin_membership_'.bin2hex(random_bytes(10));$event=['id'=>'wallet_'.bin2hex(random_bytes(10)),'ownerId'=>$id,'type'=>'SUBSCRIPTION_PURCHASE','direction'=>'DEBIT','amount'=>self::money($price),'balanceBefore'=>self::money($before),'balanceAfter'=>self::money($before-$price),'referenceId'=>$ref,'description'=>'管理员会员调整 · '.$data['reason'],'createdAt'=>$quotedAt,'origin'=>'LOCAL_ADMIN_MEMBERSHIP'];$s['walletBalances'][$id]=$before-$price;$s['walletVersions'][$id]=(int)($s['walletVersions'][$id]??0)+1;$s['walletLedger'][]=$event;
            $content=['planCode'=>$plan['planCode'],'planName'=>$plan['planName'],'price'=>$plan['price'],'durationDays'=>(int)$plan['durationDays'],'active'=>(bool)$plan['active'],'sortOrder'=>(int)$plan['sortOrder'],'rankingLimit'=>(int)$plan['rankingLimit'],'permissions'=>array_values($plan['permissions']),'catalogVersion'=>$cat['catalogVersion'],'planRevision'=>(int)$plan['revision'],'sourceMode'=>$cat['catalogMode'],'observedAt'=>$cat['observedAt']??null];$hash=hash('sha256',json_encode($content,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));$snapshotId='snapshot_'.substr($hash,0,32);$snap=$content+['snapshotId'=>$snapshotId,'contentHash'=>$hash,'createdAt'=>$quotedAt];
            if(isset($s['membershipPlanSnapshots'][$snapshotId])&&($s['membershipPlanSnapshots'][$snapshotId]['contentHash']??null)!==$hash)throw new AccountException('MEMBERSHIP_SNAPSHOT_CONFLICT','不可变套餐快照冲突',409);$s['membershipPlanSnapshots'][$snapshotId]=$s['membershipPlanSnapshots'][$snapshotId]??$snap;
            $revision=(int)($a['membershipRevision']??$a['revision']??1)+1;$bindingId='binding_'.bin2hex(random_bytes(10));$s['membershipBindings'][$bindingId]=['bindingId'=>$bindingId,'accountId'=>$id,'sourceType'=>'ADMIN_MEMBERSHIP','sourceId'=>$ref,'planSnapshotId'=>$snapshotId,'quotedAt'=>$quotedAt,'effectiveAt'=>$quotedAt,'expiryAtAtCommit'=>$expires->format('Y-m-d\\TH:i:s.uP'),'membershipRevision'=>$revision,'createdAt'=>$quotedAt];
            foreach($s['membershipCostCoverage'][$id]??[] as &$seg)if(($seg['status']??'ACTIVE')==='ACTIVE'){$s['membershipCostCoverageEvents'][]=['eventId'=>'coverage_'.bin2hex(random_bytes(10)),'accountId'=>$id,'segmentId'=>$seg['segmentId'],'type'=>'ADMIN_REPLACEMENT_NO_CREDIT','purchaseId'=>$ref,'reason'=>'ADMIN_MEMBERSHIP_REPLACEMENT_NO_CREDIT','createdAt'=>$quotedAt];$seg['status']='SUPERSEDED';}unset($seg);
            $s['membershipCostCoverage'][$id][$ref]=['segmentId'=>$ref,'bindingId'=>$bindingId,'components'=>[['origin'=>'WALLET_NET_PAYMENT','amountCents'=>$price,'remainingCents'=>$price]],'totalCents'=>$price,'startAt'=>$quotedAt,'expiresAt'=>$expires->format('Y-m-d\\TH:i:s.uP'),'financialOnly'=>true,'createdAt'=>$quotedAt,'origin'=>'LOCAL_ADMIN_MEMBERSHIP'];
            $a['activeMembershipBindingId']=$bindingId;$a['membershipRevision']=$revision;$a['membershipStatus']='PAID';$a['planCode']=$plan['planCode'];$a['planName']=$plan['planName'];$a['expiresAt']=$expires->format('Y-m-d\\TH:i:s.uP');$a['revision']=($a['revision']??1)+1;$a['updatedAt']=$quotedAt;AccountDirectory::save($s,$a);
            $purchaseId=$ref;$response=['purchaseId'=>$purchaseId,'orderNo'=>$purchaseId,'status'=>'SUCCESS','origin'=>'LOCAL_ADMIN_MEMBERSHIP','paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'action'=>'ADMIN_MEMBERSHIP','account'=>['id'=>$id,'login'=>$a['login'],'displayName'=>$a['displayName']??$a['login']],'targetPlanCode'=>$plan['planCode'],'targetPlanName'=>$plan['planName'],'planPrice'=>self::money($price),'creditAmount'=>'0.00','paymentAmount'=>self::money($price),'rewardAmount'=>'0.00','netCost'=>self::money($price),'expiresAt'=>$a['expiresAt'],'walletAmount'=>self::money($before-$price),'bindingId'=>$bindingId,'membershipRevision'=>$revision,'committedAt'=>$quotedAt];$s['membershipPurchases'][$purchaseId]=['purchaseId'=>$purchaseId,'quoteId'=>'admin_quote_'.$purchaseId,'payerId'=>$id,'beneficiaryId'=>$id,'planSnapshotId'=>$snapshotId,'bindingId'=>$bindingId,'action'=>'ADMIN_MEMBERSHIP','response'=>$response,'committedAt'=>$quotedAt,'origin'=>'LOCAL_ADMIN_MEMBERSHIP'];$s['walletBalances']['membership-revenue']=(int)($s['walletBalances']['membership-revenue']??0)+$price;$s['walletVersions']['membership-revenue']=(int)($s['walletVersions']['membership-revenue']??1)+1;
            $result=['requestId'=>$data['requestId'],'affectedMembers'=>1,'skippedMembers'=>0,'member'=>self::dto($s,$a,$actor,time()),'operation'=>'membership','action'=>'membership','amount'=>self::money($price),'walletAmount'=>self::money($before-$price),'walletVersion'=>$s['walletVersions'][$id],'revision'=>$a['revision'],'membershipRevision'=>$revision,'replayed'=>false];$s['adminMembershipReceipts'][$key]=['hash'=>$finger,'response'=>$result];$s['adminMemberAudit'][]=['id'=>'membership_audit_'.bin2hex(random_bytes(10)),'actor'=>$actor['login'],'accountId'=>$id,'action'=>'ADMIN_MEMBERSHIP_REPLACEMENT_NO_CREDIT','planCode'=>$plan['planCode'],'price'=>self::money($price),'reason'=>$data['reason'],'requestId'=>$data['requestId'],'createdAt'=>$quotedAt];
            if($this->store instanceof MySqlStore)(new MembershipPurchaseRepository($this->store))->applyCurrentStateDelta($s);
            return $s;
        });return $result;
    }

}
