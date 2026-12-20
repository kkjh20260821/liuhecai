<?php
namespace app\support;

/** Isolated administrator cases. No operation writes an order, wallet or parser rule. */
final class AdminRegressionService
{
    public function __construct(private JsonStore $store,private mixed $clock=null) {}
    private function now(): float {return $this->clock?(float)($this->clock)():microtime(true);}
    private static function actor(array $s,string $token): array
    {
        $actor=AdminAuthService::session($s,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AccountException('FORBIDDEN','只有超级管理员可维护回归案例',403);return $actor;
    }
    private static function state(array $s): array
    {
        $r=$s['regressionState']??['revision'=>0,'cases'=>[],'jobs'=>[],'receipts'=>[]];
        if(!is_array($r)||!is_int($r['revision']??null)||!is_array($r['cases']??null)||!is_array($r['jobs']??null)||!is_array($r['receipts']??null))throw new \RuntimeException('回归案例状态损坏');return $r;
    }
    private static function fields(array $input,array $allowed): void {if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('包含未知参数');}
    private static function text(mixed $v,int $max,string $label,bool $empty=true,bool $trim=true): string
    {
        if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||mb_strlen($v)>$max||str_contains($v,"\0")||(!$empty&&trim($v)===''))throw new \InvalidArgumentException($label.'格式或长度无效');return $trim?trim($v):$v;
    }
    private static function integer(mixed $v,int $min,int $max,string $label): int
    {
        if(!is_int($v)||$v<$min||$v>$max)throw new \InvalidArgumentException($label.'须为'.$min.'至'.$max.'的整数');return $v;
    }
    private static function queryInt(mixed $v,int $min,int $max,string $label): int
    {
        if(!is_int($v)&&(!is_string($v)||!preg_match('/^\d+$/D',$v)))throw new \InvalidArgumentException($label.'格式无效');return self::integer((int)$v,$min,$max,$label);
    }
    private static function issue(mixed $value,bool $empty=false): string
    {
        if(!is_string($value)||!(($empty&&$value==='')||preg_match('/^\d{7}$/D',$value)))throw new \InvalidArgumentException('期号须为7位数字');return $value;
    }
    private static function market(mixed $v,bool $empty=false): string
    {
        if(!in_array($v,$empty?['','MACAU','HONG_KONG']:['MACAU','HONG_KONG'],true))throw new \InvalidArgumentException('彩种无效');return $v;
    }
    private static function id(mixed $v): string
    {
        if((!is_string($v)&&!is_int($v))||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',(string)$v))throw new \InvalidArgumentException('案例编号无效');return (string)$v;
    }
    private static function caseIndex(array $r,string $id): int
    {
        foreach($r['cases'] as $i=>$case)if($case['id']===$id)return $i;throw new AccountException('REGRESSION_CASE_NOT_FOUND','案例不存在',404);
    }
    private static function revision(array $case,mixed $revision): void
    {
        if(self::integer($revision,1,PHP_INT_MAX,'案例版本')!==$case['revision'])throw new AccountException('REGRESSION_CASE_CHANGED','案例已变化，请刷新并核对未保存内容',409);
    }
    private static function active(array $case): void {if($case['deletedAt']!==null)throw new AccountException('REGRESSION_CASE_DELETED','案例已在回收站，请先恢复',409);}
    private static function contextOf(array $case): array {return ['referenceYear'=>$case['referenceYear'],'yearZodiac'=>$case['yearZodiac']];}
    private static function sameContext(array $a,array $b): bool {return ($a['referenceYear']??null)===($b['referenceYear']??null)&&($a['yearZodiac']??null)===($b['yearZodiac']??null);}
    private static function identity(array $s): array
    {
        return ParserRuleConfig::identity($s)+['quickParserVersion'=>QuickParser::VERSION,'quickTraceVersion'=>QuickTraceService::VERSION,'regressionVersion'=>RegressionCaseParser::VERSION];
    }
    private static function sourceHash(array $case): string {return ParserRuleConfig::digest([$case['rawText'],$case['lotteryCode']]);}
    private static function runById(array $case,?string $id): ?array
    {
        if($id===null)return null;foreach($case['runs'] as $run)if($run['id']===$id)return $run;return null;
    }
    private static function identityMatches(array $s,array $run): bool {return ParserRuleConfig::digest(self::identity($s))===ParserRuleConfig::digest($run['parserIdentity']);}
    private static function semanticMatches(array $case,array $run): bool
    {
        return self::sourceHash($case)===$run['sourceHash']&&ParserRuleConfig::digest($case['expected'])===$run['expectedHash']&&self::sameContext(self::contextOf($case),$run['context']);
    }
    private static function applicable(array $s,array $case,?array $run): bool
    {
        return $run!==null&&($case['latestRunId']??null)===$run['id']&&($case['latestApplicableRevision']??null)===$case['revision']&&!($run['stale']??false)&&self::semanticMatches($case,$run)&&self::identityMatches($s,$run);
    }
    private static function workflow(array $s,array $case): string
    {
        if($case['deletedAt']!==null)return 'DELETED';$latest=self::runById($case,$case['latestRunId']);$valid=self::applicable($s,$case,$latest);
        if($case['auditState']==='PENDING')return 'PENDING';
        if($valid&&$latest['outcome']==='FAILED')return 'INCORRECT';
        if($valid&&$latest['outcome']==='PASSED'&&in_array($case['auditState'],['INCORRECT','UNCERTAIN'],true)){
            $accepted=self::runById($case,$case['fixedRunId']);
            return $accepted&&self::semanticMatches($case,$accepted)&&self::identityMatches($s,$accepted)?'FIXED':'VERIFY';
        }
        if($case['auditState']==='CORRECT'){
            $confirmed=self::runById($case,$case['correctRunId']);
            return $confirmed&&self::identityMatches($s,$confirmed)&&self::sourceHash($case)===$confirmed['sourceHash']&&self::sameContext(self::contextOf($case),$confirmed['context'])?'CORRECT':'UNCERTAIN';
        }
        return $case['auditState'];
    }
    private static function view(array $s,array $case,bool $full=true): array
    {
        $latest=self::runById($case,$case['latestRunId']);$stale=$latest!==null&&!self::applicable($s,$case,$latest);
        $out=$case;$out['workflowState']=self::workflow($s,$case);$out['latestParseStatus']=$latest?($latest['parseResult']['status']??'ERROR'):'NOT_RUN';
        $out['latestParsedAt']=$latest['createdAt']??null;$out['latestOutcome']=$latest?($stale?'STALE':$latest['outcome']):null;$out['latestStale']=$stale;
        unset($out['latestApplicableRevision'],$out['importKey']);
        if($full){$out['runs']=array_reverse($case['runs']);$out['events']=array_reverse($case['events']);}
        else unset($out['runs'],$out['events'],$out['expected'],$out['sourceEvidence']);return $out;
    }
    private static function event(array $s,array &$case,string $type,array $actor): void
    {
        $case['events'][]=['id'=>'event_'.bin2hex(random_bytes(10)),'eventType'=>$type,'revision'=>$case['revision'],'operatorId'=>$actor['id']??$actor['login'],'createdAt'=>gmdate(DATE_ATOM),
            'snapshot'=>['workflowState'=>self::workflow($s,$case),'auditState'=>$case['auditState'],'category'=>$case['category'],'reviewNote'=>$case['reviewNote'],'expectedNote'=>$case['expectedNote'],
                'expected'=>$case['expected'],'referenceYear'=>$case['referenceYear'],'yearZodiac'=>$case['yearZodiac'],'gold'=>$case['gold'],'deletedAt'=>$case['deletedAt']]];
    }
    private static function context(array $s): array
    {
        $published=ParserRuleConfig::published($s);return ['referenceYear'=>$published['lotteryYear'],'yearZodiac'=>$published['yearZodiac'],'ruleVersion'=>self::ruleVersion(self::identity($s)),
            'issues'=>['MACAU'=>IssueCatalog::market($s,'MACAU')['current'],'HONG_KONG'=>IssueCatalog::market($s,'HONGKONG')['current']], 'comparisonScope'=>RegressionCaseParser::SCOPE];
    }
    private static function ruleVersion(array $identity): string {return $identity['engineVersion'].':'.$identity['generation'].':'.$identity['snapshotHash'].':'.($identity['activationHash']??'unknown').':'.($identity['quickParserVersion']??'unknown').':'.($identity['quickTraceVersion']??'unknown').':'.($identity['regressionVersion']??'unknown');}
    private static function create(array $s,array $p,array $actor,?array $evidence=null): array
    {
        $raw=self::text($p['rawText']??null,60000,'原文',false,false);$market=self::market($p['lotteryCode']??null);$issue=self::issue($p['issueNumber']??'',true);
        $year=$issue!==''?(int)substr($issue,0,4):self::context($s)['referenceYear'];if($year<1900||$year>2100)throw new \InvalidArgumentException('案例年份须在1900至2100之间');
        $now=gmdate(DATE_ATOM);$case=['id'=>'reg_'.bin2hex(random_bytes(12)),'revision'=>1,'rawText'=>$raw,'lotteryCode'=>$market,'issueNumber'=>$issue,
            'sourceAccount'=>self::text($p['sourceAccount']??'',191,'来源账号'),'category'=>self::text($p['category']??'',64,'类别'),'reviewNote'=>self::text($p['reviewNote']??'',8000,'意见'),
            'expectedNote'=>'','expected'=>null,'referenceYear'=>$year,'yearZodiac'=>ZodiacConfig::read($s,$year)['yearZodiac'],'auditState'=>'PENDING','gold'=>false,'deletedAt'=>null,
            'sourceEvidence'=>$evidence,'sourceErrorMessage'=>$evidence['record']['errorMessage']??null,'createdAt'=>$now,'updatedAt'=>$now,'runs'=>[],'events'=>[],
            'latestRunId'=>null,'latestApplicableRevision'=>null,'fixedRunId'=>null,'correctRunId'=>null,'importKey'=>null];
        self::event($s,$case,$evidence===null?'CREATED':'IMPORTED',$actor);return $case;
    }
    private static function perform(array $s,array $case,array $context,array $snapshot,array $identity): array
    {
        try{$run=RegressionCaseParser::execute($s,$case,$context,$snapshot);}
        catch(\Throwable $e){$run=['parseResult'=>null,'actual'=>null,'expected'=>$case['expected'],'comparisonComplete'=>false,'comparisonScope'=>RegressionCaseParser::SCOPE,
            'differences'=>['解析执行异常：'.$e->getMessage()],'outcome'=>'ERROR','errorCode'=>'PARSER_EXECUTION_ERROR'];}
        return ['id'=>'run_'.bin2hex(random_bytes(12)),'caseId'=>$case['id'],'caseRevision'=>$case['revision'],'createdAt'=>gmdate(DATE_ATOM),'ruleVersion'=>self::ruleVersion($identity),
            'parserIdentity'=>$identity,'context'=>$context,'sourceHash'=>self::sourceHash($case),'expectedHash'=>ParserRuleConfig::digest($case['expected']),'stale'=>false]+$run;
    }
    private static function appendRun(array &$case,array $run,array $s,bool $stale=false): array
    {
        if($stale){$run['observedOutcome']=$run['outcome'];$run['outcome']='STALE';$run['stale']=true;$run['differences'][]='案例或发布版本已变化，本次历史结果不更新当前状态';}
        $case['runs'][]=$run;
        if(!$stale){$case['latestRunId']=$run['id'];$case['latestApplicableRevision']=self::semanticMatches($case,$run)?$case['revision']:null;$case['updatedAt']=gmdate(DATE_ATOM);}
        return $run;
    }
    private function mutate(string $token,string $action,array $input,array $query,string $ip,bool $global,callable $fn): array
    {
        $result=[];$this->store->update(function(array $s)use($token,$action,$input,$query,$ip,$global,$fn,&$result){
            $actor=self::actor($s,$token);$r=self::state($s);$requestId=$input['requestId']??null;
            if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('请求编号无效');
            $key=hash('sha256',$actor['login'].'|'.$requestId);$hash=ParserRuleConfig::digest([$action,$input,$query]);$receipt=$r['receipts'][$key]??null;
            if($receipt){if($receipt['hash']!==$hash)throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=$receipt['response'];return $s;}
            if($global&&self::integer($input['expectedRevision']??null,0,PHP_INT_MAX,'列表版本')!==$r['revision'])throw new AccountException('REGRESSION_STATE_CHANGED','案例列表已变化，请刷新后核对操作',409);
            $p=array_diff_key($input,array_flip($global?['requestId','expectedRevision']:['requestId']));$result=$fn(ParserRuleRuntime::pin($s,$this->now()),$r,$p,$actor);$r['revision']++;$result['stateRevision']=$r['revision'];
            $r['receipts'][$key]=['hash'=>$hash,'response'=>$result,'createdAt'=>gmdate(DATE_ATOM)];$s['regressionState']=$r;
            $s['adminAudit'][]=['id'=>'reg_audit_'.bin2hex(random_bytes(10)),'actor'=>$actor['login'],'action'=>'REGRESSION_'.strtoupper(explode('/',$action)[0]?:'CREATE'),
                'entityId'=>$result['id']??$result['progressId']??null,'before'=>['revision'=>$r['revision']-1],'after'=>['revision'=>$r['revision']],
                'createdAt'=>gmdate(DATE_ATOM),'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];return $s;
        });return $result;
    }
    private static function listing(array $s,array $r,array $query): array
    {
        self::fields($query,['issueNumber','keyword','lotteryCode','reviewState','page','pageSize']);$issue=$query['issueNumber']??'';
        if($issue!=='UNSPECIFIED')self::issue($issue,true);$market=self::market($query['lotteryCode']??'',true);$keyword=self::text($query['keyword']??'',200,'关键词');$filter=$query['reviewState']??'';
        if(!in_array($filter,['','PENDING','INCORRECT','VERIFY','FIXED','CORRECT','UNCERTAIN','GOLD','DELETED'],true))throw new \InvalidArgumentException('审核筛选无效');
        $page=self::queryInt($query['page']??1,1,1000000,'页码');$size=self::queryInt($query['pageSize']??20,1,100,'每页条数');
        $summary=['total'=>0,'pending'=>0,'incorrect'=>0,'verify'=>0,'fixed'=>0,'correct'=>0,'uncertain'=>0];$rows=[];$issues=[];
        foreach(array_reverse($r['cases']) as $case){$issues[$case['issueNumber']?:'UNSPECIFIED']=true;
            if($issue!==''&&($issue==='UNSPECIFIED'?$case['issueNumber']!=='':$case['issueNumber']!==$issue))continue;
            if($market!==''&&$case['lotteryCode']!==$market)continue;
            if($keyword!==''&&mb_stripos(implode('\n',[$case['id'],$case['rawText'],$case['sourceAccount'],$case['category'],$case['reviewNote'],$case['expectedNote']]),$keyword)===false)continue;
            $row=self::view($s,$case,false);if($case['deletedAt']===null){$summary['total']++;$summary[strtolower($row['workflowState'])]++;}
            if($filter==='DELETED'?$case['deletedAt']===null:$case['deletedAt']!==null)continue;
            if($filter==='GOLD'&&!$case['gold'])continue;if(!in_array($filter,['','GOLD','DELETED'],true)&&$row['workflowState']!==$filter)continue;$rows[]=$row;
        }
        $issues=array_map('strval',array_keys($issues));rsort($issues,SORT_STRING);return ['revision'=>$r['revision'],'items'=>array_slice($rows,($page-1)*$size,$size),'page'=>$page,'pageSize'=>$size,'total'=>count($rows),'issues'=>$issues,'summary'=>$summary];
    }
    private static function publicJob(array $job): array {return array_diff_key($job,array_flip(['cases','published','parserIdentity','actor']));}
    private static function importPreview(array $s,string $issue): array
    {
        $rows=[];foreach(AccountDirectory::all($s) as $account){if(!in_array($account['login'],['cc133','cc133@qq.com'],true))continue;
            $business=AccountStore::snapshot($s,$account['id']);foreach($business['orders'] as $order){if(($order['status']??null)==='DELETED'||($order['issueNumber']??null)!==$issue)continue;
                $raw=$order['sourceRawText']??$order['rawText']??null;if(!is_string($raw)||trim($raw)==='')continue;
                $market=$order['lotteryCode']==='HONGKONG'?'HONG_KONG':$order['lotteryCode'];if(!in_array($market,['MACAU','HONG_KONG'],true))continue;
                $rows[]=['id'=>(string)$order['id'],'rawText'=>$raw,'lotteryCode'=>$market,'issueNumber'=>$issue,'errorMessage'=>$order['errorMessage']??null];
            }
        }
        if(count($rows)>200)throw new AccountException('REGRESSION_IMPORT_LIMIT','本期超过200条，请分批使用导出文件迁入',422);
        return ['sourceUrl'=>'local://accounts/cc133','account'=>'cc133@qq.com','rows'=>$rows];
    }
    public function handle(string $token,string $method,string $path,array $input=[],array $query=[],string $ip=''): array
    {
        $s=ParserRuleRuntime::pin($this->store->read(),$this->now());self::actor($s,$token);$r=self::state($s);
        if($method==='GET'){
            if($input)throw new \InvalidArgumentException('读取接口不接受正文');
            if($path==='')return self::listing($s,$r,$query);
            if($path==='import-preview'){self::fields($query,['issue']);return self::importPreview($s,self::issue($query['issue']??null));}
            self::fields($query,[]);if($path==='context')return self::context($s);if($path==='options')return RegressionCaseParser::options();
            if(preg_match('#^progress/([A-Za-z0-9_-]+)$#',$path,$m)){if(!isset($r['jobs'][$m[1]]))throw new AccountException('REGRESSION_JOB_NOT_FOUND','回归作业不存在',404);return self::publicJob($r['jobs'][$m[1]]);}
            if(preg_match('/^[A-Za-z0-9_-]+$/D',$path))return self::view($s,$r['cases'][self::caseIndex($r,$path)]);
            throw new AccountException('NOT_FOUND','接口不存在',404);
        }
        if($method!=='POST')throw new AccountException('METHOD_NOT_ALLOWED','接口方法不支持',405);
        self::fields($query,$path==='run-period'?['progressId']:[]);
        if($path==='')return $this->mutate($token,'create',$input,$query,$ip,true,function($s,&$r,$p,$actor){self::fields($p,['rawText','lotteryCode','issueNumber','sourceAccount','category','reviewNote']);$case=self::create($s,$p,$actor);$r['cases'][]=$case;return self::view($s,$case);});
        if(preg_match('#^([A-Za-z0-9_-]+)/inspect$#',$path,$m))return $this->mutate($token,'inspect/'.$m[1],$input,$query,$ip,false,function($s,&$r,$p)use($m){
            self::fields($p,['referenceYear','yearZodiac']);$context=RegressionCaseParser::context($p);$i=self::caseIndex($r,$m[1]);self::active($r['cases'][$i]);$case=&$r['cases'][$i];
            return self::appendRun($case,self::perform($s,$case,$context,ParserRuleConfig::published($s),self::identity($s)),$s);
        });
        if($path==='runs')return $this->mutate($token,'runs',$input,$query,$ip,false,function($s,&$r,$p){
            self::fields($p,['caseIds']);$ids=$p['caseIds']??null;if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>200)throw new \InvalidArgumentException('每次请选择1至200个案例');$ids=array_map([self::class,'id'],$ids);if(count(array_unique($ids))!==count($ids))throw new \InvalidArgumentException('案例编号不能重复');
            $indexes=[];foreach($ids as $id){$i=self::caseIndex($r,$id);self::active($r['cases'][$i]);$indexes[]=$i;}$items=[];$snapshot=ParserRuleConfig::published($s);$identity=self::identity($s);
            foreach($indexes as $i){$case=&$r['cases'][$i];$items[]=self::appendRun($case,self::perform($s,$case,self::contextOf($case),$snapshot,$identity),$s);unset($case);}return ['total'=>count($items),'items'=>$items];
        });
        if(preg_match('#^([A-Za-z0-9_-]+)/audit$#',$path,$m))return $this->mutate($token,'audit/'.$m[1],$input,$query,$ip,false,function($s,&$r,$p,$actor)use($m){
            self::fields($p,['revision','decision','category','note','expectedNote','context','expected','runId']);$i=self::caseIndex($r,$m[1]);$case=&$r['cases'][$i];self::active($case);self::revision($case,$p['revision']??null);
            $decision=$p['decision']??null;if(!in_array($decision,['PENDING','INCORRECT','CORRECT','UNCERTAIN'],true))throw new \InvalidArgumentException('人工审核结论无效');
            $note=self::text($p['note']??'',8000,'意见',$decision==='PENDING');$expected=RegressionCaseParser::expected($p['expected']??null);$context=$p['context']??null;
            if($expected!==null&&$context===null)throw new \InvalidArgumentException('详细预期须明确年份和生肖');$context=$context===null?self::contextOf($case):RegressionCaseParser::context($context);
            $runId=isset($p['runId'])?self::id($p['runId']):null;$run=self::runById($case,$runId);
            if($decision==='CORRECT'&&(!$run||!$run['parseResult']||$runId!==$case['latestRunId']||!self::sameContext($run['context'],$context)||$run['sourceHash']!==self::sourceHash($case)||!self::identityMatches($s,$run)||($run['caseRevision']!==$case['revision']&&!self::applicable($s,$case,$run))))throw new AccountException('REGRESSION_RUN_STALE','请选择当前案例、上下文和发布版本的最新解析，再确认解析正确',409);
            $latest=self::runById($case,$case['latestRunId']);$valid=self::applicable($s,$case,$latest);$changed=ParserRuleConfig::digest($case['expected'])!==ParserRuleConfig::digest($expected)||!self::sameContext(self::contextOf($case),$context);
            $case['expected']=$expected;$case['referenceYear']=$context['referenceYear'];$case['yearZodiac']=$context['yearZodiac'];$case['category']=self::text($p['category']??'',64,'类别');$case['reviewNote']=$note;$case['expectedNote']=self::text($p['expectedNote']??'',8000,'预期说明');$case['auditState']=$decision;
            $case['revision']++;$case['updatedAt']=gmdate(DATE_ATOM);$case['fixedRunId']=null;$case['correctRunId']=$decision==='CORRECT'?$runId:null;
            $case['latestApplicableRevision']=$valid&&!$changed?$case['revision']:null;self::event($s,$case,$changed?'REVIEWED':'AUDITED',$actor);return self::view($s,$case);
        });
        if(preg_match('#^([A-Za-z0-9_-]+)/actions$#',$path,$m))return $this->mutate($token,'actions/'.$m[1],$input,$query,$ip,false,function($s,&$r,$p,$actor)use($m){
            self::fields($p,['revision','action','runId']);$i=self::caseIndex($r,$m[1]);$case=&$r['cases'][$i];self::revision($case,$p['revision']??null);$action=$p['action']??null;
            if(!in_array($action,['ADD_GOLD','REMOVE_GOLD','DELETE','RESTORE','ACCEPT'],true))throw new \InvalidArgumentException('案例动作无效');
            if(isset($p['runId']))self::id($p['runId']);
            if($action!=='RESTORE')self::active($case);elseif($case['deletedAt']===null)throw new AccountException('REGRESSION_NOT_DELETED','案例不在回收站',409);
            $latest=self::runById($case,$case['latestRunId']);$valid=self::applicable($s,$case,$latest);
            if($action==='ADD_GOLD'){if($case['expected']===null||trim($case['reviewNote'])==='')throw new AccountException('REGRESSION_EXPECTED_REQUIRED','请先保存逐项核对的详细预期、年份生肖和意见',409);RegressionCaseParser::context(self::contextOf($case));$case['gold']=true;}
            if($action==='REMOVE_GOLD')$case['gold']=false;
            if($action==='DELETE'){$case['deletedAt']=gmdate(DATE_ATOM);$case['gold']=false;}
            if($action==='RESTORE')$case['deletedAt']=null;
            if($action==='ACCEPT'){
                if(!$valid||$latest['outcome']!=='PASSED'||($p['runId']??null)!==$latest['id']||self::workflow($s,$case)!=='VERIFY')throw new AccountException('REGRESSION_RUN_STALE','只有当前版本最新通过且待验收的案例可确认修复',409);$case['fixedRunId']=$latest['id'];
            }
            $case['revision']++;$case['updatedAt']=gmdate(DATE_ATOM);if($valid)$case['latestApplicableRevision']=$case['revision'];self::event($s,$case,$action,$actor);return self::view($s,$case);
        });
        if($path==='import')return $this->mutate($token,'import',$input,$query,$ip,true,function($s,&$r,$p,$actor){
            if(strlen(json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))>5242880)throw new \InvalidArgumentException('文件超过5MiB，请分批迁入');
            if(!in_array($p['account']??null,['cc133','cc133@qq.com'],true))throw new \InvalidArgumentException('仅支持cc133来源导出文件');$source=self::text($p['sourceUrl']??null,2000,'来源地址',false);
            $rows=$p['rows']??null;if(!is_array($rows)||!array_is_list($rows)||!$rows||count($rows)>200)throw new \InvalidArgumentException('每批迁入1至200条');$new=[];$seen=[];
            foreach($r['cases'] as $case)if($case['importKey'])$seen[$case['importKey']]=true;$skipped=0;
            foreach($rows as $row){if(!is_array($row)||(!is_int($row['id']??null)&&!is_string($row['id']??null))||(is_int($row['id'])&&$row['id']<=0))throw new \InvalidArgumentException('导入记录或来源编号格式无效');$sourceId=self::text((string)$row['id'],191,'来源订单编号',false);$key=ParserRuleConfig::digest([$source,'cc133@qq.com',$sourceId]);
                $pRow=['rawText'=>$row['rawText']??null,'lotteryCode'=>$row['lotteryCode']??null,'issueNumber'=>self::issue($row['issueNumber']??null),'sourceAccount'=>'cc133@qq.com','category'=>'','reviewNote'=>''];
                if(isset($row['errorMessage']))self::text($row['errorMessage'],8000,'来源错误');$evidence=['sourceUrl'=>$source,'account'=>'cc133@qq.com','record'=>$row];$case=self::create($s,$pRow,$actor,$evidence);
                if(isset($seen[$key])){$skipped++;continue;}$seen[$key]=true;$case['importKey']=$key;$new[]=$case;
            }
            $r['cases']=array_merge($r['cases'],$new);return ['imported'=>count($new),'skipped'=>$skipped];
        });
        if($path==='deduplicate')return $this->mutate($token,'deduplicate',$input,$query,$ip,true,function($s,&$r,$p,$actor){
            self::fields($p,['issueNumber','lotteryCode']);$issue=self::issue($p['issueNumber']??null);$market=self::market($p['lotteryCode']??'',true);$groups=[];$removed=0;$protected=0;
            foreach($r['cases'] as $i=>$case)if($case['deletedAt']===null&&$case['issueNumber']===$issue&&($market===''||$case['lotteryCode']===$market)){
                $key=ParserRuleConfig::digest([$issue,$case['lotteryCode'],$case['sourceAccount'],$case['sourceEvidence']['sourceUrl']??null,$case['rawText']]);$groups[$key][]=$i;}
            foreach($groups as $indexes){if(count($indexes)<2)continue;$isProtected=fn($i)=>$r['cases'][$i]['expected']!==null||$r['cases'][$i]['gold']||$r['cases'][$i]['auditState']!=='PENDING'||$r['cases'][$i]['reviewNote']!==''||$r['cases'][$i]['expectedNote']!=='';
                $guarded=array_values(array_filter($indexes,$isProtected));$keep=$guarded[0]??$indexes[0];foreach($indexes as $i){if($i===$keep)continue;if($isProtected($i)){$protected++;continue;}$case=&$r['cases'][$i];$case['deletedAt']=gmdate(DATE_ATOM);$case['gold']=false;$case['revision']++;$case['updatedAt']=gmdate(DATE_ATOM);self::event($s,$case,'DEDUPLICATED_TO_'.$r['cases'][$keep]['id'],$actor);$removed++;unset($case);}}
            return ['issueNumber'=>$issue,'removed'=>$removed,'protected'=>$protected];
        });
        if($path==='run-period')return $this->mutate($token,'run-period',$input,$query,$ip,true,function($s,&$r,$p,$actor)use($query){
            self::fields($p,['issueNumber']);$issue=self::issue($p['issueNumber']??null);$id=$query['progressId']??null;if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$id))throw new \InvalidArgumentException('进度编号无效');
            if(isset($r['jobs'][$id]))throw new AccountException('IDEMPOTENCY_CONFLICT','进度编号已被其他请求使用',409);
            $cases=[];foreach($r['cases'] as $case)if($case['deletedAt']===null&&$case['issueNumber']===$issue)$cases[]=array_diff_key($case,array_flip(['runs','events']));
            if(count($cases)>2000)throw new \InvalidArgumentException('单期回归超过2000条，请分批运行');
            $job=['progressId'=>$id,'issueNumber'=>$issue,'state'=>$cases?'RUNNING':'COMPLETED','total'=>count($cases),'completed'=>0,'confirmed'=>0,'ambiguous'=>0,'unsupported'=>0,'errors'=>0,'passed'=>0,'failed'=>0,'unreviewed'=>0,'stale'=>0,
                'items'=>[],'createdAt'=>gmdate(DATE_ATOM),'updatedAt'=>gmdate(DATE_ATOM),'errorMessage'=>null,'ruleVersion'=>self::ruleVersion(self::identity($s)),'cases'=>$cases,'published'=>ParserRuleConfig::published($s),'parserIdentity'=>self::identity($s),'parserAt'=>$s['_parserRuntimeNow'],
                'actor'=>['login'=>$actor['login'],'credentialVersion'=>$actor['credentialVersion']??1]];$r['jobs'][$id]=$job;return self::publicJob($job);
        });
        throw new AccountException('NOT_FOUND','回归案例接口不存在',404);
    }
    /** One durable case per tick. Root storage serializes competing workers and rolls back failures. */
    public function tick(): void
    {
        $pending=false;foreach(self::state($this->store->read())['jobs'] as $job)if($job['state']==='RUNNING'){$pending=true;break;}if(!$pending)return;
        $this->store->update(function(array $s){$r=self::state($s);
            foreach($r['jobs'] as &$job){if($job['state']!=='RUNNING')continue;
                $credential=$s['adminCredentials'][hash('sha256',$job['actor']['login'])]??null;
                if($credential===null||($credential['status']??'ENABLED')!=='ENABLED'||!in_array('SUPER_ADMIN',$credential['roles']??[],true)||$credential['version']!==$job['actor']['credentialVersion']){$job['state']='FAILED';$job['errorMessage']='创建作业的管理员权限已变化';$job['updatedAt']=gmdate(DATE_ATOM);$r['revision']++;break;}
                $runtimeState=ParserRuleRuntime::pin($s,$this->now());$runtime=self::identity($runtimeState);$codeKeys=['quickParserVersion','quickTraceVersion','regressionVersion','engineVersion'];
                if(array_intersect_key($runtime,array_flip($codeKeys))!=array_intersect_key($job['parserIdentity'],array_flip($codeKeys))){$job['state']='FAILED';$job['errorMessage']='解析代码版本已变化，请重新创建回归作业';$job['updatedAt']=gmdate(DATE_ATOM);$r['revision']++;break;}
                // Every case uses the job's captured activation instant, even after a worker restart.
                // The result is historical/stale if production activated another rule in the meantime.
                if(!isset($job['parserAt'])){$job['state']='FAILED';$job['errorMessage']='作业缺少规则生效时间快照，请重新创建';$job['updatedAt']=gmdate(DATE_ATOM);$r['revision']++;break;}
                $case=$job['cases'][$job['completed']];$run=self::perform(ParserRuleRuntime::pin($s,(float)$job['parserAt']),$case,self::contextOf($case),$job['published'],$job['parserIdentity']);$i=self::caseIndex($r,$case['id']);$current=&$r['cases'][$i];
                $stale=$current['revision']!==$case['revision']||$current['deletedAt']!==null||!self::semanticMatches($current,$run)||!self::identityMatches($runtimeState,$run);
                $run=self::appendRun($current,$run,$s,$stale);unset($current);$job['items'][]=$run;$job['completed']++;
                $parseStatus=$run['parseResult']['status']??'ERROR';$key=['CONFIRMED'=>'confirmed','AMBIGUOUS'=>'ambiguous','UNSUPPORTED'=>'unsupported'][$parseStatus]??'errors';$job[$key]++;
                $outcomeKey=['PASSED'=>'passed','FAILED'=>'failed','UNREVIEWED'=>'unreviewed','STALE'=>'stale'][$run['outcome']]??null;if($outcomeKey)$job[$outcomeKey]++;
                if($job['completed']===$job['total'])$job['state']='COMPLETED';$job['updatedAt']=gmdate(DATE_ATOM);$r['revision']++;break;
            }unset($job);$s['regressionState']=$r;return $s;
        });
    }
}
