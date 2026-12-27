<?php
namespace app\support;

/** Decimal and observed Chinese money syntax. Selection text is never rewritten. */
final class QuickAmount
{
    // 斤 and 米 are one-to-one currency aliases only after an explicit price marker or total.
    public const MARKED_UNIT='[元块斤米]';
    public const PATTERN='(?:[0-9零〇一二两三四五六七八九十百千万壹贰叁肆伍陆柒捌玖拾佰仟]+(?:[.点][0-9零〇一二两三四五六七八九壹贰叁肆伍陆柒捌玖]+)?(?:万)?)';
    public const FINANCIAL=['壹'=>'一','贰'=>'二','叁'=>'三','肆'=>'四','伍'=>'五','陆'=>'六','柒'=>'七','捌'=>'八','玖'=>'九','拾'=>'十','佰'=>'百','仟'=>'千'];
    private const DIGITS=['零'=>'0','〇'=>'0','一'=>'1','二'=>'2','两'=>'2','三'=>'3','四'=>'4','五'=>'5','六'=>'6','七'=>'7','八'=>'8','九'=>'9','壹'=>'1','贰'=>'2','叁'=>'3','肆'=>'4','伍'=>'5','陆'=>'6','柒'=>'7','捌'=>'8','玖'=>'9','拾'=>'十','佰'=>'百','仟'=>'千'];
    private static function invalid():never{throw new \InvalidArgumentException('金额不完整或格式不明确');}
    private static function integer(string $text):int
    {
        if(preg_match('/^\d{1,12}$/D',$text))return (int)$text;
        if(!preg_match('/^[0-9十百千万]+$/uD',$text)||substr_count($text,'万')>1)self::invalid();
        if(str_contains($text,'万')){[$head,$tail]=explode('万',$text);if($head==='')self::invalid();$a=self::integer($head);if($a<1||$a>9999)self::invalid();if($tail==='')return $a*10000;
            if(preg_match('/^[1-9]$/D',$tail))return $a*10000+(int)$tail*1000;
            $tail=preg_replace('/^0/u','',$tail);if($tail==='')self::invalid();$b=self::section($tail);if($b>9999)self::invalid();return $a*10000+$b;}
        return self::section($text);
    }
    private static function section(string $text):int
    {
        if(preg_match('/^[0-9]$/D',$text))return (int)$text;
        $chars=preg_split('//u',$text,-1,PREG_SPLIT_NO_EMPTY);$value=0;$digit=null;$last=10000;$gap=false;$hadUnit=false;
        foreach($chars as $i=>$char){
            if(ctype_digit($char)){
                if($char==='0'){if(!$hadUnit||$digit!==null||$gap||$i===count($chars)-1)self::invalid();$gap=true;continue;}
                if($digit!==null)self::invalid();$digit=(int)$char;continue;
            }
            $unit=['十'=>10,'百'=>100,'千'=>1000][$char]??null;if($unit===null||$unit>=$last||$gap&&($digit===null||$unit>=intdiv($last,10)))self::invalid();$gap=false;
            if($digit===null){if($unit!==10||$hadUnit)self::invalid();$digit=1;}
            $value+=$digit*$unit;$digit=null;$last=$unit;$hadUnit=true;
        }
        if(!$hadUnit)self::invalid();if($digit!==null)$value+=$digit*($gap?1:max(1,intdiv($last,10)));elseif($gap)self::invalid();return $value;
    }
    public static function cents(string $raw,int $maxDigits=7,bool $allowZero=false):int
    {
        $text=QuickParser::asciiDigits($raw);$arabic=(bool)preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$text);
        if($arabic){$parts=explode('.',$text);if(strlen($parts[0])>$maxDigits)throw new \InvalidArgumentException('金额超出允许范围');$whole=(int)$parts[0];$fraction=$parts[1]??'';}
        else{
            $text=strtr($text,self::DIGITS);$scale=1;
            // A decimal followed by 万 is scaled exactly before the cent precision check.
            if(preg_match('/[.点]/u',$text)&&str_ends_with($text,'万')){$scale=10000;$text=mb_substr($text,0,-1);}
            $parts=preg_split('/[.点]/u',$text);if(count($parts)>2||$parts[0]==='')self::invalid();
            // Adjacent Chinese integer digits are not concatenated (一二 is invalid).
            if(!preg_match('/[十百千万]/u',$parts[0])&&mb_strlen($parts[0])>1&&!preg_match('/^[0-9]+$/D',$raw)){
                if(!preg_match('/^[0-9]+(?:\.[0-9]+)?万$/uD',$raw))self::invalid();
            }
            $whole=self::integer($parts[0]);$fraction=$parts[1]??'';if($fraction!==''&&!preg_match('/^\d+$/D',$fraction))self::invalid();if(isset($parts[1])&&$fraction==='')self::invalid();
            if($scale!==1){if($whole>=10**($maxDigits-4))throw new \InvalidArgumentException('金额超出允许范围');if(strlen($fraction)>6)throw new \InvalidArgumentException('金额最多两位小数');$digits=str_pad($fraction,6,'0');$scaled=$whole*1000000+(int)$digits;$whole=intdiv($scaled,100);$fraction=str_pad((string)($scaled%100),2,'0',STR_PAD_LEFT);}
        }
        if(strlen($fraction)>2)throw new \InvalidArgumentException('金额最多两位小数，不能截断金额');
        if($whole>=10**$maxDigits)throw new \InvalidArgumentException('金额超出允许范围');$cents=$whole*100+(int)str_pad($fraction,2,'0');
        if(!$allowZero&&$cents<1)throw new \InvalidArgumentException('金额必须大于0');return $cents;
    }
    public static function normalizedToken(string $raw,int $cents):string
    {return str_contains($raw,'点')?(string)($cents/100):$raw;}
}
