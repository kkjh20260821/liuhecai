<?php
namespace app\support;

/** Source configuration and explicit read-only tests; no issue or settlement application. */
final class AdminLotterySources
{
    public function __construct(private JsonStore $store,private mixed $transport=null,private mixed $clock=null){}
    private function now():string{return gmdate(DATE_ATOM,$this->clock?($this->clock)():time());}
    private static function actor(array $state,string $token,bool $write=false):array
    {
        $actor=AdminAuthService::session($state,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        $super=in_array('SUPER_ADMIN',$actor['roles']??[],true);
        if(!$super&&($write||!in_array('ADMIN',$actor['roles']??[],true)||!in_array('ADMIN_ISSUES',$actor['permissions']??[],true)))throw new AccountException('FORBIDDEN','当前身份没有开奖数据源权限',403);
        return $actor;
    }
    public static function market(mixed $code):string
    {
        if(!is_string($code)||!in_array($code,['MACAU','HONG_KONG','HONGKONG'],true))throw new \InvalidArgumentException('彩种无效');return $code==='HONG_KONG'?'HONGKONG':$code;
    }
    private static function bucket(array $state,string $market):array{return $state['lotterySources'][$market]??['sources'=>[],'logs'=>[],'receipts'=>[]];}
    private static function target(array $bucket,string $id):array
    {
        if(!preg_match('/^source_[a-f0-9]{24}$/D',$id)||!isset($bucket['sources'][$id]))throw new AccountException('LOTTERY_SOURCE_NOT_FOUND','数据源不存在',404);return $bucket['sources'][$id];
    }
    public function listing(string $token,mixed $code):array
    {
        $state=$this->store->read();$actor=self::actor($state,$token);$market=self::market($code);$bucket=self::bucket($state,$market);$sources=array_values($bucket['sources']);
        usort($sources,fn($a,$b)=>($a['priority']<=>$b['priority'])?:($a['ordinal']<=>$b['ordinal']));
        $auto=(bool)($state['lotteryManagement'][$market]['autoMode']??false);
        return ['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'canManage'=>in_array('SUPER_ADMIN',$actor['roles']??[],true),'autoMode'=>$auto,
            'synchronizationAvailable'=>LotterySyncService::enabled(),'syncStatus'=>LotterySyncService::status($state,$market),'testingAvailable'=>$auto,'active'=>$bucket['active']??['sourceName'=>null,'adoptedAt'=>null],'sources'=>$sources,'logs'=>array_slice(array_reverse($bucket['logs']),0,30),
            'note'=>$auto?'主源优先读取，异常或数据不完整时按顺序尝试备用源。测试不应用期次，也不触发结算。':'当前为手动模式，外部请求已停止。可以维护配置和查看记录，测试读取需在自动模式下进行。'];
    }
    private function log(array &$bucket,array $source,string $purpose,string $status,string $message,?array $snapshot=null):array
    {
        $row=['id'=>'source_log_'.bin2hex(random_bytes(12)),'sourceId'=>$source['id'],'sourceName'=>$source['name'],'revision'=>$source['revision'],'purpose'=>$purpose,
            'status'=>$status,'message'=>$message,'createdAt'=>$this->now(),'snapshot'=>$snapshot?json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null];
        $bucket['logs'][]=$row;$bucket['logs']=array_slice($bucket['logs'],-30);return $row;
    }
    private function audit(array &$state,array $actor,array $row,string $market,string $purpose,string $ip):void
    {
        $state['adminAudit'][]=['id'=>'lottery_source_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'action'=>'LOTTERY_SOURCE_'.$purpose,'entityId'=>$row['id'],
            'createdAt'=>$this->now(),'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null,'context'=>['lotteryCode'=>$market,'name'=>$row['name'],'revision'=>$row['revision'],'enabled'=>$row['enabled']]];
    }
    public function save(string $token,mixed $code,?string $id,array $input,string $ip):array
    {
        self::actor($this->store->read(),$token,true);$market=self::market($code);
        if(array_diff(array_keys($input),['name','endpoint','format','priority','enabled','revision','requestId']))throw new \InvalidArgumentException('数据源配置含未知字段');
        $name=$input['name']??null;if(!is_string($name)||!mb_check_encoding($name,'UTF-8')||trim($name)===''||mb_strlen(trim($name))>80||preg_match('/[\x00-\x1f\x7f]/u',$name))throw new \InvalidArgumentException('名称须为1至80个字符');
        $endpoint=LotterySourceReader::endpoint($input['endpoint']??null);$format=$input['format']??null;
        if(!in_array($format,['UNITE49','STANDARD_JSON'],true)||!is_int($input['priority']??null)||$input['priority']<0||$input['priority']>1000000||!is_bool($input['enabled']??null)||!is_int($input['revision']??null)||$input['revision']<0)throw new \InvalidArgumentException('格式、优先级、启用状态或版本无效');
        $fields=['name'=>trim($name),'endpoint'=>$endpoint,'format'=>$format,'priority'=>$input['priority'],'enabled'=>$input['enabled']];$request=$input['requestId']??null;
        if($request!==null&&(!is_string($request)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$request)))throw new \InvalidArgumentException('重试标识无效');
        $hash=hash('sha256',json_encode([$id,$fields,$input['revision']],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function($state)use($token,$market,$id,$fields,$input,$request,$hash,$ip,&$result){
            $actor=self::actor($state,$token,true);$bucket=self::bucket($state,$market);
            if($request!==null&&isset($bucket['receipts'][$request])){
                $receipt=$bucket['receipts'][$request];if(!hash_equals($receipt['hash'],$hash))throw new AccountException('LOTTERY_SOURCE_REQUEST_CONFLICT','重试标识对应的请求已变化',409);
                $result=$receipt['result'];return $state;
            }
            $now=$this->now();
            if($id===null){
                if($input['revision']!==0)throw new AccountException('LOTTERY_SOURCE_CHANGED','新数据源版本应为0',409);
                if(count($bucket['sources'])>=20)throw new \InvalidArgumentException('每个彩种最多配置20个来源');
                foreach($bucket['sources'] as $existing)if($existing['name']===$fields['name']&&$existing['endpoint']===$fields['endpoint']){
                    if(array_intersect_key($existing,$fields)!=$fields)throw new AccountException('LOTTERY_SOURCE_EXISTS','同名同地址来源已存在，请编辑现有配置',409);
                    $result=$existing;return $state;
                }
                $row=['id'=>'source_'.bin2hex(random_bytes(12))]+$fields+['revision'=>1,'ordinal'=>count($bucket['sources']),'createdAt'=>$now,'updatedAt'=>$now];
            }else{
                $row=self::target($bucket,$id);if($row['revision']!==$input['revision'])throw new AccountException('LOTTERY_SOURCE_CHANGED','数据源配置已变化，请重新读取',409);
                $row=array_replace($row,$fields,['revision'=>$row['revision']+1,'updatedAt'=>$now]);
            }
            $bucket['sources'][$row['id']]=$row;$this->log($bucket,$row,'CONFIG','SAVED','来源配置已保存；未执行采集或应用期次');$this->audit($state,$actor,$row,$market,'SAVED',$ip);
            if($request!==null){$bucket['receipts'][$request]=['hash'=>$hash,'result'=>$row];$bucket['receipts']=array_slice($bucket['receipts'],-200,null,true);}
            $state['lotterySources'][$market]=$bucket;$result=$row;return $state;
        });return $result;
    }
    public function test(string $token,mixed $code,string $id,string $ip):array
    {
        $state=$this->store->read();self::actor($state,$token,true);$market=self::market($code);$source=self::target(self::bucket($state,$market),$id);
        if(empty($state['lotteryManagement'][$market]['autoMode']))throw new AccountException('LOTTERY_MANUAL_MODE','当前为手动模式，测试读取需在自动模式下进行',409);
        $body=null;$readError=null;try{$read=$this->transport??[LotterySourceReader::class,'fetch'];$body=$read($source['endpoint']);if(!is_string($body))throw new \RuntimeException('接口未返回文本');}catch(\Throwable){$readError='接口读取失败；请检查状态、连接、证书、响应大小与服务器主机配置';}
        $result=[];
        $this->store->update(function($state)use($token,$market,$source,$body,$readError,$ip,&$result){
            $actor=self::actor($state,$token,true);$bucket=self::bucket($state,$market);$current=self::target($bucket,$source['id']);
            if(empty($state['lotteryManagement'][$market]['autoMode']))throw new AccountException('LOTTERY_MANUAL_MODE','读取期间已切换手动模式，测试结果已丢弃',409);
            if($current['revision']!==$source['revision'])throw new AccountException('LOTTERY_SOURCE_CHANGED','读取期间来源已修改，请重新测试',409);
            $snapshot=null;$status='ERROR';$message=$readError;
            if($message===null){
                try{
                    $snapshot=LotterySourceReader::parse($body,$current['format'],$market,$state);$status='COMPLETE';$message='数据完整，已验证七个开奖号码及下一期期号/日期；测试未应用业务状态';
                    $today=(new \DateTimeImmutable($this->now()))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d');
                    if($snapshot['drawDate']>$today){$status='INCOMPLETE';$message='已开奖日期位于未来，不能作为已验证开奖结果';}
                    elseif($snapshot['nextDrawDate']<$today){$status='STALE';$message='下一期开奖日期已过期，未应用此结果';}
                    foreach(IssueCatalog::market($state,$market)['items'] as $row)if($row['issueNumber']===$snapshot['drawnIssueNumber']&&!empty($row['numbers'])){
                        $existing=array_merge($row['numbers'],[$row['special']]);$received=array_map(fn($ball)=>(int)$ball['number'],$snapshot['winningNumbers']);
                        if($existing!==$received){$status='CONFLICT';$message='接口与本地已留存的同期开奖结果冲突，未覆盖任何数据';}break;
                    }
                }catch(\InvalidArgumentException|\JsonException $e){$status='INCOMPLETE';$message=$e->getMessage();}
            }
            $log=$this->log($bucket,$current,'TEST',$status,$message,$snapshot);$state['lotterySources'][$market]=$bucket;$this->audit($state,$actor,$current,$market,'TESTED',$ip);
            $result=['sourceName'=>$current['name'],'status'=>$status,'message'=>$message,'snapshot'=>$snapshot,'recordId'=>$log['id'],'revision'=>$current['revision'],'testedAt'=>$log['createdAt']];return $state;
        });return $result;
    }
    public function handle(string $token,string $method,string $path,array $input,array $query,string $ip):array
    {
        self::actor($this->store->read(),$token);if(array_diff(array_keys($query),['lotteryCode']))throw new \InvalidArgumentException('数据源查询含未知参数');$market=self::market($query['lotteryCode']??'MACAU');
        if($path==='sources'){
            if($method==='GET')return $this->listing($token,$market);
            if($method==='POST')return $this->save($token,$market,null,$input,$ip);
        }elseif(preg_match('#^sources/(source_[a-f0-9]{24})(/test)?$#D',$path,$m)){
            if(isset($m[2])&&$method==='POST'){if($input)throw new \InvalidArgumentException('测试读取不接受额外参数');return $this->test($token,$market,$m[1],$ip);}
            if(!isset($m[2])&&$method==='PUT')return $this->save($token,$market,$m[1],$input,$ip);
        }else throw new AccountException('NOT_FOUND','数据源路径不存在',404);
        throw new AccountException('METHOD_NOT_ALLOWED','数据源不支持此请求方法',405);
    }
}
