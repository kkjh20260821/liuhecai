<?php
namespace app\support;

/** Explicit operator backfill: preserve existing draws, orders, current pointers and settlement state. */
final class LotteryHistoryImport
{
    public static function merge(array $state,array $document,?int $now=null):array
    {
        $now??=time();$candidate=$state;$catalog=$state['issueCatalog']??IssueCatalog::seed();$summary=[];
        if(array_keys($document['markets']??[])!==IssueCatalog::MARKETS)throw new \InvalidArgumentException('历史导入须包含澳门和香港');
        foreach(IssueCatalog::MARKETS as $market){
            $input=$document['markets'][$market];$incoming=$input['rows']??null;
            if(!is_array($incoming)||!array_is_list($incoming)||count($incoming)!==10||!is_string($input['source']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['sourceSha256']??''))throw new \InvalidArgumentException('每个市场须有十期及来源摘要');
            $config=$candidate['lotteryManagement'][$market]??['revision'=>0,'autoMode'=>false,'openTime'=>'17:30:00','drawTime'=>$catalog['markets'][$market]['drawTime'],'managedIssues'=>[]];
            $rows=$catalog['markets'][$market]['items'];$seen=[];$changes=0;$result=['inserted'=>[],'filled'=>[],'preserved'=>[]];
            foreach($incoming as $row){
                $issue=$row['issueNumber']??null;
                if(!is_string($issue)||!preg_match('/^20\d{2}(?:00[1-9]|0[1-9]\d|[1-9]\d{2})$/D',$issue)||isset($seen[$issue]))throw new \InvalidArgumentException('历史期号无效或重复');
                $seen[$issue]=true;$draw=IssueSchedule::timestamp($row['drawAt']??null);
                if($draw->getTimestamp()>$now||$draw->format('Y')!==substr($issue,0,4))throw new \InvalidArgumentException('历史开奖时间无效或位于未来');
                $numbers=$row['numbers']??null;$special=$row['special']??null;
                if(!is_array($numbers)||!array_is_list($numbers)||count($numbers)!==6)throw new \InvalidArgumentException('须提供六个正码');
                $all=[...$numbers,$special];foreach($all as $n)if(!is_int($n)||$n<1||$n>49)throw new \InvalidArgumentException('开奖号码须为1至49');
                if(count(array_unique($all))!==7)throw new \InvalidArgumentException('七球不可重复');
                IssueDeletionGuard::available($candidate,$market,$issue);
                $index=array_search($issue,array_column($rows,'issueNumber'),true);$existing=$index===false?null:$rows[$index];
                if($existing!==null){
                    if($existing['businessDate']!==$draw->format('Y-m-d'))throw new AccountException('HISTORY_CONFLICT','历史日期与已有期次不一致：'.$market.'/'.$issue,409);
                    if(!empty($existing['numbers'])){
                        $left=$existing['numbers'];$right=$numbers;sort($left);sort($right);
                        if($left!==$right||$existing['special']!==$special)throw new AccountException('HISTORY_CONFLICT','已保存开奖结果不一致：'.$market.'/'.$issue,409);
                        $result['preserved'][]=$issue;continue;
                    }
                    if($existing['status']==='SETTLED')throw new AccountException('HISTORY_CONFLICT','已结算期禁止补写开奖结果',409);
                }
                foreach([$candidate,...array_values($candidate['accountBusiness']??[])] as $business)foreach($business['orders']??[] as $order){
                    if(($order['lotteryCode']??null)===$market&&($order['issueNumber']??null)===$issue&&(($order['status']??null)==='SETTLED'||!empty($order['settledAt'])))throw new AccountException('HISTORY_CONFLICT','已有结算订单，不能补写开奖',409);
                }
                $saved=array_replace($existing??[],['issueNumber'=>$issue,'businessDate'=>$draw->format('Y-m-d'),'drawAt'=>$existing['drawAt']??$draw->format(DATE_ATOM),
                    'openAt'=>$existing['openAt']??IssueSchedule::opening($draw->format(DATE_ATOM),$config['openTime']),'status'=>'CLOSED','numbers'=>$numbers,'special'=>$special]);
                $saved['winningNumbers']=ZodiacConfig::winningNumbers($candidate,$saved);
                if($existing===null){$rows[]=$saved;$result['inserted'][]=$issue;}else{$rows[$index]=$saved;$result['filled'][]=$issue;}
                $prior=$config['managedIssues'][$issue]??[];
                $config['managedIssues'][$issue]=array_replace($prior,['revision'=>($prior['revision']??0)+1,'accountOpening'=>false,'previousCurrent'=>null,'resultSource'=>'HISTORY_IMPORT:'.$input['sourceSha256']]);$changes++;
            }
            if($changes){$config['revision']++;$candidate['lotteryManagement'][$market]=$config;$catalog['markets'][$market]['items']=$rows;}
            $summary[$market]=$result;
        }
        $candidate['issueCatalog']=IssueCatalog::validate($catalog,true);
        $hash=hash('sha256',json_encode($document,JSON_THROW_ON_ERROR));
        if(!isset($candidate['lotteryHistoryImports'][$hash])){
            $candidate['lotteryHistoryImports'][$hash]=['createdAt'=>gmdate(DATE_ATOM,$now),'sources'=>array_map(fn($v)=>['source'=>$v['source'],'sha256'=>$v['sourceSha256']],$document['markets']),'summary'=>$summary];
            $candidate['adminAudit'][]=['id'=>'history_'.bin2hex(random_bytes(12)),'actor'=>'LOCAL_DEPLOYMENT_OPERATOR','action'=>'IMPORT_TEN_DRAW_RESULTS','entityId'=>$hash,'createdAt'=>gmdate(DATE_ATOM,$now)];
        }
        return [$candidate,$summary];
    }
}
