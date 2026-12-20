<?php
require __DIR__.'/bootstrap.php';
if(array_diff(array_slice($argv,1),['--once']))throw new RuntimeException('Usage: php scripts/lottery-sync-worker.php [--once]');
if(!app\support\LotterySyncService::enabled())throw new RuntimeException('Set LOTTERY_SYNC_ENABLED=true in the API and worker environments');
$service=new app\support\LotterySyncService(app\support\StoreFactory::create());
do{
    try{$service->tick();}catch(Throwable $e){fwrite(STDERR,'Lottery sync unavailable: '.get_class($e).PHP_EOL);if(in_array('--once',$argv,true))exit(1);}
    if(in_array('--once',$argv,true))break;
    sleep(1);
}while(true);
