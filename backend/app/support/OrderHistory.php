<?php
namespace app\support;

/** Explicit historical reads do not change the account's active intake issue. */
final class OrderHistory
{
    public static function issue(array $state,array $query,string $market): string
    {
        $scope=OrderQuery::text($query,'periodScope','CURRENT');
        if(!in_array($scope,['CURRENT','HISTORY'],true))throw new \InvalidArgumentException('统计期次范围无效');
        $catalog=IssueCatalog::market($state,$market);
        if($scope==='CURRENT'){
            $current=IssueCatalog::current($state,$market)['issueNumber'];
            $issue=OrderQuery::text($query,'issueNumber',$current);
            if($issue!==$current)throw new QuickParseException('当前期已变化，请刷新后重新核对','ISSUE_CHANGED',409);
            return $issue;
        }
        $issue=OrderQuery::text($query,'issueNumber');
        if(!preg_match('/^\d{7}$/D',$issue))throw new \InvalidArgumentException('统计期号无效');
        foreach($catalog['items'] as $row)if($row['issueNumber']===$issue){IssueDeletionGuard::available($state,$market,$issue);return $issue;}
        throw new QuickParseException('该期不存在或已删除，请重新选择','ISSUE_NOT_FOUND',404);
    }

    public static function periods(array $state,string $owner,string $market): array
    {
        $catalog=IssueCatalog::market($state,$market);$counts=[];
        foreach(OrderLedger::visible($state,$owner) as $order)
            if(OrderLedger::active($order)&&($order['lotteryCode']??'MACAU')===$market)
                $counts[$order['issueNumber']]=($counts[$order['issueNumber']]??0)+1;
        $items=[];
        foreach($catalog['items'] as $row)$items[]=['issueNumber'=>$row['issueNumber'],'businessDate'=>$row['businessDate']??null,
            'status'=>$row['status'],'betCount'=>$counts[$row['issueNumber']]??0];
        usort($items,fn($a,$b)=>strcmp($b['issueNumber'],$a['issueNumber']));
        return ['lotteryCode'=>$market,'currentIssueNumber'=>$catalog['current'],'items'=>$items];
    }
}
