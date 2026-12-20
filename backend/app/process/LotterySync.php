<?php
namespace app\process;

/** Dedicated Linux process: external feed waits never block the HTTP workers. */
final class LotterySync
{
    public function onWorkerStart():void
    {
        $service=new \app\support\LotterySyncService(\app\support\StoreFactory::create());
        \Workerman\Timer::add(1,static function()use($service){try{$service->tick();}catch(\Throwable $e){error_log('Lottery sync unavailable: '.get_class($e));}});
    }
}
