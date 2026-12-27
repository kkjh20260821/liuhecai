<?php
namespace app\support;

/** Mirrors changed receipts and bindings inside the root state transaction. */
final class WechatInboxRepository
{
    public static function mirror(\PDO $pdo, array $before, array $after): void
    {
        $previous = self::partitions($before);
        $current = self::partitions($after);
        if ($previous === $current) return;
        $tables = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('wechat_inbox','wechat_salesman_bind','wechat_watch_group','wechat_salesperson_watch')")->fetchColumn();
        if ((int)$tables !== 4) throw new \RuntimeException('Apply migration027/028/029/030 before writing WeChat inbox data');
        $watchColumns=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='wechat_salesperson_watch' AND column_name IN ('lottery_code','fallback_play_code')")->fetchColumn();
        if ((int)$watchColumns!==2) throw new \RuntimeException('Apply migrations 032 and 033 before writing WeChat group settings');

        $insert = $pdo->prepare('INSERT INTO wechat_inbox (tenant_id,receipt_id,wx_account,group_id,msg_id,sender_id,status,order_ids,payload) VALUES (?,?,?,?,?,?,?,?,?)');
        $update = $pdo->prepare('UPDATE wechat_inbox SET status=?,order_ids=?,payload=? WHERE tenant_id=? AND receipt_id=?');
        $delete = $pdo->prepare('DELETE FROM wechat_inbox WHERE tenant_id=? AND receipt_id=?');
        $bind = $pdo->prepare('INSERT INTO wechat_salesman_bind (tenant_id,wx_account,group_id,sender_id,salesperson_id,enabled,auto_submit,revision) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE salesperson_id=VALUES(salesperson_id),enabled=VALUES(enabled),auto_submit=VALUES(auto_submit),revision=VALUES(revision)');
        $unbind = $pdo->prepare('DELETE FROM wechat_salesman_bind WHERE tenant_id=? AND wx_account=? AND group_id=? AND sender_id=?');
        foreach (array_keys($previous + $current) as $owner) {
            [$oldInbox, $oldBindings, $oldGroups,$oldWatches] = $previous[$owner] ?? [[], [], [], []];
            [$inbox, $bindings, $groups,$watches] = $current[$owner] ?? [[], [], [], []];
            foreach (array_diff_key($oldWatches,$watches) as $w) {
                $pdo->prepare('DELETE FROM wechat_salesperson_watch WHERE tenant_id=? AND wx_account=? AND salesperson_id=?')
                    ->execute([$owner,$w['wx_account'],$w['salespersonId']]);
            }
            foreach ($watches as $key=>$w) {
                if (($oldWatches[$key]??null)===$w) continue;
                $pdo->prepare('INSERT INTO wechat_salesperson_watch (tenant_id,wx_account,salesperson_id,group_id,group_name,match_status,mode,started_at,auto_submit,auto_since,revision,generation,lottery_code,fallback_play_code)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE group_id=VALUES(group_id),group_name=VALUES(group_name),match_status=VALUES(match_status),mode=VALUES(mode),started_at=VALUES(started_at),auto_submit=VALUES(auto_submit),auto_since=VALUES(auto_since),revision=VALUES(revision),generation=VALUES(generation),lottery_code=VALUES(lottery_code),fallback_play_code=VALUES(fallback_play_code)')
                    ->execute([$owner,$w['wx_account'],$w['salespersonId'],$w['group_id'],$w['group_name'],$w['matchStatus'],$w['mode'],$w['startedAt'],(int)$w['autoSubmit'],$w['autoSince'],$w['revision'],$w['generation'],$w['lotteryCode']??null,$w['fallbackPlayCode']??null]);
            }
            foreach ($groups as $key => $g) {
                if (($oldGroups[$key]??null) === $g) continue;
                $pdo->prepare('INSERT INTO wechat_watch_group (tenant_id,wx_account,group_id,group_name,mode,source,last_receipt) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE group_name=VALUES(group_name),mode=VALUES(mode),source=VALUES(source),last_receipt=VALUES(last_receipt)')
                    ->execute([$owner,$g['wx_account'],$g['group_id'],$g['group_name'],$g['mode'],$g['source']??'', $g['lastReceipt']??null]);
            }
            foreach (array_diff_key($oldInbox, $inbox) as $id => $row) $delete->execute([$owner, $id]);
            foreach ($inbox as $id => $row) {
                if (($oldInbox[$id] ?? null) === $row) continue;
                $status = [$row['status'], json_encode($row['orderIds'], JSON_THROW_ON_ERROR), json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
                if (isset($oldInbox[$id])) $update->execute([...$status, $owner, $id]);
                else $insert->execute([$owner, $id, $row['wx_account'], $row['group_id'], $row['msg_id'], $row['sender_id'], ...$status]);
            }
            foreach (array_diff_key($oldBindings, $bindings) as $row) $unbind->execute([$owner, $row['wx_account']??'', $row['group_id'], $row['sender_id']]);
            foreach ($bindings as $key => $row) {
                if (($oldBindings[$key] ?? null) === $row) continue;
                $bind->execute([$owner, $row['wx_account']??'', $row['group_id'], $row['sender_id'], $row['salespersonId'], (int)$row['enabled'], (int)($row['autoSubmit']??false), $row['revision']]);
            }
        }
    }

    private static function partitions(array $state): array
    {
        $partitions = [];
        foreach ([AccountDirectory::primary($state)['id']=>$state] + ($state['accountBusiness'] ?? []) as $owner => $business) {
            $inbox = $business['wechatInbox'] ?? [];
            $bindings = $business['wechatBindings'] ?? [];
            $groups = $business['wechatGroups'] ?? [];
            $watches=$business['wechatWatches']??[];
            if ($inbox || $bindings || $groups || $watches) $partitions[$owner] = [$inbox, $bindings, $groups,$watches];
        }
        return $partitions;
    }
}
