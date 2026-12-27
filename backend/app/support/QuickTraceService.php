<?php
namespace app\support;

/** Source-bound explanation of the locally supported grammar. Never writes orders. */
final class QuickTraceService
{
    public const VERSION = 'local-trace-20261228-v21';

    public static function person(array $state, mixed $id): array
    {
        if ($id !== null && !is_string($id) && !is_int($id)) throw new QuickParseException('业务员 ID 格式无效', 'VALIDATION', 422);
        foreach ($state['salespersons'] as $person) {
            if ((string)$person['id'] === (string)($id ?? 'manager') && ($person['status'] ?? '') !== 'DELETED') return $person;
        }
        throw new QuickParseException('业务员不存在', 'SALESPERSON_NOT_FOUND', 404);
    }

    public static function units(string $text): int { return strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2; }
    public static function analyze(array $state, array $person, array $input, int $maxRawLength = 20000): array
    {
        return self::build(ParserRuleRuntime::pin($state),$person,$input,$maxRawLength,true);
    }
    private static function build(array $state,array $person,array $input,int $maxRawLength,bool $search):array
    {
        $raw = $input['rawText'] ?? null;
        if(!in_array($maxRawLength,[20000,60000],true))throw new \InvalidArgumentException('内部解析长度上限无效');
        if (!is_string($raw) || trim($raw) === '' || mb_strlen($raw) > $maxRawLength) throw new QuickParseException('请填写不超过 '.$maxRawLength.' 字的原文', 'VALIDATION', 422);
        $market = QuickParser::market($input['defaultLotteryCode'] ?? 'MACAU');
        $issue = IssueCatalog::current($state, $market)['issueNumber'];
        if (($input['issueNumber'] ?? $issue) !== $issue) throw new QuickParseException('当前期已变化，请刷新后重新试算', 'ISSUE_CHANGED', 409);
        $annotations = $input['annotations'] ?? [];
        if (!is_array($annotations) || !array_is_list($annotations) || count($annotations) > 100) throw new QuickParseException('附言格式无效', 'QUICK_BET_REVIEW_INVALID');
        if(isset($input['fallbackPlayCode'])&&!is_string($input['fallbackPlayCode']))throw new QuickParseException('默认玩法无效','PLAY_INVALID',422);
        $base = self::scan($state, $person, $raw, $market, $maxRawLength, $input['fallbackPlayCode']??'TE_MA');
        $candidateMap = [];
        foreach ($base['unresolvedBlocks'] as $block) if ($block['reason'] === 'UNCLASSIFIED_BOUNDARY_TEXT') {
            $span = $block['sourceSpan']; $candidateMap[$span['start'].':'.$span['end']] = $span;
        }
        $accepted = [];
        foreach ($annotations as $annotation) {
            if (!is_array($annotation) || !is_int($annotation['start'] ?? null) || !is_int($annotation['end'] ?? null) || !is_string($annotation['text'] ?? null)) throw new QuickParseException('附言格式无效', 'QUICK_BET_REVIEW_INVALID');
            $key = $annotation['start'].':'.$annotation['end'];
            if (!isset($candidateMap[$key]) || $candidateMap[$key]['text'] !== $annotation['text'] || isset($accepted[$key])) throw new QuickParseException('附言候选已变化，请重新解析确认', 'QUICK_BET_REVIEW_INVALID');
            $accepted[$key] = $annotation;
        }
        $base['unresolvedBlocks'] = array_values(array_filter($base['unresolvedBlocks'], fn($b)=>!isset($accepted[$b['sourceSpan']['start'].':'.$b['sourceSpan']['end']])));
        $warnings = $base['warnings'];
        foreach ($base['unresolvedBlocks'] as $block) $warnings[] = ['type'=>$block['warningType']??'EXECUTABLE_REVIEW','message'=>$block['message'],'sourceSpan'=>$block['sourceSpan']];
        $count = array_sum(array_column($base['clauses'], 'betCount'));
        $cents = array_sum(array_map(fn($c)=>(int)round($c['totalAmount']*100), $base['clauses']));
        $executable = $count > 0;
        $ambiguous=(bool)array_filter($base['clauses'],fn($clause)=>$clause['status']==='AMBIGUOUS');
        $confirmed=array_filter($base['clauses'],fn($clause)=>$clause['status']==='CONFIRMED');
        $status = $base['unresolvedBlocks'] || $ambiguous ? ($executable ? 'AMBIGUOUS' : 'UNSUPPORTED') : ($executable ? 'CONFIRMED' : 'UNSUPPORTED');
        $declaredMismatch=$base['analysis']['declaredMismatch']??false;
        if($declaredMismatch&&$executable)$status='AMBIGUOUS';
        $hardUnsupported=($base['analysis']['compoundHardUnsupported']??false)||($base['analysis']['packageHardUnsupported']??false);
        if($hardUnsupported){$count=0;$cents=0;$executable=false;$confirmed=[];$status='UNSUPPORTED';$base['commands']=[];}
        // An identified boundary note or invalid selection is an unresolved
        // semantic block, not an unrecognized lexical token in the source DTO.
        $unrecognizedCount=count(array_filter($base['unresolvedBlocks'],fn($block)=>!in_array($block['reason'],['UNCLASSIFIED_BOUNDARY_TEXT','INVALID_SELECTION_GROUP'],true)));
        if(!$count&&!$base['unresolvedBlocks']&&!empty($base['analysis']['headerTokens']))$unrecognizedCount=1;
        if($base['analysis']['compoundInvalidUnknown']??false)$unrecognizedCount+=(int)$base['analysis']['compoundInvalidUnknown'];
        if($hardUnsupported)$unrecognizedCount=$base['analysis']['compoundUnknown']??3;
        if($base['analysis']['packageHardUnsupported']??false)$unrecognizedCount=2;
        if($base['analysis']['declaredOnly']??false)$unrecognizedCount=3;
        if($base['analysis']['entryNoteHardUnsupported']??false){$count=0;$cents=0;$executable=false;$status='UNSUPPORTED';$base['commands']=[];$unrecognizedCount=1;}
        $warnings=array_merge($warnings,$base['analysis']['entryNoteWarnings']??[]);
        $mappingEdits=$base['analysis']['normalizationEdits'];$normalizationEdits=array_merge(array_values(array_filter($mappingEdits,fn($edit)=>$edit['type']!=='LINE_ENDING')),$base['analysis']['displayEdits']??[]);$identity=$base['analysis']['parserIdentity'];
        // Keep the source-observed display contract; only effectiveNormalizedText drives parsing.
        $displayNormalized=strtr(str_replace("\r","\n",QuickParser::asciiDigits($raw)),QuickAmount::FINANCIAL);
        $preservedNotes=$base['analysis']['entryNoteDisplayPreserved']??[];
        $displayEdits=array_merge(array_values(array_filter($mappingEdits,fn($e)=>$e['type']==='LANGUAGE_INTERPRETATION'||$e['type']===QuickEntryNotes::TYPE&&!in_array($e['sourceSpan']['start'].':'.$e['sourceSpan']['end'],$preservedNotes,true))),$base['analysis']['displayEdits']??[]);usort($displayEdits,fn($a,$b)=>$b['sourceSpan']['start']<=>$a['sourceSpan']['start']);
        foreach($displayEdits as $edit){$utf16=mb_convert_encoding($displayNormalized,'UTF-16LE','UTF-8');$span=$edit['sourceSpan'];$displayNormalized=mb_convert_encoding(substr_replace($utf16,mb_convert_encoding($edit['normalizedText'],'UTF-16LE','UTF-8'),$span['start']*2,($span['end']-$span['start'])*2),'UTF-8','UTF-16LE');}
        $displayNormalized=QuickEntrySyntax::displayText($displayNormalized);
        $result = ['rawText'=>$raw, 'normalizedText'=>$displayNormalized,'effectiveNormalizedText'=>$base['analysis']['normalizedText'], 'issueNumber'=>$issue,
            'defaultLotteryCode'=>QuickParser::externalMarket($market), 'ruleSetVersion'=>$identity['engineVersion'].':'.$identity['generation'].':'.$identity['snapshotHash'].':'.$identity['activationHash'],
            'parserIdentity'=>$identity,'ruleHits'=>$base['analysis']['ruleHits'],
            'executable'=>$executable, 'executableTotal'=>$cents/100, 'executableBetCount'=>$count,
            'executableCommandCount'=>count($base['commands']), 'executionErrors'=>[], 'canonicalCommands'=>$base['commands'],
            // Partial trace results are informative. Persistence requires all unresolved blocks to be reviewed.
            'saveable'=>$executable && !$base['unresolvedBlocks'] && !$ambiguous && !$declaredMismatch, 'annotations'=>array_values($accepted),
            'parseResult'=>['sourceText'=>$raw, 'normalizedText'=>$displayNormalized,'effectiveNormalizedText'=>$base['analysis']['normalizedText'], 'status'=>$status, 'clauses'=>$base['clauses'], 'blockCount'=>$hardUnsupported?0:count($base['clauses'])+count($base['unresolvedBlocks']),
                'betCount'=>$count, 'totalAmount'=>$cents/100, 'recognizedBetCount'=>array_sum(array_column($confirmed,'betCount')), 'recognizedAmount'=>array_sum(array_map(fn($c)=>(int)round($c['totalAmount']*100),$confirmed))/100,
                'unrecognizedCount'=>$unrecognizedCount, 'unresolvedBlocks'=>$base['unresolvedBlocks'], 'warnings'=>$warnings,
                'tokens'=>$base['tokens'], 'normalizationEdits'=>$normalizationEdits,'mappingEdits'=>$mappingEdits,'ruleHits'=>$base['analysis']['ruleHits'], 'interpretations'=>[], 'interpretationSearchComplete'=>false]];
        if($search)$result['parseResult']['interpretations']=QuickInterpretationSearch::find($raw,$result,function(string $candidate)use($state,$person,$input,$maxRawLength){
            $candidateInput=array_replace($input,['rawText'=>$candidate,'annotations'=>[]]);
            // Strict parsing prevents a suggestion from waiving review, rejection or unknown text.
            QuickParser::parse($state,$person,['rawText'=>$candidate,'fallbackLotteryCode'=>$input['defaultLotteryCode']??'MACAU','fallbackPlayCode'=>$input['fallbackPlayCode']??'TE_MA'],false,$maxRawLength);
            return self::build($state,$person,$candidateInput,$maxRawLength,false)['trace'];
        });
        $result['traceCheck'] = ParserRuleConfig::digest([self::VERSION, QuickParser::VERSION, $identity, $person, $state['issueCatalog'], $state['zodiacConfigs']??[], $result]);
        return ['trace'=>$result, 'groups'=>array_values($base['groups'])];
    }

