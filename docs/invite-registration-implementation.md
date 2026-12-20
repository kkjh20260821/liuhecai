# 邀请正式套餐注册（本地钱包）

更新：2026-11-25。本轮把邀请页的“正式套餐”路径补成一个可回放的本地闭环：上级领取登录账号草稿，选择目录套餐并填写新账号资料，确认后在同一个 webman 状态事务中创建下级身份、扣除上级账户钱包、记录返利、绑定不可变套餐快照并返回幂等回执。

> 这是本地账户钱包实现，不是第三方支付，也不是对源站支付、返佣或结算规则的确认。源站当前只读观察没有执行真实注册/扣款写操作。

## 路由与数据

- `GET /api/invites`：邀请列表同时返回 `summary.registrationPlans`、`catalogVersion`、钱包余额和 `paidRegistrationAvailable`。
- `POST /api/invites/account-drafts`：领取或复用十分钟有效的登录账号草稿。
- `POST /api/invites`：`planCode=TRIAL` 继续走原试用注册；其他套餐由 `MembershipPurchaseService::registerInvited()` 处理。
- 请求体的正式套餐字段：`draftId`、`name`、`password`、`confirmPassword`、`rewardRate`、`planCode`、`catalogVersion`、`planRevision`、`requestId`。
- 可使用 `Idempotency-Key` 作为 `requestId`。重试必须提交同一账号草稿、内容和编号；服务端返回原回执且不再次扣款。

JSON 模式写入 `membershipPurchases`、`membershipBindings`、`membershipPlanSnapshots`、`membershipCostCoverage`、`walletLedger` 和 `membershipPurchaseReceipts`。MySQL 模式在同一 `app_state` 事务中投影到购买/钱包表。

## 校验与失败语义

- 目录版本或套餐 revision 变化返回 `CATALOG_CHANGED` / `PLAN_CHANGED`，草稿仍可用。
- 上级钱包余额不足返回 `INSUFFICIENT_FUNDS`，不会创建下级或写入钱包流水。
- 返利比例不能超过上级分配比例；金额使用整数分，先记全额付款再记返利，收入钱包只增加净额。
- 绑定来源为 `INVITE_REGISTRATION`，购买动作同名；快照包含目录版本、套餐 revision、权限与内容哈希。
- 创建后的账号使用 bcrypt 密码哈希，可用普通登录流程登录；会员过期与权益解析沿用现有 `MembershipEntitlements`。

## 回放

```powershell
Set-Location D:\liuhecai\backend
php scripts/invite-registration-smoke.php
php scripts/membership-purchase-smoke.php

Set-Location D:\liuhecai\frontend
npm test
npm run build
npm run test:rewards
```

专项脚本覆盖成功注册、账号密码可用、上级扣款与返利、来源绑定、相同请求幂等重放、目录版本冲突保留草稿、余额不足无副作用；浏览器奖励专项新增正式套餐流程后共 12/12，通过隔离 fixture，不会修改日常预览状态。

## 仍未覆盖

真实支付渠道、退款/撤销、提现、并发压力、源站服务端写入规则、非零真实奖励到账和生产结算都未接入；本地“套餐目录”来自已保存的只读参考快照，价格和权益不能当作源站当前商业规则。
