<?php
namespace app\support;

/** Read-only issue catalogue projection for the admin dashboard. */
final class AdminIssueOverview
{
    public function __construct(private JsonStore $store) {}

    public function read(): array
    {
        $state = $this->store->read();
        $catalog = IssueCatalog::validate($state['issueCatalog'] ?? IssueCatalog::seed(),true);
        $orders = $state['orders'] ?? [];
        foreach (($state['accountBusiness'] ?? []) as $business) foreach (($business['orders'] ?? []) as $order) $orders[] = $order;
        $markets = [];
        foreach (IssueCatalog::MARKETS as $code) {
            $market = IssueCatalog::market($state,$code); $counts = ['OPEN'=>0,'CLOSED'=>0,'SETTLED'=>0];
            foreach ($market['items'] as $item) $counts[$item['status']] = ($counts[$item['status']] ?? 0) + 1;
            $orderCount = 0; foreach ($orders as $order) if (is_array($order) && ($order['lotteryCode'] ?? '') === $code && ($order['status'] ?? '') !== 'DELETED') $orderCount++;
            $history = array_map(static fn($item) => ['issueNumber'=>$item['issueNumber'], 'status'=>$item['status'], 'current'=>$item['issueNumber']===$market['current'], 'businessDate'=>$item['businessDate'], 'openAt'=>$item['openAt']??null, 'drawAt'=>$item['drawAt'], 'winningNumbers'=>$item['winningNumbers']??[]], array_slice(array_reverse($market['items']), 0, 20));
            $markets[] = ['code'=>$code,'name'=>$market['name'],'current'=>$market['current'],'drawTime'=>$market['drawTime'],'counts'=>$counts,'orderCount'=>$orderCount,'items'=>$history];
        }
        return ['source'=>$catalog['source'], 'settings'=>$state['issueSettings'] ?? [], 'markets'=>$markets,
            'readOnly'=>true, 'notes'=>['开奖结果目录来自本地导入状态；本页不提供开奖写入、结算或删除任务。', '开奖源、任务执行和结算结果未在本地快照中推断。'], 'checkedAt'=>date(DATE_ATOM)];
    }
}
