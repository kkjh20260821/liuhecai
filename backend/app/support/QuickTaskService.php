<?php
namespace app\support;

final class QuickTaskService
{
    public function __construct(private JsonStore $store,private mixed $clock=null) {}
    private function now(): float {return $this->clock?(float)($this->clock)():microtime(true);}

    private static function person(array $state, mixed $id): array
    {
        if($id!==null&&!is_string($id)&&!is_int($id))throw new QuickParseException('业务员 ID 格式无效','VALIDATION',422);
        $id=(string)($id??'manager');
        foreach($state['salespersons'] as $person)if((string)$person['id']===$id&&($person['status']??'ACTIVE')!=='DELETED')return $person;
        throw new QuickParseException('业务员不存在','SALESPERSON_NOT_FOUND',404);
    }
    public function preview(array $input): array
    {
        $state=$this->store->read();MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
        $person=self::person($state,$input['salespersonId']??null);
        if(($person['id']??null)==='manager'||($person['accountType']??'')==='ADMIN_REPLENISHMENT')MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
        return QuickParser::parse(ParserRuleRuntime::pin($state,$this->now()),$person,$input)['preview'];
    }
    public function enqueue(string $owner,array $input): array
    {
        $result=null;
        $this->store->update(function(array $state)use($owner,$input,&$result){
            $result=$this->enqueueInSnapshot($state,$owner,$input);
            return $state;
        });
        return $result;
    }

