<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,BillingService,JsonStore};

final class RewardArrayMemoryStore extends JsonStore
{
    public function __construct(public array $state) {}
    public function read(): array { return $this->state; }
    public function update(callable $mutator): array { throw new RuntimeException('Read-only probe attempted a write'); }
}
$state=JsonStore::upgrade(JsonStore::seed());$state['identity']=AccountDirectory::primary($state);$owner=$state['identity']['id'];$state['walletLedger']=[];
for($i=0;$i<25;$i++)$state['walletLedger'][]=['id'=>sprintf('reward_%03d',$i),'ownerId'=>$owner,'type'=>'DEMO_CREDIT','amount'=>'1.00','balanceBefore'=>'0.00','balanceAfter'=>'1.00','referenceId'=>'fixture','description'=>'Local fixture','createdAt'=>'2026-11-27T12:00:00+08:00','privateMarker'=>'NEVER_EXPOSE'];
$state['walletLedger'][]=['id'=>'foreign','ownerId'=>'another-account','type'=>'DEMO_CREDIT','amount'=>'999.00','createdAt'=>'2026-11-27T13:00:00+08:00'];
$store=new RewardArrayMemoryStore($state);$service=new BillingService($store);$before=$store->state;$passed=0;
function reward_array_check(bool $ok,string $label):void { global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL; }
$rows=$service->rewardEntries($owner);
reward_array_check(array_is_list($rows)&&count($rows)===25,'complete array is not truncated at the local twenty-row page boundary');
reward_array_check($rows[0]['id']==='reward_024'&&$rows[24]['id']==='reward_000','deterministic newest-first order uses id for equal timestamps');
reward_array_check(!in_array('foreign',array_column($rows,'id'),true),'foreign wallet events stay outside the array');
reward_array_check(!str_contains(json_encode($rows),'ownerId')&&!str_contains(json_encode($rows),'NEVER_EXPOSE'),'array allowlist omits internal ownership and private metadata');
$ledger=$service->rewards($owner,['page'=>3]);
reward_array_check(count($ledger['items'])===5&&$ledger['page']===3&&$ledger['pages']===3&&$ledger['total']===25,'local ledger uses ten rows per page and retains wallet metadata');
reward_array_check($store->state===$before,'both reads preserve state');
$store->state['walletLedger']=[];
reward_array_check($service->rewardEntries($owner)===[],'empty wallet uses an empty array');
echo 'PASSED '.$passed.' reward array assertions.'.PHP_EOL;
