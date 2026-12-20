<?php
namespace app\support;

/** Root-transaction fence also covers workers and delayed requests through AccountStore. */
final class IssueDeletionGuard
{
    public static function available(array $s,string $market,string $issue):void
    {if(isset($s['issueDeletionFences'][$market.':'.$issue]))throw new AccountException('ISSUE_DATA_DELETED','本期数据已进入清理，不能重新写入或结算',409);}
    private static function bound(array $r,string $market,string $issue):bool
    {
        if(IssueDeletionScope::belongs($r,$market,$issue))return true;
        $input=$r['input']??$r;$lottery=$input['sourceLotteryCode']??$input['fallbackLotteryCode']??(array_key_exists('sourceIssueNumber',$input)?'MACAU':null);
        if($lottery==='HONG_KONG')$lottery='HONGKONG';return $lottery===$market&&($input['sourceIssueNumber']??null)===$issue;
    }
    private static function deepBound(array $r,string $market,string $issue):bool
    {if(self::bound($r,$market,$issue))return true;foreach($r as $value)if(is_array($value)&&self::deepBound($value,$market,$issue))return true;return false;}
    public static function freezesRecord(array $s,string $owner,array $record):bool
    {
        foreach($s['issueDeletionFences']??[] as $scope=>$fence){[$market,$issue]=explode(':',$scope);if(self::bound($record,$market,$issue))return true;$window=$fence['windows'][$owner]??null;if($window&&IssueDeletionScope::workMatches($record,$window,[]))return true;}return false;
    }
    private static function committedBatch(array $before,array $next):array
    {
        $units=[];foreach($before['issueDeletionJobs']??[] as $id=>$old){$job=$next['issueDeletionJobs'][$id]??null;
            if(!$job||!($old['prepared']??false)||$old['status']!=='RUNNING'||$job['revision']!==$old['revision']+1||!in_array($job['status'],['RUNNING','COMPLETED'],true)||$job['total']!==$old['total']||$job['completed']<$old['completed']||$job['completed']>$old['total']||ParserRuleConfig::digest($job['units'])!==ParserRuleConfig::digest($old['units']))continue;
            foreach(array_slice($old['units'],$old['completed'],$job['completed']-$old['completed']) as $unit)$units[$unit['owner']][$unit['collection']][]=$unit;
        }return $units;
    }
    private static function afterBatch(array $records,array $units):array
    {
        $list=array_is_list($records);foreach($units as $unit){if(!$unit['list']){if(array_key_exists($unit['key'],$records)&&ParserRuleConfig::digest($records[$unit['key']])===$unit['hash'])unset($records[$unit['key']]);}
            else foreach($records as $key=>$r)if(ParserRuleConfig::digest($r)===$unit['hash']){unset($records[$key]);break;}}
        return $list?array_values($records):$records;
    }
    public static function enforce(array $before,array $next):void
    {
        $batch=self::committedBatch($before,$next);
        foreach($before['issueDeletionFences']??[] as $scope=>$fence){
            if(($next['issueDeletionFences'][$scope]??null)!==$fence)throw new AccountException('ISSUE_DATA_DELETED','不能移除已准备的清理范围',409);
            $old=$before['issueDeletionJobs'][$fence['jobId']]??[];$job=$next['issueDeletionJobs'][$fence['jobId']]??[];
            [$market,$issue]=explode(':',$scope);$oldRow=IssueDeletionScope::findRow($before,$market,$issue);$newRow=IssueDeletionScope::findRow($next,$market,$issue);
            $finalizing=($old['status']??null)==='RUNNING'&&($job['status']??null)==='COMPLETED'&&($job['revision']??0)===($old['revision']??0)+1&&($job['completed']??-1)===($old['total']??-2)&&($job['total']??null)===($old['total']??null)&&!empty($old['scope']['catalogIncluded'])&&!empty($job['catalogRemoved'])&&ParserRuleConfig::digest($old['units'])===ParserRuleConfig::digest($job['units'])&&ParserRuleConfig::digest($oldRow)===ParserRuleConfig::digest($job['catalogSnapshot']['row']??null);
            if(($oldRow!==$newRow&&!($oldRow!==null&&$newRow===null&&$finalizing))||(($next['issueCatalog']['markets'][$market]['current']??null)===$issue&&($before['issueCatalog']['markets'][$market]['current']??null)!==$issue))throw new AccountException('ISSUE_DATA_DELETED','清理期次不能重新开盘或覆盖',409);
            foreach(IssueDeletionScope::buckets($next) as $owner=>$b){$oldBusiness=OpeningTimePolicy::business($before,$owner);$window=$fence['windows'][$owner]??null;$ids=[];$caseIds=[];
                foreach($old['units']??[] as $unit)if($unit['owner']===$owner){if($unit['collection']==='orders')$ids[$unit['record']['id']]=true;if($unit['collection']==='quickImageCases')$caseIds[$unit['record']['id']]=true;}
                foreach(IssueDeletionScope::COLLECTIONS as $collection){
                    $select=function(array $records)use($collection,$market,$issue,$owner,$window,$ids,$caseIds):array{$out=[];foreach($records as $key=>$r)if($collection==='exportedOrders'&&(string)$key===hash('sha256',$owner.':'.$market.':'.$issue)||is_array($r)&&(self::deepBound($r,$market,$issue)||IssueDeletionScope::references($r,$ids)||isset($caseIds[$r['caseId']??''])||$window&&in_array($collection,['quickTasks','quickImageCases'],true)&&IssueDeletionScope::workMatches($r,$window,[])))$out[$key]=$r;return array_is_list($records)?array_values($out):$out;};
                    $a=$select(self::afterBatch($oldBusiness[$collection]??[],$batch[$owner][$collection]??[]));$bRows=$select($b[$collection]??[]);
                    if(ParserRuleConfig::digest($a)!==ParserRuleConfig::digest($bRows))throw new AccountException('ISSUE_DATA_DELETED','本期及冻结工作台记录正在清理或已清理',409);
                }
            }
        }
        // A reused original request/task key must not recreate deleted data under a later issue.
        $protected=[];foreach($next['issueDeletionJobs']??[] as $job)if($job['prepared']??false){
            foreach($job['units']??[] as $unit){if(!in_array($unit['collection'],['orders','quickTasks','quickImageCases'],true))continue;$owner=$unit['owner'];$field=match($unit['collection']){'orders'=>'requestId','quickTasks'=>'taskId','quickImageCases'=>'sourceKey'};$id=$unit['record'][$field]??null;if(!is_string($id)||$id==='')continue;
                $protected[$owner][$unit['collection']][$field][$id]=true;
            }
        }
        foreach($protected as $owner=>$collections)foreach($collections as $collection=>$fields)foreach($fields as $field=>$ids){$counts=[];foreach(OpeningTimePolicy::business($before,$owner)[$collection]??[] as $r)if(isset($ids[$r[$field]??'']))$counts[$r[$field]]=($counts[$r[$field]]??0)+1;
            foreach(OpeningTimePolicy::business($next,$owner)[$collection]??[] as $r)if(isset($ids[$r[$field]??''])){if(($counts[$r[$field]]??0)<=0)throw new AccountException('DELETION_REQUEST_REPLAY','已清理请求不能重新生成数据',409);$counts[$r[$field]]--;}
        }
    }
}
