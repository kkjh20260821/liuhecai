<?php
namespace app\support;

/**
 * API-level recall revocation.
 *
 * The WeChat source turns a `revokemsg` system row (msg_type 10000) into an
 * inbox row that names the withdrawn message's server id. Once that row is
 * ingested, revocation runs inside the same store transaction as the receipt:
 * the target inbox row links to the orders it produced, those orders are
 * revoked through the existing idempotent order-action ledger, and both inbox
 * rows record the outcome. Nothing is invented when a recall cannot be
 * applied — the recall row is left as an explicit decision for an operator.
 */
final class WechatRecallService
{
    /** Orders revoked automatically (or nothing needed revoking). */
    public const APPLIED = 'RECALLED';
    /** Target located but the revocation needs an operator decision. */
    public const PENDING = 'RECALL_PENDING';
    /** No inbox row carries the withdrawn message id. */
    public const UNMATCHED = 'RECALL_UNMATCHED';

    public const STATUSES = [self::APPLIED, self::PENDING, self::UNMATCHED];

    /**
     * A withdrawal row is identified by its system message type alone. The
     * target id may be absent when the source could not parse the revoke XML;
     * such a row is still a recall, it simply cannot be joined to an order.
     */
    public static function isRecall(array $row): bool
    {
        return (int)($row['msg_type'] ?? 0) === 10000;
    }

    /** The recall row's own receipt id is the operation key: replays are no-ops. */
    public static function receiptId(string $inboxId): string
    {
        return $inboxId;
    }

    /** Locate the inbox row that produced the withdrawn message. */
    public static function target(array $state, array $recall): ?array
    {
        $msgId = (string)($recall['recallTarget'] ?? '');
        if ($msgId === '') return null;
        $wx = (string)$recall['wx_account'];
        $group = (string)$recall['group_id'];
        foreach ($state['wechatInbox'] as $id => $row) {
            if ($id === ($recall['id'] ?? null)) continue;
            if ((string)$row['wx_account'] !== $wx || (string)$row['group_id'] !== $group) continue;
            if ((string)$row['msg_id'] !== $msgId || (int)$row['msg_type'] !== 1) continue;
            return ['id' => $id] + $row;
        }
        return null;
    }

    /**
     * Revoke the orders produced by the withdrawn message.
     *
     * `$manual` skips only the automatic identity gate (the recall's
     * salesperson must equal the original order's salesperson) and still
     * enforces entitlement, mutability and the idempotency receipt.
     */
    public static function apply(array &$state, string $owner, string $recallId, bool $manual = false): array
    {
        $recall = $state['wechatInbox'][$recallId] ?? null;
        if ($recall === null) throw new QuickParseException('撤回收件记录不存在', 'WECHAT_INBOX_NOT_FOUND', 404);
        if (!self::isRecall($recall)) throw new QuickParseException('该收件记录不是撤回事件', 'WECHAT_RECALL_INVALID', 422);

        $target = self::target($state, $recall);
        if ($target === null) {
            $state['wechatInbox'][$recallId] = array_merge($recall, [
                'status' => self::UNMATCHED,
                'errorCode' => 'WECHAT_RECALL_UNMATCHED',
                'errorMessage' => '撤回事件引用的原消息不在本账号收件箱，无法定位订单',
                'updatedAt' => date(DATE_ATOM),
            ]);
            return ['status' => self::UNMATCHED, 'orderIds' => [], 'targetReceiptId' => null];
        }

        if (($target['status'] ?? '') === self::APPLIED) {
            // Replayed recall: the earlier receipt is authoritative.
            return ['status' => self::APPLIED, 'orderIds' => array_values((array)($target['orderIds'] ?? [])), 'targetReceiptId' => $target['id']];
        }

        $orderIds = array_values(array_filter(
            array_map('strval', (array)($target['orderIds'] ?? [])),
            static fn(string $id): bool => $id !== ''
        ));

        try {
            MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
            if (!$manual && ($recall['salespersonId'] ?? null) !== ($target['salespersonId'] ?? null)) {
                throw new QuickParseException('撤回来自身份与原单业务员不一致，请人工核对', 'WECHAT_RECALL_IDENTITY_MISMATCH', 409);
            }
            if ($orderIds === []) {
                // Withdrawn before any order existed: nothing to revoke.
                self::mark($state, $target['id'], $recallId, []);
                $state['wechatInbox'][$recallId] = array_merge($recall, [
                    'status' => self::APPLIED, 'orderIds' => [], 'targetReceiptId' => $target['id'],
                    'errorCode' => null, 'errorMessage' => '原消息尚未生成订单，无需撤销', 'updatedAt' => date(DATE_ATOM),
                ]);
                return ['status' => self::APPLIED, 'orderIds' => [], 'targetReceiptId' => $target['id']];
            }
            [$state, $result] = OrderMutationService::applyInSnapshot(
                $state, $owner, 'recall-selected',
                ['requestId' => 'recall-'.$recallId, 'orderIds' => $orderIds, 'recallReceiptId' => self::receiptId($recallId)],
                static fn(array $current): array => OrderMutationService::revokeOrders($current, $owner, $orderIds, [], 'RECALLED', ['recallReceiptId' => $recallId])
            );
        } catch (QuickParseException|AccountException $e) {
            $state['wechatInbox'][$recallId] = array_merge($recall, [
                'status' => self::PENDING,
                'errorCode' => $e->errorCode,
                'errorMessage' => $e->getMessage(),
                'targetReceiptId' => $target['id'],
                'updatedAt' => date(DATE_ATOM),
            ]);
            return ['status' => self::PENDING, 'orderIds' => [], 'targetReceiptId' => $target['id']];
        }

        $revoked = array_values(array_filter(
            array_map('strval', (array)($result['deletedOrderIds'] ?? [])),
            static fn(string $id): bool => $id !== ''
        ));
        self::mark($state, $target['id'], $recallId, $revoked);
        $state['wechatInbox'][$recallId] = array_merge($recall, [
            'status' => self::APPLIED,
            'orderIds' => $revoked,
            'targetReceiptId' => $target['id'],
            'errorCode' => null,
            'errorMessage' => null,
            'updatedAt' => date(DATE_ATOM),
        ]);
        return ['status' => self::APPLIED, 'orderIds' => $revoked, 'targetReceiptId' => $target['id']];
    }

    private static function mark(array &$state, string $targetId, string $recallId, array $revoked): void
    {
        $state['wechatInbox'][$targetId] = array_merge($state['wechatInbox'][$targetId], [
            'status' => self::APPLIED,
            'recalledAt' => date(DATE_ATOM),
            'recallReceiptId' => self::receiptId($recallId),
            'updatedAt' => date(DATE_ATOM),
        ]);
    }
}