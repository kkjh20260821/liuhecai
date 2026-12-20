<?php
/** Deployment operation: updates only the policy and derived issue catalog under the root lock. */
if(($argv[1]??null)!=='--apply')throw new RuntimeException('Usage: php tools/maintenance/enable-continuous-intake.php --apply');
$root=dirname(__DIR__,2);$config=json_decode(file_get_contents($root.'/backend/runtime/local-public/private/environment.json'),true,512,JSON_THROW_ON_ERROR);
foreach($config['environment'] as $key=>$value)putenv($key.'='.$value);
require $root.'/backend/scripts/bootstrap.php';
$backupDirectory=$root.'/backend/runtime/local-public/private/continuous-intake-20261130';
if(!is_dir($backupDirectory))throw new RuntimeException('Create private backup directory with restricted ACL first');
$store=app\support\StoreFactory::create();$result=[];
$store->update(function($state)use($backupDirectory,&$result){
    $backup=$backupDirectory.'/state-before-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
    $raw=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    if(file_put_contents($backup,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('Backup failed');
    $state['intakePolicy']=['mode'=>'CONTINUOUS','markets'=>['MACAU'=>['rollover'=>'DAILY'],'HONGKONG'=>['rollover'=>'CATALOG']],'enabledAt'=>date(DATE_ATOM)];
    $next=app\support\ContinuousIntake::advance($state);
    $markets=[];foreach(app\support\IssueCatalog::MARKETS as $market){$current=app\support\IssueCatalog::current($next,$market);$markets[$market]=array_intersect_key($current,array_flip(['issueNumber','status','drawAt']));}
    $result=['backup'=>basename($backup),'backupSha256'=>hash('sha256',$raw),'policy'=>$next['intakePolicy'],'markets'=>$markets];
    return $next;
});
echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
