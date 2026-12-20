# 开奖整期操作：结算、撤销、待复核与删除契约

2026-11-28后续：[期号与开奖结果清理](issue-catalog-deletion-implementation.md)已交付。新任务在最终事务移除活动期号/开奖，删除当前期后明确未配置，新增026迁移；下文“保留期号/开奖”属于旧范围历史记录，不代表新任务。旧已完成任务不会自动补删；源成功策略仍未实证。

2026-11-28整期删除已接通：所有账号范围统计、确认、持久后台任务、分批事务、未开始取消、失败续跑、丢响应查询及完成后期次封锁。服务34、MySQL13、网页3/3、原结算4/4与复核1/1、单元170/170、206模块构建通过。新增024两表，当前83表；日常37业务键及28单/12业务员/2反馈保持，未执行日常删除。[代码、范围与运行](./issue-deletion-implementation.md)。此前“未开放删除/81表”描述为对应历史版本；图片字节及私有审计保留，源真实删除语义仍未证明。

最新本地能力：[待复核原文修正、配置确认、单条/批量软删除与重试](settlement-review-implementation.md)已交付；下文未接入描述为对应历史阶段或源证据限制，不代表当前本地能力。

2026-11-28后续[本地整期结算与撤销](issue-settlement-implementation.md)已交付；原文中的“尚未接通/不推断结算”描述保留为此前模块或源端证据边界，当前本地参考模型可提交订单结算。源站资金公式和分批语义仍未证明。

更新：2026-11-26。本文只恢复已保存发布客户端的请求构造和状态消费，不把组件代码当作服务端成功证据。源后台管理员写接口没有取得可验证回执；本地后续采用显式参考模型实现，不能将本地成功结果当作源账本证据。

## 证据范围

证据来自 `docs/evidence/admin-lottery-static.json`、`admin-lottery-AdminIssueView.js`、`admin-lottery-IssueSettlementDialog.js`、`admin-lottery-IssueSettlementReviews.js`、`admin-lottery-IssueDeletionDialog.js` 和 `admin-lottery-IssueDeletionConfirmDialog.js`。请求包装器明确包含以下路径：

| 能力 | 客户端请求 |
|---|---|
| 操作列表 | `GET /api/admin/lottery/operations?lotteryCode=...` |
| 操作详情 | `GET /api/admin/lottery/operations/{id}?lotteryCode=...` |
| 提交结算 | `POST /api/admin/lottery/issues/{issue}/settle-task?lotteryCode=...` |
| 提交撤销 | `POST /api/admin/lottery/issues/{issue}/undo-task?lotteryCode=...` |
| 删除任务提交 | `POST /api/admin/lottery/deletions?lotteryCode=...&issueNumber=...` |
| 删除任务列表 | `GET /api/admin/lottery/deletions?lotteryCode=...` |
| 删除任务重试 | `POST /api/admin/lottery/deletions/{id}/retry` |
| 删除范围统计 | `GET /api/admin/lottery/deletions/summary?lotteryCode=...&issueNumber=...` |
| 删除任务取消 | `POST /api/admin/lottery/deletions/{id}/cancel` |

结算和撤销 POST 没有 body；页面只发送彩种和期号，说明开奖号码应由服务端读取已保存结果。页面不会把前端试算金额作为结算请求参数。

## 结算/撤销任务状态

页面按 `id + lotteryCode + issueNumber + action` 合并任务，并使用 `generation`、`revision` 丢弃旧响应。已观察到的状态包括：

- `QUEUED`、`RUNNING`：继续轮询并显示 `completed / total`；进度不会超过 99%。
- `COMPLETED`：只有客户端完成判断函数确认后才显示“已按服务器完成状态确认”，随后刷新期次目录。
- `FAILED`：显示服务端 `error`，允许继续同一任务。
- `REVIEW_WAIT`：显示 `reviewCount`，允许打开待复核单；已完成部分保留。
- `UNDO_FAILED`：已完成撤销部分保留，允许继续撤销。
- `CANCELLED`：仅用于删除任务列表过滤，不代表结算已撤销。

操作列表在任务活跃时约每 1.5 秒轮询，空闲时约每 5 秒；网络失败显示“任务可能仍在执行”，不会自动重提 POST。提交超时或连接中断时状态为 `unknown`，必须重新读取任务状态后才能决定下一步。

客户端消费但未能证明服务端约束的字段包括 `action`、`status`、`completed`、`total`、`reviewCount`、`error`、`prepared`、`fenced`、`createdAt`、`updatedAt`、`finishedAt`、`generation` 和 `revision`。不能用 `status=CLOSED` 推导结算成功，也不能用 `completed=total` 代替最终服务器完成状态。

## 待复核单

待复核列表请求：

```text
GET /api/admin/lottery/issues/{issue}/reviews?lotteryCode=MACAU&page=1
```

页面消费 `{rows,total,pageSize}`。行至少使用 `id`、`ownerAccount`、`salesperson`、`rawText`、`amount`、`reason`，处理嵌入式原文解析时还使用 `ruleSetVersion`。分页大小优先使用响应 `pageSize`，默认 20。

单条/批量删除待复核单：

- 单条：`DELETE /reviews/{id}`，body 为 `originalRawText`、`amount`、`reason`。
- 批量：`POST /reviews/batch-delete`，body 为 `{items:[{id,originalRawText,amount}],reason}`。

删除确认会显示暂记金额，但该金额只是所选行 `amount` 的客户端分加总，不是结算或钱包金额。删除后原文和删除记录应保留，已完成的结算结果应保留；这些是界面文案，尚无服务端回执证明。

嵌入式复核 transport 还观察到：

- `POST /reviews/{id}/trace`：`rawText`、`annotations`、`issueNumber`、`defaultLotteryCode`。
- `PUT /reviews/{id}`：`rawText`、`originalRawText`、`annotations`、`ruleSetVersion`、`issueNumber`、`totalAmount`、`betCount`。

客户端不把这些字段解释成任意玩法结算公式；解析结果必须经过既有人工复核组件确认。

## 整期删除任务

删除确认先读取 `GET /deletions/summary`，消费并校验：`lotteryCode`、`issueNumber`、`orderCount`、`accountCount`、`cancelledCount`、`observedAt`。客户端拒绝负数、非安全整数、`cancelledCount > orderCount` 或 `accountCount > orderCount` 的响应。

确认页明确显示两类范围：本期所有账户单据及关联记录；各账户开盘至下一期开盘前的微信工作台记录，最晚截止任务准备时刻。开始后不可撤回，按批次提交；未开始的排队任务可取消，失败任务可重试。任务窗口消费 `prepared`、`fenced`、`completed`、`total`、`createdAt`、`updatedAt`、`finishedAt` 与 `error`。

## 当前本地实现与仍缺证据

Vue/webman现已接通整期结算、撤销、复核与整期清理，参见[整期结算](issue-settlement-implementation.md)、[待复核](settlement-review-implementation.md)、[清理](issue-deletion-implementation.md)。进度面板按源组件几何对齐，见[布局交付](settlement-progress-layout-implementation.md)。

本地结算采用29玩法参考规则与整期原子事务，订阅钱包不参与；与源界面提示“保留已完成部分”的语义不同。源真实成功任务、非零订单、资金最终结果、部分提交和撤销边界仍无权威回执。独立MySQL故障回滚与本地fixture只能证明本地实现，不补足源站证据。
