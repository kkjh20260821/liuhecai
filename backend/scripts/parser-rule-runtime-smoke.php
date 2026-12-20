<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,AccountStore,AccountDirectory,ParserRuleConfig,ParserRuleRuntime,MappedText,QuickParser,QuickTraceService,QuickTaskService,QuickParseException,IssueCatalog,OrderReviewService,OrderMutationService};

putenv('DB_DRIVER=json');$passed=0;
function runtime_check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function runtime_reject(callable $call,string $code,string $label):void {try{$call();throw new RuntimeException('Unexpected acceptance: '.$label);}catch(QuickParseException $e){runtime_check($e->errorCode===$code,$label.' ['.$e->errorCode.']');}}
function runtime_rule(string $category,array $aliases,string $target='',string $scope=''):array {static $id=0;return ['id'=>'runtime_rule_'.++$id,'name'=>$category,'category'=>$category,'aliases'=>$aliases,'resultType'=>$target,'amountScope'=>$scope,'conditionJson'=>'{}','priority'=>100,'enabled'=>true];}
function runtime_state(array $rules=[],array $sets=[]):array {global $baseline,$state;$snapshot=$baseline;$snapshot['rules']=$rules;$snapshot['numberSetMappings']=array_merge($snapshot['numberSetMappings'],$sets);return ParserRuleConfig::withSnapshot($state,$snapshot);}
function runtime_parse(array $s,string $raw):array {global $person;return QuickParser::parse($s,$person,['rawText'=>$raw]);}
function runtime_trace(array $s,string $raw):array {global $person;return QuickTraceService::analyze($s,$person,['rawText'=>$raw])['trace'];}
function runtime_reorder(mixed $v):mixed {if(!is_array($v))return $v;if(!array_is_list($v))krsort($v,SORT_STRING);return array_map('runtime_reorder',$v);}

$state=JsonStore::seed();
foreach(['MACAU'=>'2026327','HONGKONG'=>'2026123'] as $market=>$issue){$state['issueCatalog']['markets'][$market]['current']=$issue;$state['issueCatalog']['markets'][$market]['items']=[['issueNumber'=>$issue,'status'=>'OPEN']];}
$person=$state['salespersons'][0];$baseline=ParserRuleConfig::published($state);
runtime_check(ParserRuleRuntime::diagnostics($baseline)===[],'baseline number-set overrides are valid');
runtime_check(ParserRuleConfig::identity($state)['engineVersion']===ParserRuleRuntime::VERSION,'parser identity carries the current executable engine version');
$play=runtime_rule('PLAY_ALIAS',['自选平码号码'],'PING_MA');$draft=runtime_state([$play]);$raw='自选平码号码 01各10';
runtime_check(runtime_parse($state,$raw)['preview']['playCode']==='TE_MA'&&runtime_parse($draft,$raw)['preview']['playCode']==='PING_MA','draft prefix changes play while production stays unchanged');
$trace=runtime_trace($draft,$raw);
runtime_check($trace['parseResult']['clauses'][0]['selectors'][0]['source']===['start'=>7,'end'=>9,'text'=>'01'],'shorter play alias preserves original numeric source');
runtime_check($trace['ruleHits'][0]['ruleId']===$play['id'],'rule hit includes exact applied rule identity');
runtime_reject(fn()=>runtime_parse($draft,'特码 01 自选平码号码 02各10'),'QUICK_BET_NEW_UNSUPPORTED','play aliases apply only at a play prefix');

