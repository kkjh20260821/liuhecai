# 整期结算待复核：实现前契约与源证据

2026-11-28。基于已归档源客户端的[复核请求契约](admin-lottery-settlement-contract.md)，延续用户“基于现有证据推进、重点下注与结算”的范围。仅网页。源站管理员写入没有成功回执，本模块实现的是本地参考结算任务的复核闭环，不能据此证明源服务端等价。

页面范围：开奖管理→整期结算→REVIEW_WAIT→分页待复核列表→修改原文/删除无效单→手动重试原任务。原录单页面和普通订单修改继续遵循当前OPEN期门禁；本模块仅允许超级管理员处理最新REVIEW_WAIT任务所属的CLOSED期原单，不放宽普通录单接口。

| 方法与相对路径（前缀 `/api/admin/lottery/issues/{issue}`） | 用途 |
|---|---|
| GET `/reviews?lotteryCode=MACAU&page=1` | 20条分页，返回rows/total/pageSize/page/operationId/revision |
| POST `/reviews/{id}/trace?lotteryCode=MACAU` | 只读重新解析；返回金额、注数、未决片段、原配置与拟采用配置 |
| PUT `/reviews/{id}?lotteryCode=MACAU` | 确认修正，支持将单张原单拆成多玩法订单 |
| DELETE `/reviews/{id}?lotteryCode=MACAU` | 带原因单条软删除 |
| POST `/reviews/batch-delete?lotteryCode=MACAU` | 1–100单同事务软删除 |

本地行`id`为SHA-256(ownerId + NUL + orderId)，避免管理员处理多账号时同名订单串单；实际原单编号另见`orderId`。行含ownerAccount、salesperson、rawText、amount、reason、ruleSetVersion，以及本地增加的operationId/reviewCheck。ownerAccount沿用任务中的内部账号ID，禁止客户端指定订单归属。

解析请求：operationId、reviewCheck、rawText、annotations、issueNumber、defaultLotteryCode。解析采用原业务员的**当前配置**，返回configSource、originalConfig、replacementConfigs，绑定任务修订、原单、解析器、规则及当前配置。只在内存快照把解析期号固定到目标历史期，移除临时快照中的定时投影，不改变持久当前期、开盘时间或七球。拒绝产生其他彩种/期次的解析结果。

保存还须requestId、originalRawText、traceCheck、ruleSetVersion、totalAmount、betCount、acknowledgeCurrentConfig=true。服务端重新解析，验证全部金额/注数和当前配置，且每个新组必须能通过参考结算计算器。采用新的来源批次、保留原来源ID和创建时间，第一组保留原订单ID，其余组新建ID；不替换相邻来源订单。源批次拆分的本地处理语义未由源成功回执证明。

单删字段为operationId、reviewCheck、requestId、originalRawText、amount、reason；批删为operationId、requestId、reason、items，每项含id、reviewCheck、originalRawText、amount。原因1–500字；严格比对原文与金额，保留原单为DELETED，不影响已完成结算。禁止跨任务、活动工作器、已结算或非复核原单修改。

写入、审计、幂等回执同事务保存。相同requestId/同内容重放原回执，内容改变返回409；鉴权先于回执回放。回执附于原settlementOperations并在同任务重试时保留，迟到请求不能再次改动已经恢复结算的订单。任务详情不公开内部审计、原单全集或回执哈希。

处理后任务仍为REVIEW_WAIT；重新统计剩余复核条数，并明确提示手动重试。重试沿用原任务ID，重新冻结全部原单和七球。撤销结算恢复**修正后的录单状态**，不回滚先前明确确认的修正或删除。

数据库复用023：任务payload保存reviewAudit和reviewReceipts，app_state保留任务状态；订单及每注走既有规范表投影，保存操作另写原账号orderRevisions。无新增DDL，当前001–023、81表。写入投影失败必须全回滚。
