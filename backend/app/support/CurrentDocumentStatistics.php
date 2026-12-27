<?php
namespace app\support;

/** Frozen, read-only parsing jobs over retained current-issue originals. No wager mutation. */
final class CurrentDocumentStatistics
{
    public const VERSION='local-current-documents-20261128-v1';
    public function __construct(private JsonStore $store,private mixed $clock=null){}
    private function now():float{return $this->clock?(float)($this->clock)():microtime(true);}
    private static function market(mixed $value):string
    {if($value===''||$value===null||$value==='ALL')return 'ALL';if($value==='HONG_KONG')return 'HONGKONG';if(!is_string($value)||!in_array($value,IssueCatalog::MARKETS,true))throw new \InvalidArgumentException('统计彩种无效');return $value;}
    private static function scope(array $s,string $token):array
    {
        $a=AdminAuthService::session($s,$token);if(!$a)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(in_array('SUPER_ADMIN',$a['roles']??[],true))$owners=array_keys(AccountDirectory::all($s));
        elseif(in_array('ORDER_STATISTICS',$a['permissions']??[],true)&&is_string($a['businessAccountId']??null))$owners=AdminIdentity::descendants($s,$a['businessAccountId'],true);
        else throw new AccountException('FORBIDDEN','当前管理员没有订单统计或组织范围',403);
        sort($owners,SORT_STRING);return ['owners'=>$owners,'key'=>ParserRuleConfig::digest([$a['login'],$owners,in_array('SUPER_ADMIN',$a['roles']??[],true)]),'actor'=>$a['login']];
    }
    private static function collect(array $s,array $owners,string $market,float $now):array
    {
        $sources=[];$contexts=[];$periods=[];$excluded=0;
        foreach($owners as $owner){$account=AccountDirectory::find($s,$owner);if(!$account||isset($account['adminCredentialId']))continue;$snapshot=AccountStore::snapshot($s,$owner);$current=[];
            foreach(IssueCatalog::MARKETS as $code){$catalog=IssueCatalog::market($snapshot,$code);$snapshot['issueCatalog']['markets'][$code]=$catalog;$current[$code]=$catalog['current'];if($market==='ALL'||$market===$code)$periods[$owner.':'.$code]=['ownerId'=>$owner,'account'=>$account['login'],'lotteryCode'=>$code,'issueNumber'=>$current[$code]];}
            unset($snapshot['lotteryManagement'],$snapshot['issueSettings']);$parserState=array_intersect_key($snapshot,array_flip(['issueCatalog','zodiacConfigs','parserRuleConfig']));$parserState=ParserRuleRuntime::pin($parserState,$now);$contextIdentity=ParserRuleConfig::identity($parserState,$now);$linked=[];
            $add=function(string $key,array $row,string $code,string $issue,string $text)use(&$sources,&$contexts,$owner,$account,$snapshot,$parserState,$contextIdentity){
                if(mb_strlen($text)>60000)throw new AccountException('DOCUMENT_TOO_LARGE','留存原文超过60000字，无法提交完整统计',422);
                $personId=(string)($row['salespersonId']??'manager');$person=null;foreach($snapshot['salespersons'] as $p)if((string)$p['id']===$personId){$person=$p;break;}
                $fallbackPlay=$row['sourceFallbackPlayCode']??$row['input']['fallbackPlayCode']??'TE_MA';
                $contextKey=ParserRuleConfig::digest([$owner,$person,$personId,$code,$issue,$fallbackPlay,$parserState['issueCatalog'],$parserState['zodiacConfigs']??[],$contextIdentity]);
                $contexts[$contextKey]=['state'=>$parserState,'person'=>$person,'fallbackPlayCode'=>$fallbackPlay,'lotteryCode'=>$code,'issueNumber'=>$issue];
                if(isset($sources[$key])){if($sources[$key]['rawText']!==$text||$sources[$key]['contextKey']!==$contextKey)throw new AccountException('DOCUMENT_SOURCE_CONFLICT','同来源批次原文或业务员上下文不一致，须先核对',409);$sources[$key]['orderIds'][]=$row['id'];return;}
                $sources[$key]=['id'=>hash('sha256',$key),'ownerId'=>$owner,'account'=>$account['login'],'salespersonId'=>$personId,'salesperson'=>$row['salespersonName']??$person['name']??'未知业务员','lotteryCode'=>$code,'issueNumber'=>$issue,'rawText'=>$text,'createdAt'=>$row['createdAt']??null,'status'=>$row['status']??null,'orderIds'=>isset($row['id'])?[$row['id']]:[],'taskId'=>$row['taskId']??$row['quickTaskId']??null,'contextKey'=>$contextKey];
            };
            foreach($snapshot['orders'] as $o){if(!OrderLedger::owned($o,$owner)||!OrderLedger::active($o))continue;$code=$o['lotteryCode']??'MACAU';if(!isset($current[$code])||($market!=='ALL'&&$market!==$code)||($o['issueNumber']??null)!==$current[$code])continue;
                if(is_string($o['quickTaskId']??null))$linked[$o['quickTaskId']]=true;$raw=$o['rawText']??null;if(!is_string($raw)||trim($raw)===''){$excluded++;continue;}
                $source=$owner.':'.$code.':'.$o['issueNumber'].':'.($o['sourceBatchId']??$o['id']);$add($source,$o,$code,$o['issueNumber'],$raw);
            }
            foreach($snapshot['quickTasks'] as $t){if(isset($linked[$t['taskId']??''])||($t['ownerId']??$owner)!==$owner)continue;$input=$t['input']??[];$code=self::market($input['sourceLotteryCode']??$input['fallbackLotteryCode']??'MACAU');if($code==='ALL'||($market!=='ALL'&&$market!==$code)||($input['sourceIssueNumber']??null)!==$current[$code])continue;$raw=$t['rawText']??null;if(!is_string($raw)||trim($raw)===''){$excluded++;continue;}$add($owner.':task:'.$t['taskId'],$t,$code,$current[$code],$raw);}
        }
        ksort($sources,SORT_STRING);ksort($contexts,SORT_STRING);ksort($periods,SORT_STRING);if(count($sources)>20000)throw new AccountException('DOCUMENT_SCOPE_TOO_LARGE','单次统计最多20000份来源单',422);
        $documents=[];foreach($sources as $source){$key=hash('sha256',$source['rawText']);if(!isset($documents[$key]))$documents[$key]=['id'=>$key,'rawText'=>$source['rawText'],'sources'=>[],'contexts'=>[]];$documents[$key]['sources'][]=$source;$documents[$key]['contexts'][$source['contextKey']]=true;}
        if(count($documents)>5000)throw new AccountException('DOCUMENT_SCOPE_TOO_LARGE','单次统计最多5000种不同原文',422);
        $digestContexts=[];foreach($contexts as $key=>$context)$digestContexts[$key]=[$context['lotteryCode'],$context['issueNumber'],$context['person'],ParserRuleConfig::identity($context['state'],$now)];
        return ['documents'=>array_values($documents),'contexts'=>$contexts,'periods'=>array_values($periods),'excludedManualOrders'=>$excluded,'sourceCount'=>count($sources),'inputHash'=>ParserRuleConfig::digest([self::VERSION,$sources,$digestContexts,$periods,$excluded])];
    }
    private function view(array $s,array $job,array $scope):array
    {
        if($job['scopeKey']!==$scope['key'])throw new AccountException('DOCUMENT_RUN_NOT_FOUND','统计任务不存在或不在当前授权范围',404);
        $public=array_intersect_key($job,array_flip(['id','lotteryCode','status','progress','createdAt','updatedAt','finishedAt','error','result','resultId','revision']));
        try{$live=self::collect($s,$scope['owners'],$job['lotteryCode'],$this->now());$public['stale']=$live['inputHash']!==$job['inputHash'];}
        catch(AccountException|\InvalidArgumentException $e){$public['stale']=true;$public['staleReason']=['code'=>$e instanceof AccountException?$e->errorCode:'INVALID_CURRENT_SOURCE','message'=>$e->getMessage()];}
        return $public;
    }
    public function latest(string $token,string $market):array
    {$s=$this->store->read();$scope=self::scope($s,$token);$id=$s['currentDocumentSlots'][$scope['key'].':'.$market]??null;$job=$s['currentDocumentRuns'][$id]??null;return $job?$this->view($s,$job,$scope):['status'=>'NOT_STARTED','id'=>null,'result'=>null,'stale'=>false];}
    public function detail(string $token,string $id):array
    {$s=$this->store->read();$scope=self::scope($s,$token);$job=$s['currentDocumentRuns'][$id]??null;if(!$job)throw new AccountException('DOCUMENT_RUN_NOT_FOUND','统计任务不存在',404);return $this->view($s,$job,$scope);}
    public function submit(string $token,string $market,?string $requestId):array
    {
        if($requestId!==null&&!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('统计请求键无效');$result=null;
        $this->store->update(function($s)use($token,$market,$requestId,&$result){$scope=self::scope($s,$token);$slot=$scope['key'].':'.$market;
            if($requestId!==null)foreach($s['currentDocumentRuns']??[] as $job)if($job['scopeKey']===$scope['key']&&isset($job['requestKeys'][$requestId])){if($job['lotteryCode']!==$market)throw new AccountException('IDEMPOTENCY_CONFLICT','同一请求键不能用于另一统计范围',409);$result=$this->view($s,$job,$scope);return $s;}
            $prior=$s['currentDocumentRuns'][$s['currentDocumentSlots'][$slot]??'']??null;
            if($prior&&$prior['status']==='RUNNING'){if($requestId!==null)$s['currentDocumentRuns'][$prior['id']]['requestKeys'][$requestId]=true;$result=$this->view($s,$prior,$scope);return $s;}
            $now=$this->now();$input=self::collect($s,$scope['owners'],$market,$now);$id='docstat_'.bin2hex(random_bytes(12));$job=$input+['id'=>$id,'lotteryCode'=>$market,'scopeKey'=>$scope['key'],'owners'=>$scope['owners'],'actor'=>$scope['actor'],'status'=>'RUNNING','revision'=>1,'createdAt'=>IssueDeletionScope::iso($now),'updatedAt'=>IssueDeletionScope::iso($now),'finishedAt'=>null,'snapshotAt'=>$now,'progress'=>['stage'=>'QUEUED','completed'=>0,'total'=>count($input['documents']),'currentCharacters'=>null,'cacheHits'=>0,'parsedContexts'=>0],'error'=>null,'result'=>null,'resultId'=>null,'results'=>[],'requestKeys'=>$requestId!==null?[$requestId=>true]:[]];
            $s['currentDocumentRuns'][$id]=$job;$s['currentDocumentSlots'][$slot]=$id;$result=$this->view($s,$job,$scope);return $s;
        });return $result;
    }
    private static function parse(array $context,string $raw):array
    {
        if(!$context['person'])return ['category'=>'SYSTEM_FAILURE','status'=>'PARSER_FAILURE','betCount'=>0,'totalAmount'=>null,'plays'=>[],'reasons'=>['SALESPERSON_NOT_FOUND'],'issues'=>[['reason'=>'SALESPERSON_NOT_FOUND','message'=>'来源业务员配置已不存在']]];
        try{$trace=QuickTraceService::analyze($context['state'],$context['person'],['rawText'=>$raw,'fallbackPlayCode'=>$context['fallbackPlayCode']??'TE_MA','defaultLotteryCode'=>$context['lotteryCode'],'issueNumber'=>$context['issueNumber']],60000)['trace'];$p=$trace['parseResult'];$plays=array_values(array_unique(array_column($p['clauses'],'playName')));$issues=[];
            foreach($p['unresolvedBlocks'] as $block)$issues[]=['reason'=>$block['reason']??'UNKNOWN_CONTENT','message'=>$block['message']??'未完成解析','sourceSpan'=>$block['sourceSpan']??null];foreach($p['warnings'] as $warning)$issues[]=['reason'=>$warning['type']??'REVIEW','message'=>$warning['message']??'需核对','sourceSpan'=>$warning['sourceSpan']??null];
            $category=$trace['saveable']?'NORMAL':($trace['executableBetCount']>0?'REVIEW':($plays?'ERROR':'UNRECOGNIZED'));
            return ['category'=>$category,'status'=>$p['status'],'betCount'=>$trace['executableBetCount'],'totalAmount'=>$trace['executableTotal'],'plays'=>$plays,'reasons'=>array_values(array_unique(array_column($issues,'reason'))),'issues'=>$issues,'canonicalCommands'=>$trace['canonicalCommands'],'ruleSetVersion'=>$trace['ruleSetVersion']];
        }catch(\Throwable $e){return ['category'=>'SYSTEM_FAILURE','status'=>'PARSER_FAILURE','betCount'=>0,'totalAmount'=>null,'plays'=>[],'reasons'=>[$e instanceof QuickParseException?$e->errorCode:'PARSER_FAILURE'],'issues'=>[['reason'=>$e instanceof QuickParseException?$e->errorCode:'PARSER_FAILURE','message'=>$e instanceof QuickParseException?$e->getMessage():'本地解析运行失败，原单未变更']]];}
    }
    private static function combine(array $doc,array $outcomes):array
    {
        $first=reset($outcomes);$signatures=array_unique(array_map(fn($r)=>ParserRuleConfig::digest(array_intersect_key($r,array_flip(['category','status','betCount','totalAmount','plays','reasons','canonicalCommands']))),$outcomes));$category=$first['category'];$issues=[];$plays=[];$reasons=[];
        foreach($outcomes as $r){$issues=array_merge($issues,$r['issues']);$plays=array_merge($plays,$r['plays']);$reasons=array_merge($reasons,$r['reasons']);}
        if(count($signatures)>1){$category=in_array('SYSTEM_FAILURE',array_column($outcomes,'category'),true)?'SYSTEM_FAILURE':'REVIEW';$reasons[]='CONTEXT_CONFLICT';$issues[]=['reason'=>'CONTEXT_CONFLICT','message'=>'相同原文在不同账号、期次或业务员配置下的解析结果不同，请逐一核对'];}
        return ['id'=>$doc['id'],'rawText'=>$doc['rawText'],'sourceCount'=>count($doc['sources']),'sources'=>$doc['sources'],'quality'=>['category'=>$category,'issues'=>$issues],'status'=>$first['status'],'plays'=>array_values(array_unique($plays)),'reasons'=>array_values(array_unique($reasons)),'betCount'=>count($signatures)===1?$first['betCount']:null,'totalAmount'=>count($signatures)===1?$first['totalAmount']:null,'contexts'=>$outcomes];
    }
    private static function aggregate(array $job):array
    {
        $quality=['normal'=>0,'review'=>0,'errors'=>0,'systemFailures'=>0,'unrecognized'=>0];$keys=['NORMAL'=>'normal','REVIEW'=>'review','ERROR'=>'errors','SYSTEM_FAILURE'=>'systemFailures','UNRECOGNIZED'=>'unrecognized'];$plays=[];$reasons=[];
        foreach($job['results'] as $r){$quality[$keys[$r['quality']['category']]]++;foreach($r['plays'] as $p)$plays[$p]=($plays[$p]??0)+1;foreach($r['reasons'] as $p)$reasons[$p]=($reasons[$p]??0)+1;}
        return ['periods'=>$job['periods'],'quality'=>$quality,'sourceDocuments'=>$job['sourceCount'],'uniqueDocuments'=>count($job['documents']),'duplicatesRemoved'=>$job['sourceCount']-count($job['documents']),'excludedManualOrders'=>$job['excludedManualOrders'],'playStatistics'=>$plays,'reasonStatistics'=>$reasons,'scope'=>['basis'=>'LOCAL_RETAINED_CURRENT_ORIGINALS','deduplication'=>'EXACT_RAW_TEXT_WITH_CONTEXT_VARIANTS','classificationVersion'=>self::VERSION,'snapshotAt'=>IssueDeletionScope::iso($job['snapshotAt']),'mutatesOrders'=>false,'humanCorrectnessProven'=>false]];
    }
    public function tick():void
    {
        $id=null;foreach($this->store->read()['currentDocumentRuns']??[] as $job)if($job['status']==='RUNNING'){$id=$job['id'];break;}if(!$id)return;
        try{$this->store->update(function($s)use($id){$job=$s['currentDocumentRuns'][$id]??null;if(!$job||$job['status']!=='RUNNING')return $s;$job['revision']++;$job['updatedAt']=IssueDeletionScope::iso($this->now());
            $current=self::collect($s,$job['owners'],$job['lotteryCode'],$this->now());if($current['inputHash']!==$job['inputHash'])throw new AccountException('DOCUMENT_INPUT_CHANGED','来源、期次、账号配置或解析规则已变化，请重新更新统计',409);
            $i=$job['progress']['completed'];if($i<count($job['documents'])){$doc=$job['documents'][$i];$outcomes=[];$job['progress']['stage']='PARSING';$job['progress']['currentCharacters']=mb_strlen($doc['rawText']);
                foreach(array_keys($doc['contexts']) as $key){$cacheKey=ParserRuleConfig::digest([self::VERSION,$doc['rawText'],$key]);$cached=$s['currentDocumentCache'][$cacheKey]??null;if($cached){$outcomes[$key]=$cached['result'];$job['progress']['cacheHits']++;}else{$outcomes[$key]=self::parse($job['contexts'][$key],$doc['rawText']);$job['progress']['parsedContexts']++;if($outcomes[$key]['category']!=='SYSTEM_FAILURE')$s['currentDocumentCache'][$cacheKey]=['result'=>$outcomes[$key],'createdAt'=>$job['updatedAt']];}}
                $job['results'][]=self::combine($doc,$outcomes);$job['progress']['completed']++;
            }else{$job['status']='COMPLETED';$job['finishedAt']=$job['updatedAt'];$job['progress']['stage']='COMPLETED';$job['progress']['currentCharacters']=null;$job['result']=self::aggregate($job);$job['resultId']=$id;}
            if(count($s['currentDocumentCache']??[])>10000)$s['currentDocumentCache']=array_slice($s['currentDocumentCache'],-10000,null,true);$s['currentDocumentRuns'][$id]=$job;return $s;
        });}catch(\Throwable $e){$this->store->update(function($s)use($id,$e){if(($s['currentDocumentRuns'][$id]['status']??null)==='RUNNING'){$s['currentDocumentRuns'][$id]['status']='FAILED';$s['currentDocumentRuns'][$id]['error']=$e instanceof AccountException?$e->getMessage():'统计事务未提交，请重新更新；原单未变更';$s['currentDocumentRuns'][$id]['revision']++;$s['currentDocumentRuns'][$id]['updatedAt']=IssueDeletionScope::iso($this->now());}return $s;});}
    }
    public function documents(string $token,string $id,array $query):array
    {
        if(array_diff(array_keys($query),['filter','page','play','reason','account','documentId','sourcePage']))throw new \InvalidArgumentException('原文明细参数无效');$s=$this->store->read();$scope=self::scope($s,$token);$job=$s['currentDocumentRuns'][$id]??null;if(!$job||$job['scopeKey']!==$scope['key'])throw new AccountException('DOCUMENT_RUN_NOT_FOUND','统计任务不存在或无权访问',404);
        $filter=$query['filter']??'ALL';if(!is_string($filter)||!in_array($filter,['ALL','ATTENTION','DUPLICATE','NORMAL','REVIEW','ERROR','UNRECOGNIZED','SYSTEM_FAILURE'],true))throw new \InvalidArgumentException('原文分类无效');$page=$query['page']??'1';$sourcePage=$query['sourcePage']??'1';foreach([$page,$sourcePage] as $p)if((!is_int($p)&&!is_string($p))||!preg_match('/^[1-9]\d{0,4}$/D',(string)$p))throw new \InvalidArgumentException('原文页码无效');
        foreach(['play','reason','account','documentId'] as $key)if(isset($query[$key])&&(!is_string($query[$key])||mb_strlen($query[$key])>128))throw new \InvalidArgumentException('原文筛选无效');
        $rows=array_values(array_filter($job['results'],function($r)use($query,$filter){$cat=$r['quality']['category'];if($filter==='ATTENTION'&&$cat==='NORMAL'||$filter==='DUPLICATE'&&$r['sourceCount']<2||!in_array($filter,['ALL','ATTENTION','DUPLICATE'],true)&&$cat!==$filter)return false;if(($query['play']??'')!==''&&!in_array($query['play'],$r['plays'],true))return false;if(($query['reason']??'')!==''&&!in_array($query['reason'],$r['reasons'],true))return false;if(($query['account']??'')!==''&&!array_filter($r['sources'],fn($source)=>str_contains($source['account'],$query['account'])||$source['ownerId']===$query['account']))return false;return true;}));
        if(($query['documentId']??'')!==''){foreach($rows as $r)if($r['id']===$query['documentId'])return ['documentId'=>$r['id'],'sources'=>array_slice($r['sources'],((int)$sourcePage-1)*20,20),'total'=>$r['sourceCount'],'page'=>(int)$sourcePage,'pageSize'=>20];throw new AccountException('DOCUMENT_NOT_FOUND','原文不在当前筛选范围',404);}
        $pageRows=array_slice($rows,((int)$page-1)*20,20);foreach($pageRows as &$r){unset($r['contexts'],$r['sources']);}unset($r);return ['documents'=>$pageRows,'total'=>count($rows),'page'=>(int)$page,'pageSize'=>20,'resultId'=>$id,'complete'=>$job['status']==='COMPLETED'];
    }
    public function handle(string $token,string $method,string $path,array $query,array $input,?string $key=null):array
    {
        self::scope($this->store->read(),$token);if($input)throw new \InvalidArgumentException('统计任务不接受原文、金额或解析结果覆盖');
        if(in_array($path,['latest','runs'],true)){if(array_diff(array_keys($query),['lotteryCode']))throw new \InvalidArgumentException('统计范围参数无效');$market=self::market($query['lotteryCode']??'ALL');if($path==='latest'&&$method==='GET')return $this->latest($token,$market);if($path==='runs'&&$method==='POST')return $this->submit($token,$market,$key);}
        if(preg_match('#^runs/(docstat_[a-f0-9]{24})(/documents)?$#D',$path,$m)&&$method==='GET'){if(!empty($m[2]))return $this->documents($token,$m[1],$query);if($query)throw new \InvalidArgumentException('任务详情不接受查询参数');return $this->detail($token,$m[1]);}
        throw new AccountException('METHOD_NOT_ALLOWED','不支持的原单统计操作',405);
    }
}
