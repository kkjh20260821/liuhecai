<?php
namespace app\support;

/** Explicit repair of one blocked historical order; never opens an issue or awards money. */
final class SettlementReviewService
{
    public function __construct(private JsonStore $store) {}
    private static function actor(array $s,string $token):array
    {
        $a=AdminAuthService::session($s,$token);
        if(!$a)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$a['roles']??[],true))throw new AccountException('FORBIDDEN','待复核处理只允许超级管理员执行',403);
        return $a;
    }
    private static function task(array $s,string $market,string $issue,bool $writable=true):array
    {
        IssueDeletionGuard::available($s,$market,$issue);
        $id=$s['settlementIssueStates'][$market.':'.$issue]['settleId']??null;$t=$s['settlementOperations'][$id]??null;
        if(!$t||$t['action']!=='SETTLE'||$t['status']!=='REVIEW_WAIT')throw new AccountException('REVIEW_STATE_CHANGED','当前期没有等待复核的结算任务，请重新读取',409);
        if($writable){$found=false;foreach(IssueSchedule::project($s,$market)['items'] as $r)if($r['issueNumber']===$issue){$found=$r['status']==='CLOSED';break;}
            if(!$found)throw new AccountException('ISSUE_NOT_READY','只能处理已关闭期次的待复核单',409);}
        return $t;
    }
    private static function key(string $owner,string $id):string{return hash('sha256',$owner."\0".$id);}
    private static function rows(array $s,array $t):array
    {
        $out=[];foreach($t['reviews'] as $review){
            $owner=$review['ownerAccount'];$snapshot=AccountStore::snapshot($s,$owner);
            try{$o=OrderLedger::find($snapshot,$owner,$review['id']);}catch(QuickParseException){continue;}
            if($o['lotteryCode']!==$t['lotteryCode']||$o['issueNumber']!==$t['issueNumber']||!in_array($o['status'],['RECORDED','ERROR'],true)||!empty($o['settledAt']))throw new AccountException('REVIEW_STATE_CHANGED','待复核原单已变化，请重试结算后重新读取',409);
            $id=self::key($owner,$o['id']);$check=ParserRuleConfig::digest([$t['id'],$t['revision'],$owner,$o]);
            $out[$id]=['id'=>$id,'orderId'=>$o['id'],'ownerAccount'=>$owner,'salesperson'=>$o['salespersonName']??$o['salespersonId'],'rawText'=>$o['rawText']??'','amount'=>$o['totalAmount'],'reason'=>$review['reason'],'ruleSetVersion'=>$o['ruleSetVersion']??null,'operationId'=>$t['id'],'reviewCheck'=>$check,'order'=>$o];
        }return $out;
    }
    private static function publicRow(array $r):array{unset($r['order']);return $r;}
    public function listing(string $token,string $market,string $issue,int $page=1):array
    {
        if($page<1||$page>10000)throw new \InvalidArgumentException('页码无效');$s=$this->store->read();self::actor($s,$token);$t=self::task($s,$market,$issue);$rows=array_values(self::rows($s,$t));
        return ['rows'=>array_map([self::class,'publicRow'],array_slice($rows,($page-1)*20,20)),'total'=>count($rows),'pageSize'=>20,'page'=>$page,'operationId'=>$t['id'],'revision'=>$t['revision']];
    }
    private static function selected(array $s,array $t,string $id,array $input):array
    {
        $r=self::rows($s,$t)[$id]??null;if(!$r)throw new AccountException('REVIEW_NOT_FOUND','待复核单已处理或不存在',404);
        if(($input['operationId']??null)!==$t['id']||($input['reviewCheck']??null)!==$r['reviewCheck'])throw new AccountException('REVIEW_CHANGED','任务或原单已变化，请重新读取',409);
        return $r;
    }
    private static function prepare(array $s,array $t,array $r,array $input):array
    {
        if(($input['issueNumber']??null)!==$t['issueNumber']||QuickParser::market($input['defaultLotteryCode']??$t['lotteryCode'])!==$t['lotteryCode'])throw new AccountException('REVIEW_SCOPE_CHANGED','复核不能改变彩种或期次',409);
        $snapshot=AccountStore::snapshot($s,$r['ownerAccount']);
        // Pin the parser's ephemeral context only. Persistent schedules remain untouched.
        $snapshot['issueCatalog']['markets'][$t['lotteryCode']]['current']=$t['issueNumber'];
        unset($snapshot['lotteryManagement'],$snapshot['issueSettings']['openingManagedIssues']);
        $person=QuickTraceService::person($snapshot,$r['order']['salespersonId']);
        if(!empty($r['order']['sourceFallbackPlayCode']))$input['fallbackPlayCode']=$r['order']['sourceFallbackPlayCode'];
        $parsed=QuickTraceService::analyze($snapshot,$person,$input+['defaultLotteryCode'=>$t['lotteryCode']]);
        foreach($parsed['groups'] as $g)if($g['lotteryCode']!==$t['lotteryCode']||$g['issueNumber']!==$t['issueNumber'])throw new AccountException('REVIEW_SCOPE_CHANGED','复核不能生成其他彩种或期次的单据',409);
        $trace=&$parsed['trace'];$trace['traceCheck']=ParserRuleConfig::digest([$t['id'],$r['reviewCheck'],$trace['traceCheck']]);
        $trace['configSource']='CURRENT_SALESPERSON_EXPLICIT_REVIEW';$trace['originalConfig']=$r['order']['configSnapshot']??null;
        $trace['replacementConfigs']=array_map(fn($g)=>['playCode'=>$g['playCode'],'configSnapshot'=>$g['configSnapshot']],$parsed['groups']);
        return $parsed;
    }
    public function trace(string $token,string $market,string $issue,string $id,array $input):array
    {
        $s=$this->store->read();self::actor($s,$token);$t=self::task($s,$market,$issue);$r=self::selected($s,$t,$id,$input);return self::prepare($s,$t,$r,$input)['trace'];
    }
    private static function &business(array &$s,string $owner):array
    {if($owner===AccountDirectory::primary($s)['id'])return $s;return $s['accountBusiness'][$owner];}
    private static function refresh(array $s,array &$t):void
    {
        $left=[];$policy=array_intersect_key($t['policy'],array_flip(['version','oddsMode','rebateBasis','shareBasis']));
        foreach(self::rows($s,$t) as $r){try{if($r['order']['status']!=='RECORDED')throw new \InvalidArgumentException('原单状态须先复核');ReferenceSettlementCalculator::calculate($r['order'],$t['draw'],$policy);}catch(\InvalidArgumentException|\OverflowException $e){$left[]=['id'=>$r['orderId'],'ownerAccount'=>$r['ownerAccount'],'salesperson'=>$r['salesperson'],'amount'=>$r['amount'],'reason'=>$e->getMessage()];}}
        $t['reviews']=$left;$t['reviewCount']=count($left);$t['revision']++;$t['updatedAt']=gmdate(DATE_ATOM);$t['error']=$left?'仍有原单待复核，本期尚未提交任何结算':'复核已处理，请手动重试同一结算任务';
    }
    public function mutate(string $token,string $market,string $issue,string $id,string $action,array $input):array
    {
        $requestId=$input['requestId']??null;if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('请提供有效复核请求 ID');
        $operationId=$input['operationId']??'';if(!is_string($operationId))throw new \InvalidArgumentException('任务 ID 无效');
        $hash=ParserRuleConfig::digest([$market,$issue,$id,$action,$input]);$result=null;
        $this->store->update(function($s)use($token,$market,$issue,$id,$action,$input,$requestId,$operationId,$hash,&$result){
            $actor=self::actor($s,$token);$oldTask=$s['settlementOperations'][$operationId]??null;
            $receipt=$oldTask['reviewReceipts'][$requestId]??null;
            if($receipt){if(!hash_equals($receipt['hash'],$hash))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求 ID 的复核内容不同',409);$result=$receipt['response'];return $s;}
            $t=self::task($s,$market,$issue);if($t['id']!==$operationId)throw new AccountException('REVIEW_CHANGED','结算任务已变化',409);
            $replacements=[];$before=[];$now=gmdate(DATE_ATOM);
            if($action==='SAVE'){
                $r=self::selected($s,$t,$id,$input);$o=$r['order'];if(($input['originalRawText']??null)!==$r['rawText'])throw new AccountException('REVIEW_CHANGED','原文已变化',409);
                $parsed=self::prepare($s,$t,$r,$input);$trace=$parsed['trace'];
                if(($input['traceCheck']??null)!==$trace['traceCheck']||!$trace['saveable']||($input['ruleSetVersion']??null)!==$trace['ruleSetVersion']||($input['betCount']??null)!==$trace['executableBetCount']||!is_numeric($input['totalAmount']??null)||abs((float)$input['totalAmount']-$trace['executableTotal'])>0.000001||($input['acknowledgeCurrentConfig']??false)!==true)throw new AccountException('TRACE_CHANGED','请重新解析、核对金额并确认采用当前配置',409);
                $before[]=$o;$batch='settlement-review-'.bin2hex(random_bytes(12));
                foreach($parsed['groups'] as $i=>$g){$new=$o;$new['id']=$i===0?$o['id']:'order_'.bin2hex(random_bytes(12));
                    $new=array_merge($new,['ownerId'=>$r['ownerAccount'],'rawText'=>$input['rawText'],'sourceBatchId'=>$batch,'originalSourceBatchId'=>$o['sourceBatchId']??null,'requestId'=>'review_'.bin2hex(random_bytes(12)),'playCode'=>$g['playCode'],'playName'=>$g['playName'],'configSnapshot'=>$g['configSnapshot'],'items'=>$g['items'],'totalAmount'=>number_format(array_sum(array_column($g['items'],'cents'))/100,2,'.',''),'combinationCount'=>count($g['items']),'selectionText'=>implode(' / ',array_column($g['items'],'label')),'status'=>'RECORDED','revision'=>($o['revision']??0)+1,'updatedAt'=>$now,'annotations'=>$trace['annotations'],'ruleSetVersion'=>$trace['ruleSetVersion'],'settlementReviewOperationId'=>$t['id']]);
                    unset($new['removedItems'],$new['deletedAt'],$new['deletedReason'],$new['error'],$new['parseError']);$new=OrderLedger::normalize($new);
                    ReferenceSettlementCalculator::calculate($new,$t['draw'],array_intersect_key($t['policy'],array_flip(['version','oddsMode','rebateBasis','shareBasis'])));$replacements[]=$new;
                }
                $b=&self::business($s,$r['ownerAccount']);$next=[];foreach($b['orders'] as $raw){if($raw['id']===$o['id'])$next=array_merge($next,$replacements);else $next[]=$raw;}$b['orders']=$next;
                foreach($b['quickTasks']??[] as $k=>$quick)if(in_array($o['id'],$quick['orderIds']??[],true)){$b['quickTasks'][$k]['orderIds']=array_values(array_unique(array_merge(array_diff($quick['orderIds'],[$o['id']]),array_column($replacements,'id'))));$b['quickTasks'][$k]['orderId']=$b['quickTasks'][$k]['orderIds'][0];}
                $b['orderRevisions'][]=['id'=>'settlement_review_'.bin2hex(random_bytes(12)),'ownerId'=>$r['ownerAccount'],'operation'=>'SETTLEMENT_REVIEW','before'=>[$o],'after'=>$replacements,'trace'=>$trace,'createdAt'=>$now];unset($b);
            }else{
                $reason=$input['reason']??null;if(!is_string($reason)||trim($reason)===''||mb_strlen($reason)>500)throw new \InvalidArgumentException('删除原因须为1至500字');
                $items=$action==='BATCH_DELETE'?($input['items']??null):[$input+['id'=>$id]];
                if(!is_array($items)||!array_is_list($items)||!$items||count($items)>100)throw new \InvalidArgumentException('每批须选择1至100单');$seen=[];
                foreach($items as $item){if(!is_array($item)||!is_string($item['id']??null)||isset($seen[$item['id']]))throw new \InvalidArgumentException('复核选择无效或重复');$seen[$item['id']]=true;
                    $r=self::selected($s,$t,$item['id'],$item+['operationId'=>$operationId]);if(($item['originalRawText']??null)!==$r['rawText']||($item['amount']??null)!==$r['amount'])throw new AccountException('REVIEW_CHANGED','原文或暂记金额已变化',409);
                    $before[]=$r['order'];$b=&self::business($s,$r['ownerAccount']);foreach($b['orders'] as &$o)if($o['id']===$r['orderId']){$o['status']='DELETED';$o['deletedAt']=$now;$o['deletedReason']=trim($reason);$o['revision']=($o['revision']??0)+1;$o['settlementReviewOperationId']=$t['id'];}unset($o,$b);
                }
            }
            self::refresh($s,$t);$auditId='settlement_review_'.bin2hex(random_bytes(12));
            $t['reviewAudit'][]=['id'=>$auditId,'action'=>$action,'actor'=>$actor['login'],'before'=>$before,'after'=>$replacements,'reason'=>$input['reason']??null,'createdAt'=>$now];
            $result=['reviewId'=>$auditId,'operationId'=>$t['id'],'orderIds'=>array_column($replacements,'id'),'reviewCount'=>$t['reviewCount'],'status'=>'REVIEW_WAIT'];
            $t['reviewReceipts'][$requestId]=['hash'=>$hash,'response'=>$result];$s['settlementOperations'][$t['id']]=$t;
            $s['adminAudit'][]=['id'=>$auditId,'actor'=>$actor['login'],'action'=>'SETTLEMENT_REVIEW_'.$action,'entityId'=>$t['id'],'createdAt'=>$now];return $s;
        });return $result;
    }
    public function handle(string $token,string $method,string $issue,string $suffix,array $input,array $query):array
    {
        self::actor($this->store->read(),$token);$market=AdminLotterySources::market($query['lotteryCode']??'MACAU');
        $fields=['operationId','reviewCheck','rawText','annotations','issueNumber','defaultLotteryCode'];
        if($method==='PUT')$fields=array_merge($fields,['requestId','originalRawText','traceCheck','ruleSetVersion','totalAmount','betCount','acknowledgeCurrentConfig']);
        elseif($method==='DELETE')$fields=['operationId','reviewCheck','requestId','originalRawText','amount','reason'];
        elseif($suffix==='batch-delete')$fields=['operationId','requestId','items','reason'];
        elseif($method==='GET')$fields=[];
        if(array_diff(array_keys($input),$fields))throw new \InvalidArgumentException('复核请求含未知字段');
        if(array_diff(array_keys($query),$suffix===''?['lotteryCode','page']:['lotteryCode']))throw new \InvalidArgumentException('复核请求含未知查询参数');
        if($suffix===''&&$method==='GET'){if(isset($query['page'])&&!preg_match('/^[1-9]\d{0,3}$/D',(string)$query['page']))throw new \InvalidArgumentException('页码无效');return $this->listing($token,$market,$issue,(int)($query['page']??1));}
        if($suffix==='batch-delete'&&$method==='POST')return $this->mutate($token,$market,$issue,'batch-delete','BATCH_DELETE',$input);
        if(preg_match('#^([a-f0-9]{64})(/trace)?$#D',$suffix,$m)){
            if(($m[2]??'')==='/trace'&&$method==='POST')return $this->trace($token,$market,$issue,$m[1],$input);
            if(empty($m[2])&&in_array($method,['PUT','DELETE'],true))return $this->mutate($token,$market,$issue,$m[1],$method==='PUT'?'SAVE':'DELETE',$input);
        }throw new AccountException('METHOD_NOT_ALLOWED','不支持的复核操作',405);
    }
}
