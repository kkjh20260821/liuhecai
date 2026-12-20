<?php
namespace app\support;

/** Selects actual local records; never invents remote WeChat messages or image records. */
final class IssueDeletionScope
{
    public const COLLECTIONS=['orders','lastRequestIds','quickTasks','quickImageCases','quickImageCaseReceipts','orderActions','orderActionReceipts','orderRevisions','orderReviewReceipts','textReviews','orderExports','exportReceipts','exportedOrders','temaReplenishments','temaReplenishmentReceipts'];
    public static function &business(array &$s,string $owner):array
    {if($owner===AccountDirectory::primary($s)['id'])return $s;return $s['accountBusiness'][$owner];}
    public static function buckets(array $s):array
    {
        $id=AccountDirectory::primary($s)['id'];$out=[$id=>$s];foreach($s['accountBusiness']??[] as $owner=>$b){if((string)$owner===$id||!AccountDirectory::find($s,(string)$owner))throw new \RuntimeException('账号业务分区无效');$out[(string)$owner]=$b;}return $out;
    }
    public static function row(array $s,string $market,string $issue):array
    {
        if(!preg_match('/^20\d{5}$/D',$issue))throw new \InvalidArgumentException('期号格式无效');$row=self::findRow($s,$market,$issue);if($row!==null)return $row;
        throw new AccountException('ISSUE_NOT_FOUND','期次不存在',404);
    }
    public static function findRow(array $s,string $market,string $issue):?array
    {foreach(($s['issueCatalog']??IssueCatalog::seed())['markets'][$market]['items'] as $row)if($row['issueNumber']===$issue)return $row;return null;}
    public static function time(mixed $value):?float
    {try{return (float)IssueSchedule::timestamp($value)->format('U.u');}catch(\Throwable){return null;}}
    public static function iso(float $time):string
    {return \DateTimeImmutable::createFromFormat('U.u',sprintf('%.6F',$time))->format('Y-m-d\TH:i:s.uP');}
    private static function opening(array $s,string $owner,string $market,array $row):string
    {
        $b=OpeningTimePolicy::business($s,$owner);$policy=$b['issueSettings']['openingManagedIssues'][$market][$row['issueNumber']]??$s['lotteryManagement'][$market]['managedIssues'][$row['issueNumber']]??null;
        if(!($policy['accountOpening']??false)&&isset($row['openAt']))return $row['openAt'];
        return $b['issueSettings']['openingFreezes'][$market][$row['issueNumber']]??IssueSchedule::opening($row['drawAt'],OpeningTimePolicy::resolve($s,$owner,$market)['openTime']);
    }
    public static function windows(array $s,string $market,string $issue,float $now):array
    {
        $row=self::row($s,$market,$issue);$out=[];
        foreach(self::buckets($s) as $owner=>$b){$start=self::time(self::opening($s,$owner,$market,$row));$end=$now;
            foreach(($s['issueCatalog']??IssueCatalog::seed())['markets'][$market]['items'] as $next)if(self::time($next['drawAt'])>self::time($row['drawAt'])){$opening=self::time(self::opening($s,$owner,$market,$next));if($opening!==null&&$opening>$start)$end=min($end,$opening);}
            if($start===null)throw new \RuntimeException('账号历史开盘时间不完整');$out[$owner]=['startsAt'=>self::iso($start),'endsAt'=>self::iso(max($start,$end))];
        }return $out;
    }
    public static function belongs(mixed $row,string $market,string $issue):bool
    {return is_array($row)&&($row['lotteryCode']??null)===$market&&($row['issueNumber']??null)===$issue;}
    public static function references(mixed $row,array $ids):bool
    {
        if(!is_array($row))return false;
        if(isset($row['id'],$ids[$row['id']])&&(isset($row['playCode'])||isset($row['playName'])))return true;
        foreach($row as $key=>$value){if(in_array($key,['orderId','orderIds','targetOrderId','scopeOrderIds','sourceOrderId'],true))foreach(is_array($value)?$value:[$value] as $id)if(is_string($id)&&isset($ids[$id]))return true;if(is_array($value)&&self::references($value,$ids))return true;}return false;
    }
    public static function workMatches(array $row,array $window,array $orderIds):bool
    {
        if(self::references($row,$orderIds))return true;$time=self::time($row['createdAt']??null);return $time!==null&&$time>=self::time($window['startsAt'])&&$time<self::time($window['endsAt']);
    }
    public static function manifest(array $s,string $market,string $issue,array $windows):array
    {
        $units=[];foreach(self::buckets($s) as $owner=>$b){$ids=[];$caseIds=[];$requestIds=[];
            foreach($b['orders']??[] as $o)if(self::belongs($o,$market,$issue)){if(!OrderLedger::owned($o,$owner)||!is_string($o['id']??null)||isset($ids[$o['id']]))throw new \RuntimeException('待清理订单归属或身份无效');$ids[$o['id']]=true;}
            foreach($b['quickImageCases']??[] as $o)if(self::workMatches($o,$windows[$owner],$ids))$caseIds[$o['id']]=true;
            foreach($b['temaReplenishments']??[] as $o)if(self::belongs($o,$market,$issue))$requestIds[$o['requestId']]=true;
            foreach(self::COLLECTIONS as $collection){$records=$b[$collection]??[];if(!is_array($records))throw new \RuntimeException('关联记录集合无效');$list=array_is_list($records);
                foreach($records as $key=>$record){$selected=match($collection){
                    'orders','temaReplenishments'=>self::belongs($record,$market,$issue),
                    'quickTasks','quickImageCases'=>is_array($record)&&self::workMatches($record,$windows[$owner],$ids),
                    'quickImageCaseReceipts'=>is_array($record)&&isset($caseIds[$record['caseId']??'']),
                    'temaReplenishmentReceipts'=>isset($requestIds[$key]),
                    'exportedOrders'=>(string)$key===hash('sha256',$owner.':'.$market.':'.$issue),
                    default=>self::belongs($record,$market,$issue)||self::references($record,$ids),
                };
                    if(in_array($collection,['quickTasks','quickImageCases'],true)&&is_array($record)&&self::time($record['createdAt']??null)===null&&!self::references($record,$ids))throw new AccountException('DELETION_SCOPE_INCOMPLETE','工作台记录缺少有效时间，无法确认清理范围',409);
                    if(in_array($collection,['quickTasks','quickImageCases'],true)&&is_array($record)&&($record['ownerId']??$owner)!==$owner)throw new AccountException('DELETION_SCOPE_INCOMPLETE','工作台记录归属与账号分区不一致',409);
                    if($selected)$units[]=['owner'=>$owner,'collection'=>$collection,'key'=>$key,'list'=>$list,'record'=>$record,'hash'=>ParserRuleConfig::digest($record)];
                }
            }
        }return $units;
    }
    public static function unitIdentity(array $unit):string
    {return ParserRuleConfig::digest([$unit['owner'],$unit['collection'],$unit['list']?null:$unit['key'],$unit['list'],$unit['hash']]);}
    public static function committedUnits(array $s):array
    {
        $receipts=[];foreach($s['issueDeletionJobs']??[] as $job)if($job['prepared']??false)for($i=0;$i<($job['completed']??0);$i++){$unit=$job['units'][$i]??null;if($unit)$receipts[self::unitIdentity($unit)]=true;}return $receipts;
    }
    public static function remove(array &$s,array $unit,?array $committed=null):void
    {
        $b=&self::business($s,$unit['owner']);$rows=$b[$unit['collection']]??[];$key=null;
        if(!$unit['list']){if(array_key_exists($unit['key'],$rows)&&ParserRuleConfig::digest($rows[$unit['key']])===$unit['hash'])$key=$unit['key'];}
        else foreach($rows as $i=>$r)if(ParserRuleConfig::digest($r)===$unit['hash']){$key=$i;break;}
        if($key===null){
            $changed=!$unit['list']&&array_key_exists($unit['key'],$rows);
            if($unit['list']&&isset($unit['record']['id']))foreach($rows as $r)if(is_array($r)&&($r['id']??null)===$unit['record']['id']){$changed=true;break;}
            if(!$changed&&isset(($committed??self::committedUnits($s))[self::unitIdentity($unit)]))return;
            throw new AccountException('DELETION_RECORD_CHANGED','准备后的记录已变化，未覆盖删除',409);
        }
        unset($rows[$key]);$b[$unit['collection']]=$unit['list']?array_values($rows):$rows;unset($b);
    }
}
