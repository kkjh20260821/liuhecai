<?php
namespace app\support;

/** Locked local-wallet membership purchase. All state changes use the root transaction. */
final class MembershipPurchaseService
{
    private const TZ='Asia/Shanghai';
    public function __construct(private JsonStore $store,private ?string $catalogPath=null) {}

    private static function now(): \DateTimeImmutable { return new \DateTimeImmutable('now',new \DateTimeZone(self::TZ)); }
    private static function stamp(\DateTimeImmutable $d): string { return $d->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d\TH:i:s.uP'); }
    private static function date(mixed $v): ?\DateTimeImmutable {
        if($v===null||$v==='')return null;
        if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}|T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d))$/D',$v))throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','会员有效期资料不完整',409);
        try{$d=new \DateTimeImmutable($v,new \DateTimeZone(getenv('APP_TIMEZONE')?:self::TZ));$err=\DateTimeImmutable::getLastErrors();if($err&&($err['warning_count']||$err['error_count']))throw new \Exception();if((int)$d->format('Y')<1970||(int)$d->format('Y')>9998)throw new \Exception();return $d;}
        catch(\Throwable){throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','会员有效期资料不完整',409);}
    }
    private static function micros(\DateTimeImmutable $d): int { return $d->getTimestamp()*1000000+(int)$d->format('u'); }
    private static function money(int $c): string { if($c<0)throw new \LogicException('negative cents');return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT); }
    private static function cents(mixed $v): int {
        if(!is_string($v)||!preg_match('/^(?:0|[1-9]\d{0,8})\.\d{2}$/D',$v))throw new AccountException('MEMBERSHIP_CATALOG_INVALID','套餐金额无效',409);
        [$a,$b]=explode('.',$v);$n=(int)$a*100+(int)$b;if($n>9999999999)throw new AccountException('MEMBERSHIP_CATALOG_INVALID','套餐金额超出范围',409);return $n;
    }
    private static function rate(mixed $v): int {
        if((!is_int($v)&&!is_float($v)&&!is_string($v))||!preg_match('/^(?:0|[1-9]\d{0,2})(?:\.\d{1,2})?$/D',(string)$v))throw new AccountException('MEMBERSHIP_REWARD_RATE_INVALID','返利比例资料无效',409);$s=(string)$v;
        $p=explode('.',$s);$n=(int)$p[0]*100+(int)str_pad($p[1]??'',2,'0');if($n>10000)throw new AccountException('MEMBERSHIP_REWARD_RATE_INVALID','返利比例资料无效',409);return $n;
    }
    private static function proportional(int $amount,int $n,int $d): int {
        if($amount<0||$n<0||$d<=0||$n>$d)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','套餐抵扣资料无效',409);
        $whole=0;$remainder=0;
        foreach(str_split((string)$amount) as $digit){$remainder=$remainder*10+$n*(int)$digit;$whole=$whole*10+intdiv($remainder,$d);$remainder%=$d;}
        return $whole+($remainder>=intdiv($d,2)+($d%2)?1:0);
    }
    private static function requestId(mixed $v): string { if(!is_string($v)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$v))throw new \InvalidArgumentException('缺少或无效的请求编号');return $v; }
    private static function row(array $s,string $id): array {
        $a=AccountDirectory::find($s,$id);if(!$a||($a['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('AUTH_REQUIRED','账号不存在或已停用',401);return $a;
    }
    private static function payer(array $s,string $token): array {
        $auth=AuthService::resolveSnapshot($s,$token);if(!$auth)throw new AccountException('AUTH_REQUIRED','请先登录',401);return $auth['account'];
    }
    private static function target(array $s,string $payerId,string $target): array {
        $id=$target==='self'?$payerId:$target;
        if($id===$payerId)return self::row($s,$id);
        $a=AccountDirectory::find($s,$id);
        if(!$a||($a['status']??'ACTIVE')==='DELETED'||($a['parentId']??null)!==$payerId)throw new AccountException('INVITE_NOT_FOUND','邀请账号不存在',404);
        if(($a['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('MEMBERSHIP_TARGET_DISABLED','账号已停用，无法购买',409);
        return $a;
    }
    private function catalog(array $s): array { $c=(new MembershipCatalog($this->catalogPath))->read($s);return [$c,$c['plans']]; }
    private static function findPlan(array $plans,string $code,bool $allowInactive=false): array {
        foreach($plans as $p)if(($p['planCode']??null)===$code&&($allowInactive||($p['active']??false))&&$code!=='TRIAL')return $p;
        throw new AccountException('PLAN_UNAVAILABLE','套餐不存在或未启用',404);
    }
    private static function wallet(array $s,string $id): int { $v=$s['walletBalances'][$id]??0;if(!is_int($v)||$v<0)throw new AccountException('MEMBERSHIP_WALLET_INVALID','钱包余额资料无效',409);return $v; }
    /** Shared immutable format for paid purchases and free administrator trial invitations. */
    public static function snapshot(array $plan,array $catalog): array {
        $content=['planCode'=>$plan['planCode'],'planName'=>$plan['planName'],'price'=>$plan['price'],'durationDays'=>(int)$plan['durationDays'],
            'active'=>(bool)$plan['active'],'sortOrder'=>(int)$plan['sortOrder'],'rankingLimit'=>(int)$plan['rankingLimit'],
            'permissions'=>array_values($plan['permissions']),'catalogVersion'=>$catalog['catalogVersion'],'planRevision'=>(int)$plan['revision'],
            'sourceMode'=>$catalog['catalogMode'],'observedAt'=>$catalog['observedAt']??null];
        $hash=hash('sha256',json_encode($content,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
        return $content+['snapshotId'=>'snapshot_'.substr($hash,0,32),'contentHash'=>$hash,'createdAt'=>self::stamp(self::now())];
    }
    private static function coverageCredit(array $s,string $id,\DateTimeImmutable $now): array {
        $out=[];$total=0;
        foreach($s['membershipCostCoverage'][$id]??[] as $segment){
            if(!is_array($segment))continue;
            $retired=false;foreach($s['membershipCostCoverageEvents']??[] as $ev)if(($ev['segmentId']??null)===($segment['segmentId']??null)&&in_array(($ev['type']??''),['CARRIED_AS_CREDIT','ADMIN_REPLACEMENT_NO_CREDIT'],true)){$retired=true;break;}if($retired||($segment['status']??'ACTIVE')!=='ACTIVE')continue;
            $start=self::date($segment['startAt']??null);$end=self::date($segment['expiresAt']??null);if(!$start||!$end||$end<=$start)throw new AccountException('MEMBERSHIP_COVERAGE_INVALID','套餐抵扣资料无效',409);
            $remainingMicros=$now<$start?null:($now>=$end?0:(self::micros($end)-self::micros($now)));
            $components=[];
            foreach($segment['components']??[] as $component){$base=(int)($component['remainingCents']??$component['amountCents']??0);if($base<0)throw new AccountException('MEMBERSHIP_COVERAGE_INVALID','套餐抵扣资料无效',409);$value=$now<$start?$base:($remainingMicros===0?0:self::proportional($base,$remainingMicros,self::micros($end)-self::micros($start)));$origin=(string)($component['origin']??'');if(!in_array($origin,['LEGACY_ESTIMATE','WALLET_NET_PAYMENT'],true))throw new AccountException('MEMBERSHIP_COVERAGE_INVALID','抵扣来源无效',409);if($value){$components[]=['origin'=>$origin,'amountCents'=>$value];$total+=$value;}}
            if($components)$out[]=['segmentId'=>$segment['segmentId'],'components'=>$components];
        }
        return ['totalCents'=>$total,'segments'=>$out];
    }
    private function quoteFrom(array $s,string $payerId,string $targetKey,string $code,\DateTimeImmutable $now): array {
        $payer=self::row($s,$payerId);$target=self::target($s,$payerId,$targetKey);$id=$target['id'];[$catalog,$plans]=$this->catalog($s);$plan=self::findPlan($plans,$code);$planSnapshot=self::snapshot($plan,$catalog);
        $status=$target['membershipStatus']??'DEMO';if(!in_array($status,['DEMO','TRIAL','PAID','EXPIRED'],true))throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','会员有效期资料不完整',409);$exp=self::date($target['expiresAt']??null);if(in_array($status,['PAID','TRIAL','EXPIRED'],true)&&$exp===null)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','会员有效期资料不完整',409);if($status==='EXPIRED'&&$exp>$now)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','会员有效期资料不完整',409);$active=$status==='PAID'&&$exp!==null&&$exp>$now;
        $bindingId=$target['activeMembershipBindingId']??null;$binding=null;$current=null;
        if($bindingId!==null){$binding=$s['membershipBindings'][$bindingId]??null;if(!is_array($binding)||($binding['accountId']??null)!==$id)throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','当前会员绑定无效',409);$current=$s['membershipPlanSnapshots'][$binding['planSnapshotId']??'']??null;if(!is_array($current))throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','当前会员套餐快照缺失',409);}
        elseif(($target['membershipStatus']??null)==='PAID'){$codeNow=$target['planCode']??null;foreach($plans as $candidate)if(($candidate['planCode']??null)===$codeNow){$current=$candidate;break;}if(!$current)throw new AccountException('MEMBERSHIP_CURRENT_PLAN_UNKNOWN','当前付费套餐无法识别，请先核对套餐资料',409);}
        $price=self::cents($plan['price']);$credit=0;$components=[];$action='RENEWAL';$start=$now;$valuation='NONE';$segments=[];$legacyCarry=null;
        if($active){
            $currentPrice=self::cents($current['price']);
            if($code===$current['planCode']){$start=$exp;$valuation=$binding?'BOUND_COST_COVERAGE':'NONE';}
            elseif($price<=$currentPrice)throw new AccountException('MEMBERSHIP_DOWNGRADE_NOT_ALLOWED','当前套餐有效期内只支持升级；低价或同价的其他套餐请在到期后购买',409);
            else {
                $action='UPGRADE';$duration=(int)($current['durationDays']??0);if($duration<1||$duration>366)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','当前套餐周期无效',409);
                $remaining=self::micros($exp)-self::micros($now);$period=$duration*86400000000;if($remaining>$period)throw new AccountException('MEMBERSHIP_UPGRADE_PERIOD_UNSUPPORTED','剩余有效期超过一个套餐周期，暂时无法估算升级抵扣',409);
                if($binding){$creditData=self::coverageCredit($s,$id,$now);$credit=$creditData['totalCents'];$segments=$creditData['segments'];foreach($segments as $seg)foreach($seg['components'] as $part){$found=false;foreach($components as &$existing)if($existing['origin']===$part['origin']){$existing['amountCents']+=$part['amountCents'];$found=true;break;}unset($existing);if(!$found)$components[]=$part;}$valuation='BOUND_COST_COVERAGE';}
            else {if($remaining>$period)throw new AccountException('MEMBERSHIP_UPGRADE_PERIOD_UNSUPPORTED','旧会员剩余期限超过一个周期，无法可靠估价',409);$legacy=self::proportional($currentPrice,$remaining,$period);$credit=$legacy;$components=$legacy?[['origin'=>'LEGACY_ESTIMATE','amountCents'=>$legacy]]:[];$valuation='LEGACY_ESTIMATE';}
                if($credit>$price)throw new AccountException('CREDIT_EXCEEDS_TARGET','现有套餐抵扣价值超过目标套餐价格，请选择更高套餐或等待后重试',409);
            }
        }elseif(($target['membershipStatus']??null)==='PAID'&&!$current)throw new AccountException('MEMBERSHIP_CURRENT_PLAN_UNKNOWN','当前付费套餐无法识别，请先核对套餐资料',409);
         $payment=$price-$credit;$rewardRate=$id===$payerId?self::rate($payer['rewardRate']??null):max(0,self::rate($payer['rewardRate']??null)-self::rate($target['rewardRate']??null));$reward=self::proportional($payment,$rewardRate,10000);
        $expiry=$start->modify('+'.(int)$plan['durationDays'].' days');if((int)$expiry->format('Y')>9998)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','套餐有效期超出支持范围',409);
        $membershipRevision=(int)($target['membershipRevision']??$target['revision']??1);
        return ['account'=>['id'=>$id,'login'=>$target['login'],'displayName'=>$target['displayName']??$target['login']],
            'accountId'=>$id,'payerId'=>$payerId,'action'=>$action,'currentPlanCode'=>$active?($current['planCode']??$target['planCode']??null):null,'currentPlanName'=>$active?($current['planName']??$target['planName']??null):null,
            'targetPlanCode'=>$plan['planCode'],'targetPlanName'=>$plan['planName'],'planPrice'=>self::money($price),'creditAmount'=>self::money($credit),
            'paymentAmount'=>self::money($payment),'rewardAmount'=>self::money($reward),'netCost'=>self::money($payment-$reward),'rewardRate'=>self::money($rewardRate),
            'walletAmount'=>self::money(self::wallet($s,$payerId)),'walletVersion'=>(int)($s['walletVersions'][$payerId]??0),'canAfford'=>self::wallet($s,$payerId)>=$payment,
            'quotedAt'=>self::stamp($now),'expiresAt'=>self::stamp($expiry),'membershipRevision'=>$membershipRevision,'catalogVersion'=>$catalog['catalogVersion'],
            'catalogMode'=>$catalog['catalogMode'],'observedAt'=>$catalog['observedAt']??null,'updatedAt'=>$catalog['updatedAt']??null,
            'planRevision'=>(int)$plan['revision'],'planSnapshotId'=>$planSnapshot['snapshotId'],'planSnapshot'=>$planSnapshot,
            'valuationBasis'=>$valuation,'carriedCostComponents'=>$components,'carriedCoverageSegments'=>$segments,'legacyCarryCoverage'=>$legacyCarry,
            'paymentAvailable'=>true,'paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'intentRequired'=>true,
            'quotePolicy'=>['id'=>'LOCAL_WALLET_REMAINING_TIME_V1','sourceVerified'=>false,'rounding'=>'HALF_UP_TO_CENT','timeZone'=>self::TZ]];
    }
    private static function requestFingerprint(array $value): string { return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR)); }
    private static function appendEvent(array &$s,string $owner,string $type,int $amount,int $before,string $ref,string $desc): array {
        if($amount<=0)return [];$credit=in_array($type,['CONSUMPTION_REBATE','REFERRAL_REWARD','ADMIN_RECHARGE','DEMO_CREDIT','REBATE','DOWNLINE_TRANSFER_IN'],true);$after=$credit?$before+$amount:$before-$amount;if($after<0)throw new AccountException('INSUFFICIENT_FUNDS','钱包余额不足，未扣款',409);$s['walletBalances'][$owner]=$after;
        $e=['id'=>'wallet_'.bin2hex(random_bytes(12)),'ownerId'=>$owner,'type'=>$type,'amount'=>self::money($amount),'balanceBefore'=>self::money($before),'balanceAfter'=>self::money($after),'referenceId'=>$ref,'description'=>$desc,'createdAt'=>self::stamp(self::now()),'origin'=>'LOCAL_WALLET_PURCHASE','direction'=>$credit?'CREDIT':'DEBIT'];$s['walletLedger'][]=$e;return $e;
    }
    private function mirror(array $state): void { if($this->store instanceof MySqlStore){if(!$this->store->membershipPurchaseReady())throw new AccountException('PAYMENT_STORAGE_NOT_READY','购买数据表尚未迁移就绪',503);(new MembershipPurchaseRepository($this->store))->applyCurrentStateDelta($state);} }

    public function preview(string $owner,string $target,mixed $code,?\DateTimeImmutable $clock=null): array {
        $s=$this->store->read();if(!is_string($code)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$code))throw new AccountException('MEMBERSHIP_PLAN_INVALID','套餐编号无效',422);$who=self::row($s,$owner);$result=$this->quoteFrom($s,$who['id'],$target,$code,$clock??self::now());unset($result['planSnapshot'],$result['carriedCostComponents'],$result['carriedCoverageSegments']);return $result;
    }
    public function createIntent(string $token,string $target,array $input): array {
        $code=$input['planCode']??null;$request=self::requestId($input['requestId']??null);$catVersion=$input['catalogVersion']??null;$rev=$input['membershipRevision']??null;
        if(!is_string($code)||!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$code)||!is_string($catVersion)||!is_int($rev))throw new \InvalidArgumentException('报价请求字段无效');$result=[];
        $this->store->update(function(array $s)use($token,$target,$code,$request,$catVersion,$rev,&$result){$payer=self::payer($s,$token);$payerId=$payer['id'];$key=hash('sha256',$payerId.'|intent|'.$request);$finger=self::requestFingerprint([$target,$code,$catVersion,$rev]);$old=$s['membershipIntentReceipts'][$key]??null;if($old){if(!hash_equals($old['fingerprint'],$finger))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=array_merge($old['response'], ['replayed'=>true]);return $s;}$quote=$this->quoteFrom($s,$payerId,$target,$code,self::now());if($quote['catalogVersion']!==$catVersion)throw new AccountException('CATALOG_CHANGED','套餐目录已变化，请重新报价',409);if($quote['membershipRevision']!==$rev)throw new AccountException('MEMBERSHIP_CHANGED','会员状态已变化，请重新报价',409);$quoteId='quote_'.bin2hex(random_bytes(12));$quotedAt=self::date($quote['quotedAt']);$quote['quoteId']=$quoteId;$quote['requestId']=$request;$quote['validUntil']=self::stamp($quotedAt->modify('+120 seconds'));$quote['replayed']=false;$oldSnapshot=$s['membershipPlanSnapshots'][$quote['planSnapshotId']]??null;if($oldSnapshot&&($oldSnapshot['contentHash']??null)!==$quote['planSnapshot']['contentHash'])throw new AccountException('MEMBERSHIP_SNAPSHOT_CONFLICT','不可变套餐快照冲突',409);$s['membershipPlanSnapshots'][$quote['planSnapshotId']]=$oldSnapshot??$quote['planSnapshot'];$s['membershipPurchaseIntents'][$quoteId]=$quote+['beneficiaryId'=>$quote['accountId'],'consumedPurchaseId'=>null];$s['membershipIntentReceipts'][$key]=['fingerprint'=>$finger,'response'=>$quote,'quoteId'=>$quoteId];$result=$quote;$this->mirror($s);return $s;});return $result;
    }
    public function commit(string $token,string $target,array $input,string $header=''): array {
        $quoteId=$input['quoteId']??null;$request=self::requestId($input['requestId']??$header);if(array_diff(array_keys($input),['quoteId','requestId'])||!is_string($quoteId)||!preg_match('/^quote_[A-Za-z0-9_-]{10,}$/D',$quoteId))throw new \InvalidArgumentException('锁价提交字段无效');$result=[];
        $this->store->update(function(array $s)use($token,$target,$quoteId,$request,&$result){$payer=self::payer($s,$token);$payerId=$payer['id'];$key=hash('sha256',$payerId.'|purchase|'.$request);$finger=self::requestFingerprint([$target,$quoteId]);$receipt=$s['membershipPurchaseReceipts'][$key]??null;if($receipt){if(!hash_equals($receipt['fingerprint'],$finger))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=array_merge($receipt['response'], ['replayed'=>true]);$this->mirror($s);return $s;}
            $intent=$s['membershipPurchaseIntents'][$quoteId]??null;if(!is_array($intent)||($intent['payerId']??null)!==$payerId||($intent['beneficiaryId']??null)!==($target==='self'?$payerId:$target))throw new AccountException('QUOTE_NOT_FOUND','锁价报价不存在',404);
            if(!empty($intent['consumedPurchaseId'])){$p=$s['membershipPurchases'][$intent['consumedPurchaseId']]??null;if(!$p)throw new AccountException('MEMBERSHIP_PURCHASE_INVALID','购买记录缺失',409);$result=array_merge($p['response'], ['replayed'=>true]);$s['membershipPurchaseReceipts'][$key]=['fingerprint'=>$finger,'quoteId'=>$quoteId,'response'=>$result];$this->mirror($s);return $s;}
            if(self::date($intent['validUntil'])<=self::now())throw new AccountException('QUOTE_EXPIRED','锁价已过期，请重新报价',409);
            $targetRow=self::target($s,$payerId,$target);$cat=(new MembershipCatalog())->read($s);if($cat['catalogVersion']!==$intent['catalogVersion'])throw new AccountException('CATALOG_CHANGED','套餐目录已变化，请重新报价',409);$plan=self::findPlan($cat['plans'],$intent['targetPlanCode']);if((int)$plan['revision']!==(int)$intent['planRevision'])throw new AccountException('PLAN_CHANGED','套餐已变化，请重新报价',409);if((int)($targetRow['membershipRevision']??$targetRow['revision']??1)!==(int)$intent['membershipRevision'])throw new AccountException('MEMBERSHIP_CHANGED','会员状态已变化，请重新报价',409);
            $gross=self::cents($intent['paymentAmount']);$reward=self::cents($intent['rewardAmount']);$before=self::wallet($s,$payerId);if($before<$gross)throw new AccountException('INSUFFICIENT_FUNDS','钱包余额不足，未扣款',409);
            $purchaseId='purchase_'.bin2hex(random_bytes(12));$payerEvent=self::appendEvent($s,$payerId,'RENEWAL_PAYMENT',$gross,$before,$purchaseId,'套餐付款 · '.$intent['targetPlanName']);$cashEvent=null;if($reward>0){$type=$payerId===$targetRow['id']?'CONSUMPTION_REBATE':'REFERRAL_REWARD';$cashEvent=self::appendEvent($s,$payerId,$type,$reward,self::wallet($s,$payerId),$purchaseId,'本地购买奖励 · '.$intent['targetPlanName']);}if($gross>0||$reward>0)$s['walletVersions'][$payerId]=(int)($s['walletVersions'][$payerId]??0)+1;
            if($intent['action']==='UPGRADE')foreach($intent['carriedCoverageSegments']??[] as $seg){$s['membershipCostCoverageEvents'][]=['eventId'=>'coverage_'.bin2hex(random_bytes(10)),'accountId'=>$targetRow['id'],'segmentId'=>$seg['segmentId'],'type'=>'CARRIED_AS_CREDIT','purchaseId'=>$purchaseId,'reason'=>'UPGRADE_CREDIT','createdAt'=>self::stamp(self::now())];foreach($s['membershipCostCoverage'][$targetRow['id']]??[] as &$oldCoverage)if(($oldCoverage['segmentId']??null)===$seg['segmentId'])$oldCoverage['status']='SUPERSEDED';unset($oldCoverage);}
            $planSnapshot=$intent['planSnapshot'];$snapshotId=$planSnapshot['snapshotId'];$existingSnapshot=$s['membershipPlanSnapshots'][$snapshotId]??null;if($existingSnapshot&&($existingSnapshot['contentHash']??null)!==$planSnapshot['contentHash'])throw new AccountException('MEMBERSHIP_SNAPSHOT_CONFLICT','不可变套餐快照冲突',409);$s['membershipPlanSnapshots'][$snapshotId]=$existingSnapshot??$planSnapshot;$revision=(int)($targetRow['membershipRevision']??$targetRow['revision']??1)+1;$bindingId='binding_'.bin2hex(random_bytes(12));$binding=['bindingId'=>$bindingId,'accountId'=>$targetRow['id'],'sourceType'=>'USER_PURCHASE','sourceId'=>$purchaseId,'planSnapshotId'=>$snapshotId,'quotedAt'=>$intent['quotedAt'],'effectiveAt'=>self::stamp(self::now()),'expiryAtAtCommit'=>$intent['expiresAt'],'membershipRevision'=>$revision,'createdAt'=>self::stamp(self::now())];$s['membershipBindings'][$bindingId]=$binding;if(is_array($intent['legacyCarryCoverage']??null)){$legacyId='legacy_estimate_'.bin2hex(random_bytes(8));$s['membershipCostCoverage'][$targetRow['id']][$legacyId]=['segmentId'=>$legacyId,'bindingId'=>$bindingId,'status'=>'ACTIVE','components'=>[['origin'=>'LEGACY_ESTIMATE','amountCents'=>$intent['legacyCarryCoverage']['amountCents'],'remainingCents'=>$intent['legacyCarryCoverage']['amountCents']]],'totalCents'=>$intent['legacyCarryCoverage']['amountCents'],'startAt'=>$intent['legacyCarryCoverage']['startAt'],'expiresAt'=>$intent['legacyCarryCoverage']['expiresAt'],'financialOnly'=>true,'createdAt'=>self::stamp(self::now()),'origin'=>'LEGACY_ESTIMATE'];}
            $components=$intent['carriedCostComponents']??[];foreach($components as &$c)$c['remainingCents']=$c['amountCents'];unset($c);$net=$gross-$reward;if($net>0)$components[]=['origin'=>'WALLET_NET_PAYMENT','amountCents'=>$net,'remainingCents'=>$net];$start=$intent['action']==='RENEWAL'&&$intent['currentPlanCode']===$intent['targetPlanCode']&&$targetRow['expiresAt']?$targetRow['expiresAt']:$intent['quotedAt'];$s['membershipCostCoverage'][$targetRow['id']][$purchaseId]=['segmentId'=>$purchaseId,'bindingId'=>$bindingId,'status'=>'ACTIVE','components'=>$components,'totalCents'=>array_sum(array_column($components,'amountCents')),'startAt'=>$start,'expiresAt'=>$intent['expiresAt'],'financialOnly'=>true,'createdAt'=>self::stamp(self::now()),'origin'=>'LOCAL_WALLET_PURCHASE'];$targetRow['activeMembershipBindingId']=$bindingId;$targetRow['membershipRevision']=$revision;$targetRow['membershipStatus']='PAID';$targetRow['planCode']=$intent['targetPlanCode'];$targetRow['planName']=$intent['targetPlanName'];$targetRow['expiresAt']=$intent['expiresAt'];$targetRow['revision']=($targetRow['revision']??1)+1;AccountDirectory::save($s,$targetRow);
            $response=['purchaseId'=>$purchaseId,'orderNo'=>$purchaseId,'status'=>'SUCCESS','origin'=>'LOCAL_WALLET_PURCHASE','paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'account'=>$intent['account'],'action'=>$intent['action'],'creditAmount'=>$intent['creditAmount'],'expiresAt'=>$intent['expiresAt'],'paymentAmount'=>$intent['paymentAmount'],'planPrice'=>$intent['planPrice'],'rewardAmount'=>$intent['rewardAmount'],'walletAmount'=>self::money(self::wallet($s,$payerId)),'bindingId'=>$bindingId,'membershipRevision'=>$revision,'replayed'=>false,'targetPlanCode'=>$intent['targetPlanCode'],'targetPlanName'=>$intent['targetPlanName'],'netCost'=>$intent['netCost'],'committedAt'=>self::stamp(self::now()),'ledgerEntryId'=>$payerEvent['id']??null,'payerId'=>$payerId];$s['membershipPurchases'][$purchaseId]=['purchaseId'=>$purchaseId,'quoteId'=>$quoteId,'payerId'=>$payerId,'beneficiaryId'=>$targetRow['id'],'planSnapshotId'=>$snapshotId,'bindingId'=>$bindingId,'action'=>$intent['action'],'response'=>$response,'committedAt'=>$response['committedAt'],'origin'=>'LOCAL_WALLET_PURCHASE'];$intent['consumedPurchaseId']=$purchaseId;$s['membershipPurchaseIntents'][$quoteId]=$intent;$s['membershipPurchaseReceipts'][$key]=['fingerprint'=>$finger,'quoteId'=>$quoteId,'response'=>$response];$result=$response;
            $s['walletBalances']['membership-revenue']=(int)($s['walletBalances']['membership-revenue']??0)+$gross-$reward;if($reward>$gross)throw new AccountException('MEMBERSHIP_REWARD_INVALID','返利金额异常',409);if($gross>0||$reward>0)$s['walletVersions']['membership-revenue']=(int)($s['walletVersions']['membership-revenue']??1)+1;
            $this->mirror($s);return $s;
        });return $result;
    }

    /** Local, single-transaction paid invite registration. This is not a source-site payment contract. */
    public function registerInvited(string $token,array $input,string $header=''): array {
        $allowed=['draftId','name','password','confirmPassword','rewardRate','planCode','catalogVersion','planRevision','requestId'];
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('注册字段无效');
        $requestValue=$input['requestId']??$header;if($requestValue===null||$requestValue==='')$requestValue='reg_'.substr(hash('sha256',json_encode([$input['draftId']??null,$input['name']??null,$input['planCode']??null],JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR)),0,24);$request=self::requestId($requestValue);if($header!==''&&$header!==$request)throw new \InvalidArgumentException('请求编号不一致');
        foreach(['draftId','name','password','confirmPassword','planCode'] as $field)if(!is_string($input[$field]??null))throw new \InvalidArgumentException('注册信息不完整');
        $draftId=trim($input['draftId']);$name=trim($input['name']);$password=$input['password'];$planCode=$input['planCode'];$catalogVersion=(is_string($input['catalogVersion']??null)?$input['catalogVersion']:'');$planRevision=$input['planRevision']??0;
        if($draftId===''||strlen($draftId)>100||$name===''||mb_strlen($name)>64)throw new \InvalidArgumentException('账号或代理名称无效');
        if(!is_string($password)||!mb_check_encoding($password,'UTF-8')||strlen($password)<8||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('密码须为 8–72 字节');
        if(($input['confirmPassword']??null)!==$password)throw new \InvalidArgumentException('两次密码不一致');
        if(!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/D',$planCode)||$planCode==='TRIAL'||!is_string($catalogVersion)||$catalogVersion==='')throw new \InvalidArgumentException('正式套餐选择无效');
        if(!is_int($planRevision)||$planRevision<0)throw new \InvalidArgumentException('套餐版本无效');
        $parentRate=self::rate($input['rewardRate']??0);$secretHash=hash('sha256',$password);$finger=self::requestFingerprint([$draftId,$name,$secretHash,$parentRate,$planCode,$catalogVersion,$planRevision]);$result=[];
        $this->store->update(function(array $s)use($token,$request,$draftId,$name,$password,$secretHash,$parentRate,$planCode,$catalogVersion,$planRevision,$finger,&$result){
            // Resolve the authoritative identity from the same locked root snapshot.
            // The public auth DTO deliberately omits accounting/rate fields.
            $auth=self::payer($s,$token);$payerId=$auth['id'];$payer=self::row($s,$payerId);AccountDirectory::writable($payer);
            $receiptKey=hash('sha256',$payerId.'|invite-registration|'.$request);$old=$s['membershipPurchaseReceipts'][$receiptKey]??null;
            if($old){if(!hash_equals((string)($old['fingerprint']??''),$finger))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$purchase=$old['response'];$account=AccountDirectory::find($s,(string)($purchase['account']['id']??''));if(!$account)throw new AccountException('MEMBERSHIP_PURCHASE_INVALID','注册账号记录缺失',409);$result=AccountDirectory::publicRow($account);$result['purchase']=array_merge($purchase,['replayed'=>true]);$result['purchaseId']=$purchase['purchaseId'];$result['replayed']=true;return $s;}
            $draft=$s['inviteDrafts'][$draftId]??null;if(!is_array($draft)||($draft['ownerId']??null)!==$payerId)throw new AccountException('INVITE_ACCOUNT_DRAFT_NOT_FOUND','请重新领取登录账号',404);
            if(!empty($draft['consumedAt']))throw new AccountException('INVITE_ACCOUNT_DRAFT_REQUEST_MISMATCH','该登录账号已由其他请求使用，请重新领取');
            if(!is_string($draft['expiresAt']??null)||strtotime($draft['expiresAt'])<=time())throw new AccountException('INVITE_ACCOUNT_DRAFT_EXPIRED','登录账号领取已过期，请重新领取');
            if(AccountDirectory::byLogin($s,(string)($draft['account']??'')))throw new AccountException('INVITE_ACCOUNT_EXISTS','登录账号已被使用');
            [$catalog,$plans]=$this->catalog($s);if($catalogVersion!==''&&$catalog['catalogVersion']!==$catalogVersion)throw new AccountException('CATALOG_CHANGED','套餐目录已变化，请重新选择套餐',409);
            $plan=self::findPlan($plans,$planCode);if($planRevision!==0&&(int)$plan['revision']!==$planRevision)throw new AccountException('PLAN_CHANGED','套餐已变化，请重新选择套餐',409);
            $price=self::cents($plan['price']);if($price<=0)throw new AccountException('PLAN_PRICE_INVALID','正式套餐价格无效，未扣款',409);
            $limit=(float)($payer['rewardRate']??0);$childRate=$parentRate/100;if($childRate>$limit)throw new AccountException('RATE_ABOVE_PARENT','返利比例不能超过上级可分配比例',409);
            $rateBp=max(0,self::rate($payer['rewardRate']??0)-$parentRate);$reward=self::proportional($price,$rateBp,10000);$before=self::wallet($s,$payerId);if($before<$price)throw new AccountException('INSUFFICIENT_FUNDS','奖励钱包余额不足，未扣款',409);
            $now=self::now();$at=self::stamp($now);$expiry=$now->modify('+'.(int)$plan['durationDays'].' days');if((int)$expiry->format('Y')>9998)throw new AccountException('MEMBERSHIP_DATA_INCOMPLETE','套餐有效期超出支持范围',409);
            $snapshot=self::snapshot($plan,$catalog);$snapshotId=$snapshot['snapshotId'];$existing=$s['membershipPlanSnapshots'][$snapshotId]??null;if($existing&&($existing['contentHash']??null)!==$snapshot['contentHash'])throw new AccountException('MEMBERSHIP_SNAPSHOT_CONFLICT','不可变套餐快照冲突',409);$s['membershipPlanSnapshots'][$snapshotId]=$existing??$snapshot;
            $accountId='account_'.bin2hex(random_bytes(12));$purchaseId='purchase_'.bin2hex(random_bytes(12));$quoteId='invite_quote_'.$purchaseId;$bindingId='binding_'.bin2hex(random_bytes(12));$membershipRevision=1;
            $child=['id'=>$accountId,'login'=>$draft['account'],'displayName'=>$name,'passwordHash'=>password_hash($password,PASSWORD_BCRYPT),'parentId'=>$payerId,'depth'=>(int)($payer['depth']??0)+1,'version'=>1,'revision'=>1,'membershipRevision'=>$membershipRevision,'status'=>'ACTIVE','roles'=>['BOSS'],'permissions'=>[],'membershipStatus'=>'PAID','planCode'=>$plan['planCode'],'planName'=>$plan['planName'],'activeMembershipBindingId'=>$bindingId,'expiresAt'=>self::stamp($expiry),'rewardRate'=>$childRate,'remark'=>'','createdAt'=>$at];
            AccountDirectory::save($s,$child);
            $binding=['bindingId'=>$bindingId,'accountId'=>$accountId,'sourceType'=>'INVITE_REGISTRATION','sourceId'=>$purchaseId,'planSnapshotId'=>$snapshotId,'quotedAt'=>$at,'effectiveAt'=>$at,'expiryAtAtCommit'=>self::stamp($expiry),'membershipRevision'=>$membershipRevision,'createdAt'=>$at];$s['membershipBindings'][$bindingId]=$binding;
            $net=$price-$reward;$components=$net?[['origin'=>'WALLET_NET_PAYMENT','amountCents'=>$net,'remainingCents'=>$net]]:[];$s['membershipCostCoverage'][$accountId][$purchaseId]=['segmentId'=>$purchaseId,'bindingId'=>$bindingId,'status'=>'ACTIVE','components'=>$components,'totalCents'=>$net,'startAt'=>$at,'expiresAt'=>self::stamp($expiry),'financialOnly'=>true,'createdAt'=>$at,'origin'=>'LOCAL_WALLET_PURCHASE'];
            $paymentEvent=self::appendEvent($s,$payerId,'RENEWAL_PAYMENT',$price,$before,$purchaseId,'邀请注册套餐付款 · '.$plan['planName']);if($reward>0)self::appendEvent($s,$payerId,'REFERRAL_REWARD',$reward,self::wallet($s,$payerId),$purchaseId,'邀请注册返利 · '.$plan['planName']);$s['walletVersions'][$payerId]=(int)($s['walletVersions'][$payerId]??0)+1;
            $s['walletBalances']['membership-revenue']=(int)($s['walletBalances']['membership-revenue']??0)+$net;if($net>0)$s['walletVersions']['membership-revenue']=(int)($s['walletVersions']['membership-revenue']??1)+1;
            $accountDto=['id'=>$accountId,'login'=>$child['login'],'displayName'=>$name];$receipt=['purchaseId'=>$purchaseId,'orderNo'=>$purchaseId,'status'=>'SUCCESS','origin'=>'LOCAL_WALLET_PURCHASE','paymentMethod'=>'ACCOUNT_WALLET','externalPayment'=>false,'action'=>'INVITE_REGISTRATION','account'=>$accountDto,'targetPlanCode'=>$plan['planCode'],'targetPlanName'=>$plan['planName'],'planPrice'=>self::money($price),'creditAmount'=>'0.00','paymentAmount'=>self::money($price),'rewardAmount'=>self::money($reward),'netCost'=>self::money($net),'expiresAt'=>self::stamp($expiry),'walletAmount'=>self::money(self::wallet($s,$payerId)),'bindingId'=>$bindingId,'membershipRevision'=>$membershipRevision,'replayed'=>false,'committedAt'=>$at,'ledgerEntryId'=>$paymentEvent['id']??null,'payerId'=>$payerId];
            $s['membershipPurchases'][$purchaseId]=['purchaseId'=>$purchaseId,'quoteId'=>$quoteId,'payerId'=>$payerId,'beneficiaryId'=>$accountId,'planSnapshotId'=>$snapshotId,'bindingId'=>$bindingId,'action'=>'INVITE_REGISTRATION','response'=>$receipt,'committedAt'=>$at,'origin'=>'LOCAL_WALLET_PURCHASE'];
            $draft['accountId']=$accountId;$draft['requestHash']=$finger;$draft['passwordProof']=$child['passwordHash'];$draft['consumedAt']=$at;$s['inviteDrafts'][$draftId]=$draft;
            $s['accountAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actorId'=>$payerId,'accountId'=>$accountId,'action'=>'PAID_INVITE_REGISTERED','createdAt'=>$at];
            $s['membershipPurchaseReceipts'][$receiptKey]=['fingerprint'=>$finger,'quoteId'=>$quoteId,'response'=>$receipt];$result=AccountDirectory::publicRow($child);$result['purchase']=$receipt;$result['purchaseId']=$purchaseId;$result['replayed']=false;
            $this->mirror($s);return $s;
        });return $result;
    }
}


