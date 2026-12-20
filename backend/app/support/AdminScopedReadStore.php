<?php
namespace app\support;

/** Filters the existing read projections to one administrator's current organization. */
final class AdminScopedReadStore extends JsonStore
{
    public function __construct(private JsonStore $root,private string $token,private string $permission) {}
    public function read(): array
    {
        $state=$this->root->read();$actor=AdminAuthService::session($state,$this->token);
        if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(in_array('SUPER_ADMIN',$actor['roles']??[],true))return $state;
        if(!in_array($this->permission,$actor['permissions']??[],true)||!is_string($actor['businessAccountId']??null))throw new AccountException('FORBIDDEN','当前管理员没有此模块或组织范围',403);
        $ids=AdminIdentity::descendants($state,$actor['businessAccountId'],true);$visible=array_fill_keys($ids,true);
        $state['members']=array_values(array_filter($state['members']??[],fn($row)=>isset($visible[(string)($row['accountId']??$row['id']??'')])));
        $state['payments']=array_values(array_filter($state['payments']??[],fn($row)=>isset($visible[(string)($row['accountId']??$row['memberId']??'')])));
        foreach(['adminAudit','adminMemberAudit','membershipCatalogAudit'] as $key)$state[$key]=array_values(array_filter($state[$key]??[],fn($row)=>($row['actor']??null)===$actor['login']));
        $accounts=AccountDirectory::all($state);$root=$accounts[$actor['businessAccountId']];
        $state['identity']=$root;$state['accounts']=array_filter($accounts,fn($row)=>$row['id']!==$root['id']&&isset($visible[$row['id']]));
        foreach(['orders','salespersons','quickTasks'] as $key)$state[$key]=$state['accountBusiness'][$root['id']][$key]??[];
        $state['accountBusiness']=array_intersect_key($state['accountBusiness']??[],$visible);
        unset($state['accountBusiness'][$root['id']]);$state['_adminScope']='MANAGED_ORGANIZATION';
        $state['adminSessions']=array_filter($state['adminSessions']??[],fn($row)=>($row['login']??null)===$actor['login']);
        return $state;
    }
    public function update(callable $mutator): array {throw new \LogicException('Administrator projection is read-only');}
}
