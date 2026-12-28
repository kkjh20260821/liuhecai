<?php
namespace app\support;

/** Read-only projection of locally persisted administrative audit events. */
final class AdminAuditLog
{
    private const ACTIONS = [
        'DISPLAY_NAME' => 'MEMBER_DISPLAY_NAME_CHANGED', 'STATUS' => 'MEMBER_STATUS_CHANGED',
        'FORCE_LOGOUT' => 'MEMBER_FORCE_LOGOUT', 'UNLOCK' => 'MEMBER_LOGIN_UNLOCKED', 'PASSWORD' => 'MEMBER_PASSWORD_RESET', 'ENTRY_CODE' => 'MEMBER_ENTRY_CODE_CHANGED',
        'EXTEND_EXPIRY' => 'MEMBER_EXPIRY_EXTENDED', 'EXTEND_ALL_EXPIRY' => 'MEMBER_EXPIRY_EXTENDED',
        'ADMIN_MEMBERSHIP_REPLACEMENT_NO_CREDIT' => 'MEMBER_MEMBERSHIP_CHANGED',
        'RECHARGE' => 'MEMBER_WALLET_RECHARGED', 'DEBIT' => 'MEMBER_WALLET_DEBITED',
        'ACCOUNTING_GRANT_CREATED' => 'ACCOUNTING_ACCESS_GRANTED', 'ACCOUNTING_GRANT_REVOKED' => 'ACCOUNTING_ACCESS_REVOKED',
    ];
    private const FIELDS = [
        'displayName'=>'姓名', 'status'=>'账号状态', 'expiresAt'=>'有效期', 'version'=>'登录会话版本',
        'revision'=>'记录版本', 'passwordHash'=>'登录凭据', 'planCode'=>'套餐', 'planName'=>'套餐名称',
        'membershipStatus'=>'会员状态', 'rankingLimit'=>'查看条数', 'price'=>'价格', 'serviceDays'=>'服务天数',
        'permissions'=>'权限', 'active'=>'启用状态', 'sortOrder'=>'排序', 'isTrial'=>'试用属性', 'parentId'=>'上级', 'yearZodiac'=>'年度生肖', 'hostname'=>'专属域名', 'failureRedirectUrl'=>'登录失败跳转',
    ];
    public function __construct(private JsonStore $store) {}

