# 钱包套餐购买闭环：后端设计

2026-11-25。本文为只读设计，不包含生产实现、迁移执行或服务启动。已检查当前 MembershipCatalog、AdminPlanService、MembershipQuoteService、BillingService、NormalizedBillingRepository、MySqlStore、账号/认证/业务权限/分区服务及001–015 SQL。源新观察由主代理提供：专业版1888同档从原到期加31天；企业版2888升级立即生效、从报价时间加31天，余值279.34、实付2608.66、返利0；余额不足不可付款。非零返利的最终到账对象、已购版本变化及多期余值仍无最终提交实证。

## 1. 选择与交付含义

采用**一个目录、一个报价服务、一个独立购买事务**：现有 `/invites/plans`、`renewal-options`、`renewal-quote` 保持只读，使用同一 MembershipCatalog 与定价引擎；可以按真实运行能力返回 `paymentAvailable=true`。新增 POST 锁价意图，然后通过 `/invites/{self或直属ID}/renew` 提交 quoteId 和幂等键。不另建可支付目录或平行报价产品，不使用默认关闭的演示开关代替完成购买。

新购买是本系统真实持久的账户钱包操作，`origin=LOCAL_WALLET_PURCHASE`、`simulated=false`、`paymentMethod=ACCOUNT_WALLET`、`externalPayment=false`。它会真实减少本地可用余额、产生账本与订阅、绑定不可变套餐并影响授权。不会把这些事实写成银行/支付渠道收款成功。旧 `BillingService.purchase` 及其 `LOCAL_BILLING_DEMO` 记录、旧财务memberId路由保持独立含义；不调用它来完成新购买。

复用真实账号 `accountId` 的规范钱包，不复制一个同余额钱包，也不把 `members[]` 财务样本映射过来。现存账户钱包资金的历史来源必须保留；来自 `DEMO_CREDIT` 的余额不能在UI或审计中改称外部充值。建议允许它作为明确标来源的本地余额消费，新购买仍是真实本地操作；是否要求部署前明确确认该期初余额见第12节，不自动增加/清零/重标来源。

MySQL以当前 `MySqlStore::update` 的根事务为一致性边界，增量同步本次受影响SQL行，禁止全量mirror作为购买提交方式。JSON可承载同结构的开发流程与测试；当前JsonStore原地覆盖文件不具备崩溃提交保证，因此可靠持久交付须在MySQL验证与部署，不将普通文件锁说成崩溃安全。该条件是存储能力前提，不是新增业务演示开关。

## 2. 当前代码必须解决的断点

| 当前证据 | 对新流程的影响 |
|---|---|
| `MembershipQuoteService` 已同一根快照读取目录/身份/钱包；只读报价返回现目录价、余期估价、返利与固定时刻 | 可以保留此入口，抽出纯计算器供锁价事务使用，不在GET创建交易或回执 |
| `MembershipCatalog` 存当前完整目录与完整历史；普通计划有revision；本地历史中paymentAvailable固定false | 历史目录快照仍是事实，不能重写；API运行能力由服务另行叠加，不靠改历史字段启用付款 |
| `BillingService.purchase` 来自环境套餐，更新planName/期限而非完整planCode/权限绑定；返利给parent；幂等只绑定planCode | 不可作为新提交逻辑。旧历史可继续读取，但不能按名称推断新绑定 |
| `NormalizedBillingRepository.mirror` 每次更新所有钱包balance/version；未知eventType除两种已知debit外默认按credit | 新事件必须显式分流/严格类型映射，不能让未来旧demo交易或重建把新消费误回填为入账 |
| SQL `plans` 是旧订阅生成的历史表，benefits为空；`account_profiles`无plan版本绑定 | 新增独立购买计划快照/绑定表，保留旧plan_id/FK，不覆盖已有行 |
| Auth每次从身份回读权限，但不读套餐；AccountStore/worker只检查ACTIVE/期限 | 新绑定必须进入真实授权解析，不能仅改卡片文字 |
| `AdminMemberService` 延期直接改identity.expiresAt；Billing demo购买也能改期限 | 绑定后必须统一有效期来源，避免一处延长而resolver仍认为过期；旧demo购买不能覆盖新绑定 |
| 订阅历史目前按旧订阅与SUBSCRIPTION_PURCHASE配对，并全部标simulated | 新历史需消费真实purchase记录，不能套用旧“找一条相同金额事件就SUCCESS”的启发式 |
| `OrderExportService.membership` 将导出额度别名为rankingLimit；实际查看未限额 | 拆开会员权益摘要与export quota；不能用导出额度兑现新购买的查看条数 |

## 3. 唯一状态与数据结构

根状态继续是所有运行写入的事务权威；MySQL正规表在同事务增量投影，不引入一套只改SQL、另一套只改app_state的竞争余额。

建议新增：

