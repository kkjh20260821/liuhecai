<?php
namespace app\support;

/** Explicit source-observed alias routes; not an administrator expression interpreter. */
final class QuickConditionalCombination
{
    public const REVIEW='已按管理员条件规则识别玩法和金额，原文别名需要复核';
    public static function prefix(string $line):?array
    {
        if(!preg_match('/^(二全中|三全中|四全中|五全中)\s*/u',$line,$m))return null;
        $name=$m[1];return ['play'=>['二全中'=>'二全中','三全中'=>'三中三','四全中'=>'四肖连','五全中'=>'五肖连'][$name],
            'bytes'=>strlen($m[0]),'zodiacCount'=>null,'conditionalAlias'=>$name];
    }
    public static function route(string $alias,string $text):array
    {
        $text=trim(QuickCompoundSyntax::selection($text)['text']);
        $hasZodiac=(bool)preg_match('/[鼠牛虎兔龙蛇马羊猴鸡狗猪]/u',$text);
        $plainZodiac=(bool)preg_match('/^[鼠牛虎兔龙蛇马羊猴鸡狗猪拖 \t,，]+$/u',$text);
        $plainNumber=(bool)preg_match('/^[0-9 \t,，、.\/~至到拖-]+$/u',$text);
        $plainTail=(bool)preg_match('/^(?:[0-9]尾[ \t,，]*)+$/u',$text);
        if($plainZodiac)return ['play'=>['二全中'=>'二肖连','三全中'=>'三肖连','四全中'=>'四肖连','五全中'=>'五肖连'][$alias],
            'review'=>in_array($alias,['二全中','三全中'],true),'shape'=>'ZODIAC'];
        if(in_array($alias,['二全中','三全中'],true)&&$plainNumber)return ['play'=>$alias==='二全中'?'二全中':'三中三','review'=>false,'shape'=>'NUMBER'];
        if($alias==='二全中'&&$plainTail)return ['play'=>'二全中','review'=>false,'shape'=>'TAIL'];
        if($alias==='二全中'&&$hasZodiac)return ['play'=>'二全中','review'=>true,'shape'=>'MIXED'];
        throw new QuickParseException('条件玩法别名未匹配当前选择内容或规则已停用','QUICK_CONDITIONAL_REJECTED',400);
    }
    /** Zodiac selectors expand for numeric combinations; tail atoms can stay fixed or become a pool. */
    public static function numbers(string $text,array $lookup,bool $expandTails=true):array
    {
        $at=0;$values=[];$tokens=[];
        while($at<strlen($text)){
            if(preg_match('/\G[ \t,，、.\/-]+/u',$text,$m,0,$at)){$at+=strlen($m[0]);continue;}
            if(preg_match('/\G([鼠牛虎兔龙蛇马羊猴鸡狗猪]|[0-9]尾)/u',$text,$m,0,$at)){
                $literal=$m[1];$tail=str_ends_with($literal,'尾');
                if(!isset($lookup[$literal]))throw new QuickParseException('选号映射已停用');
                $numbers=$tail&&!$expandTails?[(int)$literal[0]]:$lookup[$literal];
                foreach($numbers as $number)if($number<1||$number>49)throw new QuickParseException('固定号码组合只能使用1至49，不能把0尾当00号码');
                if(count($values)+count($numbers)>5000)throw new QuickParseException('一次原文最多展开5000个选号');
                $values=array_merge($values,$numbers);$tokens[]=['field'=>$tail?'tail':'zodiac','value'=>$tail?(int)$literal[0]:$literal,'literal'=>$literal,'start'=>$at,'end'=>$at+strlen($literal),'numbers'=>$numbers,'values'=>$numbers];$at+=strlen($literal);continue;
            }
            if(preg_match('/\G[0-9]+/u',$text,$m,0,$at)){$parsed=QuickNumberSyntax::numbers($m[0],$at);if(count($values)+count($parsed['values'])>5000)throw new QuickParseException('一次原文最多展开5000个选号');$values=array_merge($values,$parsed['values']);$tokens=array_merge($tokens,$parsed['tokens']);$at+=strlen($m[0]);continue;}
            throw new QuickParseException('组合号码池包含未识别内容');
        }
        if(!$values)throw new QuickParseException('组合号码池为空');return ['values'=>$values,'tokens'=>$tokens];
    }
}
