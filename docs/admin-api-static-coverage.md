# 后台静态 API 契约与本地覆盖

2026-11-27 邀请与返利接口增量：无查询 `GET /api/invites` 返回完整快照并附 `ownAccount/invites` 源别名，Vue本地筛选/搜索/10条分页；返利组织附 `nodes/ownRate/totalCount` 别名。单元154/154、奖励21/21、快照服务8项、预览GET、PHP lint 610文件0错误通过；5180/8896已更新且37个非认证业务键保持。[交付记录](./invitation-client-pagination-implementation.md)。










更新时间：2026-11-27。本文用于把现行发布资源可见的请求与本地重建接口分开盘点。安全配置两项已按当前控制器、Vue调用及既有验证证据更新，资源诊断已接通本地真实采集；页面运行 API 对照与结算汇总缺口见下。

## 证据边界

依据 `docs/evidence/admin-contracts-static.json`、发布资源 `docs/evidence/source-assets/AdminDashboardView-DsqiYWN1.js` 和 `index-DjsMS4mC.js` 中的组件/请求构造。该证据只能证明客户端请求路径、HTTP 方法及部分 JSON/查询字段；源站后台身份不可用，未验证这些接口是否成功、真实响应结构、权限规则、数据库副作用或写操作结果。名称相似不代表后端等价。

## 静态客户端端点与当前覆盖

