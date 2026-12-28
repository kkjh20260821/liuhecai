<?php
/** Compare an older backup and a newer backup without echoing business data. */
if($argc!==3){fwrite(STDERR,"Usage: php scripts/verify-local-business-migration.php <before-backup> <after-backup>\n");exit(2);}
require __DIR__.'/bootstrap.php';
use app\support\AccountDirectory;

function sections(array $state):array{
    $primary=AccountDirectory::primary($state)['id'];
    return [$primary=>$state]+($state['accountBusiness']??[]);
}
function snapshot(string $dir):array{
    $state=json_decode(file_get_contents($dir.'/state.json'),true,512,JSON_THROW_ON_ERROR);
    $path=$dir.'/wechat-inbox.sqlite';
    $db=is_file($path)?new SQLite3($path,SQLITE3_OPEN_READONLY):null;
    if($db)$db->enableExceptions(true);
    return [$state,$db];
}
function payload(?SQLite3 $db,string $owner,string $id,array $row):array{
    if(is_string($row['content']??null))return [$row['content'],(string)($row['raw_xml']??'')];
    if(!$db)throw new RuntimeException('Body index has no SQLite snapshot');
    $stmt=$db->prepare('SELECT payload_digest,content,raw_xml FROM wechat_message_bodies WHERE owner_id=:owner AND receipt_id=:id');
    $stmt->bindValue(':owner',$owner,SQLITE3_TEXT);$stmt->bindValue(':id',$id,SQLITE3_TEXT);
    $result=$stmt->execute();$saved=$result->fetchArray(SQLITE3_ASSOC);$result->finalize();$stmt->close();
    if(!$saved||$saved['payload_digest']!==($row['payloadDigest']??null))throw new RuntimeException('Referenced WeChat body is missing or changed');
    return [$saved['content'],$row['raw_xml']??$saved['raw_xml']];
}
try{
    [$old,$oldDb]=snapshot($argv[1]);[$new,$newDb]=snapshot($argv[2]);
    $newSections=sections($new);$out=['existingOrders'=>0,'unchangedOrders'=>0,'existingWechatReceipts'=>0,'exactWechatPayloads'=>0,'migratedWechatPayloads'=>0,'retainedStatisticsReports'=>0];
    foreach(sections($old) as $owner=>$oldBusiness){
        $newBusiness=$newSections[$owner]??[];
        $orders=array_column($newBusiness['orders']??[],null,'id');
        foreach($oldBusiness['orders']??[] as $order){
            $id=$order['id'];if(!isset($orders[$id]))throw new RuntimeException('A baseline order is missing');
            $out['existingOrders']++;if($orders[$id]===$order)$out['unchangedOrders']++;
        }
        foreach($oldBusiness['wechatInbox']??[] as $id=>$row){
            $fresh=$newBusiness['wechatInbox'][$id]??null;
            if(!$fresh||($fresh['payloadDigest']??null)!==($row['payloadDigest']??null))throw new RuntimeException('A baseline WeChat receipt is missing or changed');
            $out['existingWechatReceipts']++;
            if(payload($oldDb,(string)$owner,$id,$row)!==payload($newDb,(string)$owner,$id,$fresh))throw new RuntimeException('A WeChat body or raw XML changed');
            $out['exactWechatPayloads']++;
            if(!isset($fresh['content'])&&!isset($fresh['raw_xml']))$out['migratedWechatPayloads']++;
        }
    }
    foreach($old['currentDocumentRuns']??[] as $id=>$report){
        if(!isset($new['currentDocumentRuns'][$id]))throw new RuntimeException('A baseline statistics report is missing');
        $out['retainedStatisticsReports']++;
    }
    echo json_encode($out,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Business migration verification failed: '.$e->getMessage().PHP_EOL);exit(1);}
