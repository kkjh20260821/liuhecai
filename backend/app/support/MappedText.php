<?php
namespace app\support;

/** A Unicode scalar rope. Every derived character retains original UTF-16 provenance. */
final class MappedText
{
    private array $characters=[];
    private array $edits=[];
    private ?array $offsets=null;
    public function __construct(public readonly string $raw)
    {
        $position=0;
        foreach(preg_split('//u',$raw,-1,PREG_SPLIT_NO_EMPTY) as $character){
            $end=$position+self::units($character);
            $this->characters[]=['text'=>$character,'ranges'=>[[$position,$end]],'tags'=>[],'changed'=>false];$position=$end;
        }
    }
    public static function units(string $text): int { return intdiv(strlen(mb_convert_encoding($text,'UTF-16LE','UTF-8')),2); }
    public function text(): string { return implode('',array_column($this->characters,'text')); }
    public function edits(): array { return $this->edits; }
    public function sliceOriginal(int $start,int $end): string
    {
        return mb_convert_encoding(substr(mb_convert_encoding($this->raw,'UTF-16LE','UTF-8'),$start*2,($end-$start)*2),'UTF-8','UTF-16LE');
    }
    private function index(int $byte): int
    {
        if($this->offsets===null){$this->offsets=[0=>0];$offset=0;foreach($this->characters as $i=>$character){$offset+=strlen($character['text']);$this->offsets[$offset]=$i+1;}}
        if(!array_key_exists($byte,$this->offsets))throw new \LogicException('Mapped text offset is not a Unicode boundary');
        return $this->offsets[$byte];
    }
    private static function ranges(array $ranges): array
    {
        usort($ranges,fn($a,$b)=>$a[0]<=>$b[0]?:$a[1]<=>$b[1]);$out=[];
        foreach($ranges as $range){$last=array_key_last($out);if($last!==null&&$range[0]<=$out[$last][1])$out[$last][1]=max($range[1],$out[$last][1]);else $out[]=$range;}
        return $out;
    }
    public function provenance(int $byteStart,int $byteEnd): array
    {
        $start=$this->index($byteStart);$end=$this->index($byteEnd);$ranges=[];$tags=[];$changed=false;
        foreach(array_slice($this->characters,$start,$end-$start) as $character){$ranges=array_merge($ranges,$character['ranges']);$tags=array_merge($tags,$character['tags']);$changed=$changed||$character['changed'];}
        if(!$ranges){$anchor=$this->characters[$start]['ranges'][0][0]??self::units($this->raw);$ranges=[[$anchor,$anchor]];}
        $ranges=self::ranges($ranges);$first=$ranges[0][0];$last=$ranges[array_key_last($ranges)][1];
        $spans=array_map(fn($range)=>['start'=>$range[0],'end'=>$range[1],'text'=>$this->sliceOriginal($range[0],$range[1])],$ranges);
        $unique=[];foreach($tags as $tag)$unique[json_encode($tag,JSON_UNESCAPED_UNICODE)]=$tag;
        return ['sourceSpan'=>['start'=>$first,'end'=>$last,'text'=>$this->sliceOriginal($first,$last)],'sourceSpans'=>$spans,
            'mappingKind'=>count($spans)>1?'DISCONTIGUOUS':($changed?'REPLACEMENT':'EXACT'),'tags'=>array_values($unique)];
    }
    public function span(int $start,int $end): array { return $this->provenance($start,$end)['sourceSpan']; }
    /** Literal alternatives match longest first, once per pass; replacements are never rescanned in that pass. */
    public function replace(array $aliases,string|callable $replacement,array $tag=[],?callable $predicate=null): array
    {
        if(!$aliases)return [];
        usort($aliases,fn($a,$b)=>strlen($b)<=>strlen($a)?:strcmp($a,$b));
        $text=$this->text();$pattern='/'.implode('|',array_map(fn($alias)=>preg_quote($alias,'/'),$aliases)).'/u';
        preg_match_all($pattern,$text,$matches,PREG_OFFSET_CAPTURE);$changes=[];$hits=[];
        foreach($matches[0] as [$match,$byte]){
            if($predicate&&!$predicate($text,$byte,$match))continue;
            $replacementText=is_string($replacement)?$replacement:$replacement($match);
            $provenance=$this->provenance($byte,$byte+strlen($match));
            $hit=$tag+['originalText'=>$match,'normalizedText'=>$replacementText,'sourceSpan'=>$provenance['sourceSpan'],'sourceSpans'=>$provenance['sourceSpans']];$hits[]=$hit;
            if($match===$replacementText){
                if($tag)for($i=$this->index($byte),$end=$this->index($byte+strlen($match));$i<$end;$i++)$this->characters[$i]['tags'][]=$tag;
                continue;
            }
            $changes[]=['start'=>$this->index($byte),'end'=>$this->index($byte+strlen($match)),'provenance'=>$provenance,'replacement'=>$replacementText];
            $this->edits[]=['type'=>$tag['type']??'RULE_REPLACEMENT','originalText'=>$match,'normalizedText'=>$replacementText,
                'sourceSpan'=>['sourceText'=>$this->raw,'start'=>$provenance['sourceSpan']['start'],'end'=>$provenance['sourceSpan']['end'],'order'=>count($this->edits)],
                'sourceSpans'=>$provenance['sourceSpans'],'ruleId'=>$tag['ruleId']??null,'category'=>$tag['category']??null];
        }
        foreach(array_reverse($changes) as $change){
            $ranges=array_map(fn($span)=>[$span['start'],$span['end']],$change['provenance']['sourceSpans']);
            $tags=$change['provenance']['tags'];if($tag)$tags[]=$tag;
            $characters=array_map(fn($character)=>['text'=>$character,'ranges'=>$ranges,'tags'=>$tags,'changed'=>true],preg_split('//u',$change['replacement'],-1,PREG_SPLIT_NO_EMPTY));
            array_splice($this->characters,$change['start'],$change['end']-$change['start'],$characters);
        }
        if($changes)$this->offsets=null;
        if(count($this->characters)>100000)throw new QuickParseException('规则替换后的原文超过 100000 字符','PARSER_EXPANSION_LIMIT',422);
        return $hits;
    }
}
