<?php
namespace app\support;

/** Immutable account projection; root transaction owns the lock and rollback. */
final class AccountStore extends JsonStore
{
    private const KEYS=['salespersons','orders','playTemplate','issueSettings','lastRequestIds','quickTasks',
        'quickImageCases','quickImageCaseReceipts','wechatInbox','wechatBindings','wechatGroups','wechatWatches',
        'orderActionReceipts','orderActions','orderReviewReceipts','orderRevisions','textReviews',
        'exportLimits','exportReceipts','exportedOrders','orderExports','temaReplenishments','temaReplenishmentReceipts'];
    public function __construct(private JsonStore $root,private string $owner,private bool $worker=false) {}
    public static function snapshot(array $state,string $owner,?string $rootPath=null): array
    {
        $identity=AccountDirectory::find($state,$owner);
        if(!$identity)throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在',404);
        $primary=AccountDirectory::primary($state)['id']===$owner;
        $business=$primary?$state:($state['accountBusiness'][$owner]??[]);
        $out=['salespersons'=>[['id'=>'manager','name'=>'管理员/补货','shortName'=>'管理','kind'=>'MANAGER','version'=>1]],
            'orders'=>[],'issueSettings'=>['macau'=>'17:30','hongkong'=>'17:30'],
            'temaReplenishments'=>[],'temaReplenishmentReceipts'=>[],'quickImageCases'=>[],'quickImageCaseReceipts'=>[]];
        foreach(self::KEYS as $key)$out[$key]=$business[$key]??$out[$key]??[];
        $out['issueCatalog']=$state['issueCatalog']??IssueCatalog::seed();
        if(isset($state['intakePolicy']))$out['intakePolicy']=$state['intakePolicy'];
        if(isset($state['issueDeletionFences']))$out['issueDeletionFences']=$state['issueDeletionFences'];
        if(isset($state['lotteryManagement']))$out['lotteryManagement']=$state['lotteryManagement'];
        $out['zodiacConfigs']=$state['zodiacConfigs']??[];
        if(isset($state['parserRuleConfig']))$out['parserRuleConfig']=['generation'=>$state['parserRuleConfig']['generation'],'published'=>$state['parserRuleConfig']['published']];
        $out['_account']=$identity;
        $out['_personalIssueOpeningConfigured']=$business['issueSettings']['personalOpeningConfigured']??(isset($business['issueSettings'])&&is_array($business['issueSettings'])&&array_key_exists('macau',$business['issueSettings']));
        foreach(IssueCatalog::MARKETS as $market)$out['_openingTimes'][$market]=OpeningTimePolicy::resolve($state,$owner,$market);
        $out['_entitlements']=MembershipEntitlements::resolve($state,$owner);
        if($rootPath!==null)$out['_wechatBodyPath']=$rootPath;
        return $out;
    }
    public function read(): array { return self::snapshot($this->root->read(),$this->owner,WechatInboxBodyStore::pathFor($this->root)); }
    public function rootStore(): JsonStore { return $this->root; }
    public function update(callable $mutator): array
    {
        $result=[];
        $this->root->update(function(array $root)use($mutator,&$result){
            $current=self::snapshot($root,$this->owner,WechatInboxBodyStore::pathFor($this->root));
            if(!$this->worker)AccountDirectory::writable($current['_account']);
            $result=$mutator($current);
            if(!is_array($result))throw new \RuntimeException('invalid account mutation');
            if ($result['salespersons'] !== $current['salespersons']) {
                WechatWatch::refreshOwners($result);
            }
            $primary=$this->owner===AccountDirectory::primary($root)['id'];
            foreach(self::KEYS as $key){
                if($primary)$root[$key]=$result[$key]??[];
                else $root['accountBusiness'][$this->owner][$key]=$result[$key]??[];
            }
            return $root;
        });
        return $result;
    }
}
