<?php
namespace app\support;

/** A pure projection of the actual parser, in a disposable historical context. */
final class RegressionCaseParser
{
    public const VERSION = 'regression-projection-20261125-v2';
    public const SCOPE = 'LOCAL_SUPPORTED_GRAMMAR';
    public static function context(mixed $value): array
    {
        if(!is_array($value)||array_diff(array_keys($value),['referenceYear','yearZodiac'])||!is_int($value['referenceYear']??null)||$value['referenceYear']<1900||$value['referenceYear']>2100||!in_array($value['yearZodiac']??null,PlayRules::ZODIACS,true))throw new \InvalidArgumentException('请核对1900至2100年份与十二生肖');
        return ['referenceYear'=>$value['referenceYear'],'yearZodiac'=>$value['yearZodiac']];
    }
    public static function cents(mixed $value): int
    {
        if((!is_int($value)&&!is_float($value)&&!is_string($value))||!preg_match('/^\d+(?:\.\d{1,2})?$/D',(string)$value)||(float)$value>999999999)throw new \InvalidArgumentException('金额须为非负两位小数');
        return (int)round((float)$value*100);
    }
    private static function count(mixed $value): int
    {
        if(!is_int($value)||$value<0||$value>5000)throw new \InvalidArgumentException('注数须为0至5000整数');return $value;
    }
    private static function string(mixed $value,int $max): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$max||str_contains($value,"\0"))throw new \InvalidArgumentException('预期文本格式或长度无效');return $value;
    }
    public static function expected(mixed $value): ?array
    {
        if($value===null)return null;
        $fields=['statuses','amountComplete','totalAmount','recognizedAmount','betCount','clauses','unresolvedTexts'];
        if(!is_array($value)||array_diff(array_keys($value),$fields)||array_diff($fields,array_keys($value)))throw new \InvalidArgumentException('详细预期字段不完整');
        if(!is_array($value['statuses'])||!array_is_list($value['statuses'])||!$value['statuses']||count($value['statuses'])>3)throw new \InvalidArgumentException('请选择有效且不重复的预期状态');
        foreach($value['statuses'] as $status)if(!is_string($status)||!in_array($status,['CONFIRMED','AMBIGUOUS','UNSUPPORTED'],true))throw new \InvalidArgumentException('预期状态无效');
        if(count(array_unique($value['statuses']))!==count($value['statuses']))throw new \InvalidArgumentException('预期状态不能重复');
        if(!is_bool($value['amountComplete']))throw new \InvalidArgumentException('金额完整须为布尔值');
        foreach(['clauses','unresolvedTexts'] as $key)if(!is_array($value[$key])||!array_is_list($value[$key])||count($value[$key])>5000)throw new \InvalidArgumentException('预期明细或未识别片段数量无效');
        $clauses=[];$clauseFields=['region','play','selection','expandedNumbers','amountScope','unitAmount','betCount','totalAmount'];
        $plays=array_column(self::options(),'value');
        foreach($value['clauses'] as $row){
            if(!is_array($row)||array_diff(array_keys($row),$clauseFields)||array_diff($clauseFields,array_keys($row)))throw new \InvalidArgumentException('预期明细字段不完整');
            if(!in_array($row['region'],['MACAU','HONG_KONG','BOTH'],true)||!in_array($row['play'],$plays,true)||!in_array($row['amountScope'],['EACH_NUMBER','EACH_TAIL','EACH_ZODIAC','EACH_COMBINATION','PACKAGE_TOTAL'],true))throw new \InvalidArgumentException('预期明细地区、玩法或计价范围无效');
            $clauses[]=['region'=>$row['region'],'play'=>$row['play'],'selection'=>self::string($row['selection'],60000),'expandedNumbers'=>self::string($row['expandedNumbers'],60000),
                'amountScope'=>$row['amountScope'],'unitAmount'=>self::cents($row['unitAmount'])/100,'betCount'=>self::count($row['betCount']),'totalAmount'=>self::cents($row['totalAmount'])/100];
        }
        return ['statuses'=>array_values($value['statuses']),'amountComplete'=>$value['amountComplete'],'totalAmount'=>self::cents($value['totalAmount'])/100,
            'recognizedAmount'=>self::cents($value['recognizedAmount'])/100,'betCount'=>self::count($value['betCount']),'clauses'=>$clauses,'unresolvedTexts'=>array_map(fn($v)=>self::string($v,60000),$value['unresolvedTexts'])];
    }
    public static function options(): array
    {
        $out=[];foreach(PlayRules::codes() as $label=>$value)$out[]=['value'=>$value==='PING_TE_XIAO'?'PING_TE':$value,'label'=>$label];return $out;
    }
    private static function selector(array $selector): string
    {
        if(isset($selector['bankers'])||isset($selector['drags']))return '胆：'.implode('、',array_map([self::class,'selector'],$selector['bankers']??[])).'；拖：'.implode('、',array_map([self::class,'selector'],$selector['drags']??[]));
        if(isset($selector['left'])||isset($selector['right']))return '('.implode('、',array_map([self::class,'selector'],$selector['left']??[])).') ∩ ('.implode('、',array_map([self::class,'selector'],$selector['right']??[])).')';
        if(isset($selector['members']))return '['.implode('、',array_map([self::class,'selector'],$selector['members'])).']';
        if(isset($selector['number']))return str_pad((string)$selector['number'],2,'0',STR_PAD_LEFT);
        if(isset($selector['zodiac']))return $selector['zodiac'].'肖';
        if(isset($selector['wave']))return (string)$selector['wave'];
        if(isset($selector['tail']))return $selector['tail'].'尾';
        if(isset($selector['numberSet']))return (string)$selector['numberSet'];
        if(isset($selector['property']))return ['ODD'=>'单号','EVEN'=>'双号','DIGIT_SUM_ODD'=>'合数单','DIGIT_SUM_EVEN'=>'合数双'][$selector['property']]??(string)$selector['property'];
        throw new \RuntimeException('解析选择项缺少可核对语义');
    }
    public static function actual(array $result,string $market): array
    {
        $clauses=[];foreach($result['clauses'] as $row)$clauses[]=['region'=>$row['region']==='DEFAULT'?$market:$row['region'],'play'=>$row['play'],
            'selection'=>implode('、',array_map([self::class,'selector'],$row['selectors'])),'expandedNumbers'=>implode('、',array_map(fn($r)=>str_pad((string)$r['number'],2,'0',STR_PAD_LEFT),$row['expandedNumbers'])),
            'amountScope'=>$row['amountScope'],'unitAmount'=>$row['unitAmount'],'betCount'=>$row['betCount'],'totalAmount'=>$row['totalAmount']];
        return ['statuses'=>[$result['status']],'amountComplete'=>!$result['unresolvedBlocks'],'totalAmount'=>$result['totalAmount'],'recognizedAmount'=>$result['recognizedAmount'],
            'betCount'=>$result['betCount'],'clauses'=>$clauses,'unresolvedTexts'=>array_map(fn($r)=>(string)($r['sourceSpan']['text']??''),$result['unresolvedBlocks'])];
    }
    public static function differences(array $actual,array $expected): array
    {
        $diff=[];if(array_diff($actual['statuses'],$expected['statuses']))$diff[]='statuses：实际整单状态不在预期允许集合';
        foreach(['amountComplete','betCount'] as $key)if($actual[$key]!==$expected[$key])$diff[]=$key.'：实际与预期不符';
        foreach(['totalAmount','recognizedAmount'] as $key)if(self::cents($actual[$key])!==self::cents($expected[$key]))$diff[]=$key.'：实际与预期金额不符';
        if(count($actual['clauses'])!==count($expected['clauses']))$diff[]='clauses：明细数量不符';
        foreach($actual['clauses'] as $i=>$row){if(!isset($expected['clauses'][$i]))continue;
            foreach($row as $key=>$value){$wanted=$expected['clauses'][$i][$key];$equal=in_array($key,['unitAmount','totalAmount'],true)?self::cents($value)===self::cents($wanted):$value===$wanted;if(!$equal)$diff[]='clauses['.$i.'].'.$key.'：实际与预期不符';}}
        if($actual['unresolvedTexts']!==$expected['unresolvedTexts'])$diff[]='unresolvedTexts：未识别文本、顺序或重复次数不符';return $diff;
    }
    public static function execute(array $state,array $case,array $context,array $published): array
    {
        $context=self::context($context);$copy=$state;$year=$context['referenceYear'];$suffix=preg_match('/^\d{7}$/D',$case['issueNumber'])?substr($case['issueNumber'],-3):'001';$issue=$year.$suffix;
        // This isolated trial calendar never reaches a booking or persisted market schedule.
        foreach(IssueCatalog::MARKETS as $market){$catalog=IssueCatalog::market($state,$market);$row=$catalog['current']===null?['businessDate'=>substr($issue,0,4).'-01-01','drawAt'=>substr($issue,0,4).'-01-01T21:30:00+08:00']:IssueCatalog::current($state,$market);$row=array_replace($row,['issueNumber'=>$issue,'status'=>'OPEN','numbers'=>[],'special'=>null]);unset($row['winningNumbers']);$copy['issueCatalog']['markets'][$market]['current']=$issue;$copy['issueCatalog']['markets'][$market]['items']=[$row];}
        $copy['zodiacConfigs'][$year]=['yearZodiac'=>$context['yearZodiac'],'revision'=>1];$reference=ParserRuleConfig::reference($copy);$snapshot=$published;
        $snapshot['reference']=$reference;$snapshot['lotteryYear']=$year;$snapshot['yearZodiac']=$context['yearZodiac'];$defaults=[];foreach($reference['numberSets'] as $row)$defaults[$row['key']]=$row;
        $sets=[];foreach($snapshot['numberSetMappings'] as $row){if(($row['updatedAt']??null)===null){if(!isset($defaults[$row['propertyKey']]))continue;$row['numbers']=$defaults[$row['propertyKey']]['numbers'];}$sets[]=$row;}$snapshot['numberSetMappings']=$sets;
        $copy=ParserRuleConfig::withSnapshot($copy,$snapshot);$person=['id'=>'regression','name'=>'回归试算','rules'=>[],'playConfigs'=>PlayConfig::defaults(),'shareRate'=>0,'rebateEnabled'=>true];
        try{
            $diagnostics=ParserRuleRuntime::diagnostics($snapshot);if($diagnostics)throw new QuickParseException('已发布规则包含未实现能力：'.json_encode($diagnostics,JSON_UNESCAPED_UNICODE),'PARSER_RULES_BLOCKED',409);
            $parsed=QuickTraceService::analyze($copy,$person,['rawText'=>$case['rawText'],'defaultLotteryCode'=>$case['lotteryCode']],60000)['trace']['parseResult'];
            $explicitRejection=$parsed['status']==='UNSUPPORTED'&&count($parsed['unresolvedBlocks'])===1&&($parsed['unresolvedBlocks'][0]['reason']??'')==='RULE_REJECTED';
            $complete=($parsed['status']==='CONFIRMED'&&!$parsed['unresolvedBlocks']&&!array_filter($parsed['clauses'],fn($c)=>$c['status']!=='CONFIRMED'))||$explicitRejection;
            $parsed['comparisonComplete']=$complete;$parsed['comparisonScope']=self::SCOPE;$actual=self::actual($parsed,$case['lotteryCode']);
            $diff=$case['expected']===null?['尚未设置人工核对预期']:self::differences($actual,$case['expected']);
            if(!$complete)$diff[]='当前语法仍有未完成的解释核对，不能判定回归通过';
            return ['parseResult'=>$parsed,'actual'=>$actual,'expected'=>$case['expected'],'comparisonComplete'=>$complete,'comparisonScope'=>self::SCOPE,
                'differences'=>$diff,'outcome'=>$case['expected']===null?'UNREVIEWED':($diff?'FAILED':'PASSED'),'errorCode'=>null];
        }catch(QuickParseException $e){return ['parseResult'=>null,'actual'=>null,'expected'=>$case['expected'],'comparisonComplete'=>false,'comparisonScope'=>self::SCOPE,'differences'=>[$e->getMessage()],'outcome'=>'ERROR','errorCode'=>$e->errorCode];}
    }
}
