<?php
namespace app\support;
final class CurrentDocumentRepository
{
    public static function digest(array $s):string{return ParserRuleConfig::digest([$s['currentDocumentRuns']??[],$s['currentDocumentSlots']??[],$s['currentDocumentCache']??[]]);}
    public static function mirror(\PDO $pdo,array $s):void
    {
        $write=$pdo->prepare('INSERT INTO local_current_document_runs(run_id,scope_key,lottery_code,status,completed,total,payload) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),completed=VALUES(completed),total=VALUES(total),payload=VALUES(payload)');
        foreach($s['currentDocumentRuns']??[] as $id=>$job)$write->execute([$id,$job['scopeKey'],$job['lotteryCode'],$job['status'],$job['progress']['completed'],$job['progress']['total'],json_encode($job,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    }
}
