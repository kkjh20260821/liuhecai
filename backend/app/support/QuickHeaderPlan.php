<?php
namespace app\support;

/** Source-observed standalone headers, with byte ranges in the shared MappedText. */
final class QuickHeaderPlan
{
    public static function lines(string $text,?string $fallbackPlay=null): array
    {
        $lines=[];$titles=[];$firstPlay=null;
        foreach(preg_split('/[\n;；]+/u',$text,-1,PREG_SPLIT_OFFSET_CAPTURE) as [$raw,$rawStart]){
            $line=trim($raw);if($line==='')continue;
            $start=$rawStart+strlen($raw)-strlen(ltrim($raw));$body=$line;$region=null;
            $compoundHeader=QuickCompoundSyntax::header($line);
            $leading=QuickCompoundSyntax::leading($body);if($leading)$body=substr($body,$leading['bytes']);
            if(preg_match('/^(澳门|香港)\s*/u',$body,$match)){
                $regionStart=$start+strlen($line)-strlen($body);
                $region=['market'=>$match[1]==='香港'?'HONGKONG':'MACAU','start'=>$regionStart,'end'=>$regionStart+strlen($match[1])];
                $body=substr($body,strlen($match[0]));
            }
            $leading=QuickCompoundSyntax::leading($body);if($leading)$body=substr($body,$leading['bytes']);
            $playStart=$start+strlen($line)-strlen($body);$play=QuickParser::playPrefix($body,$fallbackPlay);
            $playEnd=$play?$playStart+strlen(rtrim(substr($body,0,$play['bytes']))):null;
            if($play)$body=substr($body,$play['bytes']);
            $leading=QuickCompoundSyntax::leading($body);if($leading)$body=substr($body,$leading['bytes']);
            $header=$compoundHeader!==null||$body===''&&($region!==null||$play!==null);
            $index=count($lines);
            $lines[]=['text'=>$line,'start'=>$start,'rawStart'=>$rawStart,'end'=>$start+strlen($line),'header'=>$header,'region'=>$region,'play'=>$play,'playStart'=>$playStart,'playEnd'=>$playEnd,'scope'=>null,'backfillPlay'=>null];
            if($play!==null&&$firstPlay===null)$firstPlay=$index;
            if($header&&$region!==null)$titles[]=$index;
        }
        if($firstPlay!==null&&$lines[$firstPlay]['header']){
            for($i=0;$i<$firstPlay;$i++)if(!$lines[$i]['header'])$lines[$i]['backfillPlay']=$lines[$firstPlay];
        }
        if(!$titles)return $lines;
        // Adjacent header-only lines name a shared multi-region header.
        $titleGroup=[];$group=null;$hasBody=true;
        foreach($lines as $index=>$line){
            if($line['header']&&$line['region']!==null){
                if($hasBody||$group===null)$group=$index;
                $titleGroup[$index]=$group;$hasBody=false;
            }elseif(!$line['header'])$hasBody=true;
        }
        // A leading amount block shares the first standalone region title,
        // including a title at the end. Later region titles begin new scopes.
        $scope=$titles[0];$scopes=[];
        foreach($lines as $index=>&$line){
            if($line['header']&&$line['region']!==null)$scope=$titleGroup[$index];
            $line['scope']=$scope;
            $scopes[$scope]??=['title'=>$lines[$scope],'regions'=>[],'inline'=>[],'titleCount'=>0];
            if($line['region']!==null){
                $r=$line['region'];$scopes[$scope]['regions'][$r['market']]??=$r;
                if(!$line['header'])$scopes[$scope]['inline'][]=$r;
                else $scopes[$scope]['titleCount']++;
            }
        }unset($line);
        foreach($lines as &$line)if($line['scope']!==null)$line['scope']=$scopes[$line['scope']];
        return $lines;
    }
}
