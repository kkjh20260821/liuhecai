<?php
namespace app\support;
/** Mirrors committed local results inside MySqlStore's transaction. app_state remains the job state. */
final class SettlementRepository
{
    public static function digest(array $s):string{return ParserRuleConfig::digest([$s['settlementPolicies']??[],$s['settlementOperations']??[],$s['settlementIssueStates']??[]]);}
    public static function mirror(\PDO $pdo,array $state):void
    {
        $json=fn($v)=>json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $policy=$pdo->prepare('INSERT INTO local_settlement_policies(lottery_code,revision,policy_json) VALUES (?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),policy_json=VALUES(policy_json)');
        foreach($state['settlementPolicies']??[] as $market=>$row)$policy->execute([$market,$row['revision'],$json($row)]);
        $task=$pdo->prepare('INSERT INTO local_settlement_operations(operation_id,lottery_code,issue_number,generation,action,status,completed,total,payload) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),completed=VALUES(completed),total=VALUES(total),payload=VALUES(payload)');
        $remove=$pdo->prepare('DELETE FROM local_settlement_order_results WHERE operation_id=?');$removeTotals=$pdo->prepare('DELETE FROM local_settlement_account_totals WHERE operation_id=?');
        $result=$pdo->prepare('INSERT INTO local_settlement_order_results(operation_id,owner_public_id,order_public_id,stake_amount,payout_amount,rebate_amount,player_net,operator_net,allocated_share,retained_amount,before_order,after_hash,result_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $totals=$pdo->prepare('INSERT INTO local_settlement_account_totals(operation_id,owner_public_id,totals_json) VALUES (?,?,?)');
        foreach($state['settlementOperations']??[] as $id=>$row){
            $task->execute([$id,$row['lotteryCode'],$row['issueNumber'],$row['generation'],$row['action'],$row['status'],$row['completed'],$row['total'],$json($row)]);$remove->execute([$id]);$removeTotals->execute([$id]);
            foreach($row['results']??[] as $r){$m=$r['result']['money'];$result->execute([$id,$r['ownerId'],$r['orderId'],$m['stake'],$m['payout'],$m['rebate'],$m['playerNet'],$m['operatorNet'],$m['allocatedShare'],$m['retained'],$json($r['before']),$r['afterHash'],$json($r['result'])]);}
            foreach($row['accountTotals']??[] as $owner=>$fields)$totals->execute([$id,$owner,$json($fields)]);
        }
    }
}