$chain=$person;$chain['rules']=[['enabled'=>true,'sourceText'=>'甲','replacementText'=>'乙乙'],['enabled'=>true,'sourceText'=>'乙乙','replacementText'=>'01 02']];
$raw="😀\r\n甲各１０";$chainTrace=QuickTraceService::analyze($state,$chain,['rawText'=>$raw])['trace'];
$selectors=$chainTrace['parseResult']['clauses'][0]['selectors'];
runtime_check($chainTrace['executableTotal']===20&&count($selectors)===2,'chained variable-length replacements share parser and trace');
runtime_check($selectors[0]['source']===['start'=>4,'end'=>5,'text'=>'甲']&&$selectors[1]['source']===$selectors[0]['source'],'both generated numbers truthfully refer to the original replacement');
runtime_check($chainTrace['effectiveNormalizedText']==="😀\n01 02各10",'effective text normalizes CRLF and fullwidth digits exactly once');
runtime_check(count($chainTrace['parseResult']['mappingEdits'])===5,'full provenance records CRLF, both chained replacements and both digit widths');
$annotations=array_column($chainTrace['parseResult']['unresolvedBlocks'],'sourceSpan');
runtime_check(QuickTraceService::analyze($state,$chain,['rawText'=>$raw,'annotations'=>$annotations])['trace']['saveable'],'exact original annotations work after chained preprocessing');
$rope=new MappedText('0删1');$rope->replace(['删'],'');$provenance=$rope->provenance(0,2);
runtime_check($provenance['sourceSpan']===['start'=>0,'end'=>3,'text'=>'0删1']&&count($provenance['sourceSpans'])===2&&$provenance['mappingKind']==='DISCONTIGUOUS','deletion exposes discontiguous source rather than invented offsets');
$wide=$person;$wide['rules']=[['enabled'=>true,'sourceText'=>'０壹','replacementText'=>'０１']];
runtime_check(QuickParser::parse($state,$wide,['rawText'=>'０壹各10'])['preview']['numbers']===[1],'personal literals match before final width conversion');
$synthetic=$person;$synthetic['rules']=[['enabled'=>true,'sourceText'=>'甲','replacementText'=>"01各10\n备注"]];
$syntheticTrace=QuickTraceService::analyze($state,$synthetic,['rawText'=>'甲'])['trace'];
runtime_check(!$syntheticTrace['saveable']&&$syntheticTrace['parseResult']['unresolvedBlocks'][0]['reason']==='LOCAL_UNSUPPORTED','generated unknown notes cannot be accepted as original boundary annotations');

$trace=runtime_trace($state,'红波各10');
runtime_check(count($trace['parseResult']['clauses'][0]['selectors'])===1&&count($trace['parseResult']['clauses'][0]['expandedNumbers'])===17,'baseline number properties now have semantic selectors and expansion provenance');
$set=['id'=>'set_lucky','propertyKey'=>'lucky','displayName'=>'幸运号','category'=>'围码','numbers'=>[1,3],'aliases'=>['吉号'],'displayOrder'=>100,'enabled'=>true];
$setState=runtime_state([],[$set]);$trace=runtime_trace($setState,'吉号各10');
runtime_check($trace['executableBetCount']===2&&$trace['executableTotal']===20&&$trace['saveable'],'custom number-set aliases execute in the shared parser');
runtime_check($trace['parseResult']['clauses'][0]['selectors'][0]['source']===['start'=>0,'end'=>2,'text'=>'吉号'],'number-set expansion retains literal source');
runtime_check(ParserRuleRuntime::conditions($state,2026)===app\support\ZodiacConfig::conditions($state,2026),'unconfigured quick-picker retains exact legacy output');
$picker=ParserRuleRuntime::conditions($setState,2026);$pickerSet=array_values(array_filter($picker['items'],fn($row)=>$row['key']==='lucky'))[0];
runtime_check($pickerSet['numbers']===[1,3]&&$pickerSet['aliases']===['吉号']&&isset($picker['parserIdentity']),'quick-picker uses the same custom number-set snapshot');
$disabled=$baseline;foreach($disabled['numberSetMappings'] as &$row)if($row['displayName']==='大单')$row['enabled']=false;unset($row);
runtime_reject(fn()=>runtime_parse(ParserRuleConfig::withSnapshot($state,$disabled),'大单各10'),'QUICK_BET_NEW_UNSUPPORTED','disabled set masks its own baseline label');
runtime_check(!array_filter(ParserRuleRuntime::conditions(ParserRuleConfig::withSnapshot($state,$disabled),2026)['items'],fn($row)=>$row['label']==='大单'),'quick-picker removes disabled baseline sets');
$combined=runtime_state([$play,runtime_rule('REGION_ALIAS',['港彩'],'HONG_KONG'),runtime_rule('SEPARATOR',['|'],'CLAUSE')]);
$combinedParse=runtime_parse($combined,'港彩 自选平码号码 01各10|港彩 自选平码号码 02各20');
runtime_check(count($combinedParse['groups'])===1&&$combinedParse['groups'][0]['playCode']==='PING_MA'&&$combinedParse['groups'][0]['lotteryCode']==='HONGKONG'&&$combinedParse['preview']['totalAmount']===30,'separator and region stages precede custom play-prefix matching');

