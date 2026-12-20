<?php
namespace app\middleware;

use app\support\SecurityIdentity;
use app\support\SecurityService;
use app\support\SecurityStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

final class SecurityMiddleware implements MiddlewareInterface
{
    private ?SecurityService $service=null;
    private array $pending=[];
    private int $pendingDropped=0;
    public function process(Request $request,callable $handler):Response
    {
        $start=hrtime(true);$ctx=null;
        try{
            $this->service??=new SecurityService(new SecurityStore());
            foreach($this->pending as $id=>$item){try{$this->service->finish($id,$item[0],$item[1]);unset($this->pending[$id]);}catch(\Throwable){break;}}
            if($this->pendingDropped>0){try{$this->service->recordDropped($this->pendingDropped);$this->pendingDropped=0;}catch(\Throwable){}}
            $ctx=SecurityIdentity::context($request);$request->securityClientIp=$ctx['ip'];$decision=$this->service->admit($ctx);
            if(!$decision['allowed'])return new Response(429,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store','Retry-After'=>(string)$decision['retryAfter']],json_encode(['data'=>null,'code'=>'SECURITY_RATE_LIMITED','message'=>'请求过于频繁，请稍后重试'],JSON_UNESCAPED_UNICODE));
        }catch(\Throwable $e){
            // A failed admission is not a valid rate-limit decision. No handler runs without a committed lease.
            error_log('Security admission unavailable: '.get_class($e));
            return new Response(503,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store','Retry-After'=>'1'],json_encode(['data'=>null,'code'=>'SECURITY_UNAVAILABLE','message'=>'安全服务暂不可用，请稍后重试'],JSON_UNESCAPED_UNICODE));
        }
        $finished=false;$finish=function(int $status)use(&$finished,$ctx,$start):void{
            if($finished)return;$finished=true;$duration=(hrtime(true)-$start)/1e6;
            try{$this->service->finish($ctx['requestId'],$status,$duration);}catch(\Throwable $e){if(count($this->pending)<1000)$this->pending[$ctx['requestId']]=[$status,$duration];else $this->pendingDropped++;error_log('Security completion pending: '.get_class($e));}
        };
        try{$response=$handler($request);}catch(\Throwable $e){$finish(500);throw $e;}
        $type=(string)$response->getHeader('Content-Type');
        if(str_starts_with(strtolower($type),'text/event-stream')&&$request->connection){
            $connection=$request->connection;$previous=$connection->onClose;$status=$response->getStatusCode();
            $connection->onClose=static function($connection)use($previous,$finish,$status){try{if($previous)$previous($connection);}finally{$finish($status);}};
        }else $finish($response->getStatusCode());
        return $response;
    }
}
