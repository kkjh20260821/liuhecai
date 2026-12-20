# 会员购买后的权益执行设计

2026-11-25，只读审计与实施方案。本文未修改生产代码、状态、目录或预览，未启动测试。结论来自当前本地源码及已有源站发布资源，不是新的源站购买/扣款/权限撤销运行证据。目录管理已完成，但目录可编辑不等于购买后的权益已执行。

## 1. 当前结论

七项定义以 `backend/app/support/MembershipCatalog.php:8` 的 `FEATURES` 为唯一白名单。`IMAGE_BET`、`FREQUENCY_RANK`、`ADMIN_REPLENISHMENT` 是当前目录必选项；不能为了测试撤销而让 `AdminPlanService` 接受缺失必选项的正式套餐。限制分支可用直接构造的合法绑定/迁移测试样本验证，需明确该样本不是当前目录可购买组合。

现有主身份及试用账号默认只有 `ORDER_REVIEW / WECHAT_AUTOMATION / AUTO_PROCESS` 三项权限。`AuthService::find()` 每次读取当前身份，但仍返回身份原始权限；没有购买绑定解析。`BusinessAccess` 只处理受限 ADMIN 的业务模块权限，BOSS 直接通过该层。`QuickEntry` 只对自动剪贴板检查 AUTO_PROCESS，手动按钮、回车和直接 API 不检查。服务器插单仅在控制器检查 AUTO_PROCESS，队列执行仅检查停用/到期。

已有功能可落地的程度：

| 套餐特性 | 已有能力 | 加服务端约束后的交付范围 |
|---|---|---|
| AUTO_PROCESS | 原文预览、持久队列、worker 入单、插单、原文重解析 | 可形成完整的本地文字解析权益闭环 |
| SALESPERSON_VIEW | 数据中心单人筛选、来源分页 | 可形成该筛选操作的完整闭环；不是禁止设置销售录单归属 |
| FREQUENCY_RANK | 数据中心按 `betCount` 排序；次数由服务器汇总 | 需要服务器裁剪字段/明确视图参数，再联动 UI；只隐藏次数按钮不足 |
| ORDER_REVIEW | 独立统计页、只读子项、业绩弹窗；接口与销售页共享 | 可保护专属核对入口；需处理共享读接口，不能笼统封锁 `/bets/*` |
| WECHAT_AUTOMATION | 工作台桥接入口、设备配对创建/批准/消费 | 可保护配对及入口；真实微信消息采集、解析入账仍未实现 |
| ADMIN_REPLENISHMENT | 管理员资料、普通 manager 归属录单、数据中心补货 UI | 只能保护已有 manager 配置/录单；正式补货账本/批量提交未实现 |
| IMAGE_BET | 图片粘贴/拖放后提示 OCR 未配置 | 没有图片投注 API、OCR 或图片入单闭环；授予权限不能使能力变为可用 |

`frontend/src/domain/membershipRenewal.js:75` 的描述把 SALESPERSON_VIEW 定义为“数据中心单人筛选”，ORDER_REVIEW 为“只读核对入库明细”。已有 `HomeView-9y-hh3Ar.js` 也在数据中心分别检查 SALESPERSON_VIEW/FREQUENCY_RANK/ADMIN_REPLENISHMENT；`SalesView-C6eaJyV4.js` 没有同名 ORDER_REVIEW 权限判断，只有与错误码 `ORDER_REVIEW_REQUIRED` 有关的重试分类。这里不能把套餐“订单核对”等同于禁止销售人员查看自己的录单回执。

## 2. 不可变绑定与权限组合

新增纯函数服务 `MembershipEntitlements`，输入必须是调用者已经持有的根快照或由根快照产生的业务快照，不在 resolver 内重新读库。不直接从当前 `membershipCatalog.plans` 推导已购权益。

建议在购买根事务写入不可变 `membershipEntitlementBindings[bindingId]`，身份只保存 `activeMembershipBindingId`。最少字段为：

```text
id, accountId, purchaseId, subscriptionId,
catalogVersion, planCode, planRevision,
planSnapshot {planName, price, durationDays, rankingLimit, permissions},
effectiveAt, createdAt, schemaVersion
```

