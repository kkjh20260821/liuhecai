<?php
namespace app\support;

/** Literal syntax consumed by QuickParser; never scans raw text to authorize a pool. */
final class QuickCompoundSyntax
{
    public static function leading(string $text): ?array
    {
        if(!preg_match('/^(复式|复试|复)\s*/u',$text,$m))return null;
        return ['bytes'=>strlen($m[0]),'start'=>0,'end'=>strlen($m[1]),'text'=>$m[1]];
    }
    public static function header(string $text): ?array
    {
        if(!preg_match('/^(?:不要)?(复式|复试|复)$/u',$text,$m,PREG_OFFSET_CAPTURE))return null;
        return ['start'=>$m[1][1],'end'=>$m[1][1]+strlen($m[1][0]),'text'=>$m[1][0]];
    }
    /** A trailing 复式四连 declares a play only for the preceding zodiac list. */
    public static function zodiacPostfix(string $text,string $marker): ?array
    {
        if(!in_array($marker,['每组','每注'],true)||!str_contains($text,'复式'))return null;
        $names=implode('',PlayRules::ZODIACS);
        if(!preg_match('/^(['.$names.']['.$names.' \t,，、]*)(复式)[ \t]*(四肖?连)$/uD',$text,$m,PREG_OFFSET_CAPTURE))return null;
        return ['selection'=>$m[1][0],'play'=>'四肖连','poolStart'=>$m[2][1],'poolEnd'=>$m[2][1]+strlen($m[2][0]),
            'playStart'=>$m[3][1],'playEnd'=>$m[3][1]+strlen($m[3][0])];
    }
    public static function selection(string $text): array
    {
        preg_match_all('/复式|复试|复/u',$text,$matches,PREG_OFFSET_CAPTURE);$markers=[];
        foreach($matches[0] as [$literal,$start])$markers[]=['start'=>$start,'end'=>$start+strlen($literal),'text'=>$literal];
        // Byte-length masking keeps all selector offsets in the original document.
        return ['text'=>preg_replace_callback('/复式|复试|复/u',fn($m)=>str_repeat(' ',strlen($m[0])),$text),'markers'=>$markers];
    }
    public static function finish(array &$segments,MappedText $document): void
    {
        $parts=[];
        foreach($segments as $s)if(isset($s['_compound']))$parts[$s['_compound']['id']][$s['_compoundEnd']]=$s['_compoundValueStart'];
        foreach($parts as &$group)ksort($group,SORT_NUMERIC);unset($group);
        foreach($segments as &$s){
            if(!isset($s['_compound'])||count($parts[$s['_compound']['id']])<2||isset($s['bankerSelectorCount']))continue;
            $c=$s['_compound'];$evidence=$s['_compoundRegionEvidence'];
            if($c['postfix']){
                $evidence[]=$document->span($c['start'],$c['end']);
                $ends=array_keys($parts[$c['id']]);$index=array_search($s['_compoundEnd'],$ends,true);
                $start=$index===0?$s['_compoundSourceStart']:$s['_compoundValueStart'];
                $end=isset($ends[$index+1])?$parts[$c['id']][$ends[$index+1]]:$s['_compoundEnd'];
                $source=$document->provenance($start,$end);$s['sourceSpan']=$source['sourceSpan'];$s['sourceSpans']=$source['sourceSpans'];
            }
            else{
                $selectors=$s['selectors'];$proof=[$c['playSpan']??null,$selectors[0]['source']??null,$selectors[array_key_last($selectors)]['source']??null,
                    $s['_compoundAmount'],$document->span($c['start'],$c['end']),$s['_compoundBinder']];
                foreach($proof as $span)if($span!==null)$evidence[]=$span;
                $source=$document->provenance(min($s['_compoundSourceStart'],$c['sourceStart']),$s['_compoundEnd']);
                $s['sourceSpan']=$source['sourceSpan'];$s['sourceSpans']=$source['sourceSpans'];
            }
            $s['contextEvidence']=$evidence;
        }unset($s);
    }
}
