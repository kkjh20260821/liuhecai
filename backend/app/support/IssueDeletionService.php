<?php
namespace app\support;

/** Persistent, resumable batches. Original records are retained solely in the private audit. */
final class IssueDeletionService
{
    public function __construct(private JsonStore $store,private mixed $clock=null,private int $batchSize=100){if($batchSize<1||$batchSize>1000)throw new \InvalidArgumentException('删除批次大小无效');}
    private function now():float{return $this->clock?(float)($this->clock)():microtime(true);}
    private static function actor(array $s,string $token):array
    {
        $a=AdminAuthService::session($s,$token);if(!$a)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$a['roles']??[],true))throw new AccountException('FORBIDDEN','整期清理只允许超级管理员执行',403);return $a;
    }
    private static function publicJob(array $job):array
    {return array_intersect_key($job,array_flip(['id','lotteryCode','issueNumber','generation','revision','status','prepared','fenced','completed','total','createdAt','updatedAt','finishedAt','error','scope']));}
    private static function inactiveSettlement(array $s,string $market,string $issue):void
    {foreach($s['settlementOperations']??[] as $t)if($t['lotteryCode']===$market&&$t['issueNumber']===$issue&&in_array($t['status'],['QUEUED','RUNNING'],true))throw new AccountException('SETTLEMENT_BUSY','本期结算或撤销仍在执行，请等待完成',409);}
    public function summary(string $token,string $market,string $issue):array
    {
        $s=$this->store->read();self::actor($s,$token);if(IssueDeletionScope::findRow($s,$market,$issue)===null){$prior=$s['issueDeletionJobs'][$s['issueDeletionSlots'][$market.':'.$issue]??'']??null;if(($prior['status']??null)!=='COMPLETED'||empty($prior['catalogRemoved']))IssueDeletionScope::row($s,$market,$issue);}$orders=0;$cancelled=0;$owners=0;
        foreach(IssueDeletionScope::buckets($s) as $owner=>$b){$count=0;foreach($b['orders']??[] as $o)if(IssueDeletionScope::belongs($o,$market,$issue)){if(!OrderLedger::owned($o,$owner))throw new \RuntimeException('订单归属不一致');$count++;if(in_array($o['status']??null,['DELETED','CANCELLED'],true))$cancelled++;}$orders+=$count;if($count)$owners++;}
        return ['lotteryCode'=>$market,'issueNumber'=>$issue,'orderCount'=>$orders,'accountCount'=>$owners,'cancelledCount'=>$cancelled,'observedAt'=>IssueDeletionScope::iso($this->now()),'remoteWechatAvailable'=>false,'auditRetained'=>true];
    }
    public function listing(string $token,string $market):array
    {$s=$this->store->read();self::actor($s,$token);$jobs=array_values(array_filter($s['issueDeletionJobs']??[],fn($j)=>$j['lotteryCode']===$market));usort($jobs,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:$b['generation']<=>$a['generation']?:strcmp($b['id'],$a['id']));return array_map([self::class,'publicJob'],array_slice($jobs,0,100));}
    public function submit(string $token,string $market,string $issue,?string $requestKey=null):array
    {
        if($requestKey!==null&&!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestKey))throw new \InvalidArgumentException('删除请求键无效');$result=null;
        $this->store->update(function($s)use($token,$market,$issue,$requestKey,&$result){$a=self::actor($s,$token);
            if($requestKey!==null)foreach($s['issueDeletionJobs']??[] as $j)if(isset($j['requestKeys'][$requestKey])){if($j['lotteryCode']!==$market||$j['issueNumber']!==$issue)throw new AccountException('IDEMPOTENCY_CONFLICT','同一请求键不能清理其他期次',409);$result=self::publicJob($j);return $s;}
            $slot=$market.':'.$issue;$prior=$s['issueDeletionJobs'][$s['issueDeletionSlots'][$slot]??'']??null;
            if($prior&&$prior['status']!=='CANCELLED'){if($requestKey!==null)$s['issueDeletionJobs'][$prior['id']]['requestKeys'][$requestKey]=true;$result=self::publicJob($prior);return $s;}
            IssueDeletionScope::row($s,$market,$issue);self::inactiveSettlement($s,$market,$issue);
            $now=IssueDeletionScope::iso($this->now());$id='purge_'.bin2hex(random_bytes(12));$j=['id'=>$id,'lotteryCode'=>$market,'issueNumber'=>$issue,'generation'=>($prior['generation']??0)+1,'revision'=>1,'status'=>'QUEUED','prepared'=>false,'fenced'=>false,'completed'=>0,'total'=>0,'createdAt'=>$now,'updatedAt'=>$now,'finishedAt'=>null,'error'=>null,'requestKeys'=>$requestKey!==null?[$requestKey=>true]:[],'units'=>[],'scope'=>['basis'=>'LOCAL_LOGICAL_RECORDS','remoteWechatAvailable'=>false,'auditRetained'=>true,'catalogIncluded'=>true]];
            $s['issueDeletionJobs'][$id]=$j;$s['issueDeletionSlots'][$slot]=$id;$s['adminAudit'][]=['id'=>'deletion_submit_'.bin2hex(random_bytes(10)),'actor'=>$a['login'],'action'=>'ISSUE_DELETION_SUBMIT','entityId'=>$id,'createdAt'=>$now];$result=self::publicJob($j);return $s;
        });return $result;
    }
    public function action(string $token,string $id,string $action):array
    {
        $result=null;$this->store->update(function($s)use($token,$id,$action,&$result){$a=self::actor($s,$token);$j=$s['issueDeletionJobs'][$id]??null;if(!$j)throw new AccountException('DELETION_NOT_FOUND','删除任务不存在',404);
            if($action==='cancel'){if($j['status']==='CANCELLED'){$result=self::publicJob($j);return $s;}if($j['prepared']||$j['fenced']||!in_array($j['status'],['QUEUED','FAILED'],true))throw new AccountException('DELETION_STARTED','清理已准备，不能取消或恢复已清理记录',409);$j['status']='CANCELLED';$j['finishedAt']=IssueDeletionScope::iso($this->now());}
            else {if(in_array($j['status'],['QUEUED','RUNNING','COMPLETED'],true)){$result=self::publicJob($j);return $s;}if($j['status']!=='FAILED')throw new AccountException('DELETION_STATE_CHANGED','当前状态不能重试',409);self::inactiveSettlement($s,$j['lotteryCode'],$j['issueNumber']);$j['status']=$j['prepared']?'RUNNING':'QUEUED';$j['error']=null;}
            $j['revision']++;$j['updatedAt']=IssueDeletionScope::iso($this->now());$s['issueDeletionJobs'][$id]=$j;$s['adminAudit'][]=['id'=>'deletion_action_'.bin2hex(random_bytes(10)),'actor'=>$a['login'],'action'=>'ISSUE_DELETION_'.strtoupper($action),'entityId'=>$id,'createdAt'=>$j['updatedAt']];$result=self::publicJob($j);return $s;
        });return $result;
    }
    public function tick():void
    {
        $id=null;foreach($this->store->read()['issueDeletionJobs']??[] as $j)if(in_array($j['status'],['QUEUED','RUNNING'],true)){$id=$j['id'];break;}if(!$id)return;
        try{$this->store->update(function($s)use($id){$j=$s['issueDeletionJobs'][$id]??null;if(!$j||!in_array($j['status'],['QUEUED','RUNNING'],true))return $s;$now=$this->now();$j['revision']++;$j['updatedAt']=IssueDeletionScope::iso($now);
            if(!$j['prepared']){
                self::inactiveSettlement($s,$j['lotteryCode'],$j['issueNumber']);$windows=IssueDeletionScope::windows($s,$j['lotteryCode'],$j['issueNumber'],$now);$j['units']=IssueDeletionScope::manifest($s,$j['lotteryCode'],$j['issueNumber'],$windows);if(count($j['units'])>50000)throw new AccountException('DELETION_TOO_LARGE','本地清理任务单次最多50000条逻辑记录',422);
                $j['total']=count($j['units']);$j['prepared']=$j['fenced']=true;$j['status']='RUNNING';$j['scope']['windows']=$windows;$s['issueDeletionFences'][$j['lotteryCode'].':'.$j['issueNumber']]=['jobId'=>$id,'windows'=>$windows];
                foreach($s['issueCatalog']['markets'][$j['lotteryCode']]['items'] as &$row)if($row['issueNumber']===$j['issueNumber']){$row['openAt']??=IssueSchedule::opening($row['drawAt'],$s['lotteryManagement'][$j['lotteryCode']]['openTime']??'17:30:00');if($row['status']==='OPEN')$row['status']='CLOSED';}unset($row);
            }else{
                $committed=IssueDeletionScope::committedUnits($s);$end=min($j['total'],$j['completed']+$this->batchSize);while($j['completed']<$end){IssueDeletionScope::remove($s,$j['units'][$j['completed']],$committed);$j['completed']++;}
                if($j['completed']===$j['total']){
                    if($j['scope']['catalogIncluded']??false){
                        $market=$j['lotteryCode'];$issue=$j['issueNumber'];$directory=&$s['issueCatalog']['markets'][$market];
                        $j['catalogSnapshot']=['row'=>IssueDeletionScope::row($s,$market,$issue),'management'=>$s['lotteryManagement'][$market]['managedIssues'][$issue]??null,'current'=>$directory['current']];
                        $directory['referenceIssueNumber']=$directory['current']??$directory['referenceIssueNumber']??$issue;
                        $directory['items']=array_values(array_filter($directory['items'],fn($row)=>$row['issueNumber']!==$issue));if($directory['current']===$issue)$directory['current']=null;unset($directory);
                        unset($s['lotteryManagement'][$market]['managedIssues'][$issue]);if(isset($s['lotteryManagement'][$market]))$s['lotteryManagement'][$market]['revision']++;
                        $j['catalogRemoved']=true;IssueCatalog::validate($s['issueCatalog'],true);
                    }
                    $j['status']='COMPLETED';$j['finishedAt']=$j['updatedAt'];$s['adminAudit'][]=['id'=>'deletion_done_'.bin2hex(random_bytes(10)),'actor'=>'issue-deletion-worker','action'=>'ISSUE_DELETION_COMPLETED','entityId'=>$id,'createdAt'=>$j['updatedAt']];
                }
            }
            $s['issueDeletionJobs'][$id]=$j;return $s;
        });}catch(\Throwable $e){$this->store->update(function($s)use($id,$e){if(isset($s['issueDeletionJobs'][$id])&&in_array($s['issueDeletionJobs'][$id]['status'],['QUEUED','RUNNING'],true)){$s['issueDeletionJobs'][$id]['status']='FAILED';$s['issueDeletionJobs'][$id]['revision']++;$s['issueDeletionJobs'][$id]['updatedAt']=IssueDeletionScope::iso($this->now());$s['issueDeletionJobs'][$id]['error']=$e instanceof AccountException?$e->getMessage():'当前批次未提交，已完成批次保留，可继续同一任务';}return $s;});}
    }
    public function handle(string $token,string $method,string $suffix,array $query,array $input,?string $requestKey=null):array
    {
        self::actor($this->store->read(),$token);if($input)throw new \InvalidArgumentException('删除任务不接受请求金额或记录集合');$market=AdminLotterySources::market($query['lotteryCode']??'MACAU');
        if(array_diff(array_keys($query),in_array($suffix,['','summary'],true)?['lotteryCode','issueNumber']:[]))throw new \InvalidArgumentException('删除任务含未知查询字段');
        if($suffix===''&&$method==='GET'){if(isset($query['issueNumber']))throw new \InvalidArgumentException('任务列表只接受彩种');return $this->listing($token,$market);}
        if(($suffix==='summary'&&$method==='GET')||($suffix===''&&$method==='POST')){if(!is_string($query['issueNumber']??null))throw new \InvalidArgumentException('缺少期号');return $suffix==='summary'?$this->summary($token,$market,$query['issueNumber']):$this->submit($token,$market,$query['issueNumber'],$requestKey);}
        if(preg_match('#^(purge_[a-f0-9]{24})/(retry|cancel)$#D',$suffix,$m)&&$method==='POST')return $this->action($token,$m[1],$m[2]);
        throw new AccountException('METHOD_NOT_ALLOWED','不支持的删除任务操作',405);
    }
}
