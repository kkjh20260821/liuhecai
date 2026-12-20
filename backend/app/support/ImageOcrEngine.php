<?php
namespace app\support;

/** A real OCR subprocess, polled without blocking the Webman event loop. */
final class ImageOcrEngine
{
    private $process=null;
    private array $files=[];
    private string $output='';
    private string $errors='';
    private float $started=0;

    public static function configured(): bool
    { return getenv('IMAGE_OCR_ENGINE')==='windows'&&PHP_OS_FAMILY==='Windows'; }

    public function start(string $path): void
    {
        if(!self::configured())throw new QuickParseException('OCR引擎未配置','OCR_UNAVAILABLE',503);
        $script=dirname(__DIR__,3).'/tools/windows-image-ocr.ps1';
        $powershell=getenv('SystemRoot').'/System32/WindowsPowerShell/v1.0/powershell.exe';
        if(!is_file($script)||!is_file($powershell)||!is_file($path))throw new \RuntimeException('OCR运行文件不可用');
        $language=getenv('IMAGE_OCR_LANGUAGE')?:'zh-Hans-CN';
        if(!preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{2,8}){0,3}$/D',$language))throw new \RuntimeException('OCR语言配置无效');
        $this->files=[tempnam(sys_get_temp_dir(),'dfh-ocr-out-'),tempnam(sys_get_temp_dir(),'dfh-ocr-err-')];
        if(in_array(false,$this->files,true))throw new \RuntimeException('OCR临时目录不可用');
        $pipes=[];
        $this->process=proc_open([$powershell,'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',$script,'-ImagePath',$path,'-Language',$language],
            [0=>['pipe','r'],1=>['file',$this->files[0],'w'],2=>['file',$this->files[1],'w']],$pipes,null,null,['bypass_shell'=>true,'create_no_window'=>true]);
        if(!is_resource($this->process))throw new \RuntimeException('OCR进程启动失败');
        fclose($pipes[0]);
        $this->started=microtime(true);
    }

    public function poll(): ?array
    {
        if(!is_resource($this->process))throw new \RuntimeException('OCR进程未启动');
        clearstatcache();
        if(filesize($this->files[0])>256000||filesize($this->files[1])>64000){$this->stop();throw new \RuntimeException('OCR输出超出限制');}
        $status=proc_get_status($this->process);
        if($status['running']){
            if(microtime(true)-$this->started>30){$this->stop();throw new \RuntimeException('OCR识别超时');}
            return null;
        }
        $this->output=file_get_contents($this->files[0]);$this->errors=file_get_contents($this->files[1]);
        $exit=$status['exitcode'];$this->stop(false);
        if($exit!==0)throw new \RuntimeException('OCR引擎处理失败，请核对图片或语言组件');
        $result=json_decode(ltrim($this->output,"\xEF\xBB\xBF \r\n\t"),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($result)||($result['engine']??null)!=='windows'||!is_string($result['text']??null)||!mb_check_encoding($result['text'],'UTF-8')||mb_strlen($result['text'])>20000)
            throw new \RuntimeException('OCR结果格式无效');
        return $result;
    }

    public function stop(bool $terminate=true): void
    {
        if(is_resource($this->process)){if($terminate)proc_terminate($this->process);proc_close($this->process);}
        $this->process=null;foreach($this->files as $file)if(is_string($file)&&is_file($file))@unlink($file);$this->files=[];
    }
    public function __destruct(){ $this->stop(); }
}
