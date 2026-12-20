<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountDirectory,InvitationService,JsonStore};
final class InvitationSnapshotMemoryStore extends JsonStore {
    public int $reads=0;
    public function __construct(public array $state) {}
    public function read(): array { $this->reads++;return $this->state; }
    public function update(callable $mutator): array { throw new RuntimeException('Read-only snapshot attempted a write'); }
}
$state=JsonStore::upgrade(JsonStore::seed());$state['identity']=AccountDirectory::primary($state);$owner=$state['identity']['id'];$state['accounts']=[];
for($i=0;$i<25;$i++){
    $id='snapshot-child-'.$i;
    $state['accounts'][$id]=array_replace($state['identity'],['id'=>$id,'login'=>$id.'@example.test','displayName'=>$id,'parentId'=>$owner,'depth'=>1,'membershipStatus'=>'TRIAL','expiresAt'=>date(DATE_ATOM,time()+86400),'revision'=>1,'passwordHash'=>'PRIVATE_PASSWORD_MARKER','privateNote'=>'PRIVATE_ROW_MARKER']);
}
foreach([['foreign','other-owner','ACTIVE'],['grandchild','snapshot-child-0','ACTIVE'],['deleted',$owner,'DELETED']] as [$id,$parent,$status])$state['accounts'][$id]=array_replace($state['accounts']['snapshot-child-0'],['id'=>$id,'login'=>$id.'@example.test','parentId'=>$parent,'status'=>$status]);
$store=new InvitationSnapshotMemoryStore($state);$service=new InvitationService($store);$before=$store->state;$snapshot=$service->snapshot($owner);$passed=0;
function invitation_snapshot_check(bool $ok,string $label):void { global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL; }
invitation_snapshot_check($snapshot['complete']===true&&count($snapshot['items'])===26,'full snapshot explicitly includes self plus all twenty-five direct accounts');
invitation_snapshot_check($store->reads===1,'complete snapshot uses one immutable root-state read');
invitation_snapshot_check($snapshot['items'][0]['id']===$owner&&$snapshot['self']['id']===$owner,'self remains first with matching identity DTO');
invitation_snapshot_check(!array_intersect(['foreign','grandchild','deleted'],array_column($snapshot['items'],'id')),'foreign indirect and deleted identities are excluded');
invitation_snapshot_check(!str_contains(json_encode($snapshot),'PRIVATE_PASSWORD_MARKER')&&!str_contains(json_encode($snapshot),'PRIVATE_ROW_MARKER'),'full snapshot retains the public field allowlist');
$legacy=$service->listing($owner,['page'=>2]);
invitation_snapshot_check(count($legacy['items'])===10&&$legacy['total']===26&&$legacy['pages']===3,'legacy page query still returns a ten-row page');
$child=$service->snapshot('snapshot-child-0');
invitation_snapshot_check(count($child['items'])===2&&array_column($child['items'],'id')===['snapshot-child-0','grandchild'],'child reads only itself and its own direct accounts');
invitation_snapshot_check($store->state===$before,'complete and legacy reads leave all state unchanged');
echo 'PASSED '.$passed.' invitation snapshot assertions.'.PHP_EOL;
