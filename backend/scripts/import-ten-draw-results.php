<?php
require __DIR__.'/bootstrap.php';
if(count($argv)!==3||!in_array($argv[1],['--check','--apply'],true)||!is_file($argv[2]))throw new RuntimeException('Usage: php scripts/import-ten-draw-results.php --check|--apply evidence.json');
$document=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
$store=app\support\StoreFactory::create();$before=$store->read();
[, $summary]=app\support\LotteryHistoryImport::merge($before,$document);
if($argv[1]==='--apply')$store->update(function($state)use($document,&$summary){[$state,$summary]=app\support\LotteryHistoryImport::merge($state,$document);return $state;});
echo json_encode(['applied'=>$argv[1]==='--apply','markets'=>$summary,'ordersPreserved'=>$store->read()['orders']===$before['orders'],'settlementsTriggered'=>false],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