权益快照取已核验成交版本，权限数组去重且只含七个特性。购买、钱包扣款、订阅、绑定、身份指针、幂等回执必须在同一根事务完成；任何一步失败全部回滚。后续编辑/停用目录不修改此绑定。新购买/升级产生新绑定，旧绑定继续供回执和审计查询。续期的激活时点由交易模块明确持久化，不能以“哪条 createdAt 最新”临时选择。

到期和管理员延期继续由身份 `expiresAt` 判断；绑定记录购买时期限作为证据，不在后续延期时改写其内容。生效指针解决“当前使用哪套特性”，身份有效期解决“还能否执行业务”。若交易模块改为分段订阅调度，需要额外的可审计激活记录，不能在本方案里猜测覆盖规则。

有效业务权限组合必须是：

```php
$nonPlan = array_values(array_diff($identity['permissions'] ?? [], MembershipCatalog::FEATURES));
$effective = array_values(array_unique(array_merge($nonPlan, $binding['planSnapshot']['permissions'])));
// roles 原样保留；任何业务特性 assert 均不因 BOSS/SUPER_ADMIN 免检。
```

必须先按七特性的精确集合剔除旧值。`ADMIN_REPLENISHMENT` 本身以 `ADMIN_` 开头，若直接“保留所有 ADMIN_* 再加套餐”会使它无法撤销。真正的 `ADMIN_PLANS / ADMIN_MEMBERS / ADMIN_*`、`BUSINESS_*` 及其他非套餐权限保留原值，套餐不得制造这些权限；身份角色不改写。

`BusinessAccess::assertAllowed()` 继续做模块层；套餐特性层独立执行，不能放在其 `if (!restricted) return` 之后。最终允许条件为：身份有效 + 现有角色规则 + 现有业务模块规则 + 对应套餐特性。普通 BOSS 无需 BUSINESS_* 但仍必须有套餐特性；SUPER_ADMIN 在独立管理接口的目录能力不等于绕过业务特性。

绑定存在但损坏、账号不符、引用缺失、权限非法时返回明确的 `MEMBERSHIP_ENTITLEMENT_INVALID`，不得回退到当前目录或 legacy。缺少绑定字段的既有身份才走下一节兼容规则。

## 3. 同根快照集成点

| 位置 | 最小变更 |
|---|---|
| `AuthService::account()` / `login()` / `find()`，当前约 81/87/130 行 | 使用本次根快照解析有效权限；响应附 `entitlementMode / bindingId / entitlementRevision / rankingLimit`。旧 Cookie 下一次请求直接看见新绑定，不依赖重新登录或会话缓存 permissions。购买不需要增加密码 version 来踢下线 |
| `AccountStore::snapshot()`，11 行 | 从传入根快照解析并加入只读 `_entitlements`；`_account` 可保持原身份，同时供服务显式读取有效权限。resolver 不能再读根库 |
| `AccountStore::update()`，25 行 | 已在根锁内重新创建 snapshot；所有写服务在 mutator 内据 `_entitlements` 再检查。不能只信控制器此前取得的身份 |
| `AccountWorker::tick()` / `Bootstrap::start()` | 保留逐账号快照和 0.5 秒 worker；不要在 worker 构造时缓存套餐。AccountStore(worker=true) 仍跳过通用 writable，以便任务可以落 FAILED，但任务自身必须每次转换重新验证权益 |
| 根状态服务（Pairing、购买） | 在同一 `root->update()` 的 `$state` 解析对应 owner，不能使用发起请求时旧 session 的权限替代 |

读操作在一次业务 read 的快照上完成权限判定及投影；并发购买可使该次读取返回之前的完整版本，但不能出现旧权限配新数据/新额度配旧目录。写操作在持锁事务里的当前绑定为准。响应 revision 应加入 `bindingId / entitlementRevision`，防止分页、导出和预览跨权益版本拼接。

## 4. 每个特性的准确执行入口

### AUTO_PROCESS

**已实现路径**：

