# 业务模块权限与导航恢复交付

2026-11-25。业务路由、共用菜单和webman模块API已接入角色/权限判断。账号目录的授权变化在现有会话中立即生效；身份读取503不再当作未登录，保留原页面及输入并提供重试。

## 证据及实现范围

先完成 [编码前契约](./business-access-contract.md)，另由独立静态核对整理 [规则与风险报告](./business-access-evidence.md)。[静态索引](./evidence/business-access-static-index.json) 包含25条路由、41段精确代码片段和3文件哈希；[公开GET核对](./evidence/business-access-live-index.json) 证实当前首页仍引用同一入口脚本，入口和共用头栏两份JS与静态文件一致。没有源站受限管理员运行身份，不能将这些静态规则宣称为源服务端授权实测。

- 统计明细要求 `ORDER_REVIEW`；开奖需要 `SUPER_ADMIN` 或 `BOSS`；微信工作台仍要求 `WECHAT_AUTOMATION`。
- ADMIN且非SUPER_ADMIN追加七类 `BUSINESS_*` 模块门禁，普通BOSS不要求这些模块标记。SUPER_ADMIN仅豁免模块门禁，不豁免路由明确的特性条件。
- 回退候选沿用原站顺序，但本地跳过无法通过特性/角色条件的候选，避免不完整授权造成循环。菜单同样隐藏无法进入的目标；这是针对源静态规则矛盾组合的本地选择。
- 反馈、改密、退出和共用充值保持独立能力。充值无需邀请页面权限；其直属下级读取改用新的共享只读接口，返利树仍受邀请模块限制。
- `AUTH_CONTEXT_CHANGED` 取消导航；401转登录并保留目的地；其他身份读取错误保留页面并可重试。初始打开失败也可重试；迟到的旧导航身份不会覆盖新导航。

## 文件与接口

| 文件 | 作用 |
|---|---|
| [businessAccess.js](../frontend/src/domain/businessAccess.js) | 业务路由条件、七类模块、无循环回退候选 |
| [router.js](../frontend/src/router.js) | 到期优先、权限检查、身份错误分类、导航代次保护 |
| [AppShell.vue](../frontend/src/views/AppShell.vue) | 桌面/手机共用菜单、设置、刷新后重新判断权限 |
| [微信入口适配](../frontend/src/domain/wechatWorkspaceEntry.js) | 复用同一业务权限判断 |
| [提示状态](../frontend/src/state/wechatWorkspaceEntry.js) / [提示组件](../frontend/src/components/WechatWorkspaceEntryNotice.vue) | 保留原生工作台提示，增加有键盘焦点管理的导航重试 |
| [BusinessAccess.php](../backend/app/support/BusinessAccess.php) / [ApiController.php](../backend/app/controller/ApiController.php) | 本地API模块策略，在读取/写入控制器前检查；共享接口明确排除 |
| [AuthService.php](../backend/app/support/AuthService.php) | 每次按账号目录投影roles/permissions/displayName，不沿用旧会话授权 |
| [InvitationService.php](../backend/app/support/InvitationService.php) / [充值弹窗](../frontend/src/components/DownlineWalletDialog.vue) | 只读取未删除直属下级，不借用完整返利组织树 |

新增 `GET /api/invites/wallet-recipients`：需要有效业务会话，返回 `{self, items}`，一次返回全量未删除直属下级。响应使用账号公开投影，不包含密码、会话或孙级/兄弟账号；弹窗继续过滤停用和到期下级。这个支持接口属于本地设计，未声称源站存在同路径。

API模块映射见 [契约](./business-access-contract.md)。同一订单API被业务员页和统计页共用，因此允许受限管理员的 SALESPERSONS 或 ORDER_REVIEW 任一模块；不会把所有订单接口一律当统计页专属。源码无法证明的服务端授权规则已明确作为本地策略，不以隐藏按钮替代HTTP检查，也不声称此轮完成所有特性权限。

没有新数据库表或迁移，已有账号授权不变，不自动授予任何权限。两处旧测试fixture此前在同一身份会话中伪造多个角色，现改成独立账号，其原403/200断言保留。

## 验证

服务专项 **30项**、账号服务回归 **54项**、权限浏览器/HTTP专项 **8/8**、微信入口 **8/8**、到期流程 **8/8**、前端单元 **27/27**、118模块生产构建及7个PHP文件语法检查已通过。

| 验证 | 日志 |
|---|---|
| 服务层：会话授权即时变化、停用、共享钱包、只读及跨账号边界 | [30项](./verification/business-access-service.txt) |
| 账号组织、会话与分区回归 | [54项](./verification/business-access-accounts-service.txt) |
| 页面/API权限矩阵、直接写入拒绝、共享充值、回退循环、503/401和迟到身份 | [8条最终日志](./verification/business-access-browser-final.txt) |
| 微信入口 | [8条](./verification/business-access-wechat-regression.txt) |
| 到期与恢复 | [8条](./verification/business-access-membership-regression.txt) |
| 前端单元 | [27项](./verification/business-access-unit.txt) |
| 生产构建 | [118模块](./verification/business-access-build.txt) |

专项HTTP测试覆盖七类单模块管理员互相访问、共享订单读取、手动/快捷录单/业务员/草稿/设备等拒绝路径及拒绝后状态不变。共享充值使用隔离fixture的本地模拟资金，仍不代表正式支付。

初次专项有一条测试选择器把“订阅管理”的说明“充值记录”也匹配为充值菜单；改为精确可访问名称后8条全部通过。初始日志保留在 `verification/business-access-browser.txt`。截图均已人工检查：

- [桌面受限导航](./verification/local-business-permissions-desktop.png)
- [390px受限导航](./verification/local-business-permissions-mobile.png)
- [网络异常保留注册草稿并重试](./verification/local-business-navigation-retry.png)

## 运行与部署

```powershell
Set-Location D:\liuhecai
node tools/research/capture_business_access.mjs
php backend/scripts/business-access-smoke.php
php backend/scripts/account-organization-smoke.php
Set-Location D:\liuhecai\frontend
npm ci
npm run test:business-access
npm run test:membership-access
npx playwright test --config=playwright.pairing.config.js wechat-entry.spec.js
npm run test:issues
npm run test:orders
npm run test:shell
npm run test:accounts
npm test
npm run build
```

浏览器专项自动管理5174/8789及 `verification-browser-business-access-*.json` 独立状态，源资源脚本只GET公开文件，无凭据。授权服务测试同样只写独立验证状态。

部署时必须同时更新前端与PHP源码并按 [部署步骤](./deployment.md) 重启webman主进程，让新增直属下级API生效。未新增环境变量；本轮没有重启日常预览或覆盖其数据。当前旧PHP预览不包含该新接口。回退需同时恢复前后端代码，无数据迁移回滚。

剩余范围：源受限角色真实行为、后台角色编辑UI、数据中心次数/单业务员/补货等特性授权、完整后台、支付/结算、真实客户端与OCR仍未完成。
