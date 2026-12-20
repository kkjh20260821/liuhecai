<?php
namespace app\support;

/** Explicit reference model; this calculator never changes a ledger or issue. */
final class ReferenceSettlementCalculator
{
    public const VERSION='local-mark-six-reference-20261127-v1';
    private static function number(mixed $v):int
    {
        if((!is_int($v)&&!is_string($v))||!preg_match('/^\d{1,2}$/D',(string)$v)||(int)$v<1||(int)$v>49)throw new \InvalidArgumentException('开奖号码须为1至49');
        return (int)$v;
    }
    private static function scaled(mixed $value,int $places,int $digits,string $label):int
    {
        if((!is_string($value)&&!is_int($value)&&!is_float($value))||!preg_match('/^\d{1,'.$digits.'}(?:\.\d{1,'.$places.'})?$/D',(string)$value))throw new \InvalidArgumentException($label.'格式无效');
        $parts=explode('.',(string)$value);return (int)$parts[0]*(10**$places)+(int)str_pad($parts[1]??'',$places,'0');
    }
    /** Half-up, including negative amounts; decomposition avoids an overflowing product. */
    private static function ratio(int $cents,int $numerator,int $denominator):int
    {
        $sign=$cents<0?-1:1;$cents=abs($cents);$whole=intdiv($cents,$denominator);$part=$cents%$denominator;
        if($numerator>0&&($whole>intdiv(PHP_INT_MAX,$numerator)||$part>intdiv(PHP_INT_MAX-intdiv($denominator,2),$numerator)))throw new \OverflowException('结算金额超出整数精度');
        $a=$whole*$numerator;$b=intdiv($part*$numerator+intdiv($denominator,2),$denominator);
        if($a>PHP_INT_MAX-$b)throw new \OverflowException('结算金额超出整数精度');return $sign*($a+$b);
    }
    private static function add(int $a,int $b):int
    {
        if($b>0&&$a>PHP_INT_MAX-$b||$b<0&&$a<PHP_INT_MIN-$b)throw new \OverflowException('结算汇总金额超出整数精度');return $a+$b;
    }
    private static function money(int $cents):string{return ($cents<0?'-':'').intdiv(abs($cents),100).'.'.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);}
    public static function calculate(array $order,array $draw,array $policy):array
    {
        if(array_diff(array_keys($policy),['version','oddsMode','rebateBasis','shareBasis'])||($policy['version']??null)!==self::VERSION||!in_array($policy['oddsMode']??null,['GROSS','NET'],true)||($policy['rebateBasis']??null)!=='ALL_STAKES'||($policy['shareBasis']??null)!=='OPERATOR_NET')throw new \InvalidArgumentException('须明确参考规则版本、赔率含本口径、返水和占成基准');
        if(!preg_match('/^20\d{5}$/D',(string)($order['issueNumber']??''))||($draw['issueNumber']??null)!==$order['issueNumber']||QuickParser::market($draw['lotteryCode']??null)!==QuickParser::market($order['lotteryCode']??null))throw new \InvalidArgumentException('订单与开奖结果彩种或期号不一致');
        $regular=$draw['numbers']??null;if(!is_array($regular)||!array_is_list($regular)||count($regular)!==6)throw new \InvalidArgumentException('须提供六个正码及一个特码');
        $regular=array_map([self::class,'number'],$regular);$special=self::number($draw['special']??null);$all=[...$regular,$special];
        if(count(array_unique($all))!==7)throw new \InvalidArgumentException('七个开奖号码不能重复');
        if(in_array($order['status']??'RECORDED',['DELETED','ERROR'],true))throw new \InvalidArgumentException('已删除或错误原单不可结算');
        $code=$order['playCode']??'';$name=PlayRules::name($code);$code=PlayRules::codes()[$name];$rule=PlayRules::definitions()[$name];$config=$order['configSnapshot']??[];
        if(!is_bool($config['rebateEnabled']??null))throw new \InvalidArgumentException('缺少原单返水开关快照，须复核');
        if(!is_array($order['items']??null)||!array_is_list($order['items'])||!$order['items']||count($order['items'])>5000)throw new \InvalidArgumentException('须有1至5000条明细');
        $yearZodiac=$config['zodiacConfig']['yearZodiac']??null;
        if($rule['kind']==='生肖'&&!in_array($yearZodiac,PlayRules::ZODIACS,true))throw new \InvalidArgumentException('缺少原单年度生肖快照，须复核');
        $zodiacs=$rule['kind']==='生肖'?array_values(array_unique(array_map(fn($n)=>ZodiacConfig::number($n,$yearZodiac),$all))):[];
        $tails=array_values(array_unique(array_map(fn($n)=>$n%10,$all)));
        $share=self::scaled($config['shareRate']??null,3,3,'原单占成');if($share>100000)throw new \InvalidArgumentException('占成须为0至100%');
        $totals=['stakeCents'=>0,'payoutCents'=>0,'rebateCents'=>0,'playerNetCents'=>0,'operatorNetCents'=>0,'allocatedShareCents'=>0,'retainedCents'=>0];$rows=[];
        foreach($order['items'] as $index=>$item){
            if(!empty($item['deletedAt'])||($item['status']??'')==='DELETED')continue;
            $selection=$item['selection']??null;if(!is_array($selection)||!array_is_list($selection))throw new \InvalidArgumentException('原单选号无效');
            $selection=PlayRules::selection($selection,$rule['kind']);if(count($selection)!==$rule['size'])throw new \InvalidArgumentException('原单选择数量不符');
            $stake=self::scaled($item['amount']??null,2,7,'原单金额');if($stake<1||isset($item['cents'])&&$item['cents']!==$stake)throw new \InvalidArgumentException('原单金额不一致');
            $hits=count(array_intersect($selection,$regular));$hasSpecial=in_array($special,$selection,true);
            $variant=($rule['kind']==='生肖'&&in_array($yearZodiac,$selection,true)||$rule['kind']==='尾数'&&in_array(0,$selection,true))?'B':'A';$won=false;$reason='未命中';
            switch($code){
                case 'TE_MA':$won=$hasSpecial;$reason='核对第七球';break;
                case 'PING_MA':$won=$hits===1;$reason='核对六个正码';break;
                case 'PING_TE_XIAO':$won=in_array($selection[0],$zodiacs,true);$reason='七球生肖去重命中一次';break;
                case 'PING_TE_WEI':$won=in_array($selection[0],$tails,true);$reason='七球尾数去重命中一次';break;
                case 'SAN_ZHONG_SAN':$won=$hits===3;$reason='三个正码全中';break;
                case 'ER_ZHONG_ER':$won=$hits===2;$reason='两个正码全中';break;
                case 'SAN_ZHONG_ER':$won=$hits>=2;$variant=$hits===3?'B':'A';$reason=$hits===3?'三中二全中档':'三中二中二档';break;
                case 'TE_CHUAN':$won=$hits===1&&$hasSpecial;$reason='一个正码加特码';break;
                case 'ER_ZHONG_TE':$won=$hits===2||$hits===1&&$hasSpecial;$variant=$hits===2?'B':'A';$reason=$hits===2?'二中特中二档':'二中特中特档';break;
                default:
                    if(str_starts_with($code,'BU_ZHONG_')){$won=!array_intersect($selection,$all);$reason='所选号码均未见于七球';}
                    elseif(str_starts_with($code,'XIAO_LIAN_')){$won=!array_diff($selection,$zodiacs);$reason='所选生肖均见于七球';}
                    elseif(str_starts_with($code,'WEI_LIAN_')){$won=!array_diff($selection,$tails);$reason='所选尾数均见于七球';}
                    else throw new \InvalidArgumentException('不支持的参考结算玩法');
            }
            $odds=self::scaled($config[$variant==='B'?'oddsB':'oddsA']??null,4,8,'原单赔率');if($odds<1)throw new \InvalidArgumentException('原单赔率须大于0');
            $rate=($config['rebateEnabled']??true)?self::scaled($config[$variant==='B'?'rebateRateB':'rebateRate']??null,3,3,'原单返水'):0;if($rate>100000)throw new \InvalidArgumentException('返水须为0至100%');
            $payout=$won?self::ratio($stake,$odds,10000):0;if($won&&$policy['oddsMode']==='NET')$payout=self::add($payout,$stake);
            $rebate=self::ratio($stake,$rate,100000);$player=self::add(self::add($payout,$rebate),-$stake);$operator=-$player;$allocated=self::ratio($operator,$share,100000);$retained=self::add($operator,-$allocated);
            $amounts=['stakeCents'=>$stake,'payoutCents'=>$payout,'rebateCents'=>$rebate,'playerNetCents'=>$player,'operatorNetCents'=>$operator,'allocatedShareCents'=>$allocated,'retainedCents'=>$retained];
            foreach($amounts as $key=>$value)$totals[$key]=self::add($totals[$key],$value);
            $rows[]=['itemId'=>$item['id']??null,'line'=>$index+1,'selection'=>$selection,'outcome'=>$won?'WIN':'LOSE','variantCode'=>$variant,'reason'=>$reason]+$amounts;
        }
        if(!$rows)throw new \InvalidArgumentException('没有有效的待计算明细');
        if(isset($order['totalAmount'])&&self::scaled($order['totalAmount'],2,12,'原单合计')!==$totals['stakeCents'])throw new \InvalidArgumentException('原单合计与明细不一致，须复核');
        $money=[];foreach($totals as $key=>$value)$money[substr($key,0,-5)]=self::money($value);
        return ['modelVersion'=>self::VERSION,'mode'=>'REFERENCE_CALCULATION','sourceSettlementProven'=>false,'policy'=>$policy,'configSnapshotHash'=>ParserRuleConfig::digest($config),'orderId'=>$order['id']??null,'lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'playCode'=>$code,'betCount'=>count($rows),'winCount'=>count(array_filter($rows,fn($r)=>$r['outcome']==='WIN')),'draw'=>['numbers'=>$regular,'special'=>$special],'items'=>$rows,'totals'=>$totals,'money'=>$money];
    }
}