| 状态集合 | 主要字段及不变量 |
|---|---|
| `membershipPlanSnapshots` | snapshotId/contentHash、catalogVersion、planCode、planRevision、完整7字段、sourceMode/observedAt；创建后不可修改。引用目标以及必要的旧已购段版本，不按名称join |
| `membershipPurchaseIntents` | quoteId、payerId、beneficiaryId、planSnapshotId、完整定价结果/规则版本、quotedAt/validUntil、预期会员状态指纹、目录版本、返利比例快照、一次性consumedPurchaseId；无钱包预扣 |
| `membershipPurchases` | purchaseId、quoteId、payer/beneficiary、SUBSCRIBE/RENEWAL/UPGRADE、金额、before/after会员revision、ledgerTransactionId可空、committedAt、不可变response、安全origin；以已提交记录为成功依据 |
| `membershipPurchaseReceipts` | payer+requestId摘要唯一、请求指纹、purchaseId、原response；不会删除已完成回执来允许同key重做 |
| `membershipGrants` | grantId、purchaseId、planSnapshotId、原始覆盖区间、creditableValueCents、来源；套餐快照和原始承诺不可变 |
| `membershipCoverageEvents` | 激活/续段/升级替代/管理员免费延期等追加事件；引用grant、effectiveAt、新覆盖边界、原因/actor/revision，不重写旧购买事实 |
| `accountMemberships` | membershipRevision、activeMembershipBindingId、关联成本段/事件索引；resolver立即折叠当前绑定权益。不存在未来权限预约；成本段仅财务估值。可缓存投影，但不得以缓存替代真值 |
| `walletTransactions`及新`walletLedger`条目 | 同一次交易的有符号双边分录与按用户可见事件；新origin明确；walletBalances仍为该真实账号钱包余额。旧记录原样保留 |
| `membershipPurchaseAudit` | actor/payer/target、quote/purchase/ref、金额、状态指纹、失败原因（若单独写失败日志不得影响交易原子性）；无密码/token |

不要为已购方案仅保存 `planCode + 当前revision` 然后回读后台最新值。snapshot含原名称、周期、权限和rankingLimit；后台改价改权限只能影响新报价与新段。

旧未绑定账号处理：保留原资料，不按planName/金额/最后一张订阅猜测。已知planCode且有效期最多一当前周期的legacy PAID可按明确 `LEGACY_CURRENT_CATALOG_ESTIMATE` 规则报价/抵扣；这是本地承担的服务优惠，不伪造历史成交。未知code、损坏时间/比例/多期余值继续明确拒绝。到期legacy PAID若当前code不可识别，仍应要求明确修复/迁移，不在错误路径自动重置为新用户。DEMO/TRIAL合法新购无旧信用抵扣。

## 4. 同一报价政策与锁价协议

### 4.1 保留只读GET

现有GET仍一次读取根快照、零写入。其输出增加 `paymentMethod=ACCOUNT_WALLET`、`externalPayment=false`、`intentRequired=true`、`membershipRevision`、`valuationBasis`、`walletPurchaseUnavailableReason` 等能力信息。具备真实实现与存储前提的合法账号可以paymentAvailable=true；不能把目录的参考来源等同不能操作本地钱包。

一套 `MembershipPriceCalculator` 接收当前快照上下文与时钟；GET、POST意图均调用它。定价策略按资料来源分支，而不是两套可见目录：legacy估价保留现规则；有不可变绑定的账号使用真实已购段价值。所有响应显示当前实际policyId/valuationBasis，不能展示一个价格再按另一策略扣款。

### 4.2 创建意图

建议本地增强路径 `POST /api/invites/{target}/renewal-intents`。输入仅 planCode、expectedCatalogVersion/planRevision、预期membershipRevision及requestId。payer只能由当前业务会话推导，target=self或当前直属。金额、返利、有效期、权限不接受客户端提供。

根事务中验证会话与关系、目录/绑定，取单一 `quotedAt`，计算并持久化所有条款，默认validUntil=quotedAt+120秒；若有效同档将跨越旧会员到期边界，deadline取该边界与120秒较早者，避免意图期内改变续费分类。创建意图只写意图/快照及创建幂等记录，不扣款、不锁余额、不改变身份。

GET报价是即时预览，POST意图会因时间流逝产生少量新余值。**前端必须将POST返回的最终锁定金额/到期显示给用户后再确认commit**；不能用旧GET画面默默提交不同金额。无需新增另一套目录。相同意图创建key返回原意图，过期后要新key，不能悄悄延长原价格保证。

### 4.3 提交

使用源路径形状 `POST /api/invites/{target}/renew`，本地请求 `{quoteId, requestId}`，Idempotency-Key可同传。若保留planCode兼容输入，它必须与intent完全一致，不允许只凭planCode触发无锁价购买。响应包括purchaseId、状态、payer/beneficiary、grossDebit/reward/netDebit、真实当前余额、planSnapshot、membershipRevision、当前binding、effectiveAt/expiresAt、replayed。

