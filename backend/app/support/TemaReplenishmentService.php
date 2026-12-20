<?php
namespace app\support;

/**
 * Account-scoped local replenishment operation log.
 * It records an explicitly confirmed plan; it does not move funds, place bets,
 * calculate settlement, or claim source-site share/profit semantics.
 */
final class TemaReplenishmentService
{
    private const MAX_ITEM_CENTS = 999999999;
    private const MAX_TOTAL_CENTS = 4999999999;

    public function __construct(private JsonStore $store) {}

    private function persistenceReady(): bool
    {
        if(!($this->store instanceof AccountStore))return true;
        $root=$this->store->rootStore();
        return !($root instanceof MySqlStore)||$root->normalizedReplenishmentReady();
    }

    private static function lottery(mixed $value): string
    {
        if (!is_string($value)) throw new \InvalidArgumentException('彩种无效');
        $market = strtoupper($value);
        if ($market === 'HONG_KONG') $market = 'HONGKONG';
        if (!in_array($market, IssueCatalog::MARKETS, true)) throw new \InvalidArgumentException('彩种无效');
        return $market;
    }

    private static function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') return null;
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('Asia/Shanghai'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) return null;
            return $date->getTimestamp();
        } catch (\Throwable) { return null; }
    }

    private static function current(array $state, string $lottery, string $issue): array
    {
        $market = IssueCatalog::market($state, $lottery);
        if (($market['current'] ?? null) !== $issue) throw new QuickParseException('当前期已变化，请刷新数据中心','ISSUE_CHANGED',409);
        $row = IssueCatalog::current($state, $lottery);
        if (($row['status'] ?? null) === 'SETTLED') throw new QuickParseException('该期已结算，不能提交补货','ISSUE_CLOSED',409);
        $windowEnd = self::timestamp($row['endsAt'] ?? null);
        if ($windowEnd !== null && $windowEnd <= time()) throw new QuickParseException('当前期展示窗口已结束，请刷新数据中心','DISPLAY_WINDOW_EXPIRED',409);
        return $row;
    }

    private static function money(mixed $value): array
    {
        $cents = PlayRules::cents($value);
        return [$cents, number_format($cents / 100, 2, '.', '')];
    }

    private static function normalized(array $input): array
    {
        $requestId = $input['requestId'] ?? null;
        if (!is_string($requestId) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $requestId))
            throw new \InvalidArgumentException('补货请求编号无效');
        if (!array_key_exists('salespersonId', $input) || $input['salespersonId'] !== null)
            throw new \InvalidArgumentException('补货只能由管理员范围提交');
        $lottery = self::lottery($input['lotteryCode'] ?? null);
        $issue = $input['issueNumber'] ?? null;
        if (!is_string($issue) || !preg_match('/^\d{7}$/D', $issue)) throw new \InvalidArgumentException('期号无效');
        $mode = $input['replenishmentMode'] ?? null;
        if (!is_string($mode) || !in_array($mode, ['AVERAGE','NUMBERS','MAX_LOSS'], true)) throw new \InvalidArgumentException('补货模式无效');
        if ($mode === 'MAX_LOSS') throw new QuickParseException('本地没有已核实的预计输赢，不能计算或提交最大亏损补货','RISK_DATA_UNAVAILABLE',409);
        [$valueCents, $value] = self::money($input['replenishmentValue'] ?? null);
        $rawOdds = $input['odds'] ?? null;
        if ((!is_string($rawOdds) && !is_int($rawOdds) && !is_float($rawOdds)) || !preg_match('/^(?:[1-9]\d{0,3})(?:\.\d{1,3})?$/D', (string)$rawOdds))
            throw new \InvalidArgumentException('补货赔率须为大于 1 的有限数字');
        $oddsValue = (float)$rawOdds;
        if (!is_finite($oddsValue) || $oddsValue <= 1 || $oddsValue > 9999.999) throw new \InvalidArgumentException('补货赔率须为大于 1 的有限数字');
        $odds = number_format($oddsValue, 3, '.', '');
        $items = $input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 49)
            throw new \InvalidArgumentException('补货号码须为 1 至 49 项');
        $seen=[];$normalizedItems=[];$total=0;
        foreach ($items as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('补货号码项目无效');
            $number=$item['number']??null;
            if ((!is_int($number)&&!is_string($number)) || !preg_match('/^(?:0?[1-9]|[1-4]\d)$/D',(string)$number))
                throw new \InvalidArgumentException('补货号码须为 01 至 49');
            $number=(int)$number;
            if (isset($seen[$number])) throw new \InvalidArgumentException('补货号码不能重复');
            $seen[$number]=true;
            [$cents,$amount]=self::money($item['amount']??null);
            if ($cents>self::MAX_ITEM_CENTS) throw new \InvalidArgumentException('单个补货金额超出上限');
            $total+=$cents;
            if ($total>self::MAX_TOTAL_CENTS) throw new \InvalidArgumentException('补货总金额超出上限');
            $normalizedItems[]=['number'=>$number,'amount'=>$amount,'amountCents'=>$cents];
        }
        usort($normalizedItems,fn($a,$b)=>$a['number']<=>$b['number']);
        $viewSalespersonId=$input['viewSalespersonId']??'';
        if (!is_string($viewSalespersonId) || strlen($viewSalespersonId)>64) throw new \InvalidArgumentException('业务员视图范围无效');
        $viewRevision=$input['viewRevision']??null;
        if ($viewRevision!==null && (!is_string($viewRevision)||!preg_match('/^[a-f0-9]{64}$/D',$viewRevision)))
            throw new \InvalidArgumentException('数据版本无效');
        return ['requestId'=>strtolower($requestId),'lotteryCode'=>$lottery,'issueNumber'=>$issue,'operationType'=>$mode,
            'operationValue'=>$value,'odds'=>$odds,'items'=>$normalizedItems,'totalCents'=>$total,
            'totalAmount'=>number_format($total/100,2,'.',''),'viewSalespersonId'=>$viewSalespersonId,'viewRevision'=>$viewRevision];
    }

    private static function payloadHash(array $payload): string
    {
        $hashPayload=$payload;
        unset($hashPayload['requestId']);
        foreach ($hashPayload['items'] as &$item) unset($item['amountCents']); unset($item);
        unset($hashPayload['totalCents']);
        return hash('sha256',json_encode($hashPayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    /** Recompute the supported local proposal from the same current account snapshot. */
    private static function verifyCalculatedItems(array $state,string $owner,array $payload): void
    {
        $amounts=array_fill(1,49,0);$replenished=array_fill(1,49,0);
        foreach(OrderLedger::visible($state,$owner) as $order){
            if(($order['lotteryCode']??'MACAU')!==$payload['lotteryCode']||($order['issueNumber']??null)!==$payload['issueNumber']
                ||($order['playName']??null)!=='特码'||($payload['viewSalespersonId']!==''&&(string)($order['salespersonId']??'')!==$payload['viewSalespersonId']))continue;
            foreach(OrderLedger::items($order) as $item){
                $number=$item['betNumber']??null;
                if(!is_int($number)||$number<1||$number>49)continue;
                $amounts[$number]+=PlayRules::cents($item['amount']);
            }
        }
        foreach($state['temaReplenishments']??[] as $operation){
            if(!is_array($operation)||($operation['ownerId']??null)!==$owner||($operation['lotteryCode']??null)!==$payload['lotteryCode']||($operation['issueNumber']??null)!==$payload['issueNumber'])continue;
            foreach($operation['items']??[] as $item){$number=(int)($item['number']??0);if($number>=1&&$number<=49)$replenished[$number]+=PlayRules::cents($item['amount']??null);}
        }
        $selected=[];foreach($payload['items'] as $item)$selected[(int)$item['number']]=$item['amountCents'];
        $expected=[];
        for($number=1;$number<=49;$number++){
            if($payload['operationType']==='NUMBERS'&&!array_key_exists($number,$selected))continue;
            $held=max(0,$amounts[$number]-$replenished[$number]);
            $difference=$held-(int)round((float)$payload['operationValue']*100);
            $suggested=max(0,(int)floor($difference/100+0.5));
            if($suggested>0)$expected[$number]=$suggested*100;
        }
        if($selected!==$expected)throw new QuickParseException('提交金额与当前期本地试算结果不一致，请刷新并重新计算','REPLENISHMENT_PLAN_MISMATCH',409);
    }

    private static function record(array $payload, string $owner): array
    {
        $numbers=[];$numberAmounts=[];$items=[];
        foreach ($payload['items'] as $item) {
            $numbers[]=(string)$item['number'];
            $numberAmounts[]=$item['number'].':'.$item['amount'];
            $items[]=['number'=>$item['number'],'amount'=>$item['amount']];
        }
        return ['id'=>'replenishment_'.bin2hex(random_bytes(12)),'requestId'=>$payload['requestId'],'ownerId'=>$owner,
            'lotteryCode'=>$payload['lotteryCode'],'issueNumber'=>$payload['issueNumber'],'operationType'=>$payload['operationType'],
            'operationValue'=>$payload['operationValue'],'odds'=>$payload['odds'],'items'=>$items,'numberCount'=>count($items),
            'numbers'=>implode(',',$numbers),'numberAmounts'=>implode(',',$numberAmounts),'totalAmount'=>$payload['totalAmount'],
            'createdAt'=>date(DATE_ATOM),'ledgerKind'=>'LOCAL_OPERATION_LOG','affectsWallet'=>false,'settlementStatus'=>'UNVERIFIED'];
    }

    public function submit(string $owner,array $input): array
    {
        if(!$this->persistenceReady())throw new QuickParseException('MySQL补货记录表尚未迁移，不能提交本地补货操作','REPLENISHMENT_STORAGE_UNAVAILABLE',503);
        $payload=self::normalized($input);$payloadHash=self::payloadHash($payload);$result=null;
        $this->store->update(function(array $state)use($owner,$payload,$payloadHash,&$result){
            if (($state['_account']['id']??null)!==$owner) throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在',404);
            MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
            $existing=$state['temaReplenishmentReceipts'][$payload['requestId']]??null;
            if (is_array($existing)) {
                if (!hash_equals((string)($existing['payloadHash']??''),$payloadHash)) throw new QuickParseException('相同请求编号不能用于不同补货内容','IDEMPOTENCY_CONFLICT',409);
                $result=$existing['response'];$result['replayed']=true;return $state;
            }
            $current=self::current($state,$payload['lotteryCode'],$payload['issueNumber']);
            $viewPerson=$payload['viewSalespersonId'];
            if($viewPerson!==''){
                MembershipEntitlements::assertSnapshotFeature($state,'SALESPERSON_VIEW');
                if(!array_filter($state['salespersons']??[],fn($person)=>(string)($person['id']??'')===$viewPerson))
                    throw new QuickParseException('业务员不存在','SALESPERSON_NOT_FOUND',404);
            }
            $entitlement=MembershipEntitlements::fromBusinessSnapshot($state);
            $revision=DataCenterService::revisionForState($state,$owner,$payload['lotteryCode'],$payload['issueNumber'],$viewPerson,'amount',
                ZodiacConfig::forIssue($state,$payload['issueNumber']),$entitlement['entitlementRevision']??null);
            if($payload['viewRevision']!==null&&!hash_equals($payload['viewRevision'],$revision))
                throw new QuickParseException('数据中心内容已变化，请刷新后重新计算补货','DATA_CENTER_CHANGED',409);
            self::verifyCalculatedItems($state,$owner,$payload);
            $record=self::record($payload,$owner);
            $record['viewRevision']=$revision;
            $record['issueStatusAtSubmit']=$current['status'];
            $state['temaReplenishments'][]=$record;
            $state['temaReplenishmentReceipts'][$payload['requestId']]=['payloadHash'=>$payloadHash,'response'=>$record,'createdAt'=>date(DATE_ATOM)];
            $result=$record;$result['replayed']=false;
            return $state;
        });
        return $result;
    }

    public function records(string $owner,array $query=[]): array
    {
        if(!$this->persistenceReady())return ['items'=>[],'total'=>0,'affectsWallet'=>false,'settlementStatus'=>'UNVERIFIED','storageAvailable'=>false];
        $lottery=self::lottery($query['lotteryCode']??'MACAU');
        $issue=$query['issueNumber']??null;
        if (!is_string($issue)||!preg_match('/^\d{7}$/D',$issue)) throw new \InvalidArgumentException('期号无效');
        $state=$this->store->read();
        $market=IssueCatalog::market($state,$lottery);
        if (($market['current']??null)!==$issue) throw new QuickParseException('当前期已变化，请刷新数据中心','ISSUE_CHANGED',409);
        $rows=array_values(array_filter($state['temaReplenishments']??[],fn($row)=>is_array($row)
            &&($row['ownerId']??null)===$owner&&($row['lotteryCode']??null)===$lottery&&($row['issueNumber']??null)===$issue));
        usort($rows,fn($a,$b)=>strcmp((string)$b['createdAt'],(string)$a['createdAt'])?:strcmp((string)$b['id'],(string)$a['id']));
        return ['items'=>$rows,'total'=>count($rows),'lotteryCode'=>$lottery,'issueNumber'=>$issue,
            'affectsWallet'=>false,'settlementStatus'=>'UNVERIFIED'];
    }
}
