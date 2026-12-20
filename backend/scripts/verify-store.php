<?php
require __DIR__.'/bootstrap.php';

if(getenv('DB_DRIVER')==='mysql'&&!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Use a dedicated *_validation database');
$temp=null;
try {
    if(getenv('DB_DRIVER')==='mysql')$store=new app\support\MySqlStore();
    else {$temp=tempnam(sys_get_temp_dir(),'dfh-state-');$store=new app\support\JsonStore($temp);}
    $before=$store->read();
    $marker=bin2hex(random_bytes(10));
    $store->update(function($s)use($marker){$s['validationMarker']=$marker;return $s;});
    if($store->read()['validationMarker']!==$marker)throw new RuntimeException('read-after-write failed');
    try {$store->update(function($s){$s['validationMarker']='lost';throw new RuntimeException('rollback');});}catch(RuntimeException $e){if($e->getMessage()!=='rollback')throw $e;}
    if($store->read()['validationMarker']!==$marker)throw new RuntimeException('rollback failed');
    $store->update(fn($s)=>$before);
    echo "PASS persisted read-after-write and failed-mutation rollback\n";
} finally {if($temp&&is_file($temp))unlink($temp);}
