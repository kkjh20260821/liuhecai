<?php
namespace app\support;

/**
 * Mirrors the account-scoped billing projection into the normalized MySQL
 * schema. It is called while MySqlStore's app_state transaction is open, so a
 * failed projection rolls back the JSON state and normalized rows together.
 */
final class NormalizedBillingRepository
{
    private \PDO $pdo;

    public function __construct(MySqlStore $store)
    {
        $this->pdo=$store->connection();
    }

    /** @return array<string,int> runtime public account id => normalized id */
    private function accountMap(array $state): array
    {
        $rows=AccountDirectory::all($state);uasort($rows,fn($a,$b)=>(int)($a['depth']??0)<=>(int)($b['depth']??0));$map=[];
        $findLink=$this->pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=? FOR UPDATE');
        $findLogin=$this->pdo->prepare('SELECT id FROM accounts WHERE login_name=? FOR UPDATE');
        $insertAccount=$this->pdo->prepare('INSERT INTO accounts(login_name,display_name,password_hash,parent_account_id,account_type,status,auth_version,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)');
        $insertLink=$this->pdo->prepare('INSERT INTO runtime_account_links(public_id,account_id,created_at) VALUES (?,?,?)');
        $update=$this->pdo->prepare('UPDATE accounts SET login_name=?,display_name=?,password_hash=?,parent_account_id=?,account_type=?,status=?,auth_version=?,updated_at=? WHERE id=?');
        foreach($rows as $publicId=>$row){
            $publicId=(string)$publicId;$findLink->execute([$publicId]);$id=$findLink->fetchColumn();
            if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$publicId))throw new \RuntimeException('runtime account id cannot be normalized');
            if($id===false){
                $findLogin->execute([(string)$row['login']]);$id=$findLogin->fetchColumn();
                if($id===false){
                    $created=self::dateValue($row['createdAt']??null);$parent=$map[(string)($row['parentId']??'')]??null;
                    $password=(string)($row['passwordHash']??'');if($password==='')$password='$runtime$'.hash('sha256',$publicId);
                    $insertAccount->execute([(string)$row['login'],mb_substr((string)($row['displayName']??$row['login']),0,64),$password,$parent,
                        in_array('ADMIN',$row['roles']??[],true)?'ADMIN':'AGENT',($row['status']??'ACTIVE'),(int)($row['revision']??1),$created,$created]);$id=(int)$this->pdo->lastInsertId();
                } else throw new \RuntimeException('runtime account login exists without an explicit public-id link');
                $insertLink->execute([$publicId,$id,self::dateValue(null)]);
            } else $id=(int)$id;
            $map[$publicId]=$id;
        }
        foreach($rows as $publicId=>$row){
            $parent=$map[(string)($row['parentId']??'')]??null;
            if(!empty($row['parentId'])&&$parent===null)throw new \RuntimeException('runtime parent account is not in the account directory');
            $password=(string)($row['passwordHash']??'');if($password==='')$password='$runtime$'.hash('sha256',(string)$publicId);
            $update->execute([(string)$row['login'],mb_substr((string)($row['displayName']??$row['login']),0,64),$password,$parent,in_array('ADMIN',$row['roles']??[],true)?'ADMIN':'AGENT',($row['status']??'ACTIVE'),(int)($row['version']??1),self::dateValue(null),$map[(string)$publicId]]);
            $membership=(string)($row['membershipStatus']??'DEMO');if(!in_array($membership,['DEMO','TRIAL','PAID'],true))$membership='DEMO';
            $profile=$this->pdo->prepare('INSERT INTO account_profiles(account_id,public_id,organization_depth,membership_status,expires_at,reward_rate,revision,roles,permissions,remark) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE public_id=VALUES(public_id),organization_depth=VALUES(organization_depth),membership_status=VALUES(membership_status),expires_at=VALUES(expires_at),reward_rate=VALUES(reward_rate),revision=VALUES(revision),roles=VALUES(roles),permissions=VALUES(permissions),remark=VALUES(remark)');
            $profile->execute([$map[(string)$publicId],$publicId,(int)($row['depth']??0),$membership,empty($row['expiresAt'])?null:self::dateValue($row['expiresAt']),(string)number_format((float)($row['rewardRate']??0),2,'.',''),(int)($row['revision']??1),json_encode(array_values($row['roles']??[]),JSON_THROW_ON_ERROR),json_encode(array_values($row['permissions']??[]),JSON_THROW_ON_ERROR),mb_substr((string)($row['remark']??''),0,500)]);
        }
        $links=$this->pdo->query('SELECT public_id,account_id FROM runtime_account_links FOR UPDATE')->fetchAll();$disable=$this->pdo->prepare("UPDATE accounts SET status='DISABLED',updated_at=? WHERE id=? AND status<>'DISABLED'");
        foreach($links as $link)if(!isset($map[$link['public_id']]))$disable->execute([self::dateValue(null),(int)$link['account_id']]);
        return $map;
    }

    public function mirror(array $state): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('normalized billing mirror requires an active MySQL transaction');
        $map=$this->accountMap($state);$now=self::dateValue(null);
        $findWallet=$this->pdo->prepare('SELECT id,available_balance FROM wallets WHERE account_id=? AND currency=\'CNY\' FOR UPDATE');
        $insertWallet=$this->pdo->prepare('INSERT INTO wallets(account_id,currency,available_balance,frozen_balance,version) VALUES (?,\'CNY\',?,0,1)');
        $syncWallet=$this->pdo->prepare('UPDATE wallets SET available_balance=?,version=version+1 WHERE id=?');
        foreach($map as $publicId=>$accountId){$desired=self::money((int)($state['walletBalances'][$publicId]??0));$findWallet->execute([$accountId]);$wallet=$findWallet->fetch();if(!$wallet)$insertWallet->execute([$accountId,$desired]);elseif(self::decimal((string)$wallet['available_balance'])!==$desired)$syncWallet->execute([$desired,(int)$wallet['id']]);}
        $clearing=$this->clearingWallet($now);$walletIds=$this->pdo->prepare('SELECT id FROM wallets WHERE account_id=? AND currency=\'CNY\'');
        $findEvent=$this->pdo->prepare('SELECT transaction_id FROM normalized_wallet_events WHERE event_public_id=? FOR UPDATE');
        $findTx=$this->pdo->prepare('SELECT id FROM ledger_transactions WHERE idempotency_key=? FOR UPDATE');
        $insertTx=$this->pdo->prepare('INSERT INTO ledger_transactions(reference_type,reference_id,idempotency_key,currency,status,created_by,posted_at) VALUES (?,?,?,?,?,?,?)');
        $insertEntry=$this->pdo->prepare('INSERT INTO ledger_entries(transaction_id,wallet_id,direction,amount,balance_after,category,posted_at) VALUES (?,?,?,?,?,?,?)');
        $seen=[];$transfers=[];foreach($state['walletLedger']??[] as $event){if(in_array(($event['type']??''),['DOWNLINE_TRANSFER_OUT','DOWNLINE_TRANSFER_IN'],true))$transfers[(string)($event['referenceId']??'')][]=$event;}
        $insertEvent=$this->pdo->prepare('INSERT IGNORE INTO normalized_wallet_events(event_public_id,owner_public_id,transaction_id,wallet_id,event_type,amount,balance_before,balance_after,reference_id,description,posted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach($state['walletLedger']??[] as $event){
            if(in_array(($event['origin']??''),['LOCAL_WALLET_PURCHASE','LOCAL_ADMIN_WALLET','LOCAL_ADMIN_MEMBERSHIP'],true))continue;
            $publicId=(string)($event['ownerId']??'');if(!isset($map[$publicId]))continue;$eventId=(string)($event['id']??'');if($eventId===''||isset($seen[$eventId]))continue;$seen[$eventId]=true;
            $reference=(string)($event['referenceId']??$eventId);$transfer=in_array(($event['type']??''),['DOWNLINE_TRANSFER_OUT','DOWNLINE_TRANSFER_IN'],true);
            if($transfer){$pair=$transfers[$reference]??[];if(count($pair)!==2||($pair[0]['ownerId']??null)===($pair[1]['ownerId']??null)||self::cents((string)($pair[0]['amount']??'0'))!==self::cents((string)($pair[1]['amount']??'0'))||count(array_unique(array_column($pair,'type')))!==2)throw new \RuntimeException('normalized wallet transfer is missing its matching account entry');}
            $key=$transfer?'runtime-transfer:'.$reference:'runtime-ledger:'.$eventId;$findEvent->execute([$eventId]);if($findEvent->fetchColumn()!==false)continue;
            $walletIds->execute([$map[$publicId]]);$walletId=$walletIds->fetchColumn();if($walletId===false)throw new \RuntimeException('normalized wallet missing');
            $amount=self::money(self::cents((string)($event['amount']??'0')));$debit=($event['direction']??null)==='DEBIT'||in_array(($event['type']??''),['SUBSCRIPTION_PURCHASE','RENEWAL_PAYMENT','DOWNLINE_TRANSFER_OUT','ADMIN_DEBIT'],true);
            $findTx->execute([$key]);$existingTx=$findTx->fetchColumn();
            if($existingTx===false){$insertTx->execute([$transfer?'DOWNLINE_TRANSFER':(string)($event['type']??'WALLET'),$reference,$key,'CNY','POSTED',$map[$publicId],self::dateValue($event['createdAt']??null)]);$txId=(int)$this->pdo->lastInsertId();}
            else $txId=(int)$existingTx;
            $insertEntry->execute([$txId,$walletId,$debit?'DEBIT':'CREDIT',$amount,self::money(self::cents((string)($event['balanceAfter']??'0'))),(string)($event['type']??'OTHER'),self::dateValue($event['createdAt']??null)]);
            $insertEvent->execute([$eventId,$publicId,$txId,$walletId,(string)($event['type']??'OTHER'),$amount,self::money(self::cents((string)($event['balanceBefore']??'0'))),self::money(self::cents((string)($event['balanceAfter']??'0'))),(string)($event['referenceId']??''),mb_substr((string)($event['description']??''),0,500),self::dateValue($event['createdAt']??null)]);
            if(!$transfer){$clearingDirection=$debit?'CREDIT':'DEBIT';$clearingBefore=$this->walletBalanceById($clearing['walletId']);$clearingAfter=$clearingBefore+($clearingDirection==='CREDIT'?self::cents($amount):-self::cents($amount));if($clearingAfter<0)throw new \RuntimeException('demo clearing wallet is exhausted');$insertEntry->execute([$txId,$clearing['walletId'],$clearingDirection,$amount,self::money($clearingAfter),'SYSTEM_COUNTERPART',self::dateValue($event['createdAt']??null)]);$this->setWalletBalanceById($clearing['walletId'],$clearingAfter);}
            if(($event['type']??'')==='REBATE'){
                $rate=(float)($event['rewardRateSnapshot']??0);if(!isset($event['rewardRateSnapshot']))foreach($state['subscriptions']??[] as $sub)if(($sub['id']??null)===($event['referenceId']??null)){$source=AccountDirectory::find($state,(string)($sub['ownerId']??''));if($source)$rate=(float)($source['rewardRate']??0);break;}
                $this->pdo->prepare('INSERT IGNORE INTO reward_accruals(owner_account_id,source_reference,ledger_public_id,amount,rate_percent,created_at) VALUES (?,?,?,?,?,?)')->execute([$map[$publicId],(string)($event['referenceId']??''),$eventId,$amount,$rate,self::dateValue($event['createdAt']??null)]);
            }
        }
        $planFind=$this->pdo->prepare('SELECT id FROM plans WHERE code=? AND name=? AND price=? AND service_days=? ORDER BY version DESC LIMIT 1');
        $planVersion=$this->pdo->prepare('SELECT COALESCE(MAX(version),0)+1 FROM plans WHERE code=?');
        $planInsert=$this->pdo->prepare('INSERT INTO plans(code,version,name,price,service_days,benefits,enabled) VALUES (?,?,?,?,?,?,1)');
        $subLink=$this->pdo->prepare('SELECT subscription_id FROM runtime_subscription_links WHERE public_id=? FOR UPDATE');
        $subInsert=$this->pdo->prepare('INSERT INTO subscriptions(account_id,plan_id,state,start_at,expires_at,version) VALUES (?,?,?,?,?,1)');
        $subMapInsert=$this->pdo->prepare('INSERT INTO runtime_subscription_links(public_id,subscription_id,owner_public_id,created_at) VALUES (?,?,?,?)');
        foreach($state['subscriptions']??[] as $sub){$sid=(string)($sub['id']??'');$owner=(string)($sub['ownerId']??'');if($sid===''||!isset($map[$owner]))continue;$subLink->execute([$sid]);if($subLink->fetchColumn()!==false)continue;
            $planName=(string)($sub['planName']??$sub['planCode']);$planPrice=self::money(self::cents((string)($sub['price']??'0')));$planDays=(int)max(1,(int)((strtotime((string)$sub['expiresAt'])-strtotime((string)$sub['startAt']))/86400));
            $planFind->execute([(string)$sub['planCode'],$planName,$planPrice,$planDays]);$planId=$planFind->fetchColumn();if($planId===false){$planVersion->execute([(string)$sub['planCode']]);$version=(int)$planVersion->fetchColumn();$planInsert->execute([(string)$sub['planCode'],$version,$planName,$planPrice,$planDays,json_encode([],JSON_THROW_ON_ERROR)]);$planId=(int)$this->pdo->lastInsertId();}
            $expiry=strtotime((string)($sub['expiresAt']??''));$subInsert->execute([$map[$owner],$planId,$expiry!==false&&$expiry>time()?'ACTIVE':'EXPIRED',self::dateValue($sub['startAt']??null),self::dateValue($sub['expiresAt']??null)]);$subMapInsert->execute([$sid,(int)$this->pdo->lastInsertId(),$owner,$now]);
        }
        // Keep receipt payloads queryable and idempotent in MySQL without exposing request keys.
        $receipt=$this->pdo->prepare('INSERT IGNORE INTO billing_receipts(owner_account_id,request_hash,response_payload,created_at) VALUES (?,?,?,?)');
        foreach($state['billingReceipts']??[] as $hash=>$row){$response=$row['response']??[];$owner=$row['ownerId']??$response['subscription']['ownerId']??$response['payment']['ownerId']??$response['event']['ownerId']??$response['debit']['ownerId']??null;if($owner===null||!isset($map[$owner]))continue;$receipt->execute([$map[$owner],hash('sha256',(string)$hash,true),json_encode($response,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$now]);}
    }

    /** Identity-only mutations must not touch wallet balances, receipts or historical ledger rows. */
    public function mirrorAccounts(array $state): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('account mirror requires an active MySQL transaction');
        return $this->accountMap($state);
    }

    private function clearingWallet(string $now): array
    {
        $stmt=$this->pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=? FOR UPDATE');$stmt->execute(['system-clearing']);$account=$stmt->fetchColumn();
        if($account===false){$find=$this->pdo->prepare('SELECT id,account_type FROM accounts WHERE login_name=? FOR UPDATE');$find->execute(['__runtime_clearing__']);$existing=$find->fetch();if($existing===false){$this->pdo->prepare('INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,?,\'SYSTEM\',\'DISABLED\',?,?)')->execute(['__runtime_clearing__','演示资金清算','$runtime$clearing',$now,$now]);$account=(int)$this->pdo->lastInsertId();}else{if(($existing['account_type']??null)!=='SYSTEM')throw new \RuntimeException('reserved runtime clearing identity is already in use');$account=(int)$existing['id'];}$this->pdo->prepare('INSERT INTO runtime_account_links(public_id,account_id,created_at) VALUES (?,?,?)')->execute(['system-clearing',$account,$now]);}
        $wallet=$this->pdo->prepare('SELECT id,available_balance FROM wallets WHERE account_id=? AND currency=\'CNY\' FOR UPDATE');$wallet->execute([(int)$account]);$row=$wallet->fetch();if(!$row){$this->pdo->prepare('INSERT INTO wallets(account_id,currency,available_balance,frozen_balance,version) VALUES (?,\'CNY\',1000000000000.00,0,1)')->execute([(int)$account]);$row=['id'=>(int)$this->pdo->lastInsertId(),'available_balance'=>'1000000000000.00'];}return ['accountId'=>(int)$account,'walletId'=>(int)$row['id']];
    }
    private function walletBalanceById(int $walletId): int { $stmt=$this->pdo->prepare('SELECT available_balance FROM wallets WHERE id=? FOR UPDATE');$stmt->execute([$walletId]);return self::cents((string)$stmt->fetchColumn()); }
    private function setWalletBalanceById(int $walletId,int $cents): void { $stmt=$this->pdo->prepare('UPDATE wallets SET available_balance=?,version=version+1 WHERE id=?');$stmt->execute([self::money($cents),$walletId]); }

    public function balance(string $owner): int
    {
        $stmt=$this->pdo->prepare('SELECT w.available_balance FROM runtime_account_links l JOIN wallets w ON w.account_id=l.account_id AND w.currency=\'CNY\' WHERE l.public_id=?');$stmt->execute([$owner]);$value=$stmt->fetchColumn();return $value===false?0:self::cents((string)$value);
    }
    public function events(string $owner): array
    {
        $stmt=$this->pdo->prepare('SELECT event_public_id AS id,owner_public_id AS ownerId,event_type AS type,amount,balance_before AS balanceBefore,balance_after AS balanceAfter,reference_id AS referenceId,description,posted_at FROM normalized_wallet_events WHERE owner_public_id=? ORDER BY posted_at DESC,event_public_id DESC');$stmt->execute([$owner]);$rows=[];
        foreach($stmt->fetchAll() as $row){$row['amount']=self::decimal((string)$row['amount']);$row['balanceBefore']=self::decimal((string)$row['balanceBefore']);$row['balanceAfter']=self::decimal((string)$row['balanceAfter']);$row['createdAt']=date(DATE_ATOM,strtotime((string)$row['posted_at']));unset($row['posted_at']);$rows[]=$row;}return $rows;
    }
    public function rewards(string $owner,int $page): array
    {
        $count=$this->pdo->prepare('SELECT COUNT(*),COALESCE(SUM(event_type=\'REBATE\'),0),COALESCE(SUM(CASE WHEN event_type=\'REBATE\' THEN amount ELSE 0 END),0) FROM normalized_wallet_events WHERE owner_public_id=?');$count->execute([$owner]);[$total,$rewardCount,$totalAmount]=$count->fetch(\PDO::FETCH_NUM)?:[0,0,'0.00'];
        $pages=max(1,(int)ceil((int)$total/10));$page=min($page,$pages);$stmt=$this->pdo->prepare('SELECT event_public_id AS id,owner_public_id AS ownerId,event_type AS type,amount,balance_before AS balanceBefore,balance_after AS balanceAfter,reference_id AS referenceId,description,posted_at FROM normalized_wallet_events WHERE owner_public_id=? ORDER BY posted_at DESC,event_public_id DESC LIMIT 10 OFFSET ?');$stmt->bindValue(1,$owner,\PDO::PARAM_STR);$stmt->bindValue(2,($page-1)*10,\PDO::PARAM_INT);$stmt->execute();$items=[];
        foreach($stmt->fetchAll() as $row){$row['amount']=self::decimal((string)$row['amount']);$row['balanceBefore']=self::decimal((string)$row['balanceBefore']);$row['balanceAfter']=self::decimal((string)$row['balanceAfter']);$row['createdAt']=date(DATE_ATOM,strtotime((string)$row['posted_at']));unset($row['posted_at']);$items[]=$row;}
        return ['items'=>$items,'total'=>(int)$total,'page'=>$page,'pages'=>$pages,'rewardCount'=>(int)$rewardCount,'totalAmount'=>self::decimal((string)$totalAmount),'walletAmount'=>self::money($this->balance($owner)),'available'=>getenv('BILLING_DEMO_MODE')==='true'];
    }
    public function detail(string $owner,string $eventId): ?array
    {
        $stmt=$this->pdo->prepare('SELECT event_public_id AS id,event_type AS type,amount,balance_before AS balanceBefore,balance_after AS balanceAfter,reference_id AS referenceId,description,posted_at FROM normalized_wallet_events WHERE owner_public_id=? AND event_public_id=?');$stmt->execute([$owner,$eventId]);$row=$stmt->fetch();if(!$row)return null;$row['amount']=self::decimal((string)$row['amount']);$row['balanceBefore']=self::decimal((string)$row['balanceBefore']);$row['balanceAfter']=self::decimal((string)$row['balanceAfter']);$row['createdAt']=date(DATE_ATOM,strtotime((string)$row['posted_at']));unset($row['posted_at']);return $row;
    }
    public function revision(string $owner): string { $stmt=$this->pdo->prepare('SELECT event_public_id FROM normalized_wallet_events WHERE owner_public_id=? ORDER BY event_public_id');$stmt->execute([$owner]);return hash('sha256',json_encode($stmt->fetchAll(\PDO::FETCH_COLUMN),JSON_THROW_ON_ERROR)); }

    private static function cents(string $value): int { if(!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D',$value,$m))return 0;return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0'); }
    private static function money(int $cents): string { return number_format($cents/100,2,'.',''); }
    private static function decimal(string $value): string { if(!preg_match('/^(\d+)(?:\.(\d+))?$/D',$value,$parts))return '0.00';$whole=ltrim($parts[1],'0');$whole=$whole===''?'0':$whole;$fraction=str_pad(substr($parts[2]??'',0,2),2,'0');return $whole.'.'.$fraction; }
    private static function dateValue(?string $value): string { $time=$value?strtotime($value):false;return date('Y-m-d H:i:s.u',$time?:time()); }
}
