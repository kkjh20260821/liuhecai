<?php
namespace app\support;

/** Per-market preferences and organization defaults, without materializing reads. */
final class OpeningTimePolicy
{
    public static function business(array $state,string $owner):array
    {return $owner===AccountDirectory::primary($state)['id']?$state:($state['accountBusiness'][$owner]??[]);}
    public static function resolve(array $state,string $owner,string $market):array
    {
        $settings=self::business($state,$owner)['issueSettings']??[];
        $explicit=$settings['marketOverrides'][$market]??null;
        if($explicit)return ['openTime'=>IssueSchedule::clock($explicit['openTime']),'source'=>$explicit['source'],'scopeRoot'=>$explicit['scopeRoot']??null];
        if($market==='HONGKONG'){
            $rule=self::rule($state,$owner,$market);if($rule)return $rule;
            $macau=self::resolve($state,$owner,'MACAU');return $macau+['inherited'=>true];
        }
        $personal=$settings['personalOpeningConfigured']??array_key_exists('macau',$settings);
        if($personal)return ['openTime'=>IssueSchedule::clock($settings['macau']),'source'=>'PERSONAL','scopeRoot'=>null];
        return self::rule($state,$owner,$market)??['openTime'=>$state['lotteryManagement'][$market]['openTime']??'17:30:00','source'=>'PLATFORM','scopeRoot'=>null];
    }
    private static function rule(array $state,string $owner,string $market):?array
    {
        $accounts=AccountDirectory::all($state);$id=$owner;$seen=[];$rules=$state['openingTimeRules'][$market]??[];
        while(isset($accounts[$id])&&!isset($seen[$id])){
            $seen[$id]=true;if(isset($rules[$id]))return ['openTime'=>$rules[$id]['openTime'],'source'=>'ORGANIZATION','scopeRoot'=>$id];
            $id=$accounts[$id]['parentId']??'';
        }
        return isset($rules['*'])?['openTime'=>$rules['*']['openTime'],'source'=>'ORGANIZATION','scopeRoot'=>'*']:null;
    }
    public static function freeze(array $snapshot,string $market,int $now):array
    {
        if(empty($snapshot['lotteryManagement'][$market]['autoMode']))return $snapshot['issueSettings']['openingFreezes'][$market]??[];
        $frozen=$snapshot['issueSettings']['openingFreezes'][$market]??[];$catalog=IssueSchedule::project($snapshot,$market,$now);
        foreach($catalog['items'] as $row){
            $policy=$snapshot['issueSettings']['openingManagedIssues'][$market][$row['issueNumber']]??$snapshot['lotteryManagement'][$market]['managedIssues'][$row['issueNumber']]??null;
            if(!$policy||!($policy['accountOpening']??false)||!empty($row['numbers'])||$row['status']==='SETTLED')continue;
            if(isset($row['openAt'])&&IssueSchedule::timestamp($row['openAt'])->getTimestamp()<=$now)$frozen[$row['issueNumber']]=$row['openAt'];
        }return $frozen;
    }
}
