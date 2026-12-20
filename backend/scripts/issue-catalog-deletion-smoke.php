<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/issue-deletion-fixture.php';
use app\support\{JsonStore,IssueDeletionService,IssueCatalog,AdminLotteryService,AccountException,QuickParser,AccountStore};
$path=sys_get_temp_dir().'/dfh-catalog-delete-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$clock=fn()=>strtotime('2026-11-28T12:00:00+08:00');$count=0;
function cdcheck(bool $value,string $message):void{global $count;if(!$value)throw new RuntimeException('FAIL '.$message);$count++;echo 'PASS '.$message.PHP_EOL;}
try{
 $store->update(function($s){$s=issue_deletion_fixture($s);$s['issueCatalog']['markets']['MACAU']['current']='2026801';return $s;});$before=$store->read();$service=new IssueDeletionService($store,$clock,2);$task=$service->submit('root','MACAU','2026801','catalog-deletion-request-0001');
 for($i=0;$i<100;$i++){$service->tick();$tasks=$service->listing('root','MACAU');if($tasks[0]['status']==='COMPLETED')break;}
 $state=$store->read();$present=in_array('2026801',array_column($state['issueCatalog']['markets']['MACAU']['items'],'issueNumber'),true);
 $report=['kind'=>'Actual isolated JSON worker completion and activity catalog read','status'=>$tasks[0]['status'],'issueStillActive'=>$present,'current'=>$state['issueCatalog']['markets']['MACAU']['current'],'businessOrders'=>count($state['orders'])];
 if(getenv('DFH_CATALOG_DELETION_BASELINE')==='true'){cdcheck($tasks[0]['status']==='COMPLETED'&&$present,'baseline proves completed task still exposes deleted issue/draw');echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;exit;}
 cdcheck($tasks[0]['status']==='COMPLETED'&&!$present,'completion removes active issue and its draw');
 cdcheck($state['issueCatalog']['markets']['MACAU']['current']===null,'deleting current does not promote a historical issue');
 cdcheck($state['issueCatalog']['markets']['HONGKONG']===$before['issueCatalog']['markets']['HONGKONG'],'other market directory and draw stay intact');
 cdcheck($state['walletBalances']===$before['walletBalances']&&$state['accounts']===$before['accounts'],'actual nonzero wallets and account identities stay intact');
 cdcheck($service->submit('root','MACAU','2026801','catalog-deletion-request-0001')['id']===$task['id'],'late original idempotency key reads completed task after catalog removal');
 cdcheck($service->summary('root','MACAU','2026801')['orderCount']===0,'completed scope summary remains readable');
 $admin=new AdminLotteryService($store,$clock);$current=$admin->current('root','MACAU');cdcheck($current['issueNumber']===null&&$current['status']===null,'admin current explicitly reports unconfigured state');
 cdcheck(!in_array('2026801',array_column($admin->listing('root','MACAU',[])['items'],'issueNumber'),true),'admin list no longer publishes cleared issue/draw');
 cdcheck(IssueCatalog::context(AccountStore::snapshot($state,'demo-account'),'MACAU')['current']===null,'business context clears current without a fabricated replacement');
 try{IssueCatalog::current($state,'MACAU');throw new RuntimeException('unexpected current');}catch(AccountException $e){cdcheck($e->errorCode==='ISSUE_NOT_CONFIGURED'&&$e->getCode()===409,'admission rejects unconfigured market');}
 cdcheck(IssueCatalog::current($state,'HONGKONG')['issueNumber']===IssueCatalog::current($before,'HONGKONG')['issueNumber'],'other market admission retains exact issue');
 cdcheck(isset($state['issueDeletionJobs'][$task['id']]['catalogSnapshot']['row'])&&!isset($tasks[0]['catalogSnapshot']),'private original draw retained only in deletion audit');
 $protected=$store->read();try{$store->update(function($s)use($before){$s['issueCatalog']=$before['issueCatalog'];return $s;});throw new RuntimeException('restored cleared catalog');}catch(AccountException $e){cdcheck($e->errorCode==='ISSUE_DATA_DELETED'&&$store->read()===$protected,'import-style original catalog replay cannot restore cleared issue');}
 $sync=new app\support\LotterySyncService($store,null,$clock);$apply=new ReflectionMethod($sync,'apply');try{$apply->invoke($sync,$state,'MACAU',['id'=>'fixture','revision'=>1],['drawnIssueNumber'=>'2026801','issueNumber'=>'2026802','drawDate'=>'2026-11-27','nextDrawDate'=>'2026-11-28','winningNumbers'=>[]]);throw new RuntimeException('feed restored deleted draw');}catch(AccountException $e){cdcheck($e->errorCode==='ISSUE_DATA_DELETED','external sync checks deletion fence before applying old draw');}
 $settings=$admin->settings('root','MACAU');$next=$admin->next('root','MACAU');cdcheck($next['currentIssueNumber']===null,'explicit opening preparation supports no-current state');
 $request=['issueNumber'=>'2026888','drawAt'=>'2026-11-30T21:30:00+08:00','expectedCurrentIssue'=>null,'expectedRevision'=>$settings['revision'],'requestId'=>'new-after-catalog-delete-0001'];
 $admin->handle('root','POST','next-opening',$request,['lotteryCode'=>'MACAU'],'127.0.0.1');$restored=$store->read();cdcheck($restored['issueCatalog']['markets']['MACAU']['current']==='2026888','explicit new issue restores configured pointer');
 cdcheck(app\support\IssueSchedule::project($restored,'MACAU',$clock())['current']===null,'future opening with no valid predecessor does not select a historical issue');
 $oldInput=['expectedRevision'=>0,'requestId'=>'old-current-replay-0001'];try{$admin->handle('root','PUT','issues/2026801/current',$oldInput,['lotteryCode'=>'MACAU'],'127.0.0.1');throw new RuntimeException('old current restored');}catch(AccountException $e){cdcheck($e->errorCode==='ISSUE_DATA_DELETED','deleted current assignment cannot be replayed');}
 try{$admin->handle('root','POST','next-opening',['issueNumber'=>'2026801','drawAt'=>'2026-12-01T21:30:00+08:00','expectedCurrentIssue'=>'2026888','expectedRevision'=>$admin->settings('root','MACAU')['revision']],['lotteryCode'=>'MACAU'],'127.0.0.1');throw new RuntimeException('resurrected');}catch(AccountException $e){cdcheck($e->errorCode==='ISSUE_DATA_DELETED','cannot reopen removed issue');}
 echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
}finally{foreach([$path,$path.'.security'] as $file)if(is_file($file))unlink($file);}
echo 'PASSED '.$count.' catalog deletion assertions'.PHP_EOL;
