<?php
require dirname(__DIR__,2).'/backend/scripts/bootstrap.php';
use app\support\{JsonStore,PlayConfig,QuickTraceService};
$state=JsonStore::seed();$person=$state['salespersons'][0];$person['playConfigs']=PlayConfig::defaults();unset($person['configs']);$rows=[];
foreach(['quick-interpretations-live-20261128.json','quick-interpretation-edits-live-20261128.json'] as $name){
 $source=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/'.$name),true,512,JSON_THROW_ON_ERROR);$issue=$source['issue']['result']['data']['issueNumber'];$state['issueCatalog']['markets']['MACAU']=['current'=>$issue,'items'=>[['issueNumber'=>$issue,'status'=>'OPEN']]];
 foreach($source['observations'] as $sample){try{$trace=QuickTraceService::analyze($state,$person,$sample['input'])['trace'];$rows[]=['id'=>$sample['sample'],'raw'=>$sample['input']['rawText'],'status'=>$trace['parseResult']['status'],'interpretations'=>$trace['parseResult']['interpretations'],'complete'=>$trace['parseResult']['interpretationSearchComplete'],'blocks'=>$trace['parseResult']['unresolvedBlocks'],'tokens'=>$trace['parseResult']['tokens']];}catch(Throwable $e){$rows[]=['id'=>$sample['sample'],'error'=>$e->getMessage()];}}
}
$name=$argv[1]??'interpretation-baseline-20261128.json';if(!preg_match('/^interpretation-[a-z-]+-20261128\.json$/D',$name))throw new RuntimeException('Explicit verification report name required');
$output=dirname(__DIR__,2).'/docs/verification/'.$name;if(is_file($output))throw new RuntimeException('Preserve existing report: '.$name);
file_put_contents($output,json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
echo json_encode(['cases'=>count($rows),'nonempty'=>count(array_filter($rows,fn($r)=>!empty($r['interpretations'])))],JSON_THROW_ON_ERROR).PHP_EOL;
