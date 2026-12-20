<?php
namespace app\support;

/** Export snapshots and quota receipts share the order store's transaction boundary. */
final class OrderExportService
{
    public function __construct(private JsonStore $store) {}

    public static function cents(mixed $value): int
    {
        if ((!is_int($value)&&!is_float($value)&&!is_string($value)) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',(string)$value)) {
            throw new QuickParseException('导出金额不完整或超出精度范围','EXPORT_DATA_INCOMPLETE',409);
        }
        [$whole,$fraction]=array_pad(explode('.',(string)$value),2,'');
        return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }
    private static function money(int $cents): string { return number_format($cents/100,2,'.',''); }
    private static function limit(array $state,string $owner): int
    {
        $value=$state['exportLimits'][$owner]??(getenv('DEMO_EXPORT_LIMIT')!==false?getenv('DEMO_EXPORT_LIMIT'):1888);
        if(!preg_match('/^\d{1,7}$/D',(string)$value))throw new \RuntimeException('Invalid export limit configuration');
        return (int)$value;
    }
    private static function period(string $owner,string $market,string $issue): string { return hash('sha256',$owner.':'.$market.':'.$issue); }
    public static function quota(array $state,string $owner,string $market): array
    {
        $issue=IssueCatalog::current($state,$market)['issueNumber'];$limit=self::limit($state,$owner);
        $used=count($state['exportedOrders'][self::period($owner,$market,$issue)]??[]);
        return ['lotteryCode'=>$market,'issueNumber'=>$issue,'limit'=>$limit,'used'=>$used,'remaining'=>max(0,$limit-$used)];
    }
    public function membership(string $owner): array
    {
        $state=$this->store->read();$periods=array_map(fn($market)=>self::quota($state,$owner,$market),IssueCatalog::MARKETS);
        $expiresAt=$state['_account']['expiresAt']??null;
        $expiry=is_string($expiresAt)?strtotime($expiresAt):false;
        return ['planCode'=>$state['_account']['planCode']??null,
            'planName'=>$state['_account']['planName']??(($state['_account']['membershipStatus']??'DEMO')==='TRIAL'?'试用':'演示套餐'),
            'status'=>isset($state['_account'])?(AccountDirectory::expired($state['_account'])?'EXPIRED':$state['_account']['membershipStatus']):'DEMO',
            'expiresAt'=>$expiry!==false?$expiresAt:null,'remainingDays'=>$expiry!==false?max(0,(int)ceil(($expiry-time())/86400)):null,
            'todayOrders'=>$periods[0]['used'],'rankingLimit'=>OrderViewPolicy::configuredLimit($state,$owner),
            'exportScope'=>['lotteryCode'=>$periods[0]['lotteryCode'],'issueNumber'=>$periods[0]['issueNumber'],'basis'=>'LOCAL_ACCOUNT_CURRENT_ISSUE_UNIQUE_ORDERS','sourceScopeKnown'=>false],
            'exportRemaining'=>$periods[0]['remaining'],
            'exportUsed'=>$periods[0]['used'],'exportLimit'=>$periods[0]['limit'],'exportPeriods'=>$periods,'payments'=>[]];
    }
    private static function page(array $state,string $owner,array $query,int $page=1): array
    {
        $market=QuickParser::market($query['lotteryCode']??'MACAU');
        $issue=OrderHistory::issue($state,$query,$market);
        return OrderQuery::page(OrderLedger::visible($state,$owner),array_merge($query,['page'=>$page,'pageSize'=>200]),$market,$issue,OrderViewPolicy::limit($state,$owner));
    }

