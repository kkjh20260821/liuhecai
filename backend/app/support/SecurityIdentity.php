<?php
namespace app\support;

final class SecurityIdentity
{
    /** Read only: no store upgrades, account activity writes, or projection initialization. */
    public static function snapshot():array
    {
        if(getenv('DB_DRIVER')==='mysql'){$q=SecurityStore::connect()->query('SELECT state_json FROM app_state WHERE id=1');$raw=$q->fetchColumn();if($raw===false)throw new \RuntimeException('Business identity snapshot unavailable');return json_decode($raw,true,512,JSON_THROW_ON_ERROR);}
        $path=getenv('DFH_STATE_PATH')?:dirname(__DIR__,2).'/storage/state.json';if(!is_file($path))return [];$fp=fopen($path,'rb');if(!$fp)throw new \RuntimeException('Business identity snapshot unavailable');
        try{if(!flock($fp,LOCK_SH))throw new \RuntimeException('Identity lock unavailable');return json_decode(stream_get_contents($fp),true,512,JSON_THROW_ON_ERROR);}finally{flock($fp,LOCK_UN);fclose($fp);}
    }
    public static function administrator(array $state,string $token):array
    {
        $actor=AdminAuthService::session($state,$token);if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true)||!empty($actor['businessAccountId']))throw new AccountException('FORBIDDEN','仅独立超级管理员可维护全局安全配置',403);return $actor;
    }
    public static function normalizeIp(string $ip):?string
    {
        $bin=@inet_pton(trim($ip));if($bin===false)return null;if(strlen($bin)===16&&substr($bin,0,12)===str_repeat("\0",10)."\xff\xff")$bin=substr($bin,12);return inet_ntop($bin);
    }
    public static function inCidr(string $ip,string $cidr):bool
    {
        $parts=explode('/',$cidr,2);$network=self::normalizeIp($parts[0]);$ip=self::normalizeIp($ip);if(!$network||!$ip)return false;$a=inet_pton($ip);$b=inet_pton($network);if(strlen($a)!==strlen($b))return false;
        $bits=$parts[1]??(string)(strlen($a)*8);if(!ctype_digit((string)$bits)||(int)$bits>strlen($a)*8)return false;$bits=(int)$bits;$bytes=intdiv($bits,8);$tail=$bits%8;
        return substr($a,0,$bytes)===substr($b,0,$bytes)&&(!$tail||((ord($a[$bytes])&(255<<(8-$tail)))===(ord($b[$bytes])&(255<<(8-$tail)))));
    }
    public static function clientIp(string $peer,?string $xff=null,?string $trusted=null):string
    {
        $peer=self::normalizeIp($peer)??'0.0.0.0';$cidrs=array_values(array_filter(array_map('trim',explode(',',$trusted??(getenv('SECURITY_TRUSTED_PROXIES')?:'')))));
        $isTrusted=static function(string $ip)use($cidrs):bool{foreach($cidrs as $cidr)if(self::inCidr($ip,$cidr))return true;return false;};
        if(!$isTrusted($peer)||!$xff||strlen($xff)>2048)return $peer;$parts=explode(',',$xff);if(count($parts)>16)return $peer;$chain=[];foreach($parts as $part){$ip=self::normalizeIp($part);if(!$ip)return $peer;$chain[]=$ip;}$chain[]=$peer;
        for($i=count($chain)-1;$i>0;$i--)if(!$isTrusted($chain[$i]))return $chain[$i];return $chain[0];
    }
    public static function category(string $path,string $method):string
    {
        if($path==='/health')return 'OTHER';
        if(preg_match('#^/api/(?:auth/|admin/auth/|accounting-access/public/login)#',$path))return 'AUTH';
        if(str_contains($path,'/wechat')||str_contains($path,'wechat-pairing'))return 'WECHAT';
        if(preg_match('#/(?:quick/(?:preview|trace)|reparse|parser)#',$path))return 'PARSE';
        if(str_starts_with($path,'/api/admin/'))return 'ADMIN';
        if(in_array($method,['POST','PUT','PATCH','DELETE'],true))return 'WRITE';
        if(in_array($method,['GET','HEAD','OPTIONS'],true))return 'READ';return 'OTHER';
    }
    public static function route(string $path,string $method):string
    {
        $method=in_array($method,['GET','POST','PUT','PATCH','DELETE','OPTIONS','HEAD'],true)?$method:'OTHER';
        if($path==='/health')return $method.' /health';if(!str_starts_with($path,'/api/')||strlen($path)>1500)return $method.' UNKNOWN';
        $fixed=[
            '#^/api/(?:auth/(?:access(?:/reset)?|login|remembered/login|password|entry-code|me|logout)|current-issue|bets/(?:quick/(?:conditions|preview|trace|tasks)|manual(?:/combination)?|tema)|issues(?:/status)?|admin/security-config/(?:rate-limits(?:/(?:draft|publish|rollback))?|monitor|traffic(?:/history)?)|admin/(?:dashboard|audit|parser-rules|regression-cases|accounts|members|plans|invites)|wechat-pairing/sessions)$#D',
            '#^/api/(?:salespersons|salespersons/template/current|salespersons/manager-replenishment/current|issue-settings/[A-Za-z0-9_-]+|account/(?:membership|payments|subscriptions|devices)|feedback(?:/.*)?|admin/feedback(?:/.*)?|announcements(?:/.*)?|invites(?:/.*)?|rewards(?:/.*)?|client-downloads(?:/.*)?|data-center/(?:summary|snapshot))$#D',
            '#^/api/(?:salespersons/[A-Za-z0-9_-]+|account/devices/[A-Za-z0-9_-]+|bets/quick/tasks/[A-Za-z0-9_-]+|bets/quick/tasks/[A-Za-z0-9_-]+/[^/]+|bets/tema/[A-Za-z0-9_-]+(?:/(?:items|reparse-source|reparse|save-modification))?|bets/tema/[A-Za-z0-9_-]+/items/[A-Za-z0-9_-]+|admin/accounts/[A-Za-z0-9_-]+/status|admin/members/[A-Za-z0-9_-]+/(?:status|display-name|force-logout|unlock|password|entry-code|extend-expiry|membership|membership-options))$#D',
        ];
        if(preg_match('#^/api/(feedback|announcements|invites|rewards|client-downloads)(?:/.*)?$#D',$path,$m))return $method.' /api/'.$m[1].'/:route';
        if(preg_match('#^/api/admin/feedback(?:/.*)?$#D',$path))return $method.' /api/admin/feedback/:route';
        foreach($fixed as $pattern)if(preg_match($pattern,$path)){
            $template=$path;
            foreach(['#^/api/salespersons/[^/]+$#'=>'/api/salespersons/:id','#^/api/issue-settings/[^/]+$#'=>'/api/issue-settings/:lottery','#^/api/account/devices/[^/]+$#'=>'/api/account/devices/:id','#^/api/bets/quick/tasks/[^/]+(?:/[^/]+)?$#'=>'/api/bets/quick/tasks/:id','#^/api/bets/tema/[^/]+/items/[^/]+$#'=>'/api/bets/tema/:id/items/:item','#^/api/bets/tema/[^/]+(?:/(?:items|reparse-source|reparse|save-modification))?$#'=>'/api/bets/tema/:id','#^/api/admin/accounts/[^/]+/status$#'=>'/api/admin/accounts/:id/status','#^/api/admin/members/[^/]+/(.*)$#'=>'/api/admin/members/:id/$1'] as $regex=>$replacement){if(preg_match($regex,$path)){$template=preg_replace($regex,$replacement,$path);break;}}
            return $method.' '.$template;
        }
        // All other admin routes collapse to a bounded module label; arbitrary segments never become groups.
        if(preg_match('#^/api/admin/([a-z-]{1,40})(?:/.*)?$#D',$path,$m)&&in_array($m[1],['accounts','accounting-access','audit','auth','dashboard','data-management','feedback','finance-members','invites','issues','members','module-snapshot','order-statistics','parser-rules','plans','regression-cases','roles','security-config'],true))return $method.' /api/admin/'.$m[1].'/:route';
        return $method.' UNKNOWN';
    }
    public static function host(string $host):string
    {
        $host=strtolower(trim($host));$parsed=parse_url('http://'.$host,PHP_URL_HOST);if(!is_string($parsed)||strlen($parsed)>253||!preg_match('/^[a-z0-9.\[\]:-]+$/D',$parsed))return 'OTHER';
        $allowed=['localhost','127.0.0.1','[::1]','::1'];$origin=parse_url(getenv('APP_ORIGIN')?:'',PHP_URL_HOST);if($origin)$allowed[]=strtolower($origin);foreach(explode(',',getenv('SECURITY_ALLOWED_HOSTS')?:'') as $item)if(trim($item)!=='')$allowed[]=strtolower(trim($item));return in_array($parsed,$allowed,true)?$parsed:'OTHER';
    }
    public static function context($request):array
    {
        $path=$request->path();$method=strtoupper($request->method());$ip=self::clientIp($request->getRemoteIp(),$request->header('x-forwarded-for'));
        $account=null;$super=false;$auth=(string)$request->header('authorization');$token=str_starts_with($auth,'Bearer ')?substr($auth,7):(string)$request->cookie('dfh_session');$adminToken=(string)$request->cookie('dfh_admin');
        if($token!==''||$adminToken!==''){$state=self::snapshot();if(str_starts_with($path,'/api/admin/')){$admin=AdminAuthService::session($state,$adminToken);if($admin){$account='admin:'.($admin['id']??$admin['login']);try{self::administrator($state,$adminToken);$super=true;}catch(AccountException){}}}
            else{$resolved=AuthService::resolveSnapshot($state,$token);if($resolved)$account='account:'.$resolved['account']['id'];}}
        $monitoring=$path==='/health'||str_starts_with($path,'/api/admin/security-config');
        return ['requestId'=>bin2hex(random_bytes(16)),'ip'=>$ip,'account'=>$account,'category'=>self::category($path,$method),'route'=>self::route($path,$method),'host'=>self::host($request->host()),'method'=>$method,'monitoring'=>$monitoring,'exempt'=>$path==='/health'||($super&&str_starts_with($path,'/api/admin/security-config'))];
    }
}