建议 `GET /api/account/membership-purchases/{id}`（本人付款回执）及按requestId的状态查询用于网络结果未知时恢复；目标账号可读取自己的权益授予摘要，不因此取得付款人的余额或完整财务历史。不要复用 `/invites/{id}/orders`，现有该接口是投注原单30日统计，不是订阅历史。

## 5. 提交事务精确顺序

```text
BEGIN / lock app_state(id=1)
  resolve current authenticated business session from this exact state
  read payer-scoped request receipt; same fingerprint → return original success
  load quote; verify owner/target; if already consumed → bind this new request to same purchase
  verify unexpired, current permission/direct relation, ACTIVE target, current catalog version
  verify membership fingerprint/revision, pricing inputs/rates, current selected plan active
  verify wallet snapshot and SQL projection agree; lock touched wallets by stable ID
  assert gross balance >= paymentAmount (cashback cannot fund its own debit)
  append purchase + immutable plan/grant + coverage transitions
  append balanced wallet transaction/events; update touched balances/revisions
  update target membership revision / compatibility profile
  mark quote consumed; append request receipt and audit
  apply incremental SQL delta for these identities, quotes, grants, wallet and receipt rows
  update app_state
COMMIT
```

每一处异常整笔回滚，无“先扣款后续期”或后台补偿才生效的正常路径。没有外部支付回调，不需要PENDING_PROVIDER伪状态。若进程在COMMIT后、HTTP响应前退出，重试只返回已提交回执。

关键检查：

- 服务必须在锁内重新验证session token对应的accountId/status/login/auth version，而非只接收控制器在锁外得出的owner。为AuthService增加纯 `resolveSnapshot(state, token, now)`；不要在已有事务中调用会读写store的session()形成嵌套事务。
- 幂等指纹绑定操作、payer、target和quoteId；不能只绑定planCode。当前合法payer可回读自己的既成交易，即使目录下架/报价TTL过了/下级关系后来改变；回执只含当时授权范围内的历史交易信息。新交易仍重新校验当前关系。
- 同quote换两个requestId不能买两次：quoteId唯一关联purchase。返回原purchase，并建立新request receipt或明确QUOTE_ALREADY_COMMITTED携带该本人交易；推荐原purchase重放。一个新requestId之后换quote仍409。
- 不同quote对同一目标竞争：membershipRevision先成功者推进，后者409，不自动连续续费。付款人同时为两个目标购买：全局锁与余额校验使超支失败；余额变化但仍足够不要求重报价，因为价格不依余额。
- 定价fingerprint需覆盖返利比例、父子关系、目标会员链、当前段、目录版本；个人改名/lastActiveAt不必作会员并发版本。未来引入membershipRevision前可额外使用现revision，宁可重报价而不漏并发。
- 持久回执重放先于目录/期限检查，但必须晚于当前会话身份校验。非法token不能借猜requestId读回执。
- SQL死锁/连接不明时不要在未确认结果情况下新建quote/key；统一相同key查询或重试。事务回调中的随机ID只在成功state中保留，不在锁外宣布成功。

## 6. 精确金额、返利与时间

### 金额

全流程整数分，前端/SQL接口使用两位字符串；禁止float累计或`number_format($cents/100)`作为大额精确转换。现目录最大99,999,999.99元，即9,999,999,999分，已高于旧BillingService金额上限1,000,000,000分；不能复用其cents上限或宽松错误转0解析器。采用共享精确Money值函数，显式检查加减/聚合溢出与合法余额上限（建议≤9,007,199,254,740,991分以兼容现前端整数检查；运算仍在PHP整数内，字符串格式不经浮点）。现存越界值不得静默截断。

比例用万分率整数0–10000（对应0–100.00%）；按HALF_UP_TO_CENT取整。余值按整数微秒比例，复用现有避免`amount * micros`溢出的长乘除方法；所有中间和累加值检查边界。

推荐新流程按确认报价的rewardAmount**返还付款人**：本人用payer rewardRate；直属代付用max(0,payerRate-targetRate)。gross扣款P必须先有足额余额，然后在同事务返R，payer最终减少P−R。这是明确本地规则，与源“净成本”展示一致，但非零最终到账对象尚未实证；不能声称源确认。旧demo给上级REBATE原样保留，不修改其历史。

正额交易至少包含四步中的非零分录：payer DEBIT P、专用会员收入钱包 CREDIT P、收入钱包 DEBIT R、payer CREDIT R。同事务总借=总贷；收入钱包从0起，不借用旧演示清算钱包凭空预置巨款。P=R时仍保留gross扣与返两种事件，期末余额相同；SQL wallet version对该逻辑交易仅推进一次，分录保存每步balance_after。不要只记net而丢失付款/返还事实。

P=0/R=0：购买、绑定、意图消费、审计和回执仍成功；不插入违反现SQL `amount>0` 约束的0金额ledger entry，也不人为动钱包version。purchase的ledger_transaction_id允许null，资金状态为NO_FUNDS_MOVEMENT，不能因没payment row就标UNKNOWN。

