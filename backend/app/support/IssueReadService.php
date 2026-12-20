<?php
namespace app\support;

/** Local imported issue history and account preferences; this service does not schedule draws. */
final class IssueReadService
{
    private const DEFAULT_OPEN_TIME='17:30:00';
    private const SAVED_MESSAGE='个人开盘时间已保存；自动开盘尚未接入，当前期安排仍以导入目录为准。';

    public function __construct(private JsonStore $store) {}

    public function listing(string $owner,array $query=[],bool $statusOnly=false): array
    {
        $lottery=self::lottery(array_key_exists('lotteryCode',$query)?$query['lotteryCode']:'MACAU');
        $page=self::positive($query,'page',1,1000000);
        $pageSize=self::positive($query,'pageSize',20,100);
        $includeCount=self::boolean($query,'includeBetCount',true)&&!$statusOnly;
        $state=$this->store->read();
        $market=IssueCatalog::market($state,$lottery);
        $rows=$market['items'];
        usort($rows,fn(array $a,array $b)=>strcmp((string)$b['issueNumber'],(string)$a['issueNumber']));
        $total=count($rows);
        $rows=array_slice($rows,($page-1)*$pageSize,$pageSize);
        $counts=[];
        if($includeCount){
            $wanted=array_fill_keys(array_column($rows,'issueNumber'),true);
            foreach($state['orders']??[] as $order){
                if(!OrderLedger::owned($order,$owner)||!OrderLedger::active($order))continue;
                $issue=(string)($order['issueNumber']??'');
                if(!isset($wanted[$issue])||self::storedLottery($order['lotteryCode']??'')!==$lottery)continue;
                $counts[$issue]??=['betCount'=>0,'orderCount'=>0];
                $counts[$issue]['orderCount']++;
                // Local ledger items are the counted units, irrespective of their monetary amount.
                $counts[$issue]['betCount']+=count(OrderLedger::items($order));
            }
        }
        $items=array_map(function(array $row)use($state,$market,$lottery,$counts){
            $schedule=self::schedule($row);
            $count=$counts[(string)$row['issueNumber']]??['betCount'=>0,'orderCount'=>0];
            return array_merge($row,$count,[
                'lotteryCode'=>$lottery,'issueNumber'=>(string)$row['issueNumber'],
                'statusCode'=>$row['status'],'status'=>$row['status'],
                'current'=>(string)$row['issueNumber']===(string)$market['current'],
                'openAt'=>$schedule['openAt'],'drawAt'=>$row['drawAt'],
                'scheduleSource'=>$schedule['source'],'winningNumbers'=>ZodiacConfig::winningNumbers($state,$row),
                'numbers'=>$row['numbers']??[],'special'=>$row['special']??null,
            ]);
        },$rows);
        if($statusOnly)return $items;
        return ['items'=>$items,'total'=>$total,'page'=>$page,'pageSize'=>$pageSize,
            'hasMore'=>$page*$pageSize<$total,'lotteryCode'=>$lottery,'current'=>$market['current'],
            'drawTime'=>self::time($market['drawTime']),'dailyOpenTime'=>self::storedPreference($state),
            'betCountIncluded'=>$includeCount,'betCountBasis'=>'LOCAL_ACCOUNT_ACTIVE_ORDER_ITEMS',
            'sourceBetCountScopeKnown'=>false];
    }

    public function settings(mixed $lottery): array
    {
        return self::settingsFrom($this->store->read(),self::lottery($lottery));
    }

    public function saveSettings(mixed $lottery,array $input): array
    {
        $lottery=self::lottery($lottery);
        if($lottery!=='MACAU')throw new QuickParseException('香港开盘时间继承澳门设置，请修改澳门开盘时间','ISSUE_SETTINGS_INHERITED',422);
        $hasNew=array_key_exists('openTime',$input);$hasLegacy=array_key_exists('dailyOpenTime',$input);
        if(!$hasNew&&!$hasLegacy)throw new QuickParseException('请填写开盘时间','VALIDATION',422);
        $raw=$hasNew?$input['openTime']:$input['dailyOpenTime'];
        $normalized=self::time($raw);
        if($hasNew&&$hasLegacy&&self::time($input['dailyOpenTime'])!==$normalized)
            throw new QuickParseException('openTime 与 dailyOpenTime 不一致','VALIDATION',422);
        $expected=array_key_exists('expectedRevision',$input)?self::revisionInput($input['expectedRevision']):null;
        $next=$this->store->update(function(array $state)use($raw,$normalized,$expected){
            $revision=self::revision($state);
            if($expected!==null&&$expected!==$revision)
                throw new QuickParseException('开盘时间设置已变化，请刷新后重试','ISSUE_SETTINGS_CHANGED',409);
            if(self::time(self::storedPreference($state))===$normalized&&($state['_personalIssueOpeningConfigured']??true))return $state;
            foreach(IssueCatalog::MARKETS as $market){
                $state['issueSettings']['openingFreezes'][$market]=OpeningTimePolicy::freeze($state,$market,time());
            }
            $state['issueSettings']['macau']=$raw;
            $state['issueSettings']['personalOpeningConfigured']=true;
            if(isset($state['issueSettings']['marketOverrides']['MACAU'])||isset($state['_openingTimes']))$state['issueSettings']['marketOverrides']['MACAU']=['openTime'=>$normalized,'source'=>'PERSONAL'];
            if(isset($state['_openingTimes'])){
                $state['_openingTimes']['MACAU']=['openTime'=>$normalized,'source'=>'PERSONAL'];
                if(!isset($state['issueSettings']['marketOverrides']['HONGKONG'])&&($state['_openingTimes']['HONGKONG']['inherited']??false))$state['_openingTimes']['HONGKONG']=$state['_openingTimes']['MACAU']+['inherited'=>true];
            }
            if(array_key_exists('_personalIssueOpeningConfigured',$state))$state['_personalIssueOpeningConfigured']=true;
            $state['issueSettings']['revision']=$revision+1;
            return $state;
        });
        $settings=self::settingsFrom($next,$lottery);return $settings+['message'=>!$settings['schedulingAvailable']?self::SAVED_MESSAGE:($settings['currentScheduleUsesPersonalOpening']?'个人开盘时间已保存；按账户时间管理的期次将使用此设置。':'个人开盘时间已保存；本期按管理员单独安排，个人设置用于后续按账户时间开盘的期次。')];
    }

