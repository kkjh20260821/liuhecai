# 解析过程、原文修改与核对事务

后续更新：[解析展示](quick-trace-display-implementation.md)和[真实解释候选](quick-interpretation-search-implementation.md)已补齐字号/公式/兼容记录及有界单字删除搜索。下文未覆盖项属于首次交付时的范围；当前仍不宣称完整源词库、所有直接别名或非零财务等价。

更新：2026-11-24。本模块已接入本地 Vue/webman。整体网站仍为阶段交付；下列运行证据、静态界面契约和本地实现选择分别说明。

## 页面和功能

- 统计明细的文本订单新增“过程”，在当前页面打开弹层。自动试算，允许改字、恢复原文、查看分段/重复号码/未决片段/汇总；没有保存按钮，不修改单据。
- “修改原文”使用独立模式，标题“新解析器重解析”。原文变化即作废旧试算；新试算完整通过后才能保存，同一原单拆出的全部玩法/地区在一个事务内更新。
- 桌面弹层上限 760px、86dvh；移动端占满视口，内容内部滚动。关闭、Escape、遮罩关闭、Tab 焦点循环和关闭后恢复焦点已实现。
- 附言只接受当前原文中完整、独立的 `UNCLASSIFIED_BOUNDARY_TEXT` 候选。偏移为 UTF-16 半开范围；emoji、CRLF 和重复号码不会被 trim 后错误定位。附言勾选后必须重新试算；普通“过程”仍只读。
- ERROR 单的文本确认接口已实现并以专用 fixture 验证。当前失败快捷任务尚不会生成 ERROR 单，源站普通“过程”也没有可达的确认写入口，因此没有擅自在该只读弹层添加入单按钮。

界面依据 [15 段 UI 契约](./quick-trace-ui-contract.md) 和 [快捷解析契约](./quick-parse-contract.md)。原站没有独立 trace 路由，未增加伪造路由。本地“修改原文”增加先试算再保存的校验步骤，不能宣称这个步骤已在原站写入实测。

## 新增源站观察

沿用已有 2 条 trace，新增 11 条只读请求，共 13 条：

- [混合/边界/重复/拖头/生肖/地区](./evidence/quick-trace-boundaries-live-20261124.json)：7 条。
- [附言精确匹配与拒绝](./evidence/quick-trace-annotations-live-20261124.json)：4 条。

采集器 `tools/research/probe_quick_preview.mjs` 仅允许登录、当前期、preview、trace 和退出本次会话；未提交源站任务、订单、修改或确认。凭据只通过进程环境输入。回放样本在 `quick-trace-boundaries.json` 与 `quick-trace-annotations.json`。

关键实测：

| 输入 | 源站结果 |
|---|---|
| 有效特码10 + 无效平码50 | `AMBIGUOUS`，`executable=true`，仅确认1注10；无效段金额不猜补 |
| 特码10 + 独立“辛苦了” | 同样保留10，附言为独立待核范围 `[10,13)` |
| 精确确认上述附言 | `CONFIRMED`、1注10，未决范围消失 |
| 附言文字不符或把无效投注标为附言 | HTTP400 `QUICK_BET_REVIEW_INVALID` |
| emoji + CRLF + 特码 | 原文UTF-16范围保留；未确认时特码从4开始 |
| 重复01、01、02各10 | 3注30，重复警告，不能去重 |
| 三中三01拖02、03、04各10 | 3注30 |
| 澳门特码10 + 香港平码20 | 2注30，独立地区字段 |

源站 trace 可以报告部分条目可执行；本地同样保留 `executable` 和已确认金额，但新增 `saveable`，仍有未决片段时拒绝修改持久订单。该限制是本地事务约束，不冒充源站保存策略。原快捷队列仍要求整单完整解析。

## 接口与代码

| 方法/路径 | 用途 |
|---|---|
| `POST /api/bets/quick/trace` | 只读试算；可附本地 `orderId` 绑定来源批次和版本 |
| `GET /api/bets/tema/{id}/items` | 归属校验后的条目回读 |
| `GET /api/bets/quick/text-review/{id}` | 本单历史附言确认记录 |
| `PUT /api/bets/quick/text-review/{id}` | 仅 ERROR 单确认原文和附言 |
| `PUT /api/bets/tema/{id}/save-modification` | 原文修改，整体来源批次替换 |
| `PUT /api/bets/tema/{id}/reparse-source` | 整体来源批次替换 |
| `PUT /api/bets/tema/{id}/reparse` | 单单重解析；多单来源批次拒绝此路径 |

写请求须携带本地 `traceCheck`，可附 `requestId`（前端生成且响应丢失时保留），无 requestId 时以 traceCheck 为幂等键。`traceCheck` 不是源站 previewCheck 算法：绑定当前原文、候选附言、解析器版本、业务员配置、期次目录、owner、全部来源单快照。写入锁内再次复算，旧试算、跨账号、关盘、换期、非允许状态、只修改半批次、未决片段和不同内容重用请求均被拒绝。

