<?php
namespace app\support;

/** Pure schedule projection: only explicitly managed issues participate, never imported history. */
final class IssueSchedule
{
    public static function clock(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$value))throw new \InvalidArgumentException('开盘时间须为HH:mm:ss');return strlen($value)===5?$value.':00':$value;
    }
    public static function timestamp(mixed $value):\DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(Z|[+-]\d{2}:\d{2})?$/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[4]>23||(int)$m[5]>59||(int)$m[6]>59)throw new \InvalidArgumentException('期次时间无效');
        if(str_contains($value,'T')&&empty($m[7]))throw new \InvalidArgumentException('ISO时间须包含时区');
        if(isset($m[7])&&$m[7]!=='Z'&&((int)substr($m[7],1,2)>14||(int)substr($m[7],4,2)>59||((int)substr($m[7],1,2)===14&&(int)substr($m[7],4,2)!==0)))throw new \InvalidArgumentException('期次时区无效');
        return (new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai')))->setTimezone(new \DateTimeZone('Asia/Shanghai'));
    }
    public static function opening(string $drawAt,string $clock):string
    {
        $draw=self::timestamp($drawAt);$open=$draw->setTime(...array_map('intval',explode(':',self::clock($clock))));
        if($open>=$draw)$open=$open->modify('-1 day');return $open->format(DATE_ATOM);
    }
    public static function project(array $state,string $market,?int $now=null):array
    {
        if(ContinuousIntake::enabled($state))return ContinuousIntake::project($state,$market,$now);
        $now??=time();$catalog=($state['issueCatalog']??IssueCatalog::seed())['markets'][$market];$management=$state['lotteryManagement'][$market]??null;
        $local=$state['issueSettings']['openingManagedIssues'][$market]??[];if(!$management&&!$local)return $catalog;
        $management??=['openTime'=>'17:30:00'];$managed=array_replace($management['managedIssues']??[],$local);$effective=[];
        foreach($catalog['items'] as &$row){
            $policy=$managed[$row['issueNumber']]??null;if(!$policy)continue;
            $openAt=$row['openAt']??null;
            if($policy['accountOpening']??false){$personal=$state['_personalIssueOpeningConfigured']??isset($state['issueSettings']['macau']);$clock=$state['_openingTimes'][$market]['openTime']??($personal?($state['issueSettings']['macau']??$management['openTime']):$management['openTime']);$openAt=$state['issueSettings']['openingFreezes'][$market][$row['issueNumber']]??self::opening($row['drawAt'],self::clock($clock));}
            if($openAt===null)continue;$open=self::timestamp($openAt)->getTimestamp();$draw=self::timestamp($row['drawAt'])->getTimestamp();$row['openAt']=$openAt;
            if($row['status']!=='SETTLED')$row['status']=!isset($state['issueDeletionFences'][$market.':'.$row['issueNumber']])&&empty($row['numbers'])&&$now>=$open&&$now<$draw?'OPEN':'CLOSED';
            $row['scheduleSource']=($policy['accountOpening']??false)?'MANAGED_ACCOUNT_SCHEDULE':'MANAGED_PLATFORM_SCHEDULE';$row['schedulingAvailable']=true;$row['revision']=$policy['revision']??1;$effective[$row['issueNumber']]=['open'=>$open,'row'=>$row];
        }unset($row);
        // A newly scheduled target does not become an account's current issue before its own opening.
        $seen=[];while(isset($effective[$catalog['current']])&&$now<$effective[$catalog['current']]['open']){
            $current=$catalog['current'];if(isset($seen[$current]))break;$seen[$current]=true;$prior=$managed[$current]['previousCurrent']??null;
            if(!$prior||!in_array($prior,array_column($catalog['items'],'issueNumber'),true)){$catalog['referenceIssueNumber']=$catalog['current'];$catalog['current']=null;break;}$catalog['current']=$prior;
        }
        return $catalog;
    }
}
