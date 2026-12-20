<?php
namespace app\support;

/** One annual mapping for all new computations; historical orders carry their own snapshot. */
final class ZodiacConfig
{
    public static function year(mixed $year): int
    {
        if ((!is_int($year) && !is_string($year)) || !preg_match('/^(?:19|20|21)\d{2}$/D',(string)$year)) throw new \InvalidArgumentException('年份须在 1900 至 2199 之间');
        return (int)$year;
    }
    public static function defaultZodiac(int $year): string { return PlayRules::ZODIACS[(($year-2020)%12+12)%12]; }
    public static function groups(string $zodiac): array
    {
        $index=array_search($zodiac,PlayRules::ZODIACS,true);
        if ($index===false) throw new \InvalidArgumentException('请选择有效生肖');
        $groups=[];
        for($i=0;$i<12;$i++) $groups[]=['groupNo'=>$i+1,'zodiac'=>PlayRules::ZODIACS[($index-$i+12)%12],'numbers'=>range($i+1,49,12)];
        return $groups;
    }
    public static function read(array $state,mixed $year): array
    {
        $year=self::year($year);$row=$state['zodiacConfigs'][$year]??null;
        if($row!==null && (!is_array($row)||!in_array($row['yearZodiac']??null,PlayRules::ZODIACS,true)||!is_int($row['revision']??null)||$row['revision']<1)) throw new \RuntimeException('年度生肖配置损坏');
        $zodiac=$row['yearZodiac']??self::defaultZodiac($year);
        return ['year'=>$year,'yearZodiac'=>$zodiac,'groups'=>self::groups($zodiac),'persisted'=>$row!==null,'revision'=>$row['revision']??0,'updatedAt'=>$row['updatedAt']??null];
    }
    public static function forIssue(array $state,string $issue): array
    {
        $config=self::read($state,substr($issue,0,4));
        return array_intersect_key($config,array_flip(['year','yearZodiac','revision']));
    }
    public static function number(int $number,string $zodiac): string
    {
        if($number<1||$number>49)throw new \InvalidArgumentException('号码须为 1 至 49');
        $index=array_search($zodiac,PlayRules::ZODIACS,true);
        if($index===false)throw new \InvalidArgumentException('生肖无效');
        return PlayRules::ZODIACS[($index-($number-1)%12+12)%12];
    }
    public static function conditions(array $state,int $year): array
    {
        $seed=json_decode(file_get_contents(dirname(__DIR__,2).'/database/seeds/quick-conditions.json'),true,512,JSON_THROW_ON_ERROR);
        $config=self::read($state,$year);$baseline=self::defaultZodiac((int)$seed['year']);
        foreach($seed['items'] as &$item){
            if(!in_array($item['category'],['生肖','生肖分组'],true))continue;
            $names=array_values(array_unique(array_map(fn($number)=>self::number($number,$baseline),$item['numbers'])));
            // Prove the saved selector is a union of complete zodiac groups before rotating it.
            $expected=array_values(array_filter(range(1,49),fn($number)=>in_array(self::number($number,$baseline),$names,true)));
            $actual=$item['numbers'];sort($actual);
            if($actual!==$expected)throw new \RuntimeException('生肖快捷属性基准不完整');
            $item['numbers']=array_values(array_filter(range(1,49),fn($number)=>in_array(self::number($number,$config['yearZodiac']),$names,true)));
        }unset($item);
        if($year!==(int)$seed['year']){
            $seed['items']=array_values(array_filter($seed['items'],fn($item)=>$item['category']!=='五行'));
            $seed['unavailableCategories']=['五行'];
        }
        $seed['year']=$year;$seed['zodiacConfig']=$config;
        $seed['ruleSetVersion'].=':zodiac-'.$year.'-'.$config['revision'].'-'.$config['yearZodiac'];
        return $seed;
    }
    public static function winningNumbers(array $state,array $issue): array
    {
        // A settled imported result is immutable, even after its annual configuration changes.
        if(($issue['status']??'')==='SETTLED'&&isset($issue['winningNumbers']))return array_values($issue['winningNumbers']);
        if(empty($issue['numbers']))return [];
        $year=self::year(substr((string)$issue['issueNumber'],0,4));
        $saved=isset($state['zodiacConfigs'][$year]);
        if(!$saved&&isset($issue['winningNumbers']))return array_values($issue['winningNumbers']);
        $zodiac=($issue['status']??'')==='SETTLED'?self::defaultZodiac($year):self::read($state,$year)['yearZodiac'];
        $red=[1,2,7,8,12,13,18,19,23,24,29,30,34,35,40,45,46];$blue=[3,4,9,10,14,15,20,25,26,31,36,37,41,42,47,48];
        $metadata=[];foreach($issue['winningNumbers']??[] as $row)$metadata[(int)$row['number']]=$row;
        return array_map(function($number)use($zodiac,$red,$blue,$metadata){
            return array_merge($metadata[$number]??[],['number'=>str_pad((string)$number,2,'0',STR_PAD_LEFT),'zodiac'=>self::number($number,$zodiac),
                'element'=>$metadata[$number]['element']??'','color'=>in_array($number,$red,true)?'red':(in_array($number,$blue,true)?'blue':'green')]);
        },array_merge($issue['numbers'],[$issue['special']]));
    }
}
