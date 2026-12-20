# 数据中心本地补货试算与记录

更新：2026-11-26。此模块落实本地 Vue 数据中心里的平均金额/指定号码补货流程。它**不是源站非空写入行为的复刻证据**，不接入钱包、投注单、开奖或结算；服务端记录明确标记 `LOCAL_OPERATION_LOG`、`affectsWallet=false`、`settlementStatus=UNVERIFIED`。

## 行为

- `/api/data-center/snapshot` 返回特码 `replenishmentAmount`、当前期已记录操作总额及 `replenishmentAvailable` / `replenishmentStorageAvailable`。后端仍将录单 `amountBasis` 标为 `RECORDED`，不伪称有占成后盈亏。
- 当前期存在录入特码且具 `ADMIN_REPLENISHMENT` 套餐特性时，页面支持“吃平均数”和“吃个数”。最大亏损因预测盈亏数据未验证而禁用/拒绝。
- 生成计划后先展示本地试算的逐号码金额和总额；确认时只写本地操作日志。选择业务员范围只作为读/试算口径，服务提交始终 `salespersonId:null`，另以 `viewSalespersonId`/revision 校验视图版本。
- 后端在事务内核对当前期、未结算状态、期次目录可用窗口、权限特性、请求ID、业务员范围、数据 revision，并从账号有效订单与历史本地操作重算 AVERAGE/NUMBERS 提议。任一号码金额不匹配则 409；MAX_LOSS 返回 `RISK_DATA_UNAVAILABLE`。
- 同请求同 payload 返回原回执，不产生第二条记录；相同 requestId 配不同内容拒绝。记录读取只返回当前用户/当前期的记录。

## API

```text
GET  /api/data-center/snapshot?lotteryCode=MACAU&issueNumber=<current>&playCode=TEMA
GET  /api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber=<current>
POST /api/data-center/tema-replenishment
```

POST 数据：`requestId` UUID、`salespersonId:null`、`lotteryCode`、`issueNumber`、`odds`、`replenishmentMode`（`AVERAGE`/`NUMBERS`）、`replenishmentValue`、`items:[{number,amount}]`、`viewSalespersonId` 及 `viewRevision`。接口只接受当前已显示的本地试算结果，不接受客户端任意金额。返回 `replayed` 区分首次记录和幂等重放。

历史 GET 的 HTTP `data` 为源站兼容的裸记录数组；`total`、`settlementStatus` 等本地状态只保留在 `TemaReplenishmentService::records()` 内部，不混入页面协议。Vue 对数组（及旧包装兼容形状）执行必需字段校验，同一期内畸形/网络错误显示错误并保留上次成功快照；切换期次则清空旧快照，避免展示上一期记录。

## MySQL 表

迁移 `backend/database/migrations/022_normalized_replenishment_log.sql`：

- `tema_replenishments`：账户、期次、操作类型/目标、赔率、总额、号码数、request ID、提交 payload hash、视图 revision、回执 JSON、创建时间。
- `tema_replenishment_items`：父记录、账户隔离、行号、号码 1–49、正金额；唯一键防止一条操作内重复号码。

MySQL 中操作记录与 `app_state` 及幂等回执在同一 InnoDB 事务投影；完整迁移缺失时关闭提交能力，不回退成 MySQL-only JSON 写。读操作从规范化 SQL 读取。

## 验证

`php backend/scripts/replenishment-smoke.php`：本地 JSON 隔离 fixture **12 项**，覆盖计算金额匹配、幂等、冲突、当前期读回、租户隔离、revision、最大亏损拒绝。`python tools/verification/run-issues-http-mysql.py`：真实 Webman + MySQL 8.0.43 验证共 **25 项**，其中本模块包含真实 API 提交/重试/冲突、SQL父子行、跨进程读取、故障注入后 SQL 与 `app_state` 联合回滚。临时 Webman 与 MySQL 在测试结束后正常关闭；验证报告见[`issues-http-mysql.txt`](./verification/issues-http-mysql.txt)和[`issues-http-mysql-summary.json`](./verification/issues-http-mysql-summary.json)。浏览器交互回归 `npm run test:dashboard` **11/11**，包含畸形回执错误门禁，仅在隔离测试 fixture 写一条本地示例补货记录。

## 部署 / 回退

备份数据库与 `app_state` 后，更新完整 PHP 源码与 Vue `dist`，MySQL 环境运行：

```powershell
Set-Location D:\liuhecai\backend
php scripts/migrate.php
# 然后完整重启 Webman 主进程（不能只 reload worker）
```

JSON 本地演示无需迁移；生产使用 MySQL 的页面在应用022前不会显示可提交补货。回退代码时保留 022 表及其历史数据，恢复兼容版本仍可读取/忽略该附加状态；不得重播已提交操作或删除幂等回执。该模块不引入交易资金，不能与真实投注/支付/结算混用。
