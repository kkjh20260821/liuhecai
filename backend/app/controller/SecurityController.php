<?php
namespace app\controller;

use app\support\AccountException;
use app\support\SecurityService;
use app\support\SecurityStore;

/** Separate controller avoids constructing/upgrading the business app_state for security reads. */
final class SecurityController
{
    private SecurityService $service;
    public function __construct(){$this->service=new SecurityService(new SecurityStore());}
    public function handle(\support\Request $request)
    {
        $method=strtoupper($request->method());$path=trim((string)(parse_url($request->uri(),PHP_URL_PATH)??''),'/');$prefix='api/admin/security-config/';$relative=str_starts_with($path,$prefix)?substr($path,strlen($prefix)):'';
        try{$data=$this->service->handle((string)$request->cookie('dfh_admin'),$method,$relative,$method==='GET'?[]:$this->input($request),$request->get());return $this->json($data);}
        catch(AccountException $e){return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());}
        catch(\InvalidArgumentException $e){return $this->json(null,422,'VALIDATION',$e->getMessage());}
        catch(\Throwable $e){error_log('Security controller unavailable: '.get_class($e));return $this->json(null,503,'SECURITY_UNAVAILABLE','安全服务暂不可用，请稍后重试');}
    }
    private function input($request):array{$data=$request->post();if(is_array($data)&&$data)return $data;$raw=$request->rawBody();$decoded=json_decode($raw?:'',true);return is_array($decoded)?$decoded:[];}
    private function json($data,int $status=200,?string $code=null,?string $message=null){$payload=['code'=>$code??0,'message'=>$message??'ok','data'=>$data];return response(json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$status,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store']);}
}