### 余值不增发

对新绑定的可抵扣原值使用**实际服务价值投入**，建议 `creditableValue = carriedServiceCredit + grossDebit - cashback`，不使用后台最新标价。零价/全额返还段的creditableValue为0。这样不会出现“免费/高返利获得套餐，再按完整标价升级抵扣”的重复价值；免费管理员延期也只增加时间，不凭空增加可抵扣本金。

每段记录原始creditableValue与原始周期；升级时按该段尚未使用的比例计算余值，尚未开始的财务覆盖段保留其未使用本金；这些段不代表未来功能权限。这些是不可提现服务抵扣，不直接向wallet增加现金。升级将原段余下覆盖以追加事件替代，carry一次进入新grant，不能既保留旧可用段又重复给抵扣。

legacy单期估价记为 `LEGACY_ESTIMATED_SERVICE_CREDIT`，新绑定继承这笔显式估价优惠，不回写成旧实付。新绑定多段可计算总余值；如果总余值大于目标单期价格，第一版建议明确拒绝`CREDIT_EXCEEDS_TARGET`，要求选择能承接全部余值的计划或等待，而不是丢弃差额/赠送现金。此限制及源多期规则须在UI解释；不得悄悄以min裁掉已付价值。

### 时间与分段

所有内部时间保存UTC微秒，SQL DATETIME(6)绑定完整微秒字符串；显示再转Asia/Shanghai。周期明确每天86400秒。现镜像`strtotime + date`会丢微秒、受进程时区影响，新repository不能调用其dateValue转换。接受既有无时区历史值时固定上海，不依部署环境漂移。

- 新购/过期续费/升级：锁价时得到精确承诺expiresAt=quotedAt+duration；实际授权从commit成功时生效，到承诺expiresAt结束。120秒锁价内抵扣价保证不变，平台承受这段时间差；前端显示该精确到期。原有段在commit时终止，不追溯撤销之前已执行业务。
- 有效同档续费：旧段的到期时间继续作为identity.expiresAt的基准，新购买的planSnapshot及权限在提交后立即生效；新增周期只影响expiresAt与财务成本段，不建立未来权限预约。
- 升级：commit成功立即切新权益，旧成本段余值一并按锁定条款抵扣并追加来源事件；这是财务估值变化，不是未来权益调度。
- 恰好到期/120秒截止：半开区间`start <= now < end`；边界时intent过期或重报价，不在两个价格类别间隐式切换。
- 年份不得超过9998，长年/多段聚合必须检查整数溢出；禁止坏时间默认now。

## 7. 授权实际生效与既有写者

新增 `MembershipEntitlementResolver::resolve(state, accountId, now)`；在同一快照内读取activeMembershipBindingId指向的不可变planSnapshot，立即输出effectiveFeatures、effectiveRankingLimit、identity.expiresAt、membershipRevision/source。成本coverage不参与未来权限调度。

账号原roles与ADMIN_*/BUSINESS_*保持身份授权，不允许套餐授予管理域权限。新绑定的七特性来自已购planSnapshot；如需要账号层禁用，用独立显式featureDenies，而非把旧默认三特性数组当所有未来套餐的隐藏上限。旧未绑定账号继续原有permissions兼容；第一次购买后套餐七特性生效，不修改其管理员角色。这个默认与显式账号限制冲突时，需迁移记录该限制，不用名称/缺失字段推断。

AuthService.find在校验身份后用resolver派生有效特性；AuthService.account返回生效版本。购买推进membershipRevision/entitlementVersion及资料revision，不推进密码认证version、不强制所有设备退出。现有会话下一请求即获得新特性；前端购买成功后读取auth/me及membership摘要，跨设备可通过会员revision事件/短周期刷新更新，后台真实请求不能依赖前端刷新。

真实消费位置必须接入：

- `BusinessAccess`管理模块校验与套餐特性校验分开，BOSS/SUPER模块豁免不得顺便豁免套餐特性；明确特性路由映射。
- `AccountStore.snapshot`附带本次有效权益；其业务写和QuickTaskService实际落单前重验当前期限/所需特性。HTTP提前检查只改善错误提示，不能代替锁内检查。排队后撤权/到期产生失败回执且不落订单。
- `ORDER_REVIEW/AUTO_PROCESS/SALESPERSON_VIEW/FREQUENCY_RANK/ADMIN_REPLENISHMENT`对应后端入口与查询参数实施校验；IMAGE_BET、WECHAT_AUTOMATION只能控制实际已有入口，不能以权限位声称采集/OCR引擎已实现。配对属于基础能力还是自动化特性应有明确定义。
- `AdminMemberService` DTO对新绑定展示resolver的当前计划和额度；管理员免费延期必须调用同一coverage变更服务追加零本金延长段，并推进membershipRevision；bulk原有全范围/幂等仍保留。只改identity.expiresAt会造成双重期限，必须修。
- `BillingService.purchase`对已经新绑定账号拒绝以旧演示入口覆写会员链，返回明确`MEMBERSHIP_MANAGED_BY_PURCHASES`。旧未绑定演示账户行为、回执及history不变。旧demo钱包入账/转账若仍允许触及相同钱包，必须走统一增量钱包writer及根锁，不另开余额权威。
- `AccountDirectory.expired/writable`、InvitationService额度/注册资格等读取到期的地方统一使用resolved account view；不能只在auth里修复而业务服务仍读旧期限。通过显式resolved view参数避免让AccountDirectory悄悄再读root导致跨快照。

