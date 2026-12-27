<?php
namespace app\support;

/** The observed literal is a note, never a subtraction or cancellation operator. */
final class QuickEntryNotes
{
    public const TYPE='CONFIRMED_MANUAL_ENTRY_NOTE';
    public const REJECTION='操作附言两侧没有独立完整的选择与价格，不能把孤立数字借作新金额';
    public static function positions(MappedText $document,array $notes):array
    {
        if(!$notes)return [];
        $wanted=[];foreach($notes as $note){$s=$note['sourceSpan'];$wanted[$s['start'].':'.$s['end']]=$note;}
        preg_match_all('/(?=  )/u',$document->text(),$matches,PREG_OFFSET_CAPTURE);$out=[];
        foreach($matches[0] as [,$start]){
            $span=$document->span($start,$start+2);$key=$span['start'].':'.$span['end'];
            if(isset($wanted[$key])){$out[]=['start'=>$start,'end'=>$start+2,'sourceSpan'=>$wanted[$key]['sourceSpan']];unset($wanted[$key]);}
        }
        return $out;
    }
    /** Explicit restarts get parser line boundaries without moving mapped byte offsets. */
    public static function parserText(string $text,array $notes):string
    {
        $out=$text;
        foreach($notes as $note){
            $before=preg_split('/[\n;；]/u',substr($text,0,$note['start']));$before=trim(end($before));$after=ltrim(substr($text,$note['end']));
            if(!QuickParser::playPrefix($after)&&!preg_match('/^(澳门|香港)/u',$after))continue;
            $amount='(?:'.QuickParser::EACH_MARKER.'|包|共)\s*'.QuickAmount::PATTERN.'(?:\s*'.QuickAmount::MARKED_UNIT.')?|'.QuickAmount::PATTERN.'\s*(?:元|块)';
            if(preg_match('/(?:'.$amount.')\s*$/u',$before))$out[$note['start']]="\n";
        }
        return $out;
    }
    public static function lineStart(array $planned,array $notes):int
    {
        $start=$planned['start'];
        foreach($notes as $note)if($note['end']<=$planned['start']&&($note['start']>=$planned['rawStart']||$note['start']+1===$planned['rawStart']))$start=min($start,$note['start']);
        return $start;
    }
    /** An internal note must not silently reinterpret a duplicate selection group. */
    public static function rejections(array $segments,array $unresolved,array $notes):array
    {
        $out=[];
        foreach($notes as $note){$span=$note['sourceSpan'];$reject=false;
            foreach($unresolved as $block){$s=$block['sourceSpan'];if($s['start']<=$span['start']&&$s['end']>=$span['end'])$reject=true;}
            foreach($segments as $segment){
                $selectors=$segment['selectors'];if(!$selectors)continue;
                $first=$selectors[0]['source'];$last=$selectors[array_key_last($selectors)]['source'];
                if(!($segment['_priceExplicit']??true))foreach($segment['tokens'] as $token)if($token['type']==='AMOUNT'&&$span['start']>=$last['end']&&$span['end']<=$token['sourceSpan']['start'])$reject=true;
                if(count($selectors)<2)continue;
                if($span['start']<=$first['start']||$span['end']>$last['end'])continue;
                $values=array_map(fn($s)=>$s['number']??$s['zodiac']??$s['tail']??null,$selectors);
                if(count(array_unique($values,SORT_REGULAR))!==count($values))$reject=true;
            }
            if($reject)$out[]=['type'=>'EXPLICIT_REJECTION','message'=>self::REJECTION,'sourceSpan'=>$span];
        }
        return $out;
    }
    /** Source display retains notes when its direct complete-selection path succeeds. */
    public static function displayPreserved(array $segments,array $notes,MappedText $document):array
    {
        $out=[];
        foreach($notes as $note){$span=$note['sourceSpan'];$keep=false;$before=false;$after=false;
            foreach($segments as $segment){$selectors=$segment['selectors'];if(!$selectors)continue;
                if(count($selectors)>1&&$span['start']>$selectors[0]['source']['start']&&$span['end']<=$selectors[array_key_last($selectors)]['source']['end'])$keep=true;
                $before=$before||$segment['sourceSpan']['end']<=$span['start'];$after=$after||$segment['sourceSpan']['start']>=$span['end'];
            }
            $left=preg_split('/\n/u',$document->sliceOriginal(0,$span['start']));$right=preg_split('/\n/u',$document->sliceOriginal($span['end'],MappedText::units($document->raw)));
            if($before&&$after&&trim(end($left))===''&&trim($right[0])==='')$keep=true;
            if($keep)$out[]=$span['start'].':'.$span['end'];
        }
        return $out;
    }
    public static function leadingSpan(array &$segments,array $notes,MappedText $document):void
    {
        if(!$segments||!$notes)return;
        $start=$segments[0]['sourceSpan']['start'];$first=null;$prefix=$document->sliceOriginal(0,$start);
        foreach(array_reverse($notes) as $note){$s=$note['sourceSpan'];if($s['end']>$start)continue;
            $mask=mb_convert_encoding(str_repeat(' ',$s['end']-$s['start']),'UTF-16LE','UTF-8');
            $prefix=mb_convert_encoding(substr_replace(mb_convert_encoding($prefix,'UTF-16LE','UTF-8'),$mask,$s['start']*2,($s['end']-$s['start'])*2),'UTF-8','UTF-16LE');$first=$s['start'];
        }
        // Replacements above are only a whitespace check; do not mutate provenance.
        if($first!==null&&trim($prefix)===''){
            $end=$segments[0]['sourceSpan']['end'];$segments[0]['sourceSpan']=['start'=>$first,'end'=>$end,'text'=>$document->sliceOriginal($first,$end)];$segments[0]['sourceSpans']=[$segments[0]['sourceSpan']];
        }
    }
}
