# 手动录单、快捷任务与回执契约

调查日期：2026-11-24。本文供 Vue/webman 重建使用，区分页面实测、发布前端的请求构造、尚未验证的服务端行为。没有提交订单或执行结算；源站响应结构中尚未取得的字段不补写为事实。

来源为 [静态摘录](./evidence/manual-contracts-static.json) 中两份发布文件：`index-DjsMS4mC.js`（API 包装器，简称 I）与 `SalesView-C6eaJyV4.js`（页面与恢复逻辑，简称 S）。所有位置为从 0 起算的 UTF-16 字符偏移，不是 UTF-8 字节或行号。摘录保存文件哈希、范围及原文，可离线复核；复用前期 REA 分析 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的同一资源集。

## 1. 可见行为与玩法例外

实测位置：`/sales` → 管理员/补货。当前澳门期号 `2026327` 是观测上下文，不是重建时的固定常量。测试输入仅用于表单预览，金额没有提交。

| 场景 | 输入 | 页面结果与证据 |
|---|---|---|
| 连码三中三普通 | 01/02/03/04 | 4 组：[57](./evidence/57-lianma-normal-preview.txt) |
| 连码二全中普通 | 01/02/03/04 | 6 组：[58](./evidence/58-lianma-two-preview.txt) |
| 连码三中三拖头 | 1 胆 01、3 拖 02/03/04 | 3 组：[60](./evidence/60-lianma-draghead-valid.txt) |
| 拖码改为胆码 | 上一状态把 02 改选到胆码区 | 2 胆、2 拖、2 组，02 不再出现在拖码中：[61](./evidence/61-lianma-draghead-transfer.txt) |
| 切换子玩法 | 有选号与金额时，三中三 → 二全中 | 选号、金额清空，保留拖头模式：[62](./evidence/62-lianma-play-switch-reset.txt) |
| 四不中超量选择 | 普通模式先选 01–04，再点 05 | 保持已选 4/4，提示“最多选择 4 个号码”：[63](./evidence/63-buzhong-selection-limit.txt) |
| 四不中普通预览 | 01–04、单注金额 10 | “确认组合下注”中显示 1 注、10.00，列出同一四码组合：[64](./evidence/64-buzhong-normal-confirmation.txt) |
| 四不中拖头预览 | 胆 01、拖 02/03/04、金额 10 | 显示 1 注、10.00；说明采用胆码与拖码的并集：[65](./evidence/65-buzhong-drag-confirmation.txt) |

64、65 中只打开提交前预览，随后选择“返回修改”；没有点击“确认下注”。结束后恢复三中三拖头空表单：0/3、0 组、金额为空。

**“不中”与连码的算法不同。** S `Ad`@106562 / `jd`@106634 / `Ld`@107213 表明：对于选 k 个号码的不中玩法，普通模式只在恰好 k 码时为 1 注；拖头模式要求 `0 < 胆码数 < k` 且胆码与拖码合计 k 码，结果也是 1 注。连码、生肖连、尾数连才按普通 `C(n,k)` 或拖头 `C(拖码数,k−胆码数)` 计数。四不中已实测，五至十五不中的同一分支目前仍为静态依据。

S `Kd`@108213 / `qd`@108499 将一个号码移到另一选择区时，会从原区删除；不能通过两个独立复选列表重复计入。`Rd`@107530 切换大类会回到普通模式并清空；`zd`@107681 切换子玩法仅清空；`Wd`@108122 切换模式也清空。最后两项与已保存切换观察对应，全部分类组合仍需逐项验收。

## 2. 手动提交请求

公共字段由 S `pd`@102779 构造：`requestId`、`salespersonId`、`lotteryCode`、`issueNumber`。当前管理员补货采用 `salespersonId:null`；普通业务员传选中记录的 ID。请求不包含客户端自行提交的赔率、返水或占成，配置来自玩法上下文；服务端的最终快照过程尚未验证。

