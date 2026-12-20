<?php
namespace app\support;

/** External reads run outside the store lock; a lease and configuration fence guard application. */
final class LotterySyncService
{
    private const LEASE_SECONDS=120;
    private const INTERVAL_SECONDS=30;
    public function __construct(private JsonStore $store,private mixed $transport=null,private mixed $clock=null){}
    private function now():int{return $this->clock?($this->clock)():time();}
    public static function enabled():bool{return getenv('LOTTERY_SYNC_ENABLED')==='true';}
    public static function status(array $state,string $market,?int $now=null):array
    {
        $now??=time();$run=$state['lotterySync'][$market]??[];
        $leased=false;foreach($state['lotterySync']??[] as $other)$leased=$leased||($other['leaseExpiresAt']??0)>$now;
        $alive=self::enabled()&&(($state['lotterySyncHeartbeatAt']??0)>=$now-15||$leased);
        $auto=(bool)($state['lotteryManagement'][$market]['autoMode']??false);
        return ['enabled'=>self::enabled(),'workerAlive'=>$alive,'state'=>!$auto?'MANUAL':(!$alive?'STOPPED':(($run['leaseExpiresAt']??0)>$now?'RUNNING':($run['state']??'WAITING'))),
            'lastAttemptAt'=>isset($run['lastAttemptAt'])?gmdate(DATE_ATOM,$run['lastAttemptAt']):null,
            'lastSuccessAt'=>isset($run['lastSuccessAt'])?gmdate(DATE_ATOM,$run['lastSuccessAt']):null,'message'=>$run['message']??null,'intervalSeconds'=>self::INTERVAL_SECONDS];
    }
    private static function sources(array $state,string $market):array
    {
        $sources=array_values(array_filter($state['lotterySources'][$market]['sources']??[],fn($s)=>$s['enabled']));
        usort($sources,fn($a,$b)=>($a['priority']<=>$b['priority'])?:($a['ordinal']<=>$b['ordinal']));return $sources;
    }
    private static function signature(array $state,string $market):string
    {
        return hash('sha256',json_encode([$state['lotteryManagement'][$market]??null,self::sources($state,$market)],JSON_THROW_ON_ERROR));
    }
    private static function due(array $state,string $market,int $now):bool
    {
        $run=$state['lotterySync'][$market]??[];
        return !empty($state['lotteryManagement'][$market]['autoMode'])&&($run['leaseExpiresAt']??0)<=$now&&($run['nextAttemptAt']??0)<=$now;
    }
    /** One invocation handles at most one market. Multiple processes share the same root-store lease. */
    public function tick():bool
    {
        if(!self::enabled())return false;
        $state=$this->store->read();$now=$this->now();$due=false;
        foreach(IssueCatalog::MARKETS as $market)$due=$due||self::due($state,$market,$now);
        if(!$due&&($state['lotterySyncHeartbeatAt']??0)>$now-5)return false;
        $claim=null;
        $this->store->update(function($state)use(&$claim){
            $now=$this->now();$state['lotterySyncHeartbeatAt']=$now;
            $markets=IssueCatalog::MARKETS;usort($markets,fn($a,$b)=>(($state['lotterySync'][$a]['nextAttemptAt']??0)<=>($state['lotterySync'][$b]['nextAttemptAt']??0))?:strcmp($a,$b));
            foreach($markets as $market){
                if(!self::due($state,$market,$now))continue;
                $sources=self::sources($state,$market);$run=$state['lotterySync'][$market]??[];
                $run=array_replace($run,['lastAttemptAt'=>$now,'nextAttemptAt'=>$now+self::INTERVAL_SECONDS,'state'=>'RUNNING','message'=>null]);
                if(!$sources){$run['state']='ERROR';$run['message']='没有启用的数据源';unset($run['leaseToken'],$run['leaseExpiresAt']);$state['lotterySync'][$market]=$run;continue;}
                $token=bin2hex(random_bytes(16));$run['leaseToken']=$token;$run['leaseExpiresAt']=$now+self::LEASE_SECONDS;$state['lotterySync'][$market]=$run;
                $claim=['market'=>$market,'token'=>$token,'signature'=>self::signature($state,$market),'sources'=>$sources];break;
            }return $state;
        });
        if($claim===null)return false;
        foreach($claim['sources'] as $source){
            // Recheck before each external request as well as after every response.
            $state=$this->store->read();if(!$this->valid($state,$claim)){$this->cancel($claim);return true;}
            $body=null;$error=null;
            try{$read=$this->transport??[LotterySourceReader::class,'fetch'];$body=$read($source['endpoint']);if(!is_string($body))throw new \RuntimeException('non-text response');}
            catch(\Throwable){$error='接口读取失败；请检查连接、证书、状态与响应大小';}
            $outcome=null;
            $this->store->update(function($state)use($claim,$source,$body,$error,&$outcome){
                if(!$this->valid($state,$claim)){$outcome='CANCELLED';return $this->cancelState($state,$claim);}
                $market=$claim['market'];$snapshot=null;$status='ERROR';$message=$error;$applied=false;
                if($error===null){
                    try{
                        $snapshot=LotterySourceReader::parse($body,$source['format'],$market,$state);
                        [$candidate,$changed]=$this->apply($state,$market,$source,$snapshot);
                        $state=$candidate;$applied=true;$status=$changed?'SYNCED':'COMPLETE';$message=$changed?'已采用来源并应用开奖结果与下一期安排；未执行结算':'数据与已采用目录一致，无需重复应用';
                    }catch(\InvalidArgumentException $e){$status='INCOMPLETE';$message=$e->getMessage();}
                    catch(AccountException $e){$status=$e->errorCode==='LOTTERY_FEED_STALE'?'STALE':'CONFLICT';$message=$e->getMessage();}
                }
                $now=$this->now();$bucket=$state['lotterySources'][$market];
                $bucket['logs'][]=['id'=>'source_log_'.bin2hex(random_bytes(12)),'sourceId'=>$source['id'],'sourceName'=>$source['name'],'revision'=>$source['revision'],'purpose'=>'SYNC',
                    'status'=>$status,'message'=>$message,'createdAt'=>gmdate(DATE_ATOM,$now),'snapshot'=>$snapshot?json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null];
                $bucket['logs']=array_slice($bucket['logs'],-30);
                $run=&$state['lotterySync'][$market];$run['message']=$message;
                if($applied){
                    $hash=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
                    if(($bucket['active']['sourceId']??null)!==$source['id']||($bucket['active']['revision']??null)!==$source['revision']||($bucket['active']['snapshotHash']??null)!==$hash)
                        $bucket['active']=['sourceId'=>$source['id'],'sourceName'=>$source['name'],'revision'=>$source['revision'],'adoptedAt'=>gmdate(DATE_ATOM,$now),'drawnIssueNumber'=>$snapshot['drawnIssueNumber'],'nextIssueNumber'=>$snapshot['issueNumber'],'snapshotHash'=>$hash];
                    $run['lastSuccessAt']=$now;$run['nextAttemptAt']=$now+self::INTERVAL_SECONDS;$run['state']='IDLE';unset($run['leaseToken'],$run['leaseExpiresAt']);$outcome='APPLIED';
                }else{$outcome='REJECTED';$run['state']='RUNNING';}
                unset($run);$state['lotterySources'][$market]=$bucket;return $state;
            });
            if(in_array($outcome,['APPLIED','CANCELLED'],true))return true;
        }
        $this->store->update(function($state)use($claim){
            if(($state['lotterySync'][$claim['market']]['leaseToken']??null)===$claim['token']){
                $run=&$state['lotterySync'][$claim['market']];$run['state']='ERROR';$run['nextAttemptAt']=$this->now()+self::INTERVAL_SECONDS;unset($run['leaseToken'],$run['leaseExpiresAt']);
            }return $state;
        });return true;
    }
    private function valid(array $state,array $claim):bool
    {
        $run=$state['lotterySync'][$claim['market']]??[];
        return self::enabled()&&($run['leaseToken']??null)===$claim['token']&&($run['leaseExpiresAt']??0)>$this->now()&&hash_equals($claim['signature'],self::signature($state,$claim['market']));
    }
    private function cancelState(array $state,array $claim):array
    {
        if(($state['lotterySync'][$claim['market']]['leaseToken']??null)===$claim['token']){
            $run=&$state['lotterySync'][$claim['market']];unset($run['leaseToken'],$run['leaseExpiresAt']);$run['state']='WAITING';$run['message']='采集期间配置或运行方式已变化，本次结果已丢弃';
        }return $state;
    }
    private function cancel(array $claim):void{$this->store->update(fn($s)=>$this->cancelState($s,$claim));}
    private static function conflict(string $message):never{throw new AccountException('LOTTERY_FEED_CONFLICT',$message,409);}
    private static function settledOrders(array $state,string $market,string $issue):bool
    {
        $buckets=[$state,...array_values($state['accountBusiness']??[])];
        foreach($buckets as $bucket)foreach($bucket['orders']??[] as $order){
            if(($order['lotteryCode']??null)!==$market||($order['issueNumber']??null)!==$issue)continue;
            if(($order['status']??null)==='SETTLED'||!empty($order['settledAt']))return true;
            foreach($order['items']??[] as $item)if(($item['orderStatus']??null)==='SETTLED')return true;
        }return false;
    }
    private function apply(array $state,string $market,array $source,array $snapshot):array
    {
        $catalog=$state['issueCatalog']??IssueCatalog::seed();$config=$state['lotteryManagement'][$market];$beforeCatalog=$catalog;$beforeConfig=$config;
        $rows=&$catalog['markets'][$market]['items'];$directory=&$catalog['markets'][$market];$drawn=$snapshot['drawnIssueNumber'];$next=$snapshot['issueNumber'];$now=$this->now();
        IssueDeletionGuard::available($state,$market,$drawn);IssueDeletionGuard::available($state,$market,$next);
        $drawAt=$snapshot['drawDate'].'T'.$config['drawTime'].'+08:00';$nextAt=$snapshot['nextDrawDate'].'T'.$config['drawTime'].'+08:00';
        if(IssueSchedule::timestamp($drawAt)->getTimestamp()>$now)throw new \InvalidArgumentException('已开奖时刻位于未来，未应用接口结果');
        if(IssueSchedule::timestamp($nextAt)->getTimestamp()<=$now||$next<$directory['current']||($next>$directory['current']&&$drawn<$directory['current']))throw new AccountException('LOTTERY_FEED_STALE','接口期次已过期或早于本地已安排进度',409);
        $prior=$config['managedIssues'][$next]['previousCurrent']??null;
        if(is_string($prior)&&$drawn<$prior)throw new AccountException('LOTTERY_FEED_STALE','接口已开奖期早于已安排的账户前期',409);
        $numbers=array_map(fn($b)=>(int)$b['number'],$snapshot['winningNumbers']);$byNumber=[];
        foreach($rows as $i=>$row){
            $byNumber[$row['issueNumber']]=$i;
            if(!empty($row['numbers'])&&$row['issueNumber']>$drawn)throw new AccountException('LOTTERY_FEED_STALE','接口已开奖期早于本地已留存最新结果',409);
        }
        if(self::settledOrders($state,$market,$next))self::conflict('接口下一期已有结算单据');
        foreach([[$drawn,$snapshot['drawDate']],[$next,$snapshot['nextDrawDate']]] as [$number,$date]){
            if(!isset($byNumber[$number]))continue;$row=$rows[$byNumber[$number]];
            if($row['businessDate']!==$date)self::conflict('接口开奖日期与本地同期期次不一致');
            $actualDraw=IssueSchedule::timestamp($row['drawAt'])->getTimestamp();
            if(($number===$drawn&&$actualDraw>$now)||($number===$next&&$actualDraw<=$now))self::conflict('接口期次与本地已安排开奖时刻冲突');
            if($number===$next&&(!empty($row['numbers'])||$row['status']==='SETTLED'||self::settledOrders($state,$market,$number)))self::conflict('接口下一期已有开奖结果或结算数据');
            if($number===$drawn&&!empty($row['numbers'])&&array_merge($row['numbers'],[$row['special']])!==$numbers)self::conflict('接口与本地已留存的同期开奖结果冲突');
        }
        $known=isset($byNumber[$drawn])?$rows[$byNumber[$drawn]]:null;
        if(empty($known['numbers'])){
            if(($known['status']??null)==='SETTLED'||self::settledOrders($state,$market,$drawn))self::conflict('此期已有结算单据，不能补写或覆盖开奖结果');
            $row=array_replace($known??[],['issueNumber'=>$drawn,'businessDate'=>$snapshot['drawDate'],'drawAt'=>$known['drawAt']??$drawAt,'openAt'=>$known['openAt']??IssueSchedule::opening($drawAt,$config['openTime']),
                'status'=>'CLOSED','numbers'=>array_slice($numbers,0,6),'special'=>$numbers[6],'winningNumbers'=>$snapshot['winningNumbers']]);
            if($known===null){$rows[]=$row;$byNumber[$drawn]=array_key_last($rows);}else $rows[$byNumber[$drawn]]=$row;
            $policy=$config['managedIssues'][$drawn]??['revision'=>0];$config['managedIssues'][$drawn]=array_replace($policy,['revision'=>$policy['revision']+1,'accountOpening'=>false,'previousCurrent'=>null,'resultSource'=>'LOTTERY_SOURCE:'.$source['id'].':R'.$source['revision']]);
        }
        elseif($known['status']!=='SETTLED'){
            $policy=$config['managedIssues'][$drawn]??null;
            $rows[$byNumber[$drawn]]['status']='CLOSED';
            $rows[$byNumber[$drawn]]['openAt']??=IssueSchedule::opening($known['drawAt'],$config['openTime']);
            if($policy===null||($policy['accountOpening']??false))$config['managedIssues'][$drawn]=array_replace($policy??[],['revision'=>($policy['revision']??0)+1,'accountOpening'=>false,'previousCurrent'=>null]);
        }
        if(!isset($byNumber[$next])){
            $rows[]=['issueNumber'=>$next,'businessDate'=>$snapshot['nextDrawDate'],'drawAt'=>$nextAt,'openAt'=>IssueSchedule::opening($nextAt,$config['openTime']),'status'=>'CLOSED','numbers'=>[],'special'=>null];$byNumber[$next]=array_key_last($rows);
        }
        $policy=$config['managedIssues'][$next]??null;
        if($policy===null||!($policy['accountOpening']??false)||($policy['previousCurrent']??null)!==$drawn){
            $config['managedIssues'][$next]=array_replace($policy??[],['revision'=>($policy['revision']??0)+1,'accountOpening'=>true,'previousCurrent'=>$drawn]);
        }
        // An older unscheduled current period must stop accepting orders after adoption.
        $old=$directory['current'];if($old!==$next&&isset($byNumber[$old])&&!isset($config['managedIssues'][$old])&&$rows[$byNumber[$old]]['status']!=='SETTLED'){
            $rows[$byNumber[$old]]['openAt']??=IssueSchedule::opening($rows[$byNumber[$old]]['drawAt'],$config['openTime']);$config['managedIssues'][$old]=['revision'=>1,'accountOpening'=>false,'previousCurrent'=>null];
        }
        $directory['current']=$next;unset($rows,$directory);
        $changed=$catalog!==$beforeCatalog||$config!==$beforeConfig;
        if($changed){$config['revision']++;$state['issueCatalog']=IssueCatalog::validate($catalog,true);$state['lotteryManagement'][$market]=$config;}
        return [$state,$changed];
    }
}
