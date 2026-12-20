<?php
namespace app\support;

/** JSON-backed pairing contract; the same invariants map directly to pairing_sessions in MySQL. */
final class PairingService
{
    public function __construct(private JsonStore $store) {}

    public function create(string $ownerAccountId, array $input): array
    {
        $label = trim((string)($input['label'] ?? '微信桌面设备'));
        $platform = trim((string)($input['platform'] ?? 'WINDOWS'));
        if ($label === '' || mb_strlen($label) > 128) throw new PairingException('VALIDATION', '设备名称无效');
        if (!in_array($platform, ['WINDOWS','ANDROID','MACOS','IOS','LINUX'], true)) throw new PairingException('VALIDATION', '设备平台无效');
        $id = 'pair_'.bin2hex(random_bytes(10));
        $deviceId = 'device_'.bin2hex(random_bytes(10));
        $token = bin2hex(random_bytes(32));
        $now = time();
        $row = ['id'=>$id,'deviceId'=>$deviceId,'ownerAccountId'=>$ownerAccountId,'tokenHash'=>self::hashToken($token),'state'=>'PENDING','createdAt'=>date(DATE_ATOM,$now),'expiresAt'=>$now+300,'approvedBy'=>null,'approvedAt'=>null,'consumedAt'=>null];
        $device = ['id'=>$deviceId,'ownerAccountId'=>$ownerAccountId,'publicDeviceId'=>'dfh_'.bin2hex(random_bytes(8)),'label'=>$label,'platform'=>$platform,'status'=>'PENDING','createdAt'=>date(DATE_ATOM,$now),'lastSeenAt'=>null,'revokedAt'=>null];
        $this->store->update(function (array $state) use ($id,$row,$deviceId,$device,$ownerAccountId) {
            $owner=AccountDirectory::find($state,$ownerAccountId);if(!$owner)throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在',404);
            AccountDirectory::writable($owner);MembershipEntitlements::assertFeature($state,$ownerAccountId,'WECHAT_AUTOMATION');
            $state['pairingSessions']??=[];$state['clientDevices']??=[];$state['pairingSessions'][$id]=$row;$state['clientDevices'][$deviceId]=$device;return $state;
        });
        return ['pairingId'=>$id,'token'=>$token,'expiresAt'=>date(DATE_ATOM,$row['expiresAt']),'device'=>self::publicDevice($device)];
    }

    public function details(string $id, string $token): array { return $this->read($id,$token,null); }
    public function approve(string $id, string $token, ?string $actorId = null): array { return $this->transition($id,$token,$actorId,'APPROVED'); }
    public function consume(string $id, string $token): array { return $this->transition($id,$token,null,'CONSUMED'); }

    private function transition(string $id,string $token,?string $actorId,string $target): array
    {
        $result=null;$failure=null;
        $this->store->update(function(array $state)use($id,$token,$actorId,$target,&$result,&$failure){
            $state['pairingSessions']??=[];$row=$state['pairingSessions'][$id]??null;
            if(!$row)throw new PairingException('PAIRING_NOT_FOUND','配对请求不存在',404);
            $this->assertToken($row,$token);$this->expire($row);
            if($row['state']==='EXPIRED'){$state['pairingSessions'][$id]=$row;$failure=['PAIRING_EXPIRED','配对链接已过期',410];return $state;}
            if($row['state']==='CONSUMED')throw new PairingException('PAIRING_CONSUMED','配对链接已使用',409);
            if($actorId!==null&&$row['ownerAccountId']!==$actorId)throw new PairingException('FORBIDDEN','无权确认此设备',403);
            if($target==='APPROVED'&&$row['state']!=='PENDING'){$result=$this->publicRow($state,$row);return $state;}
            if($target==='CONSUMED'&&$row['state']!=='APPROVED')throw new PairingException('PAIRING_NOT_APPROVED','配对尚未确认',409);
            $owner=AccountDirectory::find($state,$row['ownerAccountId']);if(!$owner)throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在',404);
            AccountDirectory::writable($owner);MembershipEntitlements::assertFeature($state,$row['ownerAccountId'],'WECHAT_AUTOMATION');
            $device=$state['clientDevices'][$row['deviceId']]??null;
            if(!$device||($device['revokedAt']??null)!==null||($device['status']??'')==='REVOKED')throw new PairingException('DEVICE_REVOKED','设备已撤销或不存在',410);
            $now=time();$row['state']=$target;
            if($target==='APPROVED'){$row['approvedBy']=$actorId;$row['approvedAt']=date(DATE_ATOM,$now);}else$row['consumedAt']=date(DATE_ATOM,$now);
            $device['status']=$target==='CONSUMED'?'ACTIVE':'APPROVED';$device['lastSeenAt']=date(DATE_ATOM,$now);$state['clientDevices'][$row['deviceId']]=$device;
            $state['pairingSessions'][$id]=$row;$result=$this->publicRow($state,$row);return $state;
        });
        if($failure)throw new PairingException($failure[0],$failure[1],$failure[2]);
        return $result;
    }

    private function read(string $id,string $token,?string $actorId): array
    {
        $state=$this->store->read();$row=$state['pairingSessions'][$id]??null;
        if(!$row)throw new PairingException('PAIRING_NOT_FOUND','配对请求不存在',404);
        $this->assertToken($row,$token);
        if(($row['state']??'')==='PENDING'&&($row['expiresAt']??0)<=time()){$this->store->update(function(array $s)use($id){if(isset($s['pairingSessions'][$id])&&$s['pairingSessions'][$id]['state']==='PENDING')$s['pairingSessions'][$id]['state']='EXPIRED';return $s;});$row['state']='EXPIRED';}
        if($row['state']==='EXPIRED')throw new PairingException('PAIRING_EXPIRED','配对链接已过期',410);
        if($row['state']==='CONSUMED')throw new PairingException('PAIRING_CONSUMED','配对链接已使用',409);
        $device=$state['clientDevices'][$row['deviceId']]??null;
        if(!$device||($device['revokedAt']??null)!==null||($device['status']??'')==='REVOKED')throw new PairingException('DEVICE_REVOKED','设备已撤销或不存在',410);
        if($actorId!==null&&$row['ownerAccountId']!==$actorId)throw new PairingException('FORBIDDEN','无权查看此设备',403);
        return $this->publicRow($state,$row);
    }
    private function assertToken(array $row,string $token):void{if($token===''||!hash_equals((string)$row['tokenHash'],self::hashToken($token)))throw new PairingException('PAIRING_INVALID','配对令牌无效',401);}
    private function expire(array &$row):void{if(($row['state']??'')==='PENDING'&&($row['expiresAt']??0)<=time())$row['state']='EXPIRED';}
    private function publicRow(array $state,array $row):array{$device=$state['clientDevices'][$row['deviceId']]??['id'=>$row['deviceId'],'label'=>'未知设备','platform'=>'UNKNOWN','status'=>'PENDING'];return ['pairingId'=>$row['id'],'state'=>$row['state'],'expiresAt'=>date(DATE_ATOM,(int)$row['expiresAt']),'approvedAt'=>$row['approvedAt'],'consumedAt'=>$row['consumedAt'],'device'=>self::publicDevice($device)];}
    private static function publicDevice(array $device):array{return ['id'=>$device['id'],'publicDeviceId'=>$device['publicDeviceId']??null,'label'=>$device['label']??'','platform'=>$device['platform']??'UNKNOWN','status'=>$device['status']??'PENDING','lastSeenAt'=>$device['lastSeenAt']??null];}
    private static function hashToken(string $token):string{return hash('sha256',$token);}
}
