<?php
namespace app\support;

/** Source PING_MA number/tail selections; zodiac alias is routed before this lexer. */
final class QuickPingmaSelection
{
    public static function parse(string $text,array $lookup):array
    {
        $tokens=[];$values=[];$at=0;
        while($at<strlen($text)){
            if(preg_match('/\G[ \t,，、.\/-]+/u',$text,$m,0,$at)){$at+=strlen($m[0]);continue;}
            if(preg_match('/\G([0-9]+)尾/u',$text,$m,0,$at)){
                $digits=$m[1];
                foreach(str_split($digits) as $i=>$digit){
                    $name=$digit.'尾';if(!isset($lookup[$name]))throw new QuickParseException('尾数映射已停用');
                    $numbers=$lookup[$name];if(count($values)+count($numbers)>5000)throw new QuickParseException('一次原文最多生成 5000 注');$values=array_merge($values,$numbers);
                    $tokens[]=['field'=>'tail','value'=>(int)$digit,'literal'=>$name,'start'=>$at+$i,'end'=>$at+$i+1+(strlen($digits)===1?strlen('尾'):0),'numbers'=>$numbers,'values'=>$numbers];
                }
                $at+=strlen($m[0]);continue;
            }
            if(preg_match('/\G[0-9]+(?:[ \t]*(?:至|到|~|～)[ \t]*[0-9]+)?/u',$text,$m,0,$at)){
                $parsed=QuickNumberSyntax::numbers($m[0],$at);
                foreach($parsed['values'] as $number)if($number<1||$number>49)throw new QuickParseException('选择组不满足玩法约束');
                if(count($values)+count($parsed['values'])>5000)throw new QuickParseException('一次原文最多生成 5000 注');$values=array_merge($values,$parsed['values']);$tokens=array_merge($tokens,$parsed['tokens']);$at+=strlen($m[0]);continue;
            }
            throw new QuickParseException('平码只支持具体号码或尾数；生肖须构成独立完整生肖选择组');
        }
        if(!$tokens)throw new QuickParseException('未找到有效平码选择');
        return ['values'=>$values,'tokens'=>$tokens];
    }
}
