<?php
namespace app\support;

/** Account-scoped change stamp for the refreshed sales workbench. Read-only. */
final class WorkbenchReadSnapshot
{
    public function __construct(private JsonStore $store) {}

    public function orders(array $query, string $ownerId): array
    {
        if (array_diff(array_keys($query), ['lotteryCode', 'issueNumber', 'salespersonId'])) {
            throw new \InvalidArgumentException('工作台刷新范围参数无效');
        }
        $market = $query['lotteryCode'] ?? null;
        if (!is_string($market) || !in_array($market, ['MACAU', 'HONGKONG', 'HONG_KONG'], true)) {
            throw new \InvalidArgumentException('彩种参数无效');
        }
        if ($market === 'HONG_KONG') $market = 'HONGKONG';
        $issueNumber = $query['issueNumber'] ?? null;
        if (!is_string($issueNumber) || !preg_match('/^\d{7}$/D', $issueNumber)) {
            throw new \InvalidArgumentException('期号参数无效');
        }
        $salespersonId = $query['salespersonId'] ?? null;
        if ($salespersonId !== null && !is_string($salespersonId) && !is_int($salespersonId)) {
            throw new \InvalidArgumentException('业务员参数无效');
        }
        $salespersonId = $salespersonId === null || trim((string)$salespersonId) === '' ? '' : (string)$salespersonId;
        $state = $this->store->read();
        $current = IssueCatalog::current($state, $market);
        if ($current['issueNumber'] !== $issueNumber) throw new QuickParseException('当前期已变化，请刷新工作台','ISSUE_CHANGED',409);

        $people = $state['salespersons'] ?? [];
        if ($salespersonId !== '' && !array_filter($people, static fn($person) => is_array($person)
            && (string)($person['id'] ?? '') === $salespersonId && ($person['status'] ?? 'ACTIVE') !== 'DELETED')) {
            throw new QuickParseException('业务员不存在','SALESPERSON_NOT_FOUND',404);
        }
        $page = OrderQuery::page(OrderLedger::visible($state, $ownerId), [
            'lotteryCode' => $market, 'issueNumber' => $issueNumber,
            'salespersonId' => $salespersonId, 'allSalespeople' => 'true', 'page' => '1', 'pageSize' => '50',
        ], $market, $issueNumber,OrderViewPolicy::limit($state,$ownerId));

        $profileRows = [];
        foreach ($people as $person) {
            if (!is_array($person) || ($person['status'] ?? 'ACTIVE') === 'DELETED') continue;
            if ($salespersonId !== '' && (string)($person['id'] ?? '') !== $salespersonId) continue;
            $profileRows[] = ['id' => (string)($person['id'] ?? ''), 'version' => $person['version'] ?? null,
                'updatedAt' => $person['updatedAt'] ?? null, 'playConfigs' => $person['playConfigs'] ?? null,
                'shareRate' => $person['shareRate'] ?? null, 'rebateEnabled' => $person['rebateEnabled'] ?? null];
        }
        $parserIdentity = ParserRuleConfig::identity($state);
        $zodiac = ZodiacConfig::forIssue($state, $issueNumber);
        $rule = ['source' => 'local workbench configuration', 'revision' => ParserRuleConfig::digest([$profileRows, $parserIdentity, $zodiac])];
        $viewLimit=OrderViewPolicy::limit($state,$ownerId);
        $access = ['scope' => 'LOCAL_ACCOUNT', 'ownerId' => $ownerId, 'lotteryCode' => $market,
            'issueNumber' => $issueNumber, 'salespersonId' => $salespersonId === '' ? null : $salespersonId,
            'viewLimit' => $viewLimit,
            'displayScope' => [
                'macauIssue' => IssueCatalog::market($state,'MACAU')['current'],
                'hongKongIssue' => IssueCatalog::market($state,'HONGKONG')['current'],
            ],
            'revision' => ParserRuleConfig::digest([$ownerId, $market, $issueNumber, $salespersonId, $zodiac, $viewLimit,$current['status'],$current['openAt']??null,$current['drawAt']])];
        $revision = ParserRuleConfig::digest([$page['viewRevision'], $rule, $access]);
        return ['revision' => $revision, 'access' => $access, 'rule' => $rule,
            'scope' => ['source' => 'local app_state', 'readOnly' => true, 'ownerAccountId' => $ownerId],
            'notes' => ['该刷新签名用于检测本地账户、当前期次、玩法配置或订单快照变化；不代表源站权限限额或远程服务状态。']];
    }
}