    private static function settingsFrom(array $state,string $lottery): array
    {
        $market=IssueCatalog::market($state,$lottery);
        $current=$market['current']===null?null:IssueCatalog::current($state,$lottery);
        $schedule=$current===null?['source'=>'UNCONFIGURED']:self::schedule($current);
        $currentTime=$current===null?null:self::clockFromTimestamp($schedule['openAt']);
        $managed=!empty($state['lotteryManagement'][$lottery]['managedIssues'])||!empty($state['issueSettings']['openingManagedIssues'][$lottery]);$target=($state['issueCatalog']??IssueCatalog::seed())['markets'][$lottery]['current'];
        $resolved=$state['_openingTimes'][$lottery]??null;
        $preference=($resolved['source']??null)==='ORGANIZATION'?$resolved['openTime']:(($state['_personalIssueOpeningConfigured']??true)?self::storedPreference($state):($resolved['openTime']??$state['lotteryManagement'][$lottery]['openTime']??self::storedPreference($state)));
        return ['lotteryCode'=>$lottery,'lottery'=>strtolower($lottery),'continuousIntake'=>ContinuousIntake::enabled($state),
            'openTime'=>self::time($preference),
            'dailyOpenTime'=>$preference,'drawTime'=>self::time($market['drawTime']),
            'currentOpenTime'=>$currentTime,
            'source'=>($resolved['source']??null)==='ORGANIZATION'?'ORGANIZATION':($lottery==='HONGKONG'?'MACAU_INHERITED':(self::revision($state)>0||self::time(self::storedPreference($state))!==self::DEFAULT_OPEN_TIME?'LOCAL_PREFERENCE':'LOCAL_DEFAULT')),
            'scheduleSource'=>$schedule['source'],'autoMode'=>(bool)($state['lotteryManagement'][$lottery]['autoMode']??false),'schedulingAvailable'=>$managed,
            'currentScheduleUsesPersonalOpening'=>(bool)($state['issueSettings']['openingManagedIssues'][$lottery][$target]['accountOpening']??$state['lotteryManagement'][$lottery]['managedIssues'][$target]['accountOpening']??false),
            'pending'=>$managed&&$target!==($current['issueNumber']??null),'effectiveIssueNumber'=>$managed?$target:null,'effectiveAfterIssue'=>null,
            'revision'=>self::revision($state)];
    }

    private static function schedule(array $row): array
    {
        if(is_string($row['openAt']??null)&&$row['openAt']!=='')
            return ['openAt'=>$row['openAt'],'source'=>$row['scheduleSource']??'IMPORTED_CATALOG'];
        return ['openAt'=>$row['businessDate'].' '.self::DEFAULT_OPEN_TIME,'source'=>'LOCAL_DEFAULT'];
    }

    private static function clockFromTimestamp(string $timestamp): string
    {
        $date=new \DateTimeImmutable($timestamp,new \DateTimeZone('Asia/Shanghai'));
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('H:i:s');
    }

    private static function storedPreference(array $state): string
    {
        $time=$state['issueSettings']['macau']??'17:30';
        self::time($time);
        return $time;
    }

    private static function revision(array $state): int
    {
        return self::revisionInput($state['issueSettings']['revision']??0);
    }

    private static function revisionInput(mixed $value): int
    {
        if((!is_int($value)&&!is_string($value))||!preg_match('/^(?:0|[1-9]\d{0,8})$/D',(string)$value))
            throw new QuickParseException('expectedRevision 格式错误','VALIDATION',422);
        return (int)$value;
    }

    private static function time(mixed $value): string
    {
        if(!is_string($value)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$value))
            throw new QuickParseException('开盘时间须为有效 HH:mm 或 HH:mm:ss','VALIDATION',422);
        return strlen($value)===5?$value.':00':$value;
    }

    private static function lottery(mixed $value): string
    {
        if(!is_string($value))throw new QuickParseException('彩种格式错误','VALIDATION',422);
        $lottery=self::storedLottery($value);
        if(!in_array($lottery,IssueCatalog::MARKETS,true))throw new QuickParseException('彩种无效','VALIDATION',422);
        return $lottery;
    }

    private static function storedLottery(mixed $value): string
    {
        if(!is_string($value))return '';
        $upper=strtoupper($value);
        return $upper==='HONG_KONG'?'HONGKONG':$upper;
    }

    private static function positive(array $query,string $key,int $default,int $max): int
    {
        if(!array_key_exists($key,$query))return $default;
        $value=$query[$key];
        if((!is_int($value)&&!is_string($value))||!preg_match('/^[1-9]\d{0,6}$/D',(string)$value)||(int)$value>$max)
            throw new QuickParseException($key.' 超出允许范围','VALIDATION',422);
        return (int)$value;
    }

    private static function boolean(array $query,string $key,bool $default): bool
    {
        if(!array_key_exists($key,$query))return $default;
        $value=$query[$key];
        if(in_array($value,[true,'true',1,'1'],true))return true;
        if(in_array($value,[false,'false',0,'0'],true))return false;
        throw new QuickParseException($key.' 格式错误','VALIDATION',422);
    }
}
