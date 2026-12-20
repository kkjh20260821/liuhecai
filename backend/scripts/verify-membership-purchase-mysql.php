<?php
require __DIR__.'/bootstrap.php';

use app\support\AccountDirectory;
use app\support\InvitationService;
use app\support\JsonStore;
use app\support\MembershipCatalog;
use app\support\MembershipPurchaseService;
use app\support\MySqlStore;

if (getenv('DB_DRIVER') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33307' || !str_ends_with(getenv('DB_NAME') ?: '', '_validation')) {
    throw new RuntimeException('Require dedicated local 127.0.0.1:33307 *_validation database');
}

$pdo = database_connection();
$expectedMigrations = ['016_membership_purchase.sql', '017_membership_admin_purchase_action.sql', '018_membership_invite_registration.sql'];
$check = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE name IN (?, ?, ?)');
$check->execute($expectedMigrations);
if ((int)$check->fetchColumn() !== count($expectedMigrations)) throw new RuntimeException('Membership migrations 016/017 are not applied');
foreach (['app_state', 'membership_plan_snapshots', 'membership_purchases', 'membership_purchase_intents', 'membership_purchase_receipts', 'normalized_wallet_events'] as $table) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() !== 0) throw new RuntimeException('Requires fresh validation database; '.$table.' is not empty');
}

$passed = 0;
function mpm_check(bool $ok, string $label): void { global $passed; if (!$ok) throw new RuntimeException('FAIL '.$label); $passed++; echo 'PASS '.$label.PHP_EOL; }
function mpm_count(PDO $pdo, string $sql): int { return (int)$pdo->query($sql)->fetchColumn(); }
function mpm_root_snapshot(MySqlStore $store): array {
    $pdo=$store->connection();
    $root=$store->read();
    return [$root, mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchases'), mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchase_receipts'), mpm_count($pdo,'SELECT COUNT(*) FROM normalized_wallet_events'), mpm_count($pdo,'SELECT COUNT(*) FROM ledger_transactions'), mpm_count($pdo,'SELECT COUNT(*) FROM ledger_entries')];
}

// Put the fixture in an empty validation database before the adapter's one-time projection backfill.
$state = JsonStore::upgrade(JsonStore::seed());
$identity = AccountDirectory::primary($state);
$identity['id']='purchase-parent'; $identity['login']='purchase-parent@example.test'; $identity['displayName']='付款人';
$identity['rewardRate']=5; $identity['revision']=1; $identity['version']=1; $identity['roles']=['BOSS'];
$identity['permissions']=AccountDirectory::PERMISSIONS; $identity['membershipStatus']='DEMO'; $identity['expiresAt']=null;
$child=['id'=>'purchase-child','login'=>'purchase-child@example.test','displayName'=>'直属账号','parentId'=>$identity['id'],'depth'=>1,'status'=>'ACTIVE',
    'membershipStatus'=>'DEMO','expiresAt'=>null,'planCode'=>null,'planName'=>null,'rewardRate'=>2,'revision'=>1,'version'=>1,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS];
$state['identity']=$identity; $state['accounts']=[$child['id']=>$child]; $state['walletBalances']=[$identity['id']=>1000000,$child['id']=>100000];
$state['walletVersions']=[$identity['id']=>0,$child['id']=>0]; $state['sessions']=[];
$token='mysql-membership-validation-token';
$state['sessions']['sha256:'.hash('sha256',$token)]=['accountId'=>$identity['id'],'login'=>$identity['login'],'identityVersion'=>1,'expiresAt'=>time()+3600,'createdAt'=>date(DATE_ATOM),'lastActiveAt'=>date(DATE_ATOM)];
$pdo->prepare('INSERT INTO app_state(id,state_json) VALUES (1,?)')->execute([json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
$store = new MySqlStore();
$peer = new MySqlStore();
$catalog=(new MembershipCatalog())->read($state);
$service=new MembershipPurchaseService($store);
$peerService=new MembershipPurchaseService($peer);

// A second independent PDO connection commits the quote, and a distinct request id replays it.
$intent=$service->createIntent($token,$child['id'],['planCode'=>'BASIC','requestId'=>'intent-mysql-001','catalogVersion'=>$catalog['catalogVersion'],'membershipRevision'=>1]);
mpm_check($intent['paymentAvailable']===true && $intent['externalPayment']===false, 'quote explicitly selects local wallet, not external payment');
$commit=$peerService->commit($token,$child['id'],['quoteId'=>$intent['quoteId'],'requestId'=>'commit-mysql-001']);
$replay=$service->commit($token,$child['id'],['quoteId'=>$intent['quoteId'],'requestId'=>'commit-mysql-002']);
$state=$store->read(); $pdo=$store->connection();
mpm_check($commit['status']==='SUCCESS' && $commit['walletAmount']==='9612.97', 'cross-connection commit writes expected balance and receipt');
mpm_check($replay['purchaseId']===$commit['purchaseId'] && $replay['replayed']===true, 'cross-connection consumed quote replay returns same purchase');
mpm_check($state['walletBalances'][$identity['id']]===961297 && $state['accounts'][$child['id']]['activeMembershipBindingId']===$commit['bindingId'], 'root JSON state has one debit and beneficiary binding');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchases')===1 && mpm_count($pdo,'SELECT COUNT(*) FROM membership_bindings')===1, 'purchase and membership binding projected once');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchase_receipts')===2, 'both original and alternate-request replay receipts are projected');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM normalized_wallet_events WHERE owner_public_id="purchase-parent"')===2, 'wallet payment and reward produce exactly two payer events');

