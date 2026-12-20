<?php
require __DIR__.'/bootstrap.php';

use app\support\{JsonStore,AdminParserService,ParserRuleConfig,ParserRuleRuntime,AdminZodiacService,AccountException,QuickParseException,QuickParser,QuickTraceService,QuickTaskService,AccountStore,AccountDirectory,IssueCatalog};

// All writes use disposable state files. Never attach this suite to the preview or source site.
$paths=[];$count=0;$sequence=0;$complete=false;
function pcheck(bool $ok,string $label): void { global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n"; }
function preject(callable $run,int $status,string $label,?string $code=null): void
{
    try{$run();}catch(InvalidArgumentException $e){pcheck($status===422,$label);return;}
    catch(AccountException|QuickParseException $e){pcheck($e->getCode()===$status&&($code===null||$e->errorCode===$code),$label.' ('.$e->errorCode.')');return;}
    throw new RuntimeException('Expected rejection: '.$label);
}
function pfixture(): array
{
    global $paths;$path=dirname(__DIR__).'/runtime/parser-service-smoke-'.bin2hex(random_bytes(8)).'.json';$paths[]=$path;$store=new JsonStore($path);
    $store->update(function($s){
        $s['adminSessions']['p-super']=['login'=>'parser@example.test','roles'=>['SUPER_ADMIN'],'permissions'=>[],'expiresAt'=>time()+3600];
        $s['adminSessions']['p-other-super']=['login'=>'parser-other@example.test','roles'=>['SUPER_ADMIN'],'permissions'=>[],'expiresAt'=>time()+3600];
        $s['adminSessions']['p-ordinary']=['login'=>'ordinary@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_ISSUES'],'expiresAt'=>time()+3600];
        $s['adminSessions']['p-expired']=['login'=>'expired@example.test','roles'=>['SUPER_ADMIN'],'permissions'=>[],'expiresAt'=>time()-1];
        return $s;
    });return [$store,new AdminParserService($store),$path];
}
function pwrite(AdminParserService $service,string $method,string $path,array $payload=[],array $query=[]): array
{
    global $sequence;$revision=$service->handle('p-super','GET','')['revision'];
    return $service->handle('p-super',$method,$path,$payload+['expectedRevision'=>$revision,'requestId'=>'parser-smoke-'.(++$sequence)],$query,'192.0.2.14');
}
function prule(array $override=[]): array
{
    return array_replace(['name'=>'本地玩法别名','category'=>'PLAY_ALIAS','aliases'=>['@平@'],'conditionJson'=>'{}','resultType'=>'PING_MA','amountScope'=>'','priority'=>100,'enabled'=>true,'effectiveTime'=>'','description'=>'隔离验收规则'],$override);
}
function pcase(array $override=[]): array
{
    return array_replace(['caseKey'=>'custom-alias','category'=>'隔离验收','sourceText'=>'@平@ 01 02 各10','expectedStatus'=>'CONFIRMED','expectedBlocks'=>1,'expectedBets'=>2,'expectedTotal'=>20,'provisional'=>false,'enabled'=>true,'sourceReference'=>'本地验收'],$override);
}
function pcaseInput(array $row,array $override=[]): array
{
    return array_replace(array_intersect_key($row,array_flip(['caseKey','category','sourceText','expectedStatus','expectedBlocks','expectedBets','expectedTotal','provisional','enabled','sourceReference'])),$override);
}
function pstable(array $state): array {return array_diff_key($state,array_flip(['parserRuleConfig','adminAudit']));}

