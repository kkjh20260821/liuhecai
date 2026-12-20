<?php
require dirname(__DIR__,2).'/backend/scripts/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickTraceService,QuickParser};
$path=dirname(__DIR__,2).'/docs/verification/entry-aliases-before-20261128.json';if(is_file($path))throw new RuntimeException('Preserve baseline');
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$rows=[];
foreach(['quick-entry-aliases-live-20261128.json','quick-entry-alias-boundaries-live-20261128.json'] as $name){$d=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$name),true,512,JSON_THROW_ON_ERROR);$issue=$d['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
 foreach($d['observations'] as $sample){try{$t=QuickTraceService::analyze($state,$person,['rawText'=>$sample['input']['rawText']])['trace'];$rows[]=['id'=>$sample['sample'],'rawText'=>$sample['input']['rawText'],'status'=>$t['parseResult']['status'],'saveable'=>$t['saveable'],'count'=>$t['executableBetCount'],'total'=>$t['executableTotal']];}catch(Throwable $e){$rows[]=['id'=>$sample['sample'],'error'=>$e->getMessage()];}}
}
file_put_contents($path,json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));echo 'baseline '.count($rows).PHP_EOL;