- `POST /api/bets/quick/preview` → `ApiController::quickPreview()` → `QuickTaskService::preview()`（15 行）。
- `POST /api/bets/quick/tasks` → `QuickTaskService::enqueue()`（19 行）；GET 同路径/`{taskId}` 是历史状态读取。
- `Bootstrap` → `AccountWorker` → `QuickTaskService::tick()`（64 行），PENDING → PROCESSING → PREVIEW → SUCCESS；最终 orders 与任务成功状态同事务。
- `POST /api/bets/quick/{id}/insert-after` → `OrderMutationService::insertAfter()`（97 行）。目前只有控制器 `orderAction()` 的 AUTO_PROCESS 检查，可被内部服务调用绕过。
- `POST /api/bets/quick/trace`、`PUT /api/bets/tema/{id}/{reparse,reparse-source,save-modification}`、`PUT /api/bets/quick/text-review/{id}` → `OrderReviewService::trace/save()`；其中 save 是真实重解析写入路径。

**约束**：preview、trace 的重算能力检查 AUTO_PROCESS；enqueue 和 insert/save 在实际更新闭包检查 AUTO_PROCESS；tick 在每个非终态转换检查，失权转换为 FAILED + `MEMBERSHIP_FEATURE_REQUIRED`，不创建任何订单、不继续 PREVIEW→SUCCESS。AccountException 应在任务内转换/捕获，不能仅让 Bootstrap 日志循环报错。已完成任务回执的只读查询继续允许，重放旧幂等回执不再次执行写入。

现有人工号码/组合录单 `/bets/tema POST`、`/bets/manual POST`、`/bets/manual/combination POST` 不以 AUTO_PROCESS 封锁；它们不调用文字解析器。`QuickEntry` 的 submit、enqueue、Enter、香港确认按钮需同时检查能力；失权时停止 clipboard、清掉待提交 intent/确认框、保留草稿但禁止提交。`OrderTextDialog` 的自动 trace 和插入按钮同步显示可用性。只读既存 items 不属于文字重算。

### WECHAT_AUTOMATION

**路径**：`/wechat-auto-prototype` → router/businessAccess → `openWechatWorkspace(window.dafuhaoDesktop)`；真实 Web 服务只有 `POST /api/wechat-pairing/sessions` 与 `POST /api/wechat-pairing/sessions/{id}/{details,approve,consume}` → 根 `PairingService`。

**约束**：create 在根事务查 owner 特性；approve/consume 在 token 和所有权校验后，按配对记录的 owner 从同根快照查特性及有效状态，防止购买后失权仍使用旧 token 激活设备。不能只校验可选 actorId，因为匿名 token 路径没有登录会话。details 可返回最小现有状态加不可用原因，不能触发激活；不泄露 owner 权限内容给任意 token。

工作台桥接本身没有本地账号槽 API 或消息接收后端。此轮最多交付“配对/入口受已购权益控制”，不能宣称微信自动处理完成。以后真实设备请求必须在服务器验证设备 owner 当前权益，不能凭旧配对成功永久授权。

### IMAGE_BET

`QuickEntry::imageInput()`（41 行）只识别文件并打开“图片识别服务尚未配置”提示，没有上传/OCR/图片任务接口。`/bets/tema/image-export` 是输出单据图片，与图片投注权限无关。不得把它 gate 在 IMAGE_BET 下，也不能拿 PNG 导出成功当作图片投注可用。

权益可以保存在绑定，UI 只有在 `entitled && imageServiceAvailable` 时开放真实图片处理；当前后者固定 false。保留明确 unavailable，不新增返回虚假 SUCCESS 的端点。今后图片上传、OCR worker、最终录单都需分别查 IMAGE_BET；若最终使用文字任务，还需确定是否组合要求 AUTO_PROCESS 并写入显式本地契约。

### SALESPERSON_VIEW

**路径**：首页 `/` 的 `DashboardView` 搜索业务员 → `GET /api/data-center/snapshot?salespersonId=...` 和 `/api/data-center/play-bet-records?...` → `DataCenterService::context()`（23 行）。旧 `GET /api/data-center/summary` → 控制器 `summary()` 也支持 salespersonId，不能遗漏别名。

**约束**：同快照规范化筛选后，只要选定个人（包括由 `allSalespeople=false/0` 隐式形成 manager）就要求 SALESPERSON_VIEW。无特性仍允许全量数据中心汇总；不得靠删掉 query 参数悄悄改变用户请求。来源明细沿用相同 context guard。UI 隐藏单人筛选、权限变化重置 person 并丢弃旧响应。

