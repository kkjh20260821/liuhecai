<?php
namespace app\support;

/** Shared read-only catalog projection; writes are owned by AdminPlanService's root transaction. */
final class MembershipCatalog
{
    public const FIELDS=['planName','price','durationDays','active','sortOrder','rankingLimit','permissions'];
    public const FEATURES=['ADMIN_REPLENISHMENT','AUTO_PROCESS','FREQUENCY_RANK','IMAGE_BET','ORDER_REVIEW','SALESPERSON_VIEW','WECHAT_AUTOMATION'];
    public const REQUIRED=['IMAGE_BET','FREQUENCY_RANK','ADMIN_REPLENISHMENT'];
    public function __construct(private ?string $referencePath=null) {}

    public static function validCode(mixed $code): bool {return is_string($code)&&preg_match('/^[A-Z][A-Z0-9_]{1,15}$/D',$code)===1;}
    public static function price(mixed $value): string
    {
        if((!is_string($value)&&!is_int($value)&&!is_float($value))||!preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D',(string)$value))throw new \InvalidArgumentException('价格须为0至99999999.99，最多两位小数');
        [$whole,$fraction]=array_pad(explode('.',(string)$value),2,'');return $whole.'.'.str_pad($fraction,2,'0');
    }
    public static function fields(array $input): array
    {
        if(array_diff(self::FIELDS,array_keys($input))||array_diff(array_keys($input),self::FIELDS))throw new \InvalidArgumentException('套餐字段不完整或包含未知字段');
        $name=$input['planName'];
        if(!is_string($name)||!mb_check_encoding($name,'UTF-8')||trim($name)===''||mb_strlen(trim($name))>64)throw new \InvalidArgumentException('套餐名称须为1至64字');
        $input['planName']=trim($name);$input['price']=self::price($input['price']);
        foreach(['durationDays'=>[1,366],'rankingLimit'=>[1,2147483647],'sortOrder'=>[0,1000000]] as $key=>[$min,$max])
            if(!is_int($input[$key])||$input[$key]<$min||$input[$key]>$max)throw new \InvalidArgumentException($key.'超出支持的整数范围');
        if(!is_bool($input['active']))throw new \InvalidArgumentException('启用状态必须是布尔值');
        $permissions=$input['permissions'];
        if(!is_array($permissions)||!array_is_list($permissions)||count($permissions)>count(self::FEATURES))throw new \InvalidArgumentException('套餐权限格式无效');
        foreach($permissions as $permission)if(!is_string($permission)||!in_array($permission,self::FEATURES,true))throw new \InvalidArgumentException('包含未知套餐权限');
        if(count(array_unique($permissions))!==count($permissions)||array_diff(self::REQUIRED,$permissions))throw new \InvalidArgumentException('套餐权限重复或缺少必选功能');
        sort($permissions,SORT_STRING);$input['permissions']=$permissions;
        return array_replace(array_fill_keys(self::FIELDS,null),$input);
    }
    private static function invalid(): never {throw new AccountException('MEMBERSHIP_CATALOG_INVALID','套餐目录不完整，请联系管理员核对',409);}
    private static function instant(mixed $value): bool
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D',$value)||preg_match('/[+-]14:(?!00)/',$value))return false;
        try{$d=new \DateTimeImmutable($value);$e=\DateTimeImmutable::getLastErrors();return (!$e||(!$e['warning_count']&&!$e['error_count']))&&(int)$d->format('Y')>=1970&&(int)$d->format('Y')<=9998;}catch(\Throwable){return false;}
    }
    public static function snapshot(array $catalog): array {return array_intersect_key($catalog,array_flip(['catalogVersion','catalogMode','observedAt','updatedAt','paymentAvailable','plans']));}
    private static function validateSnapshot(array $catalog,bool $reference): array
    {
        if(!is_string($catalog['catalogVersion']??null)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$catalog['catalogVersion'])||($catalog['catalogMode']??null)!==($reference?'REFERENCE':'LOCAL_CONFIGURED')||($catalog['paymentAvailable']??null)!==false||!self::instant($catalog['observedAt']??null)||($reference?($catalog['updatedAt']??null)!==null:!self::instant($catalog['updatedAt']??null))||!is_array($catalog['plans']??null)||!array_is_list($catalog['plans'])||!$catalog['plans'])self::invalid();
        $codes=[];$plans=[];
        foreach($catalog['plans'] as $row){
            if(!is_array($row)||!self::validCode($row['planCode']??null)||isset($codes[$row['planCode']])||!is_int($row['revision']??null)||$row['revision']<1)self::invalid();
            if(array_diff(array_keys($row),array_merge(self::FIELDS,['planCode','revision'])))self::invalid();
            $fields=self::fields(array_intersect_key($row,array_flip(self::FIELDS)));
            if($fields['price']!==$row['price']||$fields['planName']!==$row['planName'])self::invalid();
            if($row['planCode']==='TRIAL'&&($fields['price']!=='0.00'||!$fields['active']||$fields['permissions']!==self::FEATURES))self::invalid();
            $codes[$row['planCode']]=true;$plans[]=['planCode'=>$row['planCode']]+$fields+['revision'=>$row['revision']];
        }
        if(!isset($codes['TRIAL']))self::invalid();
        usort($plans,fn($a,$b)=>$a['sortOrder']<=>$b['sortOrder']?:((float)$a['price']<=>(float)$b['price'])?:strcmp($a['planCode'],$b['planCode']));
        $catalog['plans']=$plans;return self::snapshot($catalog)+['updatedAt'=>null];
    }
    public function read(array $state): array
    {
        try{
            if(!array_key_exists('membershipCatalog',$state)){
                $raw=@file_get_contents($this->referencePath??dirname(__DIR__,2).'/database/seeds/membership-plans-reference-20261124-v1.json');
                if($raw===false)self::invalid();$seed=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($seed)||!is_array($seed['plans']??null))self::invalid();
                foreach($seed['plans'] as &$row){if(!is_array($row))self::invalid();$row['revision']=1;}unset($row);
                $catalog=self::validateSnapshot($seed,true);return $catalog+['history'=>[$catalog]];
            }
            $stored=$state['membershipCatalog'];if(!is_array($stored))self::invalid();
            $catalog=self::validateSnapshot($stored,false);$history=$stored['history']??null;
            if(!is_array($history)||!array_is_list($history)||count($history)<2)self::invalid();
            $versions=[];$checked=[];$trial=null;
            foreach($history as $i=>$version){
                if(!is_array($version))self::invalid();$version=self::validateSnapshot($version,$i===0);
                if(isset($versions[$version['catalogVersion']])||$version['observedAt']!==$catalog['observedAt'])self::invalid();
                $versions[$version['catalogVersion']]=true;
                foreach($version['plans'] as $p)if($p['planCode']==='TRIAL'){$fixed=array_diff_key($p,array_flip(['rankingLimit','revision']));if($trial!==null&&$trial!==$fixed)self::invalid();$trial=$fixed;}
                $checked[]=$version;
            }
            if(end($checked)!==$catalog)self::invalid();
            return $catalog+['history'=>$checked];
        }catch(AccountException $e){throw $e;}catch(\Throwable){self::invalid();}
    }
    public static function publicPlans(array $catalog): array
    {return array_map(fn($row)=>array_diff_key($row,['revision'=>true]),$catalog['plans']);}
}
