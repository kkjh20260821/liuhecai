# 账号、邀请与隔离契约

2026-11-26更新：普通试用新注册已接入当前TRIAL目录快照/权益绑定，天数与查看上限从目录读取；既有历史账号的期限和数据不迁移。此前本地7天策略属于旧实现，详见[订单查看上限与试用权益](./order-view-limit-implementation.md)。

记录：2026-11-24；本模块在编码前补充，继承 site-inventory 的 F07。总目标仍含正式支付、结算与全站视觉核验。

2026-11-25：[到期访问契约](./membership-access-contract.md) 将现有实时 `trialExpired` 接到业务路由和奖励钱包，保留反馈与退出；本地到期写入拒绝不变。旧业务GET可读的规则仍保留，正式服务端到期白名单未知。新流程有8条真实webman/浏览器专项，见 [交付记录](./membership-access-implementation.md)。

2026-11-25权限补充：现会话从账号目录重投影角色/权限；邀请与返利API受普通管理员模块策略保护。共享充值改用可读的直属下级接口，继续仅支持直属钱包转账，不必开放返利树。源权限未知、仅是本地HTTP策略，见 [契约与实现](./business-access-contract.md)。

## 证据及边界

本轮通过已登录原站 `/rewards`、`?tab=rebates`、`?tab=rewards` 观察：自动分配 `cc` + 数字 + `@qq.com` 的只读账号；代理名称、密码、确认密码；本人和直属邀请列表，全部/试用/正式/过期，10 条分页；返利组织限定本账号下级且比例不超过上级。当前账号无下级、比例 0%、奖励流水为空；当前层级不提供试用，六种正式套餐，钱包 0 元导致提交按钮禁用。页面加载自动领取了临时账号草稿；未提交注册、充值或删除。

静态依据：`evidence/source-assets/ManagementHeader-CINVU7Z9.js` 与 `InviteRewardsView-TvA1hzws.js`。包装器路径为 `/api/invites`、`/account-drafts`、`/:id/remark`、`/:id/orders`、`/:id/renew`、`/:id/renewal-quote`、`/:id/wallet-transfer`、`/self/renew`、`/self/renewal-quote`、`/plans`、`/rebates`、`/rebates/:id`、`/rewards`、`/rewards/:id`、`/rewards/events`。注册字段 `draftId,name,password,confirmPassword,rewardRate,planCode`。草稿含 `draftId,account,expiresAt`，过期与已消费请求不匹配独立错误。静态试用名额默认 5；删除或转正恢复名额，不能据此前端默认值断言服务端配置。

密码输入提示 8–72 字节；新账号必须提供两次一致密码。公开页面没有自助注册入口。独立后台凭据仍缺，不推断管理写入结果。

## 本轮实施范围（本地设计，非源站服务端实证）

- 真正的账号目录：稳定 ID、唯一登录名、密码散列、直属父 ID、层级、状态、授权版本、试用到期、返利比例。既有 demo 身份及数据保留；财务样本不自动成为登录账号。
- 领取草稿不占试用名额；同一发起者重试复用未过期草稿；消费草稿、创建身份、占名额、审计在一个事务。重放相同请求返回同一结果，改变内容拒绝。密码不写草稿、日志或审计；消费验证只留随机盐密码散列。
- 本地默认试用 7 天、名额 5、允许父层级 0–1 邀请试用，均为显式本地配置。套餐注册仍返回未接入，不发生扣款或假成功。
- 直属试用删除为可审计软停用，恢复名额、立即撤销会话，保留业务数据；存在有效下级时拒绝删除。后台可停用/启用真实账号（不改变财务样本）。
- 增加账户隔离的本地钱包、资金流水、套餐续费和邀请返利模拟；仅 `BILLING_DEMO_MODE=true` 时允许模拟入账/续费，默认关闭。套餐只从 `DEMO_BILLING_PLANS` 读取本地配置，不包含已核实的源站价格/权益。无真实支付调用、支付回调、退款或提现；此实现不能视为正式资金账本或源站等价功能。
- 所有账号独立业务员（各自 `manager`）、玩法模板、个人开盘时间、订单、快捷队列、回执、删除/原文审计、导出额度。新账号为空业务，不复制 demo 的 8 位示例业务员。
- 系统期次共享只读；认证、公告、反馈、组织目录保留全局状态并按身份授权。公告接收目录接入真实父子关系。
- 使用不可变的 AccountStore 实例投影业务分区，HTTP 每次按当前会话构造，不把身份放入常驻 controller 可变属性。底层 root 单事务提交保持 JSON/MySQL 一致。demo 原根级业务键兼容，其他账号存 accountBusiness；这仍是 app_state 适配层，不等于规范化仓储已完成。
- 后台 worker 扫描各账号分区并在事务内重查状态；停用/过期后的排队任务终结失败，不能继续入单。改密、停用撤销本账号所有设备与记忆会话，不影响其他账号。
- 过期账号可登录查历史、公告/反馈/订阅；拒绝业务写入和新邀请。完整正式权益规则仍待后续。

## 验收

后续补查91–96与前端布局/异步升级见 [邀请奖励页面契约](./rewards-page-contract.md) 和 [三页交付](./rewards-page-implementation.md)。源组织无展开折叠；节点内editable/严格上调已在网页实现，后台仍保留本地父子比例/版本规则，源服务端政策未实测，见[行内交付](./rebate-inline-implementation.md)。后续MySQL账务镜像已接入，以下早期app_state边界以 [MySQL HTTP验证](./mysql-http-verification.md) 和 [账务演示交付](./billing-demo-implementation.md) 的最新说明为准；邀请账号业务分区仍使用app_state。