不 gate `/sales` 的业务员侧栏、录单 salespersonId、业务员资料 CRUD、统计页范围。此特性描述和已有源 UI 指向数据中心单人筛选；将它扩大到所有业务员对象会破坏基础录单。无筛选特性仍能通过允许的销售数据自行计算，不应把“单人筛选功能”误称为业务员数据保密隔离。

### FREQUENCY_RANK

**路径**：`DataCenterService::snapshot()`（77 行）累计 `betCount` / groups.itemCount，`DashboardView::sortedRows`（22 行）按次数排序；UI 95 行的“金额/次数”切换没有权限判断。旧 summary API 也返回计数。

**约束**：为 snapshot 增加明确 `view=amount|frequency`（缺省 amount），frequency 请求在服务层要求 FREQUENCY_RANK；所有无该特性的 snapshot/summary 响应去除或设 null 的次数指标，避免直接用 amount 请求取得完整计数。金额视图要独立 `hasRecords` 标识控制“查看来源”和赔率显示，不能继续靠被裁剪的 betCount。UI 根据特性与服务器 capability 显示次数按钮，失权立即退回金额。

因为本地目录将此项必选，真实新购买正常都获此特性；仍需封闭缺权绑定/旧身份分支。对能查看来源分页或原始订单的身份，不能阻止自行推导次数；这里执行的是次数排行服务能力，不承诺统计信息不可推导。

### ADMIN_REPLENISHMENT

**已有入口**：`GET/PUT /api/salespersons/manager-replenishment/current` → `managerConfig()`（202 行）；`/sales/manager-replenishment/edit` → SalesFormView；通用 `/salespersons/manager` 可读写同一记录，`validatePerson` 还接受普通业务员 `accountType=ADMIN_REPLENISHMENT`。人工录单、quick enqueue、insert/reparse 都可能归属 manager 或该 accountType。

**最小本地规则**：已有 manager 配置/归属写入需要 ADMIN_REPLENISHMENT；精确检查解析后的业务员记录，不只检查字符串 id=manager。覆盖通用 salesperson PUT、创建/编辑为 ADMIN_REPLENISHMENT 类型、play-context 和原文/人工/插入入单；写入在同一事务查 guard，普通业务员录单不受影响。历史 manager 订单保留可读，不删订单、不静默改归属。目录/侧栏在无权限时隐藏相应录单目标，并明确无法使用当前已选目标。

该映射是本地规则，尚未用源站缺权限身份验证。数据中心 `replenishmentAvailable=false`（DataCenterService 99 行），Dashboard 的“批量补货”只是未接入提示，计算也因未知持货/补货账本拒绝。特性为 true 不能把这个标志改为 true；真正补货提交仍是未完成模块。

### ORDER_REVIEW

**入口**：`/bet-details` 已有前端特性门禁；列表 `GET /api/bets` 和 `/api/bets/tema` → `OrderQuery`，子项 `/bets/tema/{id}/items` → `OrderReviewService::items`，业绩 `/bets/tema/salesperson-report` → SalesReportService。列表和 items 同时供 `/sales` 用，导出也复用这些服务；目前后端没有 ORDER_REVIEW 特性 guard。

**最小实现建议**：新增明确的只读核对服务域（例如 `/api/order-review/orders`、`/api/order-review/orders/{id}/items`），其服务在同快照要求 ORDER_REVIEW；统计页使用此域，SalesReportService 的专属业绩入口也要求 ORDER_REVIEW。在 BusinessAccess 为该域要求 BUSINESS_ORDER_REVIEW；原销售读接口仍要求其原业务模块规则。保留销售页读取本人的录单回执、表格和历史子项，不因独立统计页权益缺失而破坏基础录单。

这是服务能力边界，不是数据保密边界：有完整销售读能力的 BOSS 仍可能从销售接口读取同一批订单。若验收要求“没有 ORDER_REVIEW 就无法读任何订单明细”，必须将全部共享订单读取也要求该特性，并为低档销售页设计无明细状态；这会改变当前源前端的销售表行为，不能在未说明时采用。不要用可伪造的 `Referer`、页面路径或 `X-Page` 标头判权限；也不要仅新增一个严格域、却宣称旧域已构成保密隔离。

