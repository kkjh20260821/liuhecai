<?php
namespace app\support;

/** Single-account demonstration store. Mutations and idempotency share one exclusive lock. */
class JsonStore
{
    private string $path;
    private static array $initializedPaths=[];

    public function __construct(?string $path = null)
    {
        $this->path=$path ?: (getenv('DFH_STATE_PATH') ?: dirname(__DIR__,2).'/storage/state.json');
        if (!is_dir(dirname($this->path))) mkdir(dirname($this->path),0700,true);
        if(!isset(self::$initializedPaths[$this->path])){
            $this->update([self::class, 'upgrade']);
            self::$initializedPaths[$this->path]=true;
        }
    }

    /** Add missing module state without replacing existing members or balances. */
    public static function upgrade(array $state): array
    {
        if (!isset($state['members']) || !is_array($state['members'])) {
            $identity=$state['identity']??[];
            $state['members']=[[
                'id'=>'member_demo',
                'login'=>(string)($identity['login']??(getenv('DEMO_LOGIN')?:'demo@example.test')),
                'displayName'=>(string)($identity['displayName']??'演示账号'),
                'parentName'=>'平台账户',
                'status'=>'ACTIVE',
                'planCode'=>'STANDARD',
                'planName'=>'演示套餐',
                'expiresAt'=>null,
                'balance'=>'0.00',
                'createdAt'=>date('Y-m-d H:i:s'),
            ]];
        }
        if (!isset($state['payments']) || !is_array($state['payments'])) $state['payments']=[];
        $state['walletReceipts']??=[];
        $state['adminAudit']??=[];
        $state['accountingGrants']??=[];
        $state['accountingAttempts']??=[];
        $state['membershipPurchaseIntents']??=[];
        $state['membershipIntentReceipts']??=[];
        $state['membershipPurchaseReceipts']??=[];
        $state['membershipPurchases']??=[];
        $state['membershipPlanSnapshots']??=[];
        $state['membershipBindings']??=[];
        $state['membershipCostCoverage']??=[];
        $state['membershipCostCoverageEvents']??=[];
        $state['walletVersions']??=[];
        $state['adminWalletReceipts']??=[];
        $state['adminMembershipReceipts']??=[];
        $state['adminMemberAudit']??=[];
        $state['clientDiagnostics']??=[];
        $state['pairingSessions']??=[];
        $state['clientDevices']??=[];
        $state['quickImageCases']??=[];
        $state['quickImageCaseReceipts']??=[];
        $state['temaReplenishments']??=[];
        $state['temaReplenishmentReceipts']??=[];
        return FeedbackService::upgrade($state);
    }

    public function path():string{return $this->path;}

    public function read(): array
    {
        $fp=fopen($this->path,'rb');
        if(!$fp)throw new \RuntimeException('state store unavailable');
        try { if(!flock($fp,LOCK_SH))throw new \RuntimeException('state lock failed'); return ContinuousIntake::advance($this->decode(stream_get_contents($fp))); }
        finally {flock($fp,LOCK_UN);fclose($fp);}
    }

    public function update(callable $mutator): array
    {
        $fp=fopen($this->path,'c+b');
        if(!$fp)throw new \RuntimeException('state store unavailable');
        try {
            if(!flock($fp,LOCK_EX))throw new \RuntimeException('state lock failed');
            $raw=stream_get_contents($fp);
            $state=$raw===''?self::seed():$this->decode($raw);
            $next=$mutator(ContinuousIntake::advance($state));
            if(!is_array($next))throw new \RuntimeException('invalid store mutation');
            if($next===$state)return $state;
            IssueDeletionGuard::enforce($state,$next);
            $encoded=json_encode($next,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
            // JSON mode is for development; MySQL is required for crash-safe commits.
            rewind($fp);
            if(fwrite($fp,$encoded)!==strlen($encoded))throw new \RuntimeException('state write failed');
            ftruncate($fp,strlen($encoded));fflush($fp);
            return $next;
        } finally {flock($fp,LOCK_UN);fclose($fp);}
    }

    private function decode(string $raw): array
    {
        $state=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($state))throw new \RuntimeException('invalid state; restore from backup');
        return $state;
    }

    public static function seed(): array
    {
        $names=['示例业务员一','示例业务员二','示例业务员三','示例业务员四','示例业务员五','示例业务员六','示例业务员七','示例业务员八'];
        $sales=[['id'=>'manager','name'=>'管理员/补货','shortName'=>'管理','kind'=>'MANAGER','version'=>1]];
        foreach($names as $i=>$name)$sales[]=['id'=>(string)($i+1),'name'=>$name,'shortName'=>mb_substr($name,-1),'kind'=>'SALESPERSON','version'=>1];
        return ['sessions'=>[],'gateSessions'=>[],'adminSessions'=>[],'accountingSessions'=>[],'pairingSessions'=>[],'clientDevices'=>[],
            'salespersons'=>$sales,'orders'=>[],'feedback'=>[],'invitations'=>[],
            'temaReplenishments'=>[],'temaReplenishmentReceipts'=>[],'quickImageCases'=>[],'quickImageCaseReceipts'=>[],
            'devices'=>[['id'=>'current','label'=>'当前浏览器','platform'=>'浏览器','ip'=>'127.0.0.1','lastActive'=>'刚刚','current'=>true]],
            'issueSettings'=>['macau'=>'17:30','hongkong'=>'17:30'],'issueCatalog'=>IssueCatalog::seed(),'lastRequestIds'=>[]];
    }
}
