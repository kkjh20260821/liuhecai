<?php
namespace app\support;

/** Local token-bucket implementation; the source site's server algorithm is not observable. */
final class SecurityService
{
    public const CATEGORIES=['GLOBAL','AUTH','WRITE','PARSE','WECHAT','ADMIN','READ','OTHER'];
    private \Closure $clock;
    private \Closure $rootReader;
    private array $owner;
    private ?ResourceMonitor $resourceMonitor=null;
    public function __construct(private SecurityStore $store,?callable $clock=null,?callable $rootReader=null,?array $owner=null)
    {
        $this->clock=$clock?\Closure::fromCallable($clock):static fn()=>microtime(true);
        $this->rootReader=$rootReader?\Closure::fromCallable($rootReader):static fn()=>SecurityIdentity::snapshot();
        $this->owner=array_replace(SecurityProcess::owner(),$owner??[]);$now=$this->now();
        $this->store->transaction(function()use($now){if(!$this->store->get('config','policy')){
            $rule=['category'=>'GLOBAL','subject'=>'IP','perMinute'=>120,'burst'=>20,'maxConcurrent'=>0,'mode'=>'DISABLED'];
            $p=['draftRevision'=>1,'draftRules'=>[$rule],'publishedVersion'=>1,'publishedAt'=>self::iso($now),'publishedRules'=>[$rule],'historyVersions'=>[1]];
            $this->store->put('config','policy',$p,$now);$this->store->put('versions','1',['version'=>1,'rules'=>[$rule],'at'=>$now,'actor'=>'system','action'=>'INITIALIZE'],$now);
            $this->store->put('meta','totals',['since'=>$now,'rejected'=>0,'observed'=>0,'eventSeq'=>0,'dropped'=>0,'abandoned'=>0],$now);
        }});
    }
    private function now():float{return (float)($this->clock)();}
    public static function iso(float $time):string{return gmdate('Y-m-d\TH:i:s',(int)$time).sprintf('.%03dZ',(int)(($time-floor($time))*1000));}
    private function actor(string $token):array{return SecurityIdentity::administrator(($this->rootReader)(),$token);}
    private static function fields(array $in,array $fields):void{if(array_diff(array_keys($in),$fields))throw new \InvalidArgumentException('安全配置包含未知参数');}
    private static function integer(mixed $n,int $min,int $max):int{if(!is_int($n)||$n<$min||$n>$max)throw new \InvalidArgumentException('安全配置整数范围无效');return $n;}
    public static function validateRules(mixed $rules):array
    {
        if(!is_array($rules)||!array_is_list($rules)||count($rules)<1||count($rules)>16)throw new \InvalidArgumentException('规则须为1至16个不同类别主体组合');$seen=[];$out=[];
        foreach($rules as $r){if(!is_array($r))throw new \InvalidArgumentException('规则格式无效');self::fields($r,['category','subject','perMinute','burst','maxConcurrent','mode']);
            if(!in_array($r['category']??null,self::CATEGORIES,true)||!in_array($r['subject']??null,['IP','ACCOUNT'],true)||!in_array($r['mode']??null,['OBSERVE','ENFORCE','DISABLED'],true))throw new \InvalidArgumentException('规则类别、主体或模式无效');
            $key=$r['category'].'.'.$r['subject'];if(isset($seen[$key]))throw new \InvalidArgumentException('规则类别主体不能重复');$seen[$key]=true;
            $out[]=['category'=>$r['category'],'subject'=>$r['subject'],'perMinute'=>self::integer($r['perMinute']??null,1,100000),'burst'=>self::integer($r['burst']??null,1,10000),'maxConcurrent'=>self::integer($r['maxConcurrent']??null,0,1000),'mode'=>$r['mode']];}
        return $out;
    }
    private function policyDto(array $p):array{return $p+['algorithm'=>'TOKEN_BUCKET','algorithmNote'=>'本地连续补充令牌桶；每分钟为补充速率，突发为容量；发布保留已有额度和在途请求。'];}
    public function readPolicy(string $token):array{$this->actor($token);return $this->policyDto($this->store->get('config','policy'));}
    public function saveDraft(string $token,array $input):array{return $this->writePolicy($token,'DRAFT',$input);}
    public function publish(string $token,array $input):array{return $this->writePolicy($token,'PUBLISH',$input);}
    public function rollback(string $token,array $input):array{return $this->writePolicy($token,'ROLLBACK',$input);}
    private function writePolicy(string $token,string $action,array $input):array
    {
        $actor=$this->actor($token);self::fields($input,array_merge(['requestId','expectedRevision'],$action==='DRAFT'?['rules']:($action==='ROLLBACK'?['targetVersion']:[])));
        $id=$input['requestId']??null;if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$id))throw new \InvalidArgumentException('requestId须为8至100位字母数字标识');
        self::integer($input['expectedRevision']??null,1,PHP_INT_MAX);if($action==='DRAFT')$input['rules']=self::validateRules($input['rules']??null);if($action==='ROLLBACK')self::integer($input['targetVersion']??null,1,PHP_INT_MAX);
        $canonical=['requestId'=>$id,'expectedRevision'=>$input['expectedRevision']];if($action==='DRAFT')$canonical['rules']=$input['rules'];if($action==='ROLLBACK')$canonical['targetVersion']=$input['targetVersion'];
        $hash=hash('sha256',json_encode([$action,$canonical],JSON_THROW_ON_ERROR));$receipt=hash('sha256',($actor['id']??$actor['login']).'|'.$id);$now=$this->now();
        return $this->store->transaction(function()use($token,$actor,$action,$input,$hash,$receipt,$now){
            $this->actor($token);$old=$this->store->get('receipts',$receipt);if($old){if($old['hash']!==$hash)throw new AccountException('SECURITY_REQUEST_REUSED','请求编号已用于不同操作',409);return $old['result'];}
            $p=$this->store->get('config','policy');if($input['expectedRevision']!==$p['draftRevision'])throw new AccountException('SECURITY_REVISION_CHANGED','规则已变化，请保留草稿并刷新核对',409);
            if($action==='DRAFT')$p['draftRules']=$input['rules'];
            else{
                $rules=$p['draftRules'];if($action==='ROLLBACK'){$version=$this->store->get('versions',(string)$input['targetVersion']);if(!$version)throw new AccountException('SECURITY_VERSION_NOT_FOUND','历史版本不存在',404);$rules=$version['rules'];$p['draftRules']=$rules;}
                $by=[];foreach($rules as $r)$by[$r['category'].'.'.$r['subject']]=$r;
                // Settle elapsed time at the old rate before changing capacity/rate. Publishing never tops up a bucket.
                foreach($this->store->rows('buckets') as $key=>$b){$rule=$by[$b['rule']]??null;if(!$rule)continue;$b['tokens']=min((float)$rule['burst'],min((float)$b['capacity'],$b['tokens']+max(0,$now-$b['at'])*$b['rate']));$b['at']=max($b['at'],$now);$b['rate']=$rule['perMinute']/60;$b['capacity']=$rule['burst'];$this->store->put('buckets',$key,$b,$now);}
                $p['publishedVersion']++;$p['publishedAt']=self::iso($now);$p['publishedRules']=$rules;$p['historyVersions'][]=$p['publishedVersion'];
                $this->store->put('versions',(string)$p['publishedVersion'],['version'=>$p['publishedVersion'],'rules'=>$rules,'at'=>$now,'actor'=>$actor['id']??$actor['login'],'action'=>$action,'targetVersion'=>$input['targetVersion']??null],$now);
            }
            $p['draftRevision']++;$this->store->put('config','policy',$p,$now);$result=$this->policyDto($p);$this->store->put('receipts',$receipt,['hash'=>$hash,'result'=>$result,'at'=>$now],$now);return $result;
        });
    }
    /** Context is constructed by trusted middleware; no HTTP input is passed through as an account or exemption. */
    public function admit(array $context):array
    {
        $now=$this->now();$ctx=$this->normalizeContext($context);
        return $this->store->transaction(function()use($ctx,$now){
            $existing=$this->store->get('leases',$ctx['requestId']);if($existing)return ['allowed'=>true,'requestId'=>$ctx['requestId'],'version'=>$existing['version'],'retryAfter'=>0];
            $p=$this->store->get('config','policy');$rejected=false;$retry=1;$hits=[];$active=null;
            if(!$ctx['exempt'])foreach($p['publishedRules'] as $rule){if($rule['mode']==='DISABLED'||($rule['category']!=='GLOBAL'&&$rule['category']!==$ctx['category']))continue;$subject=$rule['subject']==='IP'?$ctx['ip']:$ctx['account'];if($subject===null)continue;
                $ruleKey=$rule['category'].'.'.$rule['subject'];$key=hash('sha256',$ruleKey.'|'.$subject);$b=$this->store->get('buckets',$key)??['rule'=>$ruleKey,'tokens'=>(float)$rule['burst'],'at'=>$now,'rate'=>$rule['perMinute']/60,'capacity'=>$rule['burst']];
                $tokens=min((float)$rule['burst'],$b['tokens']+max(0,$now-$b['at'])*$b['rate']);$rateLimited=$tokens<1-0.00000001;$concurrent=0;
                if($rule['maxConcurrent']>0){$active??=$this->store->rows('leases');foreach($active as $lease){if($lease['exempt'])continue;if($rule['category']!=='GLOBAL'&&$lease['category']!==$rule['category'])continue;$other=$rule['subject']==='IP'?$lease['ip']:$lease['account'];if($other!==null&&$other===$subject)$concurrent++;}}
                $concurrentLimited=$rule['maxConcurrent']>0&&$concurrent>=$rule['maxConcurrent'];
                $b['tokens']=$tokens>=1?max(0,$tokens-1):max(0,$tokens);$b['at']=max($b['at'],$now);$b['rate']=$rule['perMinute']/60;$b['capacity']=$rule['burst'];$this->store->put('buckets',$key,$b,$now);
                if($rateLimited||$concurrentLimited){$enforce=$rule['mode']==='ENFORCE';$rejected=$rejected||$enforce;$retry=max($retry,(int)ceil(max(0,1-$tokens)/($rule['perMinute']/60)));$hits[]=['time'=>self::iso($now),'subjectType'=>$rule['subject'],'subject'=>$subject,'requestCategory'=>$ctx['category'],'ruleCategory'=>$rule['category'],'action'=>$enforce?'REJECTED':'OBSERVED','version'=>$p['publishedVersion'],'reason'=>$concurrentLimited?'CONCURRENT':'RATE','concurrent'=>$concurrent];}
            }
            foreach($hits as $hit)$this->hit($hit,$now);
            if($rejected){$this->completion($ctx,429,0,$now);return ['allowed'=>false,'requestId'=>$ctx['requestId'],'version'=>$p['publishedVersion'],'retryAfter'=>$retry,'hits'=>$hits];}
            $this->store->put('workers',$this->owner['uuid'],['owner'=>$this->owner,'heartbeat'=>$now],$now);
            $lease=$ctx+['owner'=>$this->owner,'startedAt'=>$now,'version'=>$p['publishedVersion']];$this->store->put('leases',$ctx['requestId'],$lease,$now);
            return ['allowed'=>true,'requestId'=>$ctx['requestId'],'version'=>$p['publishedVersion'],'retryAfter'=>0,'hits'=>$hits];
        });
    }
    private function normalizeContext(array $c):array
    {
        $id=$c['requestId']??bin2hex(random_bytes(16));if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id))throw new \InvalidArgumentException('Invalid request id');
        $category=in_array($c['category']??null,array_merge(self::CATEGORIES,['MONITORING']),true)?$c['category']:'OTHER';
        $route=(string)($c['route']??'GET UNKNOWN');if(strlen($route)>300||str_contains($route,'?')||str_contains($route,'|')||str_contains($route,"\n"))$route='UNKNOWN';
        return ['requestId'=>$id,'ip'=>SecurityIdentity::normalizeIp((string)($c['ip']??''))??'0.0.0.0','account'=>is_string($c['account']??null)?mb_substr($c['account'],0,191):null,'category'=>$category,'route'=>$route,'host'=>SecurityIdentity::host((string)($c['host']??'localhost')),'method'=>(string)($c['method']??'GET'),'monitoring'=>(bool)($c['monitoring']??false),'exempt'=>(bool)($c['exempt']??false)];
    }
    private function hit(array $event,float $now):void
    {
        $t=$this->store->get('meta','totals');$t[$event['action']==='REJECTED'?'rejected':'observed']++;$t['eventSeq']++;$this->store->put('events',sprintf('%04d',$t['eventSeq']%1000),$event+['sequence'=>$t['eventSeq']],$now);$this->store->put('meta','totals',$t,$now);
    }
    public function recordDropped(int $count=1):void
    {
        if($count<1)return;$now=$this->now();$this->store->transaction(function()use($count,$now){$t=$this->store->get('meta','totals');$t['dropped']+=$count;$this->store->put('meta','totals',$t,$now);});
    }
    public function finish(string $requestId,int $status,float $durationMs=0):bool
    {
        $now=$this->now();return $this->store->transaction(function()use($requestId,$status,$durationMs,$now){$lease=$this->store->get('leases',$requestId);if(!$lease)return false;$this->completion($lease,$status,max(0,$durationMs),$now);$this->store->delete('leases',$requestId);return true;});
    }
    private function completion(array $ctx,int $status,float $duration,float $now):void
    {
        $second=(int)floor($now);$row=$this->store->get('seconds',(string)$second)??['time'=>$second,'summary'=>SecurityTraffic::empty(),'categories'=>[],'monitoring'=>0];
        if($ctx['monitoring'])$row['monitoring']++;
        else{$row['summary']=SecurityTraffic::add($row['summary'],$status,$duration);$row['categories'][$ctx['category']]=SecurityTraffic::add($row['categories'][$ctx['category']]??SecurityTraffic::empty(),$status,$duration);
            $minute=intdiv($second,60)*60;$details=$this->store->get('details',(string)$minute)??[];$group=$ctx['category'].'|'.$ctx['host'].'|'.$ctx['route'];if(!isset($details[$group])&&count($details)>=127)$group='OTHER|OTHER|OTHER';$details[$group]=SecurityTraffic::add($details[$group]??SecurityTraffic::empty(),$status,$duration);$this->store->put('details',(string)$minute,$details,$minute);}
        $this->store->put('seconds',(string)$second,$row,$second);
    }
    public function monitor(string $token):array
    {
        $this->actor($token);$now=$this->now();return $this->store->transaction(function()use($now){$t=$this->store->get('meta','totals');$recent=array_values($this->store->rows('events',$now-86400));usort($recent,static fn($a,$b)=>$b['sequence']<=>$a['sequence']);$geo=new SecurityGeo();$locations=[];foreach($recent as &$event){unset($event['sequence']);if($event['subjectType']==='IP'&&!isset($locations[$event['subject']]))$locations[$event['subject']]=$geo->locate($event['subject']);}unset($event);
            return ['generatedAt'=>self::iso($now),'recent'=>$recent,'rejected'=>$t['rejected'],'observed'=>$t['observed'],'sampleLimit'=>1000,'truncated'=>$t['eventSeq']>count($recent),'locations'=>(object)$locations,'geoAvailable'=>$geo->available,'accumulatedSince'=>self::iso($t['since']),'retentionHours'=>24,'persistence'=>'PERSISTENT','note'=>'累计值自初始化起持久保存；最近事件最多1000条、24小时。一次请求可命中多条规则，命中数不等于拦截请求数。'];});
    }
    public function traffic(string $token):array{$this->actor($token);return SecurityTraffic::snapshot($this->store,$this->now(),$this->owner);}
    public function history(string $token,int $minutes=60):array{$this->actor($token);if(!in_array($minutes,[15,60,1440,10080],true))throw new \InvalidArgumentException('历史时段无效');return SecurityTraffic::history($this->store,$this->now(),$minutes);}
    public function tick():void
    {
        $now=$this->now();$dead=[];foreach($this->store->rows('workers',null,$now-5) as $id=>$worker){if(SecurityProcess::alive($worker['owner'])===false)$dead[$id]=$worker['owner'];}
        $resource=SecurityTraffic::resources($this->owner,$now);
        SecurityEdge::collect($this->store,$now);
        $this->store->transaction(function()use($now,$dead,$resource){
            $this->store->put('workers',$this->owner['uuid'],['owner'=>$this->owner,'heartbeat'=>$now],$now);$this->store->put('resources',$this->owner['uuid'],$resource,$now);
            $meta=$this->store->get('meta','collector')??[];if(($meta['second']??-1)===(int)$now)return;
            $abandoned=0;foreach($this->store->rows('leases') as $key=>$lease)if(isset($dead[$lease['owner']['uuid']])){$this->store->delete('leases',$key);$abandoned++;}
            foreach($dead as $id=>$worker)$this->store->delete('workers',$id);if($abandoned){$t=$this->store->get('meta','totals');$t['abandoned']+=$abandoned;$t['dropped']+=$abandoned;$this->store->put('meta','totals',$t,$now);}
            SecurityTraffic::collect($this->store,$now);
            $this->store->put('meta','collector',array_replace($meta,['second'=>(int)$now,'at'=>$now,'state'=>'AVAILABLE']),$now);
            if(($meta['cleanedMinute']??null)!==intdiv((int)$now,60)){
                foreach(['seconds'=>180,'details'=>180,'minutes'=>604800,'events'=>86400,'edge_seconds'=>180,'buckets'=>86400,'resources'=>3600] as $space=>$ttl)foreach($this->store->rows($space,null,$now-$ttl) as $key=>$row)$this->store->delete($space,(string)$key);
                $this->store->put('meta','collector',['second'=>(int)$now,'at'=>$now,'state'=>'AVAILABLE','cleanedMinute'=>intdiv((int)$now,60)],$now);
            }
        });
        if(($this->owner['pid']??null)===getmypid()){
            $this->resourceMonitor??=new ResourceMonitor($this->store,$this->owner);$this->resourceMonitor->tick();
        }
    }
    public function handle(string $token,string $method,string $path,array $input=[],array $query=[]):array
    {
        if(in_array($path,['resources','resources/history','resources/diagnostics'],true)){
            $this->actor($token);
            if($method!=='GET')throw new AccountException('METHOD_NOT_ALLOWED','资源监控仅支持读取',405);
            if($path==='resources/history'){
                self::fields($query,['minutes']);$minutes=$query['minutes']??60;
                if(!is_int($minutes)&&(!is_string($minutes)||!ctype_digit($minutes)))throw new \InvalidArgumentException('资源历史时段无效');
                return ResourceMonitor::history($this->store,$this->now(),(int)$minutes);
            }
            if($query)throw new \InvalidArgumentException('资源监控读取不接受查询参数');
            if($path==='resources')return ResourceMonitor::current($this->store,$this->owner,$this->now());
            return ResourceMonitor::diagnostics($this->store,$this->owner,$this->now());
        }
        if($path==='rate-limits'&&$method==='GET'){if($query)throw new \InvalidArgumentException('规则读取不接受查询参数');return $this->readPolicy($token);}
        if($path==='rate-limits/draft'&&$method==='PUT'&&!$query)return $this->saveDraft($token,$input);
        if($path==='rate-limits/publish'&&$method==='POST'&&!$query)return $this->publish($token,$input);
        if($path==='rate-limits/rollback'&&$method==='POST'&&!$query)return $this->rollback($token,$input);
        if($path==='monitor'&&$method==='GET'&&!$query)return $this->monitor($token);
        if($path==='traffic'&&$method==='GET'&&!$query)return $this->traffic($token);
        if($path==='traffic/history'&&$method==='GET'){self::fields($query,['minutes']);$m=$query['minutes']??60;if(!is_int($m)&&(!is_string($m)||!ctype_digit($m)))throw new \InvalidArgumentException('历史时段无效');return $this->history($token,(int)$m);}
        $this->actor($token);throw new AccountException('SECURITY_ROUTE_INVALID','安全配置接口或参数无效',404);
    }
}
