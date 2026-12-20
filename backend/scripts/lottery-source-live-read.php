<?php
require __DIR__.'/bootstrap.php';
use app\support\{LotterySourceReader,JsonStore};
$state=JsonStore::seed();$out=['capturedAt'=>gmdate(DATE_ATOM),'scope'=>'Two fixed public provider GETs through production PHP cURL/normalizer; no configured source or business writes','results'=>[]];
foreach(['MACAU'=>2,'HONGKONG'=>1] as $market=>$kind){
    $url='https://181649.com/49api/lottery-last?lotteryType='.$kind;
    try{$body=LotterySourceReader::fetch($url);$snapshot=LotterySourceReader::parse($body,'UNITE49',$market,$state);$out['results'][]=['url'=>$url,'ok'=>true,'responseSha256'=>hash('sha256',$body),'snapshot'=>$snapshot];}
    catch(Throwable $e){$out['results'][]=['url'=>$url,'ok'=>false,'error'=>$e->getMessage()];}
}
file_put_contents(dirname(__DIR__,2).'/docs/evidence/lottery-source-php-transport.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");
foreach($out['results'] as $row)echo json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
if(array_filter($out['results'],fn($row)=>!$row['ok']))exit(1);