// A trigger rejects the root-state write after SQL projection statements have run. InnoDB must roll everything back.
$catalog=(new MembershipCatalog())->read($state);
$intent2=$service->createIntent($token,$child['id'],['planCode'=>'BASIC','requestId'=>'intent-mysql-002','catalogVersion'=>$catalog['catalogVersion'],'membershipRevision'=>2]);
$before=mpm_root_snapshot($store);
$pdo->exec("CREATE TRIGGER membership_purchase_test_reject_root BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='membership-purchase-test-rejection'");
try {
    try { $peerService->commit($token,$child['id'],['quoteId'=>$intent2['quoteId'],'requestId'=>'commit-mysql-003']); throw new RuntimeException('Expected injected MySQL root write failure'); }
    catch (PDOException $e) { mpm_check(str_contains($e->getMessage(),'membership-purchase-test-rejection'), 'injected authoritative state write failure reached commit'); }
    mpm_check(mpm_root_snapshot($store)===$before, 'root state, purchase, receipt, normalized ledger, and ledger rows fully rolled back');
} finally { $pdo->exec('DROP TRIGGER IF EXISTS membership_purchase_test_reject_root'); }

$retry=$peerService->commit($token,$child['id'],['quoteId'=>$intent2['quoteId'],'requestId'=>'commit-mysql-003']);
$state=$store->read();
mpm_check($retry['status']==='SUCCESS' && $retry['walletAmount']==='9225.94', 'rolled-back request id remains available and succeeds exactly once');
mpm_check($state['walletBalances'][$identity['id']]===922594 && mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchases')===2, 'two successful purchases match root balance and normalized purchase count');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM membership_purchase_receipts')===3, 'failed attempt left no receipt and successful retry wrote one');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM ledger_transactions')===2 && mpm_count($pdo,'SELECT COUNT(*) FROM ledger_entries')===8, 'two purchase transactions have balanced payer and system-ledger entries');
mpm_check(mpm_count($pdo,'SELECT COUNT(*) FROM membership_cost_coverage')===2 && mpm_count($pdo,'SELECT COUNT(*) FROM wallet_event_metadata')===4, 'financial coverage and event metadata match committed wallet events');
$balance=$pdo->query("SELECT w.available_balance FROM wallets w JOIN runtime_account_links l ON l.account_id=w.account_id WHERE l.public_id='purchase-parent' AND w.currency='CNY'")->fetchColumn();
mpm_check((string)$balance==='9225.94', 'normalized payer wallet agrees with authoritative root balance');

// Exercise migration 018 with a real app_state registration that projects the
// newly permitted purchase action and binding source into the same MySQL txn.
$invites=new InvitationService($store);
$draft=$invites->draft($identity['id']);
$basic=null;foreach((new MembershipCatalog())->read($state)['plans'] as $plan)if($plan['planCode']==='BASIC')$basic=$plan;
if(!$basic)throw new RuntimeException('BASIC plan missing for invite-registration validation');
$registration=$service->registerInvited($token,[
    'draftId'=>$draft['draftId'],'name'=>'MySQL正式下级','password'=>'MysqlChild_123','confirmPassword'=>'MysqlChild_123',
    'rewardRate'=>2,'planCode'=>'BASIC','catalogVersion'=>$catalog['catalogVersion'],'planRevision'=>$basic['revision'],
    'requestId'=>'invite-mysql-001',
]);
$state=$store->read();
$checkPurchase=$pdo->prepare("SELECT COUNT(*) FROM membership_purchases WHERE purchase_id=? AND action='INVITE_REGISTRATION'");
$checkPurchase->execute([$registration['purchaseId']]);
$checkBinding=$pdo->prepare("SELECT COUNT(*) FROM membership_bindings WHERE binding_id=? AND source_type='INVITE_REGISTRATION'");
$checkBinding->execute([$registration['purchase']['bindingId']]);
mpm_check($registration['purchase']['action']==='INVITE_REGISTRATION' && $registration['membershipStatus']==='PAID', 'invited account registration binds a paid plan under migration 018');
mpm_check((int)$checkPurchase->fetchColumn()===1, 'invite purchase action is projected by MySQL CHECK');
mpm_check((int)$checkBinding->fetchColumn()===1, 'invite membership source is projected by MySQL CHECK');
$normalizedBalance=$pdo->prepare('SELECT w.available_balance FROM wallets w JOIN runtime_account_links l ON l.account_id=w.account_id WHERE l.public_id=? AND w.currency=\'CNY\'');
$normalizedBalance->execute([$identity['id']]);
mpm_check((string)$normalizedBalance->fetchColumn()===$registration['purchase']['walletAmount'], 'invite payment, rebate, and normalized account wallet commit together');

echo 'PASSED '.$passed.' membership-purchase MySQL assertions. Database: '.getenv('DB_NAME').PHP_EOL;
