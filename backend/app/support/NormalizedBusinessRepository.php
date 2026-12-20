<?php
namespace app\support;

/** Account-scoped SQL projection for the order ledger; source settlement stays unknown. */
final class NormalizedBusinessRepository
{
    private \PDO $pdo;

    public function __construct(private MySqlStore $store)
    {
        $this->pdo=$store->connection();
    }

    public static function contentHash(array $state): string
    {
        // Force one re-projection when a new normalized read model is introduced.
        $scope=['normalizedBusinessSchemaVersion'=>6];
        foreach(['identity','accounts','accountBusiness','issueSettings','openingTimeRules','salespersons','orders','zodiacConfigs','temaReplenishments','temaReplenishmentReceipts'] as $key)
            $scope[$key]=$state[$key]??null;
        // SQL reads return canonical Shanghai timestamps; hash the catalog in
        // that same shape so unrelated app_state writes do not re-project it.
        $scope['issueCatalog']=self::canonicalCatalog($state['issueCatalog']??IssueCatalog::seed());
        $scope['managedResultSources']=[];foreach($state['lotteryManagement']??[] as $market=>$config)foreach($config['managedIssues']??[] as $issue=>$policy)if(isset($policy['resultSource']))$scope['managedResultSources'][$market][(string)$issue]=$policy['resultSource'];
        return hash('sha256',json_encode(self::canonicalValue($scope),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    public static function canonicalValue(mixed $value): mixed
    {
        if(!is_array($value))return $value;
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$child)$child=self::canonicalValue($child);
        return $value;
    }

    private static function canonicalCatalog(array $catalog): array
    {
        $out=['source'=>(string)($catalog['source']??''),'markets'=>[]];
        if(array_key_exists('origin',$catalog))$out['origin']=$catalog['origin'];
        if(array_key_exists('capturedAt',$catalog))$out['capturedAt']=self::canonicalDate($catalog['capturedAt']);
        foreach(IssueCatalog::MARKETS as $market){
            $input=$catalog['markets'][$market]??[];$items=[];
            foreach(($input['items']??[]) as $row){
                $item=['issueNumber'=>(string)($row['issueNumber']??''),'businessDate'=>$row['businessDate']??null,
                    'openAt'=>self::canonicalDate($row['openAt']??null),'drawAt'=>self::canonicalDate($row['drawAt']??null),
                    'status'=>(string)($row['status']??''),'numbers'=>array_values($row['numbers']??[]),'special'=>$row['special']??null];
                if(array_key_exists('winningNumbers',$row))$item['winningNumbers']=array_values($row['winningNumbers']??[]);
                $items[]=$item;
            }
            $out['markets'][$market]=['name'=>$input['name']??($market==='MACAU'?'澳门':'香港'),'current'=>array_key_exists('current',$input)&&$input['current']===null?null:(string)($input['current']??''),'drawTime'=>(string)($input['drawTime']??''),'items'=>$items];
            if(isset($input['referenceIssueNumber']))$out['markets'][$market]['referenceIssueNumber']=$input['referenceIssueNumber'];
        }
        return $out;
    }

    private static function canonicalDate(mixed $value): ?string
    {
        if($value===null||$value==='')return null;
        try{return (new \DateTimeImmutable((string)$value,new \DateTimeZone('Asia/Shanghai')))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d\\TH:i:s.uP');}
        catch(\Throwable){return (string)$value;}
    }

    public function mirror(array $state): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('normalized business projection requires an active MySQL transaction');
        $accounts=(new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
        $this->syncPlayDefinitions();
        $this->syncIssueCatalog($state);
        foreach(AccountDirectory::all($state) as $owner=>$identity){
            $owner=(string)$owner;
            if(!isset($accounts[$owner]))throw new \RuntimeException('business owner has no normalized account link');
            $snapshot=AccountStore::snapshot($state,$owner);
            $this->syncIssueSettings($accounts[$owner],$snapshot['issueSettings']??[],$snapshot['_openingTimes']??[]);
            $salespersons=$this->syncSalespersons($owner,$accounts[$owner],$snapshot['salespersons']??[],$accounts);
            $this->syncOrders($owner,$accounts[$owner],$salespersons,$snapshot['orders']??[],$snapshot);
            if($this->store->normalizedReplenishmentReady())
                $this->syncTemaReplenishments($owner,$accounts[$owner],$snapshot['temaReplenishments']??[], $snapshot['temaReplenishmentReceipts']??[]);
        }
    }

    /** Append-only operation log plus idempotency receipt, in the caller's root transaction. */
    private function syncTemaReplenishments(string $owner,int $ownerId,mixed $rows,mixed $receipts): void
    {
        if(!is_array($rows)||!array_is_list($rows)||!is_array($receipts))throw new \RuntimeException('replenishment log collection is invalid');
        $find=$this->pdo->prepare('SELECT id,owner_account_id,payload_hash,request_payload_hash FROM tema_replenishments WHERE owner_account_id=? AND public_id=? FOR UPDATE');
        $insert=$this->pdo->prepare('INSERT INTO tema_replenishments(owner_account_id,issue_id,public_id,request_id,operation_type,operation_value,odds,total_amount,number_count,numbers_json,number_amounts_json,view_revision,request_payload_hash,payload_hash,response_payload,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insertItem=$this->pdo->prepare('INSERT INTO tema_replenishment_items(replenishment_id,owner_account_id,line_no,number_value,amount) VALUES (?,?,?,?,?)');
        $seenPublic=[];$seenRequest=[];
        foreach($rows as $row){
            if(!is_array($row)||($row['ownerId']??null)!==$owner)throw new \RuntimeException('replenishment owner partition is invalid');
            $publicId=(string)($row['id']??'');$requestId=(string)($row['requestId']??'');$market=(string)($row['lotteryCode']??'');$issueNumber=(string)($row['issueNumber']??'');
            if(!preg_match('/^replenishment_[a-f0-9]{24}$/D',$publicId)||isset($seenPublic[$publicId])||!preg_match('/^[0-9a-f-]{36}$/D',$requestId)||isset($seenRequest[$requestId]))
                throw new \RuntimeException('replenishment public or request ID is invalid or duplicated');
            $seenPublic[$publicId]=true;$seenRequest[$requestId]=true;
            if(!in_array($market,IssueCatalog::MARKETS,true)||!preg_match('/^\d{7}$/D',$issueNumber))throw new \RuntimeException('replenishment issue reference is invalid');
            if(!in_array($row['operationType']??null,['AVERAGE','NUMBERS'],true))throw new \RuntimeException('replenishment operation type is invalid');
            $receipt=$receipts[$requestId]??null;
            if(!is_array($receipt)||!is_array($receipt['response']??null)||($receipt['response']['id']??null)!==$publicId||!is_string($receipt['payloadHash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$receipt['payloadHash']))
                throw new \RuntimeException('replenishment idempotency receipt is missing or inconsistent');
            $payloadHash=(string)$receipt['payloadHash'];
            $response=$receipt['response'];
            $responseJson=json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $created=self::dateValue($row['createdAt']??null);
            if($created===null)throw new \RuntimeException('replenishment timestamp is missing');
            $recordHash=hash('sha256',$payloadHash.'|'.$publicId.'|'.$created);
            $find->execute([$ownerId,$publicId]);$existing=$find->fetch();
            if($existing!==false){
                if((int)$existing['owner_account_id']!==$ownerId||!hash_equals((string)$existing['payload_hash'],$recordHash)||!hash_equals((string)$existing['request_payload_hash'],$payloadHash))throw new \RuntimeException('persisted replenishment log is immutable');
                continue;
            }
            $issueId=$this->findIssue($market,$issueNumber);
            if($issueId===false)throw new \RuntimeException('replenishment issue is absent from the normalized issue catalog');
            $items=$row['items']??null;
            if(!is_array($items)||!array_is_list($items)||!$items||count($items)>49)throw new \RuntimeException('replenishment items are invalid');
            $numberList=[];$numberAmounts=[];$total=0;$normalized=[];$seenNumber=[];
            foreach($items as $item){
                if(!is_array($item))throw new \RuntimeException('replenishment item is invalid');
                $number=$item['number']??null;
                if(!is_int($number)||$number<1||$number>49||isset($seenNumber[$number]))throw new \RuntimeException('replenishment item number is invalid');
                $seenNumber[$number]=true;$amount=self::moneyCents($item['amount']??null,false);$total+=$amount;
                $numberList[]=$number;$numberAmounts[]=['number'=>$number,'amount'=>self::money($amount)];$normalized[]=[$number,self::money($amount)];
            }
            sort($numberList,SORT_NUMERIC);
            $computedTotal=array_sum(array_map(fn($entry)=>self::moneyCents($entry[1],false),$normalized));
            $claimed=self::moneyCents($row['totalAmount']??null,false);
            if($computedTotal!==$claimed||count($items)!==(int)($row['numberCount']??0))throw new \RuntimeException('replenishment item total does not match its operation');
            $operationValue=self::moneyCents($row['operationValue']??null,false);
            $oddsText=(string)($row['odds']??'');if(!preg_match('/^(?:[1-9]\d{0,3})(?:\.\d{1,3})?$/D',$oddsText)||(float)$oddsText<=1)throw new \RuntimeException('replenishment odds are invalid');
            $viewRevision=$row['viewRevision']??null;if($viewRevision!==null&&(!is_string($viewRevision)||!preg_match('/^[a-f0-9]{64}$/D',$viewRevision)))throw new \RuntimeException('replenishment view revision is invalid');
            $insert->execute([$ownerId,$issueId,$publicId,$requestId,$row['operationType'],self::money($operationValue),$oddsText,self::money($claimed),count($items),
                json_encode($numberList,JSON_THROW_ON_ERROR),json_encode($numberAmounts,JSON_THROW_ON_ERROR),$viewRevision,$payloadHash,$recordHash,$responseJson,$created]);
            $recordId=(int)$this->pdo->lastInsertId();
            foreach($normalized as $index=>$entry)$insertItem->execute([$recordId,$ownerId,$index+1,$entry[0],$entry[1]]);
        }
        if(count($seenRequest)!==count($receipts))throw new \RuntimeException('orphan replenishment idempotency receipt exists');
    }

    private function syncPlayDefinitions(): void
    {
        $stmt=$this->pdo->prepare('INSERT INTO play_definitions(code,group_code,label,selection_kind,selection_size,supports_drag_head,single_selection,max_combinations,active) VALUES (?,?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE group_code=VALUES(group_code),label=VALUES(label),selection_kind=VALUES(selection_kind),selection_size=VALUES(selection_size),supports_drag_head=VALUES(supports_drag_head),single_selection=VALUES(single_selection),active=1');
        foreach(PlayRules::definitions() as $name=>$rule){
            $code=PlayRules::codes()[$name];
            $group=$rule['single']?'NO_HIT':($rule['size']>1?'COMBINATION':match($rule['kind']){'生肖'=>'ZODIAC','尾数'=>'TAIL',default=>'NUMBER'});
            $stmt->execute([$code,$group,$name,$rule['kind'],(int)$rule['size'],(int)($rule['size']>1&&!$rule['single']),(int)($rule['size']===1),5000]);
        }
    }

    /** Persist each account's Macau preference; Hong Kong is an explicit inherited projection. */
    private function syncIssueSettings(int $accountId, mixed $settings,array $resolved=[]): void
    {
        if (!is_array($settings)) throw new \RuntimeException('account issue settings are invalid');
        $openTime=$settings['macau']??'17:30:00';
        if (!is_string($openTime)||!preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d(?::[0-5]\\d)?$/D',$openTime))
            throw new \RuntimeException('account Macau open time is invalid');
        if (strlen($openTime)===5) $openTime.=':00';
        $revision=$settings['revision']??0;
        if ((!is_int($revision)&&!is_string($revision))||!preg_match('/^(?:0|[1-9]\\d{0,8})$/D',(string)$revision))
            throw new \RuntimeException('account issue settings revision is invalid');
        $statement=$this->pdo->prepare('INSERT INTO account_issue_settings(account_id,lottery_code,daily_open_time,version) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE daily_open_time=VALUES(daily_open_time),version=VALUES(version)');
        foreach (['MACAU','HONGKONG'] as $market) $statement->execute([$accountId,$market,$resolved[$market]['openTime']??$openTime,(int)$revision]);
    }

    private function syncIssueCatalog(array $state): void
    {
        $catalog=IssueCatalog::validate($state['issueCatalog']??IssueCatalog::seed(),true);
        $saveMarket=$this->pdo->prepare('INSERT INTO runtime_issue_catalog_state(lottery_code,current_issue_number,draw_time,source_ref,origin,captured_at,snapshot_hash,updated_at) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE current_issue_number=VALUES(current_issue_number),draw_time=VALUES(draw_time),source_ref=VALUES(source_ref),origin=VALUES(origin),captured_at=VALUES(captured_at),snapshot_hash=VALUES(snapshot_hash),updated_at=VALUES(updated_at)');
        $removeEntries=$this->pdo->prepare('DELETE FROM runtime_issue_catalog_entries WHERE lottery_code=?');
        $saveEntry=$this->pdo->prepare('INSERT INTO runtime_issue_catalog_entries(lottery_code,issue_number,source_ordinal) VALUES (?,?,?)');
        foreach(IssueCatalog::MARKETS as $market){
            $marketState=$catalog['markets'][$market];
            foreach($marketState['items'] as $row){
                $issueId=$this->upsertIssue($market,$row['issueNumber'],$row['status'],$row['businessDate'],$row['openAt']??null,$row['drawAt'],0);
                $version=$this->syncDrawResult($state,$catalog,$row,$issueId,$market);
                $this->pdo->prepare('UPDATE issues SET result_version=? WHERE id=?')->execute([$version,$issueId]);
            }
            $removeEntries->execute([$market]);
            foreach($marketState['items'] as $position=>$row)$saveEntry->execute([$market,$row['issueNumber'],$position]);
            $source=(string)$catalog['source'];$origin=$catalog['origin']??null;
            if($source===''||strlen($source)>255||($origin!==null&&(!is_string($origin)||strlen($origin)>255)))throw new \RuntimeException('issue catalog provenance is invalid');
            $capturedAt=self::dateValue($catalog['capturedAt']??null);
            $snapshotHash=hash('sha256',json_encode(self::canonicalCatalog(['source'=>'','markets'=>[$market=>$marketState]])['markets'][$market],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            $saveMarket->execute([$market,$marketState['current'],$marketState['drawTime'],$source,$origin,$capturedAt,$snapshotHash,date('Y-m-d H:i:s.u')]);
        }
    }

    private function syncDrawResult(array $state,array $catalog,array $row,int $issueId,string $market): int
    {
        $numbers=$row['numbers']??[];
        if(!$numbers)return 0;
        $year=(int)substr((string)$row['issueNumber'],0,4);$zodiac=ZodiacConfig::forIssue($state,(string)$row['issueNumber']);
        $attributeVersion='LOCAL_ZODIAC_'.$year.'_R'.(int)$zodiac['revision'];
        $source=(string)($state['lotteryManagement'][$market]['managedIssues'][$row['issueNumber']]['resultSource']??$catalog['source']??'UNVERIFIED');
        if($source===''||strlen($source)>255)throw new \RuntimeException('issue source reference is invalid');
        $regular=json_encode(array_values($numbers),JSON_THROW_ON_ERROR);
        $special=(int)$row['special'];
        $winningMetadata=array_key_exists('winningNumbers',$row)?$row['winningNumbers']:null;
        $metadataJson=$winningMetadata===null?null:json_encode($winningMetadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $find=$this->pdo->prepare('SELECT version,regular_numbers,special_number,winning_metadata,attribute_version,source_ref FROM draw_results WHERE issue_id=? ORDER BY version DESC');
        $find->execute([$issueId]);$versions=$find->fetchAll();$latest=0;
        foreach($versions as $existing){
            $version=(int)$existing['version'];$latest=max($latest,$version);
            $storedNumbers=json_decode((string)$existing['regular_numbers'],true,512,JSON_THROW_ON_ERROR);
            $storedMetadata=$existing['winning_metadata']===null?null:json_decode((string)$existing['winning_metadata'],true,512,JSON_THROW_ON_ERROR);
            if(array_values($storedNumbers)===array_values($numbers)&&(int)$existing['special_number']===$special&&$storedMetadata===$winningMetadata&&$existing['attribute_version']===$attributeVersion&&$existing['source_ref']===$source)return $version;
        }
        $version=$latest+1;$published=self::dateValue($row['publishedAt']??null);
        $insert=$this->pdo->prepare('INSERT INTO draw_results(issue_id,version,regular_numbers,winning_metadata,special_number,attribute_version,source_ref,published_at) VALUES (?,?,?,?,?,?,?,?)');
        $insert->execute([$issueId,$version,$regular,$metadataJson,$special,$attributeVersion,$source,$published]);
        return $version;
    }

    private function findIssue(string $market,string $number): int|false
    {
        $stmt=$this->pdo->prepare('SELECT id FROM issues WHERE lottery_code=? AND issue_number=? FOR UPDATE');
        $stmt->execute([$market,$number]);$id=$stmt->fetchColumn();return $id===false?false:(int)$id;
    }

    private function upsertIssue(string $market,string $number,string $status,?string $businessDate,?string $openAt,?string $drawAt,int $resultVersion): int
    {
        $id=$this->findIssue($market,$number);
        if($id===false){
            $stmt=$this->pdo->prepare('INSERT INTO issues(lottery_code,issue_number,business_date,open_at,close_at,draw_at,status,result_version) VALUES (?,?,?,?,NULL,?,?,?)');
            $stmt->execute([$market,$number,$businessDate,self::dateValue($openAt),self::dateValue($drawAt),$status,$resultVersion]);
            return (int)$this->pdo->lastInsertId();
        }
        $stmt=$this->pdo->prepare('UPDATE issues SET business_date=COALESCE(?,business_date),open_at=COALESCE(?,open_at),draw_at=COALESCE(?,draw_at),status=?,result_version=GREATEST(result_version,?) WHERE id=?');
        $stmt->execute([$businessDate,self::dateValue($openAt),self::dateValue($drawAt),$status,$resultVersion,$id]);
        return $id;
    }

    private function ensureOrderIssue(string $market,string $number): int
    {
        $id=$this->findIssue($market,$number);
        if($id!==false)return $id;
        return $this->upsertIssue($market,$number,'UNKNOWN',null,null,null,0);
    }

    /** @return array<string,int> public salesperson ID => normalized row ID */
    private function syncSalespersons(string $owner,int $ownerId,array $rows,array $accountMap): array
    {
        if(!is_array($rows))throw new \RuntimeException('salesperson collection is invalid');
        $find=$this->pdo->prepare('SELECT salesperson_id,owner_account_id FROM runtime_salesperson_links WHERE owner_public_id=? AND public_id=? FOR UPDATE');
        $insert=$this->pdo->prepare('INSERT INTO salespersons(owner_account_id,linked_account_id,name,kind,share_rate,wechat_name,wechat_id,remark,record_self_message,version,status,created_at,updated_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $link=$this->pdo->prepare('INSERT INTO runtime_salesperson_links(owner_public_id,public_id,owner_account_id,salesperson_id,created_at) VALUES (?,?,?,?,?)');
        $update=$this->pdo->prepare('UPDATE salespersons SET linked_account_id=?,name=?,kind=?,share_rate=?,wechat_name=?,wechat_id=?,remark=?,record_self_message=?,version=?,status=?,updated_at=?,deleted_at=? WHERE owner_account_id=? AND id=?');
        $map=[];
        foreach($rows as $row){
            if(!is_array($row))throw new \RuntimeException('salesperson row is invalid');
            $publicId=(string)($row['id']??'');
            if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$publicId))throw new \RuntimeException('salesperson public ID cannot be normalized');
            $find->execute([$owner,$publicId]);$existing=$find->fetch();
            if($existing!==false&&(int)$existing['owner_account_id']!==$ownerId)throw new \RuntimeException('salesperson link owner mismatch');
            $linkedPublic=isset($row['linkedAccountId'])?(string)$row['linkedAccountId']:'';
            if($linkedPublic!==''&&!isset($accountMap[$linkedPublic]))throw new \RuntimeException('linked salesperson account is not normalized');
            $linked=$linkedPublic!==''?$accountMap[$linkedPublic]:null;
            $name=mb_substr((string)($row['name']??''),0,64);
            if($name==='')throw new \RuntimeException('salesperson name is missing');
            $kind=(string)($row['kind']??'SALESPERSON');
            if(!in_array($kind,['MANAGER','SALESPERSON'],true))$kind='SALESPERSON';
            $rate=(string)number_format((float)($row['shareRate']??0),4,'.','');
            if((float)$rate<0||(float)$rate>100)throw new \RuntimeException('salesperson share rate is invalid');
            $status=(string)($row['status']??'ACTIVE');
            if(!in_array($status,['ACTIVE','DISABLED','DELETED'],true))$status='ACTIVE';
            $created=self::dateValue($row['createdAt']??null)??self::dateValue($row['created_at']??null);
            $updated=self::profileUpdatedDate($row['updatedAt']??null)??$created;
            $deleted=self::dateValue($row['deletedAt']??null);
            $values=[$linked,$name,$kind,$rate,mb_substr((string)($row['wechatName']??''),0,128),mb_substr((string)($row['wechatId']??''),0,128),mb_substr((string)($row['remark']??''),0,500),(int)!empty($row['recordSelfMessage']),(int)max(1,(int)($row['version']??1)),$status,$created,$updated,$deleted];
            if($existing===false){
                $insert->execute(array_merge([$ownerId],$values));$id=(int)$this->pdo->lastInsertId();
                $link->execute([$owner,$publicId,$ownerId,$id,$created??date('Y-m-d H:i:s.u')]);
            }else{
                $id=(int)$existing['salesperson_id'];
                $update->execute(array_merge(array_slice($values,0,10),[$updated,$deleted],[$ownerId,$id]));
            }
            $map[$publicId]=$id;
        }
        return $map;
    }

    private function syncOrders(string $owner,int $ownerId,array $salespersons,array $orders,array $snapshot): void
    {
        if(!is_array($orders))throw new \RuntimeException('order collection is invalid');
        $find=$this->pdo->prepare('SELECT order_id,owner_public_id,payload_hash FROM runtime_order_links WHERE public_id=? FOR UPDATE');
        $insert=$this->pdo->prepare('INSERT INTO orders(owner_account_id,salesperson_id,issue_id,order_number,mode,raw_text,status,total_amount,rebate_amount,payout_amount,settlement_amount,config_snapshot,ruleset_version,attribute_version,submitted_at,settled_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $update=$this->pdo->prepare('UPDATE orders SET salesperson_id=?,issue_id=?,order_number=?,mode=?,raw_text=?,status=?,total_amount=?,rebate_amount=?,payout_amount=?,settlement_amount=?,config_snapshot=?,ruleset_version=?,attribute_version=?,submitted_at=?,settled_at=?,deleted_at=? WHERE owner_account_id=? AND id=?');
        $insertLink=$this->pdo->prepare('INSERT INTO runtime_order_links(public_id,owner_public_id,order_id,payload_hash,created_at) VALUES (?,?,?,?,?)');
        $updateLink=$this->pdo->prepare('UPDATE runtime_order_links SET payload_hash=? WHERE public_id=?');
        $deleteItems=$this->pdo->prepare('DELETE FROM order_items WHERE owner_account_id=? AND order_id=?');
        $insertItem=$this->pdo->prepare('INSERT INTO order_items(owner_account_id,order_id,line_no,play_code,selection,selection_key,combination_count,stake_per_unit,gross_amount,config_snapshot,status) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $seen=[];
        foreach($orders as $raw){
            if(!is_array($raw))throw new \RuntimeException('order row is invalid');
            $order=OrderLedger::normalize($raw);$publicId=(string)($order['id']??'');
            if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$publicId)||isset($seen[$publicId]))throw new \RuntimeException('order public ID is invalid or duplicated');
            $seen[$publicId]=true;
            $rowOwner=(string)($order['ownerId']??$owner);
            if($rowOwner!==$owner)throw new \RuntimeException('order owner does not match account partition');
            $market=(string)($order['lotteryCode']??'');$number=(string)($order['issueNumber']??'');
            if(!in_array($market,IssueCatalog::MARKETS,true)||!preg_match('/^\d{7}$/D',$number))throw new \RuntimeException('order issue reference is invalid');
            $issueId=$this->ensureOrderIssue($market,$number);
            $sellerPublic=isset($order['salespersonId'])?(string)$order['salespersonId']:'';
            if($sellerPublic!==''&&!isset($salespersons[$sellerPublic]))throw new \RuntimeException('order salesperson is not linked to its owner');
            $sellerId=$sellerPublic!==''?$salespersons[$sellerPublic]:null;
            $play=(string)($order['playCode']??(PlayRules::codes()[$order['playName']??'']??''));
            if(!in_array($play,PlayRules::codes(),true))throw new \RuntimeException('order play code cannot be normalized');
            $status=(string)($order['status']??'RECORDED');
            if(!preg_match('/^[A-Z_]{1,24}$/D',$status))throw new \RuntimeException('order status is invalid');
            $amountCents=self::moneyCents($order['totalAmount']??null,true);
            $items=$this->itemRows($order,$play,$status);
            $activeCents=array_sum(array_map(fn($item)=>$item['status']==='DELETED'?0:$item['grossCents'],$items));
            if($status!=='DELETED'&&$activeCents!==$amountCents)throw new \RuntimeException('order amount does not equal its active item total');
            $config=is_array($order['configSnapshot']??null)?$order['configSnapshot']:[];
            $configJson=json_encode(self::canonicalValue($config),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $mode=(string)($order['mode']??(!empty($order['rawText'])?'QUICK':'MANUAL'));
            if(!preg_match('/^[A-Z_]{1,24}$/D',$mode))$mode='UNSPECIFIED';
            $rulesVersion=(string)($order['rulesetVersion']??$order['parserVersion']??'UNVERIFIED');
            $attributeVersion=(string)($order['attributeVersion']??$config['attributeVersion']??'UNVERIFIED');
            if(strlen($rulesVersion)>64||strlen($attributeVersion)>64)throw new \RuntimeException('order version metadata exceeds database capacity');
            $submitted=self::dateValue($order['submittedAt']??$order['createdAt']??null);
            $settled=self::dateValue($order['settledAt']??null);$deleted=self::dateValue($order['deletedAt']??null);
            $rebate=self::optionalMoney($order['rebateAmount']??null);
            $payout=self::optionalMoney($order['payoutAmount']??null);
            $settlement=self::optionalSignedMoney($order['settlementAmount']??null);
            $hash=hash('sha256',json_encode(self::canonicalValue($order),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            $find->execute([$publicId]);$link=$find->fetch();
            if($link!==false&&$link['owner_public_id']!==$owner)throw new \RuntimeException('order link owner mismatch');
            if($link!==false&&hash_equals((string)$link['payload_hash'],$hash))continue;
            $values=[$sellerId,$issueId,$publicId,$mode,$order['rawText']??null,$status,self::money($amountCents),$rebate,$payout,$settlement,$configJson,$rulesVersion,$attributeVersion,$submitted,$settled,$deleted];
            if($link===false){
                $insert->execute(array_merge([$ownerId,$sellerId,$issueId,$publicId,$mode,$order['rawText']??null,$status,self::money($amountCents),$rebate,$payout,$settlement,$configJson,$rulesVersion,$attributeVersion,$submitted,$settled,$deleted]));
                $orderId=(int)$this->pdo->lastInsertId();
                $insertLink->execute([$publicId,$owner,$orderId,$hash,$submitted??date('Y-m-d H:i:s.u')]);
            }else{
                $orderId=(int)$link['order_id'];
                $update->execute(array_merge($values,[$ownerId,$orderId]));
                $updateLink->execute([$hash,$publicId]);
            }
            $deleteItems->execute([$ownerId,$orderId]);
            foreach($items as $index=>$item)$insertItem->execute([$ownerId,$orderId,$index+1,$play,$item['selectionJson'],$item['selectionKey'],$item['combinationCount'],$item['stake'],$item['gross'],$item['configJson'],$item['status']]);
        }
    }

    private function itemRows(array $order,string $play,string $orderStatus): array
    {
        $active=$order['items']??[];$removed=$order['removedItems']??[];
        if(!is_array($active)||!is_array($removed))throw new \RuntimeException('order item collections are invalid');
        $rows=[];$seen=[];
        foreach($active as $item)$rows[]=$this->itemRow($item,$play,$orderStatus==='DELETED'?'DELETED':(string)($orderStatus==='ERROR'?'ERROR':($orderStatus==='SETTLED'?'SETTLED':'RECORDED')),$seen,$order['configSnapshot']??[]);
        foreach($removed as $item)$rows[]=$this->itemRow($item,$play,'DELETED',$seen,$order['configSnapshot']??[]);
        return $rows;
    }

    private function itemRow(mixed $item,string $play,string $status,array &$seen,mixed $fallbackConfig): array
    {
        if(!is_array($item))throw new \RuntimeException('order item is invalid');
        $itemId=(string)($item['id']??'');
        if($itemId!==''&&isset($seen[$itemId]))throw new \RuntimeException('duplicate order item ID');
        if($itemId!=='')$seen[$itemId]=true;
        $selection=$item['selection']??(array_key_exists('number',$item)?[$item['number']]:null);
        if(!is_array($selection)||!array_is_list($selection)||!$selection)throw new \RuntimeException('order item selection is missing');
        $selection=array_values($selection);$selectionJson=json_encode($selection,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $selectionKey=$play.':'.implode(',',array_map(static fn($value)=>(string)$value,$selection));
        if(strlen($selectionKey)>255)throw new \RuntimeException('order item selection key is too long');
        $grossCents=self::moneyCents($item['amount']??(isset($item['cents'])?number_format((int)$item['cents']/100,2,'.',''):null),false);
        $count=(int)($item['combinationCount']??1);
        if($count<1||$count>5000||$grossCents%$count!==0)throw new \RuntimeException('order item unit amount is invalid');
        $config=is_array($item['configSnapshot']??null)?$item['configSnapshot']:(is_array($fallbackConfig)?$fallbackConfig:[]);
        return ['selectionJson'=>$selectionJson,'selectionKey'=>$selectionKey,'combinationCount'=>$count,
            'stake'=>self::money(intdiv($grossCents,$count)),'gross'=>self::money($grossCents),'grossCents'=>$grossCents,
            'configJson'=>json_encode(self::canonicalValue($config),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'status'=>$status];
    }

    private static function moneyCents(mixed $value,bool $allowZero): int
    {
        if(!is_string($value)&&!is_int($value))throw new \RuntimeException('money value is missing');
        $text=(string)$value;
        if(!preg_match('/^(0|[1-9]\d{0,15})(?:\.(\d{1,2}))?$/D',$text,$match))throw new \RuntimeException('money value is invalid');
        $whole=(int)$match[1];if($whole>intdiv(PHP_INT_MAX,100))throw new \RuntimeException('money value exceeds supported range');
        $fraction=(int)str_pad($match[2]??'',2,'0');$cents=$whole*100+$fraction;
        if(!$allowZero&&$cents<=0)throw new \RuntimeException('order item amount must be positive');
        return $cents;
    }

    private static function optionalMoney(mixed $value): ?string
    {
        return $value===null?null:self::money(self::moneyCents(is_int($value)||is_string($value)?$value:(string)$value,true));
    }
    private static function optionalSignedMoney(mixed $value): ?string
    {
        if($value===null)return null;if(!is_string($value)&&!is_int($value))throw new \RuntimeException('signed money must use an exact decimal value');
        $text=(string)$value;$negative=str_starts_with($text,'-');$money=self::money(self::moneyCents($negative?substr($text,1):$text,true));return $negative&&$money!=='0.00'?'-'.$money:$money;
    }

    private static function money(int $cents): string { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }

    private static function dateValue(mixed $value): ?string
    {
        if($value===null||$value==='')return null;
        if(!is_string($value))throw new \RuntimeException('timestamp must be a string');
        try{$date=new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai'));return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s.u');}
        catch(\Throwable $e){throw new \RuntimeException('timestamp cannot be normalized',0,$e);}
    }

    /** The salesperson API uses an opaque epoch-microsecond revision token. */
    private static function profileUpdatedDate(mixed $value): ?string
    {
        if(is_string($value)&&preg_match('/^\d{10}\.\d{6}$/D',$value)){
            $date=\DateTimeImmutable::createFromFormat('U.u',$value);
            if($date===false)throw new \RuntimeException('salesperson revision time cannot be normalized');
            return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s.u');
        }
        return self::dateValue($value);
    }
}