过程重算/原文修改属于 AUTO_PROCESS，不因 ORDER_REVIEW 只读权益自动获得写权限。销售与统计页共有删除能力继续服从现有写权限与期次保护；新套餐方案不得把“只读核对”解释为授予删除、插入或修改。

## 5. rankingLimit 与导出额度必须分离

当前 `OrderExportService::membership()`（31–43 行）把 `exportPeriods[0].limit` 返回成 `rankingLimit`，并把本期导出去重计数叫 `todayOrders`。这不是已购查看条数执行。`OrderQuery::page()` 当前返回 `visibleTotal=total`，没有限制。源静态文本为“当前账号本期最多查看最新 N 条，所有业务员共用，汇总包含全部记录”；准确服务端范围仍未运行验证。

本地执行建议：绑定 `rankingLimit` 单独传入查询投影；在账号 + 彩种当前期的全部有效父订单倒序集合先取最新 N 条，再应用 salesperson/keyword/status 与分页。这样不能通过业务员或关键词切换轮流获得 N 条以外的记录。`total`/summary 仍按完整筛选集合，`visibleTotal` 按受限集合，`viewLimited / viewLimit / hasMore` 明确返回；revision 包含权益版本。是否跨彩种共享应作为显式本地政策，不可由文本推断已验证源规则。

所有能返回订单内容的替代路径（items、data-center sources、imageData、导出登记的 orderIds、重解析读取原文等）使用同一可见 ID 集合；不能在列表截断后允许猜旧 id 直接读取。已创建提交回执是否允许额外查看仅限自己的那次提交须显式例外，不能批量遍历。汇总继续全量，不以额度裁剪金额。统计页导出只能导出当前可查看集合，提示与合计说明保持一致；不得把截断页当成完整记录导出成功。

删除全部/后台结算等内部业务处理不可复用受限列表而误处理部分数据；保留原始账本选择与专用 read projection 分离。`OrderQuery` 当前也被 `OrderMutationService::deleteCurrent()` 和 OrderExportService 调用，增加 limit 时不能默认改变内部 mutation 口径。

原 `exportLimits / exportedOrders / orderExports` 和 `DEMO_EXPORT_LIMIT` 保持独立策略，不由套餐 rankingLimit 覆盖。会员响应新增 `viewLimit` 或真实 `rankingLimit` 与 `viewScope`，导出字段仍独立返回 `exportLimit/exportUsed/exportRemaining/exportScope`。旧身份没有可证明的查看额度时返回 null + legacy 模式，不能拿导出额度填充。

## 6. legacy 身份兼容策略

- **没有绑定字段**：显式 `LEGACY_IDENTITY` 模式。原本有明确门禁的 AUTO_PROCESS / WECHAT_AUTOMATION / ORDER_REVIEW 沿用身份原始权限，不凭 BOSS 补授。原来未 gate 的 SALESPERSON_VIEW / FREQUENCY_RANK / ADMIN_REPLENISHMENT 保持旧功能可用作为 `legacyImplicitFeatures`，只在 resolver 输出，原身份不被静默改写。IMAGE_BET 无实现，保持 unavailable，不用“隐式授予”宣称可用。
- **已购买绑定**：全部七项精确使用成交快照，不再补 legacy implicit，不 union 旧三权限。新套餐没有 AUTO_PROCESS 时，旧身份的 AUTO_PROCESS 必须被有效权限层覆盖。
- **字段存在但无效**：fail closed，不能降级 legacy；包括 null/空引用/他人绑定/绑定 schema 不支持。合法未来生效绑定按交易模块的明确状态处理，不隐式启用。
- **旧试用账号**：既有 7 天和已有身份权限不因为参考 TRIAL 为 3 天而重写；新试用若要使用目录权益，应在注册事务显式建立 TRIAL 绑定并保留已批准的本地期限政策。
- **旧演示订阅**：BillingService 使用 DEMO_BILLING_PLANS，当前 purchase 只写名称/到期、不绑定七权益，甚至不保证 identity.planCode。不能以 planName 猜测当前目录代码。可保持 legacy，待用户新购买后切换；若做回填必须使用有证据的历史成交快照与单独迁移审计。

## 7. 最小文件范围与实施顺序

