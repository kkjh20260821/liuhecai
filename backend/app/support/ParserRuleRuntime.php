<?php
namespace app\support;

/** Explicit local literal-rule subset. No user-provided regex, DSL or executable expressions. */
final class ParserRuleRuntime
{
    // Bumped when the executable literal-rule subset changes so queued previews cannot cross engines.
    public const VERSION='literal-mapped-runtime-20261228-v26';
    private const SCOPES=['EACH_NUMBER'=>'每个号码','EACH_TAIL'=>'各尾','EACH_ZODIAC'=>'各肖','EACH_COMBINATION'=>'每组'];
    public static function diagnostics(array $snapshot,?float $activeAt=null): array
    {
        $errors=[];$aliases=[];
        foreach($snapshot['rules']??[] as $rule){
            if(($rule['enabled']??false)!==true)continue;
            $error=function(string $code,string $message)use(&$errors,$rule){$errors[]=['code'=>$code,'message'=>$message,'ruleId'=>$rule['id']??null,'category'=>$rule['category']??null];};
            try{$effective=self::effectiveTimestamp($rule['effectiveTime']??'');}
            catch(\InvalidArgumentException $e){$error('INVALID_EFFECTIVE_TIME',$e->getMessage());continue;}
            if($activeAt!==null&&$effective!==null&&$effective>$activeAt)continue;
            if(!is_array($rule['aliases']??null)||!array_is_list($rule['aliases'])||!$rule['aliases'])$error('INVALID_ALIASES','启用规则必须提供非空字面别名数组');
            else foreach($rule['aliases'] as $alias){
                if(!is_string($alias)||$alias===''||mb_strlen($alias)>200){$error('INVALID_ALIAS','字面别名必须为 1 至 200 字符');continue;}
                if(isset($aliases[$alias]))$error('ALIAS_CONFLICT','多个启用规则使用相同别名：'.$alias);
                $aliases[$alias]=true;
            }
            $condition=$rule['conditionJson']??'{}';
            $decoded=is_string($condition)?json_decode($condition):null;
            if(!$decoded instanceof \stdClass||get_object_vars($decoded)!==[])$error('UNSUPPORTED_CONDITION','当前字面规则仅支持空对象条件 {}');
            $known=['id','ruleSetId','name','category','aliases','conditionJson','resultType','amountScope','priority','enabled','effectiveTime','description','updatedAt','createdAt'];
            foreach(array_diff(array_keys($rule),$known) as $field)$error('UNSUPPORTED_OPTION','当前运行层不支持配置项 '.$field);
            if(!is_int($rule['priority']??100)||($rule['priority']??100)<0||($rule['priority']??100)>10000)$error('INVALID_PRIORITY','规则优先级须为 0 至 10000 整数');
            try{self::replacement($rule,$snapshot);}catch(\InvalidArgumentException $exception){$error('UNSUPPORTED_RULE',$exception->getMessage());}
        }
        $sets=[];$names=[];
        foreach($snapshot['numberSetMappings']??[] as $set){
            if(($set['enabled']??false)!==true)continue;
            $key=$set['propertyKey']??null;$numbers=$set['numbers']??null;
            $valid=is_string($key)&&$key!==''&&!isset($sets[$key])&&is_array($numbers)&&array_is_list($numbers)&&$numbers&&count($numbers)===count(array_unique($numbers,SORT_REGULAR));
            if($valid)foreach($numbers as $number)if(!is_int($number)||$number<1||$number>49)$valid=false;
            if(!$valid){$errors[]=['code'=>'INVALID_NUMBER_SET','message'=>'快捷条件须有唯一编号及不重复的 1 至 49 整数号码','propertyKey'=>$key];continue;}
            $sets[$key]=true;
            if(!is_string($set['displayName']??null)||$set['displayName']===''||!is_array($set['aliases']??null)||!array_is_list($set['aliases'])){$errors[]=['code'=>'INVALID_NUMBER_SET','message'=>'快捷条件名称和别名格式无效','propertyKey'=>$key];continue;}
            foreach(array_unique(array_merge([$key,$set['displayName']],$set['aliases'])) as $alias){
                if(!is_string($alias)||$alias===''||preg_match('/[\r\n;；]/u',$alias)){$errors[]=['code'=>'INVALID_NUMBER_SET_ALIAS','message'=>'快捷条件别名必须为非空单段字面文字','propertyKey'=>$key];continue;}
                if(in_array($alias,array_merge(PlayRules::ZODIACS,['红波','蓝波','绿波']),true))$errors[]=['code'=>'REFERENCE_ALIAS_CONFLICT','message'=>'快捷条件不能覆盖生肖或波色权威名称：'.$alias,'propertyKey'=>$key];
                if(isset($names[$alias])&&$names[$alias]!==$key)$errors[]=['code'=>'NUMBER_SET_ALIAS_CONFLICT','message'=>'多个快捷条件使用相同别名：'.$alias,'propertyKey'=>$key];
                $names[$alias]=$key;
            }
        }
        return $errors;
    }
    /** Reject normalized invalid dates and retain milliseconds instead of activating early. */
    public static function effectiveTimestamp(mixed $value): ?float
    {
        if($value==='')return null;
        $message='生效时间须为有效日历日期及含时区的 ISO 时间';
        if(!is_string($value)||!preg_match('/^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,3})?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D',$value))throw new \InvalidArgumentException($message);
        try{$date=new \DateTimeImmutable($value);$errors=\DateTimeImmutable::getLastErrors();}
        catch(\Exception $e){throw new \InvalidArgumentException($message);}
        if($errors&&($errors['warning_count']||$errors['error_count']))throw new \InvalidArgumentException($message);
        return (float)$date->format('U.u');
    }
    /** Internal, ephemeral clock shared by one parse or captured regression job. Never persisted at root. */
    public static function pin(array $state,?float $at=null): array
    {
        $state['_parserRuntimeNow']=$at??self::now($state);return $state;
    }
    private static function now(array $state): float
    {
        $at=$state['_parserRuntimeNow']??null;
        return (is_int($at)||is_float($at))&&is_finite((float)$at)?(float)$at:microtime(true);
    }
    public static function activationHash(array $snapshot,?float $at=null): string
    {
        $now=$at??self::now([]);$active=[];
        foreach($snapshot['rules']??[] as $rule)if(self::active($rule,$now))$active[]=(string)($rule['id']??'');
        sort($active,SORT_STRING);
        return hash('sha256',json_encode($active,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }
    private static function active(array $rule,float $now): bool
    {
        if(($rule['enabled']??false)!==true)return false;$effective=$rule['effectiveTime']??'';
        try{$at=self::effectiveTimestamp($effective);return $at===null||$at<=$now;}
        catch(\InvalidArgumentException){return false;}
    }
    private static function replacement(array $rule,array $snapshot): string
    {
        $category=$rule['category']??'';$target=$rule['resultType']??'';$scope=$rule['amountScope']??'';
        if(!is_string($target)||!is_string($scope))throw new \InvalidArgumentException('规则结果与金额作用域必须为字符串');
        if(!in_array($category,['AMOUNT_SCOPE','AMOUNT_BINDER'],true)&&$scope!=='')throw new \InvalidArgumentException('该字面规则不支持附加金额作用域');
        switch($category){
            case 'PLAY_ALIAS': if(in_array($target,PlayRules::codes(),true))return PlayRules::name($target);break;
            case 'ZODIAC_ALIAS': if(in_array($target,PlayRules::ZODIACS,true))return $target;break;
            case 'DIGIT_ALIAS': if(preg_match('/^[0-9]$/D',$target))return $target;break;
            case 'REGION_ALIAS': if(in_array($target,['MACAU','HONGKONG','HONG_KONG'],true))return $target==='MACAU'?'澳门':'香港';break;
            case 'WAVE_ALIAS': $waves=['RED'=>'红波','BLUE'=>'蓝波','GREEN'=>'绿波','红波'=>'红波','蓝波'=>'蓝波','绿波'=>'绿波'];if(isset($waves[$target]))return $waves[$target];break;
            case 'NUMBER_PROPERTY_ALIAS': if(isset(self::numberSets($snapshot)[$target]))return $target;break;
            case 'AMOUNT_UNIT': if(in_array($target,['YUAN','元'],true))return '元';break;
            case 'AMOUNT_SCOPE': case 'AMOUNT_BINDER':
                $effective=$scope!==''?$scope:$target;
                if(isset(self::SCOPES[$effective])&&in_array($target,['','EACH',$effective],true))return self::SCOPES[$effective];break;
            case 'SEPARATOR': $separators=['SPACE'=>' ','COMMA'=>',','CLAUSE'=>';','NEWLINE'=>"\n",','=>',',';'=>';'];if(isset($separators[$target]))return $separators[$target];break;
            case 'DRAG_MARKER': if(in_array($target,['','DRAG','拖'],true))return '拖';break;
            case 'NOISE_WORD': if(in_array($target,['','IGNORE'],true))return ' ';break;
            case 'REVIEW_WORD': if($target==='AMBIGUOUS')return ' ';break;
            case 'REJECT_WORD': if($target==='UNSUPPORTED')return '';break;
            default: throw new \InvalidArgumentException('尚未实现规则类别 '.$category);
        }
        throw new \InvalidArgumentException('类别 '.$category.' 的结果类型或金额作用域尚不支持');
    }
    /** Saved sets override only their own baseline property, including disabling it. */
    public static function numberSets(array $snapshot): array
    {
        $properties=[];
        foreach($snapshot['reference']['numberSets']??[] as $row)$properties[$row['key']??$row['label']]=['numbers'=>$row['numbers'],'names'=>[$row['label'],$row['key']??$row['label']]];
        foreach($snapshot['numberSetMappings']??[] as $row){
            $key=$row['propertyKey']??'';
            unset($properties[$key]);
            if(($row['enabled']??false)===true)$properties[$key]=['numbers'=>$row['numbers']??[],'names'=>array_merge([$key,$row['displayName']??$key],is_array($row['aliases']??null)?$row['aliases']:[])];
        }
        $lookup=[];foreach($properties as $property)foreach($property['names'] as $name)$lookup[$name]=$property['numbers'];return $lookup;
    }
    /** Derive an ephemeral issue-year view without changing the published rule snapshot. */
    public static function forYear(array $state,array $snapshot,int $year): array
    {
        $year=ZodiacConfig::year($year);$reference=ParserRuleConfig::reference($state,$year);
        $old=$snapshot['reference']??[];
        if((int)($old['year']??0)===$year&&hash_equals((string)($old['hash']??''),(string)$reference['hash']))return $snapshot;
        $defaults=[];foreach($reference['numberSets'] as $item)$defaults[$item['key']]=$item;
        $sets=[];
        foreach($snapshot['numberSetMappings']??[] as $row){
            $key=$row['propertyKey']??'';$category=$row['category']??'';
            // Only untouched built-in annual groups rotate; custom and disabled state is preserved.
            if(($row['updatedAt']??null)===null&&in_array($category,['生肖分组','五行'],true)){
                if(!isset($defaults[$key]))continue;
                if($category==='生肖分组')$row['numbers']=$defaults[$key]['numbers'];
            }
            $sets[]=$row;
        }
        $snapshot['reference']=$reference;$snapshot['lotteryYear']=$year;$snapshot['yearZodiac']=$reference['yearZodiac'];
        $snapshot['numberSetMappings']=$sets;
        return $snapshot;
    }
    /** Business quick-picker projection from the same issue-year view as semantic parsing. */
    public static function conditions(array $state,int $year): array
    {
        if(!isset($state['parserRuleConfig'])&&!isset($state['_parserRuleSnapshot']))return ZodiacConfig::conditions($state,$year);
        $snapshot=self::forYear($state,ParserRuleConfig::published($state),$year);$reference=$snapshot['reference'];
        $base=ZodiacConfig::conditions($state,$year);$items=[];
        foreach($reference['numberSets'] as $row)$items[$row['key']]=$row;
        foreach($snapshot['numberSetMappings']??[] as $row){
            $key=$row['propertyKey'];
            if(($row['enabled']??false)!==true){unset($items[$key]);continue;}
            $items[$key]=['key'=>$key,'label'=>$row['displayName'],'category'=>$row['category'],'numbers'=>$row['numbers'],'aliases'=>$row['aliases'],'displayOrder'=>$row['displayOrder']??0];
        }
        $identity=ParserRuleConfig::identity($state);
        $base['items']=array_values($items);$base['year']=$year;
        $base['zodiacConfig']=['year'=>$year,'yearZodiac'=>$reference['yearZodiac'],'groups'=>ZodiacConfig::groups($reference['yearZodiac']),
            'persisted'=>($reference['zodiacRevision']??0)>0,'revision'=>$reference['zodiacRevision']??0,'updatedAt'=>null];
        $base['ruleSetVersion']=$identity['engineVersion'].':'.$identity['generation'].':'.$identity['snapshotHash'].':'.$identity['activationHash'].':'.ParserRuleConfig::hash($snapshot);$base['parserIdentity']=$identity;
        return $base;
    }
    public static function zodiac(array $state,string $issue): array
    {
        $year=(int)substr($issue,0,4);$snapshot=self::forYear($state,ParserRuleConfig::published($state),$year);$reference=$snapshot['reference'];
        return ['year'=>$year,'yearZodiac'=>$reference['yearZodiac'],'revision'=>$reference['zodiacRevision']??0];
    }
    public static function prepare(array $state,array $person,string $raw): array
    {
        $snapshot=ParserRuleConfig::published($state);$now=self::now($state);$diagnostics=self::diagnostics($snapshot,$now);
        if($diagnostics)throw new QuickParseException('解析规则不可执行：'.$diagnostics[0]['message'],'PARSER_RULES_BLOCKED',409);
        $document=new MappedText($raw);$hits=[];$review=[];$rejected=[];
        $rules=array_values(array_filter($snapshot['rules']??[],fn($rule)=>self::active($rule,$now)));
        // Lexical boundaries/regions must exist before play-prefix matching; priority orders rules within a phase.
        $phases=['SEPARATOR'=>0,'NOISE_WORD'=>0,'REVIEW_WORD'=>0,'REJECT_WORD'=>0,'DRAG_MARKER'=>0,'DIGIT_ALIAS'=>1,'REGION_ALIAS'=>2,'PLAY_ALIAS'=>3,
            'ZODIAC_ALIAS'=>4,'WAVE_ALIAS'=>4,'NUMBER_PROPERTY_ALIAS'=>4,'AMOUNT_UNIT'=>5,'AMOUNT_BINDER'=>5,'AMOUNT_SCOPE'=>5];
        usort($rules,fn($a,$b)=>($phases[$a['category']]<=>$phases[$b['category']])?:(($b['priority']??100)<=>($a['priority']??100))?:strcmp((string)($a['id']??''),(string)($b['id']??'')));
        // Review/reject policy is checked against original continuous text before any replacement can hide it.
        foreach($rules as $rule)if(in_array($rule['category'],['REVIEW_WORD','REJECT_WORD'],true)){
            $probe=new MappedText($raw);$matched=$probe->replace($rule['aliases'],'',['ruleId'=>$rule['id']??null,'category'=>$rule['category']]);
            if($rule['category']==='REJECT_WORD')$rejected=array_merge($rejected,$matched);else $review=array_merge($review,$matched);
        }
        $document->replace(["\r\n","\r"],"\n",['type'=>'LINE_ENDING']);
        // Whole-message guards use the original input, even if an earlier rule removed the guard word.
        $original=$document->text();
        foreach($person['rules']??[] as $index=>$rule){
            if(!($rule['enabled']??false))continue;
            try {
                [$rule]=PlayConfig::rules([$rule]);
            } catch (\InvalidArgumentException $e) {
                throw new QuickParseException('业务员预处理规则第 '.($index+1).' 条：'.$e->getMessage(),'PERSON_RULE_INVALID',422);
            }
            foreach(PlayConfig::exclusionTerms($rule['wholeSkipTerms']) as $term){
                if(str_contains($original,$term))continue 2;
            }
            $source=$rule['sourceText'];
            $excluded=PlayConfig::exclusionTerms($rule['localExclusions']);
            // Accept either a suffix (数) or the protected phrase (各数). Match at this occurrence only.
            $protected=[];
            foreach($excluded as $term){
                $protected[]=str_starts_with($term,$source)?$term:$source.$term;
            }
            $predicate=$protected?static function(string $text,int $byte)use($protected):bool{
                foreach($protected as $phrase){
                    if(substr_compare($text,$phrase,$byte,strlen($phrase))===0)return false;
                }
                return true;
            }:null;
            $tag=['type'=>'PERSON_REPLACEMENT','ruleId'=>'person-'.$index,'category'=>'PERSON_PREPROCESS'];
            $hits=array_merge($hits,$document->replace([$source],$rule['replacementText'],$tag,$predicate));
        }
        foreach($rules as $rule){
            $category=$rule['category'];if($category==='REJECT_WORD')continue;
            $predicate=null;
            if(in_array($category,['PLAY_ALIAS','REGION_ALIAS'],true))$predicate=static function($text,$byte)use($category){$before=preg_split('/[\n;；]/u',substr($text,0,$byte));$prefix=trim(end($before));return $prefix===''||($category==='PLAY_ALIAS'&&in_array($prefix,['澳门','香港'],true));};
            elseif(in_array($category,['AMOUNT_SCOPE','AMOUNT_BINDER'],true))$predicate=static fn($text,$byte,$alias)=>(bool)preg_match('/^\s*-?\s*[0-9０-９]/u',substr($text,$byte+strlen($alias)));
            elseif($category==='AMOUNT_UNIT')$predicate=static fn($text,$byte)=>(bool)preg_match('/[0-9０-９]\s*$/u',substr($text,0,$byte));
            $tag=['type'=>'RULE_REPLACEMENT','ruleId'=>$rule['id']??null,'category'=>$category,'amountScope'=>$rule['amountScope']??''];
            if(in_array($category,['AMOUNT_SCOPE','AMOUNT_BINDER'],true))$tag['amountScope']=($rule['amountScope']??'')?:$rule['resultType'];
            $hits=array_merge($hits,$document->replace($rule['aliases'],self::replacement($rule,$snapshot),$tag,$predicate));
        }
        QuickEntrySyntax::normalize($document);
        // Width conversion runs after literal passes, so rule-generated characters are mapped too.
        $document->replace(['０','１','２','３','４','５','６','７','８','９'],[QuickParser::class,'asciiDigits'],['type'=>'UNICODE_WIDTH']);
        $document->replace(array_keys(QuickAmount::FINANCIAL),fn($text)=>QuickAmount::FINANCIAL[$text],['type'=>'FINANCIAL_NUMERAL']);
        $entryNotes=$document->replace(['不要'],'  ',['type'=>QuickEntryNotes::TYPE]);
        QuickNumberSyntax::ranges($document);
        $identityState=$state;$identityState['_parserRuntimeNow']=$now;
        return ['document'=>$document,'snapshot'=>$snapshot,'identity'=>ParserRuleConfig::identity($identityState),'hits'=>array_merge($hits,$rejected),'review'=>$review,'rejected'=>$rejected,'entryNotes'=>$entryNotes];
    }
}
