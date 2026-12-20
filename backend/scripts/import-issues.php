<?php
require __DIR__.'/bootstrap.php';

if(!isset($argv[1])||!is_file($argv[1])){
    fwrite(STDERR,"Usage: php scripts/import-issues.php /absolute/path/issues.json\n");exit(1);
}
$catalog=app\support\IssueCatalog::validate(json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR));
app\support\StoreFactory::create()->update(function(array $state)use($catalog){
    $state['issueCatalog']=$catalog;
    $state['auditEvents'][]=['action'=>'ISSUES_IMPORTED','source'=>$catalog['source'],'createdAt'=>date(DATE_ATOM)];
    return $state;
});
echo "Imported validated issue catalog; existing orders preserved.\n";