| HTTP / 路径 | 附加字段 | 前端来源 |
|---|---|---|
| `POST /api/bets/tema` | `items:[{number,amount}]`；number 为数值 | I `Qs`@82745；S `Lr`@72137、`xr`@39387 |
| `POST /api/bets/manual` | `playCode, items:[{selection,amount}]`；selection 为字符串 | I `$s`@82856；S `Sd`@105131、`_d`@103512 |
| `POST /api/bets/manual/combination` | `playCode, mode, selected, heads, tails, unitAmount` | I `ec`@82969；S `vd`@103709、`tf`@109727 |
| `GET /api/bets/play-context?playCode=…[&salespersonId=…]` | 读取当前玩法配置；null 的业务员不添加查询项 | I `Zs`@82583；S `vu`@96063 |
| `GET /api/bets/tema/context[?salespersonId=…]` | 特码配置专用包装器存在；本次没有在 SalesView 中找到其直接导入 | I `Xs`@82489；不把存在包装器当作当前页面必定调用 |
| `GET /api/bets/manual/submissions/{requestId}` | 请求 ID 编码为路径段，`cache:no-store` | I `tc`@83094；S `bi`@59066 |

这里 GET 是公共请求包装器默认方法的静态解释，并非本次抓取成功流量。完整通用响应/认证约定见 [静态分析](./static-analysis.md)。

`/manual` 中：平码 selection 是未补零的号码字符串，例如 `"1"`；平特尾是 `"0尾"` 等分类名；平特肖是当前生肖配置中的名称。S `_d` 只收集有限且大于 0 的金额，`xr` 还跳过被杀码的号码。不能把源码的 JavaScript `Number` 处理直接等同于服务端允许的金额精度、舍入或最大限额。

组合请求的 `mode` 为 `NORMAL` / `DRAG`。普通模式传 `selected`，`heads/tails` 为空；拖头传 `heads/tails`，`selected` 为空。号码组合使用字符串，生肖/尾数使用对应分类名。字段由当前选择构造，组合列表没有逐注扩展后发送。玩法名称与代码见 S `mu`@95508，二全中映射 `ER_ZHONG_ER`。

三个手动提交包装器和快捷任务包装器都接受一个确认标记参数；I `Vs`@81376 在该参数为 true 时加入 `X-DFH-Submission-Intent: confirmed`。恢复重发会传 false，从而省略此头；不能把该头当作登录认证或通用 CSRF 机制。

## 3. 校验、确认与清空时机

组合表单第一步“下注”对应 S `$d`@109344：检查金额、选择数量、组合上限 5000、7 位期号、生肖配置，然后打开 `rd` 预览。真正构造并发送组合请求的是后续 `tf`@109727。64、65 已实测预览状态。

`Fd`@106942 控制最终确认可用状态：不在提交、不在加载配置、有配置、玩法允许、组合数 1–5000、金额正数、期号符合 7 位格式。此处只证明前端限制；服务端必须另行校验身份、配置与当前期。

S `gd`@103175 在发送前检查香港相关确认分支、登录槽位、业务员、彩种、期号是否仍与输入一致（`md`@102888）。返回后也核对这些上下文。`bd`@104367 只有在当前输入仍与提交快照相同（`yd`@103900）时清空，避免较慢的旧响应清掉用户的新输入。

手动表单调用 `zl()` 刷新单据后显示成功提示，但本次没有实际响应与新单据可比对。后续验收至少需要请求回执、订单及子项、汇总三方一致；“弹出成功提示”不是独立的落库证明。

## 4. 网页与桌面恢复边界

S `Qr`@75557 开头在不存在 `window.dafuhaoDesktop` 时直接返回。只有桌面分支才安装手动恢复器 `bi`、快捷恢复器 `vi`、在线事件和 5 秒恢复检查。普通网页 `gd` 没有恢复器时直接调用 `hd`，不能把桌面持久草稿能力无条件标为网页已具备。

