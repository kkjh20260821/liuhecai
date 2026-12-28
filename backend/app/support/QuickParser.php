<?php
namespace app\support;

/** Text grammar verified against saved source preview responses. Does not write orders. */
final class QuickParser
{
    public const VERSION = 'observed-preview-20261228-v31';
    public const EACH_MARKER = '(?:每个号码|每个数|每注|每组|各组|各数|各号|各肖|各尾|各)';

    private const ZODIAC='[鼠牛虎兔龙蛇马羊猴鸡狗猪]';
    private const PACKED_ZODIAC='包[ \t]*'.self::ZODIAC;

    /** Shared by explanation and persistence; selection values come from this parser's segments. */
    public static function implicitPool(array $segment):bool
    {
        $size=PlayRules::definitions()[$segment['playName']]['size'];
        return $size>1&&!isset($segment['bankerSelectorCount'])&&$segment['selectorValueCount']>$size
            &&!($segment['compoundDeclared']??false)&&!($segment['compoundUnsupported']??false)&&!($segment['packageUnsupported']??false);
    }

    /** Convert only the digit width proven by source previews; retain all other characters. */
    public static function asciiDigits(string $text): string
    {
        return strtr($text, ['０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9']);
    }

    /** Returns only play prefixes established by captured preview responses. Bytes include trailing spaces. */
    public static function playPrefix(string $line, ?string $fallback=null): ?array
    {
        $prefix=self::parsePlay($line);
        if(!$prefix && $fallback && preg_match('/^(连码|不中|生肖连|尾数连)(?=$|[ \t:：])/u',$line,$m)){
            $code=PlayRules::codes()[$fallback];
            $matches=match($m[1]){
                '连码'=>in_array($code,['SAN_ZHONG_SAN','SAN_ZHONG_ER','ER_ZHONG_ER','TE_CHUAN','ER_ZHONG_TE'],true),
                '不中'=>str_starts_with($code,'BU_ZHONG_'),
                '生肖连'=>str_starts_with($code,'XIAO_LIAN_'),
                '尾数连'=>str_starts_with($code,'WEI_LIAN_'),
            };
            if($matches)$prefix=['play'=>$fallback,'bytes'=>strlen($m[1]),'zodiacCount'=>null];
        }
        if($prefix && preg_match('/\G[ \t]*[:：]?[ \t]*/u',$line,$m,0,$prefix['bytes']))$prefix['bytes']+=strlen($m[0]);
        return $prefix;
    }

    private static function parsePlay(string $line): ?array
    {
        if($conditional=QuickConditionalCombination::prefix($line))return $conditional;
        // A category alone does not identify the odds-bearing subtype.
        if(preg_match('/^连码[ \t]*[:：]?[ \t]*(三中三|三中二|二全中|特串|二中特|二中二)[ \t]*/u',$line,$match)){
            $name=['二中二'=>'二全中'][$match[1]]??$match[1];
            return ['play'=>$name,'bytes'=>strlen($match[0]),'zodiacCount'=>null];
        }
        if(preg_match('/^(?:不中[ \t]*[:：]?[ \t]*)?(十[一二三四五]?|[四五六七八九]|1[0-5]|[4-9])不中/u',$line,$match)){
            $name=ctype_digit($match[1])?PlayRules::name('BU_ZHONG_'.$match[1]):$match[1].'不中';
            return ['play'=>$name,'bytes'=>strlen($match[0]),'zodiacCount'=>null];
        }
        if(preg_match('/^(生肖连|尾数连)[ \t]*[:：]?[ \t]*([二三四五2-5])((?:连[肖尾]|[肖尾]连|[肖尾]|连)?)/u',$line,$match)){
            // A leading digit in a tail selection (e.g. 2尾3尾) is not a size declaration.
            if(ctype_digit($match[2]) && !str_contains($match[3],'连') && $match[1]==='尾数连')return null;
            if(str_contains($match[3],$match[1]==='生肖连'?'尾':'肖'))return null;
            $size=['二'=>2,'三'=>3,'四'=>4,'五'=>5][$match[2]]??(int)$match[2];
            $sizeName=['2'=>'二','3'=>'三','4'=>'四','5'=>'五'][(string)$size];
            $name=$sizeName.($match[1]==='生肖连'?'肖连':'尾连');
            return ['play'=>$name,'bytes'=>strlen($match[0]),'zodiacCount'=>null];
        }
        if(preg_match('/^平[ \t]*(?='.self::ZODIAC.')/u',$line,$match)){
            return ['play'=>'平特肖','bytes'=>strlen($match[0]),'zodiacCount'=>null];
        }
        if (preg_match('/^(一肖|六肖|七肖)(?=\s|'.self::ZODIAC.')\s*/u', $line, $match)) {
            return ['play'=>'特码', 'bytes'=>strlen($match[0]), 'zodiacCount'=>['一肖'=>1,'六肖'=>6,'七肖'=>7][$match[1]]];
        }
        $aliases = array_merge(array_combine(array_keys(PlayRules::definitions()), array_keys(PlayRules::definitions())),
            ['平特一肖'=>'平特肖','二中二'=>'二全中','二肖'=>'二肖连','三肖'=>'三肖连','四肖'=>'四肖连','五肖'=>'五肖连',
             '二连肖'=>'二肖连','三连肖'=>'三肖连','四连肖'=>'四肖连','五连肖'=>'五肖连',
             '二连尾'=>'二尾连','三连尾'=>'三尾连','四连尾'=>'四尾连','五连尾'=>'五尾连']);
        uksort($aliases, fn($a,$b)=>mb_strlen($b)<=>mb_strlen($a));
        foreach ($aliases as $alias=>$name) if (str_starts_with($line,$alias)) {
            $after=substr($line,strlen($alias));
            return ['play'=>$name,'bytes'=>strlen($alias)+strlen($after)-strlen(ltrim($after)),'zodiacCount'=>null];
        }
        return null;
    }