    public function enqueueInSnapshot(array &$state,string $owner,array $input,?string $wechatInboxId=null): array
    {
        $id=$input['taskId']??null;
        if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$id))throw new QuickParseException('任务 ID 格式无效','VALIDATION',422);
        if(str_starts_with($id,'wechat_')&&($wechatInboxId===null||!preg_match('/^wechat_'.preg_quote($wechatInboxId,'/').'_[1-9][0-9]*$/D',$id)))throw new QuickParseException('任务 ID 前缀已保留','VALIDATION',422);
        if(!is_string($input['rawText']??null)||trim($input['rawText'])===''||mb_strlen($input['rawText'])>20000)throw new QuickParseException('原文为空或超过长度限制','VALIDATION',422);
        foreach(['sourceRawText','sourceValidationRawText'] as $field)if(isset($input[$field])&&$input[$field]!==$input['rawText'])throw new QuickParseException('完整原文与来源校验文本不一致','VALIDATION',422);
        foreach(['sourceOrder','sourceValidationOrder'] as $field)if(isset($input[$field])&&$input[$field]!==0)throw new QuickParseException('当前入口只接受完整原单','VALIDATION',422);
        if(isset($input['sourceBatchId'])&&(!is_string($input['sourceBatchId'])||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$input['sourceBatchId'])))throw new QuickParseException('来源批次 ID 无效','VALIDATION',422);
        if(isset($input['previewCheck'])&&(!is_string($input['previewCheck'])||!preg_match('/^[a-f0-9]{64}$/D',$input['previewCheck'])))throw new QuickParseException('预览校验信息无效','QUICK_PREVIEW_REQUIRED',409);
        if(isset($input['sourceTraceCheck'])&&(!is_string($input['sourceTraceCheck'])||!preg_match('/^[a-f0-9]{64}$/D',$input['sourceTraceCheck'])))throw new QuickParseException('来源核对凭据无效','TRACE_CHANGED',409);
        $key=hash('sha256',$owner.':'.$id);$hash=ParserRuleConfig::digest($input);$legacyHash=hash('sha256',json_encode($input,JSON_UNESCAPED_UNICODE));
        $state['quickTasks']??=[];
        if(isset($state['quickTasks'][$key])){
            $existing=$state['quickTasks'][$key];
            if(($existing['wechatInboxId']??null)!==$wechatInboxId)throw new QuickParseException('任务来源不一致','IDEMPOTENCY_CONFLICT',409);
            if(!hash_equals($existing['requestHash'],$hash)&&!hash_equals($existing['requestHash'],$legacyHash))throw new QuickParseException('相同任务 ID 的内容不同','IDEMPOTENCY_CONFLICT',409);
            return self::publicTask($existing);
        }
        MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
        $person=self::person($state,$input['salespersonId']??null);
        if(($person['id']??null)==='manager'||($person['accountType']??'')==='ADMIN_REPLENISHMENT')MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
        $active=array_filter($state['quickTasks'],fn($task)=>$task['ownerId']===$owner&&in_array($task['status'],['PENDING','PROCESSING','PREVIEW'],true));
        if(count($active)>=50)throw new QuickParseException('待处理任务已满，请等待处理完成','QUICK_QUEUE_FULL',429);
        $fallback=QuickParser::market($input['sourceLotteryCode']??$input['fallbackLotteryCode']??'MACAU');
        if(($input['sourceIssueNumber']??'')!==IssueCatalog::current($state,$fallback)['issueNumber'])throw new QuickParseException('当前期已变化，请重新核对','ISSUE_CHANGED',409);
        $parseState=ParserRuleRuntime::pin($state,$this->now());
        if(isset($input['sourceTraceCheck'])){
            $trace=QuickTraceService::analyze($parseState,$person,['rawText'=>$input['rawText'],'defaultLotteryCode'=>$fallback,'fallbackPlayCode'=>$input['fallbackPlayCode']??'TE_MA','issueNumber'=>$input['sourceIssueNumber']])['trace'];
            if(!$trace['saveable']||!hash_equals($trace['traceCheck'],$input['sourceTraceCheck']))throw new QuickParseException('核对文字或配置已变化，请重新预览确认','TRACE_CHANGED',409);
        }
        $now=date(DATE_ATOM);
        $task=['taskId'=>$id,'ownerId'=>$owner,'salespersonId'=>(string)$person['id'],'status'=>'PENDING','rawText'=>$input['rawText'],
            'input'=>$input,'requestHash'=>$hash,'parserIdentity'=>ParserRuleConfig::identity($parseState),'zodiacVersions'=>array_map(fn($market)=>ZodiacConfig::forIssue($state,IssueCatalog::referenceIssue($state,$market)),IssueCatalog::MARKETS),'createdAt'=>$now,'updatedAt'=>$now,'orderId'=>null,'orderIds'=>[],
            'playName'=>null,'betCount'=>null,'totalAmount'=>null,'errorMessage'=>null,'errorCode'=>null,
            'history'=>[['status'=>'PENDING','at'=>$now]]];
        if($wechatInboxId!==null)$task['wechatInboxId']=$wechatInboxId;
        $state['quickTasks'][$key]=$task;
        return self::publicTask($task);
    }
    public function listing(string $owner,?string $person): array
    {
        $rows=[];foreach($this->store->read()['quickTasks']??[] as $task)if($task['ownerId']===$owner&&($person===null||$person===''||$task['salespersonId']===$person))$rows[]=self::publicTask($task);
        usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt']));return array_slice($rows,0,100);
    }
    public function detail(string $owner,string $id): array
    {
        $task=$this->store->read()['quickTasks'][hash('sha256',$owner.':'.$id)]??null;
        if(!$task)throw new QuickParseException('快捷任务不存在','QUICK_BET_TASK_NOT_FOUND',404);
        return self::publicTask($task);
    }
    private static function publicTask(array $task): array
    {
        return array_intersect_key($task,array_flip(['taskId','salespersonId','status','rawText','orderId','orderIds','errorMessage','errorCode','playName','betCount','totalAmount','createdAt','updatedAt','history']));
    }
    public static function assertReviewable(array $parsed): void
    {
        if($parsed['analysis']['conditionalReview']??false)throw new QuickParseException('条件玩法别名需要复核，请改成明确玩法后重新预览','QUICK_CONDITIONAL_REVIEW_REQUIRED',409);
        if(array_filter($parsed['segments'],[QuickParser::class,'implicitPool']))throw new QuickParseException('组合选择超过玩法位数但未声明复式，请明确复式或拆成固定组合后重新提交','QUICK_COMPOUND_REVIEW_REQUIRED',409);
        if(($parsed['analysis']['declaredMismatch']??false)||($parsed['analysis']['unresolvedBlocks']??[]))throw new QuickParseException('原文合计或片段尚待核对，请修改后重新预览','QUICK_TOTAL_REVIEW_REQUIRED',409);
        if(!isset($parsed['preview']))throw new QuickParseException('原文无法生成可审核的预览','QUICK_BET_NEW_UNSUPPORTED',422);
    }
    public function tick(): void
    {
        if(RecordingStatus::rejection()!==null)return;
        $snapshot=$this->store->read();$ready=false;foreach($snapshot['quickTasks']??[] as $task)if(in_array($task['status'],['PENDING','PROCESSING','PREVIEW'],true)&&!IssueDeletionGuard::freezesRecord($snapshot,$task['ownerId'],$task)){$ready=true;break;}
        if(!$ready)return;
        $this->store->update(function(array $state){
            foreach($state['quickTasks'] as &$task){
                if(!in_array($task['status'],['PENDING','PROCESSING','PREVIEW'],true))continue;
                if(IssueDeletionGuard::freezesRecord($state,$task['ownerId'],$task))continue;
                $parseDurationMs=null;
                try{
                    if(isset($state['_account'])){
                        try{AccountDirectory::writable($state['_account']);}catch(AccountException $e){throw new QuickParseException($e->getMessage(),$e->errorCode,$e->getCode());}
                    }
                    MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
                    if(isset($task['wechatInboxId']))WechatInboxService::assertQueuedBinding($state,$task);
                    $sourceMarket=QuickParser::market($task['input']['sourceLotteryCode']??$task['input']['fallbackLotteryCode']??'MACAU');
                    if($task['input']['sourceIssueNumber']!==IssueCatalog::current($state,$sourceMarket)['issueNumber'])throw new QuickParseException('当前期已变化，请重新核对','ISSUE_CHANGED',409);
                    $parserNow=$this->now();$identity=ParserRuleConfig::identity($state,$parserNow);
                    if(isset($task['parserIdentity'])?ParserRuleConfig::digest($task['parserIdentity'])!==ParserRuleConfig::digest($identity):($identity['generation']>0||isset($state['parserRuleConfig'])))throw new QuickParseException('解析规则版本已变化，请重新预览','QUICK_PREVIEW_CHANGED',409);
                    if($task['status']==='PENDING'){$task['status']='PROCESSING';}
                    else {
                        $person=self::person($state,$task['salespersonId']);
                        $zodiacVersions=array_map(fn($market)=>ZodiacConfig::forIssue($state,IssueCatalog::referenceIssue($state,$market)),IssueCatalog::MARKETS);
                        if(isset($task['zodiacVersions']) ? ParserRuleConfig::digest($task['zodiacVersions'])!==ParserRuleConfig::digest($zodiacVersions) : (bool)array_filter($zodiacVersions,fn($config)=>$config['revision']>0))throw new QuickParseException('年度生肖配置已变化，请重新预览','QUICK_PREVIEW_CHANGED',409);
                        if(($person['id']??null)==='manager'||($person['accountType']??'')==='ADMIN_REPLENISHMENT')MembershipEntitlements::assertSnapshotFeature($state,'ADMIN_REPLENISHMENT');
                        $parseStarted=hrtime(true);
                        $parseState=$state;$parseState['_parserRuntimeNow']=$parserNow;
                        try{$parsed=QuickParser::parse($parseState,$person,$task['input']);}
                        finally{$parseDurationMs=round((hrtime(true)-$parseStarted)/1_000_000,3);}
                        $preview=$parsed['preview'];
                        self::assertReviewable($parsed);
                        $expected=$task['input']['previewCheck']??$task['resolvedCheck']??null;
                        if($expected!==null&&!hash_equals($expected,$preview['previewCheck']))throw new QuickParseException('原文、期次或玩法配置已变化，请重新预览','QUICK_PREVIEW_CHANGED',409);
                        $task['resolvedCheck']=$preview['previewCheck'];
                        foreach($parsed['groups'] as $group)if(IssueCatalog::current($state,$group['lotteryCode'])['status']!=='OPEN')throw new QuickParseException('当前期不接受录单','ISSUE_CLOSED',409);
                        $task['playName']=$preview['playName'];$task['betCount']=$preview['betCount'];$task['totalAmount']=$preview['totalAmount'];
                        if($task['status']==='PROCESSING')$task['status']='PREVIEW';
                        else {
                            // Validate every group before inserting any. Orders and success receipt commit together.
                            $orders=[];
                            foreach($parsed['groups'] as $index=>$group){
                                $items=$group['items'];$orderId='order_'.bin2hex(random_bytes(12));
                                $orders[]=['id'=>$orderId,'requestId'=>$task['taskId'].'_'.$index,'ownerId'=>$task['ownerId'],'quickTaskId'=>$task['taskId'],
                                    'sourceFallbackPlayCode'=>$task['input']['fallbackPlayCode']??null,
                                    'sourceBatchId'=>$task['input']['sourceBatchId']??$task['taskId'],'rawText'=>$task['rawText'],
                                    'salespersonId'=>$task['salespersonId'],'salespersonName'=>$person['name'],'lotteryCode'=>$group['lotteryCode'],'issueNumber'=>$group['issueNumber'],
                                    'playName'=>$group['playName'],'playCode'=>$group['playCode'],'totalAmount'=>number_format(array_sum(array_column($items,'cents'))/100,2,'.',''),
                                    'combinationCount'=>count($items),'status'=>'RECORDED','createdAt'=>date('Y-m-d H:i:s'),'items'=>$items,
                                    'configSnapshot'=>$group['configSnapshot'],'profileUpdatedAt'=>PlayConfig::profile($person)['updatedAt'],
                                    'selectionText'=>implode(' / ',array_column($items,'label'))];
                            }
                            $orders=array_map([OrderLedger::class,'normalize'],$orders);
                            $task['orderIds']=array_column($orders,'id');$task['orderId']=$task['orderIds'][0];$task['status']='SUCCESS';
                            $state['orders']=array_merge($state['orders'],$orders);
                        }
                    }
                }catch(AccountException $e){$task['status']='FAILED';$task['errorMessage']=$e->getMessage();$task['errorCode']=$e->errorCode;}
                catch(\InvalidArgumentException|QuickParseException $e){$task['status']='FAILED';$task['errorMessage']=$e->getMessage();$task['errorCode']=$e instanceof QuickParseException?$e->errorCode:'VALIDATION';}
                if($parseDurationMs!==null){$task['parseDurationSamplesMs']??=[];$task['parseDurationSamplesMs'][]=$parseDurationMs;}
                $task['updatedAt']=date(DATE_ATOM);$task['history'][]=['status'=>$task['status'],'at'=>$task['updatedAt']];
                if(isset($task['wechatInboxId'])&&in_array($task['status'],['SUCCESS','FAILED'],true)){
                    WechatInboxService::finishTask($state,$task);
                }
                break;
            }unset($task);return $state;
        });
    }
}
