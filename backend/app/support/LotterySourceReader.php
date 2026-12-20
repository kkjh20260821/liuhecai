<?php
namespace app\support;

/** Fixed transport policy and strict normalization of observed lottery feed formats. */
final class LotterySourceReader
{
    public static function endpoint(mixed $value):string
    {
        if(!is_string($value)||strlen($value)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$value)||!filter_var($value,FILTER_VALIDATE_URL))throw new \InvalidArgumentException('接口地址须为完整的HTTPS URL');
        $url=parse_url($value);$host=strtolower($url['host']??'');$loopback=$host==='127.0.0.1'&&getenv('LOTTERY_SOURCE_ALLOW_HTTP_LOOPBACK')==='true';
        if(isset($url['user'])||isset($url['pass'])||isset($url['fragment'])||(($url['scheme']??'')!=='https'&&!($loopback&&$url['scheme']==='http')))throw new \InvalidArgumentException('接口地址不支持此协议、凭据或片段');
        $hosts=array_filter(array_map(fn($s)=>strtolower(trim($s)),explode(',',getenv('LOTTERY_SOURCE_HOSTS')?:'181649.com')));
        if(!$loopback&&!in_array($host,$hosts,true))throw new \InvalidArgumentException('接口主机未列入服务器LOTTERY_SOURCE_HOSTS读取范围');
        if(!$loopback&&isset($url['port'])&&$url['port']!==443)throw new \InvalidArgumentException('HTTPS数据源使用443端口');
        return $value;
    }
    public static function fetch(string $url):string
    {
        self::endpoint($url);$body='';$curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT_MS=>1500,CURLOPT_TIMEOUT_MS=>4000,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS|(getenv('LOTTERY_SOURCE_ALLOW_HTTP_LOOPBACK')==='true'?CURLPROTO_HTTP:0),
            CURLOPT_PROXY=>'',CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_USERAGENT=>'Dafuhao-local-feed-reader/1',
            CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>524288)return 0;$body.=$chunk;return strlen($chunk);}]);
        $ca=getenv('LOTTERY_SOURCE_CA_FILE');
        // The Windows PHP distribution used by this project has no built-in CA file.
        if(!$ca&&PHP_OS_FAMILY==='Windows'&&!ini_get('curl.cainfo')&&!ini_get('openssl.cafile'))$ca=dirname(__DIR__,2).'/resources/ca-bundle.pem';
        if($ca){if(!is_file($ca)||!is_readable($ca)){curl_close($curl);throw new \RuntimeException('数据源CA证书文件不可读取');}curl_setopt($curl,CURLOPT_CAINFO,$ca);}
        $ok=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$error=curl_errno($curl);curl_close($curl);
        if($ok===false)throw new \RuntimeException('接口读取失败（传输代码'.$error.'）；请检查连接、证书或响应大小');
        if($status!==200)throw new \RuntimeException('接口未返回HTTP 200（'.$status.'）');
        return $body;
    }
    private static function date(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^(20\d{2})-\d{2}-\d{2}$/D',$value))throw new \InvalidArgumentException('开奖日期缺失或格式无效');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,new \DateTimeZone('Asia/Shanghai'));
        if(!$date||$date->format('Y-m-d')!==$value)throw new \InvalidArgumentException('开奖日期不存在');return $value;
    }
    private static function issue(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^20\d{2}(?:00[1-9]|0[1-9]\d|[1-9]\d{2})$/D',$value))throw new \InvalidArgumentException('期号须为四位年份加三位非零期数');return $value;
    }
    private static function period(mixed $year,mixed $period):string
    {
        if(!is_int($year)||$year<2000||$year>2099||!is_int($period)||$period<1||$period>999)throw new \InvalidArgumentException('供应商年份或期数无效');return self::issue(sprintf('%04d%03d',$year,$period));
    }
    public static function parse(string $body,string $format,string $market,array $state):array
    {
        if(strlen($body)>524288)throw new \InvalidArgumentException('接口JSON超过512KiB');
        try{$data=json_decode($body,true,64,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \InvalidArgumentException('接口未返回有效JSON');}
        if(!is_array($data)||array_is_list($data))throw new \InvalidArgumentException('接口须返回JSON对象');
        $meta=[];
        if($format==='UNITE49'){
            if(($data['code']??null)!==10000||!is_array($data['data']??null))throw new \InvalidArgumentException('49图库接口未返回成功数据');
            $data=$data['data'];if(($data['lotteryType']??null)!==($market==='MACAU'?2:1))throw new \InvalidArgumentException('接口彩种与配置不一致');
            $drawDate=self::date($data['lotteryTime']??null);$nextDate=self::date($data['nextLotteryTime']??null);
            $drawn=self::period($data['year']??null,$data['period']??null);$next=self::period((int)substr($nextDate,0,4),$data['nextLotteryNumber']??null);
            $meta=$data['numberList']??null;if(!is_array($meta)||!array_is_list($meta))throw new \InvalidArgumentException('接口开奖号码缺失');
            $numbers=[];foreach($meta as $ball){if(!is_array($ball))throw new \InvalidArgumentException('号码结构无效');$numbers[]=$ball['number']??null;}
        }elseif($format==='STANDARD_JSON'){
            $code=$data['lotteryCode']??null;if($code!==$market&&!($market==='HONGKONG'&&$code==='HONG_KONG'))throw new \InvalidArgumentException('接口彩种与配置不一致');
            $drawDate=self::date($data['drawDate']??null);$nextDate=self::date($data['nextDrawDate']??null);$drawn=self::issue($data['drawnIssueNumber']??null);$next=self::issue($data['nextIssueNumber']??null);$numbers=$data['numbers']??null;
        }else throw new \InvalidArgumentException('未知数据读取格式');
        if(substr($drawn,0,4)!==substr($drawDate,0,4)||substr($next,0,4)!==substr($nextDate,0,4)||$next<=$drawn||$nextDate<=$drawDate)throw new \InvalidArgumentException('开奖与下一期期号、日期顺序不一致');
        if(!is_array($numbers)||!array_is_list($numbers)||count($numbers)!==7)throw new \InvalidArgumentException('接口必须包含七个完整开奖号码');
        $values=[];foreach($numbers as $number){if((!is_int($number)&&!is_string($number))||!preg_match('/^\d{1,2}$/D',(string)$number)||(int)$number<1||(int)$number>49)throw new \InvalidArgumentException('开奖号码须为1至49整数');$values[]=(int)$number;}
        if(count(array_unique($values))!==7)throw new \InvalidArgumentException('七个开奖号码不得重复');
        $balls=ZodiacConfig::winningNumbers($state,['issueNumber'=>$drawn,'numbers'=>array_slice($values,0,6),'special'=>$values[6],'status'=>'CLOSED']);
        if($format==='UNITE49')foreach($meta as $i=>$ball){
            if(!is_int($ball['color']??null)||!in_array($ball['color'],[1,2,3],true)||!in_array($ball['shengXiao']??null,['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪'],true)||!in_array($ball['wuXing']??null,['金','木','水','火','土'],true))throw new \InvalidArgumentException('供应商号码属性不完整');
            $balls[$i]['color']=[1=>'red',2=>'blue',3=>'green'][$ball['color']];$balls[$i]['zodiac']=$ball['shengXiao'];$balls[$i]['element']=$ball['wuXing'];
        }
        return ['lotteryCode'=>$market==='HONGKONG'?'HONG_KONG':$market,'drawnIssueNumber'=>$drawn,'drawDate'=>$drawDate,'issueNumber'=>$next,'nextDrawDate'=>$nextDate,'winningNumbers'=>$balls,'metadataSource'=>$format==='UNITE49'?'PROVIDER':'LOCAL_ZODIAC_CONFIG'];
    }
}
