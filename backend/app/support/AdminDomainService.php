<?php
namespace app\support;

/** Deployment-owned DNS targets; verification never follows redirects or forwards credentials. */
final class AdminDomainService
{
    public function __construct(private JsonStore $store,private mixed $resolver=null,private mixed $transport=null) {}
    public static function hostname(mixed $value): string
    {
        if(!is_string($value)||trim($value)===''||strlen($value)>2048||preg_match('/[\s\\\\\x00-\x1f]/',$value))throw new \InvalidArgumentException('请输入有效域名');
        $url=parse_url(str_contains($value,'://')?trim($value):'https://'.trim($value));
        if(!$url||!in_array(strtolower($url['scheme']??''),['http','https'],true)||isset($url['user'])||isset($url['pass']))throw new \InvalidArgumentException('域名格式无效');
        $host=strtolower(rtrim(trim($url['host']??'','[]'),'.'));
        if(filter_var($host,FILTER_VALIDATE_IP))return inet_ntop(inet_pton($host));
        if(strlen($host)>253||!str_contains($host,'.'))throw new \InvalidArgumentException('请输入完整域名');
        foreach(explode('.',$host)as $label)if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$label))throw new \InvalidArgumentException('域名格式无效，请使用ASCII或punycode域名');
        return $host;
    }
    private static function addresses(string $key): array
    {
        $values=array_values(array_filter(array_map('trim',explode(',',getenv($key)?:'')),fn($s)=>$s!==''));$out=[];
        foreach($values as $value){if(!filter_var($value,FILTER_VALIDATE_IP))throw new \RuntimeException('部署地址配置无效：'.$key);$out[]=inet_ntop(inet_pton($value));}
        return array_values(array_unique($out));
    }
    public static function configuration(): array{return ['targetAddresses'=>self::addresses('DOMAIN_TARGET_ADDRESSES'),'bindableIpAddresses'=>self::addresses('DOMAIN_BINDABLE_IPS')];}
    public static function publicBinding(?array $row): ?array
    {return $row===null?null:array_intersect_key($row,array_flip(['hostname','failureRedirectUrl','status','lastError','revision','checkedAt','checks']));}
    private static function revision(array $state,string $id,array $input): int
    {
        $revision=(int)($state['adminDomainVersions'][$id]??0);
        if(array_key_exists('expectedRevision',$input)&&(!is_int($input['expectedRevision'])||$input['expectedRevision']!==$revision))throw new AccountException('DOMAIN_CHANGED','域名配置已变化，请重新读取',409);
        return $revision;
    }
    private static function audit(array &$state,array $actor,string $id,string $action,?array $before,?array $after,string $ip): void
    {
        $fields=['hostname','failureRedirectUrl','status','revision'];$project=fn($row)=>$row?array_intersect_key($row,array_flip($fields)):null;
        $state['adminAudit'][]=['id'=>'domain_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'entityId'=>$id,'action'=>$action,'before'=>$project($before),'after'=>$project($after),'createdAt'=>gmdate(DATE_ATOM),'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];
    }
    public function save(string $token,string $id,array $input,string $ip): array
    {
        AdminRoleService::actor($this->store->read(),$token);
        if(array_diff(array_keys($input),['hostname','failureRedirectUrl','expectedRevision']))throw new \InvalidArgumentException('域名请求包含未知字段');
        $host=self::hostname($input['hostname']??null);$redirect=$input['failureRedirectUrl']??null;
        if(!is_string($redirect)||strlen($redirect)>2048||preg_match('/[\x00-\x20\\\\]/',$redirect)||!filter_var($redirect,FILTER_VALIDATE_URL))throw new \InvalidArgumentException('登录失败跳转须为有效HTTPS地址');
        $parts=parse_url($redirect);
        if(strtolower($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||empty($parts['host']))throw new \InvalidArgumentException('登录失败跳转须为HTTPS地址且不包含凭据');
        $config=self::configuration();
        if(filter_var($host,FILTER_VALIDATE_IP)&&!in_array($host,$config['bindableIpAddresses'],true))throw new \InvalidArgumentException('该IP不在平台可分配列表');
        if(in_array($host,DomainRouting::platformHosts(),true))throw new \InvalidArgumentException('平台主入口不能绑定给管理员');
        $result=[];$this->store->update(function($state)use($token,$id,$input,$host,$redirect,$ip,&$result){
            $actor=AdminRoleService::actor($state,$token);AdminRoleService::target($state,$id);$revision=self::revision($state,$id,$input);
            foreach($state['adminDomains']??[] as $owner=>$binding)if($owner!==$id&&$binding['hostname']===$host)throw new AccountException('DOMAIN_IN_USE','域名已绑定其他管理员',409);
            $before=$state['adminDomains'][$id]??null;
            if($before&&$before['hostname']===$host&&$before['failureRedirectUrl']===$redirect){$result=self::publicBinding($before);return $state;}
            $row=['hostname'=>$host,'failureRedirectUrl'=>$redirect,'status'=>'PENDING','lastError'=>null,'revision'=>$revision+1,'checkedAt'=>null,'checks'=>[],
                'challenge'=>bin2hex(random_bytes(24))];
            $state['adminDomains'][$id]=$row;$state['adminDomainVersions'][$id]=$row['revision'];$state['adminDomainHostHistory'][$host]=true;
            self::audit($state,$actor,$id,'ADMIN_DOMAIN_BOUND',$before,$row,$ip);$result=self::publicBinding($row);return $state;
        });return $result;
    }
    public function unbind(string $token,string $id,array $input,string $ip): array
    {
        if(array_diff(array_keys($input),['expectedRevision']))throw new \InvalidArgumentException('解绑参数无效');$result=[];
        $this->store->update(function($state)use($token,$id,$input,$ip,&$result){
            $actor=AdminRoleService::actor($state,$token);AdminRoleService::target($state,$id);$revision=self::revision($state,$id,$input);$before=$state['adminDomains'][$id]??null;
            if($before){unset($state['adminDomains'][$id]);$state['adminDomainVersions'][$id]=++$revision;self::audit($state,$actor,$id,'ADMIN_DOMAIN_UNBOUND',$before,null,$ip);}
            $result=['unbound'=>true,'revision'=>$revision];return $state;
        });return $result;
    }
    private static function remaining(float $deadline): int
    {
        $ms=(int)(($deadline-hrtime(true)/1e9)*1000);
        if($ms<=0)throw new \RuntimeException('域名完整链路检测超时，请稍后重试');
        return $ms;
    }
    private static function resolve(string $host,float $deadline): array
    {
        if(!is_callable('proc_open'))throw new \RuntimeException('DNS检测需要启用PHP proc_open');
        // Bound the OS resolver independently; it can otherwise block a worker past the HTTP deadline.
        $code='$out=[];foreach(dns_get_record($argv[1],DNS_A|DNS_AAAA)?:[] as $r)if(isset($r["ip"])||isset($r["ipv6"]))$out[]=$r["ip"]??$r["ipv6"];echo json_encode($out);';
        $process=proc_open([PHP_BINARY,'-r',$code,$host],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
        if(!is_resource($process))throw new \RuntimeException('无法启动DNS检测');
        fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);$raw='';
        try{
            do{
                $raw.=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);
                if(strlen($raw)>65536)throw new \RuntimeException('DNS响应过大');
                if(!proc_get_status($process)['running'])break;
                self::remaining($deadline);usleep(10000);
            }while(true);
            $raw.=stream_get_contents($pipes[1]);$result=json_decode($raw,true);
            if(!is_array($result))throw new \RuntimeException('DNS检测未返回有效结果');
            return $result;
        }finally{if(proc_get_status($process)['running'])proc_terminate($process);fclose($pipes[1]);fclose($pipes[2]);proc_close($process);}
    }
    private static function fetch(string $host,string $address,string $path,int $timeoutMs): array
    {
        $url='https://'.(str_contains($host,':')?'['.$host.']':$host).$path;$curl=curl_init($url);$body='';
        $options=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$timeoutMs),CURLOPT_TIMEOUT_MS=>min(4000,$timeoutMs),CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_PROXY=>'',CURLOPT_HTTPHEADER=>['Accept: '.($path==='/'?'text/html':'application/json')],CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>2097152)return 0;$body.=$chunk;return strlen($chunk);}];
        if(!filter_var($host,FILTER_VALIDATE_IP))$options[CURLOPT_RESOLVE]=[$host.':443:'.(str_contains($address,':')?'['.$address.']':$address)];
        if(getenv('DOMAIN_CA_FILE'))$options[CURLOPT_CAINFO]=getenv('DOMAIN_CA_FILE');
        curl_setopt_array($curl,$options);$ok=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$type=curl_getinfo($curl,CURLINFO_CONTENT_TYPE);$error=curl_error($curl);curl_close($curl);
        if($ok===false)throw new \RuntimeException('HTTPS连接或证书检查失败：'.$error);
        return ['status'=>$status,'contentType'=>$type,'body'=>$body];
    }
    public function verify(string $token,string $id,array $input,string $ip): array
    {
        if(array_diff(array_keys($input),['expectedRevision']))throw new \InvalidArgumentException('检测参数无效');
        $state=$this->store->read();AdminRoleService::actor($state,$token);$target=AdminRoleService::target($state,$id);self::revision($state,$id,$input);
        $before=$state['adminDomains'][$id]??null;if(!$before)throw new AccountException('DOMAIN_NOT_FOUND','尚未保存域名',404);$targetVersion=$target['version'];
        $checks=[];$error=null;$deadline=hrtime(true)/1e9+10;
        try{
            if(($target['status']??'ENABLED')!=='ENABLED')throw new \RuntimeException('所属管理员已停用');
            $targets=self::configuration()['targetAddresses'];if(!$targets)throw new \RuntimeException('服务器尚未配置DNS目标地址');
            $host=$before['hostname'];
            if(filter_var($host,FILTER_VALIDATE_IP))$addresses=[$host];
            elseif($this->resolver)$addresses=($this->resolver)($host);
            else $addresses=self::resolve($host,min($deadline,hrtime(true)/1e9+2.5));
            if(!$addresses||count($addresses)>8)throw new \RuntimeException('DNS未返回1至8个有效平台地址');
            foreach($addresses as $address)if(!is_string($address)||!filter_var($address,FILTER_VALIDATE_IP)||!in_array(inet_ntop(inet_pton($address)),$targets,true))throw new \RuntimeException('DNS解析包含非平台目标地址');
            $checks[]=['check'=>'DNS','passed'=>true];
            foreach(array_unique($addresses) as $address){
                $read=$this->transport??[self::class,'fetch'];$home=$read($host,$address,'/',self::remaining($deadline));
                if($home['status']!==200||!str_contains(strtolower($home['contentType']??''),'text/html')||!str_contains($home['body'],'name="dfh-app" content="dafuhao-rebuild"'))throw new \RuntimeException('HTTPS首页未返回本应用标识');
                $probe=$read($host,$address,'/api/domain-routing/probe',self::remaining($deadline));$body=json_decode($probe['body'],true);$data=$body['data']??null;
                if($probe['status']!==200||!is_array($data)||($data['hostname']??null)!==$host||($data['adminId']??null)!==$id||!hash_equals($before['challenge'],(string)($data['challenge']??'')))throw new \RuntimeException('HTTPS后端接口未返回当前域名配置标识');
            }
            self::remaining($deadline);foreach(['HTTPS','HOME','API'] as $check)$checks[]=['check'=>$check,'passed'=>true];
        }catch(\Throwable $e){$error=mb_substr($e->getMessage(),0,500);}
        $result=[];$this->store->update(function($state)use($token,$id,$before,$checks,$error,$ip,$targetVersion,&$result){
            $actor=AdminRoleService::actor($state,$token);$target=AdminRoleService::target($state,$id);$current=$state['adminDomains'][$id]??null;
            if(!$current||$current['revision']!==$before['revision']||$target['version']!==$targetVersion)throw new AccountException('DOMAIN_CHANGED','检测期间域名或管理员配置已变化，请重新读取',409);
            $current['status']=$error===null&&($target['status']??'ENABLED')==='ENABLED'?'ACTIVE':'ERROR';$current['lastError']=$error??(($target['status']??'ENABLED')==='ENABLED'?null:'所属管理员已停用');
            $current['checks']=$checks;$current['checkedAt']=gmdate(DATE_ATOM);$current['revision']++;
            $state['adminDomains'][$id]=$current;$state['adminDomainVersions'][$id]=$current['revision'];self::audit($state,$actor,$id,'ADMIN_DOMAIN_VERIFIED',$before,$current,$ip);$result=self::publicBinding($current);return $state;
        });return $result;
    }
}
