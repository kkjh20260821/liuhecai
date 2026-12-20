<?php
require __DIR__.'/bootstrap.php';
use app\support\ReferenceSettlementCalculator;
try{
    $path=$argv[1]??null;if(!$path||!is_file($path))throw new InvalidArgumentException('Usage: php backend/scripts/calculate-reference-settlement.php <absolute-input.json>');
    $input=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    echo json_encode(ReferenceSettlementCalculator::calculate($input['order'],$input['draw'],$input['policy']),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
