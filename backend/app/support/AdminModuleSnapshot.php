<?php
namespace app\support;

/**
 * Read-only, evidence-bound projections for admin modules whose source site
 * contract is known but whose live admin identity is unavailable locally.
 * The projection deliberately reports unknowns instead of fabricating health,
 * parser, settlement, or remote-client results.
 */
final class AdminModuleSnapshot
{
    private const MODULES = ['data-center','wechat-config','security-config','parser-rules','regression-cases','zodiac','roles'];
    public function __construct(private JsonStore $store) {}

    private static function row(string $key, string $label, mixed $value, string $note = ''): array
    { return ['key' => $key, 'label' => $label, 'value' => $value, 'note' => $note]; }

    public function read(string $module): array
    {
        if (!in_array($module, self::MODULES, true)) throw new \InvalidArgumentException('后台模块无效');
        $state = $this->store->read();
        $accounts = AccountDirectory::all($state);
        $primaryId = AccountDirectory::primary($state)['id'];
        $ordersByOwner = [$primaryId => []];
        foreach ($state['orders'] ?? [] as $order) if (is_array($order) && ($order['status'] ?? '') !== 'DELETED') $ordersByOwner[$primaryId][] = $order;
        foreach ($state['accountBusiness'] ?? [] as $owner => $bucket) foreach (($bucket['orders'] ?? []) as $order) {
            if (is_array($order) && ($order['status'] ?? '') !== 'DELETED') $ordersByOwner[(string)$owner][] = $order;
        }
        $orders = []; foreach ($ordersByOwner as $ownerOrders) foreach ($ownerOrders as $order) $orders[] = $order;
        $title = match ($module) {
            'data-center' => '数据中心', 'wechat-config' => '微信配置', 'security-config' => '安全配置',
            'parser-rules' => '规则配置', 'regression-cases' => '回归案例', 'zodiac' => '生肖配置', 'roles' => '角色管理',
        };
        $summary = []; $rows = []; $notes = [];
        if ($module === 'data-center') {
            $summary = [
                self::row('visibleAccounts', '可查看代理', count($accounts), '本地账号目录投影'),
                self::row('orderCount', '已保存订单', count($orders), '未删除订单；不包含未持久化消息'),
                self::row('scope', '数据范围', isset($state['_adminScope'])?'所属管理员组织':'全平台（本地演示）', isset($state['_adminScope'])?'按当前组织关系过滤':'本地身份目录范围'),
                self::row('settlement', '结算结果', '未知', '不由缺失字段推算'),
            ];
            foreach ($accounts as $account) {
                $count = count($ordersByOwner[$account['id']] ?? []);
                $rows[] = ['id' => $account['id'], 'name' => $account['displayName'] ?? $account['login'], 'login' => $account['login'], 'status' => $account['status'] ?? 'ACTIVE', 'orderCount' => $count, 'scope' => 'LOCAL_ACCOUNT'];
            }
            $notes = ['按账号隔离的经营数据概览；可查看代理列表来自本地身份目录。', '盈亏、补货、实时刷新和层级授权结果未取得源后台服务端证据。'];
        } elseif ($module === 'wechat-config') {
            $summary = [
                self::row('pairingSessions', '配对会话', count($state['pairingSessions'] ?? []), '本地配对状态'),
                self::row('clientDevices', '客户端设备', count($state['clientDevices'] ?? []), '本地设备记录'),
                self::row('automation', '自动接收', '未接入', '桌面微信桥不在 PHP webman 内运行'),
                self::row('diagnostics', '连接诊断', '未知', '未采集远端客户端运行指标'),
            ];
            $rows = array_map(static fn(array $row): array => ['id' => $row['id'] ?? 'device', 'name' => $row['name'] ?? $row['label'] ?? '未命名设备', 'status' => $row['status'] ?? 'UNKNOWN', 'lastSeen' => $row['lastSeenAt'] ?? $row['lastActive'] ?? null], array_values(array_filter($state['clientDevices'] ?? [], 'is_array')));
            $notes = ['仅显示本地配对和设备快照，不提供解绑、客户端启动或消息读取写操作。', '真实微信客户端、OCR、图片诊断和撤回关键词规则仍需配套客户端与有效后台身份。'];
        } elseif ($module === 'security-config') {
            $summary = [self::row('rateLimit', '接口频率策略', '未采集', '不从前端文案推断阈值'), self::row('drafts', '策略草稿', '未知', '未接入配置存储'), self::row('history', '版本回退', '未开放', '只读快照')];
            $notes = ['安全配置页保留为只读能力说明，避免把静态客户端配置冒充为可编辑服务端规则。', '如需启用发布、观察或拦截策略，必须先取得真实管理员权限和服务端契约。'];
        } elseif ($module === 'parser-rules') {
            $config=ParserRuleConfig::get($state);$rules=$config['draft']['rules'];
            $summary = [self::row('ruleCount', '草稿规则数', count($rules), '本地版本配置'), self::row('parser', '解析器', ParserRuleRuntime::VERSION, '仅运行已支持的规则子集'), self::row('publishedVersion', '发布版本', $config['published']['versionNo'], '发布代次 '.$config['generation'])];
            foreach ($rules as $rule) $rows[] = ['id'=>$rule['id'],'name'=>$rule['name'],'enabled'=>$rule['enabled'],'status'=>'DRAFT'];
            $notes = ['只读摘要；编辑、试算、金标和发布请使用规则配置工作台。', '本地发布流程不代表已验证源后台的全部规则语义。'];
        } elseif ($module === 'regression-cases') {
            $cases = $state['regressionState']['cases'] ?? [];
            $active = array_values(array_filter($cases, fn($case) => $case['deletedAt'] === null));
            $summary = [self::row('caseCount', '活动案例', count($active), '已保存的回归案例'), self::row('gold', '案例金标', count(array_filter($active, fn($case) => $case['gold'])), '人工详细预期，允许保留失败案例'), self::row('recycleBin', '回收站', count($cases) - count($active), '软删除，原文与历史保留')];
            foreach ($active as $case) $rows[] = ['id' => $case['id'], 'name' => $case['category'] ?: '回归案例', 'status' => $case['auditState']];
            $notes = ['只读摘要；审核、试算、导入与回归请使用回归案例工作台。', '人工审核状态不等于回归通过；完整运行证据和当前版本状态在工作台展示。'];
        } elseif ($module === 'zodiac') {
            $configured = ZodiacConfig::read($state,(int)date('Y'));
            $summary = [self::row('config', '年度配置', $configured['persisted'] ? '已保存' : '年度默认', '本地统一年度映射'), self::row('source', '生肖年', $configured['yearZodiac'], '配置版本 '.$configured['revision']), self::row('editable', '修改入口', '生肖配置页面', '超级管理员可保存')];
            foreach ($configured['groups'] as $group) $rows[] = ['id'=>(string)$group['groupNo'],'name'=>$group['zodiac'],'status'=>implode('、',array_map(fn($n)=>str_pad((string)$n,2,'0',STR_PAD_LEFT),$group['numbers']))];
            $notes = ['这是年度映射的只读快照，修改请使用生肖配置页面。', '新解析与未结算展示使用有效配置；已录单据和已结算结果保留历史。'];
        } else {
            $admins = $state['adminCredentials'] ?? [];
            $summary = [self::row('administrators', '管理员身份', count($admins), '持久化身份目录'), self::row('roles', '角色目录', 'SUPER_ADMIN / ADMIN', '权限由角色管理配置'), self::row('domains', '域名绑定', count($state['adminDomains'] ?? []), '保存后须通过完整链路验证')];
            foreach ($admins as $credential) $rows[] = ['id'=>$credential['id'],'name'=>$credential['displayName']??$credential['login'],'status'=>$credential['status']??'ENABLED','role'=>implode(',',$credential['roles'])];
            $notes = ['本快照只读；新增、权限、改密和域名配置请使用角色管理页面。', '本地角色与HTTPS流程已实现；源后台组织与域名验证规则仍缺运行证据。'];
        }
        return ['module' => $module, 'title' => $title, 'readOnly' => true, 'generatedAt' => date(DATE_ATOM), 'summary' => $summary, 'rows' => $rows, 'notes' => $notes];
    }
}
