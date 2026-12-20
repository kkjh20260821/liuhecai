<?php
namespace app\support;

use InvalidArgumentException;

/** Configured issue state; a calendar date is never used to fabricate an issue number. */
final class IssueCatalog
{
    public const MARKETS = ['MACAU','HONGKONG'];

    public static function seed(): array
    {
        $configured = getenv('DFH_ISSUE_CATALOG_PATH');
        $path = is_string($configured) && trim($configured) !== '' ? $configured : dirname(__DIR__,2).'/database/seeds/issues.json';
        if (!is_file($path)) throw new InvalidArgumentException('期次目录文件不存在');
        return self::validate(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR));
    }

    public static function validate(array $catalog,bool $runtime=false): array
    {
        self::text($catalog['source']??null,'来源',255);
        if(!is_array($catalog['markets']??null))throw new InvalidArgumentException('期次文件结构无效');
        foreach(self::MARKETS as $lottery){
            $market=$catalog['markets'][$lottery]??null;
            if(!is_array($market)||!array_key_exists('current',$market)||!($runtime&&$market['current']===null)&&(!is_string($market['current'])||!preg_match('/^\d{7}$/D',$market['current'])))throw new InvalidArgumentException('缺少有效当前期：'.$lottery);
            if(isset($market['referenceIssueNumber'])&&(!is_string($market['referenceIssueNumber'])||!preg_match('/^\d{7}$/D',$market['referenceIssueNumber'])))throw new InvalidArgumentException('规则参考期号无效');
            if($market['current']===null&&!isset($market['referenceIssueNumber']))throw new InvalidArgumentException('未配置当前期时须保留明确规则参考期');
            self::text($market['name']??null,'彩种名称',64);
            self::clock($market['drawTime']??null);
            if(!is_array($market['items']??null)||!array_is_list($market['items'])||(!$runtime&&!$market['items']))throw new InvalidArgumentException('缺少期次列表：'.$lottery);
            $seen=[];
            foreach($market['items'] as $row){
                if(!is_array($row))throw new InvalidArgumentException('期次记录无效');
                $issue=$row['issueNumber']??null;
                if(!is_string($issue)||!preg_match('/^\d{7}$/D',$issue)||in_array($issue,$seen,true))throw new InvalidArgumentException('期号无效或重复');
                $seen[]=$issue;
                if(!in_array($row['status']??'', ['OPEN','CLOSED','SETTLED'],true))throw new InvalidArgumentException('期次状态无效');
                self::date($row['businessDate']??null);
                self::timestamp($row['drawAt']??null);
                if(array_key_exists('openAt',$row))self::timestamp($row['openAt']);
                $numbers=$row['numbers']??[];
                if(!is_array($numbers)||!array_is_list($numbers))throw new InvalidArgumentException('开奖号码无效');
                if($numbers){
                    $all=array_merge($numbers,[$row['special']??null]);
                    foreach($all as $n)if(!is_int($n)||$n<1||$n>49)throw new InvalidArgumentException('开奖号码须为 1 至 49');
                    if(count($numbers)!==6||count(array_unique($all))!==7)throw new InvalidArgumentException('开奖结果须为互异的六个正码和一个特码');
                } elseif(($row['special']??null)!==null) throw new InvalidArgumentException('开奖结果不完整');
                if(array_key_exists('winningNumbers',$row))self::winningNumbers($row['winningNumbers'],$numbers?$all:[]);
            }
            if($market['current']!==null&&!in_array($market['current'],$seen,true))throw new InvalidArgumentException('当前期不在期次列表');
        }
        return $catalog;
    }

    public static function market(array $state,string $lottery): array
    {
        if(!in_array($lottery,self::MARKETS,true))throw new InvalidArgumentException('彩种无效');
        return IssueSchedule::project($state,$lottery);
    }

    public static function current(array $state,string $lottery): array
    {
        $market=self::market($state,$lottery);
        foreach($market['items'] as $row)if($row['issueNumber']===$market['current'])return $row;
        throw new AccountException('ISSUE_NOT_CONFIGURED','当前期未配置，请由管理员明确开期',409);
    }

    /** Rule/zodiac reference only: never used to admit a wager into a removed issue. */
    public static function referenceIssue(array $state,string $lottery):string
    {
        $market=self::market($state,$lottery);$number=$market['current']??$market['referenceIssueNumber']??null;
        if(is_string($number)&&preg_match('/^\d{7}$/D',$number))return $number;
        throw new AccountException('ISSUE_NOT_CONFIGURED','规则参考期未配置',409);
    }

    public static function context(array $state,string $lottery): array
    {
        $market=self::market($state,$lottery);
        if($market['current']===null)return ['lotteryCode'=>$lottery,'lotteryName'=>$market['name'],'lotteryType'=>$lottery==='MACAU'?2:1,'current'=>null,'issueNumber'=>null,'period'=>null,'year'=>(int)substr(self::referenceIssue($state,$lottery),0,4),'drawnIssueNumber'=>null,'drawDate'=>null,'nextDrawDate'=>null,'status'=>'UNCONFIGURED','businessDate'=>null,'drawAt'=>null,'previous'=>null,'numbers'=>[],'special'=>null,'winningNumbers'=>[],'zodiacConfig'=>ZodiacConfig::forIssue($state,self::referenceIssue($state,$lottery)),'source'=>($state['issueCatalog']??self::seed())['source']];
        $current=self::current($state,$lottery);$previous=null;
        $currentDraw=self::timestamp($current['drawAt']);$previousDraw=null;
        foreach($market['items'] as $row){
            if($row['issueNumber']===$market['current']||empty($row['numbers']))continue;
            $draw=self::timestamp($row['drawAt']);
            if($draw<$currentDraw&&($previousDraw===null||$draw>$previousDraw||
                ($draw==$previousDraw&&strcmp($row['issueNumber'],$previous['issueNumber'])>0))){
                $previous=$row;$previousDraw=$draw;
            }
        }
        $currentIssue=$market['current'];
        $drawnIssue=$previous['issueNumber']??null;
        $period=(int)substr($currentIssue,-3);
        $year=(int)substr($currentIssue,0,4);
        return ['lotteryCode'=>$lottery,'lotteryName'=>$market['name'],'lotteryType'=>$lottery==='MACAU'?2:1,
            'continuousIntake'=>ContinuousIntake::enabled($state),
            'current'=>$currentIssue,'issueNumber'=>$currentIssue,'period'=>$period,'year'=>$year,
            'drawnIssueNumber'=>$drawnIssue,'drawDate'=>$previous['businessDate']??null,'nextDrawDate'=>null,
            'status'=>$current['status'],'businessDate'=>$current['businessDate'],'drawAt'=>$current['drawAt'],
            'previous'=>$previous['issueNumber']??null,'numbers'=>$previous['numbers']??[],
            'special'=>$previous['special']??null,'winningNumbers'=>$previous?ZodiacConfig::winningNumbers($state,$previous):[],
            'zodiacConfig'=>ZodiacConfig::forIssue($state,$current['issueNumber']),'source'=>($state['issueCatalog']??self::seed())['source']];
    }

    private static function text(mixed $value,string $label,int $max,bool $empty=false): void
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||(!$empty&&trim($value)==='')||mb_strlen($value)>$max)
            throw new InvalidArgumentException($label.'须为'.($empty?'':'非空').'字符串且不超过 '.$max.' 字');
    }

    private static function date(mixed $value): void
    {
        if(!is_string($value)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)||
            !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))throw new InvalidArgumentException('期次日期无效');
    }

    private static function clock(mixed $value): void
    {
        if(!is_string($value)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$value))
            throw new InvalidArgumentException('期次时间须为 HH:mm:ss');
    }

    /** Unzoned legacy values are Shanghai time; ISO values retain their explicit UTC offset. */
    private static function timestamp(mixed $value): \DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/^(\d{4}-\d{2}-\d{2})([ T])(\d{2}:\d{2}:\d{2})(?:(\.\d{1,6})?(Z|[+-]\d{2}:\d{2}))?$/D',$value,$parts))
            throw new InvalidArgumentException('期次时间格式无效');
        self::date($parts[1]);self::clock($parts[3]);
        $fraction=$parts[4]??'';$zone=$parts[5]??'';
        if(($parts[2]===' '&&($fraction!==''||$zone!==''))||($parts[2]==='T'&&$zone===''))
            throw new InvalidArgumentException('ISO 期次时间必须包含时区');
        if($zone!==''&&$zone!=='Z'){
            $hour=(int)substr($zone,1,2);$minute=(int)substr($zone,4,2);
            if($hour>14||$minute>59||($hour===14&&$minute!==0))throw new InvalidArgumentException('期次时间时区无效');
        }
        // Calendar, wall-clock and offset ranges were checked before constructing a date.
        return new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai'));
    }

    private static function winningNumbers(mixed $values,array $expected): void
    {
        if(!is_array($values)||!array_is_list($values)||(!empty($values)&&count($values)!==7))
            throw new InvalidArgumentException('开奖号码元数据须为空数组或七个号码');
        $numbers=[];
        foreach($values as $value){
            if(!is_array($value))throw new InvalidArgumentException('开奖号码元数据无效');
            $number=$value['number']??null;
            if((!is_int($number)&&!is_string($number))||!preg_match('/^(?:0?[1-9]|[1-4]\d)$/D',(string)$number))
                throw new InvalidArgumentException('元数据号码须为 1 至 49');
            $numbers[]=(int)$number;
            if(array_key_exists('color',$value)&&!in_array($value['color'],['red','blue','green'],true))
                throw new InvalidArgumentException('开奖号码颜色无效');
            if(array_key_exists('zodiac',$value)&&!in_array($value['zodiac'],PlayRules::ZODIACS,true))
                throw new InvalidArgumentException('开奖号码生肖无效');
            if(array_key_exists('element',$value))self::text($value['element'],'开奖号码五行',32,true);
        }
        if(count(array_unique($numbers))!==count($numbers)||$numbers!==$expected)
            throw new InvalidArgumentException('开奖号码元数据与正码、特码不一致');
    }
}