    private static function text(array $query, string $key, int $limit): string
    {
        $value = $query[$key] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw new \InvalidArgumentException('审计查询参数无效');
        }
        return trim($value);
    }

    private static function date(array $query, string $key): string
    {
        $value = self::text($query, $key, 10);
        if ($value !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ||
            !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4)))) {
            throw new \InvalidArgumentException('审计日期格式无效');
        }
        return $value;
    }

    private static function normalize(array $row, string $kind): ?array
    {
        $createdAt = $row['createdAt'] ?? null;
        if (!is_string($createdAt) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D', $createdAt, $parts) ||
            !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || (int)$parts[4] > 23 || (int)$parts[5] > 59 || (int)$parts[6] > 59 || preg_match('/[+-]14:(?!00)/', $createdAt)) return null;
        try { $date = new \DateTimeImmutable($createdAt, new \DateTimeZone('Asia/Shanghai')); $stamp = $date->getTimestamp(); }
        catch (\Throwable) { return null; }
        if (!is_string($row['id'] ?? null) || $row['id'] === '' ||
            !is_string($row['actor'] ?? null) || $row['actor'] === '' ||
            !is_string($row['action'] ?? null) || $row['action'] === '') return null;

        $target = $row['accountId'] ?? $row['memberId'] ?? $row['entityId'] ?? $row['planCode'] ?? null;
        if (!is_string($target) && !is_int($target)) $target = null;
        $amount = $row['amount'] ?? $row['price'] ?? null;
        if (!is_string($amount) || !preg_match('/^(?:0|[1-9]\d{0,9})\.\d{2}$/D', $amount)) $amount = null;
        $requestId = $row['requestId'] ?? null;
        if (!is_string($requestId) || strlen($requestId) > 100) $requestId = null;

        // Compare only known fields. Neither arbitrary keys nor field values are exposed.
        $changedFields = [];
        $before = is_array($row['before'] ?? null) ? $row['before'] : [];
        $after = is_array($row['after'] ?? null) ? $row['after'] : [];
        foreach (self::FIELDS as $field => $label) {
            if (array_key_exists($field, $before) !== array_key_exists($field, $after) || ($before[$field] ?? null) !== ($after[$field] ?? null)) $changedFields[] = $field;
        }
        $actionCode = self::ACTIONS[$row['action']] ?? $row['action'];
        $targetType = isset($row['accountId']) ? 'MEMBER' : (isset($row['memberId']) ? 'FINANCE_MEMBER' : ($kind === 'PLAN' ? 'PLAN' : (str_starts_with($row['action'], 'ACCOUNTING_GRANT_') ? 'ACCOUNTING_ACCESS' : ($row['action'] === 'ADMIN_PASSWORD_CHANGED' ? 'ADMIN' : 'SYSTEM'))));
        $ip = is_string($row['ipAddress'] ?? null) && filter_var($row['ipAddress'], FILTER_VALIDATE_IP) ? $row['ipAddress'] : null;
        $details = [];
        if ($amount !== null) $details[] = '金额：¥'.$amount;
        foreach ($changedFields as $field) $details[] = self::FIELDS[$field].'已变更';
        if ($requestId !== null) $details[] = '请求编号：'.$requestId;
        if (!$details) $details[] = '已记录操作；未记录详细变更';
        return [
            'id' => substr($row['id'], 0, 120), 'source' => $kind, 'actor' => mb_substr($row['actor'], 0, 120),
            'action' => mb_substr($row['action'], 0, 120), 'createdAt' => $date->format(DATE_ATOM),
            'targetId' => $target === null ? null : mb_substr((string)$target, 0, 120),
            'amount' => $amount, 'requestId' => $requestId,
            'actionCode' => mb_substr($actionCode, 0, 120), 'operatorAccount' => mb_substr($row['actor'], 0, 120),
            'operatorDisplayName' => null, 'targetType' => $targetType, 'targetAccount' => null, 'targetDisplayName' => null,
            'ipAddress' => $ip, 'details' => $details, 'summary' => implode('；', $details),
            'changedFields' => $changedFields, '_stamp' => $stamp,
            '_day' => $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d'),
        ];
    }

    public function read(array $query, int $defaultPageSize = 20): array
    {
        // The source bundle names this read endpoint `audit-logs` and sends
        // actionCode/keyword; the local view also exposes actor/action/source
        // filters. Accept both query vocabularies without broadening the DTO.
        $allowed = ['actor', 'action', 'actionCode', 'keyword', 'source', 'startDate', 'endDate', 'page', 'pageSize'];
        if (array_diff(array_keys($query), $allowed)) throw new \InvalidArgumentException('审计查询参数无效');
        $actor = mb_strtolower(self::text($query, 'actor', 120));
        if (isset($query['action'], $query['actionCode']) && $query['action'] !== $query['actionCode']) {
            throw new \InvalidArgumentException('审计操作筛选参数冲突');
        }
        $action = mb_strtolower(self::text($query, 'action', 120));
        $actionCode = self::text($query, 'actionCode', 120);
        $actionCode = self::ACTIONS[$actionCode] ?? $actionCode;
        $keyword = mb_strtolower(self::text($query, 'keyword', 120));
        $source = self::text($query, 'source', 20);
        if (!in_array($source, ['', 'ADMIN', 'MEMBER', 'PLAN'], true)) throw new \InvalidArgumentException('审计来源无效');
        $start = self::date($query, 'startDate'); $end = self::date($query, 'endDate');
        if ($start !== '' && $end !== '' && $start > $end) throw new \InvalidArgumentException('开始日期不能晚于结束日期');
        $page = self::text($query, 'page', 7); $size = self::text($query, 'pageSize', 3);
        if ($page === '') $page = '1';
        if ($size === '') $size = (string)$defaultPageSize;
        if (!preg_match('/^[1-9]\d{0,6}$/D', $page) || !preg_match('/^[1-9]\d{0,2}$/D', $size) || (int)$size > 100) throw new \InvalidArgumentException('审计分页参数无效');

        $state = $this->store->read(); $events = []; $omitted = 0;
        foreach (['ADMIN' => 'adminAudit', 'MEMBER' => 'adminMemberAudit', 'PLAN' => 'membershipCatalogAudit'] as $kind => $bucket) {
            if ($source !== '' && $source !== $kind) continue;
            foreach ($state[$bucket] ?? [] as $row) {
                $event = is_array($row) ? self::normalize($row, $kind) : null;
                if ($event === null) $omitted++; else $events[] = $event;
            }
        }
        $events = array_values(array_filter($events, static function (array $event) use ($actor, $action, $actionCode, $keyword, $start, $end): bool {
            $day = $event['_day'];
            $matchesKeyword = $keyword === '' || str_contains(mb_strtolower(implode(' ', array_filter([
                $event['actor'], $event['action'], $event['actionCode'], $event['summary'], $event['ipAddress'] ?? '',
                (string)($event['targetId'] ?? ''), (string)($event['requestId'] ?? ''),
            ]))), $keyword);
            return ($actor === '' || str_contains(mb_strtolower($event['actor']), $actor)) &&
                ($action === '' || str_contains(mb_strtolower($event['action']), $action)) &&
                ($actionCode === '' || $event['actionCode'] === $actionCode) &&
                $matchesKeyword &&
                ($start === '' || $day >= $start) && ($end === '' || $day <= $end);
        }));
        usort($events, static fn(array $a, array $b): int => ($b['_stamp'] <=> $a['_stamp']) ?: strcmp($b['id'], $a['id']) ?: strcmp($a['source'], $b['source']));
        foreach ($events as &$event) unset($event['_stamp'], $event['_day']); unset($event);
        $total = count($events); $pageNumber = (int)$page; $pageSize = (int)$size;
        return ['items' => array_slice($events, ($pageNumber - 1) * $pageSize, $pageSize), 'total' => $total,
            'page' => $pageNumber, 'pageSize' => $pageSize, 'sourceScope' => 'LOCAL_PERSISTED_ADMIN_EVENTS',
            'readOnly' => true, 'timezone' => 'Asia/Shanghai', 'omittedCount' => $omitted,
            'notes' => ['仅查询本地持久化的后台、会员和套餐目录事件。', '不包含完整源站操作审计；敏感字段值、操作原因和 before/after 内容不会返回。']];
    }
}
