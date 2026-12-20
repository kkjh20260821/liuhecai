# 后台订单统计（本地只读快照）

## 来源与边界

发布的后台资源静态显示“订单统计”包含错误单分析、按日统计、当期解析质量、历史来源和原单追踪。页面/请求字段梳理见[`订单统计契约`](./admin-order-statistics-contract.md)。原站没有可用的后台身份或成功接口响应可用于验证这些接口的运行行为。本地已实现三块明确标注的只读功能：**已保存订单快照**、**留存订单证据追踪**与**本地快捷任务活动统计**，均不声称与源站解析/接收消息统计等价。

本地快照页按“全部彩种 / 澳门 / 香港”筛选当前状态快照，汇总已保存且未删除订单总数、已知金额、状态、玩法和来源，并展示最近三期的订单分类。它不读取聊天内容、不推断解析引擎、中奖/返水/结算结果；缺少金额的订单保持未知。UI明确写“本地只读”。

新增单据追踪子页，仅按账户、业务员和订单原文片段搜索当前本地仍保留的最近三期订单，最多 30 条；详情可以列出关联快捷解析任务中实际保存的状态历史及本地订单时间。未持久化的微信消息、图片识别、发送者、创建人和规则版本均显示“未采集”，而不是伪造为不存在；结算/源平台状态未核验。该子页只读，搜索不会重新解析或入账。

## 接口

`GET /api/admin/order-statistics?lotteryCode=ALL|MACAU|HONG_KONG`

- 仅独立管理员会话可读取。
- 仅接受 `lotteryCode` 参数，非法彩种或任意扩展范围参数返回 422。
- 跨 `app_state` 主订单与账号分区扫描，但仅面向本地演示存储，不代表平台后台权限组织树。
- 响应的 `scope.settlementVerified=false`；金额、销量与状态是本地数据投影。
- 不增加表或迁移；GET-only、无写副作用。

本地追踪扩展端点（均要求独立超级管理员会话，且只读）：

- `GET /api/admin/data-center/owners`：用于追踪账户选择器；仅返回公开账户标识/显示名称。
- `GET /api/admin/order-statistics/trace/salespeople?ownerUserId=…`：返回该账户当前保存的业务员列表。
- `POST /api/admin/order-statistics/trace/search`：仅接收 `{ownerUserId,salespersonId,rawText}`；匹配留存订单原文，忽略空白差异，限定最近三个有订单的期次和最多 30 条结果。
- `GET /api/admin/order-statistics/trace/{orderId}?ownerUserId=…&salespersonId=…`：返回本地订单、同批次数量、显式关联的快捷任务和本地时间线。响应标记 `scope.source=local app_state`、`readOnly=true`、`settlementVerified=false`，并提供 `evidenceAvailability` 防止把未接入的数据误解成零条真实来源。

本地每日快捷任务统计扩展端点：

- `GET /api/admin/order-statistics/local-task-activity?day=YYYY-MM-DD&region=ALL|MACAU|HONG_KONG&interval=10|30|60`
- 只聚合任务实际持久化的创建时间与当前状态；仅对关联仍保留订单能证明的单一市场归类。未归类/跨市场任务留在 ALL，不猜地区。
- `summary.parseDurationP*Ms` 只来自 `QuickTaskService` 在实际运行 `QuickParser::parse` 时用单调时钟采集的执行时长样本；历史未采集样本仍然缺失，不补零、不用排队时长推算。该统计不是微信消息量、源站引擎质量或整日覆盖数据。
- 无任务日期返回 `available=false` 空状态语义及局部覆盖标志，不表达外部消息量为零。

代码：`frontend/src/views/AdminView.vue`、`frontend/src/components/AdminOrderTraceView.vue`、`frontend/src/components/AdminDailyTaskActivity.vue`、`backend/app/controller/ApiController.php`、`backend/app/support/AdminOrderStatistics.php`、`backend/app/support/AdminOrderTrace.php`、`backend/app/support/AdminDailyTaskActivity.php`、`backend/app/support/QuickTaskService.php`。

## 验证

- `php scripts/admin-daily-task-activity-smoke.php`：10 项本地服务断言通过，覆盖最近时区日期、受限间隔、窗口缺省、任务状态、实测时长分位数、子账号隔离、单市场/跨市场归属与非法筛选。
- `cd frontend && npm run test:admin`：14/14 浏览器测试通过，含本地追踪及每日任务统计页面的认证/彩种筛选/样本耗时/空态/窄屏流程；Webman 与 Vite 使用隔离 Playwright 状态。
- `cd frontend && npm run build`：172 modules，通过。
- 既有 `php scripts/admin_smoke.php` 63 项隔离 HTTP 断言记录见 [`admin-runtime-status-http.txt`](./verification/admin-runtime-status-http.txt)；该旧专项不包括新增追踪端点，新增端点由上述浏览器 HTTP 流程验证。

## 尚未实现

源站发布页面的真实运行监控、接收消息级每日分时图表、错误质量图表与多维过滤、可重算的当期原单统计/结果复用、微信/OCR/接收入库遥测仍未实现。本地每日页只统计现存快捷任务并呈现新增实测解析函数时长，不能等价为源每日统计。追踪子页只能从本地订单和明确关联的快捷任务重建有限证据，不等价于源站追踪。需要源端实际响应、权限范围和脱敏测试数据后，才能进一步实现上述功能；不得把本地快照或追踪/任务统计当成后台统计全功能完成。
