<?php
require __DIR__.'/bootstrap.php';
use app\support\{MySqlStore,AccountStore,InvitationService,MembershipCatalog,MembershipEntitlements,OrderViewPolicy};
if(getenv('DB_DRIVER')!=='mysql'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='33307'||!str_ends_with(getenv('DB_NAME')?:'','_validation'))throw new RuntimeException('Requires a new dedicated local33307 *_validation database');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Never reset an existing database');
$store=new MySqlStore();$owner='demo-account';$passed=0;
function vm_check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function vm_tables(PDO $pdo): array {$out=[];foreach(['accounts','runtime_account_links','membership_plan_snapshots','membership_bindings','membership_purchases','ledger_transactions','ledger_entries','subscriptions'] as $table)$out[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll();return $out;}
$service=new InvitationService($store);$draft=$service->draft($owner);$input=['draftId'=>$draft['draftId'],'name'=>'SQL普通试用上限','password'=>'SqlTrialCap_123','confirmPassword'=>'SqlTrialCap_123','planCode'=>'TRIAL','rewardRate'=>0];
$before=$store->read();$sqlBefore=vm_tables($pdo);$trigger=false;
try{
    $pdo->exec("CREATE TRIGGER verification_view_binding_failure BEFORE INSERT ON membership_bindings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='verification binding insert failure'");$trigger=true;
    try{$service->register($owner,$input);throw new RuntimeException('Faulted invitation accepted');}catch(PDOException $e){vm_check(str_contains($e->getMessage(),'verification binding insert failure'),'membership insert fault reaches the real SQL transaction');}
    vm_check($store->read()===$before,'failed binding insertion rolls back identity draft and root state');
    vm_check(vm_tables($pdo)===$sqlBefore,'failed binding insertion rolls back normalized accounts links snapshots and journals');
    $pdo->exec('DROP TRIGGER verification_view_binding_failure');$trigger=false;
    $created=$service->register($owner,$input);$other=new MySqlStore();$state=$other->read();$business=(new AccountStore($other,$created['id']))->read();
    $entitlement=MembershipEntitlements::fromBusinessSnapshot($business);$catalog=(new MembershipCatalog())->read($state);$plan=current(array_filter($catalog['plans'],fn($p)=>$p['planCode']==='TRIAL'));
    vm_check($entitlement['mode']==='BOUND'&&$entitlement['active']&&OrderViewPolicy::limit($business,$created['id'])===$plan['rankingLimit'],'new connection resolves real trial membership and viewing cap');
    $bindingId=$business['_account']['activeMembershipBindingId'];$query=$pdo->prepare('SELECT b.account_public_id,b.source_type,b.source_id,p.ranking_limit,p.duration_days,p.price FROM membership_bindings b JOIN membership_plan_snapshots p ON p.snapshot_id=b.snapshot_id WHERE b.binding_id=?');$query->execute([$bindingId]);$sql=$query->fetch();
    vm_check($sql['account_public_id']===$created['id']&&$sql['source_type']==='INVITE_REGISTRATION'&&$sql['source_id']===$draft['draftId'],'normalized binding references the registered account and consumed draft');
    vm_check((int)$sql['ranking_limit']===$plan['rankingLimit']&&(int)$sql['duration_days']===$plan['durationDays']&&$sql['price']==='0.00','normalized immutable snapshot preserves cap duration and free trial price');
    $sqlAfter=vm_tables($pdo);foreach(['membership_purchases','ledger_transactions','ledger_entries','subscriptions'] as $table)vm_check($sqlBefore[$table]===$sqlAfter[$table],'free trial creates no financial row in '.$table);
    $retry=(new InvitationService($other))->register($owner,$input);
    $sqlRetry=vm_tables($pdo);$differences=[];
    foreach($sqlAfter as $table=>$rows)if($rows!==$sqlRetry[$table]){
        $columns=[];foreach($rows as $index=>$row)foreach($row as $column=>$value)if($value!==($sqlRetry[$table][$index][$column]??null))$columns[$column]=true;
        $differences[$table]=['beforeCount'=>count($rows),'afterCount'=>count($sqlRetry[$table]),'changedColumns'=>array_keys($columns)];
    }
    $sortedCreated=$created;$sortedRetry=$retry;ksort($sortedCreated);ksort($sortedRetry);$responseDifferences=[];
    foreach(array_unique(array_merge(array_keys($created),array_keys($retry))) as $field)if(($created[$field]??null)!==($retry[$field]??null))$responseDifferences[$field]=['beforeType'=>get_debug_type($created[$field]??null),'afterType'=>get_debug_type($retry[$field]??null),'before'=>$created[$field]??null,'after'=>$retry[$field]??null];
    file_put_contents(dirname(__DIR__,2).'/docs/verification/order-view-limit-sql-retry-diff.json',json_encode(['sameResponse'=>$retry===$created,'sameResponseSorted'=>$sortedRetry===$sortedCreated,'responseDifferences'=>$responseDifferences,'tables'=>$differences],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    vm_check($sortedRetry===$sortedCreated&&$sqlRetry===$sqlAfter,'independent connection lost-response retry creates no duplicate SQL identity or binding');
    vm_check($state['inviteDrafts'][$draft['draftId']]['accountId']===$created['id']&&!empty($state['inviteDrafts'][$draft['draftId']]['consumedAt']),'draft consumption commits atomically with membership binding');
    vm_check((new app\support\OrderExportService(new AccountStore($other,$created['id'])))->membership($created['id'])['rankingLimit']===(int)$sql['ranking_limit'],'subscription cap matches committed SQL membership snapshot');
    echo "PASSED $passed MySQL viewing entitlement assertions.\n";
}finally{if($trigger)$pdo->exec('DROP TRIGGER verification_view_binding_failure');}
