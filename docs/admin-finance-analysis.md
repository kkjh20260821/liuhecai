# 平台后台与财务：静态页面及交互补充

补查日期：2026-11-24。使用已保存、已校验哈希的发布资源，未重新联网请求业务接口。本文所有内部功能结论均为**静态依据**；实际登录验证仍只有证据 56 的“该账号没有管理后台权限”。不把组件代码、文案或请求构造当作后端执行成功。

2026-11-26 运行复核：在保持现有业务会话的情况下只读导航到 `/dfh-control-75d3957c717019e/login`，页面立即回到业务首页 `/`，未出现管理员登录表单，也未提交任何后台凭据或写请求。这与证据 56 一致，不能把业务账号会话当作后台权限主体。

入口与运行时范围见 [功能清单](/D:/liuhecai/docs/site-inventory.md)。结构化摘录见 [后台静态契约证据](/D:/liuhecai/docs/evidence/admin-contracts-static.json)，包含源文件 SHA-256、组件位置、菜单定义、筛选及请求函数。偏移为从 0 开始的 JavaScript UTF-16 code unit，结束位置不包含在片段内；不是 UTF-8 字节偏移。

## 1. 后台页面结构

`AdminDashboardView-DsqiYWN1.js` 的主组件从偏移 379653 开始。导航先定义 18 项，再插入“公告管理”，共 **19 个菜单模块**。它们通过当前标签状态切换，不能计作 19 条额外 URL 路由。`SUPER_ADMIN` 可通过客户端超级管理员条件；普通管理员按权限或模块条件过滤，服务端实际授权仍待验证。

| key | 菜单 | 客户端显示条件 | 静态内容边界 |
|---|---|---|---|
| `overview` | 数据总览 | `ADMIN_OVERVIEW` | 会员分类指标、最近上分/下分等汇总；按允许范围读取 |
| `data-center` | 数据中心 | `ADMIN_DATA_CENTER` | 管理范围业务数据；复用数据中心与账户/业务员筛选 |
| `order-statistics` | 订单统计 | 仅超级管理员 | 运行监控、每日统计、当期解析质量、历史来源与原单追踪 |
| `members` | 会员管理 | `ADMIN_MEMBERS` | 会员列表、层级图、详情抽屉、状态/密码/期限/套餐/权益、钱包上下分 |
| `announcements` | 公告管理 | 仅超级管理员 | 公告编辑、接收范围、发布/撤回、阅读回执；此项由 `splice` 插入 |
| `feedback` | 意见反馈 | 已进入后台的管理员 | 复用管理反馈工作台；菜单权限字段为空，不等于匿名公开 |
| `invites` | 邀请代理 | `ADMIN_INVITES` | 自动生成账号、邀请、备注及操作记录 |
| `plans` | 套餐管理 | `ADMIN_PLANS` | 套餐价格和权益配置 |
| `payments` | 资金汇总 | `ADMIN_PAYMENTS` | 多条件筛选、分页、排序，上分/下分/净额汇总 |
| `issues` | 开奖管理 | `ADMIN_ISSUES` | 港澳期号、自动/手动模式、开奖源、账户开盘、结算/撤销/删除任务 |
| `wechat-config` | 微信配置 | 仅超级管理员 | 会话绑定、解绑、撤回关键词、运行/连接/图片/客户端诊断 |
| `security-config` | 安全配置 | 仅超级管理员 | 接口频率规则；保存草稿、发布、历史回退；观察/拦截/停用 |
| `data-management` | 数据管理 | 仅超级管理员 | **运行资源监控**：CPU、内存、JVM、连接池、请求、历史采样和诊断；不是批量删除数据页 |
| `parser-rules` | 规则配置 | 仅超级管理员 | 规则/号码字典、试算、金标检查、发布和版本回滚 |
| `regression-cases` | 回归案例 | 仅超级管理员 | 案例与解析过程、审核/修复/回收站等流程 |
| `zodiac` | 生肖配置 | 仅超级管理员 | 年度生肖和号码配置 |
| `roles` | 角色管理 | 仅超级管理员 | 管理员、权限、密码、域名绑定/验证/解除 |
| `system-config` | 系统配置 | 仅超级管理员 | 当前分支只呈现 **“自动清理已停用”** 说明，没有清理规则编辑表单 |
| `audit` | 操作审计 | `ADMIN_AUDIT` | 按日期、操作类型、关键词分页检索服务端审计 |

