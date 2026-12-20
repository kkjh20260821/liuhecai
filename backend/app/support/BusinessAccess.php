<?php
namespace app\support;

/** Local HTTP module policy. Source route guards do not prove its server policy. */
final class BusinessAccess
{
    public static function restricted(array $account): bool
    {
        $roles=$account['roles']??[];
        return in_array('ADMIN',$roles,true)&&!in_array('SUPER_ADMIN',$roles,true);
    }

    /** Any listed module is sufficient; some endpoints are shared by several pages. */
    public static function modules(string $path,string $method): array
    {
        if(str_starts_with($path,'/wechat/'))return ['BUSINESS_SALESPERSONS'];
        if(str_starts_with($path,'/data-center/'))return ['BUSINESS_DATA_CENTER'];
        if($path==='/salespersons'||str_starts_with($path,'/salespersons/'))
            return $method==='GET'?['BUSINESS_DATA_CENTER','BUSINESS_SALESPERSONS','BUSINESS_ORDER_REVIEW','BUSINESS_ISSUES']:['BUSINESS_SALESPERSONS'];
        if($path==='/issues'||$path==='/issues/status'||str_starts_with($path,'/issue-settings/'))return ['BUSINESS_ISSUES'];
        if($path==='/client-downloads'||str_starts_with($path,'/client-downloads/'))return ['BUSINESS_DOWNLOAD'];
        if($path==='/account/devices'||str_starts_with($path,'/account/devices/')||$path==='/account/subscriptions'||$path==='/account/payments')return ['BUSINESS_ACCOUNT'];
        // Source settings expose downline recharge independently of invitation
        // navigation. These reads and transfer retain their own service guards.
        // Renewal is authorized by MembershipPurchaseService against the current
        // payer/target snapshot. Keep it reachable for an expired payer's own
        // renewal; the service still rejects expired/disabled downline targets.
        if(($method==='POST'&&preg_match('#^/invites/[^/]+/(renewal-intents|renew)$#',$path))||
            ($method==='GET'&&in_array($path,['/invites','/invites/plans','/invites/catalog','/invites/wallet-recipients'],true))||
            ($method==='POST'&&preg_match('#^/invites/[^/]+/wallet-transfer$#',$path)))return [];
        if($path==='/invites'||str_starts_with($path,'/invites/')||$path==='/rewards'||$path==='/rewards/invitations')return ['BUSINESS_INVITES'];
        if($path==='/account/order-exports')return ['BUSINESS_SALESPERSONS','BUSINESS_ORDER_REVIEW'];
        if(in_array($path,['/bets/settlements','/bets/updates'],true)&&$method==='GET')return ['BUSINESS_DATA_CENTER','BUSINESS_SALESPERSONS','BUSINESS_ORDER_REVIEW','BUSINESS_ISSUES'];
        if($path==='/bets/manual'||$path==='/bets/manual/combination'||str_starts_with($path,'/bets/manual/submissions/')||
            $path==='/bets/play-context'||$path==='/bets/quick/conditions'||$path==='/bets/quick/preview'||
            $path==='/bets/quick/tasks'||str_starts_with($path,'/bets/quick/tasks/')||
            preg_match('#^/bets/quick/[^/]+/insert-after$#',$path)||($path==='/bets/tema'&&$method==='POST'))return ['BUSINESS_SALESPERSONS'];
        if($path==='/bets'||str_starts_with($path,'/bets/'))return ['BUSINESS_SALESPERSONS','BUSINESS_ORDER_REVIEW'];
        return [];
    }

    public static function assertAllowed(array $account,string $path,string $method): void
    {
        if(!self::restricted($account))return;
        // The published expired-account flow precedes module checks and retains
        // wallet/invitation reads. Existing services still reject expired writes.
        if(($account['trialExpired']??false)&&$method==='GET'&&($path==='/invites'||str_starts_with($path,'/invites/'))&&
            !($path==='/invites/rebates'||str_starts_with($path,'/invites/rebates/')))return;
        $required=self::modules($path,$method);
        if($required&&!array_intersect($required,$account['permissions']??[]))
            throw new AccountException('PERMISSION_REQUIRED','当前账号没有访问此业务模块的权限',403);
    }
}
