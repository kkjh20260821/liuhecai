<?php
namespace app\support;

/** One-edit suggestions only. Each candidate must pass the original whole-order parser. */
final class QuickInterpretationSearch
{
    public const MAX_CHARACTERS=2000;
    public const MAX_POSITIONS=128;
    public const MAX_ATTEMPTS=64;
    public const MAX_RESULTS=8;
    private const REASON='已发布业务词的单字编辑候选';

    /** Complete=false refers to the full source search, not this bounded local word set. */
    public static function find(string $raw,array $original,callable $validate):array
    {
        if(($original['saveable']??false)||mb_strlen($raw)>self::MAX_CHARACTERS)return [];
        foreach($original['parseResult']['unresolvedBlocks']??[] as $block)if(($block['reason']??'')==='RULE_REJECTED')return [];
        $plays=array_values(array_unique(array_merge(array_keys(PlayRules::definitions()),['二中二','平特一肖'])));
        usort($plays,fn($a,$b)=>mb_strlen($b)<=>mb_strlen($a)?:strcmp($a,$b));
        $vocabulary=array_merge(['复式','复试'],$plays);
        preg_match_all('/[\p{Han}]+/u',$raw,$runs,PREG_OFFSET_CAPTURE);
        $positions=[];
        foreach($runs[0] as [$run,$offset]){
            $positions[$offset]=true;
            // A pool word may immediately follow a supported explicit play.
            foreach($plays as $play)if(str_starts_with($run,$play)){$positions[$offset+strlen($play)]=true;break;}
            if(count($positions)>=self::MAX_POSITIONS)break;
        }
        ksort($positions,SORT_NUMERIC);$attempts=0;$results=[];$seen=[];
        foreach(array_slice(array_keys($positions),0,self::MAX_POSITIONS) as $start){
            $tail=substr($raw,$start);
            if(!preg_match('/^[\p{Han}]+/u',$tail,$match))continue;
            $run=$match[0];
            foreach($vocabulary as $word){
                $length=mb_strlen($word);if(mb_strlen($run)<$length+1)continue;
                $literal=mb_substr($run,0,$length+1);
                // Source prefix garbage before a complete play is not an observed candidate.
                if(!in_array($word,['复式','复试'],true)&&mb_substr($literal,0,1)!==mb_substr($word,0,1))continue;
                $chars=preg_split('//u',$literal,-1,PREG_SPLIT_NO_EMPTY);$one=false;
                foreach(array_keys($chars) as $index){$copy=$chars;array_splice($copy,$index,1);if(implode('',$copy)===$word){$one=true;break;}}
                if(!$one)continue;
                $candidate=substr_replace($raw,$word,$start,strlen($literal));
                if(isset($seen[$candidate]))continue;$seen[$candidate]=true;
                if($attempts++>=self::MAX_ATTEMPTS)return $results;
                try{$trace=$validate($candidate);}catch(QuickParseException|\InvalidArgumentException){continue;}
                if(($trace['saveable']??false)!==true||($trace['parseResult']['status']??'')!=='CONFIRMED')continue;
                $prefix=substr($raw,0,$start);preg_match_all('/[\p{Han}]+|\s+|[0-9]+|[^\p{Han}\s0-9]/u',$prefix,$prior);
                $span=['sourceText'=>$raw,'start'=>QuickTraceService::units($prefix),'end'=>QuickTraceService::units($prefix.$literal),'order'=>count($prior[0])];
                $results[]=['interpretedText'=>$candidate,'corrections'=>[['sourceSpan'=>$span,'replacement'=>$word,'reason'=>self::REASON]],
                    'clauses'=>$trace['parseResult']['clauses'],'betCount'=>$trace['executableBetCount'],'totalAmount'=>$trace['executableTotal']];
                if(count($results)>=self::MAX_RESULTS)return $results;
            }
        }
        return $results;
    }
}