当前“系统配置”渲染分支在偏移 436090 附近，文案为“订单、微信工作台记录及历史统计暂不自动删除。清理规则将在后续由管理员统一配置。”审计枚举仍保留 `ORDER_CLEANUP_SETTING_CHANGED` 和 `ORDER_DATA_CLEANED`，**旧事件名不能证明当前界面仍可配置自动清理**。这不影响“开奖管理”中独立存在的期次删除任务，两者不能合并描述。

组件定义位置可用于继续精确检查，例如 `AdminDataManagementView` 60638、`AdminOrderMonitoringView` 141337、`AdminIssueView` 192846、`AdminParserRulesView` 246995、`AdminRegressionCasesView` 301065、`AdminWechatConfigView` 348693、`AdminSecurityConfigView` 362366。位置证明代码存在，不证明当前用户可进入。

## 2. 财务模式与授权码流程

财务入口复用 `AdminDashboardView`，有两种独立状态：

| 状态 | 登录/读取方式 | 可见模块与操作边界 |
|---|---|---|
| 管理员进入自己的财务工作台 | `/api/admin/auth/login`，后台管理员会话 | 既有权限允许的数据总览、会员管理、资金汇总，加“临时查账授权”；资金汇总改名“充值汇总”。不能把整个财务入口一概称为只读 |
| 管理员切换到被授予的账本 | 管理接口附 `accountingGrantId` | 按授权的 `OVERVIEW` / `MEMBERS` / `PAYMENTS` 范围过滤，客户端进入只读模式 |
| 授权码访客 | `/api/accounting-access/public/login`，独立会话查询 | 仅授权允许的三个模块，不显示授权管理；只读，不提供会员修改或充值操作 |

主组件只读表达式为 `accountingGuestMode || (accountingMode && activeGrant !== null)`。菜单过滤和只读页面提示分别见结构化证据中的 `pn`、`b`；数据加载见 `kn`，范围切换清空旧数据见 `Br`。写接口是否在服务端拒绝只读身份尚未实测。

授权码登录默认是财务入口的首选标签。输入会转为大写，过滤为 `[A-Z0-9-]`，截断为 19 个字符；输入框本身的 `maxlength=32` 不代表实际允许 32 字符。提交 `{accessCode}`，成功后进入财务 `/view` 页面。不能根据占位符推断服务端的全部码格式、熵或生成规则。

授权管理组件 `AccountingAccessView` 从偏移 368572 开始：

1. 读取 `availableAdmins / outgoing / incoming` 授权摘要。
2. 选择 `OVERVIEW / MEMBERS / PAYMENTS`，至少一项；选择生效和截止时间。默认结束时间是初始化时间后 24 小时；快捷项为 1 天、7 天、1 个月、1 年。
3. 校验截止晚于开始且晚于当前时间，提交 `{scopes, startsAt, expiresAt}`，时间转为 ISO 字符串。
4. 返回 `summary` 和 `accessCode`；页面提供复制。没有从代码证明是否允许再次取得明文码。
5. 撤销前确认，成功后刷新摘要。客户端区分生效中、待生效、已撤销、已到期；界面声称撤销会立即终止访问，服务端及现有会话的失效时效仍需验证。

## 3. 财务请求与字段

以下是发布前端的请求构造，不是已成功调用的接口清单。GET 指客户端包装器没有指定其他 method 时的读取行为。