| 后台区域 | 发布资源请求（摘要） | 本地重建 | 状态 |
|---|---|---|---|
| 邀请代理 | `GET/POST /api/admin/invites`、`GET /generated-account`、`GET /operations`、`PUT /{id}/remark`、`DELETE /{id}` | 已接通试用创建、真实身份/权益、直属搜索/备注/删除、名额恢复及历史筛选；本地增加trialPlan、版本与幂等 | 服务/浏览器/MySQL链路已验证；源后台返回与政策未实测，内部组织归属为本地设计；见[邀请交付](./admin-invites-implementation.md) |
| 工作台刷新签名与图片核对 | `GET /api/bets/workbench-read/orders`、`/images`；`image-cases/{id}/order`、`image-cases/order/{orderId}`及`POST {id}/repair` | orders返回账号范围签名、有效套餐查看上限及双市场期次；images返回实际本地图片摘要。图片原图/真实Windows OCR/关联单据/只读修复建议/人工确认已接通 | 本地HTTP/浏览器/MySQL已验证；源成功图片/repair模型和微信采集未知，见[图片核对](./image-review-implementation.md) |
| 客户端诊断回传 | `POST /api/diagnostics/client`、`POST /api/diagnostics/image-export` | 当前业务会话账号隔离、批次/字段/时间校验、去重回执和有限留存；不保存请求正文、Cookie或密码 | 本地 Webman HTTP 与隔离状态已验证；桌面客户端仍未接入，不能据此宣称源客户端桥接完成 |
| 管理员本人改密 | `PUT /api/admin/auth/password`，`{currentPassword,newPassword}` | 后台/财务管理员弹窗、持久凭据、本人全部会话失效、重新登录 | 本地完整流程已验证；源管理员运行策略与角色体系未核验，见 [改密交付](./admin-password-implementation.md) |
| 审计 | `GET /api/admin/audit-logs`；`startDate/endDate/actionCode/keyword/page/pageSize` | 五列表格与日期/操作/关键词查询；合并本地后台、会员、套餐事件；保留旧 `/api/admin/audit` | 已完成本地只读流程；仅显示事件中已保存的合法 IP，不含源后台完整详情或源响应验证 |
| 安全监控 | `GET /api/admin/security-config/monitor`、`/traffic`、`/traffic/history?minutes=...` | 已接通本地规则命中、在途/完成流量、分钟历史、地图、来源和指标明细；流量快照包含当前PHP worker CPU/内存；未知数据库池指标为null，入口流量只在配置Nginx日志时可用 | 44项真实HTTP、55项隔离MySQL、10条浏览器及11项域测试已有通过证据；源服务算法/地区数据未实证。见[安全交付](./admin-security-implementation.md) |
| 安全限流 | `GET /api/admin/security-config/rate-limits`；`PUT .../draft`；`POST .../publish`、`.../rollback` | 已接通草稿/发布/递增版本回滚、requestId重试与revision冲突；实际token bucket与在途lease由middleware执行，安全存储独立于app_state | 本地HTTP/MySQL含429、SSE释放、重启、并发和失败回滚；源后台身份/算法未核验，不能列为源站写结果实证 |
| 数据管理资源监控 | `GET /api/admin/security-config/resources`、`/resources/history?minutes=15\|60\|1440`、`/resources/diagnostics` | 数据管理4卡/6趋势、异步Windows真实计数、24小时分钟快照、实例隔离、问题详情/阈值/导出及受限SQL活动 | 本地服务24项、MySQL22项、浏览器7/7通过；无新DDL，源后台/算法与Linux运行未核验，见[交付](./admin-resources-implementation.md) |
| 微信运行 | `/api/admin/security-config/wechat-runtime` | 尚未接入真实客户端运行服务 | 独立缺口，不能由资源/安全页通过替代 |
| 微信客户端 | `/api/admin/wechat-config/log-bundles`、`diagnostics`、`windows-error-logs`、`failure-statistics`、`conversation-bindings`、`cancellation-keywords`、`connection-diagnostics`，另含日志包内容路径与绑定解绑请求 | `wechat-config` 快照只统计本地配对/设备，并将诊断状态标为未知 | 客户端日志、解绑/关键词配置和微信实时运行数据未接入 |
| 解析规则 | `/api/admin/parser-rules`、`/mappings`、`/audit`、`/tryout`、`/gold-tests`、`/publish` 等 | 已接通规则与集合草稿、试算、金标CRUD/确认、受控修复、发布/回滚与日志；只执行13类明确子集，启用未知能力会阻止发布 | 本地闭环已验证；其余28类、完整DSL、源后台政策和真实数据仍未知，见[规则工作台交付](./admin-parser-implementation.md) |
| 回归案例 | `/api/admin/regression-cases` 及 `/inspect`、`/runs`、`/import-preview`、`/import`、`/deduplicate`、`/run-period`、`/progress` 等 | 已接通原文/详细预期/审核/金标/回收、来源导入/去重、真实运行及持久整期作业；GET进度只读 | 本地闭环与MySQL已验证，整期POST采用异步回执扩展；源后台政策、实际返回及完整解释搜索未知，见[回归工作台](./admin-regression-implementation.md) |
| 生肖配置 | `GET/PUT /api/admin/zodiac-configs/{year}`，PUT `{yearZodiac}`；业务前缀为 `/api/zodiac-configs/{year}` | 已实现SUPER_ADMIN年度存储、Vue选择/保存、乐观锁/审计、解析/统计/未结算开奖联动与历史保持；业务前缀只读 | 本地流程与十二种源组件号码表已验证；源后台实际写事务、金标和规则草稿发布仍未核验，见 [模块交付](./admin-zodiac-implementation.md) |
| 角色管理 | `/api/admin/roles`、`/domain-configuration`、`/roles/admins...`、域名验证/解绑等 | 已接通创建/编辑/启停/重置、15项页面权限、关联业务身份与组织过滤、域名真实HTTPS验证/解绑及Host约束 | 本地流程已验证；源后台写行为/组织语义未实测，域名需要部署配置；见[角色交付](./admin-roles-implementation.md) |
| 开奖管理 | `/api/admin/lottery/sources` 与 `sources/{id}/test`，以及 `current`、`issues`、`settings`、`operations`、`deletions`、`opening-times`、`next-opening`；还可请求修改、结算/撤销、删除/重试 | 已接来源配置/测试；本轮接current/issues/status/settings、设本期、七球编辑和next-opening，含账户时间窗/版本/回执；旧`/api/admin/issues`兼容有效状态投影 | 来源专项47服务/24MySQL/6浏览器通过，见[交付](./admin-lottery-sources-implementation.md)；手动开期/时间窗已接通，见[交付](./admin-lottery-manual-implementation.md)；周期外部采集/应用、统一组织开盘、结算/撤销/删除及源后台写语义仍未完成 |
| 解析/订单统计 | `GET /api/admin/order-statistics` 及 `/daily-parsing`、`/trace/salespeople`、`/trace/search`、`/trace/{id}`、`/current-documents/...`；追踪账户选择器使用管理数据中心账户列表 | 本地订单快照已接通；新增 `/api/admin/data-center/owners`、追踪的 salespeople/search/detail；新增 `/api/admin/order-statistics/local-task-activity` 仅按现存任务统计本地提交时段和 QuickParser 函数实测执行时长，标记部分覆盖/未知地区；后台验收 `test:admin` 14/14 | 源接收消息级每日解析、源站错误质量图表、可重算当期单据任务、微信/OCR及真实远程来源证据未接入；本地追踪/任务统计不代表源站运行结果，见[订单统计契约](./admin-order-statistics-contract.md)与[本地交付](./admin-order-statistics-implementation.md) |

