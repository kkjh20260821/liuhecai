<?php
namespace app\support;

/**
 * Honest local analytics over persisted quick-parse task receipts.
 * This is not the source site's message ingestion or parser-quality telemetry.
 */
final class AdminDailyTaskActivity
{
    private const REGIONS = ['MACAU', 'HONG_KONG'];
    private const STATUSES = ['SUCCESS', 'FAILED', 'PENDING', 'PROCESSING', 'PREVIEW'];
    private const ZONE = 'Asia/Shanghai';

    public function __construct(private JsonStore $store) {}

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || strlen($value) > 80 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1\d|2[0-3]):[0-5]\d)?$/D', $value, $m)) return null;
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone(self::ZONE));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) return null;
            return $date->setTimezone(new \DateTimeZone(self::ZONE));
        }
        catch (\Exception) { return null; }
    }

    private static function region(array $task, array $ordersByTask, string $ownerId): string
    {
        $markets = [];
        foreach (array_keys($ordersByTask[$ownerId.':'.(string)($task['taskId'] ?? '')] ?? []) as $code) $markets[$code] = true;
        if (count($markets) === 1) return (string)array_key_first($markets);
        if (count($markets) > 1) return 'MIXED';
        // A declared input/fallback market is not proof of the market of a failed or unpersisted order.
        return 'UNKNOWN';
    }

    private static function samples(array $task): array
    {
        $out = [];
        foreach ($task['parseDurationSamplesMs'] ?? [] as $value) {
            if ((is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
                && is_finite((float)$value) && (float)$value >= 0 && (float)$value <= 120000) {
                $out[] = round((float)$value, 3);
            }
        }
        return $out;
    }

    private static function percentile(array $values, float $quantile): ?float
    {
        if (!$values) return null;
        sort($values, SORT_NUMERIC);
        $index = max(0, (int)ceil($quantile * count($values)) - 1);
        return round((float)$values[$index], 3);
    }

    private static function summarize(array $events): array
    {
        $counts = array_fill_keys(self::STATUSES, 0); $counts['OTHER'] = 0; $durations = [];
        foreach ($events as $event) {
            $status = (string)($event['status'] ?? '');
            $key = in_array($status, self::STATUSES, true) ? $status : 'OTHER';
            $counts[$key]++;
            $durations = array_merge($durations, $event['parseDurationSamplesMs']);
        }
        return ['taskCount' => count($events), 'statusCounts' => $counts,
            'parseDurationSampleCount' => count($durations), 'parseDurationP50Ms' => self::percentile($durations, .50),
            'parseDurationP95Ms' => self::percentile($durations, .95), 'parseDurationP99Ms' => self::percentile($durations, .99)];
    }

    private static function query(array $query): array
    {
        if (array_diff(array_keys($query), ['day', 'region', 'interval'])) throw new \InvalidArgumentException('每日统计参数无效');
        $day = $query['day'] ?? (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->format('Y-m-d');
        if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) throw new \InvalidArgumentException('统计日期无效');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone(self::ZONE));
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $day) throw new \InvalidArgumentException('统计日期无效');
        $today = new \DateTimeImmutable('today', new \DateTimeZone(self::ZONE));
        if ($date > $today) throw new \InvalidArgumentException('统计日期不能晚于今天');
        $region = $query['region'] ?? 'ALL';
        if (!is_string($region) || !in_array($region, ['ALL', ...self::REGIONS], true)) throw new \InvalidArgumentException('彩种参数无效');
        $interval = $query['interval'] ?? '60';
        if ((!is_string($interval) && !is_int($interval)) || !in_array((string)$interval, ['10', '30', '60'], true)) throw new \InvalidArgumentException('统计间隔无效');
        return [$day, $region, (int)$interval];
    }

    public function read(array $query = []): array
    {
        [$day, $region, $interval] = self::query($query);
        $state = $this->store->read();
        $primaryId = (string)AccountDirectory::primary($state)['id'];
        $accounts = AccountDirectory::all($state);
        $taskRows = []; $seen = [];

        $taskBuckets = [[$primaryId, $state['quickTasks'] ?? []]];
        foreach ($state['accountBusiness'] ?? [] as $ownerId => $business) {
            if (is_array($business)) $taskBuckets[] = [(string)$ownerId, $business['quickTasks'] ?? []];
        }
        foreach ($taskBuckets as [$bucketOwner, $tasks]) {
            if (!is_array($tasks)) continue;
            foreach ($tasks as $mapKey => $task) {
                if (!is_array($task)) continue;
                $ownerId = (string)($task['ownerId'] ?? $bucketOwner);
                $taskId = (string)($task['taskId'] ?? '');
                $unique = $ownerId.':'.($taskId !== '' ? $taskId : (string)$mapKey);
                if (isset($seen[$unique])) continue;
                $seen[$unique] = true;
                $created = self::date($task['createdAt'] ?? null);
                if (!$created || $created->format('Y-m-d') !== $day) continue;
                $rawStatus = strtoupper((string)($task['status'] ?? 'UNKNOWN'));
                $status = in_array($rawStatus, self::STATUSES, true) ? $rawStatus : 'OTHER';
                $taskRows[] = ['ownerId' => $ownerId, 'taskId' => $taskId, 'createdAt' => $created,
                    'minute' => ((int)$created->format('H')) * 60 + (int)$created->format('i'), 'status' => $status,
                    'region' => 'UNKNOWN', 'parseDurationSamplesMs' => self::samples($task)];
            }
        }

        $ordersByTask = [];
        $orderBuckets = [[$primaryId, $state['orders'] ?? []]];
        foreach ($state['accountBusiness'] ?? [] as $ownerId => $business) {
            if (is_array($business)) $orderBuckets[] = [(string)$ownerId, $business['orders'] ?? []];
        }
        foreach ($orderBuckets as [$ownerId, $orders]) {
            if (!is_array($orders)) continue;
            foreach ($orders as $order) {
                if (!is_array($order) || !OrderLedger::active($order)) continue;
                $taskId = $order['quickTaskId'] ?? null;
                if (!is_string($taskId) || $taskId === '') continue;
                $market = (string)($order['lotteryCode'] ?? '');
                if ($market === 'HONGKONG') $market = 'HONG_KONG';
                if (!in_array($market, self::REGIONS, true)) continue;
                $ordersByTask[(string)($order['ownerId'] ?? $ownerId).':'.$taskId][$market] = true;
            }
        }

        foreach ($taskRows as &$row) $row['region'] = self::region(['taskId' => $row['taskId']], $ordersByTask, $row['ownerId']);
        unset($row);
        $events = array_values(array_filter($taskRows, static fn($row) => $region === 'ALL' || $row['region'] === $region));
        $regionCounts = array_fill_keys([...self::REGIONS, 'UNKNOWN', 'MIXED'], 0);
        foreach ($taskRows as $row) $regionCounts[$row['region']] = ($regionCounts[$row['region']] ?? 0) + 1;
        usort($events, static fn($a, $b) => $a['createdAt'] <=> $b['createdAt']);

        $buckets = []; $accountsByName = []; $allDurations = [];
        if ($events) {
            $first = intdiv($events[0]['minute'], $interval) * $interval;
            $last = intdiv($events[array_key_last($events)]['minute'], $interval) * $interval;
            for ($start = $first; $start <= $last; $start += $interval) $buckets[$start] = [];
            foreach ($events as $event) {
                $start = intdiv($event['minute'], $interval) * $interval;
                $buckets[$start][] = $event;
                $account = $accounts[$event['ownerId']] ?? null;
                $name = (string)($account['displayName'] ?? $account['login'] ?? '未知账户');
                $accountsByName[$event['ownerId']]['ownerId'] = $event['ownerId'];
                $accountsByName[$event['ownerId']]['account'] = (string)($account['login'] ?? $name);
                $accountsByName[$event['ownerId']]['name'] = $name;
                $accountsByName[$event['ownerId']]['events'][] = $event;
                $allDurations = array_merge($allDurations, $event['parseDurationSamplesMs']);
            }
        }

        $bucketRows = [];
        foreach ($buckets as $start => $items) {
            $summary = self::summarize($items);
            $bucketRows[] = ['start' => (int)$start, 'end' => min(1440, (int)$start + $interval), ...$summary];
        }
        $hourlyEvents = [];
        foreach ($events as $event) $hourlyEvents[((int)floor($event['minute'] / 60) * 60)][] = $event;
        $hourly = [];
        foreach ($hourlyEvents as $start => $items) $hourly[] = ['start' => (int)$start, 'end' => min(1440, (int)$start + 60), ...self::summarize($items)];

        $rank = [];
        foreach ($accountsByName as $row) $rank[] = ['ownerId' => $row['ownerId'], 'account' => $row['account'], 'name' => $row['name'], ...self::summarize($row['events'])];
        usort($rank, static fn($a, $b) => $b['taskCount'] <=> $a['taskCount'] ?: strcmp($a['account'], $b['account']));

        return ['generatedAt' => (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->format(DATE_ATOM),
            'filter' => ['day' => $day, 'region' => $region, 'intervalMinutes' => $interval],
            'scope' => ['source' => 'local quick-task records', 'readOnly' => true, 'completeDayCoverage' => false,
                'includesChatContent' => false, 'parserIdentityVerified' => false, 'regionAttribution' => $regionCounts],
            'available' => count($events) > 0, 'coverage' => ['from' => $events ? $events[0]['createdAt']->format(DATE_ATOM) : null,
                'to' => $events ? $events[array_key_last($events)]['createdAt']->format(DATE_ATOM) : null, 'partial' => true],
            'summary' => [...self::summarize($events), 'retainedTaskCountForDay' => count($taskRows)],
            'buckets' => $bucketRows, 'hourly' => $hourly, 'accounts' => $rank,
            'notes' => ['仅统计当前本地保留的快捷录单任务，不代表微信接收消息、源站解析结果或完整全天流量。',
                '解析耗时只使用本地实际采集的解析函数执行样本；未采集的历史耗时为未知，不按零处理。',
                '彩种只在任务关联的仍保留订单可以证明时归类；未落单或跨彩种任务不猜定单一彩种。']];
    }
}
