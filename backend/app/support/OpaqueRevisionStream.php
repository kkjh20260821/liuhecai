<?php
namespace app\support;

use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\ServerSentEvents;
use Workerman\Timer;

/** Long-lived notification channel; clients reread their authorized JSON views. */
final class OpaqueRevisionStream
{
    public static function open($connection, callable $revision, callable $authorized, string $changedEvent)
    {
        $current=null;$started=$lastSent=time();
        $timer=Timer::add(1,function()use($connection,$revision,$authorized,$changedEvent,&$current,$started,&$lastSent){
            try{
                if(!$authorized()){
                    self::send($connection,['event'=>'auth-expired','data'=>'{}']);$connection->close(new Chunk(''));return;
                }
                if(time()-$started>=300){$connection->close(new Chunk(''));return;}
                $next=(string)$revision();
                if($current!==$next){
                    self::send($connection,['event'=>$current===null?'ready':$changedEvent,'id'=>$next,'data'=>json_encode(['revision'=>$next],JSON_UNESCAPED_UNICODE)]);
                    $current=$next;$lastSent=time();
                }elseif(time()-$lastSent>=15){self::send($connection,[''=>'heartbeat']);$lastSent=time();}
            }catch(\Throwable){$connection->close();}
        });
        $previousClose=$connection->onClose;
        $connection->onClose=function($connection)use($timer,$previousClose){Timer::del($timer);if($previousClose)$previousClose($connection);};
        $connection->onBufferFull=static function($connection){$connection->close();};
        return response('',200,['Content-Type'=>'text/event-stream','Transfer-Encoding'=>'chunked','Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no','X-Content-Type-Options'=>'nosniff']);
    }
    private static function send($connection,array $event):void{$connection->send(new Chunk((string)new ServerSentEvents($event)));}
}
