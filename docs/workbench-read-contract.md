# 工作台刷新签名契约与本地覆盖

2026-11-26核对增量：空body repair已纠正为只读文字建议；关联case/order与order/image读取、左右栏原图核对及显式人工确认见[本轮交付](./image-review-implementation.md)。此前将空body请求作隐式入单的描述已被本轮替代。源模型与微信采集仍未知。

2026-11-26图片增量：本地图片收件箱已有实际数据，`workbench-read/images` 现返回其账号摘要字符串，替换下文历史503实现。Windows可配置真实OCR，支持排队/处理/待修复/已入单、人工修复与关联订单；未配置引擎仍保留原图和手工路径。微信采集/register/receipt-failure及源OCR模型仍未知。现行行为与验证见[图片模块](./image-ocr-implementation.md)。

## 新发布资源证据（2026-11-26）

当前可公开读取的 `https://www.dafuhao.co/` 返回 HTML 200，引用新的 `index-NHwpJoMY.js`。先完成了未登录静态抓取（HTML 及其引用的 63 个 JS/CSS 文件），随后使用题目提供的测试账号进行只读 HTTP 登录和 GET 回读；未提交源站表单、下注、删除、支付、导出或上传。静态资源的完整内容与每个文件的字节/hash 见 [`live-assets-2026-11-26/manifest.json`](./evidence/live-assets-2026-11-26/manifest.json)，认证回读快照见 [`source-runtime-snapshot-2026-11-26.json`](./evidence/source-runtime-snapshot-2026-11-26.json)。与先前存档资源字符串比较，新发布 bundle 多了两个 GET 路径：

- `GET /api/bets/workbench-read/orders?lotteryCode&issueNumber&salespersonId?`
- `GET /api/bets/workbench-read/images`

调用者在 `SalesView-CYGQki3z.js` 中将 orders 回执当作轮询签名消费：要求 `revision`、`access`、`rule`；只读取 `access.viewLimit`（如果它有值），比较访问签名/规则签名变化以决定是否刷新订单工作台。它不直接展示该响应对象。图片 stamp 被传给客户端缓存判断；图片队列数据仍另由 `/api/bets/quick/image-cases` 读取。只读 HTTP 回读已证实当前账号 `viewLimit=1888`，`displayScope` 含澳门 `2026329`、香港 `2026124`，`GET /api/bets/workbench-read/images` 返回非空 stamp。这些值是该次账号/时间窗口的运行证据，不应写死为所有账号规则。

逐字符串差异和新资源 identity 见[`release-api-diff.json`](./evidence/live-assets-2026-11-26/release-api-diff.json)。不将缺失的旧 `/api/health/order-route` 当成当前仍发布的接口。

## 本地实现

### `GET /api/bets/workbench-read/orders`

新增 `WorkbenchReadSnapshot` 的 owner-scoped、GET-only 快照。接受 `lotteryCode`、7 位 `issueNumber` 与可选 `salespersonId`，仅检索当前登录账号的订单，并校验仍为当前期。它返回稳定的 `revision`、`access` 作用域签名和 `rule` 配置签名，供轮询页面检测变化。订单读取和权限复用现有账号隔离、`BusinessAccess`、`OrderLedger` 与 `OrderQuery`。

源站认证只读回执已实测包含 `access.viewLimit=1888`、`membershipPeriod` 与 `displayScope`。本地接口现从当前账号的有效套餐绑定快照解析 `access.viewLimit`，未绑定历史账号返回 null；独立导出额度不再决定查看上限。实现和回归见[订单查看上限](./order-view-limit-implementation.md)。同时返回由本地期次目录计算的 `displayScope.macauIssue` / `displayScope.hongKongIssue`。若本地账号没有绑定查看上限，不伪造数值。回执带 `scope.source=local app_state` 和 `readOnly=true`。当前期变化返回 409，扩展参数返回 422，匿名请求返回 401。

