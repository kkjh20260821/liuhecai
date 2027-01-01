<?php
namespace app\support;

/** Explicit local reference policy; issue-wide atomic accounting, independent of subscription wallets. */
final class IssueSettlementService
{
    public function __construct(private JsonStore $store,private mixed $clock=null){}
    private function now():int{return $this->clock?($this->clock)():time();}
    /** Queue one eligible draw at a time using the shared state-store lock. */
    private function queueAutomatic(int $now):void
    {
        $this->store->update(function($s)use($now){
            foreach($s['settlementOperations']??[] as $task)if(in_array($task['status']??null,['QUEUED','RUNNING'],true))return $s;
            foreach(IssueCatalog::MARKETS as $market){
                $catalog=$s['issueCatalog']['markets'][$market]??null;if(!is_array($catalog))continue;
                $rows=$catalog['items']??[];usort($rows,static function($a,$b){try{return IssueSchedule::timestamp($a['drawAt']??null)<=>IssueSchedule::timestamp($b['drawAt']??null);}catch(\Throwable){return 0;}});
                foreach($rows as $row){
                    $issue=$row['issueNumber']??null;if(!is_string($issue)||($row['status']??null)!=='CLOSED'||isset($s['issueDeletionFences'][$market.':'.$issue]))continue;
                    try{$drawAt=IssueSchedule::timestamp($row['drawAt']??null);if($drawAt->getTimestamp()>$now)continue;}catch(\Throwable){continue;}
                    if(!is_array($row['numbers']??null)||count($row['numbers'])!==6||!isset($row['special']))continue;
                    $key=$market.':'.$issue;$slot=$s['settlementIssueStates'][$key]??['generation'=>0,'settleId'=>null,'undoId'=>null];
                    if(!empty($slot['autoSettlementSuppressed']))continue;
                    $prior=isset($slot['settleId'])?($s['settlementOperations'][$slot['settleId']]??null):null;
                    if($prior)continue;
                    $policy=$s['settlementPolicies'][$market]??null;if(!$policy||($policy['version']??null)!==ReferenceSettlementCalculator::VERSION)continue;
                    try{IssueDeletionGuard::available($s,$market,$issue);$orders=self::orders($s,$market,$issue);}catch(\Throwable){continue;}
                    if(!$orders||count($orders)>5000||array_sum(array_map(static fn($r)=>count($r['order']['items']??[]),$orders))>20000)continue;
                    foreach($orders as $r)if(($r['order']['status']??null)==='SETTLED'||!empty($r['order']['settledAt']))continue 2;
                    $id='settle_'.bin2hex(random_bytes(12));$generation=(int)($slot['generation']??0)+1;
                    $task=['id'=>$id,'lotteryCode'=>$market,'issueNumber'=>$issue,'action'=>'SETTLE','status'=>'QUEUED','completed'=>0,'total'=>count($orders),'reviewCount'=>0,'reviews'=>[],'error'=>null,'createdAt'=>gmdate(DATE_ATOM,$now),'updatedAt'=>gmdate(DATE_ATOM,$now),'finishedAt'=>null,'generation'=>$generation,'revision'=>1,'policy'=>$policy,'sourceSettlementProven'=>false,'prepared'=>true,'fenced'=>true,'draw'=>self::draw($row,$market),'rosterHash'=>self::rosterHash($orders),'orders'=>$orders,'results'=>[],'accountTotals'=>[],'requestKeys'=>[],'trigger'=>'AUTO_DRAW'];
                    $task['drawAt']=$row['drawAt'];$s['settlementOperations'][$id]=$task;$s['settlementIssueStates'][$key]=['generation'=>$generation,'settleId'=>$id,'undoId'=>null];
                    $s['adminAudit'][]=['id'=>'settlement_auto_queue_'.bin2hex(random_bytes(10)),'actor'=>'settlement-worker','action'=>'AUTO_SETTLE_QUEUED','entityId'=>$id,'createdAt'=>gmdate(DATE_ATOM,$now)];
                    return $s;
                }
            }
            return $s;
        });
    }
    private static function actor(array $s,string $token):array
    {
        $actor=AdminAuthService::session($s,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AccountException('FORBIDDEN','整期结算只允许超级管理员执行',403);return $actor;
    }
    private static function index(array $s,string $market,string $issue):int
    {
        if(!preg_match('/^20\d{5}$/D',$issue))throw new \InvalidArgumentException('期号格式无效');
        foreach(($s['issueCatalog']??IssueCatalog::seed())['markets'][$market]['items'] as $i=>$r)if($r['issueNumber']===$issue)return $i;
        throw new AccountException('ISSUE_NOT_FOUND','期次不存在',404);
    }
    private static function draw(array $row,string $market):array
    {return ['lotteryCode'=>$market,'issueNumber'=>$row['issueNumber'],'numbers'=>$row['numbers']??[],'special'=>$row['special']??null];}
    private static function orders(array $s,string $market,string $issue):array
    {
        $primary=AccountDirectory::primary($s)['id'];$buckets=[$primary=>$s];foreach($s['accountBusiness']??[] as $owner=>$business)$buckets[$owner]=$business;$out=[];
        foreach($buckets as $owner=>$business)foreach($business['orders']??[] as $i=>$raw){
            if(($raw['lotteryCode']??null)!==$market||($raw['issueNumber']??null)!==$issue||!OrderLedger::active($raw))continue;
            if(!AccountDirectory::find($s,(string)$owner))throw new \RuntimeException('结算账号分区不存在有效身份');
            if(!OrderLedger::owned($raw,(string)$owner))throw new \RuntimeException('订单归属与账号分区不一致');
            $order=OrderLedger::normalize($raw);$key=$owner.':'.$order['id'];if(isset($out[$key]))throw new \RuntimeException('订单身份重复');
            $out[$key]=['ownerId'=>(string)$owner,'index'=>$i,'order'=>$order,'original'=>$raw];
        }ksort($out,SORT_STRING);return $out;
    }
    private static function rosterHash(array $orders):string{return ParserRuleConfig::digest(array_map(fn($r)=>[$r['ownerId'],$r['order']],$orders));}
    private static function publicTask(array $t,bool $detail=false):array
    {
        $keys=['id','lotteryCode','issueNumber','action','status','completed','total','reviewCount','error','createdAt','updatedAt','finishedAt','generation','revision','policy','sourceSettlementProven','prepared','fenced','accountTotals'];
        if($detail)$keys[]='reviews';return array_intersect_key($t,array_flip($keys));
    }
    public function policy(string $token,string $market):array
    {
        $s=$this->store->read();self::actor($s,$token);$p=$s['settlementPolicies'][$market]??null;
        return ['lotteryCode'=>$market,'configured'=>$p!==null,'revision'=>$p['revision']??0,'modelVersion'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>$p['oddsMode']??null,'rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET','sourceSettlementProven'=>false];
    }
    public function configure(string $token,string $market,array $input):array
    {
        if(array_diff(array_keys($input),['expectedRevision','modelVersion','oddsMode'])||($input['modelVersion']??null)!==ReferenceSettlementCalculator::VERSION||!in_array($input['oddsMode']??null,['GROSS','NET'],true)||!is_int($input['expectedRevision']??null))throw new \InvalidArgumentException('须明确模型版本、赔率口径和策略修订');
        $this->store->update(function($s)use($token,$market,$input){$actor=self::actor($s,$token);$old=$s['settlementPolicies'][$market]??null;if(($old['revision']??0)!==$input['expectedRevision'])throw new AccountException('SETTLEMENT_POLICY_CHANGED','策略已变化，请重新读取',409);
            $s['settlementPolicies'][$market]=['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>$input['oddsMode'],'rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET','revision'=>($old['revision']??0)+1,'updatedAt'=>gmdate(DATE_ATOM,$this->now())];
            $s['adminAudit'][]=['id'=>'settlement_policy_'.bin2hex(random_bytes(10)),'actor'=>$actor['login'],'action'=>'SETTLEMENT_POLICY','entityId'=>$market,'createdAt'=>gmdate(DATE_ATOM,$this->now())];return $s;});return $this->policy($token,$market);
    }
    public function listing(string $token,string $market):array
    {
        $s=$this->store->read();self::actor($s,$token);$rows=array_values(array_filter($s['settlementOperations']??[],fn($t)=>$t['lotteryCode']===$market));usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strcmp($b['id'],$a['id']));return array_map(fn($t)=>self::publicTask($t),array_slice($rows,0,100));
    }
    public function detail(string $token,string $market,string $id):array
    {
        $s=$this->store->read();self::actor($s,$token);$t=$s['settlementOperations'][$id]??null;if(!$t||$t['lotteryCode']!==$market)throw new AccountException('OPERATION_NOT_FOUND','结算任务不存在',404);return self::publicTask($t,true);
    }
    public function submit(string $token,string $market,string $issue,string $action,?string $requestKey=null):array
    {
        if($requestKey!==null&&!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestKey))throw new \InvalidArgumentException('结算幂等键无效');
        $result=null;$now=$this->now();
        $this->store->update(function($s)use($token,$market,$issue,$action,$now,$requestKey,&$result){$actor=self::actor($s,$token);IssueDeletionGuard::available($s,$market,$issue);$i=self::index($s,$market,$issue);$row=IssueSchedule::project($s,$market,$now)['items'][$i];$key=$market.':'.$issue;$slot=$s['settlementIssueStates'][$key]??['generation'=>0,'settleId'=>null,'undoId'=>null];
            if($requestKey!==null)foreach($s['settlementOperations']??[] as $existing)if(isset($existing['requestKeys'][$requestKey])){
                if($existing['lotteryCode']!==$market||$existing['issueNumber']!==$issue||$existing['action']!==$action)throw new AccountException('IDEMPOTENCY_CONFLICT','同一幂等键不能用于其他期次或操作',409);
                if(!in_array($existing['status'],['FAILED','REVIEW_WAIT'],true)||$existing['id']!==($slot[$action==='SETTLE'?'settleId':'undoId']??null)){$result=self::publicTask($existing,true);return $s;}
            }
            if($action==='SETTLE'){
                IssueDeletionGuard::available($s,$market,$issue);
                $prior=$slot['settleId']?($s['settlementOperations'][$slot['settleId']]??null):null;
                if($prior&&in_array($prior['status'],['QUEUED','RUNNING','COMPLETED'],true)){if($requestKey!==null)$s['settlementOperations'][$prior['id']]['requestKeys'][$requestKey]=true;$result=self::publicTask($prior,true);return $s;}
                if($row['status']!=='CLOSED'||IssueSchedule::timestamp($row['drawAt'])->getTimestamp()>$now||count($row['numbers']??[])!==6||!isset($row['special']))throw new AccountException('ISSUE_NOT_READY','须在开奖后关闭期次并保存完整七球',409);
                $p=$s['settlementPolicies'][$market]??null;if(!$p||$p['version']!==ReferenceSettlementCalculator::VERSION)throw new AccountException('SETTLEMENT_POLICY_REQUIRED','请先明确保存该彩种结算策略',409);
                $orders=self::orders($s,$market,$issue);if(count($orders)>5000)throw new AccountException('SETTLEMENT_TOO_LARGE','本地整期原子结算单次最多5000单',422);
                if(array_sum(array_map(fn($r)=>count($r['order']['items']??[]),$orders))>20000)throw new AccountException('SETTLEMENT_TOO_LARGE','本地整期原子结算单次最多20000条明细',422);
                foreach($orders as $r)if(($r['order']['status']??null)==='SETTLED'||!empty($r['order']['settledAt']))throw new AccountException('SETTLEMENT_CONFLICT','本期已有不属于当前任务的结算结果',409);
                $id=$prior['id']??'settle_'.bin2hex(random_bytes(12));$generation=$prior['generation']??$slot['generation']+1;
                $task=['id'=>$id,'lotteryCode'=>$market,'issueNumber'=>$issue,'action'=>'SETTLE','status'=>'QUEUED','completed'=>0,'total'=>count($orders),'reviewCount'=>0,'reviews'=>[],'error'=>null,'createdAt'=>$prior['createdAt']??gmdate(DATE_ATOM,$now),'updatedAt'=>gmdate(DATE_ATOM,$now),'finishedAt'=>null,'generation'=>$generation,'revision'=>($prior['revision']??0)+1,'policy'=>$p,'sourceSettlementProven'=>false,'prepared'=>true,'fenced'=>true,'draw'=>self::draw($row,$market),'rosterHash'=>self::rosterHash($orders),'orders'=>$orders,'results'=>[],'accountTotals'=>[]];
                $task['requestKeys']=$prior['requestKeys']??[];$slot=['generation'=>$generation,'settleId'=>$id,'undoId'=>null];
                $task['drawAt']=$row['drawAt'];
            }else{
                IssueDeletionGuard::available($s,$market,$issue);
                $prior=$slot['undoId']?($s['settlementOperations'][$slot['undoId']]??null):null;if($prior&&in_array($prior['status'],['QUEUED','RUNNING','COMPLETED'],true)){if($requestKey!==null)$s['settlementOperations'][$prior['id']]['requestKeys'][$requestKey]=true;$result=self::publicTask($prior,true);return $s;}
                $settled=$slot['settleId']?($s['settlementOperations'][$slot['settleId']]??null):null;
                if(!$settled||$settled['status']!=='COMPLETED'||$row['status']!=='SETTLED')throw new AccountException('SETTLEMENT_NOT_FOUND','本期没有可撤销的本地已完成结算',409);
                $id=$prior['id']??'undo_'.bin2hex(random_bytes(12));$task=['id'=>$id,'lotteryCode'=>$market,'issueNumber'=>$issue,'action'=>'UNDO','status'=>'QUEUED','completed'=>0,'total'=>$settled['total'],'reviewCount'=>0,'reviews'=>[],'error'=>null,'createdAt'=>$prior['createdAt']??gmdate(DATE_ATOM,$now),'updatedAt'=>gmdate(DATE_ATOM,$now),'finishedAt'=>null,'generation'=>$slot['generation'],'revision'=>($prior['revision']??0)+1,'policy'=>$settled['policy'],'sourceSettlementProven'=>false,'prepared'=>true,'fenced'=>true,'settleId'=>$settled['id'],'accountTotals'=>[]];$slot['undoId']=$id;
            }
            $task['requestKeys']??=$prior['requestKeys']??[];if($requestKey!==null)$task['requestKeys'][$requestKey]=true;
            foreach(['reviewReceipts','reviewAudit'] as $field)if(isset($prior[$field]))$task[$field]=$prior[$field];
            $s['settlementOperations'][$id]=$task;$s['settlementIssueStates'][$key]=$slot;$result=self::publicTask($task,true);
            $s['adminAudit'][]=['id'=>'settlement_submit_'.bin2hex(random_bytes(10)),'actor'=>$actor['login'],'action'=>$action.'_ISSUE','entityId'=>$id,'createdAt'=>gmdate(DATE_ATOM,$now)];return $s;
        });return $result;
    }
    private static function replaceOrder(array &$s,string $owner,int $index,array $order):void
    {if($owner===AccountDirectory::primary($s)['id'])$s['orders'][$index]=$order;else $s['accountBusiness'][$owner]['orders'][$index]=$order;}
    private static function exactMoney(int $n):string{return ($n<0?'-':'').intdiv(abs($n),100).'.'.str_pad((string)(abs($n)%100),2,'0',STR_PAD_LEFT);}
    private static function sum(int $a,int $b):int{if($b>0&&$a>PHP_INT_MAX-$b||$b<0&&$a<PHP_INT_MIN-$b)throw new \OverflowException('账户汇总金额超限');return $a+$b;}
    public function tick():void
    {
        $now=$this->now();$ready=null;foreach($this->store->read()['settlementOperations']??[] as $t)if(in_array($t['status'],['QUEUED','RUNNING'],true)){$ready=$t['id'];break;}
        if(!$ready){$this->queueAutomatic($now);foreach($this->store->read()['settlementOperations']??[] as $t)if(in_array($t['status'],['QUEUED','RUNNING'],true)){$ready=$t['id'];break;}}
        if(!$ready)return;
        try{$this->store->update(function($s)use($ready,$now){$t=$s['settlementOperations'][$ready]??null;if(!$t||!in_array($t['status'],['QUEUED','RUNNING'],true))return $s;
            $t['updatedAt']=gmdate(DATE_ATOM,$now);$t['revision']++;
            if($t['status']==='QUEUED'){$t['status']='RUNNING';$s['settlementOperations'][$ready]=$t;return $s;}
            $market=$t['lotteryCode'];$issue=$t['issueNumber'];$index=self::index($s,$market,$issue);$row=$s['issueCatalog']['markets'][$market]['items'][$index];$orders=self::orders($s,$market,$issue);
            if($t['action']==='SETTLE'){
                if($row['status']!=='CLOSED'||IssueSchedule::timestamp($row['drawAt'])->getTimestamp()>$now||IssueSchedule::timestamp($row['drawAt'])!=IssueSchedule::timestamp($t['drawAt'])||ParserRuleConfig::digest(self::draw($row,$market))!==ParserRuleConfig::digest($t['draw'])||self::rosterHash($orders)!==$t['rosterHash'])throw new AccountException('SETTLEMENT_INPUT_CHANGED','任务准备后订单或开奖结果已变化，请重新准备',409);
                $plans=[];$reviews=[];$policy=array_intersect_key($t['policy'],array_flip(['version','oddsMode','rebateBasis','shareBasis']));
                foreach($orders as $key=>$r){
                    try{if(($r['order']['status']??null)!=='RECORDED')throw new \InvalidArgumentException('原单状态须先复核');$plans[$key]=ReferenceSettlementCalculator::calculate($r['order'],$t['draw'],$policy);}
                    catch(\InvalidArgumentException|\OverflowException $e){$reviews[]=['id'=>$r['order']['id'],'ownerAccount'=>$r['ownerId'],'salesperson'=>$r['order']['salespersonName']??null,'amount'=>$r['order']['totalAmount'],'reason'=>$e->getMessage()];}
                }
                if($reviews){$t['status']='REVIEW_WAIT';$t['reviews']=$reviews;$t['reviewCount']=count($reviews);$t['error']='原单需要复核，本期尚未提交任何结算';$s['settlementOperations'][$ready]=$t;return $s;}
                foreach($plans as $key=>$plan){
                    $r=$orders[$key];$o=$r['order'];$before=$r['original'];$o['status']='SETTLED';$o['settledAt']=gmdate(DATE_ATOM,$now);$o['revision']++;$o['rebateAmount']=$plan['money']['rebate'];$o['payoutAmount']=$o['winAmount']=$plan['money']['payout'];$o['settlementAmount']=$plan['money']['playerNet'];$o['settlementModel']=$policy;$o['settlementOperationId']=$ready;$o['settlementResult']=$plan;
                    $o['resultStatus']=$plan['winCount']>0?'WON':'LOST';$byId=array_column($plan['items'],null,'itemId');
                    foreach($o['items'] as &$item){$p=$byId[$item['id']]??null;if(!$p)throw new \RuntimeException('结算明细身份不完整');$item['orderStatus']='SETTLED';$item['resultStatus']=$p['outcome']==='WIN'?'WON':'LOST';$item['winAmount']=self::exactMoney($p['payoutCents']);$item['rebateAmount']=self::exactMoney($p['rebateCents']);$item['settlementAmount']=self::exactMoney($p['playerNetCents']);$item['settlementVariantCode']=$p['variantCode'];$item['settlementOdds']=(string)$o['configSnapshot'][$p['variantCode']==='B'?'oddsB':'oddsA'];}unset($item);
                    self::replaceOrder($s,$r['ownerId'],$r['index'],$o);$t['results'][$key]=['ownerId'=>$r['ownerId'],'orderId'=>$o['id'],'before'=>$before,'afterHash'=>ParserRuleConfig::digest($o),'result'=>$plan];
                    foreach($plan['totals'] as $field=>$value)$t['accountTotals'][$r['ownerId']][$field]=self::sum((int)($t['accountTotals'][$r['ownerId']][$field]??0),$value);
                }
                $s['issueCatalog']['markets'][$market]['items'][$index]['status']='SETTLED';
            }else{
                $settled=$s['settlementOperations'][$t['settleId']];
                if($row['status']!=='SETTLED'||count($orders)!==count($settled['results']))throw new AccountException('SETTLEMENT_UNDO_CONFLICT','原结算范围已变化，不能自动撤销',409);
                foreach($settled['results'] as $key=>$r){if(!isset($orders[$key])||ParserRuleConfig::digest($orders[$key]['order'])!==$r['afterHash'])throw new AccountException('SETTLEMENT_UNDO_CONFLICT','结算后订单已变化，不能覆盖撤销',409);}
                foreach($settled['results'] as $key=>$r){$o=OrderLedger::normalize($r['before']);$o['revision']=$orders[$key]['order']['revision']+1;self::replaceOrder($s,$r['ownerId'],$orders[$key]['index'],$o);}
                $s['issueCatalog']['markets'][$market]['items'][$index]['status']='CLOSED';$settled['status']='UNDONE';$settled['revision']++;$settled['updatedAt']=gmdate(DATE_ATOM,$now);$s['settlementOperations'][$settled['id']]=$settled;
                foreach($settled['accountTotals'] as $owner=>$fields)foreach($fields as $field=>$n)$t['accountTotals'][$owner][$field]=-(int)$n;
                $slotKey=$market.':'.$issue;$s['settlementIssueStates'][$slotKey]['settleId']=null;$s['settlementIssueStates'][$slotKey]['autoSettlementSuppressed']=true;
            }
            foreach($t['accountTotals'] as &$fields)foreach($fields as &$n)$n=(string)$n;unset($fields,$n);
            $t['status']='COMPLETED';$t['completed']=$t['total'];$t['finishedAt']=gmdate(DATE_ATOM,$now);$t['error']=null;$s['settlementOperations'][$ready]=$t;
            $s['adminAudit'][]=['id'=>'settlement_complete_'.bin2hex(random_bytes(10)),'actor'=>'settlement-worker','action'=>$t['action'].'_COMPLETED','entityId'=>$ready,'createdAt'=>gmdate(DATE_ATOM,$now)];return $s;
        });}catch(\Throwable $e){$this->store->update(function($s)use($ready,$now,$e){if(isset($s['settlementOperations'][$ready])&&in_array($s['settlementOperations'][$ready]['status'],['QUEUED','RUNNING'],true)){$s['settlementOperations'][$ready]['status']='FAILED';$s['settlementOperations'][$ready]['error']=$e instanceof AccountException?$e->getMessage():'事务未提交，可重试同一任务';$s['settlementOperations'][$ready]['updatedAt']=gmdate(DATE_ATOM,$now);$s['settlementOperations'][$ready]['revision']++;}return $s;});}
    }
    public function handle(string $token,string $method,string $path,array $input,array $query,?string $requestKey=null):array
    {
        self::actor($this->store->read(),$token);
        $market=AdminLotterySources::market($query['lotteryCode']??'MACAU');if(array_diff(array_keys($query),['lotteryCode']))throw new \InvalidArgumentException('结算请求含未知查询参数');
        if($path==='settlement-policy'){if($method==='GET')return $this->policy($token,$market);if($method==='PUT')return $this->configure($token,$market,$input);}
        if($path==='operations'&&$method==='GET')return $this->listing($token,$market);
        if(preg_match('#^operations/([A-Za-z0-9_-]+)$#D',$path,$m)&&$method==='GET')return $this->detail($token,$market,$m[1]);
        if(preg_match('#^issues/(20\d{5})/(settle-task|undo-task)$#D',$path,$m)&&$method==='POST'){if($input)throw new \InvalidArgumentException('整期任务只读取已保存策略与七球，不接受请求金额');return $this->submit($token,$market,$m[1],$m[2]==='settle-task'?'SETTLE':'UNDO',$requestKey);}
        throw new AccountException('METHOD_NOT_ALLOWED','不支持的结算操作',405);
    }
}