    /** Monetary values derive only from persisted order/items or their original configuration snapshot. */
    public static function reportRow(array $order,string $variant='detail'): array
    {
        $order=OrderLedger::normalize($order);
        if(($order['status']??null)==='SETTLED'&&OrderDisplayProjection::hasLocalReceipt($order)){
            $row=OrderDisplayProjection::order($order);
            if($row['settlementRead']['status']!=='SETTLED')throw new QuickParseException('已保存结算回执不完整或矛盾，请核对后导出','EXPORT_DATA_INCOMPLETE',409);
            $items=OrderDisplayProjection::items($order);
            foreach($items as $item)if($variant==='detail'&&(!isset($item['settlementOdds'])||!is_numeric($item['settlementOdds'])))throw new QuickParseException('结算赔率快照不完整','EXPORT_DATA_INCOMPLETE',409);
            return ['id'=>$order['id'],'revision'=>$order['revision']??0,'salespersonId'=>$order['salespersonId'],'salesperson'=>$order['salespersonName'],
                'lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'createdAt'=>$order['createdAt'],
                'rawText'=>$order['rawText']??$order['selectionText']??'','amount'=>$row['amount'],'rebate'=>$row['rebate'],
                'win'=>$row['win'],'settlement'=>$row['settlement'],'settlementRead'=>$row['settlementRead'],'status'=>'SETTLED','items'=>$items,'rebateDerivedFromSnapshot'=>false,
                'playCode'=>$order['playCode'],'errorMessage'=>$order['errorMessage']??'','sourceBatchId'=>$order['sourceBatchId']??null];
        }
        $status=$order['status']==='RECORDED'?'PENDING':$order['status'];
        if(!in_array($status,['PENDING','SETTLED','ERROR','CANCELLED'],true))throw new QuickParseException('订单状态不支持导出','EXPORT_DATA_INCOMPLETE',409);
        $amount=self::cents($order['totalAmount']);$items=[];$sum=0;$rebates=0;$wins=0;$derived=false;
        $active=in_array($status,['PENDING','SETTLED'],true);
        if($active&&!in_array($order['playCode'],PlayRules::codes(),true))throw new QuickParseException('订单玩法信息不完整，请核对历史单据','EXPORT_DATA_INCOMPLETE',409);
        if($active)foreach(OrderLedger::items($order) as $item){
            $itemStatus=$item['orderStatus']??$status;if($itemStatus==='RECORDED')$itemStatus='PENDING';
            if(!in_array($itemStatus,['PENDING','SETTLED','ERROR','CANCELLED'],true))throw new QuickParseException('明细状态不完整','EXPORT_DATA_INCOMPLETE',409);
            $cents=self::cents($item['amount']);$rate=$item['rebateRate']??null;
            if(!is_numeric($rate)||!is_finite((float)$rate)||$rate<0||$rate>100)throw new QuickParseException('单据 '.$order['id'].' 缺少有效历史返水快照，请核对原始记录','EXPORT_DATA_INCOMPLETE',409);
            if($variant==='detail'&&(!isset($item['odds'])||!is_numeric($item['odds'])||!is_finite((float)$item['odds'])))throw new QuickParseException('详情图赔率未完整加载，请重试','EXPORT_DATA_INCOMPLETE',409);
            if(isset($item['rebateAmount']))$rebate=self::cents($item['rebateAmount']);
            else{
                // Older local manual orders saved configuration, but not per-item rebate amounts.
                $rebate=intdiv($cents*(int)round((float)$rate*1000)+50000,100000);$derived=true;
            }
            $win=$itemStatus==='SETTLED'?self::cents($item['winAmount']??null):0;
            if(in_array($itemStatus,['PENDING','SETTLED'],true)){$sum+=$cents;$rebates+=$rebate;$wins+=$win;}
            $items[]=array_merge($item,['orderStatus'=>$itemStatus,'resultStatus'=>$itemStatus==='SETTLED'?($win>0?'WON':'LOST'):'PENDING',
                'rebateAmount'=>self::money($rebate),'winAmount'=>$itemStatus==='SETTLED'?self::money($win):null]);
        }
        if($active&&(!$items||$sum!==$amount))throw new QuickParseException('订单与子项金额不一致，请刷新后重试','EXPORT_DATA_INCOMPLETE',409);
        if(count(array_unique(array_column($items,'id')))!==count($items))throw new QuickParseException('导出明细重复','EXPORT_DATA_INCOMPLETE',409);
        $rebate=isset($order['rebateAmount'])?self::cents($order['rebateAmount']):$rebates;
        $win=$status==='SETTLED'?self::cents($order['winAmount']??null):null;
        if($status==='SETTLED'&&$win!==$wins)throw new QuickParseException('中奖明细与汇总不一致','EXPORT_DATA_INCOMPLETE',409);
        return ['id'=>$order['id'],'revision'=>$order['revision']??0,'salespersonId'=>$order['salespersonId'],'salesperson'=>$order['salespersonName'],
            'lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'createdAt'=>$order['createdAt'],
            'rawText'=>$order['rawText']??$order['selectionText']??'','amount'=>self::money($amount),'rebate'=>self::money($rebate),
            'win'=>$win===null?null:self::money($win),'status'=>$status,'items'=>$items,'rebateDerivedFromSnapshot'=>$derived,
            'playCode'=>$order['playCode'],'errorMessage'=>$order['errorMessage']??'解析失败','sourceBatchId'=>$order['sourceBatchId']??null];
    }
    public function imageData(string $owner,array $query): array
    {
        $variant=$query['variant']??'detail';if(!in_array($variant,['simple','detail'],true))throw new QuickParseException('图片类型无效','VALIDATION',422);
        $state=$this->store->read();$first=self::page($state,$owner,$query);$orders=$first['items'];
        for($page=2;$page<=ceil($first['visibleTotal']/200);$page++)$orders=array_merge($orders,self::page($state,$owner,$query,$page)['items']);
        $rows=[];$details=[];
        foreach($orders as $order){$row=self::reportRow($order,$variant);$details[]=['orderId'=>$row['id'],'items'=>$row['items']];unset($row['items']);$rows[]=$row;}
        $draws=[];
        foreach(IssueCatalog::MARKETS as $market){
            $current=IssueCatalog::current($state,$market);
            $draws[]=['lotteryCode'=>$market,'issueNumber'=>$current['issueNumber'],'status'=>$current['status'],'drawAt'=>$current['drawAt']??null,
                'numbers'=>$current['numbers']??[],'special'=>$current['special']??null,'winningNumbers'=>ZodiacConfig::winningNumbers($state,$current)];
        }
        return ['rows'=>$rows,'details'=>$details,'total'=>count($rows),'viewRevision'=>$first['viewRevision'],'draws'=>$draws,
            'disputedRowIds'=>[],'disputedRecognizedAmounts'=>new \stdClass(),'disputedRecognizedRebates'=>new \stdClass()];
    }
    public function record(string $owner,array $input): array
    {
        $type=$input['exportType']??null;$ids=$input['orderIds']??null;
        if(!in_array($type,['TABLE','IMAGE'],true)||!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>20000)throw new QuickParseException('导出类型或订单范围无效','VALIDATION',422);
        foreach($ids as $id)if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id))throw new QuickParseException('导出订单 ID 无效','VALIDATION',422);
        $ids=array_values(array_unique($ids));
        $request=$input['requestId']??('export_'.bin2hex(random_bytes(16)));
        if(!is_string($request)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$request))throw new QuickParseException('导出请求 ID 无效','VALIDATION',422);
        $variant=$input['variant']??'detail';if(!in_array($variant,['simple','detail','table'],true))throw new QuickParseException('导出图片类型无效','VALIDATION',422);
        $key=hash('sha256',$owner.':'.$request);$hash=hash('sha256',json_encode($input,JSON_UNESCAPED_UNICODE));$result=null;
        $this->store->update(function(array $state)use($owner,$type,$ids,$request,$key,$hash,$input,$variant,&$result){
            $receipt=$state['exportReceipts'][$key]??null;
            if($receipt){if(!hash_equals($receipt['hash'],$hash))throw new QuickParseException('相同导出请求内容不同','IDEMPOTENCY_CONFLICT',409);$result=$receipt['response'];return $state;}
            if(isset($input['expectedViewRevision'])){
                if(!is_string($input['expectedViewRevision'])||!is_array($input['context']??null))throw new QuickParseException('导出校验范围无效','VALIDATION',422);
                $page=self::page($state,$owner,$input['context']);
                if(!hash_equals($page['viewRevision'],$input['expectedViewRevision']))throw new QuickParseException('可查看范围已变化，请刷新后重新导出','EXPORT_VIEW_CHANGED',409);
            }
            $buckets=[];$orders=[];$windows=[];$viewLimit=OrderViewPolicy::limit($state,$owner);
            foreach($ids as $id){
                $order=OrderLedger::find($state,$owner,$id);
                $historical=($input['context']['periodScope']??'CURRENT')==='HISTORY';
                if($historical){
                    if(!isset($input['expectedViewRevision'])||($input['context']['lotteryCode']??null)!==$order['lotteryCode']||OrderHistory::issue($state,$input['context'],$order['lotteryCode'])!==$order['issueNumber'])
                        throw new QuickParseException('导出单据与所选历史期不一致','EXPORT_VIEW_CHANGED',409);
                }elseif(IssueCatalog::current($state,$order['lotteryCode'])['issueNumber']!==$order['issueNumber'])throw new QuickParseException('导出单据已不属于当前期','ISSUE_CHANGED',409);
                if($viewLimit!==null){
                    $market=$order['lotteryCode'];
                    $windowKey=$market.':'.$order['issueNumber'];
                    $windows[$windowKey]??=array_fill_keys(array_column(OrderViewPolicy::window(OrderLedger::visible($state,$owner),$market,$order['issueNumber'],$viewLimit),'id'),true);
                    if(!isset($windows[$windowKey][$id]))throw new QuickParseException('单据超出当前套餐可查看范围','ORDER_VIEW_LIMIT_EXCEEDED',403);
                }
                if($type==='IMAGE')self::reportRow($order,$variant==='table'?'simple':$variant);
                $bucket=self::period($owner,$order['lotteryCode'],$order['issueNumber']);
                $buckets[$bucket]??=['lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'newIds'=>[]];
                if(!isset($state['exportedOrders'][$bucket][$id]))$buckets[$bucket]['newIds'][]=$id;
                $orders[]=['id'=>$id,'revision'=>$order['revision']??0,'lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber']];
            }
            $limit=self::limit($state,$owner);$newCount=0;
            foreach($buckets as $bucket=>$scope){
                $used=count($state['exportedOrders'][$bucket]??[]);
                if($used+count($scope['newIds'])>$limit)throw new QuickParseException('本期导出额度不足，请查看订阅管理','ORDER_EXPORT_QUOTA_EXCEEDED',409);
            }
            $now=date(DATE_ATOM);$eventId='export_'.bin2hex(random_bytes(12));
            foreach($buckets as $bucket=>$scope)foreach($scope['newIds'] as $id){$state['exportedOrders'][$bucket][$id]=['eventId'=>$eventId,'exportedAt'=>$now];$newCount++;}
            $result=['id'=>$eventId,'requestId'=>$request,'exportType'=>$type,'orderCount'=>count($ids),'newlyCounted'=>$newCount,
                'quotas'=>array_map(fn($market)=>self::quota($state,$owner,$market),IssueCatalog::MARKETS)];
            $state['orderExports'][]=['id'=>$eventId,'ownerId'=>$owner,'exportType'=>$type,'orders'=>$orders,'newlyCounted'=>$newCount,'createdAt'=>$now];
            $state['exportReceipts'][$key]=['hash'=>$hash,'response'=>$result,'createdAt'=>$now];
            return $state;
        });
        return $result;
    }
}