rankingLimit必须保持独立查看权益，不映射exportLimit。完整执行需要统一`ViewScopeService`覆盖订单列表、直接详情、数据中心聚合/来源、报表、图片/表格数据读取，搜索和分页不能扩大集合；export计数另行保留。源单位/范围/选取顺序尚未知。建议先选明确本地策略`LOCAL_CURRENT_ISSUE_LATEST_N_ORDERS_V1`：按真实账号+彩种当前期，从未删除原单按(createdAt,id)稳定倒序取N，再做查询过滤/分页/聚合；详情/来源/导出数据共用同集合。删除会释放槽、新单会挤出旧单，这与永久累计额度不同，必须明确标本地且由主任务确定后再实施。未完成该策略不能把effectiveRankingLimit显示为已执行的源额度。

## 8. MySQL增量事务和新增SQL

建议增量迁移016及以后，不改已应用001–015：

| 新表 | 关键约束 |
|---|---|
| `membership_plan_snapshots` | snapshot_id PK、content_hash唯一、catalog_version/code/revision、immutable JSON字段及规范列；同code/revision内容冲突必须报错 |
| `membership_purchase_intents` | quote_id PK、payer/target FK、plan snapshot FK、terms JSON、quoted_at/valid_until、consumed_purchase_id唯一可空 |
| `membership_purchases` | purchase_id PK、quote_id唯一、payer/target FK、正交金额列price/credit/gross/reward/net、rule_id、committed_at、ledger_transaction_id可空、response；金额平衡CHECK |
| `membership_grants` | grant_id PK、purchase FK、target FK、plan snapshot FK、original starts/expires、creditable principal；不可变原值 |
| `membership_coverage_events` | event_id PK、grant/account FK、effective_at、event type、metadata、membership_revision；每账号revision事件唯一 |
| `account_membership_state` | account_id PK、membership_revision、coverage index/current projection；不得代替历史 |
| `membership_purchase_receipts` | payer_id+request_hash唯一、request_fingerprint、purchase/quote FK、response、安全时间戳 |
| 新origin元数据 | 给新wallet事件/交易附显式来源或独立映射表；旧字段默认LEGACY不修改旧值含义 |

复用SQL `wallets/ledger_transactions/ledger_entries/normalized_wallet_events`，但由新 `WalletDeltaRepository`显式写入本次交易：

1. 必须使用MySqlStore.connection()已有事务；不自建PDO或commit。先根state行锁，后所有触及wallet按稳定ID升序加锁；全写者使用同顺序。
2. `ensureAccountLink(publicId)`只用现有runtime_account_links；缺少时新增规范账号并记录明确链接，发生login唯一冲突则拒绝，**不按相同login自动拿已有SQL账号**。只投影实际触及身份/资料，不运行全accountMap。专用收入SYSTEM账号独立标识，不接受登录，不出现在真实会员目录。
3. SQL余额/版本须与根state的before预期匹配；差异返回`WALLET_STATE_DIVERGED`并整体回滚，不覆盖或自修复。对新增空钱包可有显式版本1初始化；不得把未知余额假设0。
4. 仅UPDATE本次触及wallet余额/version；插本次双边entries、用户事件及purchase相关记录。SQL唯一键作为幂等第二道约束，不用INSERT IGNORE吞掉不同内容。
5. 保持JSON新事务/事件与SQL同一event/public id。一条可见payer消费事件、一条可见payer返还事件有明确type，不按未知type猜方向。新金额解析严格错误即拒绝。
6. 目录发布只存目录，不触发账户/钱包投影。旧SQL `plans/subscriptions`保持旧历史；新业务用新snapshot/grant/purchase表。历史展示由统一读取投影合并，不改旧FK或历史price。

**必须改造后续旧写者，而不只是新purchase。** BillingService的demoCredit/transferToChild/旧purchase继续原演示政策，但由增量adapter投影它们产生的明确delta；保留原响应/回执，不重算历史。全mirror仅用于受控旧数据首次回填，按origin拒绝/跳过新交易并由新购买journal的专用迁移补齐。否则以后一次旧demo转账就会重写所有wallet版本，或在数据库重建时将新消费误当credit。

