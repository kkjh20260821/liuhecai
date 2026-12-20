<?php
namespace app\support;

/**
 * Read-only trace over records retained by the local rebuild.
 * This is deliberately not presented as a source-site or WeChat/OCR trace.
 */
final class AdminOrderTrace
{
    public function __construct(private JsonStore $store) {}

    private static function ownerId(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || trim((string)$value) === '' || strlen((string)$value) > 128) {
            throw new \InvalidArgumentException('账户参数无效');
        }
        return (string)$value;
    }

    private static function salespersonId(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || trim((string)$value) === '' || strlen((string)$value) > 128) {
            throw new \InvalidArgumentException('业务员参数无效');
        }
        return (string)$value;
    }

    private static function ownerState(array $state, string $ownerId): array
    {
        $owner = AccountDirectory::find($state, $ownerId);
        if (!$owner || isset($owner['adminCredentialId']) || ($owner['status'] ?? 'ACTIVE') === 'DELETED') {
            throw new QuickParseException('账户不存在', 'OWNER_NOT_FOUND', 404);
        }
        return [$owner, AccountStore::snapshot($state, $ownerId)];
    }

    /** Safe account selector rows; never serialize credential fields. */
    public function owners(): array
    {
        $state = $this->store->read();
        $rows = [];
        foreach (AccountDirectory::all($state) as $owner) {
            if (isset($owner['adminCredentialId']) || ($owner['status'] ?? 'ACTIVE') === 'DELETED') continue;
            $rows[] = ['userId' => (string)$owner['id'], 'account' => (string)$owner['login'],
                'displayName' => (string)($owner['displayName'] ?? $owner['login'])];
        }
        usort($rows, static fn($a, $b) => strcmp($a['account'], $b['account']));
        return $rows;
    }

    public function salespeople(array $query): array
    {
        if (array_diff(array_keys($query), ['ownerUserId'])) throw new \InvalidArgumentException('业务员查询参数无效');
        [$owner, $business] = self::ownerState($this->store->read(), self::ownerId($query['ownerUserId'] ?? null));
        $rows = [];
        foreach ($business['salespersons'] ?? [] as $person) {
            if (!is_array($person) || ($person['status'] ?? 'ACTIVE') === 'DELETED') continue;
            $id = $person['id'] ?? null; $name = $person['name'] ?? null;
            if ((!is_string($id) && !is_int($id)) || !is_string($name) || trim($name) === '') continue;
            $rows[] = ['id' => (string)$id, 'name' => $name, 'account' => (string)($person['account'] ?? $name)];
        }
        usort($rows, static fn($a, $b) => strcmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    private static function normalizedText(string $text): string
    {
        return mb_strtolower((string)preg_replace('/\s+/u', '', trim($text)), 'UTF-8');
    }

    private static function recentIssueSet(array $orders): array
    {
        $latest = [];
        foreach ($orders as $order) {
            $key = (string)($order['lotteryCode'] ?? 'UNKNOWN').':'.(string)($order['issueNumber'] ?? '');
            if (!isset($latest[$key]) || strcmp((string)($order['createdAt'] ?? ''), $latest[$key]['createdAt']) > 0) {
                $latest[$key] = ['lotteryCode' => (string)($order['lotteryCode'] ?? 'UNKNOWN'),
                    'issueNumber' => (string)($order['issueNumber'] ?? ''), 'createdAt' => (string)($order['createdAt'] ?? '')];
            }
        }
        usort($latest, static fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']));
        $result = [];
        foreach (array_slice($latest, 0, 3) as $row) $result[$row['lotteryCode'].':'.$row['issueNumber']] = true;
        return $result;
    }

    /** @return array<int,array<string,mixed>> */
    public function search(array $input): array
    {
        if (array_diff(array_keys($input), ['ownerUserId', 'salespersonId', 'rawText'])) throw new \InvalidArgumentException('追踪查询参数无效');
        $ownerId = self::ownerId($input['ownerUserId'] ?? null);
        $salespersonId = self::salespersonId($input['salespersonId'] ?? null);
        $rawText = $input['rawText'] ?? null;
        if (!is_string($rawText) || !mb_check_encoding($rawText, 'UTF-8') || mb_strlen($rawText) > 4000) throw new \InvalidArgumentException('订单原文无效');
        $needle = self::normalizedText($rawText);
        if (mb_strlen($needle, 'UTF-8') < 2) throw new \InvalidArgumentException('请输入至少两个字符');

        [$owner, $business] = self::ownerState($this->store->read(), $ownerId);
        $orders = array_values(array_filter($business['orders'] ?? [], static fn($order) => is_array($order)
            && OrderLedger::active($order) && OrderLedger::owned($order, $ownerId)
            && (string)($order['salespersonId'] ?? '') === $salespersonId));
        $recent = self::recentIssueSet($orders);
        $orders = array_values(array_filter($orders, static function ($order) use ($recent, $needle) {
            $issueKey = (string)($order['lotteryCode'] ?? 'UNKNOWN').':'.(string)($order['issueNumber'] ?? '');
            $text = self::normalizedText((string)($order['rawText'] ?? ''));
            return isset($recent[$issueKey]) && $text !== '' && mb_stripos($text, $needle, 0, 'UTF-8') !== false;
        }));
        usort($orders, static fn($a, $b) => strcmp((string)($b['createdAt'] ?? ''), (string)($a['createdAt'] ?? ''))
            ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        return array_map(static function ($order) {
            return ['orderId' => (string)$order['id'], 'lotteryCode' => (string)($order['lotteryCode'] ?? 'UNKNOWN'),
                'issueNumber' => (string)($order['issueNumber'] ?? ''), 'createdAt' => $order['createdAt'] ?? null,
                'rawText' => (string)($order['rawText'] ?? ''), 'amount' => self::amount($order),
                'status' => (string)($order['status'] ?? 'UNKNOWN')];
        }, array_slice($orders, 0, 30));
    }

    private static function amount(array $order): ?string
    {
        $value = $order['totalAmount'] ?? $order['amount'] ?? null;
        if (is_string($value) && preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D', $value)) {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            return (int)$whole.'.'.str_pad($fraction, 2, '0');
        }
        $sum = 0; $seen = false;
        foreach ($order['items'] ?? [] as $item) if (is_array($item) && isset($item['cents']) && is_numeric($item['cents'])) { $sum += (int)$item['cents']; $seen = true; }
        return $seen ? intdiv($sum, 100).'.'.str_pad((string)($sum % 100), 2, '0', STR_PAD_LEFT) : null;
    }

    private static function quickTask(array $business, string $ownerId, array $order): ?array
    {
        $taskId = $order['quickTaskId'] ?? null;
        if (!is_string($taskId) || $taskId === '') return null;
        $key = hash('sha256', $ownerId.':'.$taskId);
        $task = $business['quickTasks'][$key] ?? null;
        if (is_array($task) && ($task['ownerId'] ?? $ownerId) === $ownerId && ($task['taskId'] ?? null) === $taskId) return $task;
        foreach ($business['quickTasks'] ?? [] as $candidate) if (is_array($candidate) && ($candidate['taskId'] ?? null) === $taskId) return $candidate;
        return null;
    }

    private static function localStages(array $order, ?array $task): array
    {
        $stages = [];
        $labels = ['PENDING' => '快捷任务已排队', 'PROCESSING' => '快捷任务处理中', 'PREVIEW' => '本地预览完成', 'SUCCESS' => '快捷任务完成', 'FAILED' => '快捷任务失败'];
        foreach ($task['history'] ?? [] as $event) {
            if (!is_array($event) || !isset($labels[$event['status'] ?? ''])) continue;
            $status = (string)$event['status'];
            $stages[] = ['code' => 'LOCAL_TASK_'.$status, 'title' => $labels[$status], 'occurredAt' => $event['at'] ?? null,
                'detail' => '本地快捷任务状态为 '.$status.'。', 'evidence' => '本地持久化快捷任务状态历史'];
        }
        $stages[] = ['code' => 'LOCAL_ORDER_SAVED', 'title' => '本地订单已保存', 'occurredAt' => $order['createdAt'] ?? null,
            'detail' => '本条目来自当前仍保留的订单记录。', 'evidence' => '本地订单记录'];
        $stages[] = ['code' => 'LOCAL_ORDER_STATE', 'title' => '当前订单状态', 'occurredAt' => $order['settledAt'] ?? null,
            'detail' => '当前本地状态为 '.(string)($order['status'] ?? 'UNKNOWN').'；不推断源平台处理或结算结果。', 'evidence' => '本地订单状态字段'];
        return $stages;
    }

    public function detail(array $query, string $orderId): array
    {
        if (array_diff(array_keys($query), ['ownerUserId', 'salespersonId'])) throw new \InvalidArgumentException('追踪详情参数无效');
        $ownerId = self::ownerId($query['ownerUserId'] ?? null);
        $salespersonId = self::salespersonId($query['salespersonId'] ?? null);
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $orderId)) throw new \InvalidArgumentException('订单编号无效');
        [$owner, $business] = self::ownerState($this->store->read(), $ownerId);
        $order = null;
        foreach ($business['orders'] ?? [] as $candidate) if (is_array($candidate) && ($candidate['id'] ?? null) === $orderId
            && OrderLedger::active($candidate) && OrderLedger::owned($candidate, $ownerId)
            && (string)($candidate['salespersonId'] ?? '') === $salespersonId) { $order = $candidate; break; }
        if (!$order) throw new QuickParseException('单据不存在', 'ORDER_NOT_FOUND', 404);

        $related = array_values(array_filter($business['orders'] ?? [], static fn($candidate) => is_array($candidate)
            && OrderLedger::active($candidate) && OrderLedger::owned($candidate, $ownerId)
            && !empty($order['sourceBatchId']) && ($candidate['sourceBatchId'] ?? null) === $order['sourceBatchId']));
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $itemCents = 0; $hasItemAmount = false;
        foreach ($items as $item) if (is_array($item) && isset($item['cents']) && is_numeric($item['cents'])) { $itemCents += (int)$item['cents']; $hasItemAmount = true; }
        $task = self::quickTask($business, $ownerId, $order);
        $tasks = $task ? [['taskId' => $task['taskId'] ?? null, 'status' => $task['status'] ?? 'UNKNOWN',
            'createdAt' => $task['createdAt'] ?? null, 'updatedAt' => $task['updatedAt'] ?? null]] : [];
        return [
            'order' => ['orderId' => $orderId, 'sourceBatchId' => $order['sourceBatchId'] ?? null,
                'ownerAccount' => (string)$owner['login'], 'salespersonName' => (string)($order['salespersonName'] ?? '未记录'),
                'creatorName' => (string)($order['creatorName'] ?? '未记录'), 'creatorAccount' => (string)($order['creatorAccount'] ?? '未记录'),
                'lotteryCode' => (string)($order['lotteryCode'] ?? 'UNKNOWN'), 'issueNumber' => (string)($order['issueNumber'] ?? ''),
                'ruleSetVersion' => $order['ruleSetVersion'] ?? null, 'itemCount' => count($items),
                'itemAmount' => $hasItemAmount ? intdiv($itemCents, 100).'.'.str_pad((string)($itemCents % 100), 2, '0', STR_PAD_LEFT) : null,
                'amount' => self::amount($order), 'rawText' => (string)($order['rawText'] ?? ''),
                'createdAt' => $order['createdAt'] ?? null, 'settledAt' => $order['settledAt'] ?? null,
                'status' => (string)($order['status'] ?? 'UNKNOWN')],
            'relatedOrders' => count($related), 'sender' => (string)($order['sender'] ?? '未记录'),
            'sourceDescription' => $task ? '本地快捷解析任务关联的订单' : '本地已保存订单记录',
            'wechatMessages' => [], 'images' => [], 'tasks' => $tasks, 'stages' => self::localStages($order, $task),
            'evidenceAvailability' => ['wechatMessages' => false, 'images' => false, 'sender' => isset($order['sender']),
                'creator' => isset($order['creatorName']) || isset($order['creatorAccount']), 'ruleSetVersion' => isset($order['ruleSetVersion'])],
            'scope' => ['source' => 'local app_state', 'readOnly' => true, 'settlementVerified' => false],
        ];
    }
}
