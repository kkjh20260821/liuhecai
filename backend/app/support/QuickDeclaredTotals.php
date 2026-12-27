<?php
namespace app\support;

/** Declared money is evidence for checks, never an order's stake source. */
final class QuickDeclaredTotals
{
    public static function plan(string $text): array
    {
        preg_match_all('/(合计|总计)[ \t]*[:：]?[ \t]*('.QuickAmount::PATTERN.')(?:[ \t]*'.QuickAmount::MARKED_UNIT.')?/u',$text,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        $records=[];$masked=$text;
        foreach($matches as $m){
            $start=$m[0][1];$end=$start+strlen($m[0][0]);$value=$m[2][0];
            try{$cents=QuickAmount::cents($value,12,true);$valid=true;}catch(\InvalidArgumentException){$cents=null;$valid=false;}
            $before=substr($text,0,$start);$lineStart=max(strrpos($before,"\n")===false?-1:strrpos($before,"\n"),strrpos($before,';')===false?-1:strrpos($before,';'))+1;
            $pure=trim(substr($text,$lineStart,$start-$lineStart))==='';
            $newline=$pure&&$lineStart>0&&substr($text,$lineStart-1,1)==="\n";
            $records[]=['start'=>$start,'end'=>$end,'amountStart'=>$m[2][1],'amountEnd'=>$m[2][1]+strlen($value),'markerEnd'=>$m[1][1]+strlen($m[1][0]),'cents'=>$cents,'value'=>$value,'valid'=>$valid,'pure'=>$pure,'newline'=>$newline];
        }
        foreach(array_reverse($records) as $record)$masked=substr_replace($masked,str_repeat(' ',$record['end']-$record['start']),$record['start'],$record['end']-$record['start']);
        return ['text'=>$masked,'records'=>$records];
    }
    public static function finish(array &$segments,array &$analysis,MappedText $document,array $plan): void
    {
        if(!$plan['records'])return;
        $raw=$document->text();$valid=[];$last=null;$consumed=[];
        foreach($plan['records'] as $record){
            $prior=[];foreach($segments as $index=>$segment)if(($segment['_declaredBodyEnd']??PHP_INT_MAX)<=$record['start'])$prior[]=$index;
            if(!$record['valid']){
                $consumed[$record['start']]=true;
                $start=$record['start'];while($start>0&&str_contains(" \t",substr($raw,$start-1,1)))$start--;
                $analysis['unresolvedBlocks'][]=['blockOrder'=>count($segments)+count($analysis['unresolvedBlocks'])+1,'sourceSpan'=>$document->span($start,$record['end']),'reason'=>'INVALID_SELECTION_GROUP','message'=>'声明合计金额格式无效，最多两位小数','statedAmount'=>0,'knownTotal'=>0,'region'=>'DEFAULT'];
                continue;
            }
            if(!$prior){
                $consumed[$record['start']]=true;
                if($segments){$first=array_key_first($segments);$source=$document->provenance(min($record['start'],$segments[$first]['_declaredBodyStart']),$segments[$first]['_declaredBodyEnd']);$segments[$first]['sourceSpan']=$source['sourceSpan'];$segments[$first]['sourceSpans']=$source['sourceSpans'];}
                continue;
            }
            $newBody=$last===null||(bool)array_filter($prior,fn($i)=>$segments[$i]['_declaredBodyEnd']>$last['end']);
            // Consecutive standalone sum lines do not create a fresh source block.
            if($last!==null&&$record['pure']&&$last['pure']&&!$newBody)continue;
            $consumed[$record['start']]=true;
            $record['target']=end($prior);$record['prior']=$prior;$valid[]=$record;$last=$record;
        }
        $tokens=[];
        foreach($plan['records'] as $record)if(isset($consumed[$record['start']])){
            $tokens[]=['type'=>'TOTAL_MARKER','normalizedText'=>'TOTAL','sourceSpan'=>$document->span($record['start'],$record['markerEnd'])];
            $tokens[]=['type'=>'AMOUNT','normalizedText'=>$record['valid']?QuickAmount::normalizedToken($record['value'],$record['cents']):$record['value'],'sourceSpan'=>$document->span($record['amountStart'],$record['amountEnd'])];
        }
        $analysis['declaredTokens']=$tokens;$analysis['declaredWarnings']=[];$analysis['declaredMismatch']=false;
        if(!$segments){
            $analysis['declaredOnly']=true;$message='原文仍有未绑定到完整条目的选号、金额或计价范围';
            foreach($tokens as $token)$analysis['declaredWarnings'][]=['type'=>'UNKNOWN_CONTENT','message'=>$message,'sourceSpan'=>$token['sourceSpan']];
            $analysis['declaredWarnings'][]=['type'=>'UNKNOWN_CONTENT','message'=>'未找到完整的选择内容和金额','sourceSpan'=>$document->span(0,strlen($raw))];
            return;
        }
        $previous=null;
        foreach($valid as $i=>$record){
            $moreBody=(bool)array_filter($segments,fn($s)=>$s['_declaredBodyEnd']>$record['end']);
            $next=$valid[$i+1]??null;
            $kind=($moreBody||$next!==null)?'SEGMENT':'DOCUMENT';
            $scopeStart=$kind==='SEGMENT'&&$previous!==null?$previous['end']:0;
            // A later inline statement after an inline subtotal is local even at EOF.
            if($previous!==null&&!$record['pure']&&!$previous['pure']&&array_filter($record['prior'],fn($j)=>$segments[$j]['_declaredBodyEnd']>$previous['end'])){$kind='SEGMENT';$scopeStart=$previous['end'];}
            if($next!==null&&!array_filter($segments,fn($s)=>$s['_declaredBodyEnd']>$record['end']&&$s['_declaredBodyEnd']<=$next['start']))$scopeStart=$kind==='SEGMENT'?($previous['end']??0):0;
            $calculated=0;foreach($record['prior'] as $j)if($segments[$j]['_declaredBodyEnd']>$scopeStart)$calculated+=array_sum(array_column($segments[$j]['items'],'cents'));
            $matched=$calculated===$record['cents'];
            $separateSingle=$record['newline']&&count($plan['records'])===1;
            $scopeEnd=$separateSingle?$segments[$record['target']]['_declaredBodyEnd']:$record['start'];
            $source=$separateSingle?$document->span($record['start'],$record['end']):$document->span($record['amountStart'],$record['amountEnd']);
            $check=['amount'=>$record['cents']/100,'source'=>$source,'scope'=>$document->span($scopeStart,$scopeEnd),'kind'=>$kind,'calculatedAmount'=>$calculated/100,'matched'=>$matched];
            $target=$record['target'];$old=$segments[$target]['declaredTotal']['checks']??[];
            $segments[$target]['declaredTotal']=['amount'=>$record['cents']/100,'source'=>$source,'checks'=>array_merge($old,[$check])];
            $segments[$target]['declaredTotalMatched']=($segments[$target]['declaredTotalMatched']??true)&&$matched;
            if(!$separateSingle&&(!$record['newline']||count($valid)===1&&count($plan['records'])>1&&!$moreBody)){
                $span=$document->provenance($segments[$target]['_declaredBodyStart'],$record['end']);
                $segments[$target]['sourceSpan']=$span['sourceSpan'];$segments[$target]['sourceSpans']=$span['sourceSpans'];
                $segments[$target]['_declaredDisplayEnd']=$record['end'];
            }
            if($previous!==null&&!$record['pure']&&!$previous['pure']&&$matched&&$moreBody===false&&$scopeStart>0){
                $span=$document->provenance($previous['end'],$record['end']);$segments[$target]['sourceSpan']=$span['sourceSpan'];$segments[$target]['sourceSpans']=$span['sourceSpans'];
            }
            if(!$matched){$analysis['declaredMismatch']=true;$analysis['declaredWarnings'][]=['type'=>'DECLARED_TOTAL_MISMATCH','message'=>'原文声明合计'.($record['cents']/100).'与已计算明细不符，保留明细金额暂记并待复核','sourceSpan'=>$source];
                if(preg_match('/\p{Han}/u',$record['value'])){$span=$document->span($record['start'],$record['end']);$analysis['displayEdits'][]=['type'=>'LANGUAGE_INTERPRETATION','originalText'=>$span['text'],'normalizedText'=>str_repeat(' ',$span['end']-$span['start']),'sourceSpan'=>$span];}}
            $previous=$record;
        }
        // Source blocks following a successful inline subtotal include its separator.
        foreach($valid as $record){
            if($record['pure']||!($segments[$record['target']]['declaredTotalMatched']??true))continue;
            foreach($segments as &$segment)if($segment['_declaredBodyStart']>$record['end']&&$segment['_declaredBodyEnd']>$record['end']){
                if(($segment['declaredTotalMatched']??true)!==true)break;
                $span=$document->provenance($record['end'],$segment['_declaredDisplayEnd']??$segment['_declaredBodyEnd']);$segment['sourceSpan']=$span['sourceSpan'];$segment['sourceSpans']=$span['sourceSpans'];break;
            }unset($segment);
        }
    }
}
