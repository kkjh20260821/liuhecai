<?php
namespace app\support;

/** Group observations are keyed by real room ID. Preferences survive an undiscovered room. */
final class WechatWatch
{
    public static function active(array $person): bool
    {
        return (string)$person['id'] !== 'manager' && ($person['status'] ?? 'ACTIVE') === 'ACTIVE'
            && trim($person['name'] ?? '') !== '';
    }

    public static function refreshOwners(array &$state): void
    {
        $accounts=[];
        foreach ($state['wechatWatches'] ?? [] as $watch) $accounts[$watch['wx_account']]=true;
        foreach (array_keys($accounts) as $wx) self::reconcile($state,(string)$wx);
    }

    public static function rotate(array &$watch): void
    {
        $watch['revision']++;
        $watch['generation']=bin2hex(random_bytes(16));
    }

    public static function reconcile(array &$state, string $wx, ?int $start=null): array
    {
        $people=array_filter($state['salespersons'], [self::class,'active']);
        $names=array_count_values(array_map(fn($p)=>trim($p['name']),$people));
        $rooms=[];
        foreach ($state['wechatGroups'] as $g) {
            if ($g['wx_account']===$wx && !empty($g['observed']) && $g['group_name']!=='') {
                $rooms[$g['group_name']][]=$g['group_id'];
            }
        }
        $result=[];
        foreach ($people as $p) {
            $id=(string)$p['id']; $name=trim($p['name']);
            $key=ParserRuleConfig::digest([$wx,$id]);
            $ids=$rooms[$name]??[];
            $status=$names[$name]>1 || count($ids)>1 ? 'ambiguous' : ($ids ? 'matched' : 'waiting');
            $room=$status==='matched' ? $ids[0] : null;
            $effectiveName=$name;
            // Explicit binding path: when no room carries the salesperson's name,
            // match the room by the salesperson's preconfigured wechatGroupId.
            // The watch then adopts that room's real WeChat group name so ingest
            // messages keep matching (group_name equality is checked at binding).
            if ($status==='waiting') {
                $gid=trim((string)($p['wechatGroupId']??''));
                if ($gid!=='') {
                    $gKey=ParserRuleConfig::digest([$wx,$gid]);
                    $entry=$state['wechatGroups'][$gKey]??null;
                    if (is_array($entry) && !empty($entry['observed']) && !empty($entry['group_id'])) {
                        $room=$entry['group_id'];
                        $status='matched';
                        $effectiveName=(string)($entry['group_name']??'');
                        if ($effectiveName==='') $effectiveName=$name;
                    }
                }
            }
            $old=$state['wechatWatches'][$key]??null;
            $watch=['wx_account'=>$wx,'salespersonId'=>$id,'group_name'=>$effectiveName,'group_id'=>$room,'matchStatus'=>$status]
                + ($old??[]) + ['lotteryCode'=>null,'fallbackPlayCode'=>null,'mode'=>'enabled','startedAt'=>null,'revision'=>0,'generation'=>null,'autoSince'=>null,'autoSubmit'=>false];
            if (!in_array($watch['lotteryCode']??null,['MACAU','HONGKONG','MIXED'],true)) $watch['lotteryCode']=null;
            // Old installations may have auto-submit enabled without a market binding.
            // Keep their messages reviewable, but never continue blind Macau defaults.
            $unboundAuto=($watch['lotteryCode']===null && !empty($watch['autoSubmit']));
            if ($unboundAuto) { $watch['autoSubmit']=false; $watch['autoSince']=null; }
            $renamed=$old && $old['group_name']!==$effectiveName;
            if (!$old || $renamed || $old['group_id']!==$room || $old['matchStatus']!==$status || $unboundAuto) {
                if ($renamed || ($old && $old['group_id']!==null)) $watch['startedAt']=time();
                if(!$old || $renamed || $old['group_id']!==$room || $old['matchStatus']!==$status)$watch['fallbackPlayCode']=null;
                $watch['autoSubmit']=false;
                $watch['autoSince']=null;
                self::rotate($watch);
            }
            if ($watch['mode']==='enabled' && $watch['startedAt']===null && $start!==null) $watch['startedAt']=$start;
            $result[$key]=$watch;
        }
        foreach ($state['wechatWatches'] as $key=>$watch) {
            if ($watch['wx_account']===$wx && !isset($result[$key])) unset($state['wechatWatches'][$key]);
        }
        $state['wechatWatches']=$result+$state['wechatWatches'];
        return $result;
    }

    public static function binding(array $state, array $message): array
    {
        $wx=$message['wx_account'];
        foreach (self::reconcile($state,$wx) as $watch) {
            if ($watch['group_id']!==$message['group_id']) continue;
            // group_name is authoritative on the watch side. Accept when names match,
            // or when the message carries no name (hook DLL strips it; the watch name
            // was already substituted in by WechatManager before ingest).
            $msgName=trim((string)($message['group_name']??''));
            if ($msgName!=='' && $msgName!==$watch['group_name']) continue;
            if (isset($message['salespersonId']) && $message['salespersonId']!==$watch['salespersonId']) break;
            if ($watch['mode']!=='enabled' || !$watch['startedAt']) return [null,'该业务员已暂停监听'];
            return [$watch, $message['msg_type']===1 ? null : '当前仅支持文本消息审核'];
        }
        return [null,'群名或业务员已变更，请核对监听列表'];
    }
}
