<?php
namespace app\support;

/** Immutable snapshots; only AdminParserService may persist this root configuration. */
final class ParserRuleConfig
{
    public const CATEGORIES = ['PLAY_ALIAS','PLAY_FAMILY_ALIAS','CONDITIONAL_PLAY_ALIAS','CONDITIONAL_PLAY_FAMILY_ALIAS','ZODIAC_ALIAS','DIGIT_ALIAS','PLAY_SCOPED_ZODIAC_ALIAS','AMOUNT_SCOPE','GENERIC_AMOUNT_SCOPE','POSTFIX_REDUNDANT_SCOPE','CONTEXTUAL_TOKEN_ROLE','AMOUNT_UNIT','AMOUNT_BINDER','AMOUNT_VALUE_ALIAS','NUMBER_SUFFIX','REGION_ALIAS','REGION_TITLE','WAVE_ALIAS','SEPARATOR','GROUP_CLOSE_ALIAS','GROUP_BOUNDARY','PACKAGE_MARKER','POOL_MARKER','PLAY_SIZE_PREFIX','INTERSECTION_MARKER','NUMBER_PROPERTY_ALIAS','BANKER_MARKER','DRAG_MARKER','CONTEXT_RESET_MARKER','CONTEXT_POLICY','NOISE_WORD','REVIEW_WORD','REJECT_WORD','TOTAL_MARKER','CANCEL_MARKER','CONTEXTUAL_SUM_MARKER','CONTEXTUAL_SUM_UNIT','CONJUNCTION_MARKER','DECLARED_COUNT_MARKER','DECLARED_COUNT_SUFFIX','SPECIAL_BUSINESS'];
    public const NUMBER_CATEGORIES = ['五行','大小单双','波色组合','合数','头数','尾数','生肖分组','围码'];

    public static function digest(mixed $value): string
    {
        $canonical=function($v)use(&$canonical){if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);return array_map($canonical,$v);};
        return hash('sha256',json_encode($canonical($value),JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    }

    public static function reference(array $state,?int $year=null): array
    {
        $year=$year===null?(int)substr(IssueCatalog::referenceIssue($state,'MACAU'),0,4):ZodiacConfig::year($year);
        $zodiac=ZodiacConfig::read($state,$year);$conditions=ZodiacConfig::conditions($state,$year);
        $red=[1,2,7,8,12,13,18,19,23,24,29,30,34,35,40,45,46];$blue=[3,4,9,10,14,15,20,25,26,31,36,37,41,42,47,48];
        $value=['year'=>$year,'yearZodiac'=>$zodiac['yearZodiac'],'zodiacRevision'=>$zodiac['revision'],
            'zodiacMappings'=>array_map(fn($r)=>['name'=>$r['zodiac'],'numbers'=>$r['numbers'],'enabled'=>true],$zodiac['groups']),
            'waveMappings'=>[['name'=>'红波','numbers'=>$red,'enabled'=>true],['name'=>'蓝波','numbers'=>$blue,'enabled'=>true],['name'=>'绿波','numbers'=>array_values(array_diff(range(1,49),$red,$blue)),'enabled'=>true]],
            'numberSets'=>$conditions['items']];
        return $value+['hash'=>self::digest($value)];
    }

    public static function get(array $state): array
    {
        if(isset($state['parserRuleConfig'])){
            $c=$state['parserRuleConfig'];
            if(!is_array($c)||!is_int($c['revision']??null)||!is_int($c['generation']??null)||!isset($c['published'],$c['draft'],$c['history'],$c['goldCases']))throw new \RuntimeException('规则配置损坏');
            return $c;
        }
        $ref=self::reference($state);$sets=[];
        foreach($ref['numberSets'] as $item)if(in_array($item['category'],self::NUMBER_CATEGORIES,true))$sets[]=[
            'id'=>'set_'.substr(hash('sha256',$item['key']),0,20),'propertyKey'=>$item['key'],'displayName'=>$item['label'],
            'category'=>$item['category'],'numbers'=>$item['numbers'],'aliases'=>[$item['label']],'displayOrder'=>count($sets)+1,'enabled'=>true,'updatedAt'=>null];
        $published=['id'=>'rules_baseline','versionNo'=>1,'name'=>'本地基础解析版本','status'=>'PUBLISHED','lotteryYear'=>$ref['year'],'yearZodiac'=>$ref['yearZodiac'],
            'rules'=>[],'numberSetMappings'=>$sets,'reference'=>$ref,'publisher'=>'SYSTEM','publishedAt'=>null,'goldPassed'=>0,'goldTotal'=>0];
        $draft=array_replace($published,['id'=>'rules_draft_2','versionNo'=>2,'name'=>'规则草稿 v2','status'=>'DRAFT','publisher'=>null,'publishedAt'=>null]);
        $cases=[];
        foreach([['baseline-numbers','特码 01 02 各10','CONFIRMED',1,2,20],['baseline-decimals','特码 01 各0.01','CONFIRMED',1,1,0.01],['baseline-invalid','特码 50 各10','UNSUPPORTED',0,0,0]] as $i=>$row){
            [$key,$text,$status,$blocks,$bets,$total]=$row;
            $cases[]=['id'=>'gold_baseline_'.($i+1),'caseKey'=>$key,'category'=>'本地基线','sourceText'=>$text,'expectedStatus'=>$status,'expectedBlocks'=>$blocks,'expectedBets'=>$bets,'expectedTotal'=>$total,
                'enabled'=>true,'provisional'=>false,'sourceReference'=>'本地显式验收基线；不是源后台案例','referenceLotteryYear'=>$ref['year'],'referenceYearZodiac'=>$ref['yearZodiac'],'updatedAt'=>null];
        }
        return ['revision'=>0,'generation'=>0,'published'=>$published,'draft'=>$draft,'history'=>[$published],
            'goldCases'=>$cases,'goldRevision'=>0,'goldRun'=>null,'audit'=>[],'receipts'=>[]];
    }

    public static function hash(array $snapshot): string
    {
        $strip=fn($rows)=>array_map(fn($row)=>array_diff_key($row,array_flip(['ruleSetId','updatedAt'])),$rows);
        return self::digest(['lotteryYear'=>$snapshot['lotteryYear'],'yearZodiac'=>$snapshot['yearZodiac'],'reference'=>$snapshot['reference'],
            'rules'=>$strip($snapshot['rules']??[]),'numberSetMappings'=>$strip($snapshot['numberSetMappings']??[])]);
    }
    public static function published(array $state): array { return $state['_parserRuleSnapshot']??$state['parserRuleConfig']['published']??self::get($state)['published']; }
    public static function identity(array $state,?float $at=null): array
    {
        $snapshot=self::published($state);
        return ['generation'=>$state['parserRuleConfig']['generation']??0,'snapshotHash'=>self::hash($snapshot),
            'activationHash'=>ParserRuleRuntime::activationHash($snapshot,$at??($state['_parserRuntimeNow']??null)),'engineVersion'=>ParserRuleRuntime::VERSION];
    }
    public static function withSnapshot(array $state,array $snapshot): array { $state['_parserRuleSnapshot']=$snapshot;return $state; }
}