1. 新增 `MembershipEntitlements.php`：纯 resolver、精确 feature guard、legacy policy、只读 projection 元数据；账户绑定不可变写入由新购买服务负责。修改 `AuthService.php` 和 `AccountStore.php` 接入同根解析，不改 AccountDirectory 原始角色/权限存储语义。
2. 修改 `QuickTaskService.php`、`OrderMutationService.php`、`OrderReviewService.php` 的服务边界与事务内 gate；`ApiController.php` 的人工录单/manager 配置补条件。`PairingService.php` 根事务补 owner 当前权益。BusinessAccess 只新增专属 review 模块映射，不承担全部功能条件。
3. 修改 `DataCenterService.php` 与旧 summary alias，`SalesReportService.php`；新增 review 专属读服务/路由；`OrderQuery.php` 和共享可见范围 helper 执行 rankingLimit；`OrderExportService.php` 分离查看/导出范围及会员字段。涉及 viewRevision/快照的调用方同步带权益版本。
4. 前端 `QuickEntry.vue / OrderList.vue / OrderTextDialog.vue / DashboardView.vue / DataCenterTable.vue / SalesFormView.vue / SalesSidebar.vue / BetDetailsView.vue / domain/businessAccess.js` 同步服务能力；`state/account.js` 及购买成功流程重新读取身份，清除旧账号或旧 entitlementRevision 的待提交请求。源功能描述保留，尚未实现服务明确 unavailable。
5. `InvitationService.php` 仅在本轮确定“新试用也绑定目录”时修改；`NormalizedBillingRepository`/SQL 若交易模块需镜像不可变 binding 应同事务实现，不宣称只有 app_state 字段就是规范化完成。

第 1–3 步通过服务/HTTP后才对外声称权益已生效。只有身份响应变化或按钮消失不能验收。不能以当前目录三必选导致永远有权限为理由省略服务 gate。

## 8. 必要验证矩阵（待执行）

| 验证 | 通过标准 |
|---|---|
| 已购不可变性 | A 购买后编辑/停用目录，A 的权限/额度/绑定仍不变；B 后买得到新版本 |
| 角色及非套餐权限 | BOSS 缺某特性仍 403；ADMIN_PLANS、ADMIN_MEMBERS、BUSINESS_* 与原 roles 完整保留；ADMIN_REPLENISHMENT 不能靠前缀保留误过 |
| 老会话即时生效 | 同 Cookie 购买前后 `/auth/me` 与直连 API 一致变化，不需重登录；记住账号登录也读取当前绑定 |
| 同事务竞态 | HTTP 预检后撤销/换绑，写事务拒绝；队列三非终态逐个撤销，最终 orders 无新增；已成功 receipt 重放无重复 |
| 双通道绕过 | 手动点击、Enter、clipboard、香港确认、直接 preview/enqueue/insert/save、PHP service 直调均遵守同一策略 |
| 配对撤销 | create 后失权，匿名 token approve/consume 均不能激活；另一账号/token 权限不能替代 owner |
| 数据中心 | 无筛选权限的 salespersonId、allSalespeople=false 及旧 summary alias 全部拒绝；金额视图仍工作；次数请求被拒绝且金额响应不泄漏完整次数字段 |
| 共用订单能力 | 无 ORDER_REVIEW 的专属域/业绩拒绝；保留的销售读取规则有明确测试和文档，不误报全数据隔离；只读权限不能重解析写入 |
| 查看额度 | N+3 条跨业务员数据：先账号级截断再筛选；翻页/搜索/换人/直接 id/来源/导出不能绕开；summary 全量且金额不变；导出额度改变不影响 viewLimit |
| legacy/损坏 | 无绑定保持明确 legacy 行为；存在坏引用不回退；新绑定不继承旧特性；旧7天试用不被3天目录改写 |
| 未实现功能 | IMAGE_BET 为真仍 unavailable；补货账本仍 false；配对成功不假称微信入账成功 |
| 存储一致性 | JSON 与 MySQL 根事务故障注入均回滚购买、绑定、扣款、权益指针；跨连接/重启回读一致；不碰现有预览数据 |

本文本轮只完成上述入口审计和方案，所有“待执行”条目均非已通过结果。
