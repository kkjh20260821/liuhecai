<?php
namespace app\support;

/** Source-observed selection syntax only; never tokenizes monetary amounts. */
final class QuickNumberSyntax
{
    public static function ranges(MappedText $document):void
    {
        preg_match_all('/(?<![0-9])([0-9]{1,2})[ \t]*(?:至|到|~)[ \t]*([0-9]{1,2})(?![0-9])/u',$document->text(),$matches,PREG_SET_ORDER);
        $replacements=[];foreach($matches as $m){$a=(int)$m[1];$b=(int)$m[2];if($a<1||$b>49||$a>$b)continue;$replacements[$m[0]]=implode('.',array_map(fn($n)=>str_pad((string)$n,2,'0',STR_PAD_LEFT),range($a,$b)));}
        if($replacements)$document->replace(array_keys($replacements),fn($text)=>$replacements[$text],['type'=>'LANGUAGE_INTERPRETATION'],fn($text,$byte,$literal)=>($byte===0||!ctype_digit(substr($text,$byte-1,1)))&&!ctype_digit(substr($text,$byte+strlen($literal),1)));
        $document->replace(['尾'],'',['type'=>'LANGUAGE_INTERPRETATION'],function($text,$byte){
            if(!preg_match('/[0-9]{2,}$/D',substr($text,0,$byte)))return false;
            // PING_MA 012尾 expands individual tails; deleting 尾 would turn it into a numeric run.
            $play=null;foreach(QuickHeaderPlan::lines($text) as $line){if($line['start']>$byte)break;if($line['play'])$play=$line['play']['play'];}
            return $play!=='平码';
        });
    }
    public static function numbers(string $text,int $leading):array
    {
        preg_match_all('/[0-9]+/u',$text,$matches,PREG_OFFSET_CAPTURE);$values=[];$tokens=[];
        foreach($matches[0] as [$literal,$offset]){
            $length=strlen($literal);if($length>2&&$length%2!==0)throw new QuickParseException('选择组不满足玩法约束：连续号码须为完整两位选号');
            $chunks=$length>2?str_split($literal,2):[$literal];foreach($chunks as $index=>$chunk){$value=(int)$chunk;if($value<1||$value>49)throw new QuickParseException('选择组不满足玩法约束');$start=$leading+$offset+($length>2?$index*2:0);
                $token=['field'=>'number','value'=>$value,'literal'=>$chunk,'start'=>$start,'end'=>$start+strlen($chunk),'numbers'=>[$value]];
                if($length>2)$token['compact']=['start'=>$leading+$offset,'end'=>$leading+$offset+$length];$values[]=$value;$tokens[]=$token;
            }
        }
        return ['values'=>$values,'tokens'=>$tokens];
    }
}