期次接口另兼容发布资源的 `GET /api/current-issue?lottery=macau|hongkong` 查询别名；本地前端原有 `lotteryCode` 查询保持不变。新增字段只是目录中已有状态/期号的只读投影，未接入实时开奖源。

只读快照用现有本地接口字段拼出变化摘要，签名纳入：所有当前期/业务员范围内保留订单的完整 `viewRevision`、对应业务员配置、已发布本地解析规则身份、期次生肖配置、账号与读取范围及当前额度。页面不接受由客户端传入的 revision，服务端每次在当前数据上重算；测试验证订单变化改变总签名，玩法赔率/返水配置变化同时更新配置签名与总签名，静态数据重复读取则签名稳定。摘要不证明源站 `revision` 字段相同算法或互操作。

### `GET /api/bets/workbench-read/images`

源站认证只读回读返回 `code=0` 的非空图片 stamp；它只证明客户端缓存失效信号，不证明图片列表、原图内容或 OCR 成功。本地现在有真实留存/处理的图片案例，返回这些账号范围案例及其订单状态的sha256摘要字符串；无案例时也是确定的空集摘要。它不代表微信采集或源stamp算法。

### 图片案例路径族

当前 bundle 还构造了 `/api/bets/quick/image-cases` 及其 `register`、`receipt-failure`、`{id}`、`{id}/image`、`{id}/order`、`{id}/recognize`、`{id}/repair` 路径，状态枚举包括 `WAITING_IMAGE`、`RECEIVED`、`OCR_QUEUED`、`OCR_PROCESSING`、`REVIEW_REQUIRED`、`OCR_FAILED`、`RESOLVED`、`ORDER_REMOVED`、`REVOKED`。这些静态字段证明了客户端工作流，但没有证明源站后端成功 schema、OCR引擎或账本写入。

本地已实现窄范围的粘贴/拖入原图留存：`POST /api/bets/quick/image-cases` 接受单张 PNG/JPEG/WebP/GIF（最大20 MiB），以账号分区保存原图并生成 `RECEIVED` 待核对案例；列表、详情和 `{id}/image` 只允许所属账号读取。`sourceKey` 重试幂等，声明 MIME 与文件签名必须匹配。Vue 弹窗显示原图并明确要求手工转录，再复用现有快捷预览/录单流程；这是未配置引擎的保留路径；配置Windows引擎后可自动识别并入单，详见最新图片模块。

`GET /api/bets/quick/image-cases`、`GET /api/bets/quick/image-cases/{id}` 和 `GET /api/bets/quick/image-cases/{id}/image` 以及 `POST /api/bets/quick/image-cases` 是当前本地已实现端点。新增 `{id}/recognize` 重试、`{id}/repair` 人工/原文修复和 `workbench-read/images` 实际数据摘要。`register`、`receipt-failure`、`{id}/order` 的源响应映射仍未接入；本地关联订单通过案例orderIds及现有订单详情回读。

代码：`backend/app/support/WorkbenchReadSnapshot.php`、`backend/app/controller/ApiController.php`。隔离 `playwright.quick.config.js` 读取回归证明 owner 当前期签名可读、插单造成 revision 更新、规则签名保持不变、匿名/错误期/额外参数/方法与图片不可用各走明确响应。

## 尚未覆盖

- 原站 `/api/bets/workbench-read/images` 已实测 stamp 回执，但完整字段、权限边界、缓存版本策略以及对应图片数据读取契约仍未知；本地已提供账号隔离的案例摘要 stamp，仅作为缓存失效信号，不宣称与源算法互操作。
- 源站 `/api/bets/quick/image-cases` 非空回执及其最终账本效果仍未知。本地粘贴原图已支持Windows真实OCR、关联订单与人工修复；桌面微信文件源、源模型等价及客户端失败回执仍未接入。
- 未实测源站新增 endpoints 的权限、非空响应或最终订单账本效果。