MySqlStore启动新增migration readiness检查；缺少购买表时返回明确存储未就绪，不假成功、不退回旧demo入口。已有billing_projection_state不等于新购买投影ready；建立独立投影/迁移版本标记。首次从JSON导入新购买journal必须按event origin/immutable snapshots重放到空目标投影并验证余额平衡；不能仅从walletBalances生成假历史交易。

## 9. 历史读取、状态恢复与前端

`/account/payments` 合并旧demo订阅和新purchase只读投影，旧行继续simulated=true、origin=LOCAL_BILLING_DEMO，新行明确LOCAL_WALLET_PURCHASE。SUCCESS由原子提交purchase/quote consumed/绑定与ledger关联一致性决定，不从“找到同金额事件”猜成功。zero金额的成功订单也显示。本人付款给直属的订单归payer购买历史，target显示自己的权益授予；两个视角不能混淆。

奖励页/详情/SSE需要识别新cashback事件类型，不能仅统计type=REBATE；旧数值和分类保持。`RewardStream`依赖wallet event revision，可为0价购买增加独立membership revision事件，否则钱包没变时客户端收不到权益刷新。会员摘要将current plan、effectiveRankingLimit、exportPeriods分开，移除“导出上限就是rankingLimit”的兼容假象并同步页面校验。

前端仍使用同一个MembershipRenewalDialog/目录：选计划GET报价→创建锁价intent→展示最终条款和短有效期→用户确认POST renew。未知结果冻结quoteId/body/key，禁止生成新扣款请求；刷新/关闭后恢复同请求并查状态。真实已提交响应再刷新钱包/历史/auth；不能在仅创建intent时显示“续费成功”。旧演示工具保持单独标记，不让用户误以为新购买依赖demoMode。

## 10. 确切待改范围

| 文件/模块 | 必须变更 |
|---|---|
| 新 `MembershipPriceCalculator` / Money/精确时间工具 | 提炼现数学，legacy及bound价值来源统一策略入口，整分/微秒/溢出校验 |
| `MembershipQuoteService` | 仍只读单快照，统一运行能力与新绑定上下文，调用同计算器；不创建intent |
| 新 `MembershipPurchaseService` | 意图创建、提交、回执、本人交易查询，根锁内授权/关系/并发/余额校验 |
| 新 `MembershipEntitlementResolver` / Coverage service | 不可变绑定、财务coverage估值、升级替代、免费延期、统一有效期/特性 |
| 新 `WalletTransactionService` / `WalletDeltaRepository` / PurchaseRepository | 本次双边资金与SQL增量投影、同事务失败回滚、历史origin分流 |
| `MembershipCatalog` / `AdminPlanService` | 提供不可变目标snapshot访问；不改历史，不把payment capability持久写回目录；停用/并发使未提交intent拒绝 |
| `ApiController` / `BusinessAccess` | 新POST intent、POST renew、回执GET；本人到期账号仍能续费，直属付款检查业务模块/关系；业务和管理会话分离 |
| `AuthService` / `AccountDirectory` / `AccountStore` | 同state纯会话校验，resolver动态权限/到期，业务写同事务消费，新会员revision输出 |
| `QuickTaskService` / OrderReview及DataCenter等实际功能服务 | 入队/执行及特性查询门槛；查看范围单一实现，禁止仅前端控件 |
| `AdminMemberService` / `InvitationService` | 展示真实绑定、延期走coverage；注册/邀请到期判断同resolver；不开放尚未实现的管理员扣费按钮 |
| `BillingService` / `NormalizedBillingRepository` / `MySqlStore` | 旧动作保策略并转增量投影；旧购买不能覆盖新绑定；新迁移ready、legacy回填分流、新旧history汇总 |
| SQL016+ | 上述新表/索引/约束/来源标记，初始化专用收入账户的受控程序 |
| 前端续费弹窗/domain、会员摘要/订阅history/奖励、account state | true付款能力、锁价最终确认、unknown结果恢复、auth与钱包/会员分别刷新、零价订单、新旧origin文案 |
| 测试与部署文档 | 服务/真实HTTP/MySQL并发与崩溃重试、全权益消费；配置迁移说明；不修改源参考证据 |

真实账号钱包调整是必需入口：`POST /api/admin/members/{id}/account-wallet/recharge` 与 `/debit`，仅SUPER_ADMIN或ADMIN_MEMBERS+managed scope；请求含amount、reason、revision、walletVersion、requestId，响应含action、walletVersion、revision、member、ledgerEntryId。旧 `/admin/members/{financeMemberId}/wallet/*` 保持legacy finance语义且不作为别名。它代表人工本地记账，不能写成第三方充值成功。购买本身不必须依赖新增充值页面：已有正确来源余额和零价计划均应可完成闭环；资金来源政策需部署明确。

## 11. 验证及原198断言兼容

