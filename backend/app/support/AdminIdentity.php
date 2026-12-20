<?php
namespace app\support;

/** Explicit link between a managed administrator and its isolated business root. */
final class AdminIdentity
{
    public static function descendants(array $state,string $root,bool $includeRoot=false): array
    {
        $accounts=AccountDirectory::all($state);$seen=[$root=>true];$pending=[$root];$out=$includeRoot&&isset($accounts[$root])?[$root]:[];
        while($pending){$parent=array_pop($pending);foreach($accounts as $row){
            if(($row['parentId']??null)!==$parent||isset($seen[$row['id']]))continue;
            $seen[$row['id']]=true;$pending[]=$row['id'];
            if(($row['status']??'ACTIVE')!=='DELETED')$out[]=$row['id'];
        }}
        return $out;
    }
    public static function business(array $state,array $credential): ?array
    {
        $id=$credential['businessAccountId']??null;if($id===null)return null;
        $row=AccountDirectory::find($state,$id);
        if(!$row||($row['adminCredentialId']??null)!==$credential['id']||$row['login']!==$credential['login'])throw new \RuntimeException('管理员业务身份关联损坏');
        return $row;
    }
    public static function revoke(array &$state,array $credential): void
    {
        foreach($state['adminSessions']??[] as $key=>$row)if(($row['login']??null)===$credential['login'])unset($state['adminSessions'][$key]);
        if($business=self::business($state,$credential))AccountDirectory::revoke($state,$business);
    }
    public static function syncBusiness(array &$state,array $credential): void
    {
        $row=self::business($state,$credential);if(!$row)return;
        $row['displayName']=$credential['displayName'];$row['status']=($credential['status']??'ENABLED')==='ENABLED'?'ACTIVE':'DISABLED';
        $row['passwordHash']=$credential['passwordHash'];$row['permissions']=array_values(array_unique(array_merge($credential['permissions'],AccountDirectory::PERMISSIONS)));
        $row['roles']=['ADMIN'];$row['version']++;$row['revision']=($row['revision']??1)+1;
        if(isset($credential['passwordChangedAt']))$row['passwordChangedAt']=$credential['passwordChangedAt'];
        AccountDirectory::save($state,$row);self::revoke($state,$credential);
    }
    public static function syncPasswordFromBusiness(array &$state,array $business): void
    {
        if(!isset($business['adminCredentialId']))return;
        $key=hash('sha256',$business['login']);$credential=$state['adminCredentials'][$key]??null;
        if(!$credential||$credential['id']!==$business['adminCredentialId']||($credential['businessAccountId']??null)!==$business['id'])throw new \RuntimeException('管理员凭据关联损坏');
        $credential['passwordHash']=$business['passwordHash'];$credential['version']++;$credential['revision']=($credential['revision']??1)+1;
        $credential['passwordChangedAt']=$business['passwordChangedAt'];$state['adminCredentials'][$key]=$credential;self::revoke($state,$credential);
    }
}