| 恢复行为 | 发布前端的具体处理 | 依据 |
|---|---|---|
| 本地持久草稿 | localStorage 前缀 `dfh:pending-manual-submission:v1:{上下文}:`；包含 payload、queuedAt、draft/sent、review | S `bi`@59066、`gi`@55059 |
| 原请求身份 | 复用原 `requestId`；比较输入时排除 requestId | `bi`、`yi`@58981 |
| 初次发送 | 标为 sent 后发送；10 秒等待限制；未知结果保留 | `gi`；`pi`@54826 |
| 积压限制 | 同彩种同一期未核对记录上限 50，达到时不再准备新单 | `gi`；`fi`@54820 |
| 回执存在 | 包装器解析后的数据为 `RECORDED` 或 `REMOVED` | `bi.find` |
| 回执不存在 | 数据为 `MISSING` 才返回 null，进入是否可重发检查 | `bi.find`；网络错误不能解释为不存在 |
| 重发条件 | 接单就绪检查成功，原彩种与原期号仍为当前值 | `bi.canReplay`；`Zr`@75416 |
| 切换独立账本 | 不直接自动重发；原单进入待人工核对状态 | `gi.recover('independent')` |
| 恢复发送 | 使用原 ID、省略 confirmed 头；已有回执则不发送 | `gi`、I `Vs` |

`bi.send` 要求返回数据具有正数 `id`，随后视为 `RECORDED`；错误 `BET_SUBMISSION_REMOVED` 映射为 `REMOVED`。未取得完整订单响应，不能由这个访问点推出所有字段。`Zr` 使用 `GET /api/health/order-intake`、`credentials:omit`、`cache:no-store` 检查 HTTP 成功。

S `hi`@54882 将无状态、5xx、401/408/425/429 以及 `ORDER_RECORDING_PAUSED`、`AUTH_CONTEXT_CHANGED`、`ORDER_REVIEW_REQUIRED` 视为保留/等待处理的类别。这是恢复流程的错误分类，不能据此断言服务端一定返回过这些错误。

## 5. 快捷任务契约

| 步骤 | 字段/行为 | 依据 |
|---|---|---|
| 预览 | `POST /api/bets/quick/preview`，`salespersonId, rawText, fallbackLotteryCode, autoRegionDetect` | I `Ks`@81842；S `Yr`@73035 |
| 入队 | `POST /api/bets/quick/tasks`，加入 `taskId, sourceBatchId, sourceRawText, sourceOrder:0, sourceValidationRawText, sourceValidationOrder:0, sourceLotteryCode, sourceIssueNumber, deduplicate:false, previewCheck` | I `Us`@81514；S `Yr` |
| 查任务 | `GET /api/bets/quick/tasks/{taskId}`；`cache:no-store` | I `Ws`@81632 |
| 刷新队列 | `GET /api/bets/quick/tasks[?salespersonId=…]` | I `Gs`@81736；S `ii`@77722 |

前端任务状态包括 `PENDING / PROCESSING / PREVIEW / SUCCESS / FAILED / CANCELLED`。`SUCCESS` 且有 orderId 才能被客户端观察为成功，列表渲染又是另一个状态（S `di`@53643）。数据库设计草案中的 `QUEUED/RUNNING/REVIEW/SUCCEEDED/FAILED` 是建议内部状态，若保留则需要明确映射，不能原样替换页面状态。

桌面重发要求原 `previewCheck` 仍与新预览相等且原期未变；只有 404 且错误码 `QUICK_BET_TASK_NOT_FOUND` 才把任务当作缺失（S `vi`@58147）。网页 `Yr` 的预览失败处理与桌面不同，不可笼统描述为任何预览错误都立即阻止入队；完整语法、校验 token 生成和服务端行为仍未知。

## 6. 实施验收与剩余缺口

- 已证明：表单选择、普通/拖头差异、四不中数量限制与确认预览、请求构造、桌面恢复分支及字符串状态定义。
- 尚缺：写接口完整响应、服务端幂等冲突、已删除回执、断线恢复真实执行、29 玩法结算、舍入和资金最终结果。原站真实数据库没有取得。
- 实施时应保留原字段、null 语义、区域/期次和上下文检查；数据库自行设计部分明确标记为重建设计。
- 原始资源、解析摘录与业务工程分开保存；本次脚本不加载执行目标模块，不发任何源站 HTTP 请求。

复核命令：

```powershell
Set-Location D:\liuhecai
node tools/research/manual_contracts.cjs
python tools/research/audit_inventory.py
```

首条命令校验两个源文件对照下载清单的 SHA-256，并验证每个摘录范围；需要本机现有 REA 安装所带的 `@babel/parser`，也支持从当前工程正常解析该依赖。第二条只做证据完整性，不是业务接口测试。
