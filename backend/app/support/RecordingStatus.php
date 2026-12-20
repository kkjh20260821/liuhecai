<?php
namespace app\support;

final class RecordingStatus
{
    public static function current(?int $now=null): array
    {
        $now??=time();$raw=getenv('RECORDING_BLOCKED_UNTIL');$until=null;$configurationError=false;
        if($raw!==false&&trim($raw)!==''){
            $value=trim($raw);
            if(!preg_match('/^[1-9]\d{0,11}$/D',$value))$configurationError=true;
            else $until=(int)$value;
        }
        $blocked=$configurationError||($until!==null&&$until>$now);
        $message='';
        if($blocked){
            $message=trim((string)(getenv('RECORDING_BLOCK_MESSAGE')?:''));
            if($message===''&&$configurationError)$message='录单暂停配置无效，请联系管理员';
            elseif($message==='')$message='系统正在清理业务数据，所有业务员暂停录单';
            if(mb_strlen($message)>200)$message=mb_substr($message,0,200);
        }
        return ['blocked'=>$blocked,'blockedUntil'=>$blocked&&!$configurationError&&$until!==null?date(DATE_ATOM,$until):null,
            'message'=>$message,'remainingSeconds'=>$blocked&&!$configurationError&&$until!==null?$until-$now:0];
    }

    public static function rejection(?int $now=null): ?array
    {
        $status=self::current($now);return $status['blocked']?$status:null;
    }
}