独立测试状态下至少两个真实账号：登录、设备和改密；业务员/模板/开盘时间；手动与异步快捷单；猜他人订单/任务/业务员 ID；导出及回执；反馈和公告接收；邀请码名额、过期/重放冲突/停用；MySQL 跨连接与异常回滚。正常预览升级前备份并核对原订单、业务员、反馈数量。浏览器核对注册确认→创建→新账号登录及窄屏布局，不创建原站账号。

## 本地接口与实现状态

以下是本地 webman 接口，不声称等同于源站后端。所有 `/api/invites` 路径要求业务会话，owner 只从当前会话解析；写操作必须带当前 `revision`，不能由客户端覆盖账号归属。

| 方法与路径 | 行为 | 关键输入/返回 |
|---|---|---|
| `GET /api/invites` | 当前账号及全部直属邀请 | 无查询时返回 `complete:true,summary,self,items`，Vue客户端筛选/分页；有 `keyword,status=all\|trial\|paid\|expired,page` 查询时保留旧 `summary,self,items,total,page,pages,counts` |
| `GET /api/invites/plans` | 源站兼容套餐数组，只读 | 7档（含试用）的套餐字段；本地续费元数据不混入此响应 |
| `GET /api/invites/{self或id}/renewal-options` | 本人/直属续费选项、会员与付款账号概览 | 当前有效PAID仅同code或更高价方案；资料不完整时返回原因和空选项，见 [报价契约](./membership-renewal-contract.md) |
| `GET /api/invites/{self或id}/renewal-quote` | 同档/升级参考报价，不写钱包和会员 | Query:`planCode`；原价、余值、钱包实付、参考返利、净成本、预计到期；正式付款始终不可用 |
| `GET /api/invites/{id}/orders` | 未删除直属下级近30业务日现存父订单数，只读 | 返回 `account,asOf,scope,items,totalCount`；30行倒序，UTC日期窗口、上海17点区间；其他组织/非直属/删除或未知目标404，坏数据409。源计数单位未证实，详见 [统计契约](./invitation-orders-contract.md) |
| `POST /api/invites/account-drafts` | 预留登录账号；同一 owner 未过期草稿重用 | 返回 `draftId,account,expiresAt`，不会消耗试用名额 |
| `POST /api/invites` | 创建试用下级账号 | Body: `draftId,name,password,confirmPassword,rewardRate,planCode=TRIAL`；事务注册并返回公开账号资料；相同草稿/密码/资料可安全重放 |
| `GET /api/invites/rebates` | 读取当前账号可见的组织树 | 返回 `self,items,directCount,total` |
| `GET /api/invites/rewards-ledger` | 本地兼容分页/统计消费者 | Query: `page`；返回当前 owner 的完整钱包 `items,total,page,pages`，以及只统计 `REBATE` 的 `rewardCount,totalAmount`、`walletAmount,available`；不显示其他账号流水 |
| `GET /api/invites/rewards` | 奖励网页完整数组读取 | 返回当前 owner 的公开本地钱包事件数组；不分页、不返回余额元数据；只对齐已观察到的外层数组，非空源 DTO 与财务语义尚未实测 |
| `GET /api/invites/rewards/{eventId}` | 读取单条钱包流水详情 | 只返回当前 owner 持有的事件字段；其他账号或未知 ID 均为 404 |
| `PUT /api/invites/{id}/remark` | 编辑直属账号备注 | Body: `revision,remark` |
| `PUT /api/invites/rebates/{id}` | 修改直属账号返利比例 | Body: `revision,rewardRate`；不能高于上级或低于现有下级比例 |
| `DELETE /api/invites/{id}` | 软删除无下级的试用账号 | Body: `revision`；保留历史数据、撤销会话并恢复名额 |
| `GET /api/account/membership` | 查询套餐、导出额度、钱包及资金流水 | 套餐和钱包均按当前会话 owner 读取；`demoMode` 表示本地模拟是否开启 |
| `POST /api/account/wallet/demo-credit` | 本地模拟钱包入账 | Body: `amount`；必须带 `Idempotency-Key`；默认关闭，绝不代表真实充值 |
| `POST /api/account/subscriptions` | 本地模拟套餐续费 | Body: `planCode`；必须带 `Idempotency-Key`；余额扣减、订阅和返利在一个状态事务内写入 |
| `POST /api/invites/{id}/wallet-transfer` | 向直属下级转入本地演示钱包余额 | Body: `amount,remark`；必须带 `Idempotency-Key`；父子两条流水同事务写入，默认关闭且不代表真实资金 |
| `GET /api/admin/accounts` | 管理后台账号搜索，每页20项 | Query: `keyword,page`；要求管理员 `MEMBERS` 权限且为超级管理员 |
| `PUT /api/admin/accounts/{id}/status` | 后台停用/启用账号 | Body: `revision,status=ACTIVE\|DISABLED`；撤销旧会话，生效需重新登录 |

`011_account_invitations.sql` 新增目标表 `account_profiles` 和 `invite_account_drafts`，并扩展既有 `accounts` 表。迁移首次 `APPLIED`、重跑 `SKIP`；表约束/跨连接业务共20项断言通过。运行代码目前由 `AccountDirectory`/`InvitationService` 把这些资料和账号业务分区写入 `app_state`，MySQL 规范化表尚未接入 Repository。JSON 服务 54 项与浏览器流程 3/3 通过；执行命令见 [部署说明](./deployment.md#9-账号与组织升级)。钱包、订阅、账本和返利目标结构见 [数据库设计](./database-design.md)，当前 BillingService 仍将状态写在 `app_state`，没有接入这些规范化表。
