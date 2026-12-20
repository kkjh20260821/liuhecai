<?php
require __DIR__.'/bootstrap.php';

// Verify the account-device endpoint uses the source's array DTO shape.
$path=dirname(__DIR__).'/runtime/verification-device-shape-'.bin2hex(random_bytes(5)).'.json';
putenv('DEMO_LOGIN=demo@example.test');putenv('DEMO_PASSWORD=ChangeMe_12345');
$store=new app\support\JsonStore($path);
$gate='shape-gate';
$store->update(function(array $state)use($gate){$state['gateSessions']['sha256:'.hash('sha256',$gate)]=time()+600;return $state;});
$auth=new app\support\AuthService($store);
$login=$auth->login(['username'=>'demo@example.test','password'=>'ChangeMe_12345'],$gate,'','127.0.0.1','shape-smoke');
if(($login['status']??0)!==200||!is_string($login['data']['token']??null))throw new RuntimeException('login fixture failed');
$devices=$auth->devices($login['data']['token']);
if(($devices['status']??0)!==200||!is_array($devices['data']??null)||!array_is_list($devices['data']))throw new RuntimeException('device DTO is not a source-shaped array');
echo 'PASS source-shaped device array; count='.count($devices['data']).PHP_EOL;
@unlink($path);@unlink($path.'.security');
