<?php
require __DIR__.'/bootstrap.php';
use app\support\{ClientDiagnostics,JsonStore};

$path=dirname(__DIR__).'/runtime/verification-client-diagnostics-'.bin2hex(random_bytes(5)).'.json';
$store=new JsonStore($path);$service=new ClientDiagnostics($store);$now=gmdate(DATE_ATOM);
$client=['events'=>[['traceId'=>'trace-0123456789ab','route'=>'/bet-details','page'=>'/bet-details','method'=>'GET','status'=>0,'durationMs'=>12,'outcome'=>'REQUEST_NETWORK_ERROR','at'=>$now,'timings'=>['ttfbMs'=>3]]]];
$a=$service->ingest('account-a',$client,'client');
if(($a['accepted']??0)!==1||count($a['durableTraceIds']??[])!==1)throw new RuntimeException('client event receipt failed');
$again=$service->ingest('account-a',$client,'client');
if(($again['accepted']??0)!==1)throw new RuntimeException('idempotent event receipt failed');
$stored=$store->read()['clientDiagnostics'][hash('sha256','account-a')]??[];
if(count($stored)!==1)throw new RuntimeException('duplicate client event created another record');
$image=['events'=>[['eventId'=>'event-0123456789ab','operationId'=>'operation-0123456789','instanceId'=>'instance-0123456789','stage'=>'frame','outcome'=>'SUCCESS','at'=>$now,'elapsedMs'=>12,'durationMs'=>4,'metrics'=>['frames'=>1]]]];
$b=$service->ingest('account-a',$image,'image-export');
if(($b['acceptedIds'][0]??null)!=='event-0123456789ab')throw new RuntimeException('image event receipt failed');
$denied=false;try{$service->ingest('account-a',['events'=>[['traceId'=>'bad']]],'client');}catch(InvalidArgumentException){$denied=true;}
if(!$denied)throw new RuntimeException('malformed event accepted');
$other=$service->ingest('account-b',$client,'client');
if(($other['durableTraceIds'][0]??null)!=='trace-0123456789ab')throw new RuntimeException('account isolation receipt failed');
$state=$store->read()['clientDiagnostics']??[];
if(count($state)!==2||count($state[hash('sha256','account-a')]??[])!==2||count($state[hash('sha256','account-b')]??[])!==1)throw new RuntimeException('account storage partition failed');
echo "PASS client diagnostics receipts, dedupe and validation\n";
@unlink($path);