    /** Render parser-owned semantic tokens; no second lexer or source-offset arithmetic. */
    private static function scan(array $state, array $person, string $raw, string $market, int $maxRawLength,string $fallbackPlayCode='TE_MA'): array
    {
        $parsed=QuickParser::parse($state,$person,['rawText'=>$raw,'fallbackLotteryCode'=>$market,'fallbackPlayCode'=>$fallbackPlayCode],true,$maxRawLength);
        $clauses=[];$commands=[];$analysis=$parsed['analysis'];$warnings=array_merge($analysis['declaredWarnings']??[],$analysis['selectorWarnings']??[]);$tokens=$analysis['declaredTokens']??[];
        foreach($parsed['segments'] as $segment){
            $tokens=array_merge($tokens,$segment['tokens']);
            $definition=PlayRules::definitions()[$segment['playName']];$items=$segment['items'];$selectors=[];$expanded=[];$seen=[];$clauseWarnings=[];
            $clauseSpan=$segment['sourceSpan'];$region=$segment['region'];
            foreach($segment['compactWarnings']??[] as $span)$warnings[]=['type'=>'EXECUTABLE_REVIEW','message'=>'号码之间缺少分隔符，当前按两位拆号计算，请核对号码','sourceSpan'=>$span];
            foreach($segment['selectors'] as $selector){
                $numbers=$selector['expandedNumbers'];$label=$selector['expandedLabel'];$details=$selector['expandedDetails']??null;unset($selector['expandedNumbers'],$selector['expandedLabel'],$selector['expandedDetails']);$source=$selector['source'];$selectors[]=$selector;
                if($details!==null){$expanded=array_merge($expanded,$details);continue;}
                if(($segment['compoundPool']??false)&&!isset($segment['bankerSelectorCount'])){
                    $value=$selector['number']??$selector['zodiac']??$selector['tail']??null;
                    if($value!==null){
                        $key=get_debug_type($value).':'.$value;
                        if(isset($seen[$key]))$clauseWarnings[]=['type'=>'COMPOUND_POOL_DUPLICATE_REMOVED','message'=>'复式池选择'.$label.'重复，组合计算与入单仅保留第一次','sourceSpan'=>$source];
                        $seen[$key]=true;
                    }
                }
                if($definition['size']!==1)continue;
                if(isset($selector['number'])){
                    $value=$selector['number'];$expanded[]=['number'=>$value,'sourceSelector'=>$label,'source'=>$source];
                    if(isset($seen[$value]))$clauseWarnings[]=['type'=>'DUPLICATE_NUMBER','message'=>'号码'.$expanded[array_key_last($expanded)]['sourceSelector'].'重复，已按原文保留','sourceSpan'=>$source];
                    $seen[$value]=true;
                }else{
                    $label=$selector['zodiac']??(isset($selector['tail'])?$selector['tail'].'尾':($selector['property']??$selector['wave']??$selector['numberSet']));
                    foreach($numbers as $number){$expanded[]=['number'=>$number,'sourceSelector'=>$label,'source'=>$source];
                        if($segment['propertySelection']??false){if(isset($seen[$number]))$clauseWarnings[]=['type'=>'DUPLICATE_NUMBER','message'=>'号码'.str_pad((string)$number,2,'0',STR_PAD_LEFT).'重复，已按原文保留','sourceSpan'=>$source];$seen[$number]=true;}
                    }
                }
            }
            $drag=isset($segment['bankerSelectorCount']);
            $implicit=QuickParser::implicitPool($segment);
            $conditionalReview=$segment['conditionalRoute']['review']??false;
            if($conditionalReview)$implicit=false;
            if($implicit)$clauseWarnings[]=['type'=>'IMPLICIT_COMPOUND_POOL','message'=>'选择数量超过玩法位数但未声明复式/复试；按已配置计价范围暂算复式，整单待复核','sourceSpan'=>$clauseSpan];
            if($conditionalReview)$clauseWarnings[]=['type'=>'AMBIGUOUS_PLAY_OVERLAP','message'=>QuickConditionalCombination::REVIEW,'sourceSpan'=>$segment['conditionalSpan']];
            if($drag){
                // Preserve the roles consumed by the parser; never infer them from a second text parse.
                $starts=array_column(array_column($selectors,'source'),'start');$ends=array_column(array_column($selectors,'source'),'end');
                $source=['start'=>min($starts),'end'=>max($ends)];
                $source['text']=mb_convert_encoding(substr(mb_convert_encoding($raw,'UTF-16LE','UTF-8'),$source['start']*2,($source['end']-$source['start'])*2),'UTF-8','UTF-16LE');
                $selectors=[['bankers'=>array_slice($selectors,0,$segment['bankerSelectorCount']),'drags'=>array_slice($selectors,$segment['bankerSelectorCount']),'source'=>$source]];
            }elseif($definition['size']>1&&count($selectors)===$definition['size']&&!($segment['compoundDeclared']??false)&&!$implicit&&!($conditionalReview&&$segment['conditionalRoute']['shape']==='MIXED')){
                $source=['start'=>$selectors[0]['source']['start'],'end'=>$selectors[array_key_last($selectors)]['source']['end']];
                $source['text']=mb_convert_encoding(substr(mb_convert_encoding($raw,'UTF-16LE','UTF-8'),$source['start']*2,($source['end']-$source['start'])*2),'UTF-8','UTF-16LE');
                $selectors=[['members'=>$selectors,'source'=>$source]];
            }
            foreach($analysis['reviewHits'] as $hit)$clauseWarnings[]=['type'=>'RULE_REVIEW','message'=>'命中复核提示词，不能自动入单','sourceSpan'=>$hit['sourceSpan'],'ruleId'=>$hit['ruleId']];
            if($segment['playCode']==='PING_MA')foreach($clauseWarnings as $warning)if($warning['type']==='DUPLICATE_NUMBER')$clauseWarnings[]=['type'=>'EXECUTABLE_REVIEW','message'=>'重复选号按原文分别计价并保留，请核对重复是否有意','sourceSpan'=>$warning['sourceSpan']];
            if($segment['compoundUnsupported']??false)for($i=0;$i<2;$i++)$clauseWarnings[]=['type'=>'UNSUPPORTED_SELECTOR','message'=>'固定组要求'.$definition['size'].'个选择内容，实际为'.$segment['selectorValueCount'].'个；未明确声明复式，不能自动展开组合','sourceSpan'=>$clauseSpan];
            if($segment['packageUnsupported']??false)foreach(['UNSUPPORTED_SELECTOR','FIXED_GROUP_ARITY_MISMATCH'] as $type)$clauseWarnings[]=['type'=>$type,'message'=>'固定组要求'.$definition['size'].'个选择内容，实际为'.$segment['selectorValueCount'].'个；未明确声明复式，不能自动展开组合','sourceSpan'=>$clauseSpan];
            $order=count($clauses)+1;
            $clauses[]=['order'=>$order,'blockOrder'=>$order,'sourceSpan'=>$clauseSpan,'region'=>$region,
                'play'=>$segment['tracePlay']??self::tracePlay($segment['playCode']),'playName'=>$segment['tracePlayName']??$segment['playName'],
                'status'=>(($segment['compoundUnsupported']??false)||($segment['packageUnsupported']??false))?'UNSUPPORTED':($implicit||$conditionalReview||$analysis['reviewHits']?'AMBIGUOUS':'CONFIRMED'),'selectors'=>$selectors,'expandedNumbers'=>$expanded,'contextEvidence'=>$segment['contextEvidence'],
                'unitAmount'=>$segment['sourceUnitCents']/100,'betCount'=>count($items),'totalAmount'=>array_sum(array_column($items,'cents'))/100,
                'amountScope'=>$segment['amountScope'],'reviewReason'=>$conditionalReview?'CONDITIONAL_PLAY_ALIAS':null,'declaredTotal'=>$segment['declaredTotal']??null,'declaredTotalMatched'=>$segment['declaredTotalMatched']??true,'warnings'=>$clauseWarnings,'items'=>$items];
            if(count($segment['sourceSpans'])>1)$clauses[array_key_last($clauses)]['sourceSpans']=$segment['sourceSpans'];
            $warnings=array_merge($warnings,$clauseWarnings);
            if(($segment['chineseDecimal']??false)&&$segment['sourceUnitCents']%100!==0)$warnings[]=['type'=>'EXECUTABLE_REVIEW','message'=>'小数单价保留完整金额，按已确认口径待复核','sourceSpan'=>$clauseSpan];
            $commandName=$segment['commandName']??(['平特肖'=>'平特一肖','二全中'=>'二中二'][$segment['playName']]??$segment['playName']);
            $commandPrefix=($region==='DEFAULT'?'':($segment['lotteryCode']==='MACAU'?'澳门 ':'香港 ')).$commandName.' ';
            $commandItems=$items;
            if(($segment['conditionalRoute']['shape']??null)==='TAIL'&&!($segment['compoundDeclared']??false))foreach($commandItems as &$commandItem)$commandItem['label']=implode(',',$commandItem['selection']);unset($commandItem);
            if($segment['amountScope']==='PACKAGE_TOTAL'){
                if($segment['playCode']==='TE_MA'||$segment['playCode']==='PING_MA'){
                    $byAmount=[];foreach($items as $item)$byAmount[$item['cents']][]=$item['label'];
                    foreach($byAmount as $amount=>$labels)$commands[]=$commandPrefix.implode(' ',$labels).' 每注 '.($amount/100).'元';
                }else foreach($commandItems as $item)$commands[]=$commandPrefix.str_replace([',','尾'],[' ',''],$item['label']).' 每注 '.($item['cents']/100).'元';
            }elseif(isset($segment['zodiacExpansion'])||isset($segment['propertyExpansion'])){
                foreach($segment['zodiacExpansion']??$segment['propertyExpansion'] as $expansion){
                    $byAmount=[];foreach($expansion['numbers'] as $i=>$number)$byAmount[$expansion['amounts'][$i]][]=str_pad((string)$number,2,'0',STR_PAD_LEFT);
                    foreach($byAmount as $amount=>$numbers)$commands[]=$commandPrefix.implode(' ',$numbers).' 每注 '.($amount/100).'元';
                }
            }elseif($definition['size']===1||$implicit||($segment['compoundPool']??false)){
                if(($implicit||($segment['compoundPool']??false))&&$definition['kind']==='号码')$labels=array_map(fn($value)=>str_pad((string)$value,2,'0',STR_PAD_LEFT),$segment['numbers']);
                elseif($implicit||($segment['compoundPool']??false))$labels=array_values(array_unique(array_map(fn($selector)=>(string)($selector['tail']??$selector['zodiac']),$selectors)));
                else $labels=array_column($items,'label');
                if($definition['kind']==='尾数')$labels=str_replace('尾','',$labels);
                $commands[]=$commandPrefix.implode(' ',$labels).' 每注 '.($segment['sourceUnitCents']/100).'元';
            }else foreach($commandItems as $item)$commands[]=$commandPrefix.str_replace([',','尾'],[' ',''],$item['label']).' 每注 '.($item['cents']/100).'元';
        }
        $unique=[];foreach(array_merge($analysis['headerTokens']??[],$tokens) as $token){
            $key=$token['type'].':'.$token['sourceSpan']['start'].':'.$token['sourceSpan']['end'].':'.$token['normalizedText'];
            $unique[$key]??=$token;
        }
        $tokens=array_values($unique);usort($tokens,fn($a,$b)=>$a['sourceSpan']['start']<=>$b['sourceSpan']['start']);
        return ['clauses'=>$clauses,'unresolvedBlocks'=>$analysis['unresolvedBlocks'],'groups'=>$parsed['groups'],'commands'=>$commands,'warnings'=>$warnings,'analysis'=>$analysis,'tokens'=>$tokens];
    }
    private static function tracePlay(string $code):string
    {
        if($code==='PING_TE_XIAO')return 'PING_TE';
        if(preg_match('/^(XIAO|WEI)_LIAN_([2-5])$/D',$code,$m))return [2=>'ER',3=>'SAN',4=>'SI',5=>'WU'][(int)$m[2]].'_'.$m[1].'_LIAN';
        return $code;
    }
}
