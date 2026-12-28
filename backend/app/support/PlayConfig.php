<?php
namespace app\support;

use InvalidArgumentException;

/** Local defaults follow the published form initializer, not any user's current settings. */
final class PlayConfig
{
    public static function defaults(): array
    {
        $values=[
            'TE_MA'=>[47,null,4,null],'PING_MA'=>[7,null,8,null],
            'PING_TE_WEI'=>[1.8,2,3,5],'PING_TE_XIAO'=>[2,1.8,6,3],
            'SAN_ZHONG_SAN'=>[600,null,8,null],'SAN_ZHONG_ER'=>[20,100,8,8],
            'ER_ZHONG_ER'=>[60,null,8,null],'TE_CHUAN'=>[100,null,8,null],'ER_ZHONG_TE'=>[100,20,8,8]
        ];
        foreach([4=>1.8,5=>2,6=>2.5,7=>3,8=>3.5,9=>4,10=>5,11=>5.5,12=>7,13=>8.5,14=>10.5,15=>13] as $size=>$odds)$values['BU_ZHONG_'.$size]=[$odds,null,8,null];
        foreach([2=>[4,3.5],3=>[10,9],4=>[30,28],5=>[100,90]] as $size=>$odds)$values['XIAO_LIAN_'.$size]=[$odds[0],$odds[1],8,8];
        foreach([2=>3,3=>7,4=>16,5=>47] as $size=>$odds)$values['WEI_LIAN_'.$size]=[$odds,$odds,8,8];
        $out=[];
        foreach($values as $code=>$v){
            $out[]=['playCode'=>$code,'variantCode'=>'A','allowed'=>true,'odds'=>$v[0],'rebateRate'=>$v[2]];
            if($v[1]!==null)$out[]=['playCode'=>$code,'variantCode'=>'B','allowed'=>true,'odds'=>$v[1],'rebateRate'=>$v[3]];
        }
        return $out;
    }

    public static function normalize(array $rows): array
    {
        $valid=[];foreach(self::defaults() as $row)$valid[$row['playCode'].':'.$row['variantCode']]=$row;
        $seen=[];$allowed=[];$rebates=[];
        foreach($rows as $row){
            if(!is_array($row))throw new InvalidArgumentException('玩法配置无效');
            $key=($row['playCode']??'').':'.($row['variantCode']??'');
            if(!isset($valid[$key])||isset($seen[$key]))throw new InvalidArgumentException('玩法变体无效或重复');
            if(!is_bool($row['allowed']??null))throw new InvalidArgumentException('允许开关必须为布尔值');
            $code=$row['playCode'];
            if(isset($allowed[$code])&&$allowed[$code]!==$row['allowed'])throw new InvalidArgumentException('A/B 允许开关必须一致');
            $allowed[$code]=$row['allowed'];
            $odds=self::decimal($row['odds']??null,4,99999999.9999,false,'赔率');
            $rebate=self::decimal($row['rebateRate']??null,3,100,true,'返水');
            if(in_array($code,['SAN_ZHONG_ER','ER_ZHONG_TE'],true)&&array_key_exists($code,$rebates)&&$rebates[$code]!==$rebate)throw new InvalidArgumentException('该玩法 A/B 共享返水');
            $rebates[$code]=$rebate;
            $seen[$key]=['playCode'=>$code,'variantCode'=>$row['variantCode'],'allowed'=>$row['allowed'],'odds'=>$odds,'rebateRate'=>$rebate];
        }
        if(count($seen)!==count($valid))throw new InvalidArgumentException('须提供完整的 41 条玩法变体配置');
        return array_values($seen);
    }

    public static function decimal(mixed $v,int $precision,float $max,bool $zero,string $label): ?float
    {
        if($v===null||$v==='')return null;
        if(!is_scalar($v)||!preg_match('/^\d+(?:\.\d{1,'.$precision.'})?$/D',(string)$v)||($zero?(float)$v<0:(float)$v<=0)||(float)$v>$max)throw new InvalidArgumentException($label.'范围或精度无效');
        return (float)$v;
    }