    /** Shared amount boundaries. Offsets are UTF-8 bytes in the unmodified selection text. */
    private static function amountGroups(string $line, bool $explicitPlay,string $play='',array $lookup=[],array $blocked=[]): array
    {
        if(in_array($play,['特码','平码'],true)&&($priced=self::propertyPrices($line,$explicitPlay,$lookup,$blocked,$play))!==null)return $priced;
        // Only an explicitly per-number 包生肖 clause can start without a separator.
        $nextPacked=self::PACKED_ZODIAC.'[ \t]*(?:'.implode('|',QuickPropertySelection::PER_NUMBER).')';
        preg_match_all('/(.*?)(?:('.self::EACH_MARKER.'|包|共)[ \t]*-?[ \t]*('.QuickAmount::PATTERN.')(?:[ \t]*'.QuickAmount::MARKED_UNIT.')?|('.QuickAmount::PATTERN.')[ \t]*(?:元|块))(?=\s|$|[,，]|'.$nextPacked.')/u', $line, $matches, PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        if (!$matches && $explicitPlay && preg_match('/^(.*?)\s+('.QuickAmount::PATTERN.')$/u', $line, $last)) {
            return [['start'=>0,'end'=>strlen($line),'selectionText'=>$last[1],'marker'=>'','cents'=>self::amount($last[2]),'amountStart'=>strlen($line)-strlen($last[2]),'amountEnd'=>strlen($line),'amountText'=>$last[2]]];
        }
        if (!$matches) throw new QuickParseException('新解析器已阻止入单：未找到完整的选择内容和金额');
        $groups=[]; $consumed=0;
        foreach ($matches as $match) {
            if ($match[0][1]!==$consumed) throw new QuickParseException('原文存在未识别的片段，请核对后重试');
            $consumed=$match[0][1]+strlen($match[0][0]);
            $amount=($match[3][0]??'')!==''?$match[3]:$match[4];
            $groups[]=['start'=>$match[0][1],'end'=>$consumed,'selectionText'=>$match[1][0],
                'marker'=>$match[2][0]??'','markerStart'=>$match[2][1]??0,'cents'=>self::amount($amount[0]),
                'amountStart'=>$amount[1],'amountEnd'=>$amount[1]+strlen($amount[0]),'amountText'=>$amount[0]];
        }
        if (preg_replace('/^[ \t,，]+|[ \t,，]+$/u','',substr($line,$consumed))!=='') throw new QuickParseException('原文末尾存在未识别的片段');
        return $groups;
    }

    /** A property followed by an integer is a package price, including adjacent groups. */
    private static function propertyPrices(string $line,bool $explicitPlay,array $lookup,array $blocked,string $play='特码'):?array
    {
        $groups=[];$at=0;
        while($at<strlen($line)){
            $property=QuickPropertySelection::parse(substr($line,$at),$lookup,$blocked,true);
            if(!$property)break;
            $after=$at+$property['consumed'];
            // An unmarked dot is a source-observed separator, not a decimal price.
            $integer='[0-9零〇一二两三四五六七八九十百千万壹贰叁肆伍陆柒捌玖拾佰仟]+';
            if(!preg_match('/\G[ \t]*('.$integer.')(?:[ \t]*(?:元|块))?/u',$line,$m,PREG_OFFSET_CAPTURE,$after))break;
            $price=$m[1];$end=$after+strlen($m[0][0]);
            // In PING_MA, a following binder makes the digits a concrete selector.
            if($play==='平码'&&preg_match('/^[ \t]*(?:'.self::EACH_MARKER.'|包|共)/u',substr($line,$end)))return null;
            $groups[]=['start'=>$at,'end'=>$end,'selectionText'=>substr($line,$at,$price[1]-$at),'marker'=>'',
                'cents'=>self::amount($price[0]),'amountStart'=>$price[1],'amountEnd'=>$price[1]+strlen($price[0]),'amountText'=>$price[0],'bareProperty'=>true];
            $at=$end;
        }
        if(!$groups)return null;
        if(trim(substr($line,$at))==='')return $groups;
        $tail=substr($line,$at);$diagnostic=null;
        if(preg_match('/^[ \t]*('.self::EACH_MARKER.')[ \t]*([0-9]+)$/u',$tail,$m,PREG_OFFSET_CAPTURE)){
            $diagnostic=['start'=>$at,'end'=>strlen($line),'warningType'=>'EXECUTABLE_REVIEW',
                'message'=>'此原文范围尚未形成独立完整明细；只保留其他已独立确认条目的玩法、选择和金额，不猜补本范围',
                'tokens'=>[['AMOUNT_BINDER',$at+$m[1][1],$at+$m[1][1]+strlen($m[1][0]),$m[1][0]],['NUMBER',$at+$m[2][1],$at+$m[2][1]+strlen($m[2][0]),$m[2][0]]],'statedAmount'=>0];
        }elseif(preg_match('/^\.([0-9]+)$/D',$tail,$m,PREG_OFFSET_CAPTURE)){
            $diagnostic=['start'=>$at+1,'end'=>strlen($line),'warningType'=>'AMBIGUOUS_PLAY_OVERLAP',
                'message'=>'尾部选择内容尚未确定价格；完整原文留待核，不借前段价格或猜补金额',
                'tokens'=>[['SEPARATOR',$at,$at+1,'.'],['NUMBER',$at+1,strlen($line),$m[1][0]]],'statedAmount'=>null];
        }
        if($diagnostic){$groups[]=['invalidBareTail'=>$diagnostic];return $groups;}
        // Reuse the normal explicit-price parser for the remainder, preserving offsets.
        foreach(self::amountGroups($tail,$explicitPlay) as $group){
            foreach(['start','end','amountStart','amountEnd','markerStart'] as $key)if(isset($group[$key]))$group[$key]+=$at;
            $groups[]=$group;
        }
        return $groups;
    }

    public static function parse(array $state, array $person, array $input, bool $partial = false, int $maxRawLength = 20000): array
    {
        $raw = $input['rawText'] ?? null;
        if(!in_array($maxRawLength,[20000,60000],true))throw new \InvalidArgumentException('内部解析长度上限无效');
        if (!is_string($raw) || trim($raw) === '' || mb_strlen($raw) > $maxRawLength) throw new QuickParseException('请填写不超过 '.$maxRawLength.' 字的原文');
        if(isset($input['autoRegionDetect'])&&!is_bool($input['autoRegionDetect']))throw new QuickParseException('地区识别开关必须为布尔值');
        $normalized = QuickEntrySyntax::displayText(trim(str_replace(["\r\n", "\r"], "\n", $raw)));
        $runtime=ParserRuleRuntime::prepare($state,$person,$raw);$document=$runtime['document'];$text=$document->text();
        $state=ParserRuleConfig::withSnapshot($state,$runtime['snapshot']);
        if($runtime['rejected']&&!$partial)throw new QuickParseException('原文命中拒绝词，整单不可执行','QUICK_RULE_REJECTED',422);
        if($runtime['review']&&!$partial)throw new QuickParseException('原文命中复核提示词，请人工复核后修改原文','QUICK_RULE_REVIEW_REQUIRED',409);
        $analysis=['normalizedText'=>$text,'normalizationEdits'=>$document->edits(),'ruleHits'=>$runtime['hits'],
            'parserIdentity'=>$runtime['identity'],'unresolvedBlocks'=>[],'reviewHits'=>$runtime['review']];
        if($runtime['rejected']){
            $analysis['unresolvedBlocks'][]=['blockOrder'=>1,'sourceSpan'=>['start'=>0,'end'=>MappedText::units($raw),'text'=>$raw],
                'reason'=>'RULE_REJECTED','message'=>'原文命中拒绝词，整单不计算金额','errorCode'=>'QUICK_RULE_REJECTED','errorStatus'=>422,'knownTotal'=>0,'statedAmount'=>0,'region'=>'DEFAULT'];
            return ['preview'=>null,'groups'=>[],'segments'=>[],'analysis'=>$analysis];
        }
        $entryNotes=QuickEntryNotes::positions($document,$runtime['entryNotes']);
        $entryPlan=QuickEntrySyntax::plan(QuickEntryNotes::parserText($text,$entryNotes),$document);
        $declaredPlan=QuickDeclaredTotals::plan($entryPlan['text']);
        $market = self::market($input['fallbackLotteryCode'] ?? 'MACAU');
        $fallbackPlayCode=$input['fallbackPlayCode']??'TE_MA';
        if(!is_string($fallbackPlayCode))throw new QuickParseException('默认玩法无效','PLAY_INVALID',422);
        try{$play=PlayRules::name($fallbackPlayCode);}
        catch(\InvalidArgumentException){throw new QuickParseException('默认玩法无效','PLAY_INVALID',422);}
        $fallbackPlay=($input['requireExplicitPlay']??false)?null:$play;
        $hasExplicitPlay = false; $segments = []; $groups = []; $allItems = []; $booking = []; $region='DEFAULT';
        $sharedPlaySpan=null;$sharedPlayStart=null;$sharedZodiacCount=null;$playTitlePending=false;$regionTitlePending=null;$headerTokens=[];$inheritedPlayFirst=false;
        $compoundState=null;$compoundHeaderPending=false;$lastPlaySpan=null;$conditionalAlias=null;$conditionalSpan=null;
        $headerTokens=$entryPlan['tokens'];
        foreach (QuickHeaderPlan::lines($declaredPlan['text'],$fallbackPlay) as $planned) {
            $line=$planned['text'];$lineOffset=$planned['start'];$lineSourceStart=QuickEntryNotes::lineStart($planned,$entryNotes);
            $lineOriginal = $line;$lineEnd=$lineOffset+strlen($line);$selectionOffset=$lineOffset;$playSpan=null;$explicitRegion=false;$prefixTokens=[];
            unset($analysis['compoundInvalidAmount']);
            $saved=[$segments,$groups,$allItems,$booking];$boundary=false;
            try {
            if($onlyCompound=QuickCompoundSyntax::header($line)){
                $marker=['start'=>$lineOffset+$onlyCompound['start'],'end'=>$lineOffset+$onlyCompound['end']];
                $headerTokens[]=self::syntaxToken($document,'POOL_MARKER',$marker['start'],$marker['end'],'复式');
                $compoundState=$marker+['id'=>$marker['start'],'postfix'=>false,'sourceStart'=>$segments?max(0,$planned['rawStart']-1):$lineSourceStart,'playSpan'=>$lastPlaySpan,'standalone'=>true];
                $compoundHeaderPending=true;continue;
            }
            $incomingCompound=self::takeCompoundPrefix($line,$selectionOffset,$document,$prefixTokens);
            if($planned['backfillPlay']){
                $title=$planned['backfillPlay'];$play=$title['play']['play'];$hasExplicitPlay=true;
                $sharedPlaySpan=$document->span($title['playStart'],$title['playEnd']);$sharedZodiacCount=$title['play']['zodiacCount'];
                $conditionalAlias=$title['play']['conditionalAlias']??null;$conditionalSpan=$sharedPlaySpan;
            }
            if (preg_match('/^(澳门|香港)\s*/u', $line, $match)) { $explicitRegion=true;$market = $match[1] === '香港' ? 'HONGKONG' : 'MACAU';$region=self::externalMarket($market);$prefixTokens[]=self::syntaxToken($document,'REGION',$selectionOffset,$selectionOffset+strlen($match[1]),$match[1]); $line = substr($line, strlen($match[0]));$selectionOffset+=strlen($match[0]); }
            $incomingCompound=self::takeCompoundPrefix($line,$selectionOffset,$document,$prefixTokens)??$incomingCompound;
            $prefix=$planned['play'];
            if(!$prefix && preg_match('/^(连码|不中|生肖连|尾数连)/u',$line,$category)){
                $hint=['连码'=>'三中三、三中二、二全中、特串或二中特','不中'=>'四不中至十五不中',
                    '生肖连'=>'二肖连至五肖连','尾数连'=>'二尾连至五尾连'][$category[1]];
                throw new QuickParseException('玩法“'.$category[1].'”缺少具体子玩法，请注明或选择'.$hint,'PLAY_SUBTYPE_REQUIRED',422);
            }
            $zodiacCount=$prefix?$prefix['zodiacCount']:($sharedPlaySpan?$sharedZodiacCount:null);
            if ($prefix) { $play=$prefix['play']; $hasExplicitPlay=true;$playSpan=$document->span($selectionOffset,$selectionOffset+strlen(rtrim(substr($line,0,$prefix['bytes']))));$prefixTokens[]=self::syntaxToken($document,'PLAY',$selectionOffset,$selectionOffset+strlen(rtrim(substr($line,0,$prefix['bytes']))),$play); $line=substr($line,$prefix['bytes']);$selectionOffset+=$prefix['bytes'];
                $conditionalAlias=$prefix['conditionalAlias']??null;$conditionalSpan=$conditionalAlias?$playSpan:null;
                if(!$incomingCompound&&!$compoundHeaderPending)$compoundState=null;
                $lastPlaySpan=$playSpan;
                if($compoundState&&$compoundHeaderPending)$compoundState['playSpan']=$playSpan;
                if($planned['header']){$sharedPlaySpan=$playSpan;$sharedPlayStart=$lineOffset;$sharedZodiacCount=$zodiacCount;$playTitlePending=true;}
                else{$sharedPlaySpan=null;$sharedPlayStart=null;$sharedZodiacCount=null;$playTitlePending=false;$inheritedPlayFirst=false;}
            }
            $incomingCompound=self::takeCompoundPrefix($line,$selectionOffset,$document,$prefixTokens)??$incomingCompound;
            $latePrefixCompound=$incomingCompound!==null&&!$prefix&&$hasExplicitPlay&&count($segments)>0&&!$compoundHeaderPending;
            if($incomingCompound&&!$latePrefixCompound)$compoundState=$incomingCompound+['id'=>$incomingCompound['start'],'postfix'=>false,'sourceStart'=>$lineOffset,'playSpan'=>$playSpan??$lastPlaySpan,'standalone'=>false];
            if($planned['header']){
                $headerTokens=array_merge($headerTokens,$prefixTokens);
                if($explicitRegion)$regionTitlePending=$planned['scope']['titleCount']>1?['market'=>'*','start'=>$planned['scope']['title']['start']]:$planned['region'];
                continue;
            }
            $boundary=!$prefix&&!$explicitRegion&&!preg_match('/[\d鼠牛虎兔龙蛇马羊猴鸡狗猪尾各元块]|红波|蓝波|绿波|大单|小单|大双|小双/u',$line);
            $regionPlans=$planned['scope']?array_values($planned['scope']['regions']):[['market'=>$market]];
            foreach($regionPlans as $regionPlan){
            $market=$regionPlan['market'];if($planned['scope'])$region=self::externalMarket($market);
            $issue = IssueCatalog::current($state,$market);
            $booking[self::externalMarket($market)] = $issue['issueNumber'];
            $propertySnapshot=ParserRuleRuntime::forYear($state,ParserRuleConfig::published($state),(int)substr($issue['issueNumber'],0,4));
            $marketState=ParserRuleConfig::withSnapshot($state,$propertySnapshot);$propertyLookup=ParserRuleRuntime::numberSets($propertySnapshot);
            $blockedProperties=QuickPropertySelection::blocked($propertySnapshot,$propertyLookup);
            $amountGroups=self::amountGroups($line,$hasExplicitPlay,$play,$propertyLookup,$blockedProperties);$pingmaZodiacLine=false;
            foreach($amountGroups as $groupIndex=>$amountGroup) {
                if(isset($amountGroup['invalidBareTail'])){
                    $tail=$amountGroup['invalidBareTail'];
                    if(!$partial)throw new QuickParseException($tail['message']);
                    $span=$document->span($selectionOffset+$tail['start'],$selectionOffset+$tail['end']);
                    $analysis['unresolvedBlocks'][]=['blockOrder'=>count($segments)+count($analysis['unresolvedBlocks'])+1,'sourceSpan'=>$span,
                        'reason'=>'INVALID_SELECTION_GROUP','message'=>$tail['message'],'warningType'=>$tail['warningType'],'amountScope'=>'PACKAGE_TOTAL',
                        'knownTotal'=>0,'statedAmount'=>$tail['statedAmount'],'region'=>$region,'headerReview'=>false];
                    foreach($tail['tokens'] as [$type,$start,$end,$value])$headerTokens[]=self::syntaxToken($document,$type,$selectionOffset+$start,$selectionOffset+$end,$value);
                    continue;
                }
                // trim() treats a multibyte comma as a byte mask and can cut a fullwidth digit.
                $selectionText=preg_replace('/^[ \t,，]+|[ \t,，]+$/u','',$amountGroup['selectionText']);
                preg_match('/^[ \t,，]*/u',$amountGroup['selectionText'],$leading);
                $valueOffset=$selectionOffset+$amountGroup['start']+strlen($leading[0]);$selectorTokens=[];
                // 包龙各数5 selects 龙 as 特码; 龙包5 is still a package total.
                $packedZodiac=$zodiacCount===null&&in_array($amountGroup['marker'],QuickPropertySelection::PER_NUMBER,true)
                    &&preg_match('/^'.self::PACKED_ZODIAC.'$/uD',$selectionText);
                // Observed source rule: a later implicit 各肖 group after 平特肖 becomes a 特码 package.
                $groupPlay=$groupIndex>0 && ($play==='平特肖'&&$amountGroup['marker']==='各肖'||$play==='平码'&&$pingmaZodiacLine)?'特码':$play;
                if($packedZodiac&&$play==='平特肖'&&($groupIndex>0||!$prefix))$groupPlay='特码';
                $conditionalRoute=$conditionalAlias?QuickConditionalCombination::route($conditionalAlias,$amountGroup['selectionText']):null;
                if($conditionalRoute)$groupPlay=$conditionalRoute['play'];
                // Keep a postfix play local: it neither overrides an explicit title nor opens a pool for later lines.
                $zodiacPostfix=count($amountGroups)===1&&!$prefix&&!$sharedPlaySpan&&!$conditionalAlias&&!$compoundState
                    ?QuickCompoundSyntax::zodiacPostfix($selectionText,$amountGroup['marker']):null;
                if($zodiacPostfix){$groupPlay=$zodiacPostfix['play'];$selectionText=$zodiacPostfix['selection'];}
                if(!$hasExplicitPlay && !$zodiacPostfix && $fallbackPlay===null){
                    throw new QuickParseException('原文未注明玩法，请选择本次玩法后重新预览','PLAY_REQUIRED',422);
                }
                $pingmaAlias=$groupPlay==='平码'&&(bool)preg_match('/[鼠牛虎兔龙蛇马羊猴鸡狗猪]/u',$amountGroup['selectionText']);
                $aliasOffset=0;
                if($pingmaAlias){
                    $aliasText=trim($amountGroup['selectionText']);
                    if(str_starts_with($aliasText,'生肖')){
                        if(!$partial)throw new QuickParseException('原文有未识别片段“生肖”，请先核对');
                        $aliasOffset=strlen('生肖');
                        $unknownAt=$selectionOffset+$amountGroup['start']+strlen($amountGroup['selectionText'])-strlen(ltrim($amountGroup['selectionText']));$unknown=$document->span($unknownAt,$unknownAt+$aliasOffset);
                        $analysis['unresolvedBlocks'][]=['blockOrder'=>count($segments)+1,'sourceSpan'=>$unknown,'reason'=>'UNCLASSIFIED_BOUNDARY_TEXT','message'=>'仅按已独立确认的明细计价；未识别或不完整片段保留原文，整单黄色待核，不猜补金额','amountScope'=>'PACKAGE_TOTAL','statedAmount'=>0,'knownTotal'=>0,'region'=>$region,'headerReview'=>false];
                        $analysis['selectorWarnings'][]=['type'=>'UNKNOWN_CONTENT','message'=>'无法识别内容：生肖','sourceSpan'=>$unknown];
                    }
                    if(!preg_match('/^(?:生肖)?[鼠牛虎兔龙蛇马羊猴鸡狗猪 \t,，]+$/u',$aliasText))throw new QuickParseException('生肖、号码或尾数不能混合为平码生肖选择组');
                    $groupPlay='平特肖';$pingmaZodiacLine=true;
                }
                $rule=PlayRules::definitions()[$groupPlay]; $code=PlayRules::codes()[$groupPlay];
                $context=PlayConfig::context($person,$code);
                $context['zodiacConfig']=ParserRuleRuntime::zodiac($marketState,$issue['issueNumber']);
                $context['parserIdentity']=$runtime['identity'];
                $context['parserAnnualReference']=['year'=>$propertySnapshot['lotteryYear'],'hash'=>ParserRuleConfig::hash($propertySnapshot)];
                if($rule['size']===1 && ($amountGroup['marker']==='各组' || ($amountGroup['marker']==='每组' && !$hasExplicitPlay))){
                    throw new QuickParseException('每组计价需要指定组合玩法，请核对具体子玩法','PLAY_SUBTYPE_REQUIRED',422);
                }
                if (!$context['allowed']) throw new QuickParseException('当前业务员不允许录入'.$groupPlay,'PLAY_DISABLED',409);
                if ($amountGroup['marker']==='各号' && ($rule['kind']!=='号码' || $rule['size']!==1 || $zodiacCount>1)
                    || $amountGroup['marker']==='各尾' && $rule['kind']!=='尾数'
                    || $amountGroup['marker']==='各肖' && $rule['kind']!=='生肖' && $groupPlay!=='特码') {
                    throw new QuickParseException('此计价范围与玩法的组合尚未验证');
                }
                $lineItems=[]; $sourceNumbers=[]; $zodiacExpansion=[]; $bankerSelectorCount=null;$propertySelection=null;$propertyScope=null;$propertyExpansion=[];
                $packedToken=null;
                if($packedZodiac&&$groupPlay==='特码'&&!isset($propertyLookup[$selectionText])&&!in_array($selectionText,$blockedProperties,true)){
                    $packedToken=self::syntaxToken($document,'PLAY',$valueOffset,$valueOffset+strlen('包'),'特码');
                    $aliasOffset=strlen($selectionText)-strlen(ltrim(substr($selectionText,strlen('包'))));
                }
                if($aliasOffset){$selectionText=substr($selectionText,$aliasOffset);$valueOffset+=$aliasOffset;}
                $cents=$amountGroup['cents']; $selectionAmounts=[];
                $packageTotal=in_array($amountGroup['marker'],['包','共'],true)||$amountGroup['marker']===''&&($groupPlay==='特码'||!$pingmaAlias&&((bool)preg_match('/\p{Han}/u',$amountGroup['amountText'])||!empty($amountGroup['bareProperty'])));
                $poolSyntax=QuickCompoundSyntax::selection($selectionText);$lateCompound=$latePrefixCompound;$groupPoolTokens=[];$unknownCompoundLabel=false;
                if($zodiacPostfix){
                    $groupPoolTokens[]=self::syntaxToken($document,'POOL_MARKER',$valueOffset+$zodiacPostfix['poolStart'],$valueOffset+$zodiacPostfix['poolEnd'],'复式');
                    $groupPoolTokens[]=self::syntaxToken($document,'PLAY',$valueOffset+$zodiacPostfix['playStart'],$valueOffset+$zodiacPostfix['playEnd'],$groupPlay);
                }
                if($latePrefixCompound&&!$partial)throw new QuickParseException('新解析器已阻止入单：金额块之间的复式声明位置无效');
                if($poolSyntax['markers']){
                    $unknownCompoundLabel=(bool)preg_match('/\p{Han}/u',substr($selectionText,0,$poolSyntax['markers'][0]['start']));
                    $lateCompound=$lateCompound||$groupIndex>0;
                    if($lateCompound&&!$partial)throw new QuickParseException('新解析器已阻止入单：金额块之间的复式声明位置无效');
                    if($unknownCompoundLabel&&!$partial)throw new QuickParseException('新解析器已阻止入单：无法识别复式声明前的文字');
                    foreach($poolSyntax['markers'] as $marker){
                        $absolute=['start'=>$valueOffset+$marker['start'],'end'=>$valueOffset+$marker['end']];
                        $groupPoolTokens[]=self::syntaxToken($document,$lateCompound?'UNKNOWN':'POOL_MARKER',$absolute['start'],$absolute['end'],$lateCompound?'INVALID_COMBINATION_SIZE_LIST':'复式');
                        if(!$lateCompound&&!$unknownCompoundLabel)$compoundState=$absolute+['id'=>$absolute['start'],'postfix'=>true,'sourceStart'=>$lineOffset,'playSpan'=>$playSpan??$lastPlaySpan,'standalone'=>false];
                    }
                    $selectionText=$poolSyntax['text'];
                }
                if($unknownCompoundLabel){$analysis['compoundHardUnsupported']=true;$analysis['compoundUnknown']=2;}
                $declaredCompound=($compoundState!==null||$zodiacPostfix!==null)&&!$lateCompound;
                if($declaredCompound&&$rule['size']===1){$analysis['compoundInvalidUnknown']=1;$analysis['compoundInvalidAmount']=$cents/100;throw new QuickParseException('选择组不满足玩法约束：当前玩法不支持复式池');}
                $zodiacPackage=!$packageTotal && $groupPlay==='特码' && ($amountGroup['marker']==='各肖' || ($zodiacCount!==null && $zodiacCount>1));
                $packageZodiacs=$packageTotal&&$groupPlay==='特码'&&preg_match('/^[鼠牛虎兔龙蛇马羊猴鸡狗猪 \t,，]+$/u',$selectionText);
                $numericPool=$rule['kind']==='号码'&&$rule['size']>1&&(bool)preg_match('/[鼠牛虎兔龙蛇马羊猴鸡狗猪]/u',$selectionText);
                $conditionalTail=($conditionalRoute['shape']??null)==='TAIL';
                if($rule['kind']==='号码'&&$groupPlay!=='特码'&&!str_contains($selectionText,'拖')&&!$numericPool&&!$conditionalTail&&!($groupPlay==='平码'&&str_contains($selectionText,'尾'))){
                    $otherProperties=QuickPropertySelection::parse($selectionText,$propertyLookup);
                    if($otherProperties&&($rule['size']>1||array_filter($otherProperties['atoms'],fn($a)=>in_array($a['field'],['wave','numberSet'],true))))throw new QuickParseException('当前玩法只接受已验证的具体号码、生肖或尾数选择，不能直接使用波色或命名属性');
                }
                if($groupPlay==='特码'&&$zodiacCount===null&&!$zodiacPackage&&!$packageZodiacs&&!str_contains($selectionText,'拖')){
                    $propertySelection=QuickPropertySelection::parse($selectionText,$propertyLookup,$blockedProperties,marker:$amountGroup['marker']);
                }
                if($propertySelection){
                    $propertyScope=QuickPropertySelection::scope($propertySelection,$amountGroup['marker'],$packageTotal);$selectorTokens=$propertySelection['tokens'];$selections=[];$values=[];$heads=[];
                    $perSet=in_array($propertyScope,['EACH_NUMBER_SET','EACH_TAIL','EACH_ZODIAC'],true);
                    foreach($propertySelection['sets'] as $set){
                        if(!$set)throw new QuickParseException('属性映射没有有效号码');
                        if(count($allItems)+count($selections)+count($set)>5000)throw new QuickParseException('一次原文最多生成 5000 注');
                        $unit=$perSet?intdiv($cents,count($set)):$cents;$remainder=$perSet?$cents%count($set):0;
                        if($unit<1)throw new QuickParseException('属性分摊金额不足，每条投注须至少0.01元');
                        $amounts=[];foreach($set as $i=>$n){$selections[]=[$n];$values[]=$n;$amounts[]=$unit+($i<$remainder?1:0);}
                        $selectionAmounts=array_merge($selectionAmounts,$amounts);$propertyExpansion[]=['numbers'=>$set,'amounts'=>$amounts];
                    }
                    $sourceNumbers=$values;
                }elseif ($zodiacCount!==null || $zodiacPackage || $packageZodiacs) {
                    $selection=self::selectionDetails($selectionText,'生肖',$issue['issueNumber'],$marketState);$zodiacs=$selection['values'];$selectorTokens=$selection['tokens'];
                    if ($zodiacCount!==null && count($zodiacs)!==$zodiacCount) throw new QuickParseException('生肖数量与数量标记不一致');
                    $selections=[];
                    foreach ($zodiacs as $zodiac) {
                        $numbers=self::values($zodiac,'号码',$issue['issueNumber'],$marketState);
                        $unit=$zodiacPackage?intdiv($cents,count($numbers)):$cents;
                        $remainder=$zodiacPackage?$cents%count($numbers):0;
                        if ($unit<1) throw new QuickParseException('生肖包额不足，分摊后每个号码须至少0.01元');
                        $amounts=[];
                        foreach ($numbers as $i=>$number) {
                            $selections[]=[$number]; $amounts[]=$unit+($i<$remainder?1:0);
                        }
                        $selectionAmounts=array_merge($selectionAmounts,$amounts);
                        $sourceNumbers=array_merge($sourceNumbers,$numbers);
                        $zodiacExpansion[]=['zodiac'=>$zodiac,'numbers'=>$numbers,'amounts'=>$amounts];
                    }
                } else {
                    $parts=preg_split('/拖/u',$selectionText,-1,PREG_SPLIT_OFFSET_CAPTURE);
                    if(count($parts)>2)throw new QuickParseException('胆码与拖码格式无效');
                    $numberPoolParser=fn($part)=>$numericPool||$conditionalTail?QuickConditionalCombination::numbers($part,$propertyLookup,!$conditionalTail||$declaredCompound):self::selectionDetails($part,$rule['kind'],$issue['issueNumber'],$marketState,!$declaredCompound);
                    $headData=count($parts)===2?$numberPoolParser($parts[0][0]):['values'=>[],'tokens'=>[]];$heads=$headData['values'];
                    if(count($parts)===2)$bankerSelectorCount=count($headData['tokens']);
                    $tailPart=end($parts);$tailData=$groupPlay==='平码'&&str_contains($tailPart[0],'尾')?QuickPingmaSelection::parse($tailPart[0],$propertyLookup):$numberPoolParser($tailPart[0]);$values=$tailData['values'];
                    $selectorTokens=$headData['tokens'];foreach($tailData['tokens'] as $token){$token['start']+=$tailPart[1];$token['end']+=$tailPart[1];if(isset($token['compact'])){$token['compact']['start']+=$tailPart[1];$token['compact']['end']+=$tailPart[1];}$selectorTokens[]=$token;}
                    if($rule['size']===1) {
                        if($heads)throw new QuickParseException('该玩法不支持拖头');
                        $selections=array_map(fn($value)=>[$value],$values);
                    } else {
                        if(count($parts)===1&&($declaredCompound||count($values)>$rule['size']))$values=array_values(array_unique($values,SORT_REGULAR));
                        if(count(array_unique(array_merge($heads,$values)))!==count($heads)+count($values))throw new QuickParseException('组合选号不能重复');
                        if(count($parts)===2&&(!$heads||count($heads)>=$rule['size']))throw new QuickParseException('胆码数量无效');
                        $k=$rule['size']-count($heads);$count=PlayRules::choose(count($values),$k);
                        if($count<1||$count>5000)throw new QuickParseException('选择组不满足玩法约束或组合超过 5000 注');
                        $selections=array_map(fn($tail)=>array_merge($heads,$tail),self::combinations($values,$k));
                    }
                    if($rule['kind']==='号码')$sourceNumbers=array_merge($sourceNumbers,...($heads?$selections:[$values]));
                }
                if($lateCompound&&($compoundState!==null||count($selectorTokens)<=$rule['size'])){
                    $rejectedStart=$selectionOffset+$amountGroup['start'];
                    if($latePrefixCompound)$rejectedStart=max(0,$planned['rawStart']-1);
                    $rejectedSource=$document->provenance($rejectedStart,$selectionOffset+$amountGroup['end']);
                    $analysis['unresolvedBlocks'][]=['blockOrder'=>count($segments)+1,'sourceSpan'=>$rejectedSource['sourceSpan'],'reason'=>'INVALID_SELECTION_GROUP','message'=>'金额块之间的复式声明位置无效，请在玩法后明确声明','knownTotal'=>0,'statedAmount'=>$cents/100,'region'=>$region];
                    continue;
                }
                $packageUnsupported=$packageTotal&&$rule['size']>1&&$bankerSelectorCount===null&&!$declaredCompound&&count($values)>$rule['size'];
                if($packageUnsupported&&!$partial)throw new QuickParseException('包总额组合须明确声明复式，不能自动展开');
                if($packageTotal){
                    $unit=intdiv($cents,count($selections));$remainder=$cents%count($selections);
                    if($unit<1)throw new QuickParseException('包总额不足，分摊后每个条目须至少0.01元');
                    $selectionAmounts=array_map(fn($i)=>$unit+($i<$remainder?1:0),array_keys($selections));
                    $zodiacExpansion=[];
                    if($rule['kind']==='号码'&&$rule['size']>1)$sourceNumbers=array_merge(...$selections);
                }
                foreach($selections as $selectionIndex=>$selection) {
                    $itemCents=$selectionAmounts[$selectionIndex]??$cents;
                    $yearZodiac=$context['zodiacConfig']['yearZodiac'];
                    $variant=($rule['kind']==='生肖'&&in_array($yearZodiac,$selection,true)||$rule['kind']==='尾数'&&in_array(0,$selection,true))?'B':'A';
                    $odds=$variant==='B'?$context['oddsB']:$context['oddsA'];
                    $rebate=$context['rebateEnabled']?($variant==='B'?($context['rebateRateB']??$context['rebateRate']):$context['rebateRate']):0;
                    if($odds===null)throw new QuickParseException('当前玩法赔率尚未配置','PLAY_CONFIG_MISSING',409);
                    $item=['selection'=>$selection,'amount'=>number_format($itemCents/100,2,'.',''),'cents'=>$itemCents,'odds'=>$odds,'rebateRate'=>$rebate??0,
                        'rebateAmount'=>round($itemCents*($rebate??0)/10000,2),'variantCode'=>$variant,
                        'label'=>implode(',',array_map(fn($v)=>$rule['kind']==='号码'?str_pad((string)$v,2,'0',STR_PAD_LEFT):($rule['kind']==='尾数'?$v.'尾':$v),$selection))];
                    if($rule['size']===1)$item['number']=$selection[0];
                    $lineItems[]=$item;
                }
                if(count($allItems)+count($lineItems)>5000)throw new QuickParseException('一次原文最多生成 5000 注');
                $groupKey=$market.':'.$code;
                if(!isset($groups[$groupKey]))$groups[$groupKey]=['lotteryCode'=>$market,'issueNumber'=>$issue['issueNumber'],'playCode'=>$code,'playName'=>$groupPlay,'items'=>[],'configSnapshot'=>$context];
                $groups[$groupKey]['items']=array_merge($groups[$groupKey]['items'],$lineItems);
                $segments[]=['index'=>count($segments),'rawText'=>$lineOriginal,'playCode'=>$code,'playName'=>$groupPlay,'lotteryCode'=>self::externalMarket($market),'issueNumber'=>$issue['issueNumber'],'items'=>$lineItems,'numbers'=>$sourceNumbers,
                    'groupStart'=>$amountGroup['start'],'groupEnd'=>$amountGroup['end'],'selectionText'=>$amountGroup['selectionText'],'sourceUnitCents'=>$cents,
                    '_priceExplicit'=>$amountGroup['marker']!==''||(bool)preg_match('/元|块/u',substr($line,$amountGroup['amountEnd'],$amountGroup['end']-$amountGroup['amountEnd'])),
                    'amountScope'=>$propertyScope??($packageTotal?'PACKAGE_TOTAL':($zodiacPackage?'EACH_ZODIAC':($rule['size']>1||$rule['kind']==='尾数'&&$amountGroup['marker']==='每注'?'EACH_COMBINATION':($rule['kind']==='尾数'?'EACH_TAIL':($rule['kind']==='生肖'?'EACH_ZODIAC':'EACH_NUMBER')))))];
                $segmentIndex=array_key_last($segments);$segment=&$segments[$segmentIndex];
                $segment['compoundDeclared']=$declaredCompound;
                if($zodiacPostfix)$segment['commandName']=$groupPlay.' 复式';
                if($conditionalRoute){$segment['conditionalRoute']=$conditionalRoute;$segment['conditionalAlias']=$conditionalAlias;$segment['conditionalSpan']=$conditionalSpan;if($conditionalRoute['review'])$analysis['conditionalReview']=true;}
                if($pingmaAlias){$segment['tracePlay']='PING_MA_XIAO';$segment['tracePlayName']='平码生肖';$segment['commandName']='平码生肖';$segment['amountScope']=$packageTotal?'PACKAGE_TOTAL':($amountGroup['marker']==='各肖'||$amountGroup['marker']==='各'&&count($selectorTokens)>1?'EACH_ZODIAC':'EACH_NUMBER');}
                if($groupPlay==='平码'&&str_contains($selectionText,'尾'))$segment['propertySelection']=true;
                $segment['compoundPool']=$rule['size']>1&&$bankerSelectorCount===null&&($declaredCompound||count($selectorTokens)>$rule['size']||$numericPool&&count($values)>$rule['size']);
                if($packageUnsupported){$segment['packageUnsupported']=true;$segment['items']=[];$analysis['packageHardUnsupported']=true;}
                if($lateCompound){$segment['compoundUnsupported']=true;$segment['items']=[];$analysis['compoundHardUnsupported']=true;}
                if($bankerSelectorCount!==null)$segment['bankerSelectorCount']=$bankerSelectorCount;
                if ($zodiacExpansion) $segment['zodiacExpansion']=$zodiacExpansion;
                if($propertySelection){$segment['propertySelection']=true;if(in_array($propertyScope,['EACH_NUMBER_SET','EACH_TAIL','EACH_ZODIAC'],true))$segment['propertyExpansion']=$propertyExpansion;}
                $partStart=$selectionOffset+$amountGroup['start'];$partEnd=$selectionOffset+$amountGroup['end'];
                $segment['_declaredBodyStart']=$groupIndex===0?$lineOffset:$partStart;$segment['_declaredBodyEnd']=$partEnd;
                $sourceStart=$groupIndex===0?$lineSourceStart:$partStart;
                if($groupIndex===0&&$playTitlePending&&$sharedPlayStart!==null)$sourceStart=min($sourceStart,$sharedPlayStart);
                elseif($groupIndex===0&&$sharedPlaySpan&&!$prefix&&!$explicitRegion&&!$planned['backfillPlay'])$sourceStart=max(0,$planned['rawStart']-1);
                if($groupIndex===0&&$regionTitlePending&&in_array($regionTitlePending['market'],['*',$market],true))$sourceStart=min($sourceStart,$regionTitlePending['start']);
                if($compoundState&&$groupIndex===0)$sourceStart=min($sourceStart,$compoundState['sourceStart']);
                $sourceEnd=$planned['backfillPlay']?max($partEnd,$planned['backfillPlay']['end']):$partEnd;
                $source=$document->provenance($sourceStart,$sourceEnd);
                $segment['_declaredBodyStart']=$sourceStart;
                $segment['sourceSpan']=$source['sourceSpan'];$segment['sourceSpans']=$source['sourceSpans'];$segment['region']=$region;$segment['regionExplicit']=$explicitRegion||$planned['scope']!==null;
                $evidence=[];
                if($planned['scope']){
                    $scope=$planned['scope'];$title=$scope['title']['region'];
                    if($scope['titleCount']===1)$evidence[]=$document->span($title['start'],$title['end']);
                    foreach($scope['inline'] as $inline)$evidence[]=$document->span($inline['start'],$inline['end']);
                    if($market!==array_key_first($scope['regions'])&&in_array($scope['regions'][$market]['start'],array_column($scope['inline'],'start'),true)){
                        $own=$scope['regions'][$market];array_unshift($evidence,$document->span($own['start'],$own['end']));
                    }
                }
                $compoundRegionEvidence=$evidence;
                if($sharedPlaySpan&&!$playTitlePending&&!$planned['backfillPlay']){
                    if($inheritedPlayFirst)array_unshift($evidence,$sharedPlaySpan);else $evidence[]=$sharedPlaySpan;
                }
                if($groupIndex>0&&$playSpan&&$groupPlay===$play)$evidence[]=$playSpan;
                if($compoundState&&$compoundState['standalone']&&!$prefix&&$compoundState['playSpan']&&!$playTitlePending)$evidence[]=$compoundState['playSpan'];
                $segment['contextEvidence']=$evidence;
                if($conditionalRoute)$segment['contextEvidence']=[];
                if($pingmaAlias)$segment['contextEvidence']=[];
                if($latePrefixCompound){$segment['sourceSpan']=$document->span(max(0,$planned['rawStart']-1),$partEnd);$segment['contextEvidence']=$lastPlaySpan?[$lastPlaySpan]:[];}
                $segment['selectors']=[];$segment['selectorValueCount']=0;$segment['tokens']=array_merge($groupIndex===0?$prefixTokens:[],$groupPoolTokens);
                if($packedToken)$segment['tokens'][]=$packedToken;
                foreach($selectorTokens as $token){
                    if(isset($token['compact'])){$compact=$document->span($valueOffset+$token['compact']['start'],$valueOffset+$token['compact']['end']);$segment['compactWarnings'][$compact['start'].':'.$compact['end']]=$compact;}
                    $provenance=$document->provenance($valueOffset+$token['start'],$valueOffset+$token['end']);
                    $selector=$propertySelection?QuickPropertySelection::selector($token,$document,$valueOffset):[$token['field']=>$token['value'],'source'=>$provenance['sourceSpan']];
                    if($provenance['mappingKind']!=='EXACT')$selector['sourceMapping']=$provenance['mappingKind'];
                    if($provenance['mappingKind']==='DISCONTIGUOUS')$selector['sourceSpans']=$provenance['sourceSpans'];
                    if($token['field']==='property')$selector['numbers']=$token['numbers'];
                    $selector['expandedNumbers']=$token['numbers']??[];
                    $selector['expandedLabel']=$token['literal']??(string)$token['value'];
                    if($propertySelection&&$token['field']==='intersection')$selector['expandedDetails']=array_map(fn($e)=>['number'=>$e['number'],'sourceSelector'=>$e['label'],'source'=>$document->span($valueOffset+$e['sourceAtom']['start'],$valueOffset+$e['sourceAtom']['end']),'evidence'=>array_map(fn($a)=>$document->span($valueOffset+$a['start'],$valueOffset+$a['end']),$e['evidenceAtoms'])],$propertySelection['expanded']);
                    $segment['selectorValueCount']+=count($token['values']??[$token['value']]);$segment['selectors'][]=$selector;
                    foreach($token['atoms']??[$token] as $atom){$tokenType=['number'=>'NUMBER','zodiac'=>'ZODIAC','tail'=>'TAIL','property'=>'NUMBER_PROPERTY','wave'=>'WAVE','numberSet'=>'NUMBER_PROPERTY'][$atom['field']];
                    $segment['tokens'][]=self::syntaxToken($document,$tokenType,$valueOffset+$atom['start'],$valueOffset+$atom['end'],$atom['literal']??(string)$atom['value']);}
                }
                if($amountGroup['marker']!=='')$segment['tokens'][]=self::syntaxToken($document,$packageTotal?($amountGroup['marker']==='包'?'PACKAGE_MARKER':'TOTAL_MARKER'):'AMOUNT_BINDER',$selectionOffset+$amountGroup['markerStart'],$selectionOffset+$amountGroup['markerStart']+strlen($amountGroup['marker']),$amountGroup['marker']==='共'?'TOTAL':$amountGroup['marker']);
                $segment['tokens'][]=self::syntaxToken($document,'AMOUNT',$selectionOffset+$amountGroup['amountStart'],$selectionOffset+$amountGroup['amountEnd'],QuickAmount::normalizedToken($amountGroup['amountText'],$amountGroup['cents']));
                $segment['chineseDecimal']=str_contains($amountGroup['amountText'],'点');
                if($conditionalRoute&&$conditionalRoute['shape']==='TAIL')$segment['contextEvidence']=array_values(array_filter([$compoundState?$document->span($compoundState['start'],$compoundState['end']):null,$conditionalSpan]));
                if($conditionalRoute&&in_array($conditionalAlias,['四全中','五全中'],true))$segment['contextEvidence']=[$conditionalSpan,$segment['selectors'][0]['source'],$segment['selectors'][array_key_last($segment['selectors'])]['source'],$document->span($selectionOffset+$amountGroup['amountStart'],$selectionOffset+$amountGroup['amountEnd']),$document->span($selectionOffset+$amountGroup['markerStart'],$selectionOffset+$amountGroup['markerStart']+strlen($amountGroup['marker']))];
                if($compoundState&&!$lateCompound){
                    $segment['_compound']=$compoundState;$segment['_compoundEnd']=$partEnd;$segment['_compoundSourceStart']=$sourceStart;
                    $segment['_compoundRegionEvidence']=$compoundRegionEvidence;
                    $segment['_compoundAmount']=$document->span($selectionOffset+$amountGroup['amountStart'],$selectionOffset+$amountGroup['amountEnd']);
                    $segment['_compoundBinder']=$amountGroup['marker']===''?null:$document->span($selectionOffset+$amountGroup['markerStart'],$selectionOffset+$amountGroup['markerStart']+strlen($amountGroup['marker']));
                    $segment['_compoundValueStart']=$valueOffset+($selectorTokens[0]['start']??0);
                }
                foreach($document->provenance($partStart,$partEnd)['tags'] as $tag)if(!empty($tag['amountScope'])&&$tag['amountScope']!==$segment['amountScope'])throw new QuickParseException('金额作用域规则与当前玩法不兼容','QUICK_AMOUNT_SCOPE_MISMATCH',422);
                unset($segment);
                $allItems=array_merge($allItems,$lineItems);
            }
            }
            $playTitlePending=false;$regionTitlePending=null;$compoundHeaderPending=false;
            if($pingmaZodiacLine){$play=$fallbackPlay??'特码';$hasExplicitPlay=false;$sharedPlaySpan=null;$sharedPlayStart=null;$sharedZodiacCount=null;}
            } catch(QuickParseException $exception) {
                if(!$partial)throw $exception;
                [$segments,$groups,$allItems,$booking]=$saved;
                $unresolvedStart=$lineOffset;
                if($playTitlePending&&$sharedPlayStart!==null)$unresolvedStart=min($unresolvedStart,$sharedPlayStart);
                if($regionTitlePending)$unresolvedStart=min($unresolvedStart,$regionTitlePending['start']);
                $unresolvedSource=$document->provenance($unresolvedStart,$lineEnd);$annotationBoundary=$boundary&&$unresolvedSource['mappingKind']==='EXACT';
                $analysis['unresolvedBlocks'][]=['blockOrder'=>count($segments)+count($analysis['unresolvedBlocks'])+1,'sourceSpan'=>$unresolvedSource['sourceSpan'],
                    'reason'=>$annotationBoundary?'UNCLASSIFIED_BOUNDARY_TEXT':(str_contains($exception->getMessage(),'选择组不满足')?'INVALID_SELECTION_GROUP':'LOCAL_UNSUPPORTED'),
                    'message'=>$boundary?'独立未识别片段保留原文待核，不改变已有完整条目的玩法、选择与金额':$exception->getMessage(),'errorCode'=>$exception->errorCode,'errorStatus'=>$exception->getCode(),'knownTotal'=>0,'statedAmount'=>$analysis['compoundInvalidAmount']??0,'region'=>$boundary&&!$explicitRegion&&$planned['scope']&&$planned['scope']['title']['start']>$lineOffset?'DEFAULT':$region];
                if($exception->errorCode==='QUICK_CONDITIONAL_REJECTED'){$key=array_key_last($analysis['unresolvedBlocks']);$analysis['unresolvedBlocks'][$key]['sourceSpan']=$conditionalSpan;$analysis['unresolvedBlocks'][$key]['warningType']='EXPLICIT_REJECTION';}
                if($playSpan&&$planned['scope']){$sharedPlaySpan=$playSpan;$sharedPlayStart=null;$sharedZodiacCount=$zodiacCount;$inheritedPlayFirst=true;$headerTokens=array_merge($headerTokens,$prefixTokens);}
                $playTitlePending=false;$regionTitlePending=null;
            }
        }
        QuickCompoundSyntax::finish($segments,$document);
        QuickDeclaredTotals::finish($segments,$analysis,$document,$declaredPlan);
        QuickEntryNotes::leadingSpan($segments,$entryNotes,$document);
        QuickEntrySyntax::leading($segments,$entryPlan['tokens'],$document);
        $analysis['headerTokens']=$headerTokens;
        $analysis['entryNoteWarnings']=QuickEntryNotes::rejections($segments,$analysis['unresolvedBlocks'],$entryNotes);
        if($analysis['entryNoteWarnings']){
            if(!$partial)throw new QuickParseException('新解析器已阻止入单：'.QuickEntryNotes::REJECTION);
            $analysis['entryNoteHardUnsupported']=true;$analysis['unresolvedBlocks']=[];
            return ['preview'=>null,'groups'=>[],'segments'=>$segments,'analysis'=>$analysis];
        }
        $analysis['entryNoteDisplayPreserved']=QuickEntryNotes::displayPreserved($segments,$entryNotes,$document);
        if($analysis['compoundHardUnsupported']??false)return ['preview'=>null,'groups'=>[],'segments'=>$segments,'analysis'=>$analysis];
        if(!$allItems){if($partial)return ['preview'=>null,'groups'=>[],'segments'=>[],'analysis'=>$analysis];throw new QuickParseException('未找到有效下注内容');}
        $first=reset($groups);$context=$first['configSnapshot'];$mixed=count($groups)>1;
        $numeric=PlayRules::definitions()[$first['playName']]['kind']==='号码'&&!$mixed;
        $public=['lotteryCode'=>self::externalMarket($first['lotteryCode']),'issueNumber'=>$first['issueNumber'],
            'playCode'=>$mixed?'MIXED':$first['playCode'],'playName'=>$mixed?'混合玩法':(['二全中'=>'二中二','特串'=>'特碰'][$first['playName']]??$first['playName']),
            'numbers'=>$numeric?array_merge(...array_column($segments,'numbers')):[],
            'combinations'=>$numeric?array_column($allItems,'selection'):[],
            'selections'=>array_column($allItems,'label'),'selectionOdds'=>array_column($allItems,'odds'),
            'selectionRebateRates'=>array_column($allItems,'rebateRate'),'selectionAmounts'=>array_map(fn($item)=>$item['cents']/100,$allItems),
            'betCount'=>count($allItems),'unitAmount'=>$allItems[0]['cents']/100,'totalAmount'=>array_sum(array_column($allItems,'cents'))/100,
            'odds'=>$context['oddsA'],'oddsB'=>$context['oddsB'],'rebateRate'=>$context['rebateEnabled']?$context['rebateRate']:0,
            'rebateAmount'=>round(array_sum(array_column($allItems,'rebateAmount')),2),'shareRate'=>$context['shareRate'],'normalizedText'=>$normalized];
        if(count($booking)>1)$public['bookingIssues']=$booking;
        // Opaque local validation identity; the original algorithm is private and intentionally not guessed.
        $public['parserIdentity']=$runtime['identity'];$public['effectiveNormalizedText']=$text;
        $public['previewCheck']=ParserRuleConfig::digest([self::VERSION,$runtime['identity'],(string)$person['id'],PlayConfig::profile($person)['updatedAt'],array_column(array_values($groups),'configSnapshot'),$public]);
        return ['preview'=>$public,'groups'=>array_values($groups),'segments'=>$segments,'analysis'=>$analysis];
    }

    public static function market(mixed $market): string
    {
        if($market==='HONG_KONG')return 'HONGKONG';
        if(!is_string($market)||!in_array($market,IssueCatalog::MARKETS,true))throw new QuickParseException('彩种无效');
        return $market;
    }
    public static function externalMarket(string $market): string {return $market==='HONGKONG'?'HONG_KONG':$market;}
    public static function selectorNumbers(string $selector, string $issue, array $state=[]): array {return self::values($selector,'号码',$issue,$state);}
    private static function takeCompoundPrefix(string &$line,int &$offset,MappedText $document,array &$tokens): ?array
    {
        $match=QuickCompoundSyntax::leading($line);if(!$match)return null;
        $marker=['start'=>$offset+$match['start'],'end'=>$offset+$match['end']];
        $tokens[]=self::syntaxToken($document,'POOL_MARKER',$marker['start'],$marker['end'],'复式');
        $line=substr($line,$match['bytes']);$offset+=$match['bytes'];return $marker;
    }
    /** Tokens are emitted from the same consumed parser ranges, never from a second lexer. */
    private static function syntaxToken(MappedText $document,string $type,int $start,int $end,string $normalized): array
    {
        $p=$document->provenance($start,$end);
        return ['type'=>$type,'normalizedText'=>$normalized,'sourceSpan'=>$p['sourceSpan'],'sourceSpans'=>$p['sourceSpans'],'sourceMapping'=>$p['mappingKind']];
    }
    private static function amount(string $amount): int
    {
        try{return QuickAmount::cents($amount);}catch(\InvalidArgumentException $e){throw new QuickParseException($e->getMessage());}
    }
    private static function values(string $text,string $kind,string $issue,array $state): array
    {
        return self::selectionDetails($text,$kind,$issue,$state)['values'];
    }
    /** The semantic lexer also emits the tokens used for source explanations. */
    private static function selectionDetails(string $text,string $kind,string $issue,array $state,bool $allowLabel=true): array
    {
        $leading=strlen($text)-strlen(ltrim($text));$text=self::asciiDigits(trim($text));$values=[];$tokens=[];
        ParserRuleRuntime::zodiac($state,$issue);
        $snapshot=ParserRuleRuntime::forYear($state,ParserRuleConfig::published($state),(int)substr($issue,0,4));$lookup=ParserRuleRuntime::numberSets($snapshot);
        if($kind==='生肖'){
            preg_match_all('/[鼠牛虎兔龙蛇马羊猴鸡狗猪]/u',$text,$matches,PREG_OFFSET_CAPTURE);$values=array_column($matches[0],0);
            foreach($matches[0] as [$value,$offset])$tokens[]=['field'=>'zodiac','value'=>$value,'start'=>$leading+$offset,'end'=>$leading+$offset+strlen($value),'numbers'=>$lookup[$value]??[]];
            $rest=preg_replace('/[鼠牛虎兔龙蛇马羊猴鸡狗猪\s,，、]+/u','',$text);
        } elseif($kind==='尾数') {
            preg_match_all('/[0-9]+尾?/u',$text,$matches,PREG_OFFSET_CAPTURE);
            foreach($matches[0] as [$literal,$offset]){$digits=str_replace('尾','',$literal);foreach(str_split($digits) as $i=>$digit){$value=(int)$digit;$values[]=$value;$tokens[]=['field'=>'tail','value'=>$value,'start'=>$leading+$offset+$i,'end'=>$leading+$offset+$i+1+(strlen($digits)===1&&str_ends_with($literal,'尾')?strlen('尾'):0),'numbers'=>array_values(array_filter(range(1,49),fn($number)=>$number%10===$value))];}}
            $rest=preg_replace('/[0-9]+尾?|[\s,，、.\/-]+/u','',$text);
        } else {
            if(isset($lookup[$text])){
                $field=in_array($text,PlayRules::ZODIACS,true)?'zodiac':'property';
                return ['values'=>$lookup[$text],'tokens'=>[['field'=>$field,'value'=>$text,'start'=>$leading,'end'=>$leading+strlen($text),'numbers'=>$lookup[$text],'values'=>$lookup[$text]]]];
            }
            $numeric=QuickNumberSyntax::numbers($text,$leading);$values=$numeric['values'];$tokens=$numeric['tokens'];
            $rest=preg_replace('/\d+|[\s,，、.\/-]+/u','',$text);
            // Source preview accepts an unrecognized text label before an otherwise complete numeric group.
            if($allowLabel&&$rest!==''&&!self::playPrefix($rest)&&!preg_match('/^(?:连码|不中|生肖连|尾数连)/u',$rest)&&preg_match('/^[\p{Han}]+\s+\d/u',$text)&&!preg_match('/[\d.]/u',$rest))$rest='';
            foreach($values as $value)if($value<1||$value>49)throw new QuickParseException('选择组不满足玩法约束');
        }
        if(!$values||$rest!=='')throw new QuickParseException('选择内容、玩法或快捷属性不受支持');
        return ['values'=>$values,'tokens'=>$tokens];
    }
    private static function combinations(array $values,int $k): array
    {
        if($k===0)return [[]];$result=[];
        for($i=0;$i<=count($values)-$k;$i++)foreach(self::combinations(array_slice($values,$i+1),$k-1) as $tail)$result[]=array_merge([$values[$i]],$tail);
        return $result;
    }
}
