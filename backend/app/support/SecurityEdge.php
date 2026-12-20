<?php
namespace app\support;

/** Bounded JSONL reader for an explicit local Nginx log; URLs, headers and bodies are not read. */
final class SecurityEdge
{
    private static function identity(array $stat):string{return (string)$stat['dev'].':'.(string)$stat['ino'];}
    public static function collect(SecurityStore $s,float $now):void
    {
        $path=getenv('SECURITY_EDGE_LOG_PATH')?:'';if($path==='')return;
        // Snapshot the cursor under a short storage lock. File I/O is deliberately outside the transaction.
        $old=$s->get('edge','cursor');$state=$old??['offset'=>0,'identity'=>null,'pathHash'=>hash('sha256',$path),'dropped'=>0,'pending'=>'','discardingLongLine'=>false];
        clearstatcache(true,$path);$stat=@stat($path);
        if($stat===false||!is_file($path)||!is_readable($path)){$state['available']=false;$state['note']='配置的Nginx入口日志不可读取';$state['checkedAt']=$now;self::save($s,$old,$state,[],$now);return;}
        if(($state['pathHash']??'')!==hash('sha256',$path))$state=['offset'=>0,'identity'=>null,'pathHash'=>hash('sha256',$path),'dropped'=>0,'pending'=>'','discardingLongLine'=>false];
        $identity=self::identity($stat);$source=$path;
        if($state['identity']!==null&&$state['identity']!==$identity){
            // Drain the old inode only if it is still available under a bounded rotation glob.
            $found=false;foreach(array_slice(glob($path.'*')?:[],0,20) as $candidate){clearstatcache(true,$candidate);$cs=@stat($candidate);if($cs!==false&&self::identity($cs)===$state['identity']&&$cs['size']>$state['offset']){$source=$candidate;$stat=$cs;$identity=$state['identity'];$found=true;break;}}
            if(!$found){$state['offset']=0;$state['identity']=$identity;$state['pending']='';$state['discardingLongLine']=false;$state['dropped']++;}
        }
        if($state['offset']>$stat['size']){$state['offset']=0;$state['pending']='';$state['discardingLongLine']=false;$state['identity']=$identity;$state['dropped']++;}
        $fp=@fopen($source,'rb');if(!$fp){$state['available']=false;$state['note']='Nginx日志打开失败';$state['checkedAt']=$now;self::save($s,$old,$state,[],$now);return;}
        $records=[];$bytes=0;$lines=0;
        try{
            // Anchor detects same-size truncation/replacement without retaining complete request lines.
            if(isset($state['anchor'])){$head=fread($fp,$state['anchor']['length']);if(hash('sha256',$head)!==$state['anchor']['hash']){$state['offset']=0;$state['pending']='';$state['discardingLongLine']=false;$state['dropped']++;unset($state['anchor']);}}
            if(!isset($state['anchor'])&&$stat['size']>0){rewind($fp);$head=fread($fp,min(128,$stat['size']));$state['anchor']=['length'=>strlen($head),'hash'=>hash('sha256',$head)];}
            $baseOffset=(int)$state['offset'];fseek($fp,$baseOffset);$data=fread($fp,262144);if($data===false)$data='';$bytes=strlen($data);
            $buffer=(string)($state['pending']??'');$state['pending']='';$pos=0;$length=strlen($data);
            while($pos<$length&&$lines<1000){
                if($state['discardingLongLine']){$nl=strpos($data,"\n",$pos);if($nl===false){$pos=$length;break;}$pos=$nl+1;$state['discardingLongLine']=false;$lines++;$state['dropped']++;continue;}
                $nl=strpos($data,"\n",$pos);
                if($nl===false){$piece=substr($data,$pos);if(strlen($buffer)+strlen($piece)>8192){$buffer='';$state['discardingLongLine']=true;$pos=$length;}else{$buffer.=$piece;$pos=$length;}break;}
                $line=$buffer.substr($data,$pos,$nl-$pos);$buffer='';$pos=$nl+1;$lines++;
                if(strlen($line)>8192){$state['dropped']++;continue;}$row=json_decode($line,true);$t=is_array($row)&&is_numeric($row['msec']??null)?(float)$row['msec']:null;
                if($t===null||$t<0||$t>$now+30||!is_numeric($row['request_length']??null)||!is_numeric($row['bytes_sent']??null)||!is_numeric($row['request_time']??null)||!is_numeric($row['status']??null)||min((float)$row['request_length'],(float)$row['bytes_sent'],(float)$row['request_time'])<0){$state['dropped']++;continue;}
                if($t>=$now-180)$records[]=['second'=>(int)$t,'received'=>(int)$row['request_length'],'sent'=>(int)$row['bytes_sent'],'duration'=>(float)$row['request_time']];
            }
            if(!$state['discardingLongLine'])$state['pending']=$buffer;
            // Leave unread complete lines for the next bounded batch. A partial line is kept in pending.
            $state['offset']=$baseOffset+$pos;
            $state['identity']=$identity;$state['available']=true;$state['checkedAt']=$now;$state['note']='本机Nginx已完成请求日志；包含HTTP头字节，长下载完成时计入，不等于网卡带宽。';
        }finally{fclose($fp);}
        self::save($s,$old,$state,$records,$now);
    }
    private static function save(SecurityStore $s,?array $expected,array $state,array $records,float $now):void
    {
        $s->transaction(function()use($s,$expected,$state,$records,$now){$current=$s->get('edge','cursor');if($current!==$expected)return;
            foreach($records as $r){$key=(string)$r['second'];$b=$s->get('edge_seconds',$key)??['time'=>$r['second'],'requests'=>0,'received'=>0,'sent'=>0,'duration'=>0.0];$b['requests']++;$b['received']+=$r['received'];$b['sent']+=$r['sent'];$b['duration']+=$r['duration'];$s->put('edge_seconds',$key,$b,$r['second']);}
            $s->put('edge','cursor',$state,$now);});
    }
    public static function snapshot(SecurityStore $s,float $now):array
    {
        $path=getenv('SECURITY_EDGE_LOG_PATH')?:'';$c=$s->get('edge','cursor');$available=$path!==''&&$c&&($c['available']??false)&&($c['checkedAt']??0)>=$now-10;
        $out=['available'=>(bool)$available,'note'=>$path===''?'未接入本机Nginx入口日志':($c['note']??'等待入口日志采集'),'requestsPerSecond'=>null,'receivedBytesPerSecond'=>null,'sentBytesPerSecond'=>null,'source'=>'NGINX_COMPLETED_REQUESTS','droppedSamples'=>$c['dropped']??0];
        if($available){$requests=$received=$sent=0;foreach($s->rows('edge_seconds',floor($now)-59,floor($now)+1) as $r){$requests+=$r['requests'];$received+=$r['received'];$sent+=$r['sent'];}$out['requestsPerSecond']=$requests/60;$out['receivedBytesPerSecond']=$received/60;$out['sentBytesPerSecond']=$sent/60;}elseif($path!==''&&$c&&($c['checkedAt']??0)<$now-10)$out['note']='Nginx入口采集已过期';return $out;
    }
}
