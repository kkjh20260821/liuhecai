<?php
namespace app\support;

final class SecurityTraffic
{
    private const BOUNDS=[1,5,10,25,50,100,250,500,1000,2500,5000,10000,30000,60000,-1];
    private static array $cpu=[];
    public static function empty():array{return ['requests'=>0,'durationSum'=>0.0,'serverErrors'=>0,'clientErrors'=>0,'limited'=>0,'success'=>0,'histogram'=>array_fill(0,count(self::BOUNDS),0)];}
    public static function add(array $a,int $status,float $ms):array
    {
        $a['requests']++;$ms=is_finite($ms)?max(0,$ms):0;$a['durationSum']+=$ms;
        if($status>=500)$a['serverErrors']++;elseif($status>=400)$a['clientErrors']++;else $a['success']++;if($status===429)$a['limited']++;
        foreach(self::BOUNDS as $i=>$bound)if($bound<0||$ms<=$bound){$a['histogram'][$i]++;break;}return $a;
    }
    public static function merge(array $a,array $b):array
    {
        foreach(['requests','durationSum','serverErrors','clientErrors','limited','success'] as $key)$a[$key]+=$b[$key];foreach($b['histogram'] as $i=>$n)$a['histogram'][$i]+=$n;return $a;
    }
    public static function dto(array $raw):array
    {
        $out=array_intersect_key($raw,array_flip(['requests','serverErrors','clientErrors','limited','success']));$out['averageMs']=$raw['requests']?$raw['durationSum']/$raw['requests']:null;$out['p95UpperMs']=null;
        if($raw['requests']){$target=(int)ceil($raw['requests']*.95);$sum=0;foreach($raw['histogram'] as $i=>$n){$sum+=$n;if($sum>=$target){$out['p95UpperMs']=self::BOUNDS[$i];break;}}}return $out;
    }
    /** Called periodically, never by a GET. Each minute is a replacement of observed seconds, not a repeated increment. */
    public static function collect(SecurityStore $s,float $now):void
    {
        $second=(int)floor($now);$currentMinute=intdiv($second,60)*60;$row=$s->get('seconds',(string)$second)??['time'=>$second,'summary'=>self::empty(),'categories'=>[],'monitoring'=>0];$row['covered']=true;$s->put('seconds',(string)$second,$row,$second);
        $minutes=[];foreach($s->rows('seconds',null,$currentMinute) as $r){$minute=intdiv((int)$r['time'],60)*60;$m=$minutes[$minute]??['time'=>$minute,'summary'=>self::empty(),'coveredSeconds'=>0,'observedSeconds'=>0];$m['summary']=self::merge($m['summary'],$r['summary']);$m['observedSeconds']++;if($r['covered']??false)$m['coveredSeconds']++;$minutes[$minute]=$m;}
        foreach($minutes as $minute=>$m){$previous=$s->get('minutes',(string)$minute);if($previous&&$previous['observedSeconds']>$m['observedSeconds'])continue;$m['partial']=$m['coveredSeconds']<60;$s->put('minutes',(string)$minute,$m,$minute);}
        if($minutes)$s->put('meta','history',['state'=>'AVAILABLE','lastSavedAt'=>SecurityService::iso($now)],$now);
    }
    public static function resources(array $owner,float $now):array
    {
        $r=function_exists('getrusage')?getrusage():false;$cpu=null;$wall=hrtime(true)/1e9;
        if(is_array($r)){$seconds=($r['ru_utime.tv_sec']??0)+($r['ru_stime.tv_sec']??0)+(($r['ru_utime.tv_usec']??0)+($r['ru_stime.tv_usec']??0))/1e6;$prev=self::$cpu[$owner['uuid']]??null;if($prev&&$wall>$prev['wall']&&$seconds>=$prev['seconds'])$cpu=($seconds-$prev['seconds'])/($wall-$prev['wall']);self::$cpu[$owner['uuid']]=['seconds'=>$seconds,'wall'=>$wall];}
        $limit=trim((string)ini_get('memory_limit'));$max=null;if(preg_match('/^([0-9]+)\s*([KMG]?)$/iD',$limit,$m))$max=(int)$m[1]*(1024**(array_search(strtoupper($m[2]),['','K','M','G'],true)));
        return ['runtime'=>'PHP','scope'=>'CURRENT_WORKER','workerId'=>$owner['uuid'],'sampledAt'=>SecurityService::iso($now),'processCpu'=>$cpu,'heapUsed'=>memory_get_usage(true),'heapMax'=>$max,'databaseActive'=>null,'databaseWaiting'=>null,'note'=>'PHP本worker CPU差分与已分配内存；memory_limit为配置上限（无限制显示未知）；未接入数据库连接池指标。'];
    }
    public static function snapshot(SecurityStore $s,float $now,array $owner):array
    {
        return $s->transaction(function()use($s,$now,$owner){$seconds=$s->rows('seconds',floor($now)-59,floor($now)+1);$rolling=self::empty();$categories=[];$monitoring=0;$trend=[];$generated=null;
            foreach($seconds as $r){$rolling=self::merge($rolling,$r['summary']);$monitoring+=$r['monitoring'];foreach($r['categories'] as $cat=>$summary)$categories[$cat]=self::merge($categories[$cat]??self::empty(),$summary);$trend[]=['time'=>SecurityService::iso($r['time']),'summary'=>self::dto($r['summary'])];$generated=max($generated??0,$r['time']);}
            $details=$s->get('details',(string)(intdiv((int)$now,60)*60))??[];foreach($details as &$row)$row=self::dto($row);unset($row);foreach($categories as &$row)$row=self::dto($row);unset($row);
            $totals=$s->get('meta','totals');$collector=$s->get('meta','collector');$leases=$s->rows('leases');$active=count($leases);$uncertain=0;foreach($leases as $lease){$worker=$s->get('workers',$lease['owner']['uuid']);if(!$worker||$worker['heartbeat']<$now-10)$uncertain++;}
            $resource=$s->get('resources',$owner['uuid'])??['runtime'=>'PHP','scope'=>'CURRENT_WORKER','workerId'=>$owner['uuid'],'sampledAt'=>null,'processCpu'=>null,'heapUsed'=>null,'heapMax'=>null,'databaseActive'=>null,'databaseWaiting'=>null,'note'=>'当前worker尚无资源样本'];
            $history=$s->get('meta','history')??['state'=>'AVAILABLE','lastSavedAt'=>null];$history['note']='分钟历史由采集worker保存，保留7天；停机或采集缺口不补零。';if(!$collector||$collector['at']<$now-10)$history['state']='UNAVAILABLE';
            return ['traffic'=>['generatedAt'=>$generated===null?SecurityService::iso($collector['at']??$now):SecurityService::iso($generated),'windowSeconds'=>60,'monitoringRequests'=>$monitoring,'active'=>$active,'inFlight'=>$active,'rolling'=>self::dto($rolling),'droppedSamples'=>$totals['dropped'],'trend'=>$trend,'categories'=>(object)$categories,'currentMinuteDetails'=>(object)$details,'abandonedRequests'=>$totals['abandoned'],'uncertainLeases'=>$uncertain,'scope'=>'APPLICATION_HTTP','note'=>'只统计本webman应用已完成的请求；SSE直到连接关闭才完成；同步耗时止于响应准备好，不表示客户端传输结束。未知时间段不补零。'],'edge'=>SecurityEdge::snapshot($s,$now),'resources'=>$resource,'history'=>$history];});
    }
    public static function history(SecurityStore $s,float $now,int $minutes):array
    {
        return $s->transaction(function()use($s,$now,$minutes){$points=[];foreach($s->rows('minutes',$now-$minutes*60,intdiv((int)$now,60)*60) as $r)$points[]=['time'=>SecurityService::iso($r['time']),'summary'=>self::dto($r['summary']),'partial'=>$r['partial'],'coveredSeconds'=>$r['coveredSeconds']];return ['available'=>true,'bucketSeconds'=>60,'points'=>$points,'note'=>'持久保存的已完成分钟，最多7天；缺测时段省略，partial表示该分钟覆盖不完整。'];});
    }
}
