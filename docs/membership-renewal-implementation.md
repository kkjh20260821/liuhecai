# 套餐目录与续费报价交付

调查2026-11-24，首版只读报价交付2026-11-25；后续同日增加独立本地账户钱包锁价/购买实现（见[购买源契约](./membership-purchase-source-contract.md)）。当前入口可以提交本地账户钱包购买，但不接第三方/银行支付，不能当作源站付款规则已验证；既有本地演示续费仍保留且相互独立。

## 证据与实现

源站97–100页面记录、当前目录/会员/同档/升级/降档共5条GET响应及哈希见 [证据索引](./evidence/membership-renewal-index.json)。原站有效专业版只显示4档，同档1888元续期31天，升级企业版抵扣剩余价值，基础版降档返回409。本次没有注册、续费、转账或提交支付。

- [MembershipQuoteService.php](../backend/app/support/MembershipQuoteService.php)：同快照的本人/直属权限、套餐过滤、金额与资料校验、报价读取。
- [MembershipPurchaseService.php](../backend/app/support/MembershipPurchaseService.php)：本地账户钱包锁价意图与幂等购买提交；该路径不接第三方/银行支付。
- [参考目录](../backend/database/seeds/membership-plans-reference-20261124-v1.json)：本次观察的7档套餐（含TRIAL）及权益，携带固定版本与观察时间；不自动更新原站价格、不赋予本地账号权益。
- [ApiController.php](../backend/app/controller/ApiController.php)：源站兼容 `GET /api/invites/plans`、本地续费目录 `GET /api/invites/catalog`、`/{id}/renewal-options`、`/{id}/renewal-quote?planCode=...`，self指会话账号。
- [MembershipRenewalDialog.vue](../frontend/src/components/MembershipRenewalDialog.vue)、[样式](../frontend/src/membership-renewal.css)、[响应校验](../frontend/src/domain/membershipRenewal.js)：账号概览、套餐卡、权益、费用、15秒超时/重试、取消迟到响应、身份保护与手机内部滚动。
- [RewardsView.vue](../frontend/src/views/RewardsView.vue)：接入本人/直属续费，保留演示入口及订单明细。

编码前的页面、接口与本地规则见 [契约](./membership-renewal-contract.md)。金额以整数分计算，余期抵扣按整数微秒比例半入至分；余额与钱包实付比较，返利不能抵充支付前余额。未知PAID套餐、坏时间/比例/余额拒绝估价；超过一期余期的升级不猜测抵扣。

## 运行与验证

测试使用独立fixture，不写日常预览。报价服务 **198项** 断言通过（含各调用仅读取一次根状态、零写入检查），固定时钟复现源同档1888.00及升级抵扣291.90/实付2596.10。报价浏览器/HTTP **6/6**通过，原账号服务 **54/54**、单元 **27/27**通过。

| 验证 | 日志 |
|---|---|
| 报价服务与只读状态不变 | [198项断言](./verification/membership-renewal-service.txt) |
| 报价HTTP与浏览器 | [6条专项最终结果](./verification/membership-renewal-browser-final.txt) |
| 原账号服务 | [54项回归](./verification/membership-renewal-accounts-service.txt) |
| 邀请奖励三页 | [11/11](./verification/membership-renewal-rewards-regression.txt) |
| 邀请订单明细 | [5/5](./verification/membership-renewal-invitation-orders-regression.txt) |
| 账号注册与隔离 | [3/3](./verification/membership-renewal-accounts-regression.txt) |
| 原演示续费与奖励流水 | [1/1](./verification/membership-renewal-billing-regression.txt) |
| 前端单元 | [27项结果](./verification/membership-renewal-unit.txt) |
| 最终生产构建 | [成功，116模块](./verification/membership-renewal-build.txt) |

专项覆盖目录/会员字段、本人及直属权限、降档拒绝、正负/无效余额、真正钱包实付与净成本区分、相同/升级报价、无付款请求、390px内部滚动、焦点恢复、坏金额拒收、切换套餐迟到响应、身份切换和15秒超时。首次运行5条通过、1条发现重试按钮卸载后焦点落到body导致Escape失效；已将键盘监听限定在弹窗存活期间的document捕获阶段，增加焦点离开时的Tab约束，完整重跑6条通过，没有放宽断言。

订单回归还发现后台SSE刷新在点击过程中临时禁用搜索按钮，导致手动关键词没有发出。搜索与刷新现可取消旧读取，不因后台请求禁用；新增受控延迟场景验证搜索生效且旧响应不能覆盖结果。随后邀请11条、订单5条、账号3条和演示账务1条全部通过；连同报价专项共26条浏览器/HTTP流程。6个修改/新增PHP文件语法检查通过。

已目视检查 [桌面同档](./verification/local-renewal-same-plan-desktop.png)、[桌面升级](./verification/local-renewal-upgrade-desktop.png)、[桌面费用](./verification/local-renewal-upgrade-summary.png)、[手机卡片](./verification/local-renewal-mobile-top.png)、[手机费用](./verification/local-renewal-mobile-quote.png) 和 [错误报价](./verification/local-renewal-invalid-quote.png)。本地截图使用20%/15%测试比例，与原站0%实证明确区分。手机保留原站隐藏的续费入口；字体/部分间距、参考提示和数字分组仍有可见差异。

```powershell
Set-Location D:\liuhecai\backend
php scripts/membership-renewal-smoke.php
php scripts/account-organization-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:membership-renewal
npm run test:rewards
npm run test:invitation-orders
npm run test:accounts
npm run test:billing
npm test
npm run build
```

浏览器套件依次运行，独占5174/8789并自动管理隔离状态。最终端口检查确认5174/8789释放、5179未运行，8895仍为原PID 22832。最终构建`index-Bpe1Akc5.css`/`index-j2Ew28SQ.js`。部署同步更新PHP、参考目录及构建后的frontend/dist，完整重启webman主进程；无新增迁移或数据库表。参考目录是本地文件，账号/钱包仍读取JSON/MySQL app_state，本轮不声称新增MySQL专项通过。部署通用步骤见 [运行说明](./deployment.md)。

## 剩余差异

原站实证仅本人、专业版有效、0%返利的同档/升级/降档，不能证明多期余值、目录改价、历史成交价、非零返利、过期或直属代付规则。当前通用抵扣/返利公式为明确的本地参考实现，参考规则标记`sourceVerified=false`；本地购买响应会标记`paymentMethod=ACCOUNT_WALLET`、`externalPayment=false`，页面区分本地钱包与外部支付。

原站真实付款/返利/代付规则未核实；本地购买仅使用现有账户钱包，仍无第三方支付回调、退款或提现。注册套餐扣款、正式查看额度执行、真实结算/开奖源、完整后台与配套客户端仍未完整实现。购买新增MySQL迁移与并发/故障回滚专项虽已在独立验证库通过，生产部署仍需先备份并按016/017迁移。
