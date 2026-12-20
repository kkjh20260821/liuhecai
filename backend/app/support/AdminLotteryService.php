<?php
namespace app\support;

/** Transactional manual issue maintenance; schedule reads share the business admission projection. */
final class AdminLotteryService
{
    public function __construct(private JsonStore $store,private mixed $clock=null){}
    private function now():int{return $this->clock?($this->clock)():time();}
    private function state():array
    {
        $state=$this->store->read();
        // Older stores use the configured directory until their first explicit maintenance write.
        $state['issueCatalog']??=IssueCatalog::seed();
        return $state;
    }
    private static function actor(array $state,string $token,bool $write=false):array
    {
        $actor=AdminAuthService::session($state,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true)&&($write||!in_array('ADMIN',$actor['roles']??[],true)||!in_array('ADMIN_ISSUES',$actor['permissions']??[],true)))throw new AccountException('FORBIDDEN','当前身份没有全平台开奖维护权限',403);return $actor;
    }
    private static function config(array $state,string $market):array
    {return $state['lotteryManagement'][$market]??['revision'=>0,'autoMode'=>false,'openTime'=>'17:30:00','drawTime'=>IssueCatalog::market($state,$market)['drawTime'],'managedIssues'=>[]];}
    private function settingsView(array $state,string $market,array $config,array $actor):array
    {
        return array_intersect_key($config,array_flip(['revision','autoMode','openTime','drawTime']))+['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,
            'canManage'=>in_array('SUPER_ADMIN',$actor['roles']??[],true),'continuousIntake'=>ContinuousIntake::enabled($state),'schedulingAvailable'=>true,'automaticSynchronizationAvailable'=>LotterySyncService::enabled(),'syncStatus'=>LotterySyncService::status($state,$market,$this->now())];
    }
    private static function issue(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^20\d{2}(?:00[1-9]|0[1-9]\d|[1-9]\d{2})$/D',$value))throw new \InvalidArgumentException('期号须为四位年份加三位非零期数');return $value;
    }
    private static function index(array $state,string $market,string $issue):int
    {
        foreach($state['issueCatalog']['markets'][$market]['items'] as $index=>$row)if($row['issueNumber']===$issue)return $index;
        throw new AccountException('ISSUE_NOT_FOUND','期次不存在',404);
    }
    private static function revision(array $input,int $revision):void
    {
        if(array_key_exists('expectedRevision',$input)&&(!is_int($input['expectedRevision'])||$input['expectedRevision']!==$revision))throw new AccountException('LOTTERY_ISSUE_CHANGED','期次或配置已变化，请重新读取核对',409);
    }
    private static function settled(array $state,string $market,array $row):void
    {
        if($row['status']==='SETTLED')throw new AccountException('ISSUE_SETTLED','已结算期不能修改，请先完成正式撤销结算',409);
        $orders=$state['orders']??[];foreach($state['accountBusiness']??[] as $business)foreach($business['orders']??[] as $order)$orders[]=$order;
        foreach($orders as $order)if(($order['lotteryCode']??null)===$market&&($order['issueNumber']??null)===$row['issueNumber']&&(($order['status']??null)==='SETTLED'||!empty($order['settledAt'])||array_filter($order['items']??[],fn($item)=>($item['orderStatus']??null)==='SETTLED')))throw new AccountException('ISSUE_SETTLED','此期已有结算单据，不能覆盖开奖结果',409);
    }
    private function row(array $state,string $market,string $issue):array
    {
        $catalog=IssueSchedule::project($state,$market,$this->now());$row=$catalog['items'][self::index($state,$market,$issue)];$config=self::config($state,$market);$row['openAt']??=IssueSchedule::opening($row['drawAt'],$config['openTime']);
        $fence=$state['issueDeletionFences'][$market.':'.$issue]??null;
        return array_merge($row,['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'current'=>$catalog['current']===$issue,'revision'=>$config['managedIssues'][$issue]['revision']??0,'winningNumbers'=>ZodiacConfig::winningNumbers($state,$row),'schedulingAvailable'=>isset($config['managedIssues'][$issue]),'deletionFenced'=>$fence!==null,'deletionState'=>$fence?($state['issueDeletionJobs'][$fence['jobId']]['status']??'RUNNING'):null]);
    }
    public function settings(string $token,string $market):array
    {
        $state=$this->state();$actor=self::actor($state,$token);$config=self::config($state,$market);
        return $this->settingsView($state,$market,$config,$actor);
    }
    public function current(string $token,string $market):array
    {
        $state=$this->state();self::actor($state,$token);$catalog=IssueSchedule::project($state,$market,$this->now());
        if($catalog['current']===null)return ['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'issueNumber'=>null,'status'=>null,'drawDate'=>null,'drawAt'=>null,'drawnIssueNumber'=>null,'winningNumbers'=>[],'revision'=>self::config($state,$market)['revision'],'scheduledIssueNumber'=>$state['issueCatalog']['markets'][$market]['current'],'source'=>$state['issueCatalog']['source']];
        $current=$this->row($state,$market,$catalog['current']);$drawn=null;
        foreach($catalog['items'] as $row)if(!empty($row['numbers'])&&IssueSchedule::timestamp($row['drawAt'])->getTimestamp()<=$this->now()&&(!$drawn||strcmp($row['issueNumber'],$drawn['issueNumber'])>0))$drawn=$row;
        return ['lotteryCode'=>$current['lotteryCode'],'issueNumber'=>$current['issueNumber'],'status'=>$current['status'],'drawDate'=>$current['businessDate'],'drawAt'=>$current['drawAt'],
            'drawnIssueNumber'=>$drawn['issueNumber']??null,'winningNumbers'=>$drawn?ZodiacConfig::winningNumbers($state,$drawn):[],'revision'=>$current['revision'],
            'scheduledIssueNumber'=>$state['issueCatalog']['markets'][$market]['current'],'source'=>$state['issueCatalog']['source']];
    }
    public function listing(string $token,string $market,array $query,bool $statusOnly=false):array
    {
        $state=$this->state();self::actor($state,$token);$page=$query['page']??1;$size=$query['pageSize']??20;
        foreach(['page'=>$page,'pageSize'=>$size] as $key=>$value)if((!is_int($value)&&!is_string($value))||!preg_match('/^[1-9]\d{0,5}$/D',(string)$value)||($key==='pageSize'&&(int)$value>100))throw new \InvalidArgumentException('开奖分页无效');
        $catalog=IssueSchedule::project($state,$market,$this->now());$rows=$catalog['items'];usort($rows,fn($a,$b)=>strcmp($b['issueNumber'],$a['issueNumber']));$total=count($rows);$rows=array_slice($rows,((int)$page-1)*(int)$size,(int)$size);
        $scoped=(new AdminScopedReadStore($this->store,$token,'ADMIN_ISSUES'))->read();$orders=$scoped['orders']??[];foreach($scoped['accountBusiness']??[] as $business)foreach($business['orders']??[] as $order)$orders[]=$order;
        $items=[];foreach($rows as $row){$count=0;foreach($orders as $order)if(($order['lotteryCode']??null)===$market&&($order['issueNumber']??null)===$row['issueNumber']&&($order['status']??null)!=='DELETED')$count+=count($order['items']??[]);$items[]=$this->row($state,$market,$row['issueNumber'])+['betCount'=>$count];}
        if($statusOnly)return $items;return ['items'=>$items,'total'=>$total,'page'=>(int)$page,'pageSize'=>(int)$size,'betCountBasis'=>'LOCAL_SCOPED_ACTIVE_ORDER_ITEMS'];
    }
    public function next(string $token,string $market):array
    {
        $state=$this->state();self::actor($state,$token,true);$config=self::config($state,$market);$rawCurrent=$state['issueCatalog']['markets'][$market]['current'];
        return ['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'currentIssueNumber'=>$rawCurrent,'issueNumber'=>'','drawAt'=>null,'openTime'=>$config['openTime'],'revision'=>$config['revision'],
            'affectedAccounts'=>count(AccountDirectory::all($state)),'suggestionAvailable'=>false,'note'=>'请明确填写新期号与开奖时间；不会按日历猜测香港期次。'];
    }
    private function mutate(string $token,string $market,string $action,?string $issue,array $input,string $ip):array
    {
        self::actor($this->store->read(),$token,true);
        $allowed=match($action){'settings'=>['autoMode','openTime','drawTime','expectedRevision','requestId'],'edit'=>['openAt','drawAt','numbers','expectedRevision','requestId'],'current'=>['expectedRevision','requestId'],'next'=>['issueNumber','drawAt','expectedCurrentIssue','expectedRevision','requestId']};
        if(array_diff(array_keys($input),$allowed))throw new \InvalidArgumentException('开奖请求含未知字段');$request=$input['requestId']??null;
        if($request!==null&&(!is_string($request)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$request)))throw new \InvalidArgumentException('重试标识无效');
        $payload=$input;unset($payload['requestId']);ksort($payload);$hash=hash('sha256',json_encode([$market,$action,$issue,$payload],JSON_THROW_ON_ERROR));$result=[];
        $this->store->update(function($state)use($token,$market,$action,$issue,$input,$request,$hash,$ip,&$result){
            $actor=self::actor($state,$token,true);$receiptKey=$request===null?null:hash('sha256',$actor['login'].':'.$request);
            if($issue!==null)IssueDeletionGuard::available($state,$market,$issue);
            if($action==='next'&&is_string($input['issueNumber']??null))IssueDeletionGuard::available($state,$market,$input['issueNumber']);
            if($receiptKey!==null&&isset($state['lotteryManagementReceipts'][$receiptKey])){$receipt=$state['lotteryManagementReceipts'][$receiptKey];if(!hash_equals($receipt['hash'],$hash))throw new AccountException('LOTTERY_REQUEST_CONFLICT','重试标识对应的操作已变化',409);$result=$receipt['result'];return $state;}
            $state['issueCatalog']??=IssueCatalog::seed();
            $config=self::config($state,$market);$now=$this->now();$raw=&$state['issueCatalog']['markets'][$market];$before=null;$target=$issue;
            if($action==='settings'){
                self::revision($input,$config['revision']);if(!is_bool($input['autoMode']??null))throw new \InvalidArgumentException('开奖模式无效');
                if($input['autoMode']){
                    if(!LotterySyncService::enabled()||!LotterySyncService::status($state,$market,$now)['workerAlive'])throw new AccountException('LOTTERY_AUTO_UNAVAILABLE','自动采集进程未运行，请先启动采集进程',503);
                    if(!array_filter($state['lotterySources'][$market]['sources']??[],fn($row)=>$row['enabled']))throw new \InvalidArgumentException('请先配置并启用至少一个数据源');
                }
                $config['autoMode']=$input['autoMode'];$config['openTime']=IssueSchedule::clock($input['openTime']??null);$config['drawTime']=IssueSchedule::clock($input['drawTime']??null);$raw['drawTime']=$config['drawTime'];$config['revision']++;
            }elseif($action==='next'){
                self::revision($input,$config['revision']);if(($input['expectedCurrentIssue']??null)!==$raw['current'])throw new AccountException('ISSUE_CHANGED','已安排期次发生变化，请重新准备开期',409);
                $target=self::issue($input['issueNumber']??null);$draw=IssueSchedule::timestamp($input['drawAt']??null);
                if(($raw['current']!==null&&$target<=$raw['current'])||in_array($target,array_column($raw['items'],'issueNumber'),true))throw new AccountException('ISSUE_EXISTS','新期号必须晚于已安排本期且不能重复',409);
                if(substr($target,0,4)!==$draw->format('Y')||$draw->getTimestamp()<=$now)throw new \InvalidArgumentException('新期号年份与未来开奖时间须一致');
                $previous=$raw['current'];$prior=$previous===null?null:$raw['items'][self::index($state,$market,$previous)];if($prior!==null&&$draw<=IssueSchedule::timestamp($prior['drawAt']))throw new \InvalidArgumentException('下一期开奖时间必须晚于已安排本期');
                if($previous!==null&&!isset($config['managedIssues'][$previous])&&$prior['status']!=='SETTLED'){
                    $priorIndex=self::index($state,$market,$previous);$raw['items'][$priorIndex]['openAt']??=IssueSchedule::opening($prior['drawAt'],$config['openTime']);
                    $config['managedIssues'][$previous]=['revision'=>1,'accountOpening'=>false,'previousCurrent'=>null];
                }
                $openAt=IssueSchedule::opening($draw->format(DATE_ATOM),$config['openTime']);$raw['items'][]=['issueNumber'=>$target,'status'=>'CLOSED','businessDate'=>$draw->format('Y-m-d'),'openAt'=>$openAt,'drawAt'=>$draw->format(DATE_ATOM),'numbers'=>[],'special'=>null,'winningNumbers'=>[]];
                $raw['current']=$target;$config['managedIssues'][$target]=['revision'=>1,'accountOpening'=>true,'previousCurrent'=>$previous];$config['revision']++;
            }else{
                $index=self::index($state,$market,self::issue($issue));$before=$raw['items'][$index];$policy=$config['managedIssues'][$issue]??['revision'=>0,'accountOpening'=>false];self::revision($input,$policy['revision']);
                if($action==='current'){$raw['current']=$issue;$policy['previousCurrent']=null;$policy['revision']++;if(!isset($before['openAt']))$raw['items'][$index]['openAt']=IssueSchedule::opening($before['drawAt'],$config['openTime']);}
                else{
                    self::settled($state,$market,$before);$open=IssueSchedule::timestamp($input['openAt']??null);$draw=IssueSchedule::timestamp($input['drawAt']??null);
                    if($open>=$draw||substr($issue,0,4)!==$draw->format('Y'))throw new \InvalidArgumentException('开盘时间必须早于开奖，期号年份须与开奖一致');
                    $numbers=$input['numbers']??null;if(!is_array($numbers)||!array_is_list($numbers)||!in_array(count($numbers),[0,7],true))throw new \InvalidArgumentException('开奖号码请全部填写或全部留空');
                    $values=[];foreach($numbers as $number){if((!is_string($number)&&!is_int($number))||!preg_match('/^\d{1,2}$/D',(string)$number)||(int)$number<1||(int)$number>49)throw new \InvalidArgumentException('开奖号码须为1至49');$values[]=(int)$number;}
                    if(count(array_unique($values))!==count($values))throw new \InvalidArgumentException('开奖号码不能重复');if($values&&$draw->getTimestamp()>$now)throw new \InvalidArgumentException('未来期次不能填写已开奖结果');
                    $row=array_replace($before,['openAt'=>$open->format(DATE_ATOM),'drawAt'=>$draw->format(DATE_ATOM),'businessDate'=>$draw->format('Y-m-d'),'numbers'=>array_slice($values,0,6),'special'=>$values[6]??null,'winningNumbers'=>[],'status'=>'CLOSED']);
                    unset($row['winningNumbers']);$row['winningNumbers']=ZodiacConfig::winningNumbers($state,$row);$raw['items'][$index]=$row;$policy['revision']++;$policy['accountOpening']=false;$policy['resultSource']='LOCAL_ADMIN_MANUAL';
                }
                $config['managedIssues'][$issue]=$policy;$config['revision']++;
            }
            $state['lotteryManagement'][$market]=$config;IssueCatalog::validate($state['issueCatalog'],true);
            $result=$action==='settings'?$this->settingsView($state,$market,$config,$actor):$this->row($state,$market,$target)+['affectedAccounts'=>count(AccountDirectory::all($state)),'managementRevision'=>$config['revision']];
            $state['adminAudit'][]=['id'=>'lottery_manual_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'action'=>'LOTTERY_'.strtoupper($action),'entityId'=>$target??$market,'createdAt'=>gmdate(DATE_ATOM,$now),'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null,'context'=>['lotteryCode'=>$market,'revision'=>$config['revision']]];
            if($receiptKey!==null){$state['lotteryManagementReceipts'][$receiptKey]=['hash'=>$hash,'result'=>$result];$state['lotteryManagementReceipts']=array_slice($state['lotteryManagementReceipts'],-300,null,true);}
            return $state;
        });return $result;
    }
    public function handle(string $token,string $method,string $path,array $input,array $query,string $ip):array
    {
        self::actor($this->store->read(),$token);$market=AdminLotterySources::market($query['lotteryCode']??'MACAU');
        if(preg_match('#^settings/(MACAU|HONG_KONG|HONGKONG)$#D',$path,$match)){
            if($query)throw new \InvalidArgumentException('开奖设置不接受查询参数');$market=AdminLotterySources::market($match[1]);
            if($method==='GET')return $this->settings($token,$market);if($method==='PUT')return $this->mutate($token,$market,'settings',null,$input,$ip);
        }else{
            if(array_diff(array_keys($query),in_array($path,['issues','issues/status'],true)?['lotteryCode','page','pageSize']:['lotteryCode']))throw new \InvalidArgumentException('开奖查询含未知参数');
            if($method==='GET'){
                if(in_array($path,['current','current/managed'],true))return $this->current($token,$market);
                if(in_array($path,['issues','issues/status'],true))return $this->listing($token,$market,$query,$path==='issues/status');
                if($path==='next-opening')return $this->next($token,$market);
            }
            if($path==='next-opening'&&$method==='POST')return $this->mutate($token,$market,'next',null,$input,$ip);
            if(preg_match('#^issues/(20\d{5})(/current)?$#D',$path,$match)&&$method==='PUT')return $this->mutate($token,$market,isset($match[2])?'current':'edit',$match[1],$input,$ip);
        }
        throw new AccountException('METHOD_NOT_ALLOWED','开奖管理不支持此路径或方法',405);
    }
}
