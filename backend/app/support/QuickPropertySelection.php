<?php
namespace app\support;

/** Ordered properties and the observed wave-before-property intersection. */
final class QuickPropertySelection
{
    public const PER_NUMBER=['各数','各号','每个数','每个号码'];

    public static function parse(string $text,array $lookup,array $blocked=[],bool $prefix=false,string $marker=''):?array
    {
        // Use the published group, never a fixed list or a replacement for a disabled alias.
        if(str_contains($text,'野肖')&&isset($lookup['野兽'])&&!isset($lookup['野肖'])&&!in_array('野肖',$blocked,true))$lookup['野肖']=$lookup['野兽'];
        // Leading 包 selects the entire group only with an explicit per-number price.
        // Keep the full literal for source spans; a trailing 包 remains a total marker.
        if(in_array($marker,self::PER_NUMBER,true)&&preg_match('/^包[ \t]*(野肖|野兽)$/uD',$text,$match)
            &&isset($lookup[$match[1]])&&!isset($lookup[$text]))$lookup[$text]=$lookup[$match[1]];
        $names=array_keys($lookup);usort($names,fn($a,$b)=>strlen($b)<=>strlen($a));$atoms=[];$at=0;
        while($at<strlen($text)){
            if(preg_match('/\G[ \t,，、.\/-]+/u',$text,$m,0,$at)){$at+=strlen($m[0]);continue;}
            $name=null;$literal=null;
            if(preg_match('/\G([大小])[ \t]+([单双])/u',$text,$m,0,$at)&&in_array($m[1].$m[2],$blocked,true))throw new QuickParseException('属性映射已停用或被发布配置替换');
            if(preg_match('/\G([大小])[ \t]+([单双])/u',$text,$m,0,$at)&&isset($lookup[$m[1].$m[2]])){$name=$m[1].$m[2];$literal=$m[0];}
            else foreach($names as $candidate)if($candidate!==''&&substr_compare($text,$candidate,$at,strlen($candidate))===0){$name=$candidate;$literal=$candidate;break;}
            foreach($blocked as $disabled)if($disabled!==''&&strlen($disabled)>=strlen($name??'')&&substr_compare($text,$disabled,$at,strlen($disabled))===0)throw new QuickParseException('属性映射已停用或被发布配置替换');
            if($name===null){if($atoms&&$prefix)break;if($atoms)throw new QuickParseException('属性选择后存在未识别内容，不能忽略或借用号码');return null;}
            $field=in_array($name,PlayRules::ZODIACS,true)?'zodiac':(in_array($name,['红波','蓝波','绿波'],true)?'wave':(preg_match('/^[0-9]尾$/u',$name)?'tail':'numberSet'));
            $atoms[]=['field'=>$field,'value'=>$field==='tail'?(int)$name[0]:$name,'literal'=>$name,'start'=>$at,'end'=>$at+strlen($literal),'numbers'=>$lookup[$name],'values'=>$lookup[$name]];$at+=strlen($literal);
        }
        if(!$atoms)return null;
        $tokens=$atoms;$sets=array_column($atoms,'numbers');$intersection=false;$expanded=[];
        if(count($atoms)>1&&$atoms[array_key_last($atoms)]['field']==='numberSet'&&!array_filter(array_slice($atoms,0,-1),fn($a)=>$a['field']!=='wave')){
            $left=array_slice($atoms,0,-1);$right=$atoms[array_key_last($atoms)];$numbers=[];
            foreach($left as $wave)foreach($wave['numbers'] as $n)if(in_array($n,$right['numbers'],true)){
                $numbers[]=$n;$expanded[]=['number'=>$n,'label'=>in_array($right['value'],['大','小'],true)?mb_substr($wave['value'],0,1).$right['value']:$wave['value'],'sourceAtom'=>$wave,'evidenceAtoms'=>[$wave,$right]];
            }
            if(!$numbers)throw new QuickParseException('属性交集没有有效号码');
            $tokens=[['field'=>'intersection','value'=>'交集','literal'=>'交集','start'=>$left[0]['start'],'end'=>$right['end'],'numbers'=>$numbers,'values'=>$numbers,'left'=>$left,'right'=>[$right],'atoms'=>$atoms]];$sets=[$numbers];$intersection=true;
        }
        return ['tokens'=>$tokens,'sets'=>$sets,'atoms'=>$atoms,'intersection'=>$intersection,'expanded'=>$expanded,'consumed'=>$atoms[array_key_last($atoms)]['end']];
    }
    public static function blocked(array $snapshot,array $lookup):array
    {
        $names=[];
        foreach($snapshot['reference']['numberSets']??[] as $row)$names=array_merge($names,[$row['key']??$row['label'],$row['label']]);
        foreach($snapshot['numberSetMappings']??[] as $row)$names=array_merge($names,[$row['propertyKey']??'',$row['displayName']??''],is_array($row['aliases']??null)?$row['aliases']:[]);
        return array_values(array_filter(array_unique($names),fn($n)=>$n!==''&&!isset($lookup[$n])));
    }
    public static function scope(array $selection,string $marker,bool $package):string
    {
        if(in_array($marker,['每注','每组'],true))throw new QuickParseException('逐组计价未绑定组合结构，不能将属性展开号码后按特码计价');
        if($package)return 'PACKAGE_TOTAL';
        if($selection['intersection']||count($selection['tokens'])===1||in_array($marker,self::PER_NUMBER,true))return 'EACH_NUMBER';
        $fields=array_column($selection['atoms'],'field');$unique=array_unique($fields);
        if(count($unique)===1&&$fields[0]==='tail')return 'EACH_TAIL';
        if(count($unique)===1&&$fields[0]==='zodiac')return 'EACH_ZODIAC';
        return !array_diff($fields,['wave','numberSet'])?'EACH_NUMBER_SET':'EACH_NUMBER';
    }
    public static function selector(array $token,MappedText $document,int $offset):array
    {
        $source=$document->provenance($offset+$token['start'],$offset+$token['end']);
        if($token['field']==='intersection')return ['left'=>array_map(fn($a)=>self::selector($a,$document,$offset),$token['left']),'right'=>array_map(fn($a)=>self::selector($a,$document,$offset),$token['right']),'source'=>$source['sourceSpan']];
        $out=[$token['field']=>$token['value'],'source'=>$source['sourceSpan']];
        if($source['mappingKind']!=='EXACT')$out['sourceMapping']=$source['mappingKind'];
        if($source['mappingKind']==='DISCONTIGUOUS')$out['sourceSpans']=$source['sourceSpans'];
        return $out;
    }
}