| 请求 | 输入或返回使用 |
|---|---|
| `GET /api/admin/accounting-access` | 授权摘要 |
| `POST /api/admin/accounting-access` | `{scopes, startsAt, expiresAt}`；使用返回的 `summary, accessCode` |
| `DELETE /api/admin/accounting-access/{id}` | 撤销指定授权，更新摘要 |
| `POST /api/accounting-access/public/login` | `{accessCode}` |
| `GET /api/accounting-access/public/session` | 所属账本名称、允许 scopes、期限等当前会话资料 |
| `POST /api/accounting-access/public/logout` | 退出访客会话 |
| `GET /api/accounting-access/public/dashboard` | 授权范围内概览 |
| `GET /api/accounting-access/public/members?keyword=…` | 会员搜索；另附时间戳查询项 |
| `GET /api/accounting-access/public/relations` | 层级关系 |
| `GET /api/accounting-access/public/plans` | 展示套餐资料 |
| `GET /api/accounting-access/public/payments?…` | 财务筛选与分页 |
| `GET /api/admin/{dashboard,members,relations,payments}` | 管理会话读取；切换账本时附 `accountingGrantId` |

请求包装器见 `index-DjsMS4mC.js` 偏移 43056–45605 的对应函数，完整摘录已入 JSON。财务公开会话读取与管理员会话不是同一 URL 前缀；“public”是授权码登录入口命名，不表示所有账本无需认证即可读取。

资金列表筛选由主组件 `Hn`（389512）构造：`startDate, endDate, keyword, orderNo, memberKeyword, parentKeyword, payerKeyword, planCode, status, channel, transactionType, minAmount, maxAmount, sortBy, sortDirection`；`Un`（389943）再补 `page, pageSize`。提交前检查日期和金额的上下界。服务端返回使用 `items,total,page,grossAmount,debitAmount,netAmount`，不能用当前分页行相加代替全部筛选结果汇总。

文案映射明确出现 `RECHARGE/DEBIT`、`POSTED/PENDING/FAILED/REFUNDED`，渠道映射有 `REWARD_WALLET/MANUAL/WECHAT/ALIPAY/BANK`。这些标签不能证明存在可用的微信或支付宝在线支付接入。

会员钱包操作独立调用：

- `POST /api/admin/members/{id}/wallet/recharge`，`{amount,remark}`。
- `POST /api/admin/members/{id}/wallet/debit`，`{amount,remark}`。
- 套餐调整另为 `PUT /api/admin/members/{id}/membership`，`{planCode,reason}`。

金额精度、幂等要求、事务边界、余额和账本最终结果仍需非空样例，不能只凭按钮成功文案补出服务端规则。

## 4. 对重建与验收的影响

- 自动清理当前是停用说明页，应纳入界面清单；不得因旧审计事件或预留配置表而实现成已上线的清理设置页面。
- “数据管理”包含 5 秒实时采样、历史时段、诊断快照和当前排查现场。当前现场不能冒充历史时刻的日志；不可用指标应保留不可用状态。连续告警阈值保存在当前浏览器，只在页面打开并持续采样时评估，不等于后台告警服务。
- 原发布组件含 JVM 堆、GC 等指标，而目标后端指定 PHP webman。JVM 专属指标的等价方案仍需确认；不得编造固定 JVM 数据，也不能以 UI 文案直接断言原服务端框架。
- 授权码模型需要开始时间、截止时间、撤销时间、所属账本、scope 与独立访客会话；每次读取都需校验范围和时效，禁止从访客会话获得写权限。
- 授权范围、管理员权限和业务账户组织范围是不同维度；仅复制前端菜单过滤不足以实现完整权限。
- 内部页面的真实排版、非空状态、异步任务最终结果及不同角色操作仍需有权限登录后验证。本文不解除编码前的清单确认，也不把这些模块移出完整交付范围。

## 5. 离线复核

```powershell
Set-Location D:\liuhecai
node tools/research/admin_contracts.cjs
python tools/research/audit_inventory.py
```

首条命令只解析已保存的三个 JS 文件，不执行其中代码，不登录或提交业务请求。使用本机现有 REA 安装所带的 `@babel/parser`，异机需提供同名依赖。生成 19 项导航定义、44 个组件定义位置、22 个选定函数/表达式和 76 处请求包装函数摘录；后两项不是独立接口或成功调用计数。第二条命令只做文件完整性与文档链接复核，不是业务测试。

证据审计允许历史文本快照没有配套图片，或图片没有保存无障碍文本，并在 `warnings` 中列出；不会伪造缺失截图，也不把这类证据缺口当作视觉验收通过。
