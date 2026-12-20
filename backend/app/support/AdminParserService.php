<?php
namespace app\support;

/** Global workbench. Trials are pure; publishing is one locked state transition. */
final class AdminParserService
{
    public function __construct(private JsonStore $store,private mixed $clock=null) {}
    private function now(): float {return $this->clock?(float)($this->clock)():microtime(true);}
    private static function actor(array $state,string $token): array
    {
        $actor=AdminAuthService::session($state,$token);
        if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AccountException('FORBIDDEN','只有超级管理员可维护全局解析规则',403);
        return $actor;
    }
    private static function fields(array $input,array $allowed): void
    {
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('包含未知参数');
    }
    private static function text(mixed $value,int $max,string $label,bool $empty=false): string
    {
        if(!is_string($value)||mb_strlen($value)>$max||(!$empty&&trim($value)==='')||str_contains($value,"\0"))throw new \InvalidArgumentException($label.'格式或长度无效');
        return trim($value);
    }
    private static function integer(mixed $value,int $min,int $max,string $label): int
    {
        if(!is_int($value)||$value<$min||$value>$max)throw new \InvalidArgumentException($label.'须为 '.$min.' 至 '.$max.' 的整数');return $value;
    }
    private static function boolean(mixed $value,string $label): bool
    {
        if(!is_bool($value))throw new \InvalidArgumentException($label.'须为布尔值');return $value;
    }
    private static function aliases(mixed $value): array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>100)throw new \InvalidArgumentException('别名须为最多100项的字符串数组');
        $out=[];foreach($value as $v){$v=self::text($v,120,'别名');if(in_array($v,$out,true))throw new \InvalidArgumentException('别名不能重复');$out[]=$v;}return $out;
    }
    private static function metadata(array $snapshot): array
    {
        return array_diff_key($snapshot,array_flip(['rules','numberSetMappings','reference']))+['snapshotHash'=>ParserRuleConfig::hash($snapshot)];
    }
    private static function overviewState(array $state,array $c): array
    {
        $gold=$c['goldRun'];
        if($gold&&ParserRuleConfig::digest($gold['binding'])!==ParserRuleConfig::digest(self::binding($state,$c)))$gold=null;
        return ['revision'=>$c['revision'],'generation'=>$c['generation'],'published'=>self::metadata($c['published']),'draft'=>self::metadata($c['draft']),
            'history'=>array_reverse(array_map([self::class,'metadata'],$c['history'])),'rules'=>$c['draft']['rules'],
            'contextualTokenTargets'=>[],'playFamilyTargets'=>[],'playTargets'=>array_map(fn($name,$value)=>['value'=>$value,'label'=>$name],array_keys(PlayRules::codes()),array_values(PlayRules::codes())),
            'goldRun'=>$gold,'diagnostics'=>ParserRuleRuntime::diagnostics($c['draft']),
            'capabilityNote'=>'当前仅开放已实现的字面规则。条件 DSL、玩法族与上下文策略等启用项需通过能力检查后才能试算和发布。'];
    }
    private static function mappingsState(array $state,array $c): array
    {
        $source=ParserRuleConfig::reference($state);$saved=$c['draft']['reference'];
        $zodiacInSync=$saved['year']===$source['year']&&$saved['yearZodiac']===$source['yearZodiac']&&$saved['zodiacRevision']===$source['zodiacRevision']&&ParserRuleConfig::digest($saved['zodiacMappings'])===ParserRuleConfig::digest($source['zodiacMappings']);
        return ['sourceYear'=>$source['year'],'sourceYearZodiac'=>$source['yearZodiac'],'sourcePersisted'=>$source['zodiacRevision']>0,
            'zodiacSource'=>'业务年度生肖配置','waveSource'=>'已核对统一波色基准','zodiacSnapshotInSync'=>$zodiacInSync,'waveSnapshotInSync'=>ParserRuleConfig::digest($saved['waveMappings'])===ParserRuleConfig::digest($source['waveMappings']),
            'zodiacMappings'=>$saved['zodiacMappings'],'waveMappings'=>$saved['waveMappings'],'numberSetMappings'=>$c['draft']['numberSetMappings'],'configRevision'=>$c['revision']];
    }
    private static function source(array $input,int $limit=20000): string
    {
        self::text($input['sourceText']??null,$limit,'原文');return $input['sourceText'];
    }
    public static function parse(array $state,array $snapshot,string $text): array
    {
        $state=ParserRuleRuntime::pin($state);
        $diagnostics=ParserRuleRuntime::diagnostics($snapshot);
        if($diagnostics)return ['sourceText'=>$text,'normalizedText'=>$text,'status'=>'BLOCKED','blockCount'=>0,'betCount'=>0,'totalAmount'=>0,
            'recognizedBetCount'=>0,'recognizedAmount'=>0,'unrecognizedCount'=>1,'clauses'=>[],'warnings'=>$diagnostics,'unresolvedBlocks'=>[],
            'tokens'=>[],'normalizationEdits'=>[],'interpretations'=>[],'interpretationSearchComplete'=>false,'diagnostics'=>$diagnostics];
        // A dedicated neutral profile keeps trials independent of a business account's permissions/odds edits.
        $person=['id'=>'parser_gold','name'=>'解析试算','rules'=>[],'playConfigs'=>PlayConfig::defaults(),'shareRate'=>0,'rebateEnabled'=>true];
        $isolated=ParserRuleConfig::withSnapshot($state,$snapshot);
        try{return QuickTraceService::analyze($isolated,$person,['rawText'=>$text,'defaultLotteryCode'=>'MACAU'])['trace']['parseResult'];}
        catch(QuickParseException $e){return ['sourceText'=>$text,'normalizedText'=>$text,'status'=>'UNSUPPORTED','blockCount'=>0,'betCount'=>0,'totalAmount'=>0,
            'recognizedBetCount'=>0,'recognizedAmount'=>0,'unrecognizedCount'=>1,'clauses'=>[],'warnings'=>[['type'=>$e->errorCode,'message'=>$e->getMessage()]],'unresolvedBlocks'=>[],
            'tokens'=>[],'normalizationEdits'=>[],'interpretations'=>[],'interpretationSearchComplete'=>false];}
    }
    private static function metrics(array $parsed): array
    {
        // Unsupported gold has no executable blocks. Diagnostic blocks remain in the trace itself.
        return ['status'=>$parsed['status'],'blocks'=>$parsed['status']==='UNSUPPORTED'?0:$parsed['blockCount'],'bets'=>$parsed['betCount'],'total'=>$parsed['totalAmount']];
    }
    private static function expected(array $case): array
    {
        return ['status'=>$case['expectedStatus'],'blocks'=>$case['expectedBlocks'],'bets'=>$case['expectedBets'],'total'=>$case['expectedTotal']];
    }
    private static function matches(array $actual,array $expected): bool
    {
        return $actual['status']===$expected['status']&&$actual['blocks']===$expected['blocks']&&$actual['bets']===$expected['bets']&&(int)round($actual['total']*100)===(int)round($expected['total']*100);
    }
    private static function binding(array $state,array $c): array
    {
        $runtime=ParserRuleRuntime::pin($state);
        return ['draftHash'=>ParserRuleConfig::hash($c['draft']),'referenceHash'=>ParserRuleConfig::reference($state)['hash'],
            'activationHash'=>ParserRuleRuntime::activationHash($c['draft'],$runtime['_parserRuntimeNow']),
            'engineVersion'=>ParserRuleRuntime::VERSION,'goldRevision'=>$c['goldRevision'],'goldHash'=>ParserRuleConfig::digest($c['goldCases'])];
    }
    private static function gold(array $state,array $c): array
    {
        $state=ParserRuleRuntime::pin($state);
        $rows=[];$diagnostics=ParserRuleRuntime::diagnostics($c['draft']);$passed=0;$provisional=0;
        foreach($c['goldCases'] as $case)if($case['enabled']){
            $actual=self::metrics(self::parse($state,$c['draft'],$case['sourceText']));$ok=self::matches($actual,self::expected($case));
            if($ok)$passed++;if($case['provisional'])$provisional++;
            $rows[]=$case+['actualStatus'=>$actual['status'],'actualBlocks'=>$actual['blocks'],'actualBets'=>$actual['bets'],'actualTotal'=>$actual['total'],'passed'=>$ok,
                'expectedUnsupported'=>$case['expectedStatus']==='UNSUPPORTED','expectedAmbiguous'=>$case['expectedStatus']==='AMBIGUOUS'];
        }
        $synced=$c['draft']['reference']['hash']===ParserRuleConfig::reference($state)['hash'];
        return ['total'=>count($rows),'passed'=>$passed,'publishable'=>count($rows)>0&&$passed===count($rows)&&!$provisional&&!$diagnostics&&$synced,
            'cases'=>$rows,'diagnostics'=>$diagnostics,'provisionalCount'=>$provisional,'referenceInSync'=>$synced,'binding'=>self::binding($state,$c),'ranAt'=>gmdate(DATE_ATOM)];
    }
    private static function index(array $rows,string $id): int
    {
        foreach($rows as $i=>$row)if((string)$row['id']===$id)return $i;throw new AccountException('NOT_FOUND','记录不存在',404);
    }
    private static function rule(array $input): array
    {
        self::fields($input,['name','category','aliases','conditionJson','resultType','amountScope','priority','enabled','effectiveTime','description']);
        $category=self::text($input['category']??null,80,'规则分类');if(!in_array($category,ParserRuleConfig::CATEGORIES,true))throw new \InvalidArgumentException('规则分类无效');
        $condition=self::text($input['conditionJson']??'{}',4000,'条件 JSON');
        try{$json=json_decode($condition,false,32,JSON_THROW_ON_ERROR);}catch(\JsonException $e){throw new \InvalidArgumentException('条件 JSON 无效');}
        if(!$json instanceof \stdClass)throw new \InvalidArgumentException('条件必须为 JSON 对象');
        $scope=self::text($input['amountScope']??'',40,'金额范围',true);
        if(!in_array($scope,['','EACH_NUMBER','EACH_TAIL','EACH_ZODIAC','EACH_COMBINATION','PACKAGE_TOTAL'],true))throw new \InvalidArgumentException('金额范围无效');
        $effective=self::text($input['effectiveTime']??'',40,'生效时间',true);
        ParserRuleRuntime::effectiveTimestamp($effective);
        $result=self::text($input['resultType']??'',120,'结果类型',true);
        if($category==='REVIEW_WORD'&&($result!=='AMBIGUOUS'||$scope!==''||get_object_vars($json)))throw new \InvalidArgumentException('待复核词结果须为 AMBIGUOUS 且无条件和金额范围');
        if($category==='REJECT_WORD'&&($result!=='UNSUPPORTED'||$scope!==''||get_object_vars($json)))throw new \InvalidArgumentException('拒绝词结果须为 UNSUPPORTED 且无条件和金额范围');
        return ['name'=>self::text($input['name']??null,120,'规则名称'),'category'=>$category,'aliases'=>self::aliases($input['aliases']??null),
            'conditionJson'=>json_encode($json,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'resultType'=>$result,'amountScope'=>$scope,
            'priority'=>self::integer($input['priority']??100,0,10000,'优先级'),'enabled'=>self::boolean($input['enabled']??null,'启用状态'),
            'effectiveTime'=>$effective,'description'=>self::text($input['description']??'',1000,'说明',true)];
    }
    private static function numberSet(array $input): array
    {
        self::fields($input,['propertyKey','displayName','category','numbers','aliases','displayOrder','enabled']);
        $category=self::text($input['category']??null,40,'业务分类');if(!in_array($category,ParserRuleConfig::NUMBER_CATEGORIES,true))throw new \InvalidArgumentException('号码集合分类无效');
        $numbers=$input['numbers']??null;
        if(!is_array($numbers)||!array_is_list($numbers)||!$numbers||count($numbers)>49)throw new \InvalidArgumentException('号码须为非空数组');
        foreach($numbers as $number)self::integer($number,1,49,'号码');
        if(count(array_unique($numbers))!==count($numbers))throw new \InvalidArgumentException('号码不能重复');
        return ['propertyKey'=>self::text($input['propertyKey']??null,80,'条件编号'),'displayName'=>self::text($input['displayName']??null,80,'显示名称'),'category'=>$category,
            'numbers'=>$numbers,'aliases'=>self::aliases($input['aliases']??[]),'displayOrder'=>self::integer($input['displayOrder']??0,0,10000,'排序'),'enabled'=>self::boolean($input['enabled']??null,'启用状态')];
    }
    private static function testCase(array $input,array $snapshot): array
    {
        self::fields($input,['caseKey','category','sourceText','expectedStatus','expectedBlocks','expectedBets','expectedTotal','provisional','enabled','sourceReference']);
        $status=$input['expectedStatus']??null;if(!in_array($status,['CONFIRMED','AMBIGUOUS','UNSUPPORTED'],true))throw new \InvalidArgumentException('预期状态无效');
        $blocks=self::integer($input['expectedBlocks']??0,0,5000,'预期块数');$bets=self::integer($input['expectedBets']??0,0,5000,'预期注数');
        $amount=$input['expectedTotal']??0;
        if((!is_string($amount)&&!is_int($amount)&&!is_float($amount))||!preg_match('/^\d+(?:\.\d{1,2})?$/D',(string)$amount)||(float)$amount>999999999)throw new \InvalidArgumentException('预期金额须为非负两位小数');
        if($status==='UNSUPPORTED'&&($blocks||$bets||(float)$amount!==0.0))throw new \InvalidArgumentException('不支持案例的预期数量和金额须为零');
        if($status==='CONFIRMED'&&(!$blocks||!$bets||(float)$amount<=0))throw new \InvalidArgumentException('已确认案例须有有效块、注数和金额');
        return ['caseKey'=>self::text($input['caseKey']??null,120,'案例编号'),'category'=>self::text($input['category']??null,80,'案例分类'),'sourceText'=>self::source($input,4000),
            'expectedStatus'=>$status,'expectedBlocks'=>$blocks,'expectedBets'=>$bets,'expectedTotal'=>(float)$amount,
            'provisional'=>self::boolean($input['provisional']??false,'暂定状态'),'enabled'=>self::boolean($input['enabled']??true,'启用状态'),
            'sourceReference'=>self::text($input['sourceReference']??'',1000,'来源说明',true),'referenceLotteryYear'=>$snapshot['lotteryYear'],'referenceYearZodiac'=>$snapshot['yearZodiac']];
    }
    private static function repair(array $state,array $c,string $id): array
    {
        $case=$c['goldCases'][self::index($c['goldCases'],$id)];$expected=self::expected($case);$current=self::metrics(self::parse($state,$c['draft'],$case['sourceText']));
        $plan=['testCaseId'=>$id,'title'=>'检查已保存规则','explanation'=>'没有可自动应用的、已验证的规则修复。请先核对原文和预期值。','planType'=>'DIAGNOSTIC_ONLY','category'=>'','amountScope'=>'',
            'expected'=>$expected,'current'=>$current,'projected'=>$current,'projectedMatches'=>self::matches($current,$expected),'applicable'=>false,'evidence'=>['本地诊断；不是源后台自动修复策略'],'draftHash'=>ParserRuleConfig::hash($c['draft'])];
        if($plan['projectedMatches']){$plan['explanation']='当前结果已符合预期，无需修改规则。';return $plan;}
        if(!$case['enabled']||$case['provisional']){$plan['explanation']='请先启用并确认此案例，暂定案例不能驱动自动修复。';return $plan;}
        $disabled=array_filter($c['draft']['rules'],fn($r)=>!$r['enabled']);
        if(count($disabled)>20){$plan['explanation']='停用规则超过20条，请先缩小候选范围。';return $plan;}
        $candidates=[];
        foreach($disabled as $i=>$rule){$copy=$c;$copy['draft']['rules'][$i]['enabled']=true;if(ParserRuleRuntime::diagnostics($copy['draft']))continue;
            $actual=self::metrics(self::parse($state,$copy['draft'],$case['sourceText']));if(self::matches($actual,$expected))$candidates[]=[$i,$rule,$actual];}
        if(count($candidates)!==1){$plan['explanation']=count($candidates)>1?'存在多个可满足此案例的规则，不能自动选择。':$plan['explanation'];return $plan;}
        [$i,$rule,$projected]=$candidates[0];$copy=$c;$copy['draft']['rules'][$i]['enabled']=true;$gold=self::gold($state,$copy);
        $plan=array_replace($plan,['title'=>'启用已保存规则：'.$rule['name'],'planType'=>'ENABLE_EXISTING_RULE','category'=>$rule['category'],'amountScope'=>$rule['amountScope'],
            'ruleId'=>$rule['id'],'projected'=>$projected,'projectedMatches'=>true,'applicable'=>$gold['publishable'],
            'explanation'=>$gold['publishable']?'唯一候选规则使当前案例和全部正式金标通过。应用只改变草稿，仍须另行发布。':'候选可修复当前案例，但其他金标或发布前置条件未通过，不能应用。',
            'evidence'=>['只启用已有停用规则，不创建未知语法','候选规则：'.$rule['id'],'全部金标 '.$gold['passed'].'/'.$gold['total']]]);
        return $plan;
    }
    private function mutate(string $token,string $action,array $input,string $ip,callable $change): array
    {
        $result=[];$this->store->update(function(array $state)use($token,$action,$input,$ip,$change,&$result){
            $actor=self::actor($state,$token);$c=ParserRuleConfig::get($state);
            $revision=self::integer($input['expectedRevision']??null,0,PHP_INT_MAX,'配置版本');$requestId=$input['requestId']??null;
            if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('请求编号无效');
            $key=hash('sha256',$actor['login'].'|'.$requestId);$fingerprint=ParserRuleConfig::digest([$action,$input]);$receipt=$c['receipts'][$key]??null;
            if($receipt){if(!hash_equals($receipt['fingerprint'],$fingerprint))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=$receipt['response'];return $state;}
            if($revision!==$c['revision'])throw new AccountException('PARSER_CONFIG_CHANGED','规则配置已变化，请刷新并核对草稿',409);
            $payload=array_diff_key($input,array_flip(['expectedRevision','requestId']));
            $runtimeState=ParserRuleRuntime::pin($state,$this->now());
            $result=$change($runtimeState,$c,$payload,$actor);$c['revision']++;
            $result['configRevision']=$c['revision'];if(isset($result['revision']))$result['revision']=$c['revision'];
            $kind=explode('/',$action)[0];$target=in_array($kind,['publish','rollback'],true)?$c['published']:$c['draft'];
            $now=gmdate(DATE_ATOM);$audit=['id'=>'parser_audit_'.bin2hex(random_bytes(12)),'ruleSetVersion'=>$target['versionNo'],'summary'=>self::actionLabel($action),
                'actionCode'=>'PARSER_'.strtoupper($kind),'operator'=>$actor['login'],'createdAt'=>$now,'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null,'targetType'=>'PARSER_RULESET',
                'targetSnapshotId'=>$target['id'],'generation'=>$c['generation'],'reason'=>$payload['reason']??null];
            $c['audit'][]=$audit;$c['receipts'][$key]=['fingerprint'=>$fingerprint,'response'=>$result,'createdAt'=>$now];
            $state['parserRuleConfig']=$c;
            $state['adminAudit'][]=['id'=>$audit['id'],'actor'=>$actor['login'],'action'=>$audit['actionCode'],'entityId'=>$c['draft']['id'],
                'before'=>['revision'=>$revision],'after'=>['revision'=>$c['revision'],'generation'=>$c['generation']], 'createdAt'=>$now,'ipAddress'=>$audit['ipAddress']];
            return $state;
        });return $result;
    }
    private static function actionLabel(string $action): string
    {
        return match(explode('/',$action)[0]){'sync'=>'同步年度基准到草稿','number-set'=>'保存快捷条件号码表','rule'=>'保存解析规则草稿','case'=>'保存金标案例','confirm'=>'确认当前解析为金标','gold'=>'运行金标测试','publish'=>'发布解析规则','rollback'=>'回滚发布版本','repair'=>'应用已验证草稿修复',default=>'更新解析配置'};
    }

    public function handle(string $token,string $method,string $path,array $input=[],array $query=[],string $ip=''): array
    {
        $state=ParserRuleRuntime::pin($this->store->read(),$this->now());self::actor($state,$token);$c=ParserRuleConfig::get($state);
        $queryFields=$path==='tryout'?['sourceTable']:(str_starts_with($path,'versions/')?['reason']:[]);self::fields($query,$queryFields);
        if(isset($query['sourceTable'])&&!in_array($query['sourceTable'],['true','false'],true))throw new \InvalidArgumentException('sourceTable 无效');
        if($method==='GET'){
            if($input)throw new \InvalidArgumentException('读取接口不接受请求正文');
            return match($path){''=>self::overviewState($state,$c),'mappings'=>self::mappingsState($state,$c),'audit'=>array_reverse($c['audit']),'gold-tests/cases'=>$c['goldCases'],default=>throw new AccountException('NOT_FOUND','接口不存在',404)};
        }
        if($method==='POST'&&$path==='tryout'){
            self::fields($input,['sourceText']);$text=self::source($input);$old=self::parse($state,$c['published'],$text);$new=self::parse($state,$c['draft'],$text);$differences=[];
            foreach(['status'=>'状态','blockCount'=>'块数','betCount'=>'注数','totalAmount'=>'金额'] as $key=>$label)if($old[$key]!==$new[$key])$differences[]=$label.'：'.$old[$key].' → '.$new[$key];
            if(ParserRuleConfig::digest($old['clauses'])!==ParserRuleConfig::digest($new['clauses']))$differences[]='解析段、选择号码或来源范围有变化';
            $hitIds=array_values(array_unique(array_column($new['ruleHits']??[],'ruleId')));$affected=[];
            foreach($c['draft']['rules'] as $rule)if(in_array($rule['id'],$hitIds,true))$affected[]=$rule['name'];
            return ['oldVersion'=>$old,'newVersion'=>$new,'differences'=>$differences,'affectedRules'=>$affected,
                'diagnostics'=>ParserRuleRuntime::diagnostics($c['draft']),'configRevision'=>$c['revision'],'draftHash'=>ParserRuleConfig::hash($c['draft'])];
        }
        if($method==='POST'&&preg_match('#^gold-tests/cases/([A-Za-z0-9_-]+)/repair-plan$#',$path,$m)){self::fields($input,[]);return self::repair($state,$c,$m[1])+['configRevision'=>$c['revision']];}
        if($method==='POST'&&$path==='reference-snapshots/sync')return $this->mutate($token,'sync',$input,$ip,function($s,&$c,$p){
            self::fields($p,[]);$ref=ParserRuleConfig::reference($s);$defaults=[];
            foreach($ref['numberSets'] as $item)$defaults[$item['key']]=$item;
            $sets=[];foreach($c['draft']['numberSetMappings'] as $row){
                // Only untouched baseline entries follow the annual source. Explicitly edited sets remain user data.
                if($row['updatedAt']===null){$item=$defaults[$row['propertyKey']]??null;if(!$item)continue;$row['numbers']=$item['numbers'];}
                $sets[]=$row;
            }
            $c['draft']['numberSetMappings']=$sets;$c['draft']['reference']=$ref;$c['draft']['lotteryYear']=$ref['year'];$c['draft']['yearZodiac']=$ref['yearZodiac'];$c['goldRun']=null;
            return self::mappingsState($s,$c);
        });
        if($method==='PUT'&&$path==='mappings/number-sets')return $this->mutate($token,'number-set',$input,$ip,function($s,&$c,$p){
            $row=self::numberSet($p);$i=null;foreach($c['draft']['numberSetMappings'] as $n=>$item)if($item['propertyKey']===$row['propertyKey']){$i=$n;break;}
            if($i===null&&count($c['draft']['numberSetMappings'])>=500)throw new \InvalidArgumentException('快捷条件最多500条');
            $row=['id'=>$i===null?'set_'.bin2hex(random_bytes(12)):$c['draft']['numberSetMappings'][$i]['id']]+$row+['updatedAt'=>gmdate(DATE_ATOM)];
            if($i===null)$c['draft']['numberSetMappings'][]=$row;else $c['draft']['numberSetMappings'][$i]=$row;$c['goldRun']=null;return $row;
        });
        if(($method==='POST'&&$path==='rules')||($method==='PUT'&&preg_match('#^rules/([A-Za-z0-9_-]+)$#',$path,$m))){$id=$method==='PUT'?$m[1]:null;
            return $this->mutate($token,'rule/'.($id??'new'),$input,$ip,function($s,&$c,$p)use($id){
                $row=self::rule($p);$i=$id===null?null:self::index($c['draft']['rules'],$id);if($i===null&&count($c['draft']['rules'])>=500)throw new \InvalidArgumentException('规则最多500条');
                $row=['id'=>$id??'rule_'.bin2hex(random_bytes(12)),'ruleSetId'=>$c['draft']['id']]+$row+['updatedAt'=>gmdate(DATE_ATOM)];
                if($i===null)$c['draft']['rules'][]=$row;else $c['draft']['rules'][$i]=$row;$c['goldRun']=null;return $row;
            });
        }
        if(($method==='POST'&&$path==='gold-tests/cases')||($method==='PUT'&&preg_match('#^gold-tests/cases/([A-Za-z0-9_-]+)$#',$path,$m))){$id=$method==='PUT'?$m[1]:null;
            return $this->mutate($token,'case/'.($id??'new'),$input,$ip,function($s,&$c,$p)use($id){
                $row=self::testCase($p,$c['draft']);$i=$id===null?null:self::index($c['goldCases'],$id);if($i===null&&count($c['goldCases'])>=200)throw new \InvalidArgumentException('金标案例最多200条');
                foreach($c['goldCases'] as $item)if($item['caseKey']===$row['caseKey']&&$item['id']!==$id)throw new \InvalidArgumentException('案例编号已存在');
                $row=['id'=>$id??'gold_'.bin2hex(random_bytes(12))]+$row+['updatedAt'=>gmdate(DATE_ATOM)];
                if($i===null)$c['goldCases'][]=$row;else $c['goldCases'][$i]=$row;$c['goldRevision']++;$c['goldRun']=null;return $row;
            });
        }
        if($method==='POST'&&$path==='gold-tests/cases/confirm-parsed')return $this->mutate($token,'confirm',$input,$ip,function($s,&$c,$p){
            self::fields($p,['sourceText']);$text=self::source($p,4000);$parsed=self::parse($s,$c['draft'],$text);
            if($parsed['status']!=='CONFIRMED'||$parsed['unrecognizedCount']||!$parsed['betCount'])throw new AccountException('PARSER_NOT_CONFIRMED','只有完整确认且无未识别片段的解析才能保存为金标',409);
            if(count($c['goldCases'])>=200)throw new \InvalidArgumentException('金标案例最多200条');
            $id='gold_'.bin2hex(random_bytes(12));$row=['id'=>$id]+self::testCase(['caseKey'=>'confirmed-'.substr($id,5),'category'=>'人工确认','sourceText'=>$text,'expectedStatus'=>'CONFIRMED',
                'expectedBlocks'=>$parsed['blockCount'],'expectedBets'=>$parsed['betCount'],'expectedTotal'=>$parsed['totalAmount'],'provisional'=>false,'enabled'=>true,'sourceReference'=>'管理员确认当前草稿解析'],$c['draft'])+['updatedAt'=>gmdate(DATE_ATOM)];
            $c['goldCases'][]=$row;$c['goldRevision']++;$c['goldRun']=null;return $row;
        });
        if($method==='POST'&&$path==='gold-tests')return $this->mutate($token,'gold',$input,$ip,function($s,&$c,$p){self::fields($p,[]);return $c['goldRun']=self::gold($s,$c);});
        if($method==='POST'&&preg_match('#^gold-tests/cases/([A-Za-z0-9_-]+)/repair-plan/apply$#',$path,$m))return $this->mutate($token,'repair/'.$m[1],$input,$ip,function($s,&$c,$p)use($m){
            self::fields($p,[]);$plan=self::repair($s,$c,$m[1]);if(!$plan['applicable'])throw new AccountException('PARSER_REPAIR_UNAVAILABLE',$plan['explanation'],409);
            $i=self::index($c['draft']['rules'],$plan['ruleId']);$c['draft']['rules'][$i]['enabled']=true;$c['draft']['rules'][$i]['updatedAt']=gmdate(DATE_ATOM);$c['goldRun']=self::gold($s,$c);
            return ['plan'=>$plan,'gold'=>$c['goldRun'],'message'=>'已启用草稿规则并重跑金标，生产版本未改变'];
        });
        if($method==='POST'&&$path==='publish')return $this->mutate($token,'publish',$input,$ip,function($s,&$c,$p,$actor){
            self::fields($p,['force','reason']);if(self::boolean($p['force']??false,'强制发布'))throw new AccountException('PARSER_FORCE_UNAVAILABLE','未提供绕过金标的强制发布功能',409);
            $reason=self::text($p['reason']??'',1000,'发布说明',true);$run=$c['goldRun'];
            if(!$run||!$run['publishable']||ParserRuleConfig::digest($run['binding'])!==ParserRuleConfig::digest(self::binding($s,$c)))throw new AccountException('PARSER_GOLD_REQUIRED','请先同步基础快照并通过当前草稿的全部正式金标',409);
            // Re-evaluate under the commit lock; a stale display cannot authorize a publication.
            $run=self::gold($s,$c);if(!$run['publishable'])throw new AccountException('PARSER_GOLD_REQUIRED','当前金标或基础快照未通过',409);
            $snapshot=array_replace($c['draft'],['status'=>'PUBLISHED','publisher'=>$actor['login'],'publishedAt'=>gmdate(DATE_ATOM),'goldPassed'=>$run['passed'],'goldTotal'=>$run['total'],'reason'=>$reason]);
            $c['published']=$snapshot;$c['history'][]=$snapshot;$c['generation']++;$next=max(array_column($c['history'],'versionNo'))+1;
            $c['draft']=array_replace($snapshot,['id'=>'rules_draft_'.$next,'versionNo'=>$next,'name'=>'规则草稿 v'.$next,'status'=>'DRAFT','publisher'=>null,'publishedAt'=>null]);
            foreach($c['draft']['rules'] as &$rule)$rule['ruleSetId']=$c['draft']['id'];unset($rule);$c['goldRun']=null;
            return self::overviewState($s,$c);
        });
        if($method==='POST'&&preg_match('#^versions/([A-Za-z0-9_-]+)/rollback$#',$path,$m)){
            $withReason=$input+['reason'=>$query['reason']??null];if(isset($input['reason']))throw new \InvalidArgumentException('回滚原因请放在查询参数');
            return $this->mutate($token,'rollback/'.$m[1],$withReason,$ip,function($s,&$c,$p,$actor)use($m){
                self::fields($p,['reason']);$reason=self::text($p['reason']??null,1000,'回滚原因');if(mb_strlen($reason)<5)throw new \InvalidArgumentException('回滚原因至少5个字');
                $snapshot=$c['history'][self::index($c['history'],$m[1])];$diagnostics=ParserRuleRuntime::diagnostics($snapshot);
                if($diagnostics)throw new AccountException('PARSER_ROLLBACK_BLOCKED','历史快照包含当前引擎不支持的规则，不能回滚',409);
                $c['published']=$snapshot;$c['generation']++;
                // Keep the current editable draft; rollback never silently destroys unsubmitted work.
                $c['goldRun']=null;$c['lastRollback']=['snapshotId'=>$snapshot['id'],'reason'=>$reason,'operator'=>$actor['login'],'at'=>gmdate(DATE_ATOM),'generation'=>$c['generation']];
                return self::overviewState($s,$c);
            });
        }
        throw new AccountException('METHOD_NOT_ALLOWED','接口或请求方法不支持',405);
    }
}
