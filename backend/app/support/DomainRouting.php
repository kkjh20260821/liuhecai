<?php
namespace app\support;

final class DomainRouting
{
    public static function platformHosts(): array
    {
        return array_values(array_filter(array_map(fn($s)=>strtolower(trim($s)),explode(',',getenv('DOMAIN_PLATFORM_HOSTS')?:'localhost,127.0.0.1,::1'))));
    }
    public static function host(string $raw): string
    {
        $host=parse_url('http://'.$raw,PHP_URL_HOST);
        if(!is_string($host)||$host===''||preg_match('/[\s\\\\\/@?#]/',$raw))throw new AccountException('DOMAIN_NOT_ALLOWED','请求入口无效',403);
        $host=strtolower(rtrim(trim($host,'[]'),'.'));return filter_var($host,FILTER_VALIDATE_IP)?inet_ntop(inet_pton($host)):$host;
    }
    public static function binding(array $state,string $raw,bool $active=true): ?array
    {
        $host=self::host($raw);
        foreach($state['adminDomains']??[] as $id=>$row)if($row['hostname']===$host){
            $owner=AdminRoleService::target($state,(string)$id);
            if($active&&($row['status']!=='ACTIVE'||($owner['status']??'ENABLED')!=='ENABLED'))throw new AccountException('DOMAIN_NOT_ACTIVE','该专属入口尚未生效或已停用',403);
            return $row+['adminId'=>$id,'businessAccountId'=>$owner['businessAccountId']??null,'username'=>$owner['login'],'ownerEnabled'=>($owner['status']??'ENABLED')==='ENABLED'];
        }
        if(!in_array($host,self::platformHosts(),true))throw new AccountException('DOMAIN_NOT_ALLOWED','该域名未配置为访问入口',403);
        return null;
    }
    public static function assertAccount(array $state,?array $binding,?array $account): void
    {
        if(!$binding)return;
        if(!$account||!in_array($account['id'],AdminIdentity::descendants($state,(string)$binding['businessAccountId'],true),true))throw new AccountException('DOMAIN_ACCOUNT_FORBIDDEN','该账号不属于当前专属入口',403);
    }
    public static function probe(array $state,string $host): array
    {
        $binding=self::binding($state,$host,false);
        if(!$binding)throw new AccountException('DOMAIN_NOT_FOUND','该入口没有域名配置',404);
        return array_intersect_key($binding,array_flip(['hostname','adminId','challenge']));
    }
}
