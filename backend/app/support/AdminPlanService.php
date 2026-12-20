<?php
namespace app\support;

/** Catalog changes never invoke billing or change existing membership entitlements. */
final class AdminPlanService
{
    public function __construct(private JsonStore $store) {}
    public static function capabilities(array $actor): array
    {
        $roles=$actor['roles']??[];$permissions=$actor['permissions']??[];
        $super=in_array('SUPER_ADMIN',$roles,true);$allowed=$super||(in_array('ADMIN',$roles,true)&&in_array('ADMIN_PLANS',$permissions,true));
        return ['read'=>$allowed,'write'=>$allowed,'trialRankingLimit'=>$super];
    }
    private static function actor(array $state,string $token): array
    {
        $actor=AdminAuthService::session($state,$token);
        if($token===''||!is_array($actor)||($actor['expiresAt']??0)<=time())throw new AccountException('AUTH_REQUIRED','管理员会话无效',401);
        if(!is_array($actor['roles']??null)||!is_array($actor['permissions']??[])||!is_string($actor['login']??null)||$actor['login']===''||!self::capabilities($actor)['read'])throw new AccountException('FORBIDDEN','当前管理员没有套餐管理权限',403);
        return $actor;
    }
    private static function row(array $plan,array $catalog,array $actor): array
    {
        $capabilities=self::capabilities($actor);if($plan['planCode']==='TRIAL')$capabilities['write']=$capabilities['trialRankingLimit'];
        return array_merge($plan,['catalogVersion'=>$catalog['catalogVersion'],'capabilities'=>$capabilities]);
    }
    public function authorize(string $token): void {self::actor($this->store->read(),$token);}
    public function listing(string $token,array $query=[]): array
    {
        $state=$this->store->read();$actor=self::actor($state,$token);
        if(array_diff(array_keys($query),['_'])||(isset($query['_'])&&!is_string($query['_'])&&!is_int($query['_'])))throw new \InvalidArgumentException('套餐目录查询参数无效');
        $catalog=(new MembershipCatalog())->read($state);return array_map(fn($plan)=>self::row($plan,$catalog,$actor),$catalog['plans']);
    }
    private static function input(string $code,array $input,string $header): array
    {
        if(!MembershipCatalog::validCode($code))throw new \InvalidArgumentException('编码须为2至16位大写字母、数字或下划线，以字母开头');
        if(array_diff(array_keys($input),array_merge(MembershipCatalog::FIELDS,['revision','catalogVersion','requestId'])))throw new \InvalidArgumentException('套餐修改包含未知字段');
        $revision=$input['revision']??null;$version=$input['catalogVersion']??null;$key=$input['requestId']??$header;
        if(!is_int($revision)||$revision<0)throw new \InvalidArgumentException('套餐revision无效');
        if(!is_string($version)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$version))throw new \InvalidArgumentException('目录版本无效');
        if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$key)||($header!==''&&$header!==$key))throw new \InvalidArgumentException('请求编号缺失或不一致');
        return ['revision'=>$revision,'catalogVersion'=>$version,'requestId'=>$key]+MembershipCatalog::fields(array_intersect_key($input,array_flip(MembershipCatalog::FIELDS)));
    }
    public function save(string $token,string $code,array $input,string $header=''): array
    {
        $result=[];
        $this->store->update(function(array $state)use($token,$code,$input,$header,&$result){
            $actor=self::actor($state,$token);if($code==='TRIAL'&&!self::capabilities($actor)['trialRankingLimit'])throw new AccountException('FORBIDDEN','只有超级管理员可以修改试用条数',403);
            $data=self::input($code,$input,$header);$fingerprint=hash('sha256',json_encode([$code,$data],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $key=hash('sha256',$actor['login'].'|'.$data['requestId']);$receipt=$state['membershipCatalogReceipts'][$key]??null;
            if($receipt){if(!hash_equals($receipt['fingerprint'],$fingerprint))throw new AccountException('IDEMPOTENCY_CONFLICT','相同请求编号的内容不同',409);$result=$receipt['response'];$result['capabilities']=self::row($result,['catalogVersion'=>$result['catalogVersion']],$actor)['capabilities'];$result['replayed']=true;return $state;}
            $service=new MembershipCatalog();$catalog=$service->read($state);$current=null;$index=null;
            foreach($catalog['plans'] as $i=>$plan)if($plan['planCode']===$code){$current=$plan;$index=$i;break;}
            if(!hash_equals($catalog['catalogVersion'],$data['catalogVersion']))throw new AccountException('CATALOG_CHANGED','套餐目录已变化，请刷新并重新核对草稿',409);
            if(($current['revision']??0)!==$data['revision'])throw new AccountException('PLAN_CHANGED','套餐已变化，请刷新并重新核对草稿',409);
            $fields=array_intersect_key($data,array_flip(MembershipCatalog::FIELDS));
            if($code==='TRIAL'){
                if($current===null)throw new AccountException('PLAN_CHANGED','试用套餐缺失',409);
                foreach(MembershipCatalog::FIELDS as $field)if($field!=='rankingLimit'&&$fields[$field]!==$current[$field])throw new \InvalidArgumentException('试用套餐仅允许修改可查看条数');
            }
            $saved=['planCode'=>$code]+$fields+['revision'=>$data['revision']+1];
            if($index===null)$catalog['plans'][]=$saved;else $catalog['plans'][$index]=$saved;
            usort($catalog['plans'],fn($a,$b)=>$a['sortOrder']<=>$b['sortOrder']?:((float)$a['price']<=>(float)$b['price'])?:strcmp($a['planCode'],$b['planCode']));
            $catalog['catalogVersion']='local_'.bin2hex(random_bytes(16));$catalog['catalogMode']='LOCAL_CONFIGURED';$catalog['updatedAt']=gmdate(DATE_ATOM);
            $catalog['history'][]=MembershipCatalog::snapshot($catalog);$state['membershipCatalog']=$catalog;
            $service->read($state); // Validate the complete persisted representation before committing it.
            $result=self::row($saved,$catalog,$actor)+['requestId'=>$data['requestId'],'replayed'=>false];
            $state['membershipCatalogReceipts'][$key]=['fingerprint'=>$fingerprint,'response'=>$result,'createdAt'=>$catalog['updatedAt']];
            $state['membershipCatalogAudit'][]=['id'=>'plan_audit_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'planCode'=>$code,'requestId'=>$data['requestId'],
                'action'=>$current?'PLAN_UPDATED':'PLAN_CREATED','previousCatalogVersion'=>$data['catalogVersion'],'catalogVersion'=>$catalog['catalogVersion'],
                'before'=>$current,'after'=>$saved,'createdAt'=>$catalog['updatedAt']];
            return $state;
        });return $result;
    }
}
