<?php
namespace app\support;

use InvalidArgumentException;

/** Selection and amount rules proven by page evidence; settlement is deliberately separate. */
final class PlayRules
{
    public const ZODIACS = ['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪'];

    public static function codes(): array
    {
        $codes=['特码'=>'TE_MA','平码'=>'PING_MA','平特尾'=>'PING_TE_WEI','平特肖'=>'PING_TE_XIAO',
            '三中三'=>'SAN_ZHONG_SAN','三中二'=>'SAN_ZHONG_ER','二全中'=>'ER_ZHONG_ER','特串'=>'TE_CHUAN','二中特'=>'ER_ZHONG_TE'];
        foreach(self::definitions() as $name=>$rule){
            if(isset($codes[$name]))continue;
            $codes[$name]=($rule['single']?'BU_ZHONG_':($rule['kind']==='生肖'?'XIAO_LIAN_':'WEI_LIAN_')).$rule['size'];
        }
        return $codes;
    }

    public static function name(string $code): string
    {
        if(isset(self::codes()[$code]))return $code; // Read legacy demonstration orders.
        $name=array_search($code,self::codes(),true);
        if($name===false)throw new InvalidArgumentException('不支持的玩法');
        return $name;
    }

    public static function definitions(): array
    {
        $rules = [];
        foreach (['特码'=>'号码','平码'=>'号码','平特尾'=>'尾数','平特肖'=>'生肖'] as $name=>$kind) {
            $rules[$name] = ['size'=>1, 'kind'=>$kind, 'single'=>false];
        }
        foreach (['三中三'=>3,'三中二'=>3,'二全中'=>2,'特串'=>2,'二中特'=>2] as $name=>$size) {
            $rules[$name] = ['size'=>$size,'kind'=>'号码','single'=>false];
        }
        $chinese = [2=>'二',3=>'三',4=>'四',5=>'五',6=>'六',7=>'七',8=>'八',9=>'九',10=>'十',11=>'十一',12=>'十二',13=>'十三',14=>'十四',15=>'十五'];
        for ($i=4;$i<=15;$i++) $rules[$chinese[$i].'不中'] = ['size'=>$i,'kind'=>'号码','single'=>true];
        for ($i=2;$i<=5;$i++) {
            $rules[$chinese[$i].'肖连'] = ['size'=>$i,'kind'=>'生肖','single'=>false];
            $rules[$chinese[$i].'尾连'] = ['size'=>$i,'kind'=>'尾数','single'=>false];
        }
        return $rules;
    }

    public static function cents(mixed $value): int
    {
        $value=(string)$value;
        if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$value) || (float)$value<=0) throw new InvalidArgumentException('金额必须大于 0，最多两位小数');
        return (int)round((float)$value*100);
    }

    public static function selection(array $values, string $kind): array
    {
        $valid=$kind==='生肖'?self::ZODIACS:range($kind==='尾数'?0:1,$kind==='尾数'?9:49);
        $out=[];
        foreach ($values as $value) {
            if ($kind!=='生肖') {
                if($kind==='尾数'&&is_string($value))$value=preg_replace('/尾$/u','',$value);
                if (!is_scalar($value) || !preg_match('/^\d{1,2}$/D',(string)$value)) throw new InvalidArgumentException('号码格式错误');
                $value=(int)$value;
            }
            if (!in_array($value,$valid,true) || in_array($value,$out,true)) throw new InvalidArgumentException('选号超出范围或重复');
            $out[]=$value;
        }
        sort($out);
        return $out;
    }

    public static function build(array $data, bool $combination): array
    {
        $play=self::name((string)($data['playCode']??''));
        $rule=self::definitions()[$play]??null;
        if (!$rule) throw new InvalidArgumentException('不支持的玩法');
        $items=[];
        if (!$combination) {
            if ($rule['size']!==1) throw new InvalidArgumentException('组合玩法请使用组合录单');
            $rows=$data['items']??[];
            if (!is_array($rows)||!$rows||count($rows)>49) throw new InvalidArgumentException('请填写有效下注项');
            $seen=[];
            foreach ($rows as $row) {
                $selection=self::selection([$row['number']??$row['selection']??null],$rule['kind']);
                if (in_array($selection[0],$seen,true)) throw new InvalidArgumentException('下注项重复');
                $seen[]=$selection[0];
                $cents=self::cents($row['amount']??0);
                $items[]=['selection'=>$selection,'number'=>$selection[0],'amount'=>number_format($cents/100,2,'.',''),'cents'=>$cents];
            }
        } else {
            $cents=self::cents($data['unitAmount']??0);
            $mode=$data['mode']??'NORMAL';
            if (!in_array($mode,['NORMAL','DRAG'],true)) throw new InvalidArgumentException('录入模式错误');
            $heads=self::selection($data['heads']??[],$rule['kind']);
            $tails=self::selection($data['tails']??[],$rule['kind']);
            $selected=self::selection($data['selected']??[],$rule['kind']);
            if ($mode==='DRAG') {
                if (!$heads || count($heads)>=$rule['size'] || array_intersect($heads,$tails)) throw new InvalidArgumentException('胆码必须少于所需数量，且不能与拖码重复');
                $selected=array_merge($heads,$tails);
            }
            if ($rule['single']) {
                if (count($selected)!==$rule['size']) throw new InvalidArgumentException('不中玩法必须恰好选满指定数量');
                $combinations=[$selected];
            } else {
                $pool=$mode==='DRAG'?$tails:$selected;
                $k=$rule['size']-($mode==='DRAG'?count($heads):0);
                $count=self::choose(count($pool),$k);
                if ($count<1||$count>5000) throw new InvalidArgumentException('组合数必须为 1 至 5000 注');
                $combinations=self::combinations($pool,$k);
                if ($mode==='DRAG') $combinations=array_map(fn($v)=>array_merge($heads,$v),$combinations);
            }
            foreach ($combinations as $selection) $items[]=['selection'=>$selection,'amount'=>number_format($cents/100,2,'.',''),'cents'=>$cents];
        }
        return ['playName'=>$play,'playCode'=>self::codes()[$play],'items'=>$items,'count'=>count($items),'totalAmount'=>number_format(array_sum(array_column($items,'cents'))/100,2,'.','')];
    }

    public static function choose(int $n,int $k): int
    {
        if ($k<1 || $n<$k) return 0;
        $k=min($k,$n-$k);
        $r=1;
        for ($i=1;$i<=$k;$i++) { $r=(int)round($r*($n-$i+1)/$i); if($r>5000)return 5001; }
        return $r;
    }

    private static function combinations(array $values,int $k): array
    {
        if ($k===0) return [[]];
        $out=[];
        for ($i=0;$i<=count($values)-$k;$i++) foreach(self::combinations(array_slice($values,$i+1),$k-1) as $tail) $out[]=array_merge([$values[$i]],$tail);
        return $out;
    }
}
