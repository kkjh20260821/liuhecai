# 快捷原文解析与任务入单

更新：2026-11-24。已实现源站主页面的“快捷统计 → 预览 → 持久任务 → 单据回读”路径。本轮新增 **58 条源站真实预览**，覆盖 29 子玩法；没有向源站提交任务、订单、审核或结算。初次独立 trace 的2条响应也已保存；后续已交付trace/原文修改和订单操作，最新进展见文末。

## 证据与输入范围

2026-11-25新增数量词与全角数字：三个系统计价词、全角0–9、原文范围及归一化编辑已接通。新增9条preview、2条trace，原73条preview回归仍通过（累计82条）；新专项30项、快捷浏览器8/8。完整代码、部署与限制见 [后续模块](./quick-normalization-implementation.md)。

原站发布脚本契约见 [快捷解析与审核说明](./quick-parse-contract.md)。运行响应位于 `evidence/quick-preview-live-20261124.json`、`quick-preview-categories-live-20261124.json`、`quick-preview-rules-live-20261124.json`、`quick-preview-boundaries-live-20261124.json`；trace 为 `quick-trace-live-20261124.json`。此次直接 HTTPS 接口可达，Windows 已打开浏览器控制仍拒绝访问。所有登录凭据仅由采集进程环境传入，脚本/证据不保存密码或认证 Cookie；采集结束只退出本次创建的会话。

当前支持：29 个显式玩法名；特码缺省玩法；逗号/空格号码；逐组“各金额”或“金额元”；多行/分号；同一行不同金额；普通组合和“拖”；生肖/尾数及已观察快捷属性；澳门/香港显式地区；混合玩法/地区；小数金额、重复单码及拒绝超范围。可直接试用：

```text
特码 01 02 各10
平码 03 各0.1
三中三 01拖02 03 04 各10
二肖连 马 鼠 牛 各10
四不中 01 02 03 04 05 各10
香港 特码 06 各20
```

已实证的重要差异：

- 手动不中表单要求恰好 N 码；快捷原文允许复式，例如四不中 5 码得到 5 组。两个入口分别实现。
- 单码重复保留（01、01 为两注）；生肖选择保持输入顺序，不按 Unicode 排序。
- 显式“特码 01 02”解析为 01 号金额 2；没有玩法名的“01 02”被拒绝。
- 源站“各-10”视为分隔符后的正金额 10；本地在同一“各”语法位置保持该观察结果。普通手动金额仍拒绝负数。
- 源站预览中二全中的名称是“二中二”，特串是“特碰”；本地预览保持这些别名，内部玩法键保持统一。
- 源站 quick 地区码为 `HONG_KONG`，本项目既有账本键是 `HONGKONG`；在 quick 边界显式转换。
- `previewCheck` 是不透明字符串。本地根据规则版本、配置版本、业务员、原文与结果生成 SHA-256；不声称还原源站哈希算法。

58 条匹配是**给定样例和当时业务员配置下**的语义及金额对照。金标脚本用源站响应中的赔率/返水配置建立独立测试夹具；没有把该账号的参数覆盖到本地演示默认值。该阶段未证明完整自然语言语法、套餐/额度影响、金额分摊、宣告总额、附言审核、同义词全表或OCR；后续仅补齐下文指明的附言与生肖分摊范围。复杂排除预处理规则当前明确返回未验证错误；普通文字替换可执行。不支持的片段返回失败，不能把已覆盖样例当作所有原文都能正确理解。

## 代码与接口

| 文件 | 实现 |
|---|---|
| `frontend/src/components/QuickEntry.vue` | 快捷统计、Enter 提交、自动识别开关、香港确认、任务队列、失败提示、750 ms 回读、相同请求重试 |
| `frontend/src/views/SalesView.vue` | 替换旧解析占位弹窗，任务完成后刷新订单 |
| `backend/app/support/QuickParser.php` | 无写入预览、语法解释、组合与金额、A/B 参数、混合分组和不透明校验 |
| `backend/app/support/QuickTaskService.php` | 任务接收、身份范围、请求幂等、处理阶段、配置/期次重验、原子订单与回执 |
| `backend/app/support/Bootstrap.php` | webman 启动时安装 500 ms 队列处理定时器 |
| `backend/database/migrations/005_quick_tasks.sql` | 规范化目标 `quick_tasks` 与 `quick_task_orders`；当前运行仍使用 app_state/JSON |

接口：`POST /api/bets/quick/preview`；`POST /api/bets/quick/tasks`；`GET /api/bets/quick/tasks`；`GET /api/bets/quick/tasks/{taskId}`。全部要求业务会话。字段按契约传递完整原文、sourceBatchId、来源彩种/期号、原始文本校验和 previewCheck。当前网页整单入口要求 sourceOrder/sourceValidationOrder 为 0，来源文本与原文一致；未冒充客户端拆段协议。