try {
    [$store,$service,$path]=pfixture();$initial=$store->read();
    preject(fn()=>$service->handle('','GET',''),401,'anonymous overview denied');
    preject(fn()=>$service->handle('p-expired','GET','mappings'),401,'expired administrator denied');
    preject(fn()=>$service->handle('p-ordinary','GET',''),403,'ordinary administrator cannot read global parser rules');
    preject(fn()=>$service->handle('p-ordinary','POST','rules',prule()),403,'ordinary administrator cannot mutate global parser rules');
    $overview=$service->handle('p-super','GET','');$mapping=$service->handle('p-super','GET','mappings');$cases=$service->handle('p-super','GET','gold-tests/cases');
    $service->handle('p-super','GET','audit');
    pcheck($overview['revision']===0&&$overview['generation']===0&&count($cases)===3,'deterministic unsaved baseline exposes three explicit local cases');
    pcheck($mapping['zodiacSnapshotInSync']&&$mapping['waveSnapshotInSync']&&count($mapping['zodiacMappings'])===12,'baseline mapping state is internally consistent');
    pcheck($store->read()===$initial&&!isset($store->read()['parserRuleConfig']),'all initial GET operations are read-only');
    preject(fn()=>$service->handle('p-super','GET','',[],['draft'=>true]),422,'unknown overview query rejected');
    preject(fn()=>$service->handle('p-super','POST','tryout',['sourceText'=>'01各10','_parserRuleSnapshot'=>[]]),422,'client cannot inject draft override');
    preject(fn()=>$service->handle('p-super','POST','tryout',['sourceText'=>'01各10'],['sourceTable'=>[]]),422,'malformed sourceTable rejected');
    preject(fn()=>$service->handle('p-super','POST','rules',prule()),422,'writes require revision and request ID');
    foreach([
        ['aliases'=>'@平@'],['aliases'=>['@平@','@平@']],['aliases'=>[42]],['conditionJson'=>'[]'],['conditionJson'=>'{broken'],
        ['category'=>'NOT_A_CATEGORY'],['priority'=>1.5],['enabled'=>'true'],['amountScope'=>'EVERYTHING'],['effectiveTime'=>'not-a-date'],
        ['resultType'=>'CONFIRMED','category'=>'REVIEW_WORD'],['extra'=>true],
    ] as $i=>$bad)preject(fn()=>pwrite($service,'POST','rules',prule($bad)),422,'invalid rule input '.($i+1).' rejected');
    $set=['propertyKey'=>'验收条件','displayName'=>'验收条件','category'=>'围码','numbers'=>[1,7],'aliases'=>['验收条件'],'displayOrder'=>1,'enabled'=>true];
    foreach([['numbers'=>[1,1]],['numbers'=>[0]],['numbers'=>[50]],['numbers'=>['01',2]],['numbers'=>[1,2.5]],['numbers'=>[]],['numbers'=>'1,2'],['category'=>'未知类'],['displayOrder'=>-1]] as $i=>$bad)
        preject(fn()=>pwrite($service,'PUT','mappings/number-sets',array_replace($set,$bad)),422,'invalid number set '.($i+1).' rejected');
    pcheck($store->read()===$initial,'rejected validation and access leave all state intact');

    $gold=pwrite($service,'POST','gold-tests');
    pcheck($gold['passed']===3&&$gold['total']===3&&$gold['publishable'],'baseline gold verifies confirmed decimals and unsupported selection');
    $beforeRule=$store->read();$ruleInput=prule()+['expectedRevision'=>$gold['configRevision'],'requestId'=>'parser-idempotent-rule'];
    $rule=$service->handle('p-super','POST','rules',$ruleInput,[],'192.0.2.14');$afterRule=$store->read();
    pcheck($afterRule['parserRuleConfig']['goldRun']===null,'saving a draft invalidates old gold');
    pcheck($afterRule['parserRuleConfig']['published']===$beforeRule['parserRuleConfig']['published'],'draft save preserves published snapshot');
    $replay=(new AdminParserService(new JsonStore($path)))->handle('p-super','POST','rules',$ruleInput,[],'192.0.2.14');
    pcheck($replay===$rule&&$store->read()===$afterRule,'fresh-service identical request replay creates no extra rule revision or audit');
    preject(fn()=>$service->handle('p-super','POST','rules',array_replace($ruleInput,['name'=>'different'])),409,'same request ID different payload rejected','IDEMPOTENCY_CONFLICT');
    preject(fn()=>$service->handle('p-super','POST','rules',array_replace($ruleInput,['requestId'=>'parser-stale-writer'])),409,'stale revision rejected','PARSER_CONFIG_CHANGED');
    preject(fn()=>pwrite($service,'POST','publish',['force'=>false,'reason'=>'']),409,'cannot publish with invalidated gold','PARSER_GOLD_REQUIRED');
    preject(fn()=>pwrite($service,'POST','publish',['force'=>true,'reason'=>'forced']),409,'force cannot bypass test gates','PARSER_FORCE_UNAVAILABLE');
    $state=$store->read();$person=$state['salespersons'][0];$owner=AccountDirectory::primary($state)['id'];$aliasText='@平@ 01 02 各10';
    $try=$service->handle('p-super','POST','tryout',['sourceText'=>$aliasText],['sourceTable'=>'true']);
    pcheck($try['oldVersion']['status']==='UNSUPPORTED'&&$try['newVersion']['status']==='CONFIRMED'&&$try['newVersion']['betCount']===2,'tryout applies new rule only to draft');
    pcheck($try['newVersion']['clauses'][0]['play']==='PING_MA'&&count($try['differences'])>0,'draft comparison exposes changed play and differences');
    pcheck(count($try['affectedRules'])>0,'tryout reports the rule that actually matched the draft');
    pcheck($store->read()===$state,'tryout writes no state');
    preject(fn()=>QuickParser::parse($state,$person,['rawText'=>$aliasText]),400,'business strict parse cannot read draft');
    pwrite($service,'PUT','mappings/number-sets',$set);$custom=$service->handle('p-super','POST','tryout',['sourceText'=>'特码 验收条件 各10']);
    pcheck($custom['newVersion']['status']==='CONFIRMED'&&$custom['newVersion']['betCount']===2&&$custom['newVersion']['totalAmount']==20,'draft number set affects actual expansion and amount');
    pwrite($service,'PUT','mappings/number-sets',array_replace($set,['enabled'=>false]));$disabled=$service->handle('p-super','POST','tryout',['sourceText'=>'特码 验收条件 各10']);
    pcheck($disabled['newVersion']['status']==='UNSUPPORTED','disabling a saved number set removes runtime expansion');
    $unsupported=prule(['name'=>'unsupported scope policy','category'=>'CONTEXT_POLICY','aliases'=>['policy'],'resultType'=>'future']);
    $badRule=pwrite($service,'POST','rules',$unsupported);$blocked=$service->handle('p-super','POST','tryout',['sourceText'=>'特码 01 各10']);
    pcheck($blocked['newVersion']['status']==='BLOCKED'&&count($blocked['diagnostics'])>0&&$blocked['oldVersion']['status']==='CONFIRMED','enabled unsupported rule blocks draft without harming production');
    $blockedGold=pwrite($service,'POST','gold-tests');
    pcheck(!$blockedGold['publishable']&&$blockedGold['passed']===0,'unsupported rule cannot silently pass any gold');
    preject(fn()=>pwrite($service,'POST','publish',['force'=>false]),409,'unsupported draft cannot publish','PARSER_GOLD_REQUIRED');
    pwrite($service,'PUT','rules/'.$badRule['id'],array_replace($unsupported,['enabled'=>false]));
    $case=pwrite($service,'POST','gold-tests/cases',pcase());
    pcheck($service->handle('p-super','GET','')['goldRun']===null,'case save invalidates cached gold');
    preject(fn()=>pwrite($service,'POST','gold-tests/cases',pcase()),422,'duplicate case key rejected');
    preject(fn()=>pwrite($service,'POST','gold-tests/cases',pcase(['caseKey'=>'bad-unsupported','expectedStatus'=>'UNSUPPORTED'])),422,'unsupported case rejects nonzero executable expectations');
    preject(fn()=>pwrite($service,'POST','gold-tests/cases',pcase(['caseKey'=>'bad-money','expectedTotal'=>20.001])),422,'gold expected money cannot carry sub-cent precision');
    $confirmedBefore=$store->read();$confirmed=pwrite($service,'POST','gold-tests/cases/confirm-parsed',['sourceText'=>'@平@ 03 各2']);$confirmedAfter=$store->read();
    pcheck($confirmed['expectedStatus']==='CONFIRMED'&&$confirmed['expectedBets']===1&&$confirmed['expectedTotal']==2,'confirm-parsed captures current complete draft metrics');
    pcheck($confirmedAfter['parserRuleConfig']['draft']===$confirmedBefore['parserRuleConfig']['draft']&&$confirmedAfter['parserRuleConfig']['published']===$confirmedBefore['parserRuleConfig']['published']&&pstable($confirmedAfter)===pstable($confirmedBefore),'confirm-parsed changes only gold metadata and audit');
    preject(fn()=>pwrite($service,'POST','gold-tests/cases/confirm-parsed',['sourceText'=>'无金额未识别']),409,'unsupported parse cannot become confirmed gold','PARSER_NOT_CONFIRMED');
    $gold=pwrite($service,'POST','gold-tests');pcheck($gold['publishable']&&$gold['passed']===5,'all draft and baseline cases pass before publication');
    $state=$store->read();$oldPreview=QuickParser::parse($state,$person,['rawText'=>'特码 01 各10'])['preview'];$oldTrace=QuickTraceService::analyze($state,$person,['rawText'=>'特码 01 各10'])['trace'];
    $issue=IssueCatalog::current($state,'MACAU')['issueNumber'];$tasks=new QuickTaskService($store);
    $tasks->enqueue($owner,['taskId'=>'parser-before-publication','rawText'=>'特码 01 各10','sourceIssueNumber'=>$issue,'previewCheck'=>$oldPreview['previewCheck']]);
    $tasks->enqueue($owner,['taskId'=>'parser-unchecked-before-publication','rawText'=>'特码 01 各10','sourceIssueNumber'=>$issue]);
    $publishInput=['force'=>false,'reason'=>'验收发布','expectedRevision'=>$service->handle('p-super','GET','')['revision'],'requestId'=>'parser-publish-once'];
    $published=$service->handle('p-super','POST','publish',$publishInput,[],'192.0.2.14');$publishedState=$store->read();
    pcheck($published['generation']===1&&$published['published']['versionNo']===2&&$published['draft']['versionNo']===3,'publish advances generation and creates next draft');
    $real=QuickParser::parse($publishedState,$person,['rawText'=>$aliasText]);
    pcheck($real['preview']['playCode']==='PING_MA'&&$real['preview']['betCount']===2,'published rule is used by strict business parser');
    pcheck(QuickParser::parse($publishedState,$person,['rawText'=>'特码 01 各10'])['preview']['previewCheck']!==$oldPreview['previewCheck'],'publication invalidates even unchanged numeric previews');
    pcheck(QuickTraceService::analyze($publishedState,$person,['rawText'=>'特码 01 各10'])['trace']['traceCheck']!==$oldTrace['traceCheck'],'publication invalidates old trace proofs');
    pcheck($service->handle('p-super','POST','publish',$publishInput)===$published&&$store->read()===$publishedState,'publication retry cannot create duplicate version or generation');
    for($i=0;$i<6;$i++)$tasks->tick();
    pcheck($tasks->detail($owner,'parser-before-publication')['status']==='FAILED'&&$tasks->detail($owner,'parser-before-publication')['errorCode']==='QUICK_PREVIEW_CHANGED','queued pre-publication preview fails');
    pcheck($tasks->detail($owner,'parser-unchecked-before-publication')['status']==='FAILED'&&$store->read()['orders']===[],'queued requests without a supplied check still fail after publication');
    $fresh=QuickParser::parse($store->read(),$person,['rawText'=>$aliasText])['preview'];
    $tasks->enqueue($owner,['taskId'=>'parser-fresh-published','rawText'=>$aliasText,'sourceIssueNumber'=>$issue,'previewCheck'=>$fresh['previewCheck']]);
    for($i=0;$i<4;$i++)$tasks->tick();
    pcheck($tasks->detail($owner,'parser-fresh-published')['status']==='SUCCESS','fresh published parser task records an order');
    $historicOrders=$store->read()['orders'];$historicVersions=$store->read()['parserRuleConfig']['history'];
    pcheck(count($historicOrders)===1&&$historicOrders[0]['playCode']==='PING_MA','recorded order uses published play');
    $projected=AccountStore::snapshot($store->read(),$owner);
    pcheck(isset($projected['parserRuleConfig']['published'])&&!isset($projected['parserRuleConfig']['draft'],$projected['parserRuleConfig']['goldCases'],$projected['parserRuleConfig']['receipts']),'business projection exposes only publication identity and snapshot');
    $rootConfig=$store->read()['parserRuleConfig'];(new AccountStore($store,$owner))->update(function($s){$s['parserRuleConfig']=['generation'=>999,'published'=>[]];return $s;});
    pcheck($store->read()['parserRuleConfig']===$rootConfig,'business mutations cannot overwrite parser configuration');
    $tasks->enqueue($owner,['taskId'=>'parser-before-rollback','rawText'=>$aliasText,'sourceIssueNumber'=>$issue,'previewCheck'=>$fresh['previewCheck']]);
    $baselineId=$historicVersions[0]['id'];
    preject(fn()=>pwrite($service,'POST','versions/'.$baselineId.'/rollback',[],['reason'=>'短']),422,'rollback requires meaningful reason');
    $draftBeforeRollback=$store->read()['parserRuleConfig']['draft'];$rolled=pwrite($service,'POST','versions/'.$baselineId.'/rollback',[],['reason'=>'恢复基础版本验证']);
    pcheck($rolled['generation']===2&&$rolled['published']['id']===$baselineId,'rollback activates historical snapshot with a new generation');
    pcheck($store->read()['parserRuleConfig']['history']===$historicVersions&&$store->read()['parserRuleConfig']['draft']===$draftBeforeRollback&&$store->read()['orders']===$historicOrders,'rollback preserves immutable history current draft and historical orders');
    $afterRollback=QuickParser::parse($store->read(),$person,['rawText'=>'特码 01 各10'])['preview'];
    pcheck($rolled['published']['snapshotHash']===$overview['published']['snapshotHash']&&$afterRollback['previewCheck']!==$oldPreview['previewCheck'],'rollback to same content cannot revive an old preview (ABA)');
    for($i=0;$i<4;$i++)$tasks->tick();
    pcheck($tasks->detail($owner,'parser-before-rollback')['status']==='FAILED'&&$store->read()['orders']===$historicOrders,'rollback invalidates waiting tasks without changing orders');
    preject(fn()=>QuickParser::parse($store->read(),$person,['rawText'=>$aliasText]),400,'rolled-back production no longer accepts removed alias');
    $audit=$service->handle('p-super','GET','audit');
    pcheck(count($audit)>10&&$audit[0]['operator']==='parser@example.test'&&$audit[0]['ipAddress']==='192.0.2.14','parser workbench exposes ordered actor and IP audit');
    pcheck($audit[0]['reason']==='恢复基础版本验证'&&$audit[0]['targetSnapshotId']===$baselineId&&$audit[0]['generation']===2&&$audit[0]['ruleSetVersion']===1,'rollback audit identifies the activated version reason and generation');
    pwrite($service,'POST','versions/'.$historicVersions[1]['id'].'/rollback',[],['reason'=>'恢复已验收版本']);$audit=$service->handle('p-super','GET','audit');
    pcheck($audit[0]['reason']==='恢复已验收版本'&&$audit[0]['generation']===3&&$audit[1]['reason']==='恢复基础版本验证'&&$audit[1]['generation']===2,'later rollback retains the earlier reason in immutable audit');

    // Base reference changes and syncing must not silently clobber explicit overrides.
    [$sourceStore,$sourceService]=pfixture();pwrite($sourceService,'POST','gold-tests');$sourceState=$sourceStore->read();$ref=ParserRuleConfig::reference($sourceState);
    $derived=array_values(array_filter($sourceService->handle('p-super','GET','mappings')['numberSetMappings'],fn($r)=>$r['category']==='生肖分组'));
    pcheck(count($derived)>=2,'baseline has independent derived zodiac groups for sync verification');
    $edited=$derived[0];$editedInput=array_intersect_key($edited,array_flip(['propertyKey','displayName','category','numbers','aliases','displayOrder','enabled']));$editedInput['numbers']=[1,2];pwrite($sourceService,'PUT','mappings/number-sets',$editedInput);
    pwrite($sourceService,'POST','gold-tests');$sourceBefore=$sourceStore->read();$alternate=$ref['yearZodiac']==='龙'?'虎':'龙';
    (new AdminZodiacService($sourceStore))->save('p-super',$ref['year'],['yearZodiac'=>$alternate,'expectedRevision'=>$ref['zodiacRevision']],'192.0.2.14');
    preject(fn()=>pwrite($sourceService,'POST','publish',['force'=>false]),409,'changed source reference invalidates cached gold binding','PARSER_GOLD_REQUIRED');
    $outOfSync=$sourceService->handle('p-super','GET','mappings');pcheck(!$outOfSync['zodiacSnapshotInSync'],'source mapping change is visible before sync');
    $sourceGold=pwrite($sourceService,'POST','gold-tests');pcheck(!$sourceGold['publishable']&&!$sourceGold['referenceInSync'],'rerunning old draft cannot bypass reference drift');
    $sourceZodiac=$sourceStore->read()['zodiacConfigs'];$synced=pwrite($sourceService,'POST','reference-snapshots/sync');$newSource=ParserRuleConfig::reference($sourceStore->read());
    $sets=array_column($synced['numberSetMappings'],null,'propertyKey');$referenceSets=array_column($newSource['numberSets'],null,'key');
    pcheck($synced['zodiacSnapshotInSync']&&$sourceStore->read()['zodiacConfigs']===$sourceZodiac,'sync copies reference to draft without altering source zodiac');
    pcheck($sets[$derived[1]['propertyKey']]['numbers']===$referenceSets[$derived[1]['propertyKey']]['numbers'],'unmodified baseline zodiac group follows synced reference');
    pcheck($sets[$edited['propertyKey']]['numbers']===[1,2],'sync preserves explicit number-set override');
    pcheck($sourceStore->read()['parserRuleConfig']['published']===$sourceBefore['parserRuleConfig']['published'],'sync never edits published snapshot');
    pcheck($sourceService->handle('p-super','GET','')['goldRun']===null,'sync requires a new gold run');
    pwrite($sourceService,'POST','gold-tests');
    $sourceStore->update(function($s){$sort=function($v)use(&$sort){if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);return array_map($sort,$v);};return $sort($s);});
    pcheck($sourceService->handle('p-super','GET','mappings')['zodiacSnapshotInSync'],'associative JSON key reordering preserves mapping equality');
    $canonicalPublication=pwrite($sourceService,'POST','publish',['force'=>false,'reason'=>'持久化对象键顺序验证']);
    pcheck($canonicalPublication['generation']===1,'gold binding remains valid after storage reorders associative JSON keys');

    // Controlled repair may only enable one existing rule, with every active case passing.
    [$repairStore,$repairService]=pfixture();$disabledRule=prule(['enabled'=>false]);$repairRule=pwrite($repairService,'POST','rules',$disabledRule);$repairCase=pwrite($repairService,'POST','gold-tests/cases',pcase());
    $failed=pwrite($repairService,'POST','gold-tests');pcheck(!$failed['publishable']&&$failed['passed']===3,'disabled alias leaves its gold failing');
    $repairBefore=$repairStore->read();$repairPath='gold-tests/cases/'.$repairCase['id'].'/repair-plan';$plan=$repairService->handle('p-super','POST',$repairPath);
    pcheck($plan['applicable']&&$plan['planType']==='ENABLE_EXISTING_RULE'&&$plan['ruleId']===$repairRule['id']&&$plan['projectedMatches'],'unique existing rule proposes an executable repair');
    pcheck($repairStore->read()===$repairBefore,'repair planning is read-only');
    $duplicate=pwrite($repairService,'POST','rules',$disabledRule);$ambiguous=$repairService->handle('p-super','POST',$repairPath);
    pcheck(!$ambiguous['applicable'],'multiple satisfying rules cannot be automatically selected');
    preject(fn()=>pwrite($repairService,'POST',$repairPath.'/apply'),409,'ambiguous repair cannot apply','PARSER_REPAIR_UNAVAILABLE');
    pwrite($repairService,'PUT','rules/'.$duplicate['id'],prule(['enabled'=>false,'aliases'=>['@别@']]));
    $wrongCase=pwrite($repairService,'POST','gold-tests/cases',pcase(['caseKey'=>'wrong-total','sourceText'=>'特码 01 各10','expectedBlocks'=>1,'expectedBets'=>1,'expectedTotal'=>11]));
    pcheck(!$repairService->handle('p-super','POST',$repairPath)['applicable'],'candidate repair is blocked by another failing gold');
    pwrite($repairService,'PUT','gold-tests/cases/'.$wrongCase['id'],pcaseInput($wrongCase,['enabled'=>false]));
    $beforeRepair=$repairStore->read();$applied=pwrite($repairService,'POST',$repairPath.'/apply');$afterRepair=$repairStore->read();
    pcheck($applied['gold']['publishable']&&$afterRepair['parserRuleConfig']['draft']['rules'][0]['enabled'],'applied repair enables saved draft rule and reruns gold');
    pcheck($afterRepair['parserRuleConfig']['published']===$beforeRepair['parserRuleConfig']['published']&&$afterRepair['parserRuleConfig']['goldCases']===$beforeRepair['parserRuleConfig']['goldCases']&&pstable($afterRepair)===pstable($beforeRepair),'repair preserves published rules expected results business state and money');
    preject(fn()=>QuickParser::parse($afterRepair,$afterRepair['salespersons'][0],['rawText'=>$aliasText]),400,'repair never implicitly publishes');
    $currentCase=pwrite($repairService,'PUT','gold-tests/cases/'.$repairCase['id'],pcase(['provisional'=>true]));$provisional=pwrite($repairService,'POST','gold-tests');
    pcheck($provisional['passed']===$provisional['total']&&!$provisional['publishable']&&$provisional['provisionalCount']===1,'passing provisional cases still block publication');
    foreach($repairService->handle('p-super','GET','gold-tests/cases') as $row)pwrite($repairService,'PUT','gold-tests/cases/'.$row['id'],pcaseInput($row,['enabled'=>false]));
    $emptyGold=pwrite($repairService,'POST','gold-tests');pcheck($emptyGold['total']===0&&!$emptyGold['publishable'],'empty enabled gold corpus cannot publish');
    $complete=true;echo "PASSED $count administrator parser service assertions\n";
} finally {
    foreach($paths as $path){if($complete&&is_file($path))unlink($path);elseif(is_file($path))fwrite(STDERR,"Preserved isolated failure state: $path\n");}
}
