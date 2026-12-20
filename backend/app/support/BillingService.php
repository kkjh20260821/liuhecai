<?php
namespace app\support;

/** Account-scoped local billing simulator. No payment provider is contacted. */
final class BillingService
{
    private ?NormalizedBillingRepository $normalized=null;
    public function __construct(private JsonStore $store) { if($store instanceof MySqlStore&&$store->normalizedBillingReady())$this->normalized=new NormalizedBillingRepository($store); }
    private function mirror(array $state): void { $this->normalized?->mirror($state); }

    private static function demoMode(): bool { return getenv('BILLING_DEMO_MODE')==='true'; }
    private static function money(int $cents): string { return number_format($cents/100,2,'.',''); }
    private static function cents(mixed $value): int
    {
        if(!is_string($value)&&!is_int($value))throw new \InvalidArgumentException('金额格式无效');
        if(!preg_match('/^(0|[1-9]\d{0,9})(?:\.(\d{1,2}))?$/D',(string)$value))throw new \InvalidArgumentException('金额须为 0.01 至 10000000.00');
        [$whole,$fraction]=array_pad(explode('.',(string)$value,2),2,'');
        $amount=(int)$whole*100+(int)str_pad($fraction,2,'0');
        if($amount<1||$amount>1000000000)throw new \InvalidArgumentException('金额须为 0.01 至 10000000.00');
        return $amount;
    }
    private static function plans(): array
    {
        $raw=getenv('DEMO_BILLING_PLANS');
        if($raw===false||trim($raw)==='')return [];
        $items=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($items)||!array_is_list($items)||count($items)>20)throw new \RuntimeException('DEMO_BILLING_PLANS must be a JSON array of at most 20 plans');
        $plans=[];$codes=[];
        foreach($items as $item){
            if(!is_array($item)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',(string)($item['code']??''))||isset($codes[$item['code']]))throw new \RuntimeException('Invalid demo billing plan code');
            $name=$item['name']??null;$price=$item['priceCents']??null;$days=$item['serviceDays']??null;
            if(!is_string($name)||trim($name)===''||mb_strlen($name)>64||!is_int($price)||$price<1||$price>1000000000||!is_int($days)||$days<1||$days>3650)throw new \RuntimeException('Invalid demo billing plan fields');
            $codes[$item['code']]=true;
            $plans[]=['code'=>$item['code'],'name'=>$name,'price'=>self::money($price),'priceCents'=>$price,'serviceDays'=>$days,'enabled'=>($item['enabled']??true)===true,'label'=>'本地演示'];
        }
        return array_values(array_filter($plans,fn($p)=>$p['enabled']));
    }
    private static function identity(array $state,string $owner,bool $allowExpired=false): array
    {
        $row=AccountDirectory::find($state,$owner);
        if(!$row||($row['status']??'ACTIVE')!=='ACTIVE')throw new BillingException('AUTH_REQUIRED','账号不存在或已停用',401);
        if(!$allowExpired&&AccountDirectory::expired($row))throw new BillingException('MEMBERSHIP_EXPIRED','当前权益已到期',403);
        return $row;
    }
    private static function balance(array $state,string $owner): int { return max(0,(int)($state['walletBalances'][$owner]??0)); }
    private static function requestKey(string $owner,string $key): string
    {
        if(!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$key))throw new \InvalidArgumentException('缺少或无效的 Idempotency-Key');
        return hash('sha256',$owner.'|'.$key);
    }
    private static function appendEvent(array &$state,string $owner,string $type,int $amount,int $before,string $reference,string $description,array $metadata=[]): array
    {
        $after=in_array($type,['DEMO_CREDIT','REBATE','DOWNLINE_TRANSFER_IN'],true)?$before+$amount:$before-$amount;
        if($after<0)throw new BillingException('INSUFFICIENT_FUNDS','钱包余额不足');
        $state['walletBalances'][$owner]=$after;
        $event=['id'=>'wallet_'.bin2hex(random_bytes(12)),'ownerId'=>$owner,'type'=>$type,'amount'=>self::money($amount),
            'balanceBefore'=>self::money($before),'balanceAfter'=>self::money($after),'referenceId'=>$reference,
            'description'=>$description,'createdAt'=>date(DATE_ATOM)]+$metadata;
        $state['walletLedger'][]=$event;
        return $event;
    }
    public function summary(string $owner): array
    {
        $state=$this->store->read();$identity=self::identity($state,$owner,true);$balance=$this->normalized?->balance($owner)??self::balance($state,$owner);
        $events=$this->normalized?->events($owner)??array_values(array_filter($state['walletLedger']??[],fn($event)=>($event['ownerId']??'')===$owner));
        usort($events,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??'')?:strcmp($b['id']??'',$a['id']??''));
        return ['walletAmount'=>self::money($balance),'demoMode'=>self::demoMode(),'paymentProviderConfigured'=>false,
            'plans'=>self::plans(),'planName'=>$identity['planName']??(($identity['membershipStatus']??'DEMO')==='TRIAL'?'试用':'演示套餐'),
            'membership'=>['status'=>AccountDirectory::expired($identity)?'EXPIRED':($identity['membershipStatus']??'DEMO'),
                'expiresAt'=>$identity['expiresAt']??null], 'payments'=>$events];
    }
    /** Complete, account-scoped list. Local event fields are not source payment semantics. */
    public function rewardEntries(string $owner): array
    {
        $state=$this->store->read();self::identity($state,$owner,true);
        $rows=$this->normalized?->events($owner)??array_values(array_filter($state['walletLedger']??[],fn($event)=>($event['ownerId']??'')===$owner));
        usort($rows,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??'')?:strcmp($b['id']??'',$a['id']??''));
        $fields=array_flip(['id','type','amount','balanceBefore','balanceAfter','referenceId','description','createdAt']);
        return array_map(fn($row)=>array_intersect_key($row,$fields),$rows);
    }
    public function rewards(string $owner,array $query=[]): array
    {
        $state=$this->store->read();self::identity($state,$owner,true);
        $page=$query['page']??1;if(!is_scalar($page)||!preg_match('/^[1-9]\d{0,5}$/D',(string)$page))throw new \InvalidArgumentException('页码无效');
        if($this->normalized)return $this->normalized->rewards($owner,(int)$page);
        $rows=array_values(array_filter($state['walletLedger']??[],fn($event)=>($event['ownerId']??'')===$owner));
        usort($rows,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??'')?:strcmp($b['id']??'',$a['id']??''));
        $total=count($rows);$pages=max(1,(int)ceil($total/10));$page=min((int)$page,$pages);
        $rewardRows=array_values(array_filter($rows,fn($row)=>($row['type']??'')==='REBATE'));
        $totalCents=0;foreach($rewardRows as $row)$totalCents+=self::cents($row['amount']);
        return ['items'=>array_slice($rows,($page-1)*10,10),'total'=>$total,'page'=>$page,'pages'=>$pages,
            'rewardCount'=>count($rewardRows),'totalAmount'=>self::money($totalCents),'walletAmount'=>self::money(self::balance($state,$owner)),
            'available'=>self::demoMode()];
    }
    /** Subscription orders are not wallet credits, transfers or rebate events. */
    public function subscriptionOrders(string $owner): array
    {
        $state=$this->store->read();self::identity($state,$owner,true);$rows=[];
        $events=[];
        foreach($state['walletLedger']??[] as $event){
            if(($event['ownerId']??'')===$owner&&($event['type']??'')==='SUBSCRIPTION_PURCHASE')$events[$event['referenceId']??''][]=$event;
        }
        foreach($state['subscriptions']??[] as $subscription){
            if(($subscription['ownerId']??'')!==$owner)continue;
            $id=(string)($subscription['id']??'');$matches=$events[$id]??[];
            $amount=null;$confirmed=false;
            try{
                $price=self::cents($subscription['price']??null);$amount=self::money($price);
                $confirmed=count($matches)===1&&self::cents($matches[0]['amount']??null)===$price;
            }catch(\InvalidArgumentException){}
            $completed=$confirmed?($matches[0]['createdAt']??null):null;
            if(!is_string($completed)||strtotime($completed)===false){$completed=null;$confirmed=false;}
            $rows[]=['id'=>$id,'orderNo'=>$id,'planName'=>$subscription['planName']??'—','amount'=>$amount,
                'status'=>$confirmed?'SUCCESS':'UNKNOWN','completedAt'=>$completed,'createdAt'=>$subscription['createdAt']??null,
                'simulated'=>true,'origin'=>'LOCAL_BILLING_DEMO'];
        }
        foreach($state['membershipPurchases']??[] as $purchase){
            if(($purchase['payerId']??$purchase['beneficiaryId']??null)!==$owner)continue;
            $r=$purchase['response']??[];
            $rows[]=['id'=>$purchase['purchaseId']??$r['purchaseId']??'', 'orderNo'=>$purchase['purchaseId']??$r['orderNo']??'',
                'planName'=>$r['targetPlanName']??$r['planName']??'—','amount'=>$r['planPrice']??'0.00','status'=>'SUCCESS',
                'completedAt'=>$purchase['committedAt']??null,'createdAt'=>$purchase['committedAt']??null,'simulated'=>false,
                'origin'=>$purchase['origin']??'LOCAL_WALLET_PURCHASE','paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,
                'action'=>$r['action']??null,'account'=>$r['account']??null,'creditAmount'=>$r['creditAmount']??'0.00',
                'paymentAmount'=>$r['paymentAmount']??'0.00','rewardAmount'=>$r['rewardAmount']??'0.00','netCost'=>$r['netCost']??null,
                'expiresAt'=>$r['expiresAt']??null];
        }
        usort($rows,fn($a,$b)=>(strtotime($b['createdAt']??'')?:0)<=>(strtotime($a['createdAt']??'')?:0)?:strcmp($b['id'],$a['id']));
        return $rows;
    }
    public function eventsRevision(string $owner): string
    {
        if($this->normalized)return $this->normalized->revision($owner);
        $state=$this->store->read();self::identity($state,$owner,true);$ids=[];
        foreach($state['walletLedger']??[] as $event)if(($event['ownerId']??'')===$owner)$ids[]=(string)($event['id']??'');
        sort($ids,SORT_STRING);
        return hash('sha256',json_encode($ids,JSON_THROW_ON_ERROR));
    }
    public function rewardDetail(string $owner,string $eventId): array
    {
        $state=$this->store->read();self::identity($state,$owner,true);
        if(!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$eventId))throw new \InvalidArgumentException('流水编号无效');
        if($this->normalized){$detail=$this->normalized->detail($owner,$eventId);if($detail)return $detail;throw new BillingException('REWARD_EVENT_NOT_FOUND','钱包流水不存在',404);}
        foreach($state['walletLedger']??[] as $event){
            if(($event['ownerId']??'')===$owner&&($event['id']??'')===$eventId){
                return array_intersect_key($event,array_flip(['id','type','amount','balanceBefore','balanceAfter','referenceId','description','createdAt']));
            }
        }
        throw new BillingException('REWARD_EVENT_NOT_FOUND','钱包流水不存在',404);
    }
    public function transferToChild(string $owner,string $childId,array $input,string $key): array
    {
        if(!self::demoMode())throw new BillingException('DEMO_BILLING_DISABLED','本地演示钱包未启用',501);
        if(!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$childId))throw new \InvalidArgumentException('下级账号编号无效');
        $amount=self::cents($input['amount']??null);$remark=$input['remark']??'';
        if(!is_string($remark)||mb_strlen(trim($remark))>200)throw new \InvalidArgumentException('备注不能超过 200 字');
        $remark=trim($remark);$receiptKey=self::requestKey($owner,$key);
        $hash=hash('sha256',json_encode(['DOWNLINE_TRANSFER',$childId,$amount,$remark],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function(array $state)use($owner,$childId,$amount,$remark,$receiptKey,$hash,&$result){
            $parent=self::identity($state,$owner,false);$child=AccountDirectory::find($state,$childId);
            if(!$child||($child['parentId']??null)!==$owner||($child['status']??'ACTIVE')!=='ACTIVE')throw new BillingException('INVITE_NOT_FOUND','直属下级账号不存在',404);
            if(AccountDirectory::expired($child))throw new BillingException('MEMBERSHIP_EXPIRED','下级账号权益已到期',403);
            $receipt=$state['billingReceipts'][$receiptKey]??null;
            if($receipt){if(!hash_equals($receipt['hash'],$hash))throw new BillingException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同');$result=array_merge($receipt['response'], ['replayed'=>true]);return $state;}
            $beforeParent=self::balance($state,$owner);if($beforeParent<$amount)throw new BillingException('INSUFFICIENT_FUNDS','钱包余额不足，未转账');
            $reference='transfer_'.bin2hex(random_bytes(12));
            $out=self::appendEvent($state,$owner,'DOWNLINE_TRANSFER_OUT',$amount,$beforeParent,$reference,'转给直属下级 · '.$child['displayName'].($remark!==''?' · '.$remark:''));
            $beforeChild=self::balance($state,$childId);
            $in=self::appendEvent($state,$childId,'DOWNLINE_TRANSFER_IN',$amount,$beforeChild,$reference,'直属上级转入'.($remark!==''?' · '.$remark:''));
            $result=['referenceId'=>$reference,'ownerWalletAmount'=>self::money($state['walletBalances'][$owner]),'childWalletAmount'=>self::money($state['walletBalances'][$childId]),'debit'=>$out,'credit'=>$in,'simulated'=>true];
            $state['billingReceipts'][$receiptKey]=['ownerId'=>$owner,'hash'=>$hash,'response'=>$result];$this->mirror($state);return $state;
        });return $result;
    }
    public function demoCredit(string $owner,array $input,string $key): array
    {
        if(!self::demoMode())throw new BillingException('DEMO_BILLING_DISABLED','本地演示入账未启用',501);
        $amount=self::cents($input['amount']??null);$receiptKey=self::requestKey($owner,$key);
        $hash=hash('sha256',json_encode(['DEMO_CREDIT',$amount],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function(array $state)use($owner,$amount,$receiptKey,$hash,&$result){
            self::identity($state,$owner,true);
            $receipt=$state['billingReceipts'][$receiptKey]??null;
            if($receipt){if(!hash_equals($receipt['hash'],$hash))throw new BillingException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同');$result=array_merge($receipt['response'], ['replayed'=>true]);return $state;}
            $before=self::balance($state,$owner);$event=self::appendEvent($state,$owner,'DEMO_CREDIT',$amount,$before,'demo-credit','本地测试入账，不代表真实充值');
            $result=['walletAmount'=>self::money($state['walletBalances'][$owner]),'event'=>$event,'simulated'=>true];
            $state['billingReceipts'][$receiptKey]=['ownerId'=>$owner,'hash'=>$hash,'response'=>$result];$this->mirror($state);return $state;
        });return $result;
    }
    public function purchase(string $owner,array $input,string $key): array
    {
        if(!self::demoMode())throw new BillingException('PAYMENT_UNAVAILABLE','支付渠道尚未配置，未扣款',501);
        $code=$input['planCode']??null;if(!is_string($code)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$code))throw new \InvalidArgumentException('套餐编号无效');
        $plans=self::plans();$plan=null;foreach($plans as $candidate)if($candidate['code']===$code){$plan=$candidate;break;}
        if(!$plan)throw new BillingException('PLAN_UNAVAILABLE','套餐不存在或未启用',404);
        $receiptKey=self::requestKey($owner,$key);$hash=hash('sha256',json_encode(['PURCHASE',$code],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function(array $state)use($owner,$plan,$receiptKey,$hash,&$result){
            $identity=self::identity($state,$owner,true);
            // A trial created by the invitation flow has an entitlement binding,
            // but the local demo tool still needs to exercise its upgrade path.
            // Paid/previously purchased bindings remain owned by the locked
            // membership-purchase flow and are rejected as before.
            if(!empty($identity['activeMembershipBindingId'])){
                $binding=$state['membershipBindings'][$identity['activeMembershipBindingId']]??null;
                $trialBinding=is_array($binding)&&($binding['sourceType']??null)==='INVITE_REGISTRATION'&&($identity['membershipStatus']??null)==='TRIAL';
                if(!$trialBinding)throw new BillingException('MEMBERSHIP_MANAGED_BY_PURCHASES','该账号已由本地会员购买绑定管理，请使用续费入口',409);
            }
            $receipt=$state['billingReceipts'][$receiptKey]??null;
            if($receipt){if(!hash_equals($receipt['hash'],$hash))throw new BillingException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同');$result=array_merge($receipt['response'], ['replayed'=>true]);return $state;}
            $before=self::balance($state,$owner);$price=$plan['priceCents'];
            if($before<$price)throw new BillingException('INSUFFICIENT_FUNDS','钱包余额不足，未开通套餐');
            $now=time();$currentExpiry=isset($identity['expiresAt'])?strtotime($identity['expiresAt']):false;
            $start=max($now,$currentExpiry?:$now);$expires=$start+$plan['serviceDays']*86400;
            $reference='sub_'.bin2hex(random_bytes(12));
            $purchase=self::appendEvent($state,$owner,'SUBSCRIPTION_PURCHASE',$price,$before,$reference,'本地演示续费 · '.$plan['name']);
            $subscription=['id'=>$reference,'ownerId'=>$owner,'planCode'=>$plan['code'],'planName'=>$plan['name'],
                'price'=>$plan['price'],'startAt'=>date(DATE_ATOM,$start),'expiresAt'=>date(DATE_ATOM,$expires),'createdAt'=>date(DATE_ATOM)];
            $state['subscriptions'][]=$subscription;
            $identity['membershipStatus']='PAID';$identity['planName']=$plan['name'];$identity['expiresAt']=$subscription['expiresAt'];$identity['revision']=($identity['revision']??1)+1;
            AccountDirectory::save($state,$identity);
            $rebateEvent=null;$rate=(float)($identity['rewardRate']??0);$parentId=$identity['parentId']??null;
            if($parentId&&$rate>0){
                $parent=AccountDirectory::find($state,$parentId);
                if($parent){$rateUnits=(int)round($rate*100);$rebate=(int)floor(($price*$rateUnits+5000)/10000);
                    if($rebate>0)$rebateEvent=self::appendEvent($state,$parentId,'REBATE',$rebate,self::balance($state,$parentId),$reference,'本地演示返利 · '.$identity['displayName'],['rewardRateSnapshot'=>$rate]);}
            }
            $result=['subscription'=>$subscription,'walletAmount'=>self::money($state['walletBalances'][$owner]??0),
                'payment'=>$purchase,'rebate'=>$rebateEvent,'simulated'=>true];
            $state['billingReceipts'][$receiptKey]=['ownerId'=>$owner,'hash'=>$hash,'response'=>$result];$this->mirror($state);return $state;
        });return $result;
    }
}
