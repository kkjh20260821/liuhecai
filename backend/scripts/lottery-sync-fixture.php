<?php
/** Synthetic feed and administrator setup for isolated JSON/MySQL verification only. */
function lottery_sync_fixture(array $state,int $now):array
{
    $state['adminSessions']['sync-root']=['login'=>'sync-root@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];
    $state['adminSessions']['sync-reader']=['login'=>'sync-reader@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];
    return $state;
}
function lottery_sync_payload(string $market='MACAU'):string
{
    return json_encode(['lotteryCode'=>$market,'drawnIssueNumber'=>$market==='MACAU'?'2026329':'2026124','drawDate'=>$market==='MACAU'?'2026-11-25':'2026-11-24',
        'numbers'=>[1,2,3,4,5,6,7],'nextIssueNumber'=>$market==='MACAU'?'2026330':'2026125','nextDrawDate'=>$market==='MACAU'?'2026-11-26':'2026-11-28'],JSON_THROW_ON_ERROR);
}
function lottery_sync_source(app\support\JsonStore $store,string $name='Main',int $priority=10,string $market='MACAU',string $suffix='main'):array
{
    return (new app\support\AdminLotterySources($store))->save('sync-root',$market,null,['name'=>$name,'endpoint'=>'https://181649.com/'.$suffix,'format'=>'STANDARD_JSON','priority'=>$priority,'enabled'=>true,'revision'=>0,'requestId'=>'sync-source-'.$market.'-'.$suffix],'192.0.2.1');
}
function lottery_sync_mode(app\support\JsonStore $store,bool $enabled,int $now,string $market='MACAU',string $request='mode'):array
{
    $service=new app\support\AdminLotteryService($store,fn()=>$now);$s=$service->settings('sync-root',$market);
    return $service->handle('sync-root','PUT','settings/'.$market,['autoMode'=>$enabled,'openTime'=>$s['openTime'],'drawTime'=>$s['drawTime'],'expectedRevision'=>$s['revision'],'requestId'=>'sync-mode-'.$request],[],'192.0.2.1');
}
