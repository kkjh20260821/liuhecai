<?php
namespace app\support;

/** OS counters for this worker only; Windows sampling never waits in the HTTP loop. */
final class ResourceProbe
{
    private $process=null;
    private array $files=[];
    private float $started=0;
    public function tick(): ?array
    {
        if(PHP_OS_FAMILY!=='Windows')return self::linux();
        if(!is_resource($this->process)){
            $script=dirname(__DIR__,3).'/tools/windows-resource-probe.ps1';$launcher=dirname(__DIR__,3).'/tools/windows-resource-probe.vbs';$host=getenv('SystemRoot').'/System32/wscript.exe';
            if(!function_exists('proc_open')||!is_file($script)||!is_file($launcher)||!is_file($host))throw new \RuntimeException('系统资源采集组件不可用');
            $this->files=[tempnam(sys_get_temp_dir(),'dfh-res-out-'),tempnam(sys_get_temp_dir(),'dfh-res-err-')];
            if(in_array(false,$this->files,true))throw new \RuntimeException('系统资源临时目录不可用');
            // PHP 8.1 CLI ignores create_no_window. The GUI host creates PowerShell hidden from launch.
            $pipes=[];$this->process=proc_open([$host,'//B','//NoLogo',$launcher,$script,(string)getmypid(),$this->files[0],$this->files[1]],
                [0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,null,null,['bypass_shell'=>true]);
            if(!is_resource($this->process))throw new \RuntimeException('系统资源采集启动失败');$this->started=microtime(true);return null;
        }
        clearstatcache();$status=proc_get_status($this->process);
        if(filesize($this->files[0])>16000||filesize($this->files[1])>16000||microtime(true)-$this->started>10){$this->stop();throw new \RuntimeException('系统资源采集超时或输出异常');}
        if($status['running'])return null;
        $output=file_get_contents($this->files[0]);$code=$status['exitcode'];$this->stop(false);
        if($code!==0)throw new \RuntimeException('系统资源采集失败');
        $row=json_decode(ltrim($output,"\xEF\xBB\xBF \r\n"),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($row)||($row['targetPid']??null)!==getmypid()||($row['platform']??null)!=='Windows')throw new \RuntimeException('系统资源采集身份无效');
        return $row;
    }
    public static function linux(): array
    {
        $cpu=@file_get_contents('/proc/stat');$memory=@file_get_contents('/proc/meminfo');$status=@file_get_contents('/proc/self/status');
        if($cpu===false||$memory===false||$status===false)throw new \RuntimeException('当前平台没有可用的系统资源采集接口');
        if(!preg_match('/^cpu\s+(.+)$/m',$cpu,$match))throw new \RuntimeException('系统CPU计数不可用');
        $ticks=array_map('floatval',preg_split('/\s+/',trim($match[1])));$usage=getrusage();$mem=[];
        preg_match_all('/^(MemTotal|MemAvailable):\s+(\d+) kB$/m',$memory,$matches,PREG_SET_ORDER);foreach($matches as $m)$mem[$m[1]]=(float)$m[2]*1024;
        preg_match('/^Threads:\s+(\d+)$/m',$status,$threads);preg_match('/^VmRSS:\s+(\d+) kB$/m',$status,$rss);
        return ['platform'=>'Linux','targetPid'=>getmypid(),'observedAt'=>microtime(true),'processors'=>preg_match_all('/^cpu\d+\s/m',$cpu),
            'systemTotal'=>array_sum(array_slice($ticks,0,8)),'systemIdle'=>($ticks[3]??0)+($ticks[4]??0),
            'memoryTotal'=>$mem['MemTotal']??null,'memoryFree'=>$mem['MemAvailable']??null,
            'processSeconds'=>($usage['ru_utime.tv_sec']??0)+($usage['ru_stime.tv_sec']??0)+(($usage['ru_utime.tv_usec']??0)+($usage['ru_stime.tv_usec']??0))/1e6,
            'threads'=>isset($threads[1])?(int)$threads[1]:null,'residentBytes'=>isset($rss[1])?(float)$rss[1]*1024:null];
    }
    public function stop(bool $terminate=true):void
    {
        if(is_resource($this->process)){if($terminate)proc_terminate($this->process);proc_close($this->process);}$this->process=null;
        foreach($this->files as $file)if(is_string($file)&&is_file($file))@unlink($file);$this->files=[];
    }
    public function __destruct(){$this->stop();}
}
