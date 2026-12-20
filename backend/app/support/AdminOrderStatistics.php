<?php
namespace app\support;

/**
 * Read-only local order-quality summary used by the admin dashboard.
 * It intentionally reports only persisted app_state records and never infers
 * settlement, win/loss, or source-engine results from missing fields.
 */
final class AdminOrderStatistics
{
    public function __construct(private JsonStore $store) {}

    private static function money(?int $cents): ?string
    {
        if ($cents === null) return null;
        return intdiv($cents, 100).'.'.str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function amount(array $order): ?int
    {
        $value = $order['totalAmount'] ?? $order['amount'] ?? null;
        if (is_string($value) && preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D', $value)) {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        }
        $sum = 0; $seen = false;
        foreach (($order['items'] ?? []) as $item) {
            if (is_array($item) && isset($item['cents']) && is_numeric($item['cents'])) { $sum += (int)$item['cents']; $seen = true; }
        }
        return $seen ? $sum : null;
    }

    public function read(array $query = []): array
    {
        if (array_diff(array_keys($query), ['lotteryCode'])) throw new \InvalidArgumentException('订单统计参数无效');
        $lottery = (string)($query['lotteryCode'] ?? 'ALL');
        if (!in_array($lottery, ['ALL', 'MACAU', 'HONG_KONG'], true)) throw new \InvalidArgumentException('彩种参数无效');
        $state = $this->store->read(); $orders = []; $warnings = 0;
        $buckets = [['ownerId' => 'demo-account', 'orders' => $state['orders'] ?? []]];
        foreach (($state['accountBusiness'] ?? []) as $owner => $business) $buckets[] = ['ownerId' => (string)$owner, 'orders' => $business['orders'] ?? []];
        foreach ($buckets as $bucket) foreach ($bucket['orders'] as $order) {
            if (!is_array($order) || (($order['status'] ?? '') === 'DELETED')) continue;
            if ($lottery !== 'ALL' && ($order['lotteryCode'] ?? '') !== $lottery) continue;
            $order['_ownerId'] = $bucket['ownerId']; $order['_amountCents'] = self::amount($order);
            if ($order['_amountCents'] === null) $warnings++;
            $orders[] = $order;
        }
        usort($orders, static fn($a, $b) => strcmp((string)($b['createdAt'] ?? ''), (string)($a['createdAt'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        $issues = []; $plays = []; $sources = []; $statuses = [];
        $totalCents = 0; $knownAmount = 0;
        foreach ($orders as $order) {
            $issue = (string)($order['issueNumber'] ?? '未知期号');
            $status = (string)($order['status'] ?? 'UNKNOWN'); $play = (string)($order['playName'] ?? $order['playCode'] ?? '未知玩法');
            $source = (string)($order['salespersonName'] ?? $order['salespersonId'] ?? '管理员/补货');
            $amount = $order['_amountCents'];
            if (!isset($issues[$issue])) $issues[$issue] = ['issueNumber' => $issue, 'lotteryCodes' => [], 'orders' => 0, 'recorded' => 0, 'errors' => 0, 'settled' => 0, 'amountCents' => 0, 'knownAmountCount' => 0, 'unknownAmountCount' => 0];
            $row =& $issues[$issue]; $row['orders']++; $row['lotteryCodes'][$order['lotteryCode'] ?? 'UNKNOWN'] = true;
            if ($status === 'ERROR') $row['errors']++; elseif ($status === 'SETTLED') $row['settled']++; else $row['recorded']++;
            if ($amount === null) $row['unknownAmountCount']++; else { $row['amountCents'] += $amount; $row['knownAmountCount']++; $totalCents += $amount; $knownAmount++; }
            $plays[$play] = ($plays[$play] ?? 0) + 1; $sources[$source] = ($sources[$source] ?? 0) + 1; $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            unset($row);
        }
        $issueRows = array_values($issues); usort($issueRows, static fn($a, $b) => strcmp($b['issueNumber'], $a['issueNumber'])); $issueRows = array_slice($issueRows, 0, 3);
        foreach ($issueRows as &$row) { $row['lotteryCodes'] = array_keys($row['lotteryCodes']); $row['amount'] = $row['knownAmountCount'] ? self::money($row['amountCents']) : null; unset($row['amountCents'], $row['knownAmountCount']); } unset($row);
        arsort($plays); arsort($sources); arsort($statuses);
        return ['generatedAt' => date(DATE_ATOM), 'lotteryCode' => $lottery, 'scope' => ['source' => 'local app_state', 'settlementVerified' => false, 'allAccounts' => true],
            'summary' => ['orderCount' => count($orders), 'issueCount' => count($issues), 'knownAmountOrderCount' => $knownAmount, 'unknownAmountCount' => $warnings, 'amount' => $knownAmount ? self::money($totalCents) : null],
            'issues' => $issueRows, 'playStats' => $plays, 'sourceStats' => $sources, 'statusStats' => $statuses,
            'notes' => ['仅统计当前本地状态中已保存且未删除的订单，最多展示最近三期。', '未保存的中奖、退水和结算字段保持未知，不由本页推算。']];
    }
}
