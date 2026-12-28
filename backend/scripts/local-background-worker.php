<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use app\support\{StoreFactory,CurrentDocumentStatistics,IssueDeletionService,IssueSettlementService,AdminRegressionService,AccountWorker,ImageOcrWorker,WechatAutoSubmitWorker,JsonRetentionService,SecurityService,SecurityStore};
$kind=$argv[1]??'';
$once=($argv[2]??'')==='--once';
if(!in_array($kind,['business','monitor'],true)||($argc>2&&!$once))throw new RuntimeException('Usage: php scripts/local-background-worker.php business|monitor [--once]');
date_default_timezone_set(getenv('APP_TIMEZONE')?:'Asia/Shanghai');
$root=$kind==='business'?StoreFactory::create():null;
$stop=getenv('DFH_BACKGROUND_STOP_PATH')?:dirname(__DIR__).'/runtime/local-public/stop.request';
$enabled=static fn(string $flag):bool=>getenv($flag)!=='false';
$tasks=[];
if($kind==='business'){
    if($enabled('QUICK_WORKER_ENABLED'))$tasks[] = new AccountWorker($root);
    $tasks[] = new WechatAutoSubmitWorker($root);
    if($enabled('DOCUMENT_STATISTICS_WORKER_ENABLED'))$tasks[] = new CurrentDocumentStatistics($root);
    if($enabled('DELETION_WORKER_ENABLED'))$tasks[] = new IssueDeletionService($root);
    if($enabled('SETTLEMENT_WORKER_ENABLED'))$tasks[] = new IssueSettlementService($root);
    if($enabled('REGRESSION_WORKER_ENABLED'))$tasks[] = new AdminRegressionService($root);
    if($enabled('IMAGE_OCR_WORKER_ENABLED'))$tasks[] = new ImageOcrWorker($root);
    $tasks[] = new JsonRetentionService($root);
}elseif($enabled('SECURITY_WORKER_ENABLED'))$tasks[] = new SecurityService(new SecurityStore());
while(!is_file($stop)){
    foreach($tasks as $task){
        try{$task->tick();}
        catch(Throwable $error){if($once)throw $error;error_log('Background '.$kind.' worker '.get_class($task).': '.get_class($error));}
        if(is_file($stop))break;
    }
    if($once)break;
    $sleep=$kind==='business'?500000:1000000;
    if(!is_file($stop))usleep($sleep);
}
