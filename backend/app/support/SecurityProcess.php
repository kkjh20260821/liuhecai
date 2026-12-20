<?php
namespace app\support;

final class SecurityProcess
{
    private static ?array $owner=null;
    public static function owner():array
    {
        $pid=getmypid();if(self::$owner&&self::$owner['pid']===$pid)return self::$owner;
        return self::$owner=['uuid'=>bin2hex(random_bytes(16)),'pid'=>$pid,'host'=>hash('sha256',php_uname('n')),'start'=>self::start($pid),'createdAt'=>microtime(true)];
    }
    /** false means proven nonexistent; null means not observable. */
    private static function start(int $pid):string|false|null
    {
        if($pid<1)return null;
        if(PHP_OS_FAMILY!=='Windows'){$file='/proc/'.$pid.'/stat';if(!is_file($file))return is_dir('/proc')?false:null;$text=@file_get_contents($file);if($text===false)return null;$end=strrpos($text,')');if($end===false)return null;$fields=preg_split('/\s+/',trim(substr($text,$end+1)));return isset($fields[19])?trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id')).':'.$fields[19]:null;}
        if(!function_exists('proc_open'))return null;
        $script='$p=Get-Process -Id '.$pid.' -ErrorAction SilentlyContinue; if($null -eq $p){"DEAD"}else{try{$p.StartTime.ToUniversalTime().Ticks.ToString()}catch{"UNKNOWN"}}';
        $pipes=[];$proc=@proc_open(['powershell.exe','-NoProfile','-NonInteractive','-Command',$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true,'create_new_console'=>false]);if(!is_resource($proc))return null;fclose($pipes[0]);$out=trim(stream_get_contents($pipes[1]));fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);if($code!==0)return null;if($out==='DEAD')return false;return ctype_digit($out)?$out:null;
    }
    public static function alive(array $owner):?bool
    {
        $ours=self::owner();if(($owner['host']??null)!==$ours['host'])return null;if(($owner['uuid']??null)===$ours['uuid'])return true;
        $start=self::start((int)($owner['pid']??0));if($start===false)return false;if($start===null||!is_string($owner['start']??null))return null;return hash_equals($owner['start'],$start);
    }
}
