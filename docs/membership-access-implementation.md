# 会员到期访问与奖励钱包交付

2026-11-25。已将 webman 现有 `account.trialExpired` 接入全部业务路由和奖励页。到期账号仍可登录，普通业务页转 `/rewards?tab=rewards`；保留续费方案、钱包流水、反馈和退出。真实付款仍未开放。

## 原站依据

编码前已写 [页面与交互契约](./membership-access-contract.md)。公开首页仍引用原入口脚本；六个现行发布资源与既有文件哈希一致，精确切片和 SHA-256 见 [证据索引](./evidence/membership-access-index.json)。**本次源站到期分支来自静态代码，不是到期账号实测**：浏览器连接报 `GetCursorPos` 拒绝访问，已知源账号未到期，未修改其权益或发起付款。

发布代码明确：到期账号仅保留反馈及非返利管理的奖励页；过期和未过期账号均被守卫从旧 `/trial-expired` 组件转走。奖励页切换“奖励钱包”标题、独立头栏、“续费/奖励明细”两标签、本人续费引导和余额摘要，隐藏注册表单。直属行显示“账号到期后不可代续”。

## 代码与接口

| 文件 | 作用 |
|---|---|
| [membershipAccess.js](../frontend/src/domain/membershipAccess.js) | 统一到期路由决策，保留手机参数、处理旧到期页 |
| [router.js](../frontend/src/router.js) | 登录后、深链接和导航统一检查；保留后台、财务、公开配对各自规则 |
| [api.js](../frontend/src/api.js) | 对 `TRIAL_EXPIRED` / `MEMBERSHIP_EXPIRED` 通知守卫重新读取本人身份；旧身份的迟到响应不覆盖新登录 |
| [AppShell.vue](../frontend/src/views/AppShell.vue) | 到期精简头栏、反馈/刷新/退出；不加载业务期次；刷新后恢复当前会话入口 |
| [RewardsView.vue](../frontend/src/views/RewardsView.vue) / [样式](../frontend/src/rewards.css) | 到期两标签、本人只读报价、余额与流水同响应、失败保留快照、隐藏注册及代续入口 |
| [测试 fixture](../backend/scripts/membership-access-fixture.php) | 独立到期试用/正式/可恢复/有效账号，仅测试服务器加载 |
| [浏览器测试](../frontend/tests/browser/membership-access.spec.js) / [配置](../frontend/playwright.membership-access.config.js) | 真实 webman 与 Vue 的到期流程；部分异常响应受控注入 |

业务 API 与数据库未新增。复用 `/api/auth/me`、`/api/invites`、`/api/invites/rewards`、奖励事件流、报价、反馈和退出接口。`AuthService` 从账号目录实时计算到期状态；`AccountStore` 和邀请写服务仍在事务内阻止到期写入。历史业务 GET 现有读取行为未变，前端守卫不等于服务端读取白名单。

余额与流水使用同一个奖励响应；到期页缺失/格式错误的余额会触发错误和重试，保留上次成功快照。普通预览保持 `paymentAvailable=false`；仅隔离浏览器 fixture 显式开启本地演示钱包购买以验证续费恢复，不代表正式支付。到期子账号不能使有效本人被误跳转。账号切换后的旧身份响应也不能回填。

本地两项明确选择：反馈页使用同样精简头栏；根据已有后端写入限制隐藏到期账号的备注/删除等写按钮。源代码虽保留部分控件，没有成功写入实证。无桌面桥的微信入口额外保留 `mobile=1`，其它入口参数仍不带入首页。

## 验证与回放

专项 **8/8** 已通过，覆盖：入口/账号登录、14个受限深链接、银行入口别名、尾斜杠、公开后台登录、手机参数、真实到期写入403且数据不变、本人报价、下级不能代续、余额异常、反馈、退出失败重试、当前会话权益恢复、有效账号不会误跳及迟到身份隔离。专项未捕获浏览器 `pageerror`。

“权益恢复”使用隔离 fixture 已有的**本地演示续费**验证，不证明源站支付或正式续费已实现。两条业务异常测试对 `TRIAL_EXPIRED`/身份响应做受控替换，分别验证跳转与迟到响应隔离；其他身份与业务请求由真实 webman 服务提供。

| 检查 | 证据 |
|---|---|
| 到期专项 8/8 | [最终日志](./verification/membership-access-browser-final.txt) |
| 奖励页回归 11/11 | [日志](./verification/membership-access-rewards-regression.txt) |
| 续费报价回归 6/6 | [日志](./verification/membership-access-membership-renewal-regression.txt) |
| 微信入口回归 8/8 | [日志](./verification/membership-access-wechat-regression.txt) |
| 账号组织回归 3/3 | [日志](./verification/membership-access-accounts-regression.txt) |
| 共用导航/钱包回归 5/5 | [日志](./verification/membership-access-shell-regression.txt) |
| 前端单元 27/27 | [日志](./verification/membership-access-unit.txt) |
| 117模块生产构建 | [日志](./verification/membership-access-build.txt) |

合计 **41条浏览器/HTTP流程** 通过。初次专项发现无桥微信入口丢失手机参数，已修复并重跑成功；初次日志保留在 `verification/membership-access-browser.txt`。两个新增/修改测试启动 PHP 文件语法通过。没有后端业务源码改动、迁移或新增 MySQL 专项。

四张截图均已人工检查：

- [桌面奖励钱包](./verification/local-expired-wallet-desktop.png)
- [桌面本人续费入口](./verification/local-expired-renewal-desktop.png)
- [390px续费引导](./verification/local-expired-renewal-mobile.png)
- [390px钱包流水](./verification/local-expired-wallet-mobile.png)

运行专项及必要回归：

```powershell
Set-Location D:\liuhecai\frontend
npm ci
npm run test:membership-access
npm run test:rewards
npm run test:membership-renewal
npm run test:accounts
npm run test:shell
npx playwright test --config=playwright.pairing.config.js wechat-entry.spec.js
npm test
npm run build
```

专项自动管理 5174/8789，使用 `backend/runtime/verification-browser-membership-access-*.json` 的独立状态。fixture 仅测试时启用演示账务，普通运行配置不变；无需人工种子或修改日常账号到期时间。不要把测试账号写入生产配置。

公开源资源复核（不需要凭据）：

```powershell
Set-Location D:\liuhecai
node tools/research/capture_membership_access.mjs
```

## 部署与剩余范围

新版前端产物为 `frontend/dist`；本轮没有新后端接口或数据库表，但需配套此前已交付的邀请/报价后端。部署完整前端产物，保留 Nginx 的 SPA fallback；常规新安装见 [部署文档](./deployment.md)。本轮未重启日常预览进程，8895及更早后台不包含此前新增报价接口，不宜用旧后端验证报价功能。回退只需恢复上一版前端产物，无数据回滚要求。

源到期身份的运行截图、正式付款后的权益恢复、源服务端到期读取规则、像素级对比仍待补证。此模块不补齐支付、结算、开奖调度、完整后台或客户端/OCR；全站一致目标仍未完成。
