<?php
namespace app\support;

/** Local review protocol: recompute and replace the entire selected scope atomically. */
final class OrderReviewService
{
    public function __construct(private JsonStore $store) {}

    private static function order(array $state, string $owner, string $id): array
    {
        $order=OrderLedger::find($state,$owner,$id);OrderViewPolicy::assertOrder($state,$owner,$order);return $order;
    }
    private static function scope(array $state, string $owner, array $order, bool $wholeSource): array
    {
        if (!$wholeSource || empty($order['sourceBatchId'])) return [$order];
        return array_map([OrderLedger::class,'normalize'],array_values(array_filter($state['orders'],fn($row)=>OrderLedger::owned($row,$owner) && ($row['sourceBatchId']??null)===$order['sourceBatchId'])));
    }
    private static function prepare(array $state, string $owner, array $input): array
    {
        $order=null; $scope=[];
        if (isset($input['orderId'])) {
            if (!is_string($input['orderId'])) throw new QuickParseException('单据 ID 格式错误', 'VALIDATION', 422);
            $order=self::order($state,$owner,$input['orderId']);
            $input['salespersonId']=$order['salespersonId']; $input['defaultLotteryCode']=$order['lotteryCode']; $input['issueNumber']=$order['issueNumber'];
            // All split orders share the original fallback, independent of which row opened the dialog.
            if (!empty($order['sourceFallbackPlayCode'])) $input['fallbackPlayCode']=$order['sourceFallbackPlayCode'];
            $scope=self::scope($state,$owner,$order,($input['wholeSource']??true)!==false);
        }
        $person=QuickTraceService::person($state,$input['salespersonId']??null);
        $parsed=QuickTraceService::analyze($state,$person,$input);
        if ($order) {
            $revision=ParserRuleConfig::digest($scope);
            $parsed['trace']['orderRevision']=$revision;
            $parsed['trace']['scopeOrderIds']=array_column($scope,'id');
            $parsed['trace']['originalTotal']=array_sum(array_map(fn($o)=>OrderLedger::active($o)?(int)round($o['totalAmount']*100):0,$scope))/100;
            $parsed['trace']['sourceHasDeletions']=(bool)array_filter($scope,fn($o)=>!OrderLedger::active($o)||!empty($o['removedItems']));
            $parsed['trace']['traceCheck']=hash('sha256',$owner.':'.$revision.':'.$parsed['trace']['traceCheck']);
        }
        return $parsed+['order'=>$order,'scope'=>$scope,'person'=>$person];
    }
    public function trace(string $owner,array $input): array
    {
        $state=$this->store->read();MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
        return self::prepare($state,$owner,$input)['trace'];
    }
    public function items(string $owner,string $id): array { $state=$this->store->read();$order=OrderLedger::find($state,$owner,$id,true);if(!OrderLedger::active($order))return [];OrderViewPolicy::assertOrder($state,$owner,$order,true);return OrderLedger::items($order); }
    public function reviews(string $owner,string $id): array
    {
        $state=$this->store->read(); self::order($state,$owner,$id);
        return array_values(array_filter($state['textReviews']??[],fn($row)=>$row['ownerId']===$owner && $row['orderId']===$id));
    }
    public function save(string $owner,string $id,string $operation,array $input): array
    {
        $check=$input['traceCheck']??null;
        if (!is_string($check) || !preg_match('/^[a-f0-9]{64}$/D',$check)) throw new QuickParseException('请先试算并核对新的金额', 'TRACE_REQUIRED', 409);
        $requestId=$input['requestId']??$check;
        if (!is_string($requestId) || !preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId)) throw new QuickParseException('请求 ID 格式错误','VALIDATION',422);
        $receiptKey=hash('sha256',$owner.':'.$id.':'.$requestId);
        $hash=hash('sha256',$operation.json_encode($input,JSON_UNESCAPED_UNICODE)); $result=null;
        $this->store->update(function(array $state)use($owner,$id,$operation,$input,$check,$receiptKey,$hash,&$result){
            $receipt=$state['orderReviewReceipts'][$receiptKey]??null;
            if ($receipt) {
                if (!hash_equals($receipt['hash'],$hash)) throw new QuickParseException('相同请求 ID 的内容不同','IDEMPOTENCY_CONFLICT',409);
                $result=$receipt['response']; return $state;
            }
            $order=self::order($state,$owner,$id);
            MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
            $review=$operation==='text-review';
            if (!in_array($order['status'], $review?['ERROR']:['RECORDED'],true)) throw new QuickParseException('当前单据状态不允许此操作','ORDER_STATE_CHANGED',409);
            if (!$review && !empty($input['annotations'])) throw new QuickParseException('替换原文不能同时确认附言','QUICK_BET_REVIEW_INVALID');
            if (array_key_exists('originalRawText',$input) && $input['originalRawText']!==($order['rawText']??'')) throw new QuickParseException('原单已变化，请重新打开核对','ORDER_CHANGED',409);
            $whole=$operation!=='reparse';
            // A single-row reparse cannot leave the remainder of an existing source batch inconsistent.
            if (!$whole && count(self::scope($state,$owner,$order,true))>1) throw new QuickParseException('此原文含多张单据，请整体重新解析','SOURCE_BATCH_REQUIRED',409);
            $parsed=self::prepare($state,$owner,array_merge($input,['orderId'=>$id,'wholeSource'=>$whole]));
            $trace=$parsed['trace'];
            if (!hash_equals($trace['traceCheck'],$check)) throw new QuickParseException('原文、单据、期次或配置已变化，请重新试算','TRACE_CHANGED',409);
            if ($trace['sourceHasDeletions'] && ($input['acknowledgeSourceDeletions']??false)!==true) throw new QuickParseException('此来源有删除记录，请核对重新生成的全部条目后保存','SOURCE_DELETIONS_REVIEW_REQUIRED',409);
            if (!$trace['saveable']) throw new QuickParseException('仍有未决片段或组合待复核，请修改原文或确认附言后重新试算','TRACE_UNRESOLVED',409);
            if ($review && (($input['ruleSetVersion']??'')!==$trace['ruleSetVersion'] || ($input['issueNumber']??'')!==$trace['issueNumber'] || ($input['betCount']??null)!==$trace['executableBetCount'] || !is_numeric($input['totalAmount']??null) || abs((float)$input['totalAmount']-$trace['executableTotal'])>0.000001)) throw new QuickParseException('核对结果已变化，请重新试算','TRACE_CHANGED',409);
            foreach ($parsed['scope'] as $old) {
                $current=IssueCatalog::current($state,$old['lotteryCode']);
                if (($old['status']!==$order['status'] && $old['status']!=='DELETED') || $old['salespersonId']!==$order['salespersonId']) throw new QuickParseException('来源批次内容已变化','ORDER_CHANGED',409);
                if (OrderLedger::active($old) && ($old['rawText']??'')!==($order['rawText']??'')) throw new QuickParseException('来源批次内容已变化','ORDER_CHANGED',409);
                if ($current['issueNumber']!==$old['issueNumber'] || $current['status']!=='OPEN') throw new QuickParseException('原单期次已关闭或变化','ISSUE_CLOSED',409);
            }
            foreach ($parsed['groups'] as $group) if (IssueCatalog::current($state,$group['lotteryCode'])['status']!=='OPEN') throw new QuickParseException('当前期不接受录单','ISSUE_CLOSED',409);
            $now=date(DATE_ATOM); $replacements=[]; $oldByGroup=[];
            foreach ($parsed['scope'] as $old) $oldByGroup[$old['lotteryCode'].':'.$old['playCode']]=$old;
            $usedIds=[];
            foreach ($parsed['groups'] as $index=>$group) {
                $old=$oldByGroup[$group['lotteryCode'].':'.$group['playCode']]??null;
                $newId=$old['id']??'order_'.bin2hex(random_bytes(12)); $usedIds[]=$newId;
                $items=$group['items'];
                $replacement=array_merge($old??$order,['id'=>$newId,'requestId'=>$old['requestId']??'review_'.bin2hex(random_bytes(12)),'ownerId'=>$owner,'rawText'=>$input['rawText'],
                    'sourceBatchId'=>$order['sourceBatchId']??'review-source-'.$id,
                    'lotteryCode'=>$group['lotteryCode'],'issueNumber'=>$group['issueNumber'],'playName'=>$group['playName'],'playCode'=>$group['playCode'],
                    'totalAmount'=>number_format(array_sum(array_column($items,'cents'))/100,2,'.',''),'combinationCount'=>count($items),'items'=>$items,
                    'selectionText'=>implode(' / ',array_column($items,'label')),'configSnapshot'=>$group['configSnapshot'],
                    'profileUpdatedAt'=>PlayConfig::profile($parsed['person'])['updatedAt'],'status'=>'RECORDED','updatedAt'=>$now,
                    'revision'=>($old['revision']??0)+1,'annotations'=>$trace['annotations']]);
                unset($replacement['deletedAt'],$replacement['deletedReason'],$replacement['removedItems']);
                $replacements[]=OrderLedger::normalize($replacement);
            }
            $oldIds=array_column($parsed['scope'],'id');
            $next=[]; $inserted=false;
            foreach ($state['orders'] as $row) {
                if (in_array($row['id'],$oldIds,true)) {
                    if(!$inserted){$next=array_merge($next,$replacements);$inserted=true;}
                    if(!in_array($row['id'],$usedIds,true)){
                        if(OrderLedger::active($row))$row=array_merge($row,['status'=>'DELETED','deletedAt'=>$now,'deletedReason'=>'REPARSED','revision'=>($row['revision']??0)+1]);
                        $next[]=OrderLedger::normalize($row);
                    }
                }
                else $next[]=$row;
            }
            $state['orders']=$next;
            $auditId='review_'.bin2hex(random_bytes(12));
            $state['orderRevisions'][]=['id'=>$auditId,'ownerId'=>$owner,'operation'=>$operation,'before'=>$parsed['scope'],'after'=>$replacements,'trace'=>$trace,'createdAt'=>$now];
            foreach ($trace['annotations'] as $annotation) foreach ($replacements as $replacement) $state['textReviews'][]=['ownerId'=>$owner,'orderId'=>$replacement['id'],'originalText'=>$input['rawText'],'rangeStart'=>$annotation['start'],'rangeEnd'=>$annotation['end'],'annotationText'=>$annotation['text'],'ruleSetVersion'=>$trace['ruleSetVersion'],'createdAt'=>$now];
            foreach ($state['quickTasks']??[] as $key=>$task) if ($task['ownerId']===$owner && array_intersect($task['orderIds'],$oldIds)) {
                $state['quickTasks'][$key]['orderIds']=array_values(array_unique(array_merge(array_diff($task['orderIds'],$oldIds),$usedIds)));
                $state['quickTasks'][$key]['orderId']=$state['quickTasks'][$key]['orderIds'][0];
            }
            $result=['orderIds'=>$usedIds,'betCount'=>$trace['executableBetCount'],'totalAmount'=>$trace['executableTotal'],'reviewId'=>$auditId];
            $state['orderReviewReceipts'][$receiptKey]=['hash'=>$hash,'response'=>$result]; return $state;
        });
        return $result;
    }
}
