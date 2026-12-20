# 订单删除、子项查看与插入

更新：2026-11-24。本模块已接入本地 Vue/webman，源站界面依据见 [订单操作契约](./order-actions-contract.md)。35 段发布资源摘录和调用绑定证明前端入口及请求形状；源站当前账户没有非空订单，未执行源站删除或插入，以下事务、排序和恢复策略属于本地实现。

## 页面与操作

- 业务员页支持整单、所选单、当前范围删除；“全选”只勾选已加载行。当前范围确认显示彩种、期号、业务员和未加载记录也会被删除的说明。
- 搜索或“只看错误单”开启时必须先勾选，避免将筛选结果误当作全部当前单。源站 current 请求没有传 ERROR 条件，本地没有复制这个范围歧义。
- 统计明细页只删除所选单；子项弹层为只读。业务员页可以删除子项，显示号码/选择、金额、赔率和返水。
- 删除子项后按整数分重算注数和金额，剩余子项 ID 不变；删除最后一项使整单退出有效列表和汇总。
- “插入”要求 `AUTO_PROCESS` 权限，标题为“在此订单下方插入”，输入最多 2000 个 UTF-16 单位。继承目标业务员和默认彩种，明确地区可拆组；新记录显示在目标下方，组内保持输入顺序。
- 提交超时保留请求键，可重试查回原结果；弹层支持焦点循环、Escape、遮罩关闭，提交中禁止关闭。回读失败显示错误，不把失败伪装成空明细。
- 刷新保留已加载页数及仍存在单据的勾选，切换业务员/彩种/搜索时清空选择。

## 接口与数据

| 方法与路径 | 主要请求字段 / 用途 |
|---|---|
| `GET /api/bets/tema/{id}/items` | 当前账号所属单据的子项与版本 |
| `POST /api/bets/tema/batch-delete` | `orderIds`、`expectedRevisions`、`requestId` |
| `DELETE /api/bets/tema/current` | `lotteryCode`、`issueNumber`、可选 `salespersonId`、`expectedViewRevision`、`requestId` |
| `DELETE /api/bets/tema/{id}` | 单单删除，版本与请求键保护 |
| `DELETE /api/bets/tema/{id}/items/{itemId}` | `expectedRevision`、`requestId` |
| `POST /api/bets/quick/{id}/insert-after` | `rawText`、`requestId`、`expectedRevision` |

`OrderLedger.php` 统一归属、有效状态、子项标识和回执判断；`OrderMutationService.php` 在同一 JSON 锁或 MySQL `app_state` 事务内写订单、`orderActions` 审计和 `orderActionReceipts` 回执。任一所选记录越权、版本变化、关盘或已结算时，整批拒绝。当前范围删除重试先回读原回执，不会删除后来新到的订单。

删除保留 `DELETED` 记录及审计；重复号码仍有不同子项 ID。已删除原提交返回 `REMOVED`，重发手工录单返回 `BET_SUBMISSION_REMOVED`，不会静默重建。来源批次部分删除后，原文重解析必须明确确认重新生成全部条目并传 `acknowledgeSourceDeletions:true`；重解析淘汰的旧组保留删除记录，历史任务回执不被改写为新的金额。

插入解析全部通过后一次落库，每次插入建立独立来源批次。继承、独立批次、稳定排序和保留删除记录是本地设计，尚无源站服务端写入实证。已结算/关盘订单拒绝变更，未实现结算冲正。

代码入口：

- 后端：`backend/app/support/OrderLedger.php`、`OrderMutationService.php`、`OrderReviewService.php`、`backend/app/controller/ApiController.php`。
- 前端：`frontend/src/components/OrderActionDialog.vue`、`OrderList.vue`、`QuickTraceDialog.vue`。
- SQL：`backend/database/migrations/007_order_actions.sql` 新增 `order_actions`、`order_action_receipts`。累计 36 张规范化目标表，另有 `app_state`、`schema_migrations`，共 38 张。

**当前 API 仍使用 JSON/MySQL `app_state`，规范化表没有接入 repository。** `002` 中规范化 `orders.total_amount > 0` 与最后子项删除后运行状态金额为零存在映射差异；接入关系型订单存储前须新增迁移或明确保留原始正金额的模型，不能直接照搬当前状态。

## 验证与重放

```powershell
Set-Location D:\liuhecai\backend
php scripts/order-actions-smoke.php
php scripts/quick-parser-golden.php
php scripts/quick-task-smoke.php
php scripts/quick-trace-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:orders
npm run test:quick
npm test
npm run build
```

服务测试自行建立隔离 JSON 文件。浏览器测试分别使用 5174/8789 和独立样本，须顺序运行；不会修改日常预览数据。MySQL 测试仅接受本机独立的 `*_validation` 库：配置 `DB_DRIVER=mysql` 和对应 `DB_*` 后执行 `php scripts/migrate.php`、`php scripts/verify-order-actions-mysql.php`，不能指向业务库。

实际结果：42 项订单服务断言、14 项 MySQL 断言、4 条订单浏览器流程通过。覆盖重复号码子项身份、精确金额、已删回执、来源删除提示、插入排序/响应丢失、权限、跨账号、54 条跨分页刷新选择、当前范围变化和重试后新单保留。回归：58/58 解析金标、18 项队列、70 项原文核对、6 条快捷浏览器流程、65 项 HTTP 业务断言、13 项前端单元及生产构建通过，55 个 PHP 文件语法无错误。`007` 首次 APPLIED、再次 SKIP，验证库共 38 表。

日志位于 `docs/verification/order-actions-*.txt`，其中 [服务测试](./verification/order-actions-service-tests.txt)、[MySQL 测试](./verification/order-actions-mysql-tests.txt)、[浏览器测试](./verification/order-actions-browser-tests.txt)、[迁移](./verification/order-actions-migration.txt) 可直接核对。视觉检查：[390×844 子项弹层](./verification/local-order-items-mobile.png)、[当前范围确认](./verification/local-order-delete-confirm.png)。

## 运行与升级

本会话更新预览：[http://127.0.0.1:5175/sales](http://127.0.0.1:5175/sales)，后端 8790 已重启，`GET /health` 返回 `status:ok`。预览副本仍有 28 单、12 位业务员、2 条反馈；更新前备份为 `backend/runtime/preview-before-order-actions-20261124-1332.json`。

入口 `local-demo-gate`，本地账号 `demo@example.test` / `ChangeMe_12345`。旧登录会话需退出后重新登录才会获得新增的演示 `AUTO_PROCESS` 权限。先选择业务员，用 `特码 01 01 各10` 创建本地演示单，打开子项查看两个独立 ID，再删除一项并核对 1 注 / 10.00；插入 `平码 02 各20` 后确认新单位于目标下方且汇总增加。

新安装按 [部署文档](./deployment.md) 使用默认 5173/8787；更新 MySQL 时先迁移再重启 webman，前端重新构建。回退前停止写入并备份完整状态，保留新增审计/回执和删除记录；旧版本可能不识别删除状态，不可直接让旧代码写新状态。当前没有已结算订单恢复或资金冲正功能。
