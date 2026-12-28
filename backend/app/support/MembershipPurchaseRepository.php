<?php
namespace app\support;

/** Incremental, same-transaction projection for locally bound membership and wallet deltas. */
final class MembershipPurchaseRepository
{
    private \PDO $pdo;
    private MySqlStore $store;
    public function __construct(MySqlStore $store){$this->store=$store;$this->pdo=$store->connection();}
    private static function money(int $c): string {if($c<0)throw new \RuntimeException('negative wallet value');return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);}
    private static function cents(mixed $v): int {if(!is_string($v)||!preg_match('/^(0|[1-9]\d{0,15})\.\d{2}$/D',$v))throw new \RuntimeException('invalid normalized money');[$a,$b]=explode('.',$v);return (int)$a*100+(int)$b;}
    private static function date(mixed $v): ?string {if(!is_string($v)||$v==='')return null;try{$d=new \DateTimeImmutable($v,new \DateTimeZone('Asia/Shanghai'));$err=\DateTimeImmutable::getLastErrors();if($err&&($err['error_count']||$err['warning_count']))throw new \Exception();return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');}catch(\Throwable){throw new \RuntimeException('invalid membership timestamp');}}
    public function initializeEmptyProjection(array $state): void {
        if(!$this->pdo->inTransaction())throw new \LogicException('membership projection initialization requires transaction');
        $row=$this->pdo->query('SELECT id FROM membership_purchase_projection_state WHERE id=1 FOR UPDATE')->fetchColumn();if($row!==false)return;
        if(!empty($state['membershipPurchases'])||!empty($state['membershipBindings']))foreach($state['walletLedger']??[] as $e)if(in_array($e['origin']??'', ['LOCAL_WALLET_PURCHASE','LOCAL_ADMIN_WALLET','LOCAL_ADMIN_MEMBERSHIP'],true))throw new \RuntimeException('membership journal exists without normalized projection; use explicit membership journal import before enabling writes');
        $this->pdo->prepare('INSERT INTO membership_purchase_projection_state(id,last_root_revision,ready_at) VALUES (1,0,?)')->execute([gmdate('Y-m-d H:i:s.u')]);
    }
    /** Free grant projection deliberately creates no purchase, wallet, revenue wallet, or journal. */
    public function mirrorFreeInvitation(array $state,array $snapshot,array $binding): void {
        if(!$this->pdo->inTransaction())throw new \LogicException('free invitation projection requires root transaction');
        if(!$this->store->membershipPurchaseReady())throw new AccountException('PAYMENT_STORAGE_NOT_READY','会员权益表尚未迁移就绪',503);
        if($snapshot['price']!=='0.00'||$snapshot['planCode']!=='TRIAL'||$binding['sourceType']!=='INVITE_REGISTRATION'||$binding['planSnapshotId']!==$snapshot['snapshotId'])throw new \LogicException('free invitation projection requires a trial binding');
        (new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
        $this->upsertBusinessRows(['membershipPlanSnapshots'=>[$snapshot],'membershipBindings'=>[$binding]]);
    }
    /** Store an administrator's grant without creating a purchase or wallet event. */
    public function mirrorAdminGrant(array $state,array $snapshot,array $binding): void {
        if(!$this->pdo->inTransaction())throw new \LogicException('admin grant requires root transaction');
        if(!$this->store->membershipPurchaseReady())throw new AccountException('PAYMENT_STORAGE_NOT_READY','会员权益表尚未迁移就绪',503);
        if($snapshot['planCode']==='TRIAL'||$binding['sourceType']!=='ADMIN_MEMBERSHIP'||$binding['planSnapshotId']!==$snapshot['snapshotId'])throw new \LogicException('invalid admin grant binding');
        (new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
        $this->upsertBusinessRows(['membershipPlanSnapshots'=>[$snapshot],'membershipBindings'=>[$binding]]);
    }
    private function systemWallet(string $publicId,string $login,string $display): array {
        $q=$this->pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=? FOR UPDATE');$q->execute([$publicId]);$account=$q->fetchColumn();
        if($account===false){$find=$this->pdo->prepare('SELECT id,account_type FROM accounts WHERE login_name=? FOR UPDATE');$find->execute([$login]);$row=$find->fetch();if($row!==false)throw new \RuntimeException('reserved system identity exists without explicit membership link');$this->pdo->prepare('INSERT INTO accounts(login_name,display_name,password_hash,account_type,status,created_at,updated_at) VALUES (?,?,?,\'SYSTEM\',\'DISABLED\',?,?)')->execute([$login,$display,'$runtime$'.hash('sha256',$publicId),gmdate('Y-m-d H:i:s.u'),gmdate('Y-m-d H:i:s.u')]);$account=(int)$this->pdo->lastInsertId();$this->pdo->prepare('INSERT INTO runtime_account_links(public_id,account_id,created_at) VALUES (?,?,?)')->execute([$publicId,$account,gmdate('Y-m-d H:i:s.u')]);}
        $q=$this->pdo->prepare('SELECT id,available_balance,version FROM wallets WHERE account_id=? AND currency=\'CNY\' FOR UPDATE');$q->execute([(int)$account]);$wallet=$q->fetch();if(!$wallet){$this->pdo->prepare('INSERT INTO wallets(account_id,currency,available_balance,frozen_balance,version) VALUES (?,\'CNY\',0,0,1)')->execute([(int)$account]);$wallet=['id'=>(int)$this->pdo->lastInsertId(),'available_balance'=>'0.00','version'=>1];}
        return ['accountId'=>(int)$account,'walletId'=>(int)$wallet['id'],'balance'=>self::cents((string)$wallet['available_balance']),'version'=>(int)$wallet['version']];
    }
    private function accountWallet(array $map,string $publicId,int $expectedBefore): array {
        if(!isset($map[$publicId]))throw new \RuntimeException('wallet owner has no normalized account link');$accountId=$map[$publicId];$q=$this->pdo->prepare('SELECT id,available_balance,version FROM wallets WHERE account_id=? AND currency=\'CNY\' FOR UPDATE');$q->execute([$accountId]);$row=$q->fetch();if(!$row){if($expectedBefore!==0)throw new \RuntimeException('normalized wallet missing for nonzero runtime balance');$this->pdo->prepare('INSERT INTO wallets(account_id,currency,available_balance,frozen_balance,version) VALUES (?,\'CNY\',0,0,1)')->execute([$accountId]);$row=['id'=>(int)$this->pdo->lastInsertId(),'available_balance'=>'0.00','version'=>1];}$before=self::cents((string)$row['available_balance']);if($before!==$expectedBefore)throw new AccountException('WALLET_STATE_DIVERGED','钱包存储状态不一致，已拒绝记账',409);return ['accountId'=>$accountId,'walletId'=>(int)$row['id'],'balance'=>$before,'version'=>(int)$row['version']];
    }
    private function insertTransaction(string $key,string $type,string $reference,int $actor,string $at): int {
        $q=$this->pdo->prepare('SELECT id FROM ledger_transactions WHERE idempotency_key=? FOR UPDATE');$q->execute([$key]);$id=$q->fetchColumn();if($id!==false)return (int)$id;
        $this->pdo->prepare('INSERT INTO ledger_transactions(reference_type,reference_id,idempotency_key,currency,status,created_by,posted_at) VALUES (?,?,?,\'CNY\',\'POSTED\',?,?)')->execute([$type,$reference,$key,$actor,self::date($at)]);return (int)$this->pdo->lastInsertId();
    }
    private function entry(int $tx,int $walletId,string $dir,int $amount,int $after,string $category,string $at): void {
        if($amount<=0)throw new \RuntimeException('zero ledger entries are prohibited');$this->pdo->prepare('INSERT INTO ledger_entries(transaction_id,wallet_id,direction,amount,balance_after,category,posted_at) VALUES (?,?,?,?,?,?,?)')->execute([$tx,$walletId,$dir,self::money($amount),self::money($after),$category,self::date($at)]);
    }
    private function visibleEvent(array $event,string $publicId,int $tx,int $walletId): void {
        $direction=$event['direction']??(in_array($event['type'],['RENEWAL_PAYMENT','SUBSCRIPTION_PURCHASE','ADMIN_DEBIT'],true)?'DEBIT':'CREDIT');
        $this->pdo->prepare('INSERT INTO normalized_wallet_events(event_public_id,owner_public_id,transaction_id,wallet_id,event_type,amount,balance_before,balance_after,reference_id,description,posted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$event['id'],$publicId,$tx,$walletId,$event['type'],(string)$event['amount'],(string)$event['balanceBefore'],(string)$event['balanceAfter'],(string)($event['referenceId']??''),mb_substr((string)($event['description']??''),0,500),self::date($event['createdAt']??null)]);
        $this->pdo->prepare('INSERT INTO wallet_event_metadata(event_public_id,origin,direction) VALUES (?,?,?)')->execute([$event['id'],$event['origin']??'LEGACY',$direction]);
    }
    private function createSnapshot(array $snapshot): void {
        $q=$this->pdo->prepare('SELECT content_hash FROM membership_plan_snapshots WHERE snapshot_id=? FOR UPDATE');$q->execute([$snapshot['snapshotId']]);$old=$q->fetchColumn();if($old!==false){if(!hash_equals((string)$old,(string)$snapshot['contentHash']))throw new \RuntimeException('immutable membership snapshot conflict');return;}
        $this->pdo->prepare('INSERT INTO membership_plan_snapshots(snapshot_id,content_hash,catalog_version,plan_code,plan_revision,plan_name,price,duration_days,active,sort_order,ranking_limit,permissions,source_mode,observed_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$snapshot['snapshotId'],$snapshot['contentHash'],$snapshot['catalogVersion'],$snapshot['planCode'],$snapshot['planRevision'],$snapshot['planName'],$snapshot['price'],$snapshot['durationDays'],(int)$snapshot['active'],$snapshot['sortOrder'],$snapshot['rankingLimit'],json_encode($snapshot['permissions'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$snapshot['sourceMode'],self::date($snapshot['observedAt']??null),self::date($snapshot['createdAt'])]);
    }
    private function upsertBusinessRows(array $state): void {
        foreach($state['membershipPlanSnapshots']??[] as $snapshot)$this->createSnapshot($snapshot);
        foreach($state['membershipBindings']??[] as $b){
            $q=$this->pdo->prepare('SELECT account_public_id,source_type,source_id,snapshot_id,membership_revision FROM membership_bindings WHERE binding_id=? FOR UPDATE');$q->execute([$b['bindingId']]);$old=$q->fetch();
            $want=[(string)$b['accountId'],$b['sourceType'],$b['sourceId'],$b['planSnapshotId'],(int)$b['membershipRevision']];
            if($old){$have=[$old['account_public_id'],$old['source_type'],$old['source_id'],$old['snapshot_id'],(int)$old['membership_revision']];if($have!==$want)throw new \RuntimeException('immutable membership binding conflict');continue;}
            $this->pdo->prepare('INSERT INTO membership_bindings(binding_id,account_public_id,source_type,source_id,snapshot_id,quoted_at,effective_at,expires_at_at_commit,membership_revision,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$b['bindingId'],$b['accountId'],$b['sourceType'],$b['sourceId'],$b['planSnapshotId'],self::date($b['quotedAt']),self::date($b['effectiveAt']),self::date($b['expiryAtAtCommit']),(int)$b['membershipRevision'],self::date($b['createdAt'])]);
        }
        foreach($state['membershipCostCoverage']??[] as $accountId=>$segments)foreach($segments as $seg){
            $q=$this->pdo->prepare('SELECT status,components,total_cents FROM membership_cost_coverage WHERE segment_id=? FOR UPDATE');$q->execute([$seg['segmentId']]);$old=$q->fetch();
            $components=json_encode($seg['components'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$total=(int)($seg['totalCents']??array_sum(array_column($seg['components']??[],'amountCents')));$status=$seg['status']??'ACTIVE';
            if(!$old)$this->pdo->prepare('INSERT INTO membership_cost_coverage(segment_id,account_public_id,binding_id,status,components,total_cents,start_at,expires_at,financial_only,created_at) VALUES (?,?,?,?,?,?,?,?,1,?)')->execute([$seg['segmentId'],$accountId,$seg['bindingId'],$status,$components,$total,self::date($seg['startAt']),self::date($seg['expiresAt']),self::date($seg['createdAt'])]);
            elseif($old['components']!==$components||$old['status']!==$status||(int)$old['total_cents']!==$total)$this->pdo->prepare('UPDATE membership_cost_coverage SET components=?,total_cents=?,status=? WHERE segment_id=?')->execute([$components,$total,$status,$seg['segmentId']]);
        }
        foreach($state['membershipCostCoverageEvents']??[] as $event){
            $eventId=$event['eventId']??null;if(!is_string($eventId)||$eventId==='')throw new \RuntimeException('membership coverage event has no id');
            $want=[(string)$event['accountId'],(string)$event['segmentId'],(string)$event['type'],(string)($event['purchaseId']??''),(string)($event['reason']??$event['type'])];
            $q=$this->pdo->prepare('SELECT account_public_id,segment_id,event_type,purchase_id,reason FROM membership_coverage_events WHERE event_id=? FOR UPDATE');$q->execute([$eventId]);$old=$q->fetch();
            if($old){$have=[$old['account_public_id'],$old['segment_id'],$old['event_type'],$old['purchase_id'],$old['reason']];if($have!==$want)throw new \RuntimeException('immutable membership coverage event conflict');continue;}
            $this->pdo->prepare('INSERT INTO membership_coverage_events(event_id,account_public_id,segment_id,event_type,purchase_id,reason,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$eventId,$want[0],$want[1],$want[2],$want[3],$want[4],self::date($event['createdAt'])]);
        }
        foreach($state['membershipPurchaseIntents']??[] as $quoteId=>$i){
            $q=$this->pdo->prepare('SELECT quote_id,consumed_purchase_id FROM membership_purchase_intents WHERE quote_id=? FOR UPDATE');$q->execute([$quoteId]);$old=$q->fetch();
            if($old===false)$this->pdo->prepare('INSERT INTO membership_purchase_intents(quote_id,payer_public_id,beneficiary_public_id,request_id_hash,terms,quoted_at,valid_until,consumed_purchase_id,created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$quoteId,$i['payerId'],$i['beneficiaryId'],hash('sha256',(string)($i['requestId']??$quoteId),true),json_encode($i,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),self::date($i['quotedAt']),self::date($i['validUntil']),$i['consumedPurchaseId']??null,self::date($i['quotedAt'])]);
            elseif($old['consumed_purchase_id']!==null&&$i['consumedPurchaseId']!==null&&$old['consumed_purchase_id']!==$i['consumedPurchaseId'])throw new \RuntimeException('immutable membership intent consumption conflict');
            elseif($old['consumed_purchase_id']===null&&($i['consumedPurchaseId']??null)!==null)$this->pdo->prepare('UPDATE membership_purchase_intents SET consumed_purchase_id=? WHERE quote_id=?')->execute([$i['consumedPurchaseId'],$quoteId]);
        }
        foreach($state['membershipPurchases']??[] as $id=>$p){
            $q=$this->pdo->prepare('SELECT purchase_id FROM membership_purchases WHERE purchase_id=?');$q->execute([$id]);if($q->fetchColumn()!==false)continue;
            $r=$p['response']??[];$plan=$state['membershipPlanSnapshots'][$p['planSnapshotId']??'']??null;if(!$plan)throw new \RuntimeException('membership purchase plan snapshot is missing');
            $action=$p['action']??'RENEWAL';if(!in_array($action,['RENEWAL','UPGRADE','INVITE_REGISTRATION','ADMIN_MEMBERSHIP'],true))throw new \RuntimeException('unknown membership purchase action');
            $this->pdo->prepare('INSERT INTO membership_purchases(purchase_id,quote_id,payer_public_id,beneficiary_public_id,snapshot_id,binding_id,action,plan_price,credit_amount,payment_amount,reward_amount,net_cost,status,origin,response_payload,committed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$p['quoteId']??('admin_quote_'.$id),$p['payerId']??$p['beneficiaryId'],$p['beneficiaryId'],$p['planSnapshotId'],$p['bindingId'],$action,$r['planPrice']??$plan['price'],$r['creditAmount']??'0.00',$r['paymentAmount']??$plan['price'],$r['rewardAmount']??'0.00',$r['netCost']??($r['paymentAmount']??$plan['price']),$r['status']??'SUCCESS',$p['origin']??'LOCAL_WALLET_PURCHASE',json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),self::date($p['committedAt'])]);
        }
        foreach($state['membershipPurchaseReceipts']??[] as $key=>$r){
            $payer=$r['response']['payerId']??null;$purchaseId=$r['response']['purchaseId']??null;
            if(!$payer)foreach($state['membershipPurchases']??[] as $p)if(($p['quoteId']??null)===($r['quoteId']??null)){$payer=$p['payerId']??$p['beneficiaryId'];$purchaseId=$p['purchaseId']??null;break;}
            if(!$payer)continue;$hash=hash('sha256',(string)$key,true);
            $q=$this->pdo->prepare('SELECT quote_id,purchase_id FROM membership_purchase_receipts WHERE payer_public_id=? AND request_id_hash=? FOR UPDATE');$q->execute([$payer,$hash]);$old=$q->fetch();$payload=json_encode($r['response'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if($old===false)$this->pdo->prepare('INSERT INTO membership_purchase_receipts(payer_public_id,request_id_hash,quote_id,purchase_id,response_payload,created_at) VALUES (?,?,?,?,?,?)')->execute([$payer,$hash,$r['quoteId'],$purchaseId,$payload,gmdate('Y-m-d H:i:s.u')]);
            elseif($old['quote_id']!==$r['quoteId']||($old['purchase_id']!==null&&$purchaseId!==null&&$old['purchase_id']!==$purchaseId))throw new \RuntimeException('immutable membership purchase receipt conflict');
            elseif($old['purchase_id']===null&&$purchaseId!==null)$this->pdo->prepare('UPDATE membership_purchase_receipts SET purchase_id=?,response_payload=? WHERE payer_public_id=? AND request_id_hash=?')->execute([$purchaseId,$payload,$payer,$hash]);
        }
    }

    public function applyCurrentStateDelta(array $state): void {
        if(!$this->pdo->inTransaction())throw new \LogicException('membership purchase delta requires the app_state transaction');
        if(!$this->store->membershipPurchaseReady())throw new AccountException('PAYMENT_STORAGE_NOT_READY','购买数据表尚未迁移就绪',503);
        if($this->pdo->query('SELECT id FROM membership_purchase_projection_state WHERE id=1 FOR UPDATE')->fetchColumn()===false)throw new AccountException('PAYMENT_STORAGE_NOT_READY','购买投影尚未初始化，请检查部署迁移',503);
        $norm=new NormalizedBillingRepository($this->store);$map=$norm->mirrorAccounts($state);$this->upsertBusinessRows($state);
        $events=array_values(array_filter($state['walletLedger']??[],fn($e)=>in_array($e['origin']??'', ['LOCAL_WALLET_PURCHASE','LOCAL_ADMIN_WALLET','LOCAL_ADMIN_MEMBERSHIP'],true)));
        $groups=[];foreach($events as $e)$groups[(string)($e['referenceId']??$e['id'])][]=$e;
        $find=$this->pdo->prepare('SELECT event_public_id FROM normalized_wallet_events WHERE event_public_id=?');
        $new=[];foreach($groups as $ref=>$group){$pending=[];foreach($group as $e){$find->execute([$e['id']]);if($find->fetchColumn()===false)$pending[]=$e;}if($pending)$new[$ref]=$pending;}
        $grossDelta=0;foreach($new as $g)foreach($g as $e){if(in_array($e['type'],['RENEWAL_PAYMENT','SUBSCRIPTION_PURCHASE'],true))$grossDelta+=self::cents($e['amount']);elseif(in_array($e['type'],['CONSUMPTION_REBATE','REFERRAL_REWARD'],true))$grossDelta-=self::cents($e['amount']);}
        $revenue=$this->systemWallet('system-membership-revenue','__membership_revenue__','本地套餐收入钱包');$revenueBalance=(int)($state['walletBalances']['membership-revenue']??0)-$grossDelta;if($revenueBalance<0)throw new \RuntimeException('membership revenue projection underflow');if($revenue['balance']!==$revenueBalance)throw new AccountException('WALLET_STATE_DIVERGED','套餐收入账本与运行状态不一致',409);
        $systemId=$revenue['walletId'];$systemAccount=$revenue['accountId'];$runRevenue=$revenueBalance;
        foreach($new as $ref=>$group){$purchase=in_array($group[0]['origin'],['LOCAL_WALLET_PURCHASE','LOCAL_ADMIN_MEMBERSHIP'],true);$publicOwner=(string)$group[0]['ownerId'];$firstBefore=self::cents($group[0]['balanceBefore']);$owner=$this->accountWallet($map,$publicOwner,$firstBefore);$actor=(int)$owner['accountId'];$at=(string)($group[0]['createdAt']??gmdate(DATE_ATOM));$tx=$this->insertTransaction('local-wallet:'.$ref,$purchase?'MEMBERSHIP_PURCHASE':'ADMIN_WALLET_ADJUSTMENT',$ref,$actor,$at);$running=$owner['balance'];
            foreach($group as $e){if(($e['ownerId']??null)!==$publicOwner)throw new \RuntimeException('wallet transaction spans unrelated owner groups');$amount=self::cents($e['amount']);$before=self::cents($e['balanceBefore']);$after=self::cents($e['balanceAfter']);if($running!==$before)throw new AccountException('WALLET_STATE_DIVERGED','钱包流水与运行余额不连续',409);$dir=($e['direction']??(in_array($e['type'],['RENEWAL_PAYMENT','SUBSCRIPTION_PURCHASE','ADMIN_DEBIT'],true)?'DEBIT':'CREDIT'));$expect=$dir==='DEBIT'?$before-$amount:$before+$amount;if($expect!==$after)throw new \RuntimeException('wallet event direction does not match balance delta');$this->entry($tx,$owner['walletId'],$dir,$amount,$after,$e['type'],$at);$this->visibleEvent($e,$publicOwner,$tx,$owner['walletId']);$running=$after;
                if($purchase){$revenueDir=$dir==='DEBIT'?'CREDIT':'DEBIT';$runRevenue+=$revenueDir==='CREDIT'?$amount:-$amount;if($runRevenue<0)throw new \RuntimeException('membership revenue wallet underflow');$this->entry($tx,$systemId,$revenueDir,$amount,$runRevenue,'SYSTEM_MEMBERSHIP_REVENUE',$at);}
                elseif($e['origin']==='LOCAL_ADMIN_WALLET')$this->pdo->prepare('INSERT INTO wallet_adjustment_offsets(event_public_id,reference_id,adjustment_kind,amount,reason,created_at) VALUES (?,?,?,?,?,?)')->execute([$e['id'],$ref,$dir==='CREDIT'?'MANUAL_RECHARGE':'MANUAL_DEBIT',$e['amount'],$e['description']??'',self::date($at)]);
            }
            $ver=(int)($state['walletVersions'][$publicOwner]??0);$this->pdo->prepare('UPDATE wallets SET available_balance=?,version=? WHERE id=?')->execute([self::money($running),max(1,$ver),$owner['walletId']]);
        }
        if($new){$this->pdo->prepare('UPDATE wallets SET available_balance=?,version=? WHERE id=?')->execute([self::money((int)($state['walletBalances']['membership-revenue']??0)),max(1,(int)($state['walletVersions']['membership-revenue']??1)),$systemId]);}
        $q=$this->pdo->prepare('UPDATE membership_purchase_projection_state SET last_root_revision=last_root_revision+1 WHERE id=1');$q->execute();
    }
}
