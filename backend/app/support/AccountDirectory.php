<?php
namespace app\support;

/** Login identities are separate from sample finance members. */
final class AccountDirectory
{
    public const PERMISSIONS=['ORDER_REVIEW','WECHAT_AUTOMATION','AUTO_PROCESS'];
    public static function primary(array $state): array
    {
        return ($state['identity']??[])+['id'=>'demo-account','login'=>getenv('DEMO_LOGIN')?:'demo@example.test',
            'displayName'=>'演示账号','passwordHash'=>null,'version'=>1,'status'=>'ACTIVE','parentId'=>null,'depth'=>0,
            'roles'=>['BOSS'],'permissions'=>self::PERMISSIONS,'membershipStatus'=>'DEMO','expiresAt'=>null,'rewardRate'=>0,'revision'=>1];
    }
    public static function all(array $state): array
    {
        $primary=self::primary($state);return [$primary['id']=>$primary]+($state['accounts']??[]);
    }
    public static function find(array $state,string $id): ?array { return self::all($state)[$id]??null; }
    public static function byLogin(array $state,string $login): ?array
    {
        foreach(self::all($state) as $row)if(hash_equals($row['login'],$login))return $row;
        return null;
    }
    public static function save(array &$state,array $account): void
    {
        if($account['id']===self::primary($state)['id'])$state['identity']=$account;
        else $state['accounts'][$account['id']]=$account;
    }
    public static function expired(array $row): bool { return !empty($row['expiresAt'])&&strtotime($row['expiresAt'])<=time(); }
    public static function writable(array $row): void
    {
        if(($row['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('ACCOUNT_DISABLED','账号已停用',403);
        if(self::expired($row))throw new AccountException('MEMBERSHIP_EXPIRED','试用已到期，当前仅可查看历史数据',403);
    }
    public static function publicRow(array $row): array
    {
        $out=array_intersect_key($row,array_flip(['id','login','displayName','parentId','depth','status','membershipStatus','planCode','planName','expiresAt','rewardRate','revision','remark','createdAt']));
        $out['account']=$row['login'];$out['name']=$row['displayName'];
        $out['rewardRate']=(float)($row['rewardRate']??0);
        $out['membershipStatus']=self::expired($row)?'EXPIRED':($row['membershipStatus']??'DEMO');
        return $out;
    }
    public static function revoke(array &$state,array $account): void
    {
        foreach(['sessions','rememberedSessions'] as $bucket)foreach($state[$bucket]??[] as $key=>$row)
            if(($row['accountId']??null)===$account['id']||($row['login']??'')===$account['login'])unset($state[$bucket][$key]);
    }
}
