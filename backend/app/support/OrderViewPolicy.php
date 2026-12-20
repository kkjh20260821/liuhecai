<?php
namespace app\support;

/** Viewing rights come from the purchased membership, never the export meter. */
final class OrderViewPolicy
{
    private static function entitlement(array $state,string $owner): ?array
    {
        if(isset($state['_account'])&&(string)$state['_account']['id']!==$owner)
            throw new AccountException('ACCOUNT_NOT_FOUND','账号范围不匹配',404);
        $entitlement=MembershipEntitlements::fromBusinessSnapshot($state);
        if($entitlement===null){
            if(!AccountDirectory::find($state,$owner))return null;
            $entitlement=MembershipEntitlements::resolve($state,$owner);
        }
        return $entitlement;
    }

    public static function configuredLimit(array $state,string $owner): ?int
    {
        $entitlement=self::entitlement($state,$owner);
        $limit=$entitlement['rankingLimit']??null;
        if($limit!==null&&(!is_int($limit)||$limit<0))throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员查看额度无效',409);
        return $limit;
    }

    public static function limit(array $state,string $owner): ?int
    {
        $entitlement=self::entitlement($state,$owner);
        if($entitlement!==null&&!$entitlement['active'])return 0;
        return self::configuredLimit($state,$owner);
    }

    /** Orders already belong to one owner; choose the shared market window before filters. */
    public static function window(array $orders,string $lottery,string $issue,?int $limit): array
    {
        $current=array_values(array_filter($orders,static fn(array $order): bool=>OrderLedger::active($order)
            &&($order['lotteryCode']??'MACAU')===$lottery&&$order['issueNumber']===$issue));
        $current=array_reverse($current);
        return $limit===null?$current:array_slice($current,0,$limit);
    }

    public static function assertOrder(array $state,string $owner,array $order,bool $historicalRead=false): void
    {
        $limit=self::limit($state,$owner);
        if($limit===null)return;
        $issue=$historicalRead?OrderHistory::issue($state,['periodScope'=>'HISTORY','issueNumber'=>$order['issueNumber']],$order['lotteryCode']):IssueCatalog::current($state,$order['lotteryCode'])['issueNumber'];
        foreach(self::window(OrderLedger::visible($state,$owner),$order['lotteryCode'],$issue,$limit) as $visible)
            if($visible['id']===$order['id'])return;
        throw new QuickParseException('单据超出当前套餐可查看范围','ORDER_VIEW_LIMIT_EXCEEDED',403);
    }
}
