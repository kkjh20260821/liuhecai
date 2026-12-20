<?php
namespace app\support;

final class AdminZodiacService
{
    public function __construct(private JsonStore $store) {}
    private static function actor(array $state,string $token): array
    {
        $actor=AdminAuthService::session($state,$token);
        if(!$actor)throw new AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        if(!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AccountException('FORBIDDEN','仅超级管理员可配置年度生肖',403);
        return $actor;
    }
    public function read(string $token,mixed $year): array
    {
        $state=$this->store->read();self::actor($state,$token);return ZodiacConfig::read($state,$year);
    }
    public function save(string $token,mixed $year,array $input,string $ip): array
    {
        $result=[];
        $this->store->update(function($state)use($token,$year,$input,$ip,&$result){
            $actor=self::actor($state,$token);$year=ZodiacConfig::year($year);
            if(array_diff(array_keys($input),['yearZodiac','expectedRevision'])||!is_string($input['yearZodiac']??null))throw new \InvalidArgumentException('生肖配置参数无效');
            ZodiacConfig::groups($input['yearZodiac']);$before=ZodiacConfig::read($state,$year);
            if(array_key_exists('expectedRevision',$input)&&(!is_int($input['expectedRevision'])||$input['expectedRevision']<0))throw new \InvalidArgumentException('配置版本无效');
            if(array_key_exists('expectedRevision',$input)&&$input['expectedRevision']!==$before['revision'])throw new AccountException('ZODIAC_CHANGED','年度生肖配置已变化，请重新读取后核对',409);
            if($before['persisted']&&$before['yearZodiac']===$input['yearZodiac']){$result=$before;return $state;}
            $state['zodiacConfigs'][$year]=['yearZodiac'=>$input['yearZodiac'],'revision'=>$before['revision']+1,'updatedAt'=>gmdate(DATE_ATOM)];
            // Verify shared selectors can be resolved before committing the configuration.
            ZodiacConfig::conditions($state,$year);$result=ZodiacConfig::read($state,$year);
            $state['adminAudit'][]=['id'=>'zodiac_'.bin2hex(random_bytes(12)),'actor'=>$actor['login'],'action'=>'ZODIAC_CONFIG_UPDATED','entityId'=>(string)$year,
                'before'=>['yearZodiac'=>$before['yearZodiac'],'revision'=>$before['revision']], 'after'=>['yearZodiac'=>$result['yearZodiac'],'revision'=>$result['revision']],
                'createdAt'=>$result['updatedAt'],'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:null];
            return $state;
        });return $result;
    }
}
