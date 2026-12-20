# 本地账务演示

记录：2026-11-24。该模块用于在没有真实支付配置的开发环境中验证账户隔离、钱包流水、幂等和邀请返利，不是源站支付实现。

## 开关与配置

默认 `BILLING_DEMO_MODE=false`，此时入账返回 `DEMO_BILLING_DISABLED`，续费返回 `PAYMENT_UNAVAILABLE`，不会扣款。测试时在独立 webman 进程环境中设置：

```dotenv
BILLING_DEMO_MODE=true
DEMO_BILLING_PLANS='[{"code":"DEMO_30D","name":"演示月度套餐","priceCents":1000,"serviceDays":30,"enabled":true}]'
```

金额、服务天数和“本地演示”标签均为人为配置，不代表源站价格、权益或返佣规则。停止测试后恢复 `false` 并重启 worker。

## 接口

邀请注册产生的试用会员绑定（`sourceType=INVITE_REGISTRATION` 且 `membershipStatus=TRIAL`）可以使用本地演示升级入口；任何已由购买绑定管理的账号仍返回 `MEMBERSHIP_MANAGED_BY_PURCHASES`，必须使用续费流程。该分支只用于隔离演示，不代表源站支付或会员购买语义。

- `GET /api/account/membership`：当前账号套餐、导出额度、钱包余额、资金流水和演示状态。
- `GET /api/account/payments`：独立订阅订单列表；仅同账号购买与订阅记录匹配才确认成功，均标记simulated，不包含模拟入账/转账/返利。新版订阅页使用此接口，旧membership.payments钱包兼容字段保持不变。
- `POST /api/account/wallet/demo-credit`：演示入账，JSON `{"amount":"10.00"}`，必须带 8–100 字符 `Idempotency-Key`。
- `POST /api/account/subscriptions`：演示续费，JSON `{"planCode":"DEMO_30D"}`，同样要求幂等键。
- `POST /api/invites/{id}/wallet-transfer`：向直属下级转入演示余额，JSON `{"amount":"10.00","remark":"可选"}`，同样要求幂等键；父账号扣款与子账号入账在一个事务内完成。
- `GET /api/invites/rewards-ledger?page=1`：返回当前账号自己的完整钱包流水；`rewardCount/totalAmount` 只统计 `REBATE`，不会读取其他账号。
- `GET /api/invites/rewards/{eventId}`：读取当前账号自己的单条流水详情；猜测其他账号事件 ID 返回 404。`GET /api/invites/rewards/events` 默认为 JSON 版本查询；携带 `Accept: text/event-stream` 时建立 SSE，先发 `ready`，同账号账本变化后发 `wallet-changed`，15 秒心跳，最长 5 分钟并逐秒检查会话；前端自动重读流水，断线 3 秒重连。

续费在一个 `JsonStore` 事务内完成余额扣减、订阅更新和父账号返利入账；转账在同一事务内写入父账号 `DOWNLINE_TRANSFER_OUT` 与子账号 `DOWNLINE_TRANSFER_IN`；父账号使用创建时保存的 `rewardRate`，返利不写入子账号。重复幂等键且 payload 相同会返回原结果，payload 改变则 `IDEMPOTENCY_CONFLICT`。账号停用、非直属账号或跨 owner 读取均拒绝。

新版订阅页主区域复现原站只读概览与充值记录。演示入账/续费移到默认折叠的“本地演示工具”，仅demoMode=true可见。未确认请求编号与原始输入按账号保存在sessionStorage，丢响应后关闭/刷新/重试复用同一编号；真实本地浏览器验证不会重复入账或扣款，见 [账户中心交付](./account-center-implementation.md)。

JSON 模式的状态桶为 `walletBalances`、`walletLedger`、`subscriptions`、`billingReceipts`。MySQL 模式在同一个 `app_state` 行锁事务中通过 `NormalizedBillingRepository` 镜像到 `wallets`、`ledger_transactions`、`ledger_entries`、`subscriptions`、`reward_accruals`、`billing_receipts`，并用 `runtime_account_links` 映射字符串账号 ID；镜像失败会回滚本次状态更新。仍没有支付 provider、回调、退款、提现或冲正流程。

## 回放

实际 webman HTTP + MySQL 的独立验证见 [MySQL HTTP 启动与验证](./mysql-http-verification.md)：全新库与完整进程重启后各 21 项通过，同时校验 HTTP 响应与独立 SQL 查询；进程变量优先于 `.env`，环境配置变化须完整重启主进程。

```powershell
cd D:\liuhecai\backend
php scripts/billing-demo-smoke.php
# 仅在独立本地 MySQL 验证实例上；每轮使用一个新库，不得指向生产或日常数据库
$dbName='dafuhao_wallet_'+[guid]::NewGuid().ToString('N')+'_validation'
$env:DB_DRIVER='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='33307'; $env:DB_NAME=$dbName; $env:DB_USER='root'; $env:DB_PASSWORD=''
mysql -h 127.0.0.1 -P 33307 -u root -e "CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php scripts/migrate.php
php scripts/verify-billing-mysql.php
Remove-Item Env:DB_DRIVER,Env:DB_HOST,Env:DB_PORT,Env:DB_NAME,Env:DB_USER,Env:DB_PASSWORD
cd ..\frontend
npm run test:billing
```

JSON 脚本使用独立 `runtime/verification-billing-*.json`，覆盖默认关闭、入账幂等与冲突、余额不足、续费到期时间、父子流水隔离、单条详情越权和停用账号拒绝。`verify-billing-mysql.php` 需要全新、独立的 `*_validation` 库（测试会写入 `app_state` 与隔离测试账户，禁止指向日常或生产库），验证 21 项：非空旧状态首次回填、账号映射、钱包/双边流水、订阅、返利、回执、余额汇总、跨账号拒绝、镜像失败回滚、移除账号停用与跨连接幂等。Playwright 在另一份隔离状态中完成邀请创建→子账号登录→模拟入账→续费→父账号奖励页回读、详情弹窗、窄屏布局及实时通知：子账号转账后父账号页面无需手动刷新，奖励流水笔数由 SSE 变更事件触发回读后更新。不会修改日常预览状态。MySQL 回归日志见 [billing-mysql.txt](./verification/billing-mysql.txt)。
