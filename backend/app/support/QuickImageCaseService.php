<?php
namespace app\support;

/** Account-scoped original image retention and optional real OCR queue. */
final class QuickImageCaseService
{
    private const MIME = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    private const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private JsonStore $store, ?string $storage = null)
    {
        $this->storage = $storage ?: (getenv('DFH_IMAGE_CASE_STORAGE') ?: dirname(__DIR__, 2).'/runtime/image-cases');
        if (!is_dir($this->storage) && !mkdir($this->storage, 0700, true) && !is_dir($this->storage)) throw new \RuntimeException('图片存储目录不可用');
    }
    private string $storage;

    private static function id(string $value): string { return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) ? $value : ''; }
    private static function text(mixed $value, string $name, int $max, bool $empty = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || (!$empty && trim($value) === '') || mb_strlen($value) > $max) throw new \InvalidArgumentException($name.'参数无效');
        return trim($value);
    }
    private static function public(array $row): array
    {
        return ['id' => $row['id'], 'ownerId' => $row['ownerId'], 'sourceType' => $row['sourceType'], 'sourceKey' => $row['sourceKey'],
            'wechatAccountKey' => $row['wechatAccountKey'], 'conversationName' => $row['conversationName'], 'salespersonId' => $row['salespersonId'],
            'fallbackLotteryCode' => $row['fallbackLotteryCode'], 'contentType' => $row['contentType'], 'sizeBytes' => $row['sizeBytes'],
            'status' => $row['status'], 'ocrText' => $row['ocrText'], 'errorMessage' => $row['errorMessage'], 'orderId' => $row['orderId'],
            'orderIds'=>$row['orderIds']??[],'ocrAvailable'=>ImageOcrEngine::configured(),'ocrEngine'=>$row['ocrEngine']??null,
            'manuallyCorrected'=>$row['manuallyCorrected']??false,'sourceIssueNumber'=>$row['sourceIssueNumber']??null,
            'createdAt' => $row['createdAt'], 'updatedAt' => $row['updatedAt'], 'imageUrl' => '/api/bets/quick/image-cases/'.rawurlencode($row['id']).'/image'];
    }

    public function create(string $ownerId, array $input): array
    {
        if (array_diff(array_keys($input), ['sourceType','sourceKey','wechatAccountKey','conversationName','salespersonId','fallbackLotteryCode','contentType','imageBase64'])) throw new \InvalidArgumentException('图片参数无效');
        $sourceType = self::text($input['sourceType'] ?? '', 'sourceType', 20);
        if ($sourceType !== 'PASTE') throw new \InvalidArgumentException('当前仅支持浏览器主动粘贴的图片');
        $sourceKey = self::text($input['sourceKey'] ?? '', 'sourceKey', 160);
        $contentType = self::text($input['contentType'] ?? '', 'contentType', 40);
        if (!isset(self::MIME[$contentType])) throw new \InvalidArgumentException('只支持 PNG、JPEG、WebP 或 GIF 图片');
        $encoded = $input['imageBase64'] ?? null;
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES * 2 || !preg_match('/^[A-Za-z0-9+\/=\r\n]+$/D', $encoded)) throw new \InvalidArgumentException('图片内容无效');
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) throw new \InvalidArgumentException('图片不得超过 20 MB');
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($detected !== $contentType || !isset(self::MIME[$detected])) throw new \InvalidArgumentException('图片 MIME 与内容不一致');
        $dimensions=@getimagesizefromstring($bytes);
        if(!$dimensions||$dimensions[0]<1||$dimensions[1]<1||$dimensions[0]*$dimensions[1]>40000000)throw new \InvalidArgumentException('图片无法解码或超过4000万像素');
        $wechatKey = $input['wechatAccountKey'] ?? null;
        if ($wechatKey !== null && (!is_string($wechatKey) || mb_strlen($wechatKey) > 160)) throw new \InvalidArgumentException('微信账号标识无效');
        $conversation = $input['conversationName'] ?? null;
        if ($conversation !== null && (!is_string($conversation) || mb_strlen($conversation) > 200)) throw new \InvalidArgumentException('会话名称无效');
        $salesperson = $input['salespersonId'] ?? null;
        if ($salesperson !== null && !is_string($salesperson) && !is_int($salesperson)) throw new \InvalidArgumentException('业务员参数无效');
        $fallback = $input['fallbackLotteryCode'] ?? 'MACAU';
        if (!is_string($fallback) || !in_array($fallback, ['MACAU','HONGKONG','HONG_KONG'], true)) throw new \InvalidArgumentException('彩种参数无效');
        $state=$this->store->read();$personId=$salesperson===null?'manager':(string)$salesperson;
        $fingerprint=hash('sha256',json_encode([$personId,$fallback,$wechatKey,$conversation,$contentType,hash('sha256',$bytes)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $key = hash('sha256', $ownerId.':'.$sourceKey); $existing = null;
        foreach ($state['quickImageCases'] ?? [] as $row) if (is_array($row) && ($row['ownerId'] ?? '') === $ownerId && ($row['sourceKey'] ?? '') === $sourceKey) { $existing = $row; break; }
        if ($existing) {if(isset($existing['requestHash'])&&!hash_equals($existing['requestHash'],$fingerprint))throw new QuickParseException('相同图片来源编号的内容不同','IDEMPOTENCY_CONFLICT',409);return self::public($existing);}
        if(!array_filter($state['salespersons'],fn($p)=>(string)$p['id']===$personId&&($p['status']??'ACTIVE')!=='DELETED'))throw new QuickParseException('业务员不存在','SALESPERSON_NOT_FOUND',404);
        $queued=ImageOcrEngine::configured();
        if($queued){MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');}
        $id = 'img_'.bin2hex(random_bytes(12)); $dir = $this->storage.'/'.hash('sha256',$ownerId); if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('图片账号目录不可用');
        $path = $dir.'/'.$id.'.'.self::MIME[$contentType];
        if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) throw new \RuntimeException('图片保存失败');
        @chmod($path, 0600);
        $now = date(DATE_ATOM); $row = ['id'=>$id,'ownerId'=>$ownerId,'sourceType'=>$sourceType,'sourceKey'=>$sourceKey,'wechatAccountKey'=>$wechatKey,
            'conversationName'=>$conversation,'salespersonId'=>$salesperson === null ? null : (string)$salesperson,'fallbackLotteryCode'=>$fallback === 'HONG_KONG' ? 'HONGKONG' : $fallback,
            'contentType'=>$contentType,'sizeBytes'=>strlen($bytes),'filePath'=>$path,'status'=>$queued?'OCR_QUEUED':'RECEIVED','ocrText'=>null,'errorMessage'=>null,'orderId'=>null,'createdAt'=>$now,'updatedAt'=>$now,
            'requestHash'=>$fingerprint,'sourceIssueNumber'=>IssueCatalog::current($state,$fallback==='HONG_KONG'?'HONGKONG':$fallback)['issueNumber']];
        $result = $row;
        try {
            $this->store->update(function(array $state) use ($row, $key, &$result) {
                $state['quickImageCases'] ??= []; $state['quickImageCaseReceipts'] ??= [];
                $receipt = $state['quickImageCaseReceipts'][$key] ?? null;
                if (is_array($receipt) && isset($state['quickImageCases'][$receipt['caseId']])) {
                    $result = $state['quickImageCases'][$receipt['caseId']];
                    if(isset($result['requestHash'])&&!hash_equals($result['requestHash'],$row['requestHash']))throw new QuickParseException('相同图片来源编号的内容不同','IDEMPOTENCY_CONFLICT',409);
                    return $state;
                }
                if($row['status']==='OCR_QUEUED'){MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');}
                $state['quickImageCases'][$row['id']] = $row;
                $state['quickImageCaseReceipts'][$key] = ['caseId'=>$row['id'],'createdAt'=>$row['createdAt']];
                return $state;
            });
        } catch (\Throwable $e) { @unlink($path); throw $e; }
        if (($result['id'] ?? null) !== $id) @unlink($path);
        return self::public($result);
    }
    public function list(string $ownerId, array $query = []): array
    {
        if (array_diff(array_keys($query), ['accountKey'])) throw new \InvalidArgumentException('图片列表参数无效');
        $account = $query['accountKey'] ?? null; if ($account !== null && (!is_string($account) || mb_strlen($account) > 160)) throw new \InvalidArgumentException('账号标识无效');
        $state=$this->store->read();$rows = array_values(array_filter($state['quickImageCases'] ?? [], static fn($row) => is_array($row) && ($row['ownerId'] ?? '') === $ownerId && ($account === null || ($row['wechatAccountKey'] ?? null) === $account)));
        usort($rows, static fn($a,$b) => strcmp((string)($b['createdAt']??''),(string)($a['createdAt']??''))); return array_map(fn($row)=>self::public(self::orderState($row,$state)),$rows);
    }
    public function detail(string $ownerId, string $id): array
    { $row = $this->find($ownerId,$id); return self::public(self::orderState($row,$this->store->read())); }
    public function stamp(string $ownerId): string
    { return hash('sha256',json_encode([$ownerId,$this->list($ownerId)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)); }
    public function recognize(string $ownerId,string $id): array
    {
        if(!ImageOcrEngine::configured())throw new QuickParseException('OCR引擎未配置','OCR_UNAVAILABLE',503);
        $this->find($ownerId,$id);$result=null;
        $this->store->update(function($state)use($ownerId,$id,&$result){
            MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
            $case=&$state['quickImageCases'][$id];if(!is_array($case)||$case['ownerId']!==$ownerId)throw new QuickParseException('图片案例不存在','IMAGE_CASE_NOT_FOUND',404);
            if(in_array($case['status'],['RECEIVED','OCR_FAILED'],true)){
                self::assertSourceIssue($state,$case);
                $case['status']='OCR_QUEUED';$case['ocrPhase']='OCR';unset($case['leaseUntil'],$case['leaseToken']);$case['errorMessage']=null;$case['updatedAt']=date(DATE_ATOM);
            }
            $result=$case;return $state;
        });return self::public($result);
    }
    public function repair(string $ownerId,string $id,array $input): array
    {
        if(array_diff(array_keys($input),['rawText','requestId','traceCheck']))throw new \InvalidArgumentException('图片修复参数无效');
        $this->find($ownerId,$id);
        // The published client consumes this as a suggestion. Only an explicit
        // rawText/requestId confirmation below may enter the recording queue.
        if(!$input)return $this->suggestRepair($ownerId,$id);
        $requestId=$input['requestId']??null;
        if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('图片修复请求编号无效');
        $text=self::text($input['rawText']??null,'修正文字',20000);$digest=hash('sha256',$text);$result=null;$traceCheck=$input['traceCheck']??null;
        if($traceCheck!==null&&(!is_string($traceCheck)||!preg_match('/^[a-f0-9]{64}$/D',$traceCheck)))throw new \InvalidArgumentException('修复核对凭据无效');
        $this->store->update(function($state)use($ownerId,$id,$requestId,$text,$digest,$traceCheck,&$result){
            MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
            $case=&$state['quickImageCases'][$id];if(!is_array($case)||$case['ownerId']!==$ownerId)throw new QuickParseException('图片案例不存在','IMAGE_CASE_NOT_FOUND',404);
            $receipt=$case['repairReceipts'][$requestId]??null;
            if($receipt!==null){if(!hash_equals($receipt,$digest))throw new QuickParseException('相同图片修复编号的文字不同','IDEMPOTENCY_CONFLICT',409);$result=$case;return $state;}
            if(!in_array($case['status'],['RECEIVED','REVIEW_REQUIRED','OCR_FAILED'],true))throw new QuickParseException('图片正在处理或已经入单，请勿重复修复','IMAGE_CASE_STATE_CHANGED',409);
            self::assertSourceIssue($state,$case);
            if($traceCheck!==null){
                $trace=QuickTraceService::analyze($state,QuickTraceService::person($state,$case['salespersonId']),['rawText'=>$text,'defaultLotteryCode'=>$case['fallbackLotteryCode'],'issueNumber'=>$case['sourceIssueNumber']])['trace'];
                if(!$trace['saveable']||!hash_equals($trace['traceCheck'],$traceCheck))throw new QuickParseException('原文或配置已变化，请重新预览核对','TRACE_CHANGED',409);
            }
            if(count($case['repairReceipts']??[])>=20)throw new QuickParseException('此图片修正次数已达上限，请核对后重新提交','IMAGE_REPAIR_LIMIT',409);
            $case['repairReceipts'][$requestId]=$digest;$case['ocrAttempt']=($case['ocrAttempt']??0)+1;
            $case['ocrText']=$text;$case['ocrPhase']='RECORDING';$case['status']='OCR_PROCESSING';$case['errorMessage']=null;$case['updatedAt']=date(DATE_ATOM);
            $case['repairTraceCheck']=$traceCheck;
            $case['manuallyCorrected']=true;$result=$case;return $state;
        });return self::public($result);
    }
    private function suggestRepair(string $ownerId,string $id): array
    {
        $row=$this->find($ownerId,$id);$state=$this->store->read();
        MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
        if(!in_array($row['status'],['RECEIVED','REVIEW_REQUIRED','OCR_FAILED'],true))throw new QuickParseException('当前图片状态不允许生成修复建议','IMAGE_CASE_STATE_CHANGED',409);
        self::assertSourceIssue($state,$row);
        $original=$row['ocrText']??'';
        if(trim($original)==='')throw new QuickParseException('当前没有可复核的识别文字，请先识别图片或手工填写','IMAGE_REPAIR_TEXT_UNAVAILABLE',409);
        $person=QuickTraceService::person($state,$row['salespersonId']);
        $trace=QuickTraceService::analyze($state,$person,['rawText'=>$original,'defaultLotteryCode'=>$row['fallbackLotteryCode'],'issueNumber'=>$row['sourceIssueNumber']])['trace'];
        $text=$trace['effectiveNormalizedText'];
        return ['text'=>$text,'fragments'=>[['original'=>$original,'text'=>$text,'needsReview'=>$text!==$original||!$trace['saveable'],'alternatives'=>[]]],
            'method'=>'PARSER_NORMALIZATION','note'=>'使用当前解析规则复核文字；未执行增强图像识别。请对照原图核对，建议不会自动入单。',
            'saveable'=>$trace['saveable'],'betCount'=>$trace['executableBetCount'],'totalAmount'=>$trace['executableTotal'],
            'parserIdentity'=>$trace['parserIdentity']];
    }
    private static function assertSourceIssue(array $state,array $row): void
    {
        if(empty($row['sourceIssueNumber']))throw new QuickParseException('原图未保留来源期号，请核实期次后重新提交','IMAGE_SOURCE_ISSUE_UNKNOWN',409);
        if(IssueCatalog::current($state,$row['fallbackLotteryCode'])['issueNumber']!==$row['sourceIssueNumber'])throw new QuickParseException('图片来源期号已变化，请核实后重新提交','ISSUE_CHANGED',409);
    }
    private static function orderDto(array $order): array
    {
        $dto=OrderDisplayProjection::order($order);
        return array_merge($dto,['status'=>$dto['displayStatus']??$order['status'],'items'=>OrderDisplayProjection::items($order)]);
    }
    public function linkedOrder(string $ownerId,string $id): array
    {
        $row=$this->find($ownerId,$id);$state=$this->store->read();
        if(empty($row['orderId']))throw new QuickParseException('图片尚无关联单据','IMAGE_ORDER_NOT_FOUND',404);
        $order=OrderLedger::find($state,$ownerId,$row['orderId']);OrderViewPolicy::assertOrder($state,$ownerId,$order);
        $orders=[];
        foreach(array_unique(array_merge([$row['orderId']],$row['orderIds']??[])) as $orderId){
            try{$linked=OrderLedger::find($state,$ownerId,$orderId);OrderViewPolicy::assertOrder($state,$ownerId,$linked);$orders[]=self::orderDto($linked);}
            catch(QuickParseException $e){if(!in_array($e->errorCode,['ORDER_NOT_FOUND','ORDER_VIEW_LIMIT_EXCEEDED'],true))throw $e;}
        }
        return array_merge(self::orderDto($order),['orderIds'=>array_column($orders,'id'),'linkedOrders'=>$orders]);
    }
    public function forOrder(string $ownerId,string $orderId): array
    {
        if(self::id($orderId)==='')throw new \InvalidArgumentException('单据编号无效');
        $state=$this->store->read();$order=OrderLedger::find($state,$ownerId,$orderId);OrderViewPolicy::assertOrder($state,$ownerId,$order);
        foreach($state['quickImageCases']??[] as $row)if(($row['ownerId']??null)===$ownerId&&in_array($orderId,array_merge([$row['orderId']??null],$row['orderIds']??[]),true))return self::public(self::orderState($row,$state));
        throw new QuickParseException('单据没有关联图片','IMAGE_CASE_NOT_FOUND',404);
    }
    public function image(string $ownerId, string $id): array
    { $row=$this->find($ownerId,$id); if (!is_file($row['filePath'])) throw new QuickParseException('原图不存在','IMAGE_NOT_FOUND',404); return ['bytes'=>file_get_contents($row['filePath']),'contentType'=>$row['contentType']]; }
    private function find(string $ownerId,string $id): array
    { if (self::id($id)==='') throw new \InvalidArgumentException('图片编号无效'); foreach ($this->store->read()['quickImageCases']??[] as $row) if (is_array($row)&&($row['id']??'')===$id&&($row['ownerId']??'')===$ownerId)return $row; throw new QuickParseException('图片案例不存在','IMAGE_CASE_NOT_FOUND',404); }
    private static function orderState(array $row,array $state): array
    {
        if($row['status']==='RESOLVED'&&!empty($row['orderIds'])){
            $ids=array_fill_keys($row['orderIds'],true);
            if(!array_filter($state['orders'],fn($order)=>isset($ids[$order['id']])&&OrderLedger::active($order)))$row['status']='ORDER_REMOVED';
        }
        return $row;
    }
}
