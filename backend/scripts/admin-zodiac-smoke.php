<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AdminZodiacService,ZodiacConfig,AccountException,QuickParseException,AccountStore,AccountDirectory,QuickParser,QuickTraceService,QuickTaskService,IssueCatalog,IssueReadService,DataCenterService,OrderLedger,OrderDisplayProjection,AdminAuditLog};
$path=dirname(__DIR__).'/runtime/zodiac-smoke-'.bin2hex(random_bytes(6)).'.json';$count=0;
function zcheck(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
function zreject(callable $run,int $status,string $label):void{try{$run();}catch(InvalidArgumentException $e){zcheck($status===422,$label);return;}catch(AccountException|QuickParseException $e){zcheck($e->getCode()===$status,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
try{
 $store=new JsonStore($path);$service=new AdminZodiacService($store);
 $store->update(function($s){$s['adminSessions']['zsuper']=['login'=>'zodiac@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];$s['adminSessions']['zordinary']=['login'=>'ordinary@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];return $s;});
 $baseline=$store->read();$owner=AccountDirectory::primary($baseline)['id'];$year=(int)substr(IssueCatalog::current($baseline,'MACAU')['issueNumber'],0,4);
 zreject(fn()=>$service->read('missing',$year),401,'anonymous read denied');zreject(fn()=>$service->save('zordinary',$year,['yearZodiac'=>'龙'],'192.0.2.1'),403,'ordinary admin cannot change global mapping');
 $config=$service->read('zsuper',$year);zcheck(!$config['persisted']&&$config['revision']===0,'unsaved mapping is explicit');
 foreach([1800,2200,'2026.0',[],null] as $bad)zreject(fn()=>$service->read('zsuper',$bad),422,'invalid year rejected');
 foreach([['yearZodiac'=>'猫'],['yearZodiac'=>[]],['yearZodiac'=>'马','expectedRevision'=>null],['yearZodiac'=>'马','extra'=>true]] as $bad)zreject(fn()=>$service->save('zsuper',$year,$bad,'192.0.2.1'),422,'invalid configuration rejected');
 zcheck($store->read()===$baseline,'rejected writes preserve complete state');
 $captured=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/evidence/admin-zodiac-offline-replay.json'),true);
 foreach($captured['selectionPreviews'] as $expected)zcheck(ZodiacConfig::groups($expected['yearZodiac'])===$expected['groups'],'mapping agrees with rendered source '.$expected['yearZodiac']);
 $person=$baseline['salespersons'][0];$input=['rawText'=>'马各100','fallbackLotteryCode'=>'MACAU','salespersonId'=>$person['id']];
 $old=QuickParser::parse($baseline,$person,$input);$oldView=(new DataCenterService($store))->snapshot($owner,[]);
 $tasks=new QuickTaskService($store);$taskInput=$input+['taskId'=>'zodiac-old-task','sourceIssueNumber'=>IssueCatalog::current($baseline,'MACAU')['issueNumber'],'previewCheck'=>$old['preview']['previewCheck']];$tasks->enqueue($owner,$taskInput);
 $saved=$service->save('zsuper',$year,['yearZodiac'=>'龙','expectedRevision'=>0],'192.0.2.1');
 zcheck($saved['revision']===1&&$saved['persisted']&&$saved['yearZodiac']==='龙','valid mapping committed');
 zcheck((new AdminZodiacService(new JsonStore($path)))->read('zsuper',$year)===$saved,'fresh service reads persisted mapping');
 zreject(fn()=>$service->save('zsuper',$year,['yearZodiac'=>'虎','expectedRevision'=>0],'192.0.2.1'),409,'stale writer cannot overwrite mapping');
 $before=$store->read();$same=$service->save('zsuper',$year,['yearZodiac'=>'龙','expectedRevision'=>1],'192.0.2.1');zcheck($same===$saved&&$before===$store->read(),'saving same mapping creates no extra revision or audit');
 $state=$store->read();$business=AccountStore::snapshot($state,$owner);zcheck($business['zodiacConfigs']===$state['zodiacConfigs'],'business account projection receives global configuration');
 $businessStore=new AccountStore($store,$owner);$businessStore->update(function($s){$s['zodiacConfigs']=[];return $s;});zcheck($store->read()['zodiacConfigs']===$state['zodiacConfigs'],'business mutations cannot overwrite global configuration');
 $fresh=QuickParser::parse($business,$person,$input);zcheck($fresh['preview']['numbers']===[11,23,35,47]&&$fresh['preview']['previewCheck']!==$old['preview']['previewCheck'],'new parse expands horse under dragon year');
 $selector=QuickParser::selectorNumbers('马',$taskInput['sourceIssueNumber'],$business);zcheck($selector===$fresh['preview']['numbers'],'trace selectors and parser use same mapping');
 $conditions=ZodiacConfig::conditions($state,$year);$horse=array_values(array_filter($conditions['items'],fn($r)=>$r['key']==='马'))[0];zcheck($horse['numbers']===$selector,'quick condition API uses same mapping');
 $domestic=array_values(array_filter($conditions['items'],fn($r)=>$r['key']==='家禽'))[0];zcheck(count($domestic['numbers'])===count(array_unique($domestic['numbers']))&&$domestic['numbers']!==array_values(array_filter(ZodiacConfig::conditions($baseline,$year)['items'],fn($r)=>$r['key']==='家禽'))[0]['numbers'],'observed zodiac category groups rotate together');
 $numeric=['rawText'=>'01各100','fallbackLotteryCode'=>'MACAU'];zcheck(QuickParser::parse($state,$person,$numeric)['preview']['previewCheck']!==QuickParser::parse($baseline,$person,$numeric)['preview']['previewCheck'],'configuration invalidates even unchanged numeric preview checks');
 $animal=QuickParser::parse($business,$person,['rawText'=>'平特肖 龙各10 马各10']);zcheck(array_column($animal['groups'][0]['items'],'variantCode')===['B','A'],'configured year zodiac selects B odds while other zodiac uses A');
 $newTrace=QuickTraceService::analyze($business,$person,['rawText'=>'一肖 马 各100'])['trace'];zcheck(array_column($newTrace['parseResult']['clauses'][0]['expandedNumbers'],'number')===[11,23,35,47],'full trace expands explicit zodiac selectors with the configured mapping');
 $tasks->tick();$tasks->tick();zcheck($tasks->detail($owner,'zodiac-old-task')['errorCode']==='QUICK_PREVIEW_CHANGED'&&$store->read()['orders']===$baseline['orders'],'queued old preview fails without recording orders');
 $newTask=$input+['taskId'=>'zodiac-new-task','sourceIssueNumber'=>$taskInput['sourceIssueNumber'],'previewCheck'=>$fresh['preview']['previewCheck']];$tasks->enqueue($owner,$newTask);$tasks->tick();$tasks->tick();$tasks->tick();
 zcheck($tasks->detail($owner,'zodiac-new-task')['status']==='SUCCESS','fresh mapped preview records successfully');
 $orders=$store->read()['orders'];$order=$orders[array_key_last($orders)];$historicalItems=OrderLedger::items($order);$historicalDisplay=OrderDisplayProjection::order($order);
 $review=new app\support\OrderReviewService($store);$oldTrace=$review->trace($owner,['orderId'=>$order['id'],'rawText'=>'马各100']);
 zcheck($order['configSnapshot']['zodiacConfig']['yearZodiac']==='龙'&&array_column($order['items'],'number')===[11,23,35,47],'persisted order stores resolved numbers and annual snapshot');
 $service->save('zsuper',$year,['yearZodiac'=>'虎','expectedRevision'=>1],'192.0.2.1');
 zcheck($store->read()['orders']===$orders&&OrderLedger::items($order)===$historicalItems&&OrderDisplayProjection::order($order)===$historicalDisplay,'later mapping change preserves historical order and prices');
 zreject(fn()=>$review->save($owner,$order['id'],'save-modification',['rawText'=>'马各100','traceCheck'=>$oldTrace['traceCheck'],'requestId'=>'zodiac-stale-review']),409,'old source modification check cannot overwrite an order after mapping changes');
 $legacy=$input+['taskId'=>'zodiac-legacy-task','sourceIssueNumber'=>$taskInput['sourceIssueNumber']];$tasks->enqueue($owner,$legacy);
 $store->update(function($s){foreach($s['quickTasks'] as &$task)if($task['taskId']==='zodiac-legacy-task')unset($task['zodiacVersions']);unset($task);return $s;});$tasks->tick();$tasks->tick();
 zcheck($tasks->detail($owner,'zodiac-legacy-task')['errorCode']==='QUICK_PREVIEW_CHANGED','legacy unversioned tasks fail closed once an annual mapping is configured');
 $view=(new DataCenterService($store))->snapshot($owner,[]);$one=array_values(array_filter($view['rows'],fn($r)=>$r['number']===1))[0];zcheck($one['zodiac']==='虎','data center number distribution uses configured year');
 zreject(fn()=>(new DataCenterService($store))->sources($owner,['viewRevision'=>$oldView['viewRevision']]),409,'old source snapshot rejected after configuration update');
 $issue=['issueNumber'=>$taskInput['sourceIssueNumber'],'status'=>'CLOSED','numbers'=>[1,2,3,4,5,6],'special'=>7];$issue['winningNumbers']=ZodiacConfig::winningNumbers($baseline,$issue);
 zcheck(ZodiacConfig::winningNumbers($store->read(),$issue)[0]['zodiac']==='虎','unsettled result maps to configured year');$issue['status']='SETTLED';zcheck(ZodiacConfig::winningNumbers($store->read(),$issue)===$issue['winningNumbers'],'settled imported result preserves original metadata');
 $context=IssueCatalog::context($store->read(),'MACAU');zcheck(isset($context['winningNumbers'])&&$context['zodiacConfig']['yearZodiac']==='虎','header receives authoritative result and mapping');
 $store->update(function($s)use($issue){foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issue['issueNumber']){$row=array_merge($row,$issue);$row['status']='CLOSED';}unset($row);return $s;});
 $history=(new IssueReadService($store))->listing($owner);$currentRow=array_values(array_filter($history['items'],fn($row)=>$row['issueNumber']===$issue['issueNumber']))[0];
 zcheck($currentRow['winningNumbers'][0]['zodiac']==='虎','issue history endpoint uses active mapping for a closed unsettled draw');
 $report=(new app\support\OrderExportService($store))->imageData($owner,[]);zcheck($report['draws'][0]['winningNumbers']===$currentRow['winningNumbers'],'image export and issue history agree on authoritative number metadata');
 $audit=(new AdminAuditLog($store))->read(['actionCode'=>'ZODIAC_CONFIG_UPDATED']);zcheck($audit['total']===2&&in_array('yearZodiac',$audit['items'][0]['changedFields']),'configuration writes appear in audit');
 echo "PASSED $count zodiac assertions\n";
}finally{if(is_file($path))unlink($path);}
