<?php
namespace app\support;

final class OrderMutationService
{
    public function __construct(private JsonStore $store) {}

    private static function requestKey(array $input,string $operation): string
    {
        $key=$input['requestId']??hash('sha256',$operation.json_encode($input,JSON_UNESCAPED_UNICODE));
        if (!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$key)) throw new QuickParseException('请求 ID 格式无效','VALIDATION',422);
        return $key;
    }
    private static function revision(array $order,mixed $expected): void
    {
        if ($expected===null) return;
        if ((!is_int($expected)&&!is_string($expected))||!preg_match('/^\d{1,10}$/D',(string)$expected)) throw new QuickParseException('单据版本格式无效','VALIDATION',422);
        if ((int)$expected!==($order['revision']??0)) throw new QuickParseException('单据已修改，请刷新后重新确认','ORDER_CHANGED',409);
    }

    /**
     * Apply one idempotent order operation against a state the caller already
     * owns. Mutators inside another store transaction (for example the WeChat
     * inbox, which must revoke inside the same commit as its receipt) reuse
     * this instead of opening a nested root lock.
     *
     * @return array{0: array, 1: mixed} committed state and the stored response
     */
    public static function applyInSnapshot(array $state,string $owner,string $operation,array $input,callable $mutator): array
    {
        $key=hash('sha256',$owner.':'.$operation.':'.self::requestKey($input,$operation));
        $hash=hash('sha256',json_encode($input,JSON_UNESCAPED_UNICODE));
        $receipt=$state['orderActionReceipts'][$key]??null;
        if($receipt){
            if(!hash_equals($receipt['hash'],$hash))throw new QuickParseException('相同请求 ID 的内容不同','IDEMPOTENCY_CONFLICT',409);
            return [$state,$receipt['response']];
        }
        [$state,$result,$before,$after]=$mutator($state)+[2=>[],3=>[]];
        $before=$before??[];$after=$after??[];
        // Canonicalise through the same JSON encoding that persists the receipt.
        // Without this a 0.0 float returned by the first call comes back as 0 on
        // replay, so a lost response would not compare equal to the original.
        $result=json_decode(json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
        $now=date(DATE_ATOM);
        $state['orderActions'][]=['id'=>'action_'.bin2hex(random_bytes(12)),'ownerId'=>$owner,'operation'=>$operation,'before'=>$before,'after'=>$after,'createdAt'=>$now];
        $state['orderActionReceipts'][$key]=['hash'=>$hash,'response'=>$result,'createdAt'=>$now];
        return [$state,$result];
    }

    private function mutate(string $owner,string $operation,array $input,callable $mutator): mixed
    {
        $result=null;
        $this->store->update(function(array $state)use($owner,$operation,$input,$mutator,&$result){
            [$state,$result]=self::applyInSnapshot($state,$owner,$operation,$input,$mutator);
            return $state;
        });return $result;
    }
    private static function deleted(array $order,string $reason,array $extra=[]): array
    {
        $order['status']='DELETED';$order['deletedAt']=date(DATE_ATOM);$order['deletedReason']=$reason;$order['revision']=($order['revision']??0)+1;
        return $extra ? array_merge($order,$extra) : $order;
    }
    private static function replace(array $state,array $replacements): array
    {
        foreach($state['orders'] as &$order)if(isset($replacements[$order['id']]))$order=$replacements[$order['id']];unset($order);return $state;
    }
    private static function orderIds(array $input): array
    {
        $ids=$input['orderIds']??null;
        if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>1000)throw new QuickParseException('请勾选1至1000张单据','VALIDATION',422);
        foreach($ids as $id)if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id))throw new QuickParseException('单据 ID 格式无效','VALIDATION',422);
        if(count(array_unique($ids))!==count($ids))throw new QuickParseException('单据 ID 不能重复','VALIDATION',422);
        if(isset($input['expectedRevisions'])&&!is_array($input['expectedRevisions']))throw new QuickParseException('版本参数格式无效','VALIDATION',422);
        return $ids;
    }

    /**
     * Shared selection revocation. An operator delete and a recall revocation
     * obey the same mutability and revision rules; only the recorded reason,
     * the extra order fields and the receipt id differ.
     */
    public static function revokeOrders(array $state,string $owner,array $ids,array $expectedRevisions,string $reason,array $extra=[]): array
    {
        $before=[];$after=[];$deleted=[];
        foreach($ids as $id){
            $order=OrderLedger::find($state,$owner,$id,true);$deleted[]=$id;
            if(!OrderLedger::active($order))continue;
            OrderLedger::mutable($state,$order);self::revision($order,$expectedRevisions[$id]??null);
            $before[]=$order;$after[$id]=self::deleted($order,$reason,$extra);
        }
        return [self::replace($state,$after),['deletedOrderIds'=>$deleted],$before,array_values($after)];
    }
    public function deleteSelected(string $owner,array $input): array
    {
        $ids=self::orderIds($input);
        return $this->mutate($owner,'delete-selected',$input,fn($state)=>self::revokeOrders($state,$owner,$ids,$input['expectedRevisions']??[],'SELECTED'));
    }
    public function deleteCurrent(string $owner,array $input): int
    {
        $market=QuickParser::market($input['lotteryCode']??null);$issue=$input['issueNumber']??null;
        if(!is_string($issue)||!preg_match('/^\d{7}$/D',$issue))throw new QuickParseException('删除范围必须指定当前期号','VALIDATION',422);
        if(!empty($input['keyword'])||!empty($input['status']))throw new QuickParseException('筛选结果请先勾选再删除','SELECTION_REQUIRED',422);
        return $this->mutate($owner,'delete-current',$input,function($state)use($owner,$input,$market,$issue){
            $current=IssueCatalog::current($state,$market);
            if($current['issueNumber']!==$issue)throw new QuickParseException('当前期已变化，请刷新后重试','ISSUE_CHANGED',409);
            $query=['salespersonId'=>OrderQuery::text($input,'salespersonId'),'allSalespeople'=>'true'];
            $page=OrderQuery::page(OrderLedger::visible($state,$owner),$query,$market,$issue,OrderViewPolicy::limit($state,$owner));
            if(isset($input['expectedViewRevision'])&&(!is_string($input['expectedViewRevision'])||!hash_equals($page['viewRevision'],$input['expectedViewRevision'])))throw new QuickParseException('单据范围已变化，请刷新后重新确认','ORDER_SCOPE_CHANGED',409);
            $before=[];$after=[];
            foreach(OrderLedger::visible($state,$owner) as $order){
                if($order['lotteryCode']!==$market||$order['issueNumber']!==$issue||($query['salespersonId']!==''&&$order['salespersonId']!==$query['salespersonId']))continue;
                OrderLedger::mutable($state,$order);$before[]=$order;$after[$order['id']]=self::deleted($order,'CURRENT_SCOPE');
            }
            return [self::replace($state,$after),count($after),$before,array_values($after)];
        });
    }
    public function deleteItem(string $owner,string $id,string $itemId,array $input): array
    {
        return $this->mutate($owner,'delete-item',array_merge($input,['orderId'=>$id,'itemId'=>$itemId]),function($state)use($owner,$id,$itemId,$input){
            $order=OrderLedger::find($state,$owner,$id,true);$before=$order;
            $deletedItem=$order['removedItems'][$itemId]??null;
            if($deletedItem)return [$state,['deleted'=>true,'orderDeleted'=>!OrderLedger::active($order)],[],[]];
            OrderLedger::mutable($state,$order);self::revision($order,$input['expectedRevision']??null);
            $items=[];
            foreach($order['items'] as $item){if($item['id']===$itemId)$deletedItem=$item;else $items[]=$item;}
            if(!$deletedItem)throw new QuickParseException('明细项不存在','ORDER_ITEM_NOT_FOUND',404);
            $order['removedItems'][$itemId]=$deletedItem;$order['items']=$items;
            $order['totalAmount']=number_format(array_sum(array_map(fn($i)=>$i['cents']??PlayRules::cents($i['amount']),$items))/100,2,'.','');
            $order['combinationCount']=count($items);$order['selectionText']=implode(' / ',array_column($items,'label'));
            $order['updatedAt']=date(DATE_ATOM);$order['revision']=($order['revision']??0)+1;
            if(!$items){$order['status']='DELETED';$order['deletedAt']=date(DATE_ATOM);$order['deletedReason']='LAST_ITEM';}
            return [self::replace($state,[$id=>$order]),['deleted'=>true,'orderDeleted'=>!$items,'remainingCount'=>count($items)],[$before],[$order]];
        });
    }
    public function insertAfter(string $owner,string $id,array $input): array
    {
        $raw=$input['rawText']??null;
        if(!is_string($raw)||trim($raw)===''||QuickTraceService::units($raw)>2000)throw new QuickParseException('插入原文必须为1至2000字符','VALIDATION',422);
        if(!isset($input['requestId']))throw new QuickParseException('缺少插入请求 ID','VALIDATION',422);
        return $this->mutate($owner,'insert-after',array_merge($input,['targetOrderId'=>$id]),function($state)use($owner,$id,$input,$raw){
            $anchor=OrderLedger::find($state,$owner,$id);
            MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
            if(($anchor['salespersonId']??'manager')==='manager')MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
            foreach($state['salespersons']??[] as $personRow)if((string)($personRow['id']??'')===(string)($anchor['salespersonId']??'')&&($personRow['accountType']??'')==='ADMIN_REPLENISHMENT')MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
            OrderLedger::mutable($state,$anchor);self::revision($anchor,$input['expectedRevision']??null);
            $person=QuickTraceService::person($state,$anchor['salespersonId']);
            $parsed=QuickTraceService::analyze($state,$person,['rawText'=>$raw,'defaultLotteryCode'=>$anchor['lotteryCode']]);
            foreach($parsed['trace']['parseResult']['unresolvedBlocks'] as $block)if(isset($block['errorCode']))throw new QuickParseException($block['message'],$block['errorCode'],$block['errorStatus']??400);
            if(!$parsed['trace']['saveable'])throw new QuickParseException('插入原文仍有未决片段或规则复核提示，请修改后重试','TRACE_UNRESOLVED',409);
            foreach($parsed['groups'] as $group)if(IssueCatalog::current($state,$group['lotteryCode'])['status']!=='OPEN')throw new QuickParseException('当前期不接受录单','ISSUE_CLOSED',409);
            $orders=[];$batch='insert_'.bin2hex(random_bytes(12));
            foreach($parsed['groups'] as $index=>$group){
                $items=$group['items'];
                $orders[]=OrderLedger::normalize(['id'=>'order_'.bin2hex(random_bytes(12)),'ownerId'=>$owner,'requestId'=>$input['requestId'].'_'.$index,
                    'sourceBatchId'=>$batch,'insertedAfterOrderId'=>$id,'rawText'=>$raw,'salespersonId'=>$anchor['salespersonId'],'salespersonName'=>$person['name'],
                    'lotteryCode'=>$group['lotteryCode'],'issueNumber'=>$group['issueNumber'],'playName'=>$group['playName'],'playCode'=>$group['playCode'],
                    'totalAmount'=>number_format(array_sum(array_column($items,'cents'))/100,2,'.',''),'combinationCount'=>count($items),'items'=>$items,
                    'selectionText'=>implode(' / ',array_column($items,'label')),'configSnapshot'=>$group['configSnapshot'],'profileUpdatedAt'=>PlayConfig::profile($person)['updatedAt'],
                    'status'=>'RECORDED','createdAt'=>date('Y-m-d H:i:s')]);
            }
            foreach($state['orders'] as $index=>$order)if($order['id']===$id){array_splice($state['orders'],$index,0,array_reverse($orders));break;}
            return [$state,['id'=>$orders[0]['id'],'orderIds'=>array_column($orders,'id'),'betCount'=>$parsed['trace']['executableBetCount'],'totalAmount'=>$parsed['trace']['executableTotal'],[], $orders]];
        });
    }
}