    public static function rows(array $person): array
    {
        if(isset($person['playConfigs']))return $person['playConfigs'];
        $rows=self::defaults();
        // Migrate earlier local demonstration fields on read, preserving user edits.
        foreach($rows as &$row){
            $legacy=$person['configs'][PlayRules::name($row['playCode'])]??null;
            if(!$legacy)continue;
            $row['allowed']=$legacy['enabled']??true;
            if($row['variantCode']==='A'){$row['odds']=$legacy['odds']??$row['odds'];$row['rebateRate']=$legacy['rebate']??$row['rebateRate'];}
            elseif(in_array($row['playCode'],['SAN_ZHONG_ER','ER_ZHONG_TE'],true))$row['rebateRate']=$legacy['rebate']??$row['rebateRate'];
        }
        return $rows;
    }

    public static function context(array $person,string $code): array
    {
        $code=PlayRules::codes()[PlayRules::name($code)];$variants=[];
        foreach(self::rows($person) as $row)if($row['playCode']===$code)$variants[$row['variantCode']]=$row;
        return ['playCode'=>$code,'allowed'=>$variants['A']['allowed']??false,'oddsA'=>$variants['A']['odds']??null,'oddsB'=>$variants['B']['odds']??null,
            'rebateRate'=>$variants['A']['rebateRate']??null,'rebateRateB'=>$variants['B']['rebateRate']??null,
            'shareRate'=>$person['shareRate']??0,'rebateEnabled'=>$person['rebateEnabled']??true];
    }

    public static function profile(array $person): array
    {
        $person['accountType']=$person['accountType']??(($person['kind']??'')==='MANAGER'?'ADMIN_REPLENISHMENT':'NORMAL');
        $person['updatedAt']=$person['updatedAt']??'legacy-'.($person['version']??1);
        $person['rebateEnabled']=$person['rebateEnabled']??true;
        $person['recordSelfMessage']=$person['recordSelfMessage']??true;
        return $person;
    }

    /** The editor persists a comma-separated string; never interpret terms as patterns. */
    public static function exclusionTerms(string $value): array
    {
        $words=preg_split('/[,，]/u',$value);
        if ($words===false) throw new InvalidArgumentException('排除词编码无效');
        $terms=[];
        foreach ($words as $word) {
            $word=preg_replace('/^\s+|\s+$/u','',$word);
            if ($word!=='') $terms[]=$word;
        }
        return array_values(array_unique($terms));
    }

    public static function rules(mixed $rules): array
    {
        if(!is_array($rules)||count($rules)>50)throw new InvalidArgumentException('预处理规则最多 50 条');
        $out=[];
        foreach($rules as $rule){
            if(!is_array($rule)||!is_bool($rule['enabled']??null))throw new InvalidArgumentException('预处理规则格式无效');
            $r=['enabled'=>$rule['enabled']];
            foreach(['sourceText'=>100,'replacementText'=>100,'localExclusions'=>500,'wholeSkipTerms'=>500] as $key=>$max){
                if(!is_string($rule[$key]??''))throw new InvalidArgumentException('规则字段必须是文本');
                $r[$key]=trim($rule[$key]??'');if(mb_strlen($r[$key])>$max)throw new InvalidArgumentException('规则字段过长');
            }
            if($r['enabled']&&($r['sourceText']===''||$r['replacementText']===''))throw new InvalidArgumentException('启用规则须填写查找与替换内容');
            foreach(['localExclusions'=>'局部排除','wholeSkipTerms'=>'整条跳过'] as $field=>$label){
                if($r['enabled']&&$r[$field]!==''&&!self::exclusionTerms($r[$field]))throw new InvalidArgumentException($label.'请填写有效词语或清空');
            }
            if($r['sourceText']!==''&&$r['sourceText']===$r['replacementText'])throw new InvalidArgumentException('查找和替换内容不能相同');
            if($r['localExclusions']!==''&&$r['wholeSkipTerms']!=='')throw new InvalidArgumentException('局部排除与整条跳过不能同时填写');
            $out[]=$r;
        }
        return $out;
    }
}
