<?php

namespace app\support;

use Webman\Bootstrap as WebmanBootstrap;

/** Application bootstrap hook kept intentionally small for long-running workers. */
final class Bootstrap implements WebmanBootstrap
{
    public static function start(?\Workerman\Worker $worker): void
    {
        date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Shanghai');
        if($worker!==null && getenv('BACKGROUND_WORKERS_EXTERNAL')==='true')return;
        if($worker!==null && getenv('DOCUMENT_STATISTICS_WORKER_ENABLED')!=='false'){
            $documents=new CurrentDocumentStatistics(StoreFactory::create());
            \Workerman\Timer::add(0.5,static function()use($documents){try{$documents->tick();}catch(\Throwable $e){error_log('Current document statistics worker: '.get_class($e));}});
        }
        if($worker!==null && getenv('DELETION_WORKER_ENABLED')!=='false'){
            $deletions=new IssueDeletionService(StoreFactory::create());
            \Workerman\Timer::add(0.5,static function()use($deletions){try{$deletions->tick();}catch(\Throwable $e){error_log('Issue deletion worker: '.get_class($e));}});
        }
        if($worker!==null && getenv('SETTLEMENT_WORKER_ENABLED')!=='false'){
            $settlement=new IssueSettlementService(StoreFactory::create());
            \Workerman\Timer::add(0.5,static function()use($settlement){try{$settlement->tick();}catch(\Throwable $e){error_log('Settlement worker: '.get_class($e));}});
        }
        if($worker!==null && getenv('SECURITY_WORKER_ENABLED')!=='false'){
            $security=null;
            \Workerman\Timer::add(1,static function()use(&$security){
                try{$security??=new SecurityService(new SecurityStore());$security->tick();}
                catch(\Throwable $e){error_log('Security collector unavailable: '.get_class($e));}
            });
        }
        if($worker!==null && getenv('REGRESSION_WORKER_ENABLED')!=='false'){
            $regression=new AdminRegressionService(StoreFactory::create());
            \Workerman\Timer::add(0.5, static function()use($regression){
                try{$regression->tick();}catch(\Throwable $e){error_log('Regression worker: '.$e->getMessage());}
            });
        }
        if($worker!==null && getenv('QUICK_WORKER_ENABLED')!=='false'){
            $root=StoreFactory::create();
            $service=new AccountWorker($root);
            $wechat=new WechatAutoSubmitWorker($root);
            \Workerman\Timer::add(0.5, static function()use($service,$wechat){
                try{$service->tick();$wechat->tick();}catch(\Throwable $e){error_log('Quick task worker: '.get_class($e));}
            });
        }
        if($worker!==null && getenv('IMAGE_OCR_WORKER_ENABLED')!=='false'){
            $images=new ImageOcrWorker(StoreFactory::create());
            \Workerman\Timer::add(0.5,static function()use($images){
                try{$images->tick();}catch(\Throwable $e){error_log('Image OCR worker unavailable: '.get_class($e));}
            });
        }
    }
}
