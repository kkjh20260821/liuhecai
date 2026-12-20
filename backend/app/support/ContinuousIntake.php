<?php
namespace app\support;

/** Local intake periods; result collection and settlement remain independent. */
final class ContinuousIntake
{
    public static function enabled(array $state):bool
    {return ($state['intakePolicy']['mode']??null)==='CONTINUOUS';}

    public static function advance(array $state,?int $now=null):array
    {
        if(!self::enabled($state)||!isset($state['issueCatalog']))return $state;
        $now??=time();
        foreach(IssueCatalog::MARKETS as $market){
            $directory=&$state['issueCatalog']['markets'][$market];
            // Explicit deletion/unconfigured state never recreates a removed period.
            if($directory['current']===null||isset($state['issueDeletionFences'][$market.':'.$directory['current']])){unset($directory);continue;}
            $rows=&$directory['items'];$latest=null;$future=[];
            foreach($rows as $index=>&$row){
                $draw=IssueSchedule::timestamp($row['drawAt'])->getTimestamp();
                $fenced=isset($state['issueDeletionFences'][$market.':'.$row['issueNumber']]);
                if(!$fenced&&($draw<=$now||!empty($row['numbers']))){if($row['status']!=='SETTLED')$row['status']='CLOSED';}
                if(!$latest||strcmp($row['issueNumber'],$latest['issueNumber'])>0)$latest=$row;
                if($draw>$now&&empty($row['numbers'])&&$row['status']!=='SETTLED'&&!$fenced)$future[]=$index;
            }unset($row);
            $rule=$state['intakePolicy']['markets'][$market]['rollover']??'CATALOG';
            if(!$future&&$latest&&$rule==='DAILY'){
                // Macau is explicitly configured as a daily local schedule. Hong Kong
                // stays on configured/source dates unless a daily policy is requested.
                for($i=0;$i<370;$i++){
                    $draw=IssueSchedule::timestamp($latest['drawAt']);
                    if($draw->getTimestamp()>$now)break;
                    $nextDraw=$draw->modify('+1 day');
                    $period=$nextDraw->format('Y')!==$draw->format('Y')?1:(int)substr($latest['issueNumber'],-3)+1;
                    if($period>999)break;
                    $number=$nextDraw->format('Y').str_pad((string)$period,3,'0',STR_PAD_LEFT);
                    if(isset($state['issueDeletionFences'][$market.':'.$number]))break;
                    $previous=$latest['issueNumber'];
                    $latest=['issueNumber'=>$number,'businessDate'=>$nextDraw->format('Y-m-d'),'drawAt'=>$nextDraw->format(DATE_ATOM),
                        'openAt'=>$draw->format(DATE_ATOM),'status'=>$nextDraw->getTimestamp()>$now?'OPEN':'CLOSED','numbers'=>[],'special'=>null];
                    $rows[]=$latest;
                    $state['lotteryManagement'][$market]['managedIssues'][$number]=['revision'=>1,'accountOpening'=>false,'previousCurrent'=>$previous,'scheduleOrigin'=>'LOCAL_CONTINUOUS_DAILY'];
                    $state['lotteryManagement'][$market]['revision']=($state['lotteryManagement'][$market]['revision']??0)+1;
                    if($nextDraw->getTimestamp()>$now){$future[]=array_key_last($rows);break;}
                }
            }
            if($future){
                usort($future,fn($a,$b)=>IssueSchedule::timestamp($rows[$a]['drawAt'])<=>IssueSchedule::timestamp($rows[$b]['drawAt']));
                $chosen=$future[0];$directory['current']=$rows[$chosen]['issueNumber'];
                foreach($future as $index)$rows[$index]['status']=$index===$chosen?'OPEN':'CLOSED';
            }
            unset($rows,$directory);
        }
        return $state;
    }

    public static function project(array $state,string $market,?int $now=null):array
    {
        $state=self::advance($state,$now);$catalog=$state['issueCatalog']['markets'][$market];
        $current=$catalog['current'];$previous=null;
        foreach($catalog['items'] as $row)if($row['issueNumber']!==$current&&strcmp($row['issueNumber'],(string)$current)<0&&(!$previous||strcmp($row['issueNumber'],$previous['issueNumber'])>0))$previous=$row;
        foreach($catalog['items'] as &$row){
            if($row['issueNumber']===$current&&$row['status']==='OPEN'&&$previous)$row['openAt']=$previous['drawAt'];
            $row['scheduleSource']='CONTINUOUS_DRAW_CUTOFF';$row['schedulingAvailable']=true;
            $row['revision']=$state['lotteryManagement'][$market]['managedIssues'][$row['issueNumber']]['revision']??0;
        }unset($row);
        return $catalog;
    }
}