现198只读报价测试不是禁止实现付款的产品要求。保留：一次根读取/零写、权限隔离、当前资料损坏拒绝、整数分平衡、固定时钟1888同档、旧291.90/2596.10算例、同档+31天、升级从报价+31天、降档/同价异档拒绝、legacy多期拒绝。源此次279.34/2608.66作为新的固定时刻回放样例，不覆盖旧时刻证据。

已按本地钱包购买实现改为：GET仍不会扣款或写intent；报价可返回`paymentAvailable=true`并标识`ACCOUNT_WALLET`，调用新POST并最终成功才允许断言钱包/权益变化。外部支付仍关闭。新增bound报价算例采用实际本金和不可变版本，不能为了保持旧参考结果而继续按最新目录重估已购价值。

必须新增的验收：

1. 管理改计划→同目录GET→锁价→真人业务Cookie提交→SQL/根state余额、双边ledger、grant、purchase、回执一致→旧会话auth有效特性/期限改变→真实业务允许/拒绝，最后独立连接重读证明成功。
2. 本人/直属、过期续费、有效同档立即生效+到期延长、立即升级、相同code新revision立即切换、父子关系/权限/目录变化、损坏legacy、多期/超额credit明确行为。
3. 0价、100%返还、0%返还、不同payer/target比例、半分钱、最大目录金额、最大余额/微秒、不足gross但足net仍拒绝；免费段不产生可抵扣本金，升级转值不复制。
4. 相同key同quote并发一次；同quote不同key一次；不同quote同target冲突；同payer两个target不超支；重复网络/完整服务重启/COMMIT后断连接仍原回执；请求字段变化409。
5. MySQL逐阶段故障注入：扣款行后、credit后、grant后、receipt前、app_state UPDATE失败；所有表和根state回滚。状态与SQL漂移拒绝，无自动资金修复；无关wallet version及旧plans/subscriptions/账务回执逐行不变。
6. 新交易后再执行旧demo充值/转账/购买到允许的legacy账号，不能重投新交易或覆盖新会员链；数据库重建origin分流；旧provider/finance路由含义不变。
7. 排队后降权/到期、跨设备缓存、同档立即切权、管理员延期与购买竞争；查看列表/直接详情/聚合/导出读取一致，ranking与export使用量独立。
8. UI锁价前后差额清晰、过期重新报价、未知结果恢复而非第二次扣款、账户切换隔离、0价历史成功、付费成功才刷新授权。回归套餐103/续费198（更新能力断言）/会员/账号/旧账务及MySQL相关专项。

当前专项已运行：JSON购买服务10项、续费198项、管理员会员75项；独立MySQL 8.0.43验证库的`verify-membership-purchase-mysql.php` 15项通过，覆盖跨连接提交/不同请求号重放、投影计数、触发器故障回滚和同请求重试。上述结果仍不证明源站支付规则。

## 12. 实施前仍需明确的政策（附推荐）

| 问题 | 推荐本地默认 | 源证据限制 |
|---|---|---|
| 非零reward到账对象 | 按已展示报价返付款人，gross先足额扣再返；旧demo上级REBATE不改 | 新观察仍为0%，需要标本地政策 |
| 升级可抵扣原值 | 新绑定按净服务投入+携入价值；legacy已知单期按明确当前目录估价，不伪造历史 | 源未验证历史返利/改价/多期 |
| 同档新版本 | 同档新snapshot提交后立即生效；identity.expiresAt续加，成本段只作估值 | 源未验证同code权益改版 |
| 已有DEMO_CREDIT余额 | 保留来源，可作明确标识的本地余额消费；不新发余额、不宣称外部实充。若部署要求不得消费，须先用显式期初处理，不能悄悄重新分类 | 属本地存量政策 |
| rankingLimit | 明确选择并实施本地可见原单范围策略，保持exportLimit独立；建议latest-N当前彩种期次，但删除归还/排序需主任务确认 | 源范围未足够证明 |
| 锁价时间 | 120秒，精确承诺到期和报价金额；授权从commit生效，平台承担短窗口价差；有效同档跨期前失效 | 源仅见实时GET |

除这些明确的业务政策及少数未知legacy资料外，不把“未接外部支付”当作关闭本地钱包购买的理由。完成标准是本地钱包真实持久扣款与权益实际消费、可重放失败与成功证据，且所有响应清楚区分本地规则与已观察源行为。


## 13. 定稿：固定根状态、DTO与管理事务（2026-11-25）

本节覆盖前文任何旧的“未来权限/平行支付/可选钱包入口”措辞；实现以本节为准。

### 13.1 根状态固定字段

