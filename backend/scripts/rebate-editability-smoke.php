<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,InvitationService,JsonStore};
final class RebateReadMemoryStore extends JsonStore {
    public function __construct(public array $state) {}
    public function read(): array { return $this->state; }
    public function update(callable $mutator): array { throw new RuntimeException('Read attempted a write'); }
}
$state=JsonStore::upgrade(JsonStore::seed());$root=AccountDirectory::primary($state);$root['rewardRate']=20;$state['identity']=$root;$owner=$root['id'];$state['accounts']=[];
foreach([['direct',$owner,0,1],['capped',$owner,20,1],['grandchild','direct',1,2]] as [$id,$parent,$rate,$depth])$state['accounts'][$id]=array_replace($root,['id'=>$id,'login'=>$id.'@example.test','displayName'=>$id,'parentId'=>$parent,'depth'=>$depth,'rewardRate'=>$rate,'revision'=>1]);
$store=new RebateReadMemoryStore($state);$service=new InvitationService($store);$before=$store->state;$passed=0;
function rebate_read_check(bool $ok,string $label): void { global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL; }
$rows=array_column($service->organization($owner)['items'],null,'id');
rebate_read_check($rows['direct']['editable']===true,'direct node with available rate space is editable');
rebate_read_check($rows['capped']['editable']===false,'node at the owner ceiling is readonly');
rebate_read_check($rows['grandchild']['editable']===false,'indirect node is readonly');
rebate_read_check($store->state===$before,'organization capability projection does not write state');
$store->state['identity']['rewardRate']=0;
rebate_read_check(!array_filter($service->organization($owner)['items'],fn($row)=>$row['editable']),'zero owner allocation exposes no edit capability');
$store->state['identity']['rewardRate']=20;$store->state['identity']['membershipStatus']='PAID';$store->state['identity']['expiresAt']=date(DATE_ATOM,time()-60);
rebate_read_check(!array_filter($service->organization($owner)['items'],fn($row)=>$row['editable']),'expired owner exposes no edit capability');
echo 'PASSED '.$passed.' rebate editability assertions.'.PHP_EOL;
