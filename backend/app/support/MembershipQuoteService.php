<?php
namespace app\support;

/** Read-only reference quotes. No entitlement, wallet or payment mutation belongs here. */
final class MembershipQuoteService
{
    private const POLICY = [
        'id'=>'REFERENCE_REMAINING_TIME_V1', 'sourceVerified'=>false,
        'description'=>'按当前目录单期价格与剩余时长估算抵扣；可使用本地账号钱包锁价购买，非外部支付',
        'creditFormula'=>'currentCatalogPrice * remainingMicroseconds / currentPlanDurationMicroseconds',
        'rewardFormula'=>'paymentAmount * (self ? accountRewardRate : max(0, payerRewardRate - accountRewardRate)) / 100',
        'rounding'=>'HALF_UP_TO_CENT', 'timeZone'=>'Asia/Shanghai',
        'newMembership'=>'DEMO/TRIAL/expired: no credit, starts at quotation time; local policy',
        'upgradeLimit'=>'Remaining term must not exceed one current catalog period',
    ];

    public function __construct(private JsonStore $store, private ?string $catalogPath=null) {}

    private static function invalid(string $code='MEMBERSHIP_DATA_INCOMPLETE', string $message='账户套餐资料不完整，暂时无法报价'): never
    { throw new AccountException($code,$message,409); }

