<?php
namespace app\support;

/** MySQL transaction adapter for the JSON-compatible business state and billing projection. */
final class MySqlStore extends JsonStore
{
    private \PDO $pdo;
    private bool $normalizedBillingReady=false;
    private bool $membershipPurchaseReady=false;
    private bool $normalizedBusinessReady=false;
    private bool $normalizedReplenishmentReady=false;
    private bool $settlementReady=false;

    public function __construct()
    {
        $host=getenv('DB_HOST')?:'127.0.0.1';$port=getenv('DB_PORT')?:'3306';
        $name=getenv('DB_NAME')?:'dafuhao_rebuild';$user=getenv('DB_USER')?:'dafuhao_app';$pass=getenv('DB_PASSWORD')?:'';
        $this->pdo=new \PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false]);
        // Migrations own table creation. Concurrent first workers may race safely on the primary key.
        $query=$this->pdo->prepare('INSERT IGNORE INTO app_state (id,state_json) VALUES (1,?)');
        $query->execute([json_encode(self::seed(),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $this->update([JsonStore::class, 'upgrade']);
        $tables=$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('accounts','account_profiles','wallets','ledger_transactions','ledger_entries','plans','subscriptions','billing_receipts','reward_accruals','billing_projection_state','runtime_account_links','runtime_subscription_links','normalized_wallet_events')")->fetchColumn();
        $this->normalizedBillingReady=(int)$tables===13;
        if($this->normalizedBillingReady)$this->initializeBillingProjection();
        $purchaseTables=$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('membership_plan_snapshots','membership_purchases','membership_bindings','membership_cost_coverage','membership_coverage_events','membership_purchase_intents','membership_purchase_receipts','membership_purchase_projection_state','wallet_adjustment_offsets','wallet_event_metadata')")->fetchColumn();
        $this->membershipPurchaseReady=(int)$purchaseTables===10;
        if($this->membershipPurchaseReady)$this->initializeMembershipPurchaseProjection();
        $businessTables=$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('issues','draw_results','account_issue_settings','runtime_salesperson_links','runtime_order_links','business_projection_state','runtime_issue_catalog_state','runtime_issue_catalog_entries')")->fetchColumn();
        $issueMetadataColumn=$this->pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='draw_results' AND column_name='winning_metadata'")->fetchColumn();
        $this->normalizedBusinessReady=$this->normalizedBillingReady&&(int)$businessTables===8&&(int)$issueMetadataColumn===1;
        $replenishmentTables=$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('tema_replenishments','tema_replenishment_items')")->fetchColumn();
        $this->normalizedReplenishmentReady=$this->normalizedBusinessReady&&(int)$replenishmentTables===2;
        if($this->normalizedBusinessReady)$this->initializeBusinessProjection();
        $this->settlementReady=(int)$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('local_settlement_policies','local_settlement_operations','local_settlement_order_results','local_settlement_account_totals')")->fetchColumn()===4;
    }

    public function read(): array
    {
        $row=$this->pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetch();
        if(!$row)throw new \RuntimeException('state row missing');
        return ContinuousIntake::advance($this->overlayNormalizedBusinessState(json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR)));
    }

    private function overlayNormalizedBusinessState(array $state): array
    {
        if(!$this->normalizedBusinessReady)return $state;
        return $this->overlayNormalizedReplenishments($this->overlayNormalizedIssueSettings($this->overlayNormalizedIssueCatalog($state)));
    }

    /** Normalized operation log is authoritative when its complete schema is installed. */
    private function overlayNormalizedReplenishments(array $state): array
    {
        if(!$this->normalizedReplenishmentReady)return $state;
        $rows=$this->pdo->query("SELECT l.public_id AS owner_public_id,r.id,r.owner_account_id,r.public_id,r.request_id,r.operation_type,r.operation_value,r.odds,r.total_amount,r.number_count,r.numbers_json,r.number_amounts_json,r.view_revision,r.request_payload_hash,r.response_payload,r.created_at,i.lottery_code,i.issue_number FROM tema_replenishments r JOIN runtime_account_links l ON l.account_id=r.owner_account_id JOIN issues i ON i.id=r.issue_id JOIN runtime_issue_catalog_state c ON c.lottery_code=i.lottery_code AND c.current_issue_number=i.issue_number ORDER BY r.created_at,r.id")->fetchAll();
        $itemsQuery=$this->pdo->prepare('SELECT number_value,amount FROM tema_replenishment_items WHERE replenishment_id=? AND owner_account_id=? ORDER BY line_no');
        $byOwner=[];$receipts=[];
        foreach($rows as $row){
            $owner=(string)$row['owner_public_id'];$metadata=json_decode((string)$row['response_payload'],true,512,JSON_THROW_ON_ERROR);
            if(!is_array($metadata))throw new \RuntimeException('normalized replenishment response is invalid');
            $itemsQuery->execute([(int)$row['id'],(int)$row['owner_account_id']]);
            $items=[];$numbers=[];$numberAmounts=[];
            foreach($itemsQuery->fetchAll() as $item){$number=(int)$item['number_value'];$amount=(string)$item['amount'];$items[]=['number'=>$number,'amount'=>$amount];$numbers[]=(string)$number;$numberAmounts[]=$number.':'.$amount;}
            if(count($items)!==(int)$row['number_count'])throw new \RuntimeException('normalized replenishment item count is inconsistent');
            $created=(new \DateTimeImmutable((string)$row['created_at'],new \DateTimeZone('Asia/Shanghai')))->format(DATE_ATOM);
            $record=['id'=>(string)$row['public_id'],'requestId'=>(string)$row['request_id'],'ownerId'=>$owner,
                'lotteryCode'=>(string)$row['lottery_code'],'issueNumber'=>(string)$row['issue_number'],'operationType'=>(string)$row['operation_type'],
                'operationValue'=>(string)$row['operation_value'],'odds'=>(string)$row['odds'],'items'=>$items,'numberCount'=>(int)$row['number_count'],
                'numbers'=>implode(',',$numbers),'numberAmounts'=>implode(',',$numberAmounts),'totalAmount'=>(string)$row['total_amount'],
                'createdAt'=>$created,'ledgerKind'=>'LOCAL_OPERATION_LOG','affectsWallet'=>false,'settlementStatus'=>'UNVERIFIED',
                'viewRevision'=>$row['view_revision'],'issueStatusAtSubmit'=>$metadata['issueStatusAtSubmit']??'UNKNOWN'];
            $byOwner[$owner][]=$record;
            $receipts[$owner][(string)$row['request_id']]=['payloadHash'=>(string)$row['request_payload_hash'],'response'=>$record,'createdAt'=>$created];
        }
        $primaryId=(string)AccountDirectory::primary($state)['id'];
        foreach(AccountDirectory::all($state) as $owner=>$identity){
            $owner=(string)$owner;$business=$owner===$primaryId?$state:($state['accountBusiness'][$owner]??[]);
            $business['temaReplenishments']=$byOwner[$owner]??[];$business['temaReplenishmentReceipts']=$receipts[$owner]??[];
            if($owner===$primaryId)$state=$business;else $state['accountBusiness'][$owner]=$business;
        }
        return $state;
    }

    /** Read the issue rows and published number sets from their relational projection. */
    private function overlayNormalizedIssueCatalog(array $state): array
    {
        $catalog=IssueCatalog::validate($state['issueCatalog']??IssueCatalog::seed(),true);
        $marketQuery=$this->pdo->prepare('SELECT current_issue_number,TIME_FORMAT(draw_time,\'%H:%i:%s\') AS draw_time,source_ref,origin,captured_at FROM runtime_issue_catalog_state WHERE lottery_code=?');
        $itemsQuery=$this->pdo->prepare('SELECT i.issue_number,i.business_date,i.open_at,i.draw_at,i.status,i.result_version,r.regular_numbers,r.special_number,r.winning_metadata FROM runtime_issue_catalog_entries e JOIN issues i ON i.lottery_code=e.lottery_code AND i.issue_number=e.issue_number LEFT JOIN draw_results r ON r.issue_id=i.id AND r.version=i.result_version WHERE e.lottery_code=? ORDER BY e.source_ordinal');
        $catalogMetadata=null;
        foreach(IssueCatalog::MARKETS as $marketCode){
            $marketQuery->execute([$marketCode]);$market=$marketQuery->fetch();
            if(!$market)throw new \RuntimeException('normalized issue catalog market is missing');
            $metadata=['source'=>(string)$market['source_ref'],'origin'=>$market['origin'],'capturedAt'=>$market['captured_at']];
            if($metadata['source']===''||strlen($metadata['source'])>255)throw new \RuntimeException('normalized issue catalog provenance is invalid');
            if($catalogMetadata!==null&&$catalogMetadata!==$metadata)throw new \RuntimeException('normalized issue market provenance is inconsistent');
            $catalogMetadata=$metadata;
            $itemsQuery->execute([$marketCode]);$items=[];
            foreach($itemsQuery->fetchAll() as $issue){
                if($issue['business_date']===null||$issue['draw_at']===null)throw new \RuntimeException('normalized issue schedule is incomplete');
                $item=['issueNumber'=>(string)$issue['issue_number'],'businessDate'=>(string)$issue['business_date'],
                    'drawAt'=>self::issueTimestamp((string)$issue['draw_at'])];
                if($issue['open_at']!==null)$item['openAt']=self::issueTimestamp((string)$issue['open_at']);
                $status=(string)$issue['status'];
                if(!in_array($status,['OPEN','CLOSED','SETTLED'],true))throw new \RuntimeException('normalized catalog issue status is invalid');
                $item['status']=$status;
                $version=(int)$issue['result_version'];
                if($version<0)throw new \RuntimeException('normalized issue result version is invalid');
                if($version===0){$item['numbers']=[];$item['special']=null;$item['winningNumbers']=[];}
                else{
                    if($issue['regular_numbers']===null||$issue['special_number']===null)throw new \RuntimeException('normalized published draw result is missing');
                    $numbers=json_decode((string)$issue['regular_numbers'],true,32,JSON_THROW_ON_ERROR);
                    if(!is_array($numbers)||!array_is_list($numbers))throw new \RuntimeException('normalized draw number projection is invalid');
                    $item['numbers']=array_map('intval',$numbers);$item['special']=(int)$issue['special_number'];
                    if($issue['winning_metadata']!==null){
                        $metadata=json_decode((string)$issue['winning_metadata'],true,512,JSON_THROW_ON_ERROR);
                        if(!is_array($metadata)||!array_is_list($metadata))throw new \RuntimeException('normalized winning metadata is invalid');
                        $item['winningNumbers']=$metadata;
                    }
                }
                $items[]=$item;
            }
            $catalog['markets'][$marketCode]=array_replace($catalog['markets'][$marketCode],['name'=>$marketCode==='MACAU'?'澳门':'香港','current'=>$market['current_issue_number']===null?null:(string)$market['current_issue_number'],
                'drawTime'=>(string)$market['draw_time'],'items'=>$items]);
        }
        $catalog['source']=$catalogMetadata['source'];
        if($catalogMetadata['origin']===null)unset($catalog['origin']);else $catalog['origin']=$catalogMetadata['origin'];
        if($catalogMetadata['capturedAt']===null)unset($catalog['capturedAt']);else $catalog['capturedAt']=self::issueTimestamp((string)$catalogMetadata['capturedAt']);
        $state['issueCatalog']=IssueCatalog::validate($catalog,true);
        return $state;
    }

    private static function issueTimestamp(string $value): string
    {
        try{return (new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai')))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d\\TH:i:s.uP');}
        catch(\Throwable $error){throw new \RuntimeException('normalized issue timestamp is invalid',0,$error);}
    }

    /** Read account issue preferences from their relational projection when it is fully installed. */
    private function overlayNormalizedIssueSettings(array $state): array
    {
        if(!$this->normalizedBusinessReady)return $state;
        $rows=$this->pdo->query("SELECT l.public_id,s.lottery_code,s.daily_open_time,s.version FROM account_issue_settings s JOIN runtime_account_links l ON l.account_id=s.account_id ORDER BY l.public_id,FIELD(s.lottery_code,'MACAU','HONGKONG')")->fetchAll();
        $byOwner=[];
        foreach($rows as $row){
            $owner=(string)$row['public_id'];$market=(string)$row['lottery_code'];
            if(!in_array($market,['MACAU','HONGKONG'],true))throw new \RuntimeException('normalized issue setting lottery is invalid');
            $time=(string)$row['daily_open_time'];
            if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$time))throw new \RuntimeException('normalized issue setting time is invalid');
            $version=(int)$row['version'];
            if($version<0)throw new \RuntimeException('normalized issue setting version is invalid');
            if(isset($byOwner[$owner][$market]))throw new \RuntimeException('duplicate normalized issue settings');
            $byOwner[$owner][$market]=['time'=>$time,'version'=>$version];
        }
        $primaryId=(string)AccountDirectory::primary($state)['id'];
        foreach(AccountDirectory::all($state) as $owner=>$identity){
            $owner=(string)$owner;$settings=$byOwner[$owner]??null;
            if(!is_array($settings)||!isset($settings['MACAU'],$settings['HONGKONG']))throw new \RuntimeException('normalized issue settings are incomplete for an account');
            if($settings['MACAU']['version']!==$settings['HONGKONG']['version'])throw new \RuntimeException('normalized issue setting versions are inconsistent');
            $business=$owner===$primaryId?$state:($state['accountBusiness'][$owner]??[]);
            $issueSettings=$business['issueSettings']??[];
            if(!array_key_exists('personalOpeningConfigured',$issueSettings)&&!array_key_exists('macau',$issueSettings))$issueSettings['personalOpeningConfigured']=false;
            $issueSettings['macau']=$settings['MACAU']['time'];$issueSettings['hongkong']=$settings['HONGKONG']['time'];$issueSettings['revision']=$settings['MACAU']['version'];
            foreach(['MACAU','HONGKONG'] as $market)if(isset($issueSettings['marketOverrides'][$market]))$issueSettings['marketOverrides'][$market]['openTime']=$settings[$market]['time'];
            $business['issueSettings']=$issueSettings;
            if($owner===$primaryId)$state=$business;
            else $state['accountBusiness'][$owner]=$business;
        }
        return $state;
    }

    public function connection(): \PDO { return $this->pdo; }
    public function normalizedBillingReady(): bool { return $this->normalizedBillingReady; }
    public function membershipPurchaseReady(): bool { return $this->membershipPurchaseReady; }
    public function normalizedBusinessReady(): bool { return $this->normalizedBusinessReady; }
    public function normalizedReplenishmentReady(): bool { return $this->normalizedReplenishmentReady; }

    private function initializeBusinessProjection(): void
    {
        $this->pdo->beginTransaction();
        try{
            $row=$this->pdo->query('SELECT state_json FROM app_state WHERE id=1 FOR UPDATE')->fetch();
            if(!$row)throw new \RuntimeException('state row missing');
            $marker=$this->pdo->query('SELECT content_hash FROM business_projection_state WHERE id=1 FOR UPDATE')->fetchColumn();
            // The first projection has no SQL read model to overlay. Once the
            // marker exists, hash the same canonical overlay used by update().
            $rawState=json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR);
            $state=$marker===false?$rawState:$this->overlayNormalizedBusinessState($rawState);
            $hash=NormalizedBusinessRepository::contentHash($state);
            if($marker===false||!hash_equals((string)$marker,$hash)){
                (new NormalizedBusinessRepository($this))->mirror($state);
                if($marker===false)$this->pdo->prepare('INSERT INTO business_projection_state(id,content_hash,projected_at) VALUES (1,?,?)')->execute([$hash,date('Y-m-d H:i:s.u')]);
                else $this->pdo->prepare('UPDATE business_projection_state SET content_hash=?,projected_at=? WHERE id=1')->execute([$hash,date('Y-m-d H:i:s.u')]);
            }
            $this->pdo->commit();
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function initializeMembershipPurchaseProjection(): void
    {
        $this->pdo->beginTransaction();
        try{$row=$this->pdo->query('SELECT state_json FROM app_state WHERE id=1 FOR UPDATE')->fetch();if(!$row)throw new \RuntimeException('state row missing');$state=json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR);(new MembershipPurchaseRepository($this))->initializeEmptyProjection($state);$this->pdo->commit();}
        catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function initializeBillingProjection(): void
    {
        $this->pdo->beginTransaction();
        try{
            $row=$this->pdo->query('SELECT state_json FROM app_state WHERE id=1 FOR UPDATE')->fetch();
            if(!$row)throw new \RuntimeException('state row missing');
            $done=$this->pdo->query('SELECT id FROM billing_projection_state WHERE id=1 FOR UPDATE')->fetchColumn();
            if($done===false){
                $state=json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR);
                (new NormalizedBillingRepository($this))->mirror($state);
                $this->pdo->prepare('INSERT INTO billing_projection_state(id,projected_at) VALUES (1,?)')->execute([date('Y-m-d H:i:s.u')]);
            }
            $this->pdo->commit();
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function update(callable $mutator): array
    {
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT state_json FROM app_state WHERE id=1 FOR UPDATE')->fetch();
            if(!$row)throw new \RuntimeException('state row missing');
            $rawState=json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR);
            $state=$this->overlayNormalizedBusinessState($rawState);
            $businessHashBefore=$this->normalizedBusinessReady?NormalizedBusinessRepository::contentHash($state):null;
            $next=$mutator(ContinuousIntake::advance($state));
            if(!is_array($next))throw new \RuntimeException('invalid store mutation');
            IssueDeletionGuard::enforce($state,$next);
            $encoded=json_encode($next,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $persisted=json_decode($encoded,true,512,JSON_THROW_ON_ERROR);
            if(!is_array($persisted))throw new \RuntimeException('invalid encoded store mutation');
            if(CurrentDocumentRepository::digest($persisted)!==CurrentDocumentRepository::digest($state)){
                if((int)$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='local_current_document_runs'")->fetchColumn()!==1)throw new \RuntimeException('Apply migration025 before current-document statistics writes');
                CurrentDocumentRepository::mirror($this->pdo,$persisted);
            }
            if(IssueDeletionRepository::digest($persisted)!==IssueDeletionRepository::digest($state)){
                $tables=(int)$this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('local_issue_deletions','local_issue_deletion_fences')")->fetchColumn();
                if($tables!==2)throw new \RuntimeException('Apply migration024 before changing deletion tasks');
                IssueDeletionRepository::mirror($this->pdo,$state,$persisted);
            }
            if(SettlementRepository::digest($persisted)!==SettlementRepository::digest($state)){
                if(!$this->settlementReady)throw new \RuntimeException('Apply migration023 before changing local settlement state');
                SettlementRepository::mirror($this->pdo,$persisted);
            }
            WechatInboxRepository::mirror($this->pdo, $state, $persisted);
            if($this->normalizedBusinessReady){
                // Hash and mirror the exact JSON-compatible value that is committed below.
                // Encoding can normalize PHP numeric-key arrays; hashing the pre-encoded form
                // would make the next process believe its projection marker was stale.
                $businessHashAfter=NormalizedBusinessRepository::contentHash($persisted);
                if(!hash_equals((string)$businessHashBefore,$businessHashAfter)){
                    (new NormalizedBusinessRepository($this))->mirror($persisted);
                    $marker=$this->pdo->prepare('UPDATE business_projection_state SET content_hash=?,projected_at=? WHERE id=1');
                    $marker->execute([$businessHashAfter,date('Y-m-d H:i:s.u')]);
                    if($marker->rowCount()!==1)throw new \RuntimeException('business projection marker is unavailable');
                }
            }
            $query=$this->pdo->prepare('UPDATE app_state SET state_json=? WHERE id=1');
            $query->execute([$encoded]);
            $this->pdo->commit();return $persisted;
        } catch(\Throwable $e) {
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }
}
