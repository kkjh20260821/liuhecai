<?php
require __DIR__.'/bootstrap.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))throw new RuntimeException('Use a dedicated local *_validation database');
use app\support\{AccountDirectory,AccountStore,JsonStore,MySqlStore,PlayRules};

$pdo=database_connection();
if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Use a fresh validation database');
$store=new MySqlStore();$passed=0;$tag='business_sql_'.bin2hex(random_bytes(4));
function business_sql_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function business_sql_row(PDO $pdo,string $sql,array $values=[]):array{$stmt=$pdo->prepare($sql);$stmt->execute($values);$row=$stmt->fetch();return $row?:[];}

business_sql_check($store->normalizedBusinessReady(),'normalized business projection activates only with its complete migration set');
business_sql_check((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0,'empty runtime state produces no fabricated order');

$owner=$tag.'_owner';$child=$tag.'_child';
$ownerRow=array_merge(AccountDirectory::primary(JsonStore::seed()),[
    'id'=>$owner,'login'=>$owner.'@example.test','displayName'=>'SQL验证上级','passwordHash'=>password_hash('isolated-test',PASSWORD_DEFAULT),
    'parentId'=>null,'depth'=>0,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS,'status'=>'ACTIVE','revision'=>1,
]);
$childRow=['id'=>$child,'login'=>$child.'@example.test','displayName'=>'SQL验证下级','passwordHash'=>password_hash('isolated-child',PASSWORD_DEFAULT),
    'parentId'=>$owner,'depth'=>1,'roles'=>['BOSS'],'permissions'=>AccountDirectory::PERMISSIONS,'status'=>'ACTIVE','membershipStatus'=>'TRIAL','revision'=>1];
$manager=['id'=>'manager','name'=>'管理员/补货','shortName'=>'管理','kind'=>'MANAGER','version'=>1,'status'=>'ACTIVE'];
$seller=['id'=>'42','name'=>'SQL验证业务员','shortName'=>'员','kind'=>'SALESPERSON','shareRate'=>15,'version'=>1,'status'=>'ACTIVE','wechatName'=>'','wechatId'=>'','remark'=>'','recordSelfMessage'=>false];
$itemA=['id'=>'item_sql_a','selection'=>[1],'number'=>1,'amount'=>'10.00','cents'=>1000];
$itemB=['id'=>'item_sql_b','selection'=>[2],'number'=>2,'amount'=>'10.00','cents'=>1000];
$primaryOrder=['id'=>'order_sql_primary','requestId'=>'req_sql_primary','ownerId'=>$owner,'salespersonId'=>'42','salespersonName'=>$seller['name'],
    'lotteryCode'=>'MACAU','issueNumber'=>'2026327','playName'=>'特码','playCode'=>'TE_MA','totalAmount'=>'20.00','combinationCount'=>2,
    'status'=>'RECORDED','createdAt'=>'2026-11-25 12:00:00','items'=>[$itemA,$itemB],'configSnapshot'=>['oddsA'=>'47.00']];
$playOrders=[];$playIndex=0;
foreach(PlayRules::definitions() as $playName=>$definition){
    $values=match($definition['kind']){'生肖'=>PlayRules::ZODIACS,'尾数'=>range(0,9),default=>range(1,49)};
    $selection=array_slice($values,0,(int)$definition['size']);$id='order_sql_play_'.$playIndex;$itemId='item_sql_play_'.$playIndex;
    $playOrders[]=['id'=>$id,'requestId'=>'req_sql_play_'.$playIndex,'ownerId'=>$owner,'salespersonId'=>'manager','salespersonName'=>'管理员/补货',
        'lotteryCode'=>'MACAU','issueNumber'=>'2026327','playName'=>$playName,'playCode'=>PlayRules::codes()[$playName],'totalAmount'=>'1.00','combinationCount'=>1,
        'status'=>'RECORDED','createdAt'=>'2026-11-25 11:00:00','items'=>[['id'=>$itemId,'selection'=>$selection,'amount'=>'1.00','cents'=>100]],'configSnapshot'=>[]];
    $playIndex++;
}
$childOrder=['id'=>'order_sql_child','requestId'=>'req_sql_child','ownerId'=>$child,'salespersonId'=>'manager','salespersonName'=>'管理员/补货',
    'lotteryCode'=>'HONGKONG','issueNumber'=>'2026999','playName'=>'特码','playCode'=>'TE_MA','totalAmount'=>'5.00','combinationCount'=>1,
    'status'=>'RECORDED','createdAt'=>'2026-11-25 13:00:00','items'=>[['id'=>'item_sql_child','selection'=>[49],'number'=>49,'amount'=>'5.00','cents'=>500]],'configSnapshot'=>[]];
$sourceIssueCatalog=json_decode((string)file_get_contents(dirname(__DIR__).'/database/seeds/issues-source-20261124.json'),true,512,JSON_THROW_ON_ERROR);
$sourceWinningMetadata=[];foreach($sourceIssueCatalog['markets']['HONGKONG']['items'] as $sourceRow)if(($sourceRow['issueNumber']??null)==='2026123')$sourceWinningMetadata=$sourceRow['winningNumbers'];

$store->update(function(array $state)use($ownerRow,$childRow,$seller,$manager,$primaryOrder,$playOrders,$childOrder,$owner,$child,$sourceWinningMetadata){
    $state['identity']=$ownerRow;$state['accounts']=[$child=>$childRow];
    $state['issueSettings']=['macau'=>'18:42:17','hongkong'=>'17:30:00','revision'=>3];
    foreach($state['issueCatalog']['markets']['HONGKONG']['items'] as &$issueRow)if(($issueRow['issueNumber']??null)==='2026123')$issueRow['winningNumbers']=$sourceWinningMetadata;
    unset($issueRow);
    $state['salespersons']=[$manager,$seller];$state['orders']=array_merge([$primaryOrder],$playOrders);
    $state['accountBusiness'][$child]=['salespersons'=>[$manager],'orders'=>[$childOrder],'issueSettings'=>['macau'=>'16:25:37','hongkong'=>'21:30:00','revision'=>7]];
    return $state;
});

$ownerLink=$pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=?');$ownerLink->execute([$owner]);$ownerAccount=(int)$ownerLink->fetchColumn();
$childLink=$pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=?');$childLink->execute([$child]);$childAccount=(int)$childLink->fetchColumn();
$primaryCount=$pdo->prepare('SELECT COUNT(*) FROM runtime_order_links l JOIN orders o ON o.id=l.order_id WHERE l.owner_public_id=? AND o.owner_account_id=?');$primaryCount->execute([$owner,$ownerAccount]);
$childCount=$pdo->prepare('SELECT COUNT(*) FROM runtime_order_links l JOIN orders o ON o.id=l.order_id WHERE l.owner_public_id=? AND o.owner_account_id=?');$childCount->execute([$child,$childAccount]);
business_sql_check($ownerAccount>0&&$childAccount>0&&$ownerAccount!==$childAccount,'runtime account IDs are explicitly mapped and tenant scoped');
$catalogMarkets=$pdo->query('SELECT lottery_code,current_issue_number,TIME_FORMAT(draw_time,\'%H:%i:%s\') AS draw_time,source_ref,origin,captured_at FROM runtime_issue_catalog_state ORDER BY lottery_code')->fetchAll();
$catalogEntries=$pdo->query('SELECT lottery_code,COUNT(*) AS n FROM runtime_issue_catalog_entries GROUP BY lottery_code ORDER BY lottery_code')->fetchAll();
business_sql_check(count($catalogMarkets)===2&&$catalogMarkets[0]['lottery_code']==='HONGKONG'&&$catalogMarkets[0]['current_issue_number']==='2026124'&&$catalogMarkets[0]['draw_time']==='21:30:00'&&$catalogMarkets[1]['lottery_code']==='MACAU'&&$catalogMarkets[1]['current_issue_number']==='2026327'&&$catalogMarkets[1]['draw_time']==='21:34:00','normalized catalog stores each market current pointer and draw time');
business_sql_check(count($catalogEntries)===2&&(int)$catalogEntries[0]['n']===2&&(int)$catalogEntries[1]['n']===2,'normalized catalog membership is separate from order-only issue placeholders');
$settingsQuery=$pdo->prepare("SELECT lottery_code,daily_open_time,version FROM account_issue_settings WHERE account_id=? ORDER BY FIELD(lottery_code,'MACAU','HONGKONG')");
$settingsQuery->execute([$ownerAccount]);$ownerSettings=$settingsQuery->fetchAll();$settingsQuery->execute([$childAccount]);$childSettings=$settingsQuery->fetchAll();
business_sql_check(count($ownerSettings)===2&&$ownerSettings[0]['daily_open_time']==='18:42:17'&&(int)$ownerSettings[0]['version']===3&&$ownerSettings[1]['daily_open_time']==='18:42:17','primary Macau preference is normalized and Hong Kong records the inherited time');
business_sql_check(count($childSettings)===2&&$childSettings[0]['daily_open_time']==='16:25:37'&&(int)$childSettings[0]['version']===7&&$childSettings[1]['daily_open_time']==='16:25:37','child issue settings remain isolated and Hong Kong inherits within that account');
$pdo->prepare('UPDATE account_issue_settings SET daily_open_time=? WHERE account_id=?')->execute(['18:42:18',$ownerAccount]);
$sqlProjectedRead=$store->read();$childProjectedRead=AccountStore::snapshot($sqlProjectedRead,$child);
$rawAppState=json_decode((string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
business_sql_check($rawAppState['issueSettings']['macau']==='18:42:17'&&$sqlProjectedRead['issueSettings']['macau']==='18:42:18'&&(int)$sqlProjectedRead['issueSettings']['revision']===3,'MySqlStore reads current root preferences from the normalized SQL projection');
business_sql_check($childProjectedRead['issueSettings']['macau']==='16:25:37'&&$childProjectedRead['issueSettings']['revision']===7,'MySqlStore applies child SQL preferences to the account-scoped business snapshot');
$pdo->prepare('UPDATE account_issue_settings SET daily_open_time=? WHERE account_id=?')->execute(['18:42:17',$ownerAccount]);
$rawAppState=json_decode((string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$rawMacauStatus=null;foreach($rawAppState['issueCatalog']['markets']['MACAU']['items'] as $issueRow)if($issueRow['issueNumber']==='2026327')$rawMacauStatus=$issueRow['status'];
$rawMacauCurrent=$rawAppState['issueCatalog']['markets']['MACAU']['current'];$rawMacauDrawTime=$rawAppState['issueCatalog']['markets']['MACAU']['drawTime'];
$pdo->prepare('UPDATE issues SET status=? WHERE lottery_code=? AND issue_number=?')->execute(['CLOSED','MACAU','2026327']);
$sqlCatalogRead=$store->read()['issueCatalog'];$projectedMacauStatus=null;foreach($sqlCatalogRead['markets']['MACAU']['items'] as $issueRow)if($issueRow['issueNumber']==='2026327')$projectedMacauStatus=$issueRow['status'];
business_sql_check($rawMacauStatus==='OPEN'&&$projectedMacauStatus==='CLOSED','MySqlStore overlays relational issue status instead of returning stale app_state values');
$pdo->prepare('UPDATE issues SET status=? WHERE lottery_code=? AND issue_number=?')->execute([$rawMacauStatus,'MACAU','2026327']);
$pdo->prepare('UPDATE runtime_issue_catalog_state SET current_issue_number=?,draw_time=? WHERE lottery_code=?')->execute(['2026326','20:00:00','MACAU']);
$sqlCatalogRead=$store->read()['issueCatalog'];
business_sql_check($rawMacauCurrent==='2026327'&&$rawMacauDrawTime==='21:34:00'&&$sqlCatalogRead['markets']['MACAU']['current']==='2026326'&&$sqlCatalogRead['markets']['MACAU']['drawTime']==='20:00:00','MySqlStore overlays normalized catalog membership pointer and draw schedule');
$pdo->prepare('UPDATE runtime_issue_catalog_state SET current_issue_number=?,draw_time=? WHERE lottery_code=?')->execute([$rawMacauCurrent,$rawMacauDrawTime,'MACAU']);
$rawCatalogSource=$rawAppState['issueCatalog']['source'];$pdo->exec("UPDATE runtime_issue_catalog_state SET source_ref='sql-provenance-read-test'");
$sqlCatalogRead=$store->read()['issueCatalog'];
business_sql_check($rawCatalogSource==='local-demo-fixture'&&$sqlCatalogRead['source']==='sql-provenance-read-test','MySqlStore overlays catalog provenance from the normalized market state');
foreach($catalogMarkets as $marketRow)$pdo->prepare('UPDATE runtime_issue_catalog_state SET source_ref=?,origin=?,captured_at=? WHERE lottery_code=?')->execute([$marketRow['source_ref'],$marketRow['origin'],$marketRow['captured_at'],$marketRow['lottery_code']]);
$resultLink=business_sql_row($pdo,'SELECT r.id,r.regular_numbers,r.winning_metadata FROM draw_results r JOIN issues i ON i.id=r.issue_id AND r.version=i.result_version WHERE i.lottery_code=? AND i.issue_number=?',['HONGKONG','2026123']);
$alternateNumbers=[1,32,18,12,47,45];$alternateMetadata=json_decode((string)$resultLink['winning_metadata'],true,512,JSON_THROW_ON_ERROR);$alternateMetadata[0]['number']='01';$alternateMetadata[0]['color']='red';
$pdo->prepare('UPDATE draw_results SET regular_numbers=?,winning_metadata=? WHERE id=?')->execute([json_encode($alternateNumbers,JSON_THROW_ON_ERROR),json_encode($alternateMetadata,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),(int)$resultLink['id']]);
$sqlCatalogRead=$store->read()['issueCatalog'];$projectedResult=null;foreach($sqlCatalogRead['markets']['HONGKONG']['items'] as $issueRow)if($issueRow['issueNumber']==='2026123')$projectedResult=$issueRow;
business_sql_check(($projectedResult['numbers']??null)===$alternateNumbers&&($projectedResult['special']??null)===41&&($projectedResult['winningNumbers']??null)===$alternateMetadata,'MySqlStore overlays numbers and source-visible result metadata from the relational result version');
$pdo->prepare('UPDATE draw_results SET regular_numbers=?,winning_metadata=? WHERE id=?')->execute([$resultLink['regular_numbers'],$resultLink['winning_metadata'],(int)$resultLink['id']]);
business_sql_check((int)$primaryCount->fetchColumn()===count($playOrders)+1&&(int)$childCount->fetchColumn()===1,'each account projects only its own submitted orders');
$playCount=$pdo->prepare('SELECT COUNT(DISTINCT i.play_code) FROM runtime_order_links l JOIN order_items i ON i.order_id=l.order_id WHERE l.owner_public_id=?');$playCount->execute([$owner]);
business_sql_check((int)$playCount->fetchColumn()===count(PlayRules::definitions()),'all server-defined play codes satisfy normalized foreign keys');
$primary=business_sql_row($pdo,'SELECT o.total_amount,o.payout_amount,o.settlement_amount,o.config_snapshot,s.kind FROM runtime_order_links l JOIN orders o ON o.id=l.order_id LEFT JOIN salespersons s ON s.owner_account_id=o.owner_account_id AND s.id=o.salesperson_id WHERE l.public_id=? AND l.owner_public_id=?',['order_sql_primary',$owner]);
business_sql_check(($primary['total_amount']??null)==='20.00'&&$primary['payout_amount']===null&&$primary['settlement_amount']===null&&$primary['kind']==='SALESPERSON','amount/config/seller persist while unverified settlement stays NULL');
$items=$pdo->prepare('SELECT COUNT(*),SUM(gross_amount),SUM(combination_count) FROM runtime_order_links l JOIN order_items i ON i.order_id=l.order_id WHERE l.public_id=?');$items->execute(['order_sql_primary']);
$itemTotals=$items->fetch(PDO::FETCH_NUM);business_sql_check((int)$itemTotals[0]===2&&$itemTotals[1]==='20.00'&&(int)$itemTotals[2]===2,'two normalized item rows preserve line amounts and counts');
$unknown=business_sql_row($pdo,'SELECT i.status,i.business_date,i.open_at,i.draw_at FROM runtime_order_links l JOIN orders o ON o.id=l.order_id JOIN issues i ON i.id=o.issue_id WHERE l.public_id=?',['order_sql_child']);
business_sql_check(($unknown['status']??null)==='UNKNOWN'&&$unknown['business_date']===null&&$unknown['open_at']===null&&$unknown['draw_at']===null,'missing historical issue metadata remains explicit NULL/UNKNOWN');
$results=(int)$pdo->query("SELECT COUNT(*) FROM draw_results r JOIN issues i ON i.id=r.issue_id AND r.version=i.result_version WHERE i.lottery_code='HONGKONG' AND i.issue_number='2026123'")->fetchColumn();
business_sql_check($results===1,'current issue result version is stored with source and attribute version');

$store->update(function(array $state)use($child){$state['issueSettings']['macau']='19:10:11';$state['issueSettings']['revision']=4;$state['accountBusiness'][$child]['issueSettings']['macau']='16:26:38';$state['accountBusiness'][$child]['issueSettings']['revision']=8;return $state;});
$settingsQuery->execute([$ownerAccount]);$ownerSettings=$settingsQuery->fetchAll();$settingsQuery->execute([$childAccount]);$childSettings=$settingsQuery->fetchAll();
business_sql_check($ownerSettings[0]['daily_open_time']==='19:10:11'&&(int)$ownerSettings[0]['version']===4&&$ownerSettings[1]['daily_open_time']==='19:10:11'&&$childSettings[0]['daily_open_time']==='16:26:38'&&(int)$childSettings[0]['version']===8,'account preference changes re-project transactionally without cross-account leakage');

$store->update(function(array $state){
    $order=&$state['orders'][0];$order['removedItems']['item_sql_b']=$order['items'][1];$order['items']=[$order['items'][0]];
    $order['totalAmount']='10.00';$order['combinationCount']=1;$order['revision']=1;return $state;
});
$changed=business_sql_row($pdo,'SELECT o.total_amount FROM runtime_order_links l JOIN orders o ON o.id=l.order_id WHERE l.public_id=?',['order_sql_primary']);
$states=$pdo->prepare('SELECT status,COUNT(*) AS n,SUM(gross_amount) AS gross FROM runtime_order_links l JOIN order_items i ON i.order_id=l.order_id WHERE l.public_id=? GROUP BY status ORDER BY status');$states->execute(['order_sql_primary']);$stateRows=$states->fetchAll();
business_sql_check(($changed['total_amount']??null)==='10.00'&&count($stateRows)===2&&$stateRows[0]['status']==='DELETED'&&$stateRows[0]['gross']==='10.00'&&$stateRows[1]['status']==='RECORDED'&&$stateRows[1]['gross']==='10.00','item deletion updates current total and retains the removed row as a tombstone');

$beforeState=json_encode($store->read(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$beforeOrders=(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();$beforeUnknown=(int)$pdo->query("SELECT COUNT(*) FROM issues WHERE lottery_code='MACAU' AND issue_number='2026998'")->fetchColumn();
try{
    $store->update(function(array $state)use($owner){$state['issueSettings']['macau']='10:01:09';$state['orders'][]=['id'=>'order_sql_invalid','ownerId'=>$owner,'salespersonId'=>'missing-seller','lotteryCode'=>'MACAU','issueNumber'=>'2026998','playName'=>'特码','playCode'=>'TE_MA','totalAmount'=>'1.00','status'=>'RECORDED','items'=>[['id'=>'bad_item','selection'=>[3],'amount'=>'1.00']]];return $state;});
    throw new RuntimeException('invalid salesperson order unexpectedly committed');
}catch(RuntimeException $e){business_sql_check(str_contains($e->getMessage(),'salesperson is not linked'),'unknown seller reference rejects the SQL projection');}
$afterState=json_encode($store->read(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$primaryOpenTime=business_sql_row($pdo,'SELECT daily_open_time FROM account_issue_settings WHERE account_id=? AND lottery_code=?',[$ownerAccount,'MACAU']);
business_sql_check($afterState===$beforeState&&($primaryOpenTime['daily_open_time']??null)==='19:10:11'&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===$beforeOrders&&(int)$pdo->query("SELECT COUNT(*) FROM issues WHERE lottery_code='MACAU' AND issue_number='2026998'")->fetchColumn()===$beforeUnknown,'projection failure rolls back app_state, preference, normalized order and placeholder issue together');

$stableOrders=(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();$reopened=new MySqlStore();
business_sql_check($reopened->normalizedBusinessReady()&&(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn()===$stableOrders,'reopen preserves IDs and does not duplicate normalized orders');
echo "PASSED $passed normalized business MySQL assertions. Database: ".getenv('DB_NAME')."\n";