```json
{
  "membershipPlanSnapshots": {
    "snapshot_x": {
      "snapshotId":"snapshot_x","contentHash":"64hex sha256",
      "planCode":"PROFESSIONAL","planName":"专业版","price":"888.00",
      "durationDays":31,"active":true,"sortOrder":2,"rankingLimit":888,
      "permissions":["ORDER_REVIEW","AUTO_PROCESS","WECHAT_AUTOMATION","IMAGE_BET","FREQUENCY_RANK","SALESPERSON_VIEW","ADMIN_REPLENISHMENT"],
      "catalogVersion":"local_x","planRevision":2,"sourceMode":"LOCAL_CONFIGURED","observedAt":"2026-11-24T15:49:00.000000+08:00","createdAt":"..."
    }
  },
  "membershipBindings": {
    "binding_x": {
      "bindingId":"binding_x","accountId":"account_x","sourceType":"USER_PURCHASE","sourceId":"purchase_x",
      "planSnapshotId":"snapshot_x","quotedAt":"...","effectiveAt":"...","expiryAtAtCommit":"...",
      "membershipRevision":8,"createdAt":"..."
    }
  },
  "membershipCostCoverage": {
    "account_x": {
      "purchase_x": {"segmentId":"purchase_x","bindingId":"binding_x","status":"ACTIVE","components":[{"origin":"LEGACY_ESTIMATE","amountCents":12345,"remainingCents":12345},{"origin":"WALLET_NET_PAYMENT","amountCents":45678,"remainingCents":45678}],"totalCents":58023,"startAt":"...","expiresAt":"...","financialOnly":true}
    }
  }
}
```

账号行仅新增/维护`activeMembershipBindingId`与`membershipRevision`；`identity.expiresAt`是当前授权到期唯一权威。绑定快照生效立即生效（同档新revision也立即生效），没有upcoming权限调度；成本段只能承载服务价值来源、覆盖和替代事件。`LEGACY_ESTIMATE`、`WALLET_NET_PAYMENT`、`ADMIN_GRANT`等来源永不合并洗成`ACTUAL`，管理员替换旧成本段追加`ADMIN_REPLACEMENT_NO_CREDIT`事件。

### 13.2 用户购买 DTO

- `POST /api/invites/{self|id}/renewal-intents` 请求：`{planCode,requestId,catalogVersion,membershipRevision}`。报价响应保留源八字段（account为`{id,login,displayName}`、action、creditAmount、expiresAt、paymentAmount、planPrice、rewardAmount、walletAmount），并附`quoteId,quotedAt,validUntil,netCost,currentPlanCode,currentPlanName,targetPlanCode,targetPlanName,planRevision,planSnapshotId,valuationBasis,paymentAvailable:true,paymentMethod:ACCOUNT_WALLET,externalPayment:false,intentRequired:true`。所有金额为两位字符串。
- `POST /api/invites/{self|id}/renew` 请求：`{quoteId,requestId}`；服务端锁内重新验证session token、直属关系、catalogVersion/planRevision、membershipRevision、钱包gross余额。成功响应保留相同源八字段并附`purchaseId,orderNo,status:SUCCESS,origin:LOCAL_WALLET_PURCHASE,paymentMethod:ACCOUNT_WALLET,externalPayment:false,bindingId,membershipRevision,replayed`。未知网络结果只能重试同`quoteId+requestId`。
- GET `/invites/plans`、`renewal-options`、`renewal-quote`仍只读零写；具备本地钱包能力时返回`paymentAvailable:true`和上述支付元数据。GET不能创建intent。

### 13.3 后台 DTO与政策

- `GET /api/admin/members/{id}/membership-options`：`{accountId,membershipRevision,walletVersion,catalogVersion,plans:[active正式套餐 + 当前停用套餐]}`；用于仅有`ADMIN_MEMBERS`但没有`ADMIN_PLANS`的管理会话。
- `PUT /api/admin/members/{id}/membership`：`{planCode,reason,revision,walletVersion,membershipRevision,requestId}`。在同一事务全价扣目标会员钱包，按`quotedAt+31 days`设置`identity.expiresAt`，新绑定权限立即生效，旧成本段追加`ADMIN_REPLACEMENT_NO_CREDIT`且不抵扣、不返利；响应含`requestId,affectedMembers:1,skippedMembers:0,member,walletVersion,revision,membershipRevision,replayed`。
- `POST /api/admin/members/{id}/account-wallet/recharge|debit`：`{amount,reason,revision,walletVersion,requestId}`；严格scope、余额及幂等，ledger事件类型分别`ADMIN_RECHARGE`/`ADMIN_DEBIT`，origin为本地管理员调整。旧finance memberId路径不变。

### 13.4 事件方向与MySQL016

新用户购买事件必须显式方向：payer `RENEWAL_PAYMENT` DEBIT gross；payer `CONSUMPTION_REBATE`（本人）或`REFERRAL_REWARD`（直属差额） CREDIT reward；管理员分别ADMIN_RECHARGE/ADMIN_DEBIT；旧demo事件origin保持legacy。MySQL016以`membership_*`不可变表、coverage事件、purchase receipts、wallet metadata和projection readiness为增量投影；不再用全量mirror重写新购买余额/version。缺迁移或投影漂移时拒绝成功，不回退演示账务。