    private static function stamp(\DateTimeImmutable $date): string
    { return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d\TH:i:s.uP'); }

    private static function date(mixed $value): \DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}|T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d))$/D',$value))self::invalid();
        try {
            $date=new \DateTimeImmutable($value,new \DateTimeZone(getenv('APP_TIMEZONE')?:'Asia/Shanghai'));
            $errors=\DateTimeImmutable::getLastErrors();
            if($errors&&($errors['warning_count']||$errors['error_count']))self::invalid();
            if((int)$date->format('Y')<1970||(int)$date->format('Y')>9998)self::invalid();
            return $date;
        } catch(AccountException $error) { throw $error; }
        catch(\Exception) { self::invalid(); }
    }

    private static function micros(\DateTimeImmutable $date): int
    { return $date->getTimestamp()*1000000+(int)$date->format('u'); }

    private static function money(int $cents): string
    { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }

    private static function cents(mixed $value): int
    {
        if(!is_string($value)||!preg_match('/^(?:0|[1-9]\d{0,7})\.\d{2}$/D',$value))self::invalid('MEMBERSHIP_CATALOG_INVALID','参考套餐目录不完整');
        [$whole,$fraction]=explode('.',$value);return (int)$whole*100+(int)$fraction;
    }

    private static function rate(mixed $value): int
    {
        if((!is_int($value)&&!is_float($value)&&!is_string($value))||!preg_match('/^(?:0|[1-9]\d{0,2})(?:\.\d{1,2})?$/D',(string)$value))self::invalid('MEMBERSHIP_REWARD_RATE_INVALID','返利比例资料无效，暂时无法报价');
        $parts=explode('.',(string)$value);$rate=(int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');
        if($rate>10000)self::invalid('MEMBERSHIP_REWARD_RATE_INVALID','返利比例资料无效，暂时无法报价');
        return $rate;
    }

    /** Long multiplication keeps the remainder bounded; no floating point or cents*microseconds overflow. */
    private static function proportional(int $amount,int $numerator,int $denominator): int
    {
        if($amount<0||$numerator<0||$numerator>$denominator||$denominator<=0)self::invalid();
        $whole=0;$remainder=0;
        foreach(str_split((string)$amount) as $digit){
            $remainder=$remainder*10+$numerator*(int)$digit;
            $whole=$whole*10+intdiv($remainder,$denominator);$remainder%=$denominator;
        }
        return $whole+($remainder>=intdiv($denominator,2)+$denominator%2?1:0);
    }

    private function catalog(array $state): array
    {
        $catalog=(new MembershipCatalog($this->catalogPath))->read($state);
        $catalog['plans']=MembershipCatalog::publicPlans($catalog);
        return $catalog;
    }

    private static function metadata(array $catalog): array
    { return array_intersect_key($catalog,array_flip(['catalogVersion','catalogMode','observedAt','updatedAt']))+['paymentAvailable'=>true,'paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'intentRequired'=>true,'quotePolicy'=>self::POLICY]; }

    private static function record(array $state,string $id): ?array
    {
        if((array_key_exists('identity',$state)&&!is_array($state['identity']))||(array_key_exists('accounts',$state)&&!is_array($state['accounts'])))self::invalid();
        $primary=AccountDirectory::primary($state);
        if(!is_string($primary['id']??null)||$primary['id']==='')self::invalid();
        $accounts=$state['accounts']??[];
        if($primary['id']===$id)$row=$primary;
        elseif(array_key_exists($id,$accounts))$row=$accounts[$id];
        else return null;
        if(!is_array($row)||($row['id']??null)!==$id)self::invalid();
        return $row;
    }

    private static function identity(array $state,string $owner): array
    {
        $row=self::record($state,$owner);
        if(!$row||($row['status']??null)!=='ACTIVE')throw new AccountException('AUTH_REQUIRED','账号不存在或已停用',401);
        return $row;
    }

    private static function publicPayer(array $row): array
    {
        foreach(['id','login','displayName'] as $key)if(!is_string($row[$key]??null)||trim($row[$key])==='')self::invalid();
        return array_intersect_key($row,array_flip(['id','login','displayName']))+['rewardRate'=>self::money(self::rate($row['rewardRate']??null))];
    }

    private static function wallet(array $state,string $owner): int
    {
        if(array_key_exists('walletBalances',$state)&&!is_array($state['walletBalances']))self::invalid('MEMBERSHIP_WALLET_INVALID','钱包余额资料无效，暂时无法报价');
        $balances=$state['walletBalances']??[];
        if(!array_key_exists($owner,$balances))return 0;
        if(!is_int($balances[$owner])||$balances[$owner]<0)self::invalid('MEMBERSHIP_WALLET_INVALID','钱包余额资料无效，暂时无法报价');
        return $balances[$owner];
    }

    private function context(array $state,string $owner,string $target): array
    {
        $payer=self::identity($state,$owner);$id=$target==='self'?$owner:$target;
        $account=$id===$owner?$payer:self::record($state,$id);
        if(!$account||($id!==$owner&&($account['parentId']??null)!==$owner)||($account['status']??null)==='DELETED')throw new AccountException('INVITE_NOT_FOUND','邀请账号不存在',404);
        if(($account['status']??null)==='DISABLED')throw new AccountException('MEMBERSHIP_TARGET_DISABLED','账号已停用，无法报价',409);
        if(($account['status']??null)!=='ACTIVE')self::invalid();
        $publicPayer=self::publicPayer($payer);$publicAccount=self::publicPayer($account);
        $wallet=self::wallet($state,$owner);
        $rate=$id===$owner?self::rate($payer['rewardRate']):max(0,self::rate($payer['rewardRate'])-self::rate($account['rewardRate']));
        return [$account,$publicAccount,$publicPayer,$wallet,$rate];
    }

    private static function membership(array $account,array $plans,\DateTimeImmutable $now): array
    {
        $status=$account['membershipStatus']??null;
        if(!in_array($status,['DEMO','TRIAL','PAID','EXPIRED'],true))self::invalid();
        $expires=null;
        if(array_key_exists('expiresAt',$account)&&$account['expiresAt']!==null)$expires=self::date($account['expiresAt']);
        if(in_array($status,['PAID','TRIAL','EXPIRED'],true)&&!$expires)self::invalid();
        if($status==='EXPIRED'&&$expires>$now)self::invalid();
        $code=$account['planCode']??null;
        if($code!==null&&(!is_string($code)||$code===''))self::invalid();
        $plan=null;foreach($plans as $candidate)if($candidate['planCode']===$code){$plan=$candidate;break;}
        if($status==='PAID'&&(!$plan||$plan['planCode']==='TRIAL'))self::invalid('MEMBERSHIP_CURRENT_PLAN_UNKNOWN','当前付费套餐无法识别，请先核对套餐资料');
        $activePaid=$status==='PAID'&&$expires>$now;
        return [$plan,$expires,$activePaid];
    }

    private static function currentFields(array $account,?array $current): array
    {
        return ['planCode'=>$current['planCode']??(is_string($account['planCode']??null)?$account['planCode']:null),
            'planName'=>$current['planName']??(is_string($account['planName']??null)?$account['planName']:null)];
    }

    public function plans(string $owner): array
    {
        $state=$this->store->read();self::identity($state,$owner);$catalog=$this->catalog($state);
        return self::metadata($catalog)+['plans'=>$catalog['plans']];
    }

    /** Source-compatible public catalog: the published client consumes a bare array. */
    public function sourcePlans(string $owner): array
    {
        $catalog=$this->plans($owner);
        return array_map(static function(array $plan): array {
            $plan['price']=(float)$plan['price'];
            return $plan;
        },$catalog['plans']);
    }

    public function options(string $owner,string $target,?\DateTimeImmutable $clock=null): array
    {
        $state=$this->store->read();[$account,$publicAccount,$payer,$wallet]=$this->context($state,$owner,$target);$catalog=$this->catalog($state);
        $now=$clock??new \DateTimeImmutable('now',new \DateTimeZone('Asia/Shanghai'));
        $activePaid=false;$reason=null;$code=null;$plans=[];$current=null;
        try {
            [$current,$expires,$activePaid]=self::membership($account,$catalog['plans'],$now);
            $plans=array_values(array_filter($catalog['plans'],fn($plan)=>$plan['active']&&$plan['planCode']!=='TRIAL'&&(!$activePaid||$plan['planCode']===$current['planCode']||self::cents($plan['price'])>self::cents($current['price']))));
        } catch(AccountException $error) { $reason=$error->getMessage();$code=$error->errorCode; }
        $publicExpiry=null;try{if($account['expiresAt']??null)$publicExpiry=self::stamp(self::date($account['expiresAt']));}catch(AccountException){}
        $publicAccount+=self::currentFields($account,$current)+['expiresAt'=>$publicExpiry];
        $revisions=[];foreach((new MembershipCatalog($this->catalogPath))->read($state)['plans'] as $p)$revisions[$p['planCode']]=$p['revision'];
        foreach($plans as &$p)$p['revision']=$revisions[$p['planCode']]??0;unset($p);
        return self::metadata($catalog)+['account'=>$publicAccount,'payer'=>$payer,'walletAmount'=>self::money($wallet),'asOf'=>self::stamp($now),'plans'=>$plans,'activePaid'=>$activePaid,'unavailableReason'=>$reason,'unavailableCode'=>$code,
            'paymentAvailable'=>true,'paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'intentRequired'=>true,
            'membershipRevision'=>(int)($account['membershipRevision']??$account['revision']??1)];
    }

    public function quote(string $owner,string $target,mixed $planCode,?\DateTimeImmutable $clock=null): array
    {
        return (new MembershipPurchaseService($this->store,$this->catalogPath))->preview($owner,$target,$planCode,$clock);
    }

}
