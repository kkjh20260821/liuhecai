<?php
namespace app\support;

/** Optional project-local CIDR JSON; no network lookups. */
final class SecurityGeo
{
    private array $networks=[];
    public bool $available=false;
    public function __construct(?string $path=null)
    {
        $path??=getenv('SECURITY_GEO_PATH')?:'';if($path===''||!is_file($path)||filesize($path)>16*1024*1024)return;
        try{$d=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);if(!is_array($d)||!is_array($d['networks']??null))return;foreach($d['networks'] as $row)if(is_array($row)&&isset($row['cidr'])&&is_string($row['cidr']))$this->networks[]=$row;usort($this->networks,static fn($a,$b)=>(int)(explode('/',$b['cidr'])[1]??0)<=>(int)(explode('/',$a['cidr'])[1]??0));$this->available=true;}catch(\Throwable){}
    }
    public function locate(string $ip):array
    {
        $base=['status'=>'UNKNOWN','countryCode'=>null,'country'=>'','province'=>'','city'=>'','isp'=>''];$ip=SecurityIdentity::normalizeIp($ip);if(!$ip)return $base;
        foreach(['10.0.0.0/8','172.16.0.0/12','192.168.0.0/16','127.0.0.0/8','169.254.0.0/16','0.0.0.0/8','100.64.0.0/10','::1/128','fc00::/7','fe80::/10','::/128'] as $cidr)if(SecurityIdentity::inCidr($ip,$cidr))return array_replace($base,['status'=>'PRIVATE']);
        foreach($this->networks as $row)if(SecurityIdentity::inCidr($ip,$row['cidr'])){$result=$base;$result['status']='LOCATED';foreach(['countryCode','country','province','city','isp'] as $key)if(is_string($row[$key]??null))$result[$key]=mb_substr($row[$key],0,100);return $result;}return $base;
    }
}