## 网页业务 API 运行差异

2026-11-27 以业务会话逐一浏览22个非参数路由后，按方法/路径比较源和本地页面初始化请求。21:08 复采的脱敏证据及 schema 差异见 `docs/evidence/live-local-api-diff-2026-11-27.json`：源页面有8个本地未请求端点，本地有5个源页面在该路由采集中未请求的端点，另有17个共有端点的观察到的响应 schema 不同。22条源/本地导航均为HTTP 200、页面异常为0；源端页面自动发出的诊断 POST 被拦截。源和本地采集器同时记录各路由导航栏的链接文本、类名及目标，供比对页面选中态。此比较是页面初始化采样，不证明端点缺失服务端或其他交互路径永不调用。

其中 `/api/data-center/summary`、`/api/data-center/play-details`、`/api/data-center/tema-numbers` 和 `/api/zodiac-configs/{year}` 已在 `ApiController` 注册，只是本地当前 Dashboard 使用兼容的 `snapshot`/聚合读取路径；`/api/current-issue/events` 与 `/api/bets/updates` 是源站 `text/event-stream` 长连接，本地现已提供账号校验、首个 `ready` 不透明 revision 和5分钟生命周期；AppShell 使用期次流触发当前期 reread，不能按普通 JSON schema 差异判定为功能缺失。`/api/bets/settlements` 仍保持未知，不注册推算回包。

最新 22 路由请求差异中的8个 `sourceOnly` 不是8项后端功能缺失：`/api/admin/auth/me`、`/api/bets/tema/context`、`/api/bets/updates`、三个数据中心拆分读取端点及 `/api/zodiac-configs/{year}` 均已有本地路径/控制器实现，只是当前 Vue 初始化选择了其它身份读取、组合快照或下单上下文。Vue奖励页现直接读取 `/api/invites/rewards` 完整数组；兼容元数据接口不在页面初始化调用中。唯一未注册的业务读取端点是 `/api/bets/settlements`。本地日常预览的28条订单当前全为 `RECORDED`、没有已结算单；`OrderDisplayProjection` 对缺失/未核实结算保持 `null`，不存在可按业务员输出的真实本地结算汇总。源站当前9行全零样本不能替代该账本，也不能作为硬编码兼容值。
`GET /api/bets/tema/context?salespersonId?` 也已接入为只读 TEMA 配置投影，返回 `allowed/odds/rebateRate/shareRate`，复用本地 `PlayConfig` 权威数据；这不扩展为结算或写入接口。

管理员资源摘要组件还会请求 `/api/admin/data-center/current-issue/events`。本地以 `ADMIN_DATA_CENTER`/`SUPER_ADMIN` 会话范围读取港澳期次快照，返回不透明 revision stream；管理员会话撤销/过期后终止连接。源管理员身份仍不可用，本地角色边界与 stream 响应只证明重建侧的授权执行。