代码：

- `backend/app/support/QuickTraceService.php`：保留原文范围、已识别/未决段、附言校验、金额与试算身份。
- `backend/app/support/OrderReviewService.php`：归属、来源范围、事务替换、前后快照、幂等回执、确认记录。
- `backend/app/controller/ApiController.php`：上述接口路由和认证。
- `frontend/src/components/QuickTraceDialog.vue`、`OrderList.vue`：弹层、列表入口和数据刷新。
- `backend/database/migrations/006_order_reviews.sql`：`order_revisions`、`order_text_reviews`、`order_review_receipts` 三张规范化目标表。006交付时累计34张规范化表，加 `app_state` 和迁移表共36张；007加入订单操作后当前为36/38张；运行API仍使用JSON/MySQL `app_state`，没有声称已接入规范化repository。

同一JSON锁或MySQL事务写入替换订单、历史快照、附言记录、请求回执及任务的当前订单链接；拒绝时均不变。原始任务的 rawText/金额表示初次任务回执，历史变更从订单/审计读取。没有重写历史回执为当前金额。

## 验证和回放

```powershell
Set-Location D:\liuhecai\backend
php scripts/quick-parser-golden.php
php scripts/quick-task-smoke.php
php scripts/quick-trace-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:quick
npm test
npm run build
```

实测结果：

- 原 preview 金标58/58、任务存储18项保持通过。
- trace/审核70项：含12条源站响应的核心金额/状态投影、UTF-16、附言防陈旧、归属、两单整体替换、并发版本、关盘和回执丢失重试。
- 浏览器6/6：既有3流程+过程/附言只读、混合修改/响应丢失、并发修改3流程。附加2条视觉回归验证390×844全屏弹层并重拍视口截图。
- 独立MySQL8.0.43的13项：外键/唯一/范围/操作约束、跨连接回读、原子提交、陈旧拒绝与回滚；`006` APPLIED后重跑SKIP，36表。测试后恢复app_state，并正常关闭33307验证实例，未改系统MySQL80。
- 前端13项单元、生产构建、51个app/config/scripts PHP文件语法检查通过。

日志：`docs/verification/quick-trace-service-tests.txt`、`quick-review-mysql-tests.txt`、`quick-review-migration.txt`、`quick-browser-tests.txt`、`quick-trace-browser-visual-tests.txt`。截图：`local-quick-trace-desktop.png`、`local-quick-trace-mobile.png`。

现有更新预览 [http://127.0.0.1:5175/sales](http://127.0.0.1:5175/sales) 已重启8790后端加载本模块，继续使用 `runtime/preview-sse-20261124.json` 副本。入口 `local-demo-gate`，账号 `demo@example.test`，密码 `ChangeMe_12345`。输入 `特码 01 各10` 换行 `平码 02 各20`，待入单后点“过程”；关闭，再点“修改原文”改金额、试算、保存，可核对两张单一起更新。主 `storage/state.json` 仍为28单、12业务员、2反馈，本轮测试未写主数据。

新部署使用 [部署说明](./deployment.md) 的默认5173/8787；MySQL需先迁移再重启worker。回退时先停止写入，备份完整状态（含 `orderRevisions`、`textReviews`、`orderReviewReceipts`），保留006新增表和审计；不要删除新记录来模拟撤销。

## 明确未覆盖部分

- 六肖/七肖包额已在 [生肖包额模块](./zodiac-package-implementation.md) 实现；原13条trace现全部核心投影通过。新增分摊trace的规范命令、金额和UTF-16来源也已核对。
- 本地没有恢复完整词法tokens、归一化编辑、解释候选搜索、其他包额语法和复杂预处理范围映射；`interpretationSearchComplete=false`。会影响原文的预处理规则暂不允许通过trace保存。
- 源站确认前置emoji后可能把clause范围扩成整个原文，本地仍指向实际投注片段；canonicalCommands的逐条分组和部分selector细节也不保证逐字段一致。原13条通用验证只比较状态、可执行注数、金额及拒绝码，不是完整trace JSON等价。
- 原站的非空订单修改/ERROR确认写行为尚未执行，服务端事务和审计属于重建设计。插入/删除已在 [订单操作模块](./order-actions-implementation.md) 实现；结算冲正、OCR、全自然语言和多账号组织仍未完成。

订单操作模块联动：重解析淘汰的旧组现在保留DELETED记录，不再直接移除；历史回执能区分REMOVED与MISSING。来源批次已有整单/子项删除时，保存原文前明确提示会重新生成条目，必须传 `acknowledgeSourceDeletions:true`；只读过程不恢复订单。这些属于本地一致性设计，源站恢复策略尚无运行证据。

最新验证（生肖包额更新后）：原文核对74项、专项26项、快捷浏览器7/7、订单浏览器4/4，预览73/73。旧70项/12条投影数字为首次交付记录；完整日志与当前限制见生肖包额模块。
