<?php
namespace app\support;

/** Observed entry syntax, separate from global noise rules or arbitrary typo correction. */
final class QuickEntrySyntax
{
    /** Remove only a terminal backslash continuation marker from displayed text; keep bet separators such as `/`. */
    public static function displayText(string $text):string
    {
        return preg_replace('~\\\\+(?=[ \t]*(?:\n|$))~u','',$text)??$text;
    }
    private static function header(string $text):bool
    {
        $text=trim($text);if($text==='')return true;
        if($pool=QuickCompoundSyntax::leading($text))$text=ltrim(substr($text,$pool['bytes']));
        if(preg_match('/^(澳门|香港)\s*/u',$text,$m))$text=ltrim(substr($text,strlen($m[0])));
        if($pool=QuickCompoundSyntax::leading($text))$text=ltrim(substr($text,$pool['bytes']));
        if($play=QuickParser::playPrefix($text))$text=ltrim(substr($text,$play['bytes']));
        if($pool=QuickCompoundSyntax::leading($text))$text=ltrim(substr($text,$pool['bytes']));
        return $text==='';
    }
    public static function normalize(MappedText $document):void
    {
        $document->replace(['特吗'],'特码',['type'=>'LANGUAGE_INTERPRETATION'],static fn($text,$at)=>(bool)preg_match('/^\s*(?:(?:澳门|香港)[ \t]+)?$/u',substr($text,0,$at)));
        $document->replace(['复始'],'复式',['type'=>'LANGUAGE_INTERPRETATION'],static function($text,$at){
            $before=substr($text,0,$at);return ($at===0||preg_match('/\s$/u',$before))&&self::header($before);
        });
    }
    /** Parser-only masking preserves UTF-8 byte positions and leaves display normalization unchanged. */
    public static function plan(string $text,MappedText $document):array
    {
        $virtual=$text;$actions=[];preg_match_all('/^\s*\K六合彩(?=\s)|是/u',$text,$matches,PREG_OFFSET_CAPTURE);
        foreach($matches[0] as [$literal,$at]){
            $parts=preg_split('/[\n;；]/u',substr($virtual,0,$at));$before=end($parts);
            $price='(?:'.QuickParser::EACH_MARKER.'|包|共)[ \t]*'.QuickAmount::PATTERN.'(?:[ \t]*'.QuickAmount::MARKED_UNIT.')?';
            if(!self::header($before)&&!preg_match('/(?:'.$price.')[ \t]*$/u',$before))continue;
            $span=$document->provenance($at,$at+strlen($literal));
            $actions[]=['type'=>'NOISE','normalizedText'=>$literal==='六合彩'?'LOTTERY_LABEL':'ENTRY_ACTION_PREFIX','sourceSpan'=>$span['sourceSpan'],'sourceSpans'=>$span['sourceSpans'],'sourceMapping'=>$span['mappingKind']];
            $virtual=substr_replace($virtual,str_repeat(' ',strlen($literal)),$at,strlen($literal));
        }
        preg_match_all('~\\\\+(?=[ \t]*(?:\n|$))~u',$virtual,$continuations,PREG_OFFSET_CAPTURE);
        foreach($continuations[0] as [$literal,$at]){
            $span=$document->provenance($at,$at+strlen($literal));
            $actions[]=['type'=>'NOISE','normalizedText'=>'LINE_CONTINUATION','sourceSpan'=>$span['sourceSpan'],'sourceSpans'=>$span['sourceSpans'],'sourceMapping'=>$span['mappingKind']];
            $virtual=substr_replace($virtual,str_repeat(' ',strlen($literal)),$at,strlen($literal));
        }
        // Split only after a complete price, before a new play. Mask in bytes so trace offsets stay valid.
        $marked='(?:'.QuickParser::EACH_MARKER.'|包|共)[ \t]*-?[ \t]*'.QuickAmount::PATTERN.'(?:[ \t]*'.QuickAmount::MARKED_UNIT.')?';
        preg_match_all('/(?:'.$marked.'|(?<![0-9零〇一二两三四五六七八九十百千万])'.QuickAmount::PATTERN.'[ \t]*[元块])\K[ \t,，、]+(?=\p{Han}|\d{1,2}不中)/u',$virtual,$cuts,PREG_OFFSET_CAPTURE);
        foreach($cuts[0] as [$separator,$at]){
            $after=mb_strcut($virtual,$at+strlen($separator),120,'UTF-8');
            $after=preg_replace('/^(澳门|香港)[ \t]*/u','',$after);
            if(!QuickParser::playPrefix($after)&&!preg_match('/^(连码|不中|生肖连|尾数连)/',$after))continue;
            $virtual=substr_replace($virtual,';'.str_repeat(' ',strlen($separator)-1),$at,strlen($separator));
        }
        return ['text'=>$virtual,'tokens'=>$actions];
    }
    public static function leading(array &$segments,array $actions,MappedText $document):void
    {
        if(!$segments||!$actions)return;$start=$segments[0]['sourceSpan']['start'];$prefix=$document->sliceOriginal(0,$start);$first=null;
        foreach(array_reverse($actions) as $action){$s=$action['sourceSpan'];if($s['end']>$start)continue;$first=$s['start'];
            $prefix=mb_convert_encoding(substr_replace(mb_convert_encoding($prefix,'UTF-16LE','UTF-8'),mb_convert_encoding(str_repeat(' ',$s['end']-$s['start']),'UTF-16LE','UTF-8'),$s['start']*2,($s['end']-$s['start'])*2),'UTF-8','UTF-16LE');
        }
        if($first!==null&&trim($prefix)===''){$end=$segments[0]['sourceSpan']['end'];$span=['start'=>$first,'end'=>$end,'text'=>$document->sliceOriginal($first,$end)];$segments[0]['sourceSpan']=$span;$segments[0]['sourceSpans']=[$span];}
    }
}
