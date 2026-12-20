<?php
require __DIR__.'/bootstrap.php';

if(getenv('ALLOW_DEMO_SEED')!=='true')throw new RuntimeException('Set ALLOW_DEMO_SEED=true for the demo environment');
$store=app\support\StoreFactory::create();
$store->read();
if(getenv('DB_DRIVER')==='mysql'){
    $pdo=database_connection();
    $stmt=$pdo->prepare('INSERT IGNORE INTO play_definitions (code,group_code,label,selection_kind,selection_size,supports_drag_head,single_selection) VALUES (?,?,?,?,?,?,?)');
    foreach(app\support\PlayRules::definitions() as $name=>$rule){
        $group=$rule['single']?'不中':($rule['size']===1?$name:($rule['kind']==='号码'?'连码':($rule['kind']==='生肖'?'生肖连':'尾数连')));
        $stmt->execute([$name,$group,$name,$rule['kind'],$rule['size'],(int)($rule['size']>1),(int)$rule['single']]);
    }
}
echo "Demo state ready. Existing records were preserved.\n";