## 持久化与恢复规则

每个状态转换单独提交：`PENDING → PROCESSING → PREVIEW → SUCCESS/FAILED`。后台每次处理一个任务阶段，重启从持久状态续跑。多 worker 通过 JSON 排他锁或 MySQL `SELECT ... FOR UPDATE` 串行提交；最终阶段先验证所有分组，才一次写入全部订单与成功回执。混合任务按“地区+玩法”生成多个本地订单，orderIds 保留全部 ID；此分组与阶段安排属于本地实现，源站任务写入响应尚未实测。

相同账号同 taskId 同 payload 返回原回执；不同 payload 返回 409。网络接收响应丢失时前端保留原输入和原 taskId，重试不会新增订单。当前普通网页在本次页面生命周期保留未确认 intent；整页关闭后的未发送草稿恢复尚未实现。已接收任务可在刷新后查询。

预览成功时必须复核 previewCheck；原站网页预览失败仍尝试入队的分支也保留，未解析文本形成持久 FAILED 提示。未提供校验的任务在首次成功解析时固定本地 resolvedCheck，最终提交再次校验。原期次变化、任一目标市场关盘、配置变化或业务员删除都会拒绝入单。任务失败不写任何订单。失败提示的“移除”只影响当前页面显示，不删除后端任务。

当前每账号最多 50 个未完成任务；列表返回最近 100 条。终态记录未自动清理。500 ms 定时器和这些数量是本地实现参数，未声称与源站服务端相同。`QUICK_WORKER_ENABLED=false` 可停用本进程的队列处理，默认启用；排队工作只有在对应状态存储的 worker 运行时继续。

## 验证与重放

```powershell
Set-Location D:\liuhecai\backend
php scripts/quick-parser-golden.php
php scripts/quick-task-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:quick
npm test
npm run build
```

- 源站金标：**58/58**，29 个不同 playCode；比较选号、组合、金额、参数、返水、地区、期号和归一化原文。只跳过不可移植的源站 previewCheck 值。
- 隔离任务存储：**18 项**，含持久阶段续跑、混合事务、配置变化、换期/关盘、幂等、回执范围、精确金额。
- 原有业务 HTTP：在新的隔离 webman 实例 **65 项通过**，覆盖手动录单、配置、订单回执、反馈、设备及权限；另外验证 malformed 彩种/开关/业务员参数返回 400/422，而非内部异常。
- 浏览器：**3 条**，覆盖混合玩法真实落单、失败队列、刷新持久化、响应丢失重试、香港取消后再次确认、混合彩种分离和 390px 布局。
- MySQL 8.0.43：`005` 首次 APPLIED、重跑 SKIP；**12 项**结构约束、跨连接任务/订单、幂等与事务回滚验证通过。累计 31 张规范化目标表，加状态/迁移共 **33 张**。测试恢复 app_state 原状态并正常关闭独立 33307 实例；原有 MySQL80 服务未改动。

证据：`verification/quick-parser-golden.txt`、`quick-task-smoke.txt`、`quick-business-regression.txt`、`quick-browser-tests.txt`、`quick-mysql.txt`、`quick-migration*.txt`、`local-quick-tasks-mobile.png`。

浏览器测试自动建立 5174/8789 服务和新 `verification-browser-quick-*` 状态，不访问源站、不依赖其他测试数据。与管理员/反馈浏览器测试顺序执行。

## 部署与当前差异

安装/运行见 [部署说明](./deployment.md)。MySQL 先 `php scripts/migrate.php`；已有 worker 必须重启加载新的 Bootstrap 和控制器。JSON 模式按需创建 quickTasks，既有订单不重写。MySQL 当前实际读写 app_state，新增规范化表只是已验证的后续落库设计。备份包含配置、状态和附件；回退版本时不要让旧代码继续消费新队列，先停 worker 并保留原快照。

后续已交付过程弹层、附言范围核对接口和原文修改/重解析事务，见 [过程模块](./quick-trace-implementation.md)；快捷浏览器累计7条通过。插入/删除已在订单操作模块交付。仍未实现：图片/OCR、未覆盖的自然语言及其他包额语法、完整结算与资金结果、多账号组织账本。原站服务器 parser_version、任务内部事务、权限范围和后台规则编辑仍待进一步实证。

本次生肖补充：preview对照累计73/73；已核实一肖/2至5肖连简写、六肖/七肖包额，准确保留重复生肖和分摊余分。旧的六肖trace现已通过，最新trace采集累计14条。26项专项服务与7条快捷浏览器流程通过，详见 [生肖包额实现](./zodiac-package-implementation.md) 和 [源站契约](./zodiac-package-contract.md)。