静态 bundle 进一步确认 `SalesSidebar` 在选中管理员补货项且有有效当前期时调用 `GET /api/bets/settlements?lotteryCode=...&issueNumber=...`；消费 `{email,salespersonId,settlement}` 行，以员工 email 匹配侧栏条目。2026-11-27 以提供业务账号对该 GET 做了脱敏只读复核：当前响应 9 行、字段完整、全部 `settlement=0`，见 `docs/evidence/live-settlements-summary-2026-11-27.json`。这只证明当前样本是零结算，不能证明非零结算或账务规则。当前本地侧栏将无法映射的字段诚实显示为“结 —”，没有对单据字段做结算求和；由于本地销售员配置没有源站 email 身份映射，且本地结算政策/账簿字段未经源样例证实，不增加空数组回包或推测金额作为兼容实现。现存结算、撤销、待复核及整期删除缺口仍由[整期操作契约](./admin-lottery-settlement-contract.md)约束。

套餐目录协议：源站 `GET /api/invites/plans` 返回裸套餐数组，本地 HTTP 已对齐该形状（当前复采 7 项，价格为数值）；本地支付/续费元数据（目录版本、钱包能力、锁价策略）移至 `GET /api/invites/catalog`，仅由本地续费 UI 使用，不改变源站路径协议。

上述尚未实现的静态路径没有注册空响应兼容接口。对应本地页面目前使用独立的 `/api/admin/module-snapshot` 或已实现的统计/目录接口显示实际数据和未知项；这些快照不算作源 API 功能覆盖。

上述模块不通过抓包或空响应猜测其有效返回。后台页面只显示独立管理员权限下的本地已知内容，并显式标记未知项；对没有有效源数据的写路径不显示“成功”反馈。

## 当前本地 API 验收

- `GET /api/admin/module-snapshot?module=data-center|wechat-config|security-config|parser-rules|regression-cases|zodiac|roles`：本地证据只读投影，受独立管理员会话及模块权限保护；拒绝任意 `ownerId` 等查询参数。
- 年度生肖页面已使用真实GET/PUT配置接口；旧zodiac快照保留读取兼容。52项服务、10项MySQL、5条专项与40条浏览器回归、81项单元、144模块构建通过；规则工作台的本地发布流程已另行接入，源后台执行仍未验证。
- 安全监控/限流已使用真实本地接口，旧安全module-snapshot只保留读取兼容。具体由`SecurityController`→`SecurityService::handle`分派，Vue `AdminSecurityConfig/AdminTrafficMonitor`请求上述7类接口；本地算法及存储语义见[安全契约](./admin-security-contract.md)。资源诊断由数据管理独立模块接通；手动开奖维护和可选自动采集/应用也已接通。仍未实现的是微信运行/诊断、源消息级每日分时解析、源原单追踪、结算/撤销/待复核/整期删除及完整解析DSL。
- `GET /api/admin/data-management/status`仅保留旧快照兼容；当前数据管理使用上述资源接口。`/api/admin/order-statistics`、`/api/admin/issues`、`/api/admin/audit`：只读本地视图，未知来源不伪装为零值。订单追踪及每日快捷任务统计由后台浏览器 14/14 流程、每日任务服务 smoke 10 项覆盖；源站统计/追踪 API 的实际运行语义仍未核验。
- 本轮后台隔离 HTTP smoke：80 项；审计服务专项 32 项；Playwright 管理后台 12/12；日期和手机样式调整后审计专项再跑 3/3；前端单元 79/79、138 模块生产构建通过。验证范围只涵盖本地重建。

## 后续要完成后台等价所需

1. 可验证的源站管理员测试身份及各角色授权范围。
2. 每个静态端点的非空真实 GET 响应、错误响应和分页契约。
3. 对写接口，需单独确认测试数据/期次并能回滚，然后在权威账本验证状态；目前没有据此执行源站写操作。
4. 遥测、日志包、解析测试与结算依赖的真实服务/客户端组件和数据库结构。

缺少这些证据的模块保留明确边界；本地可写实现不作为源服务运行证据，不用模拟结果宣称源后台复刻完成。
