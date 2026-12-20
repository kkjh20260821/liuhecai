<?php
namespace app\support;

/** Actual per-worker OS/runtime sampling and bounded history, separate from business state. */
final class ResourceMonitor
{
    private ResourceProbe $probe;
    private ?array $previous=null;
    private float $last=0;
    private bool $pending=false;
    public function __construct(private SecurityStore $store,private array $owner){$this->probe=new ResourceProbe();}
    public function tick():void
    {
        $now=microtime(true);
        if(!$this->pending&&$now-$this->last<5)return;
        try{
            $raw=$this->probe->tick();$this->pending=$raw===null;if($raw===null)return;
            $snapshot=$this->sample($raw,$now);$this->persist($snapshot,$now);$this->last=$now;
        }catch(\Throwable $e){$this->probe->stop();$this->pending=false;$this->last=$now;$this->store->put('resource_status',$this->owner['uuid'],['at'=>$now,'error'=>'系统资源采集暂不可用'],$now);}
    }
    /** Pure counter conversion; tests supply explicit raw counters, never fake live results. */
    public function sample(array $raw,float $now):array
    {
        foreach(['observedAt','processors','systemTotal','systemIdle','processSeconds'] as $key)if(!is_numeric($raw[$key]??null)||!is_finite((float)$raw[$key])||$raw[$key]<0)throw new \InvalidArgumentException('资源计数无效');
        if($raw['processors']<1||$raw['systemIdle']>$raw['systemTotal']||abs($raw['observedAt']-$now)>15)throw new \InvalidArgumentException('资源采样时间或CPU计数无效');
        $prior=$this->previous;$systemCpu=null;$processCpu=null;
        if($prior&&($raw['processStart']??null)===($prior['processStart']??null)&&$raw['observedAt']>$prior['observedAt']&&$raw['systemTotal']>$prior['systemTotal']&&$raw['systemIdle']>=$prior['systemIdle']&&$raw['processSeconds']>=$prior['processSeconds']){
            $systemCpu=max(0,min(1,1-($raw['systemIdle']-$prior['systemIdle'])/($raw['systemTotal']-$prior['systemTotal'])));
            $processCpu=max(0,min(1,($raw['processSeconds']-$prior['processSeconds'])/($raw['observedAt']-$prior['observedAt'])/$raw['processors']));
        }
        $this->previous=$raw;$limit=trim((string)ini_get('memory_limit'));$max=null;
        if(preg_match('/^([0-9]+)\s*([KMG]?)$/iD',$limit,$match))$max=(int)$match[1]*(1024**array_search(strtoupper($match[2]),['','K','M','G'],true));
        $app=dirname(__DIR__,2);$diskTotal=@disk_total_space($app);$diskFree=@disk_free_space($app);$gc=gc_status();
        return ['instanceId'=>$this->owner['uuid'],'sampledAt'=>SecurityService::iso($now),'runtime'=>'PHP','scope'=>'CURRENT_WEBMAN_WORKER','operatingSystem'=>PHP_OS_FAMILY,
            'processors'=>(int)$raw['processors'],'uptimeMs'=>max(0,(int)(($now-$this->owner['createdAt'])*1000)),'uptimeScope'=>'COLLECTOR_OBSERVATION',
            'systemCpu'=>$systemCpu,'processCpu'=>$processCpu,'memoryTotal'=>$raw['memoryTotal']??null,'memoryFree'=>$raw['memoryFree']??null,
            'heapUsed'=>memory_get_usage(true),'heapMax'=>$max,'heapCommitted'=>memory_get_usage(true),'residentBytes'=>$raw['residentBytes']??null,
            'diskTotal'=>$diskTotal===false?null:$diskTotal,'diskUsable'=>$diskFree===false?null:$diskFree,
            'threads'=>$raw['threads']??null,'peakThreads'=>null,'loadAverage'=>function_exists('sys_getloadavg')?(sys_getloadavg()[0]??null):null,
            'garbageCollectors'=>[['name'=>'PHP 循环引用回收','count'=>$gc['runs']??null,'timeMs'=>null]],
            'pools'=>array_map(fn($purpose)=>['purpose'=>$purpose,'name'=>'PDO 独立连接；未提供池计数','status'=>'UNAVAILABLE','active'=>null,'idle'=>null,'total'=>null,'waiting'=>null,'maximum'=>null,'minimumIdle'=>null,'connectionTimeoutMs'=>null],['业务连接','监控连接']),
            'note'=>'系统CPU为前后计数差分，进程CPU按可见核心数归一；PHP内存为本worker实际分配/配置上限，非JVM堆；磁盘为应用卷。连接池、GC耗时和线程峰值未采集，不以零代替。'];
    }
    public function persist(array $snapshot,float $now):void
    {
        $traffic=SecurityTraffic::snapshot($this->store,$now,$this->owner)['traffic'];
        $this->store->transaction(function()use($snapshot,$now,$traffic){
            $active=0;foreach($this->store->rows('leases') as $lease)if(!$lease['monitoring'])$active++;
            $snapshot['requests']=['generatedAt'=>$traffic['generatedAt'],'windowSeconds'=>$traffic['windowSeconds'],'summary'=>$traffic['rolling'],
                'active'=>$active,'droppedSamples'=>$traffic['droppedSamples'],'currentMinuteDetails'=>$traffic['currentMinuteDetails'],'scope'=>$traffic['scope']];
            $this->store->put('resource_current',$this->owner['uuid'],$snapshot,$now);$this->store->put('resource_status',$this->owner['uuid'],['at'=>$now,'error'=>null],$now);
            $minute=intdiv((int)$now,60)*60;$key=$minute.'.'.$this->owner['uuid'];
            if(!$this->store->get('resource_minutes',$key)){
                $routes=[];foreach($traffic['currentMinuteDetails'] as $route=>$row)$routes[]=['key'=>$route]+$row;
                usort($routes,fn($a,$b)=>($b['serverErrors']<=>$a['serverErrors'])?:(($b['averageMs']??0)<=>($a['averageMs']??0)));
                $historical=$snapshot;$historical['requests']['currentMinuteDetails']=(object)[];
                $this->store->put('resource_minutes',$key,['snapshot'=>$historical,'routesAt'=>SecurityService::iso($minute),'routes'=>array_slice($routes,0,20),'routeCount'=>count($routes)],$now);
            }
            $meta=$this->store->get('meta','resource_retention');
            if(($meta['minute']??null)!==$minute){
                foreach($this->store->rows('resource_minutes',null,$now-86400) as $key=>$row)$this->store->delete('resource_minutes',$key);
                foreach(['resource_current','resource_status'] as $space)foreach($this->store->rows($space,null,$now-3600) as $key=>$row)$this->store->delete($space,$key);
                $this->store->put('meta','resource_retention',['minute'=>$minute],$now);
            }
        });
    }
    public static function current(SecurityStore $store,array $owner,float $now):array
    {
        $snapshot=$store->get('resource_current',$owner['uuid']);$status=$store->get('resource_status',$owner['uuid']);
        if(!$snapshot)throw new AccountException('RESOURCE_SAMPLE_UNAVAILABLE','尚未取得当前worker资源样本，请稍后刷新',503);
        $snapshot['stale']=$now-strtotime($snapshot['sampledAt'])>15;$snapshot['collectorError']=$status['error']??null;
        return self::dto($snapshot);
    }
    private static function dto(array $snapshot):array
    { $snapshot['requests']['currentMinuteDetails']=(object)$snapshot['requests']['currentMinuteDetails'];return $snapshot; }
    public static function history(SecurityStore $store,float $now,int $minutes):array
    {
        if(!in_array($minutes,[15,60,1440],true))throw new \InvalidArgumentException('资源历史时段无效');
        $rows=array_values($store->rows('resource_minutes',$now-$minutes*60,$now+0.000001,4321));$truncated=count($rows)>4320;if($truncated)$rows=array_slice($rows,0,4320);
        foreach($rows as &$row)$row['snapshot']=self::dto($row['snapshot']);unset($row);
        $statuses=$store->rows('resource_status');$fresh=array_filter($statuses,fn($status)=>is_numeric($status['at']??null)&&$status['at']<=$now+1&&$now-$status['at']<=15);
        $state=!$statuses?'UNAVAILABLE':(!$fresh?'STALE':(array_filter($fresh,fn($status)=>!empty($status['error']))?'DEGRADED':'OK'));
        return ['state'=>$state,'end'=>SecurityService::iso($now),'points'=>$rows,'bucketSeconds'=>60,'truncated'=>$truncated,
            'note'=>'实际留存的每实例分钟首个样本，保留24小时；缺口不补零，每次最多4320个点。接口线索为同次采样时已完成的本分钟请求，不代表完整分钟或错误日志。'];
    }
    public static function diagnostics(SecurityStore $store,array $owner,float $now,?\PDO $connection=null):array
    {
        $traffic=SecurityTraffic::snapshot($store,$now,$owner)['traffic'];
        $database=['available'=>false,'sampledAt'=>SecurityService::iso($now),'note'=>'当前未配置MySQL活动查询；没有连接池或SQL内容采集','truncated'=>false,'rows'=>[]];
        if($connection!==null||getenv('DB_DRIVER')==='mysql')try{
            $pdo=$connection??SecurityStore::connect(2);$pdo->exec('SET SESSION MAX_EXECUTION_TIME=1000');
            $rows=$pdo->query("SELECT ID,COMMAND,TIME,STATE FROM information_schema.PROCESSLIST WHERE DB=DATABASE() AND COMMAND<>'Sleep' AND ID<>CONNECTION_ID() ORDER BY TIME DESC,ID LIMIT 21")->fetchAll(\PDO::FETCH_ASSOC);
            $database['available']=true;$database['truncated']=count($rows)>20;
            $database['rows']=array_map(fn($row)=>['pid'=>(int)$row['ID'],'state'=>$row['STATE']?:$row['COMMAND'],'waitType'=>null,'waitEvent'=>$row['STATE']?:null,'queryMs'=>(int)$row['TIME']*1000,'transactionMs'=>null],array_slice($rows,0,20));
            $database['note']='仅本库权限可见的非Sleep活动，不含当前诊断连接；耗时按MySQL秒级TIME转换，事务/等待类型未知。不读取SQL、账号、主机或密码。';
        }catch(\Throwable $e){$database['note']='MySQL活动信息暂不可用，请核对连接或只读诊断权限；未用空记录冒充成功。';}
        return ['requests'=>['generatedAt'=>$traffic['generatedAt'],'currentMinuteDetails'=>$traffic['currentMinuteDetails']], 'database'=>$database];
    }
}
