<?php
namespace app\support;

/** Read-only signed previews and atomic updates to an administrator's actual organization. */
final class AdminOpeningTimeService
{
    public function __construct(private JsonStore $store,private mixed $clock=null){}
    private function now():int{return $this->clock?($this->clock)():time();}
    private static function actor(array $state,string $token):array
    {
        $actor=AdminAuthService::session($state,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(in_array('SUPER_ADMIN',$actor['roles']??[],true))return $actor;
        if(!in_array('ADMIN',$actor['roles']??[],true)||!in_array('ADMIN_ISSUES',$actor['permissions']??[],true)||!is_string($actor['businessAccountId']??null))throw new AccountException('FORBIDDEN','当前身份没有组织开奖管理权限',403);
        return $actor;
    }
    private static function scope(array $state,array $actor):array
    {
        $all=in_array('SUPER_ADMIN',$actor['roles']??[],true);$accounts=AccountDirectory::all($state);
        $ids=$all?array_keys($accounts):AdminIdentity::descendants($state,$actor['businessAccountId'],true);
        $ids=array_values(array_filter($ids,fn($id)=>($accounts[$id]['status']??'ACTIVE')!=='DELETED'));sort($ids,SORT_STRING);return $ids;
    }
    private static function base64(string $value):string{return rtrim(strtr(base64_encode($value),'+/','-_'),'=');}
    private static function key(array $state,array $actor):string
    {
        $credential=$state['adminCredentials'][hash('sha256',$actor['login'])]??[];
        // Saved bcrypt is server-only; initial demo mode falls back to its configured server password.
        return hash('sha256',(getenv('APP_KEY')?:'')."\0".($credential['passwordHash']??getenv('DEMO_ADMIN_PASSWORD')?:'ChangeAdmin_12345'),true);
    }
    private static function canonical(mixed $value):mixed
    {
        if(!is_array($value))return $value;if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$child)$child=self::canonical($child);return $value;
    }
    private static function digest(mixed $value):string{return hash('sha256',json_encode(self::canonical($value),JSON_THROW_ON_ERROR));}
    private static function stable(array $value):string{return json_encode(self::canonical($value),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private function plan(array $state,array $actor,string $market,string $time):array
    {
        $ids=self::scope($state,$actor);$all=in_array('SUPER_ADMIN',$actor['roles']??[],true);$root=$all?'*':$actor['businessAccountId'];$now=$this->now();$evidence=[];$updates=[];$effective=[];$after=[];
        $catalog=$state['issueCatalog']??IssueCatalog::seed();$raw=$catalog['markets'][$market];$auto=(bool)($state['lotteryManagement'][$market]['autoMode']??false);
        foreach($ids as $owner){
            $business=OpeningTimePolicy::business($state,$owner);$rawSettings=$business['issueSettings']??[];$snapshot=AccountStore::snapshot($state,$owner);$settings=$rawSettings;
            // AccountStore supplies display defaults; preserve whether Macau was explicitly saved.
            $settings['personalOpeningConfigured']=array_key_exists('personalOpeningConfigured',$rawSettings)?(bool)$rawSettings['personalOpeningConfigured']:array_key_exists('macau',$rawSettings);
            $view=IssueSchedule::project($snapshot,$market,$now);$current=null;
            foreach($view['items'] as $r)if($r['issueNumber']===$view['current'])$current=$r;
            $evidence[$owner]=['parentId'=>AccountDirectory::find($state,$owner)['parentId']??null,'settings'=>$settings,'resolved'=>$snapshot['_openingTimes'],
                'current'=>$view['current'],'status'=>$current['status']??null,'openAt'=>$current['openAt']??null];
            $freezes=$settings['openingFreezes'][$market]??[];
            if($auto)$freezes=OpeningTimePolicy::freeze($snapshot,$market,$now);
            $settings['openingFreezes'][$market]=$freezes;
            $settings['marketOverrides'][$market]=['openTime'=>$time,'source'=>'ORGANIZATION','scopeRoot'=>$root];
            if($market==='MACAU'){
                // A Macau organization decision is also an explicit personal
                // value for each account in the affected scope.
                $settings['macau']=$time;
                $settings['personalOpeningConfigured']=true;
            }else{
                $settings['hongkong']=$time;
                // Do not materialize AccountStore's display default as a
                // personal Macau override while changing Hong Kong.  Without
                // this cleanup a newly-added descendant can lose its inherited
                // organization Macau time (for example 18:30 -> 17:30).
                if(($settings['personalOpeningConfigured']??false)!==true)unset($settings['macau']);
            }
            $settings['revision']=(int)($settings['revision']??0)+1;
            $eligible=[];
            foreach($raw['items'] as $row){
                if($row['status']==='SETTLED'||!empty($row['numbers'])||IssueSchedule::timestamp($row['drawAt'])->getTimestamp()<=$now)continue;
                $policy=$snapshot['lotteryManagement'][$market]['managedIssues'][$row['issueNumber']]??null;
                if($row['issueNumber']!==$raw['current']&&!($policy['accountOpening']??false))continue;
                $prior=$policy['previousCurrent']??null;
                if($prior===null&&$view['current']!==null){$earlier=array_values(array_filter($raw['items'],fn($r)=>$r['issueNumber']<$row['issueNumber']));usort($earlier,fn($a,$b)=>strcmp($b['issueNumber'],$a['issueNumber']));$prior=$earlier[0]['issueNumber']??null;}
                $old=null;foreach($view['items'] as $r)if($r['issueNumber']===$row['issueNumber'])$old=$r;
                if($auto&&$old&&isset($old['openAt'])&&IssueSchedule::timestamp($old['openAt'])->getTimestamp()<=$now){
                    $settings['openingFreezes'][$market][$row['issueNumber']]=$old['openAt'];$after[]=$row['issueNumber'];
                }else{unset($settings['openingFreezes'][$market][$row['issueNumber']]);$effective[]=$row['issueNumber'];}
                $settings['openingManagedIssues'][$market][$row['issueNumber']]=['accountOpening'=>true,'previousCurrent'=>$prior,'revision'=>($settings['openingManagedIssues'][$market][$row['issueNumber']]['revision']??0)+1];
                $eligible[]=$row['issueNumber'];
            }
            if(!$eligible)$after[]=$raw['current'];
            $updates[$owner]=$settings;
        }
        sort($effective,SORT_STRING);sort($after,SORT_STRING);
        $fence=hash('sha256',self::stable(['actor'=>[$actor['login'],$actor['roles'],$actor['permissions']??[],$root],'members'=>$evidence,'rules'=>$state['openingTimeRules']??[],
            'management'=>$state['lotteryManagement']??[],'catalog'=>$catalog]));
        return ['updates'=>$updates,'ids'=>$ids,'root'=>$root,'fence'=>$fence,'dto'=>['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'openTime'=>$time,'affectedAccounts'=>count($ids),'allAccounts'=>$all,
            'autoMode'=>$auto,'effectiveIssueNumber'=>$effective[0]??null,'effectiveAfterIssue'=>$effective?null:($after[0]??null),'expiresAt'=>gmdate(DATE_ATOM,$now+120)]];
    }
    public function current(string $token,string $market):array
    {
        $state=$this->store->read();$actor=self::actor($state,$token);$all=in_array('SUPER_ADMIN',$actor['roles']??[],true);$root=$all?'*':$actor['businessAccountId'];
        $rule=$state['openingTimeRules'][$market][$root]??null;$owner=$all?AccountDirectory::primary($state)['id']:$root;
        return ['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'openTime'=>$rule['openTime']??OpeningTimePolicy::resolve($state,$owner,$market)['openTime'],'canManage'=>true,'allAccounts'=>$all,'affectedAccounts'=>count(self::scope($state,$actor))];
    }
    public function preview(string $token,string $market,mixed $time):array
    {
        $state=$this->store->read();$actor=self::actor($state,$token);$time=IssueSchedule::clock($time);$plan=$this->plan($state,$actor,$market,$time);
        $payload=['actor'=>$actor['login'],'session'=>hash('sha256',$token),'market'=>$market,'openTime'=>$time,'fence'=>$plan['fence'],'expires'=>$this->now()+120,'nonce'=>bin2hex(random_bytes(16))];
        $encoded=self::base64(json_encode($payload,JSON_THROW_ON_ERROR));return $plan['dto']+['previewToken'=>$encoded.'.'.self::base64(hash_hmac('sha256',$encoded,self::key($state,$actor),true))];
    }
    public function apply(string $token,string $market,array $input,string $ip):array
    {
        $readState=$this->store->read();$readActor=self::actor($readState,$token);
        if(array_diff(array_keys($input),['openTime','previewToken']))throw new \InvalidArgumentException('统一时间请求包含未知字段');
        $time=IssueSchedule::clock($input['openTime']??null);$signed=$input['previewToken']??null;
        if(!is_string($signed)||strlen($signed)>4096||!preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/D',$signed,$parts))throw new \InvalidArgumentException('请先预览影响范围');
        $readKey=hash('sha256',$readActor['login'].':'.$signed);$readReceipt=$readState['openingTimeReceipts'][$readKey]??null;
        if($readReceipt!==null){if(($readReceipt['market']??null)!==$market||($readReceipt['openTime']??null)!==$time)throw new AccountException('OPENING_PREVIEW_CHANGED','预览内容已变化，请重新预览',409);return $readReceipt['result'];}
        $result=[];
        $this->store->update(function($state)use($token,$market,$time,$signed,$parts,$ip,&$result){
            $actor=self::actor($state,$token);$key=hash('sha256',$actor['login'].':'.$signed);$receipt=$state['openingTimeReceipts'][$key]??null;
            if($receipt){if($receipt['market']!==$market||$receipt['openTime']!==$time)throw new AccountException('OPENING_PREVIEW_CHANGED','预览内容已变化，请重新预览',409);$result=$receipt['result'];return $state;}
            if(!hash_equals(self::base64(hash_hmac('sha256',$parts[1],self::key($state,$actor),true)),$parts[2]))throw new AccountException('OPENING_PREVIEW_CHANGED','预览校验失败，请重新预览',409);
            $decoded=base64_decode(strtr($parts[1],'-_','+/'),true);$payload=json_decode($decoded,true,32,JSON_THROW_ON_ERROR);
            if(($payload['actor']??null)!==$actor['login']||($payload['session']??null)!==hash('sha256',$token)||($payload['market']??null)!==$market||($payload['openTime']??null)!==$time||($payload['expires']??0)<=$this->now())throw new AccountException('OPENING_PREVIEW_CHANGED','预览已失效，请重新预览',409);
            $plan=$this->plan($state,$actor,$market,$time);
            if(!hash_equals($payload['fence']??'',$plan['fence']))throw new AccountException('OPENING_PREVIEW_CHANGED','账户范围、时间设置或期次已变化，请重新预览',409);
            foreach($plan['updates'] as $owner=>$settings){
                if($owner===AccountDirectory::primary($state)['id'])$state['issueSettings']=$settings;else $state['accountBusiness'][$owner]['issueSettings']=$settings;
            }
            // A newer ancestor-wide decision replaces old nested defaults; future personal edits remain explicit.
            foreach($state['openingTimeRules'][$market]??[] as $scope=>$rule)if($scope===$plan['root']||in_array($scope,$plan['ids'],true)||$plan['root']==='*')unset($state['openingTimeRules'][$market][$scope]);
            $state['openingTimeRules'][$market][$plan['root']]=['openTime'=>$time,'revision'=>(int)($state['openingTimeRevision']??0)+1,'updatedAt'=>gmdate(DATE_ATOM,$this->now()),'actor'=>$actor['login']];$state['openingTimeRevision']=(int)($state['openingTimeRevision']??0)+1;
            $result=$plan['dto'];unset($result['expiresAt']);
            $state['adminAudit'][]=['id'=>'opening_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'action'=>'LOTTERY_OPENING_UNIFIED','entityId'=>$plan['root'],'createdAt'=>gmdate(DATE_ATOM,$this->now()),'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null,'context'=>['lotteryCode'=>$market,'openTime'=>$time,'affectedAccounts'=>count($plan['ids'])]];
            $state['openingTimeReceipts'][$key]=['market'=>$market,'openTime'=>$time,'result'=>$result];$state['openingTimeReceipts']=array_slice($state['openingTimeReceipts'],-300,null,true);return $state;
        });return $result;
    }
    public function handle(string $token,string $method,string $path,array $input,array $query,string $ip):array
    {
        self::actor($this->store->read(),$token);
        if(!preg_match('#^(MACAU|HONGKONG|HONG_KONG)(/preview)?$#D',$path,$match))throw new AccountException('NOT_FOUND','组织开盘时间路径不存在',404);
        $market=AdminLotterySources::market($match[1]);$preview=isset($match[2]);
        if(array_diff(array_keys($query),$preview?['openTime']:[]))throw new \InvalidArgumentException('统一时间查询包含未知字段');
        if($method==='GET')return $preview?$this->preview($token,$market,$query['openTime']??null):$this->current($token,$market);
        if($method==='PUT'&&!$preview)return $this->apply($token,$market,$input,$ip);
        throw new AccountException('METHOD_NOT_ALLOWED','组织开盘时间不支持此方法',405);
    }
}