$cases=[
    ['ZODIAC_ALIAS',['骏马'],'马','','一肖 骏马各10','一肖 马各10'],
    ['DIGIT_ALIAS',['壹'],'1','','０壹各10','01各10'],
    ['REGION_ALIAS',['港彩'],'HONG_KONG','','港彩 特码 01各10','香港 特码 01各10'],
    ['WAVE_ALIAS',['红色球'],'RED','','红色球各10','红波各10'],
    ['NUMBER_PROPERTY_ALIAS',['上选'],'lucky','','上选各10','吉号各10'],
    ['AMOUNT_UNIT',['大元'],'YUAN','','01各10大元','01各10元'],
    ['AMOUNT_BINDER',['逐颗'],'','EACH_NUMBER','01逐颗10','01每个号码10'],
    ['AMOUNT_SCOPE',['逐生肖'],'','EACH_ZODIAC','特码 马逐生肖10','特码 马各肖10'],
    ['SEPARATOR',[':'],'COMMA','','01:02各10','01,02各10'],
    ['SEPARATOR',['|'],'CLAUSE','','01各10|02各20',"01各10\n02各20"],
    ['DRAG_MARKER',['拖选'],'DRAG','','三中三 01拖选02 03各10','三中三 01拖02 03各10'],
    ['NOISE_WORD',['辛苦'],'IGNORE','','辛苦 01各10','01各10'],
];
foreach($cases as [$category,$aliases,$target,$scope,$input,$canonical]){
    $testState=runtime_state([runtime_rule($category,$aliases,$target,$scope)],[$set]);
    runtime_check(ParserRuleRuntime::diagnostics(ParserRuleConfig::published($testState))===[],$category.' declared subset accepted');
    $actual=runtime_parse($testState,$input);$expected=runtime_parse(runtime_state([],[$set]),$canonical);
    $project=fn($parsed)=>array_map(fn($group)=>[$group['playCode'],$group['lotteryCode'],array_map(fn($item)=>[$item['selection'],$item['cents']],$group['items'])],$parsed['groups']);
    runtime_check($project($actual)===$project($expected),$category.' preserves exact selections and cents');
    runtime_check(runtime_trace($testState,$input)['executableTotal']===$actual['preview']['totalAmount'],$category.' trace and preview agree');
}
$dragStack=runtime_state([
    runtime_rule('PLAY_ALIAS',['三码'],'SAN_ZHONG_SAN'),
    runtime_rule('DRAG_MARKER',['拖选'],'DRAG'),
    runtime_rule('AMOUNT_BINDER',['每注'],'','EACH_COMBINATION'),
]);
$dragParsed=runtime_parse($dragStack,'三码 01拖选02 03每注10');
runtime_check(ParserRuleRuntime::diagnostics(ParserRuleConfig::published($dragStack))===[]&&$dragParsed['preview']['betCount']===1&&$dragParsed['preview']['totalAmount']===10&&$dragParsed['groups'][0]['items'][0]['selection']===[1,2,3],'drag marker stage composes with play and amount rules');
runtime_reject(fn()=>runtime_parse(runtime_state([runtime_rule('AMOUNT_SCOPE',['逐颗'],'','EACH_NUMBER')]),'二全中 01 02逐颗10'),'QUICK_AMOUNT_SCOPE_MISMATCH','scope alias cannot silently price a combination as a number');
runtime_reject(fn()=>runtime_parse(runtime_state([runtime_rule('AMOUNT_SCOPE',['每组'],'','EACH_COMBINATION')]),'特码 01每组10'),'QUICK_AMOUNT_SCOPE_MISMATCH','identity replacement still carries explicit amount scope');
$reviewState=runtime_state([runtime_rule('REVIEW_WORD',['待核'],'AMBIGUOUS')]);$trace=runtime_trace($reviewState,'待核01各10');
runtime_check($trace['executableTotal']===10&&$trace['parseResult']['status']==='AMBIGUOUS'&&!$trace['saveable'],'review word retains tentative amount without save authorization');
runtime_reject(fn()=>runtime_parse($reviewState,'待核01各10'),'QUICK_RULE_REVIEW_REQUIRED','strict parser never admits review words');
$rejectState=runtime_state([runtime_rule('REJECT_WORD',['拒绝'],'UNSUPPORTED')]);$trace=runtime_trace($rejectState,'01各10拒绝');
runtime_check($trace['parseResult']['status']==='UNSUPPORTED'&&$trace['executableTotal']===0&&$trace['canonicalCommands']===[],'reject word suppresses the whole execution plan');
runtime_reject(fn()=>runtime_parse($rejectState,'01各10拒绝'),'QUICK_RULE_REJECTED','strict parser rejects whole input');
foreach([
    array_replace($play,['category'=>'SPECIAL_BUSINESS']),array_replace($play,['conditionJson'=>'{"selectionShape":"X"}']),
    array_replace($play,['conditionJson'=>'[]']),array_replace($play,['effectiveTime'=>'not-a-date']),
    array_replace($play,['patternType'=>'REGEX']),array_replace($play,['resultType'=>'UNKNOWN']),
    runtime_rule('AMOUNT_SCOPE',['包'],'','PACKAGE_TOTAL'),
] as $unsupported){
    $invalid=runtime_state([$unsupported]);runtime_check((bool)ParserRuleRuntime::diagnostics(ParserRuleConfig::published($invalid)),'unsupported option yields diagnostics');
    runtime_reject(fn()=>runtime_parse($invalid,'01各10'),'PARSER_RULES_BLOCKED','unsupported enabled option is never ignored');
}
$scheduled=array_replace($play,['effectiveTime'=>'2030-01-01T00:00:00Z']);
$scheduledBefore=ParserRuleConfig::withSnapshot($state,array_replace($baseline,['rules'=>[$scheduled]]));$scheduledBefore['_parserRuntimeNow']=strtotime('2029-12-31T23:59:59Z');
$scheduledAfter=$scheduledBefore;$scheduledAfter['_parserRuntimeNow']=strtotime('2030-01-01T00:00:00Z');
runtime_check(ParserRuleRuntime::diagnostics(ParserRuleConfig::published($scheduledBefore))===[],'future effective time is a valid published rule');
runtime_check(runtime_parse($scheduledBefore,'自选平码号码 01各10')['preview']['playCode']==='TE_MA','scheduled rule does not match before its UTC activation time');
runtime_check(runtime_parse($scheduledAfter,'自选平码号码 01各10')['preview']['playCode']==='PING_MA','scheduled rule matches at its UTC activation time');
runtime_check(ParserRuleConfig::identity($scheduledBefore)['activationHash']!==ParserRuleConfig::identity($scheduledAfter)['activationHash'],'scheduled activation changes parser identity at boundary');
$futureConflict=array_replace($scheduled,['id'=>'future_conflict','resultType'=>'SAN_ZHONG_SAN']);
$collisionBefore=ParserRuleConfig::withSnapshot($state,array_replace($baseline,['rules'=>[$play,$futureConflict]]));$collisionBefore['_parserRuntimeNow']=strtotime('2029-12-31T23:59:59Z');
$collisionAfter=$collisionBefore;$collisionAfter['_parserRuntimeNow']=strtotime('2030-01-01T00:00:00Z');
runtime_check(runtime_parse($collisionBefore,'自选平码号码 01各10')['preview']['playCode']==='PING_MA','future alias conflicts do not block current runtime before activation');
runtime_reject(fn()=>runtime_parse($collisionAfter,'自选平码号码 01各10'),'PARSER_RULES_BLOCKED','activated alias conflicts are blocked at their boundary');
runtime_check(in_array('ALIAS_CONFLICT',array_column(ParserRuleRuntime::diagnostics(ParserRuleConfig::published($collisionAfter)),'code'),true),'full publish diagnostics still detect future alias conflicts');
$duplicate=runtime_state([$play,array_replace($play,['id'=>'duplicate'])]);
runtime_check(in_array('ALIAS_CONFLICT',array_column(ParserRuleRuntime::diagnostics(ParserRuleConfig::published($duplicate)),'code'),true),'conflicting literal aliases block publishing');

