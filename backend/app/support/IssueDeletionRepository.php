<?php
namespace app\support;

/** Removes SQL business projections in the same transaction as each committed cursor. */
final class IssueDeletionRepository
{
    public static function digest(array $s):string{return ParserRuleConfig::digest([$s['issueDeletionJobs']??[],$s['issueDeletionFences']??[],$s['issueDeletionSlots']??[]]);}
    private static function owner(\PDO $pdo,string $id):?int
    {$q=$pdo->prepare('SELECT account_id FROM runtime_account_links WHERE public_id=?');$q->execute([$id]);$v=$q->fetchColumn();return $v===false?null:(int)$v;}
    private static function purge(\PDO $pdo,array $unit):void
    {
        $owner=self::owner($pdo,$unit['owner']);if($owner===null)return;$r=$unit['record'];
        if($unit['collection']==='orders'){
            $q=$pdo->prepare('SELECT order_id FROM runtime_order_links WHERE public_id=? AND owner_public_id=? FOR UPDATE');$q->execute([$r['id'],$unit['owner']]);$id=$q->fetchColumn();if($id===false)return;
            $pdo->prepare('DELETE FROM order_text_reviews WHERE order_id=? OR revision_id IN (SELECT id FROM order_revisions WHERE target_order_id=?)')->execute([$id,$id]);
            foreach(['order_review_receipts'=>'target_order_id','order_revisions'=>'target_order_id','quick_task_orders'=>'order_id','order_items'=>'order_id'] as $table=>$column)$pdo->prepare('DELETE FROM '.$table.' WHERE '.$column.'=?')->execute([$id]);
            $pdo->prepare('DELETE FROM runtime_order_links WHERE public_id=? AND owner_public_id=?')->execute([$r['id'],$unit['owner']]);$pdo->prepare('DELETE FROM orders WHERE id=? AND owner_account_id=?')->execute([$id,$owner]);
        }elseif($unit['collection']==='quickTasks'){
            $q=$pdo->prepare('SELECT id FROM quick_tasks WHERE owner_account_id=? AND task_key=?');$q->execute([$owner,$r['taskId']]);foreach($q->fetchAll(\PDO::FETCH_COLUMN) as $id){$pdo->prepare('DELETE FROM quick_task_orders WHERE task_id=?')->execute([$id]);$pdo->prepare('DELETE FROM quick_tasks WHERE id=?')->execute([$id]);}
        }elseif($unit['collection']==='temaReplenishments'){
            $q=$pdo->prepare('SELECT id FROM tema_replenishments WHERE owner_account_id=? AND public_id=?');$q->execute([$owner,$r['id']]);foreach($q->fetchAll(\PDO::FETCH_COLUMN) as $id){$pdo->prepare('DELETE FROM tema_replenishment_items WHERE replenishment_id=?')->execute([$id]);$pdo->prepare('DELETE FROM tema_replenishments WHERE id=?')->execute([$id]);}
        }
    }
    public static function mirror(\PDO $pdo,array $before,array $next):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('deletion projection requires a transaction');$json=fn($v)=>json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $write=$pdo->prepare('INSERT INTO local_issue_deletions(job_id,lottery_code,issue_number,status,completed,total,payload) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),completed=VALUES(completed),total=VALUES(total),payload=VALUES(payload)');
        foreach($next['issueDeletionJobs']??[] as $id=>$j){$write->execute([$id,$j['lotteryCode'],$j['issueNumber'],$j['status'],$j['completed'],$j['total'],$json($j)]);$start=$before['issueDeletionJobs'][$id]['completed']??0;
            for($i=$start;$i<$j['completed'];$i++)self::purge($pdo,$j['units'][$i]);
            if(!empty($j['catalogRemoved'])&&empty($before['issueDeletionJobs'][$id]['catalogRemoved'])){
                $q=$pdo->prepare('SELECT id FROM issues WHERE lottery_code=? AND issue_number=? FOR UPDATE');$q->execute([$j['lotteryCode'],$j['issueNumber']]);$issueId=$q->fetchColumn();
                if($issueId!==false){$pdo->prepare('DELETE FROM draw_results WHERE issue_id=?')->execute([$issueId]);$pdo->prepare("UPDATE issues SET result_version=0,status='CLOSED' WHERE id=?")->execute([$issueId]);}
            }
        }
        $fence=$pdo->prepare('INSERT INTO local_issue_deletion_fences(lottery_code,issue_number,job_id,windows_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE windows_json=VALUES(windows_json)');
        foreach($next['issueDeletionFences']??[] as $scope=>$f){[$market,$issue]=explode(':',$scope);$fence->execute([$market,$issue,$f['jobId'],$json($f['windows'])]);}
    }
}