$state['parserRuleConfig']=ParserRuleConfig::get($state);$owner=AccountDirectory::primary($state)['id'];
$projection=AccountStore::snapshot($state,$owner);
runtime_check(isset($projection['parserRuleConfig']['published'])&&!isset($projection['parserRuleConfig']['draft']),'business projection contains only published rules and generation');
$path=dirname(__DIR__).'/runtime/verification-parser-runtime-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($path);$store->update(fn($s)=>$state);
$account=new AccountStore($store,$owner);$queue=new QuickTaskService($account);$before=$store->read()['parserRuleConfig'];
$account->update(function($s){$s['parserRuleConfig']['generation']=999;$s['_parserRuleSnapshot']=['invalid'=>true];return $s;});
runtime_check($store->read()['parserRuleConfig']===$before&&!isset($store->read()['_parserRuleSnapshot']),'business mutations cannot persist draft overrides or global rules');
function runtime_payload(string $raw):array {global $queue,$store;return ['taskId'=>'runtime-'.bin2hex(random_bytes(8)),'rawText'=>$raw,'sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>IssueCatalog::current($store->read(),'MACAU')['issueNumber']];}
$old=runtime_payload('01各10');$old['previewCheck']=$queue->preview($old)['previewCheck'];$noCheck=runtime_payload('02各10');$queue->enqueue($owner,$old);$queue->enqueue($owner,$noCheck);
$store->update(function($s)use($play){$s['parserRuleConfig']['published']['rules']=[$play];$s['parserRuleConfig']['generation']++;return $s;});
for($i=0;$i<6;$i++)$queue->tick();
runtime_check($queue->detail($owner,$old['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED'&&$queue->detail($owner,$noCheck['taskId'])['errorCode']==='QUICK_PREVIEW_CHANGED'&&!$store->read()['orders'],'publication invalidates queued requests with and without previewCheck');
$fresh=runtime_payload('自选平码号码 01各10');$fresh['previewCheck']=$queue->preview($fresh)['previewCheck'];$queue->enqueue($owner,$fresh);
$store->update('runtime_reorder');for($i=0;$i<3;$i++)$queue->tick();$done=$queue->detail($owner,$fresh['taskId']);
runtime_check($done['status']==='SUCCESS','reordered persisted JSON object keys do not invalidate task versions');
$recorded=$store->read()['orders'];runtime_check($recorded[0]['configSnapshot']['parserIdentity']['generation']===1&&$recorded[0]['playCode']==='PING_MA','orders persist their exact parser publication identity');
$s=$account->read();$p=$s['salespersons'][0];$input=['rawText'=>'自选平码号码 01各10'];
runtime_check(QuickParser::parse($s,$p,$input)['preview']['previewCheck']===QuickParser::parse(runtime_reorder($s),runtime_reorder($p),$input)['preview']['previewCheck'],'previewCheck is invariant under JSON object key ordering');
runtime_check(QuickTraceService::analyze($s,$p,$input)['trace']['traceCheck']===QuickTraceService::analyze(runtime_reorder($s),runtime_reorder($p),$input)['trace']['traceCheck'],'traceCheck is invariant under JSON object key ordering');
$reviews=new OrderReviewService($account);$quoted=$reviews->trace($owner,['orderId'=>$done['orderId'],'rawText'=>'01各20']);
$store->update(function($s)use($baseline){$s['parserRuleConfig']['published']=$baseline;$s['parserRuleConfig']['generation']++;return $s;});
runtime_check($store->read()['orders']===$recorded,'rollback preserves existing order selections and rule snapshots');
runtime_check($queue->preview($old)['previewCheck']!==$old['previewCheck'],'rollback to identical rule content does not revive an old preview');
runtime_reject(fn()=>$reviews->save($owner,$done['orderId'],'save-modification',['rawText'=>'01各20','traceCheck'=>$quoted['traceCheck']]),'TRACE_CHANGED','publication change invalidates source modification');
$store->update(function($s)use($reviewState){$s['parserRuleConfig']['published']=ParserRuleConfig::published($reviewState);$s['parserRuleConfig']['generation']++;return $s;});
$before=$store->read();$mutations=new OrderMutationService($account);
runtime_reject(fn()=>$mutations->insertAfter($owner,$done['orderId'],['rawText'=>'待核01各10','requestId'=>'runtime-insert-0001']),'TRACE_UNRESOLVED','direct insertion cannot bypass rule review');
runtime_check($store->read()===$before,'blocked insertion leaves orders and audit unchanged');
$tokenRaw="😀\n澳门 特码 ０１ ０２ 各１０";$tokenTrace=runtime_trace($state,$tokenRaw);$syntax=$tokenTrace['parseResult']['tokens'];
runtime_check(array_column($syntax,'type')===['REGION','PLAY','NUMBER','NUMBER','AMOUNT_BINDER','AMOUNT'],'trace contains parser-owned region play selectors binder and amount tokens');
$numberToken=$syntax[2];runtime_check($numberToken['normalizedText']==='01'&&$numberToken['sourceSpan']['text']==='０１'&&$numberToken['sourceSpan']['start']===9&&$numberToken['sourceSpan']['end']===11,'fullwidth selector token preserves UTF16 range after emoji');
runtime_check($syntax[5]['normalizedText']==='10'&&$syntax[5]['sourceSpan']['text']==='１０','amount token uses the same parser capture and original source');
$aliasTokens=runtime_trace(runtime_state([runtime_rule('PLAY_ALIAS',['自选平码号码'],'PING_MA')]),'自选平码号码 01各10')['parseResult']['tokens'];runtime_check($aliasTokens[0]['type']==='PLAY'&&$aliasTokens[0]['sourceSpan']['text']==='自选平码号码'&&$aliasTokens[0]['normalizedText']==='平码','variable-length play alias token points to original alias');
foreach($syntax as $token){$s=$token['sourceSpan'];runtime_check(mb_convert_encoding(substr(mb_convert_encoding($tokenRaw,'UTF-16LE','UTF-8'),$s['start']*2,($s['end']-$s['start'])*2),'UTF-8','UTF-16LE')===$s['text'],'syntax token source round trips '.$token['type']);}
echo "PASSED $passed parser runtime assertions. Isolated fixture: ".basename($path).PHP_EOL;
