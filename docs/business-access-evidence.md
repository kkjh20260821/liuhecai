# 业务路由与菜单权限：源发布资源静态证据

核对日期：2026-11-25。只读取 `index-DjsMS4mC.js`、`ManagementHeader-CINVU7Z9.js` 和已有 `routes-static.json` 三份保存文件；没有网络请求、浏览器操作或应用代码修改。结论均为静态证据，不能当作源站某个角色或 API 的运行结果。

[证据索引](./evidence/business-access-static-index.json) 保存三文件 SHA-256、25 条完整路由声明及 41 段原文。片段使用零起点 UTF-16 code unit 偏移、左闭右开区间，附片段 UTF-8 SHA-256；所有片段已回读验证。现行服务端权限、账号可能获得的角色组合和会话权限更新方式均不在这三文件的证明范围内。

## 业务守卫的准确顺序

1. 手机 query 规范化先行，但管理、管理公开入口、查账码域排除在这个规则外。无 `window.dafuhaoDesktop` 的微信入口随后先转 `home`。
2. 管理公开页直接放行；查账码域检查 `Gi()`，失败转财务登录；管理域检查 `wi()` 的角色中是否含 `SUPER_ADMIN` 或 `ADMIN`，失败转对应独立登录页。
3. 已有缓存身份、没有 `new=1` 的登录页转首页；其他 `meta.public` 路由直接放行。
4. 普通业务读取身份 `u()`。到期账号允许 `feedback` 和 `rewards` 的非 `rebates` 标签，其余转 `rewards?tab=rewards`。未到期账号访问 `trial-expired` 转首页。
5. 依次检查 `requiredPermission`、单个 `requiredRole`、任一 `requiredRoles`；失败转首页并附 `forbidden`。这部分没有 `SUPER_ADMIN` 豁免。
6. 只有“含 ADMIN 且不含 SUPER_ADMIN”的身份追加 `BUSINESS_*` 模块门禁；缺失模块权限时执行下表之后的回退。
7. 微信入口通过上述检查后调用原生打开函数；有来源路由名则取消导航并保留来源，无来源路由名则转首页。其余通过。

证据：`global-business-guard`、`mobile-query-normalization`、`guard-membership`、`guard-feature-and-role`、`guard-restricted-admin`。

| 业务页面 | 路由自身条件 | 受限 ADMIN 追加条件 |
|---|---|---|
| `/` | 无额外 feature/role meta | `BUSINESS_DATA_CENTER` |
| `/sales`、`/sales/add`、`/sales/manager-replenishment/edit` | 无额外 feature/role meta | `BUSINESS_SALESPERSONS` |
| `/wechat-auto-prototype` | `WECHAT_AUTOMATION`，有桥后进入身份检查 | `BUSINESS_SALESPERSONS` |
| `/bet-details` | `ORDER_REVIEW` | `BUSINESS_ORDER_REVIEW` |
| `/issues` | `SUPER_ADMIN` 或 `BOSS` | `BUSINESS_ISSUES` |
| `/download` | 无额外 feature/role meta | `BUSINESS_DOWNLOAD` |
| `/rewards` | 无额外 feature/role meta | `BUSINESS_INVITES` |
| `/subscription`、`/devices`、`/tutorials` | 无额外 feature/role meta | `BUSINESS_ACCOUNT`，按准确 path 匹配 |
| `/feedback` | 无额外 feature/role meta | 没有对应 BUSINESS 条件 |

25 条声明没有任何实际使用单个 `requiredRole` 的路由，只有共享守卫支持这一字段。开奖角色失败的 `forbidden` 为 `SUPER_ADMIN,BOSS`；统计明细 feature 失败为 `ORDER_REVIEW`。

模块失败的回退优先级是：数据中心 → 业务员 → 统计明细 → 开奖 → 邀请 → 订阅 → 下载；检查对应 `BUSINESS_*` 是否在权限数组中。均无则转 `admin-dashboard`。**这个查找没有同时检查目标页的 feature/role 条件**，也没有把原 query/hash 带入返回的 `{path}`。

## 头栏与设置菜单

共享头栏定义受限管理员 `N = includes(ADMIN) && !includes(SUPER_ADMIN)`，`P(permission) = !N || permissions.includes(permission)`。证据：`header-policy-computeds`、`header-nav-render`、`header-wechat-button`。

| 控件 | 源条件 |
|---|---|
| 数据中心 / 业务员 / 下载 | 对应 `P(BUSINESS_*)` |
| 统计明细 | 预览表达式为真，或：受限 ADMIN 有 `BUSINESS_ORDER_REVIEW`，其他身份有 `ORDER_REVIEW` |
| 开奖数据 | 预览表达式为真，或：具有 `SUPER_ADMIN`/`BOSS` 且 `P(BUSINESS_ISSUES)` |
| 意见反馈 | 无角色/权限条件，内部可显示未读数 |
| 全自动工作台按钮 | 原生桥存在，且 `WECHAT_AUTOMATION`，且 `P(BUSINESS_SALESPERSONS)` |
| 设置 / 刷新 / 退出 | 没有额外 BUSINESS 条件 |

预览表达式是 `s('/').query.preview === '1'`；`s` 来自未在本次范围读取的 `usePreviewNavigation`。可确证它影响这两个菜单判断，不能只凭该调用断言任何 URL 上 `preview=1` 的具体运行效果；共享路由守卫没有对应权限豁免。

设置使用同样的受限管理员判断。订阅、设备、教程分别要求 `V(BUSINESS_ACCOUNT)`，邀请奖励要求 `V(BUSINESS_INVITES)`。**充值、修改密码没有这类条件**。日志入口由桥的 `sendCurrentEvidence` 决定；检查客户端更新由 `checkForUpdates` 函数能力决定。证据：`settings-policy-computeds`、`settings-render`。

充值弹窗与邀请页共享 API：加载 `GET /api/invites` 和 `/api/invites/plans`，提交 `POST /api/invites/{id}/wallet-transfer`。因此不能从 `/rewards` 页门禁直接推导全部 `/api/invites` 接口都必须要求 `BUSINESS_INVITES`。证据：`invite-shared-api-wrappers`、`shared-downline-wallet-loader`。API 本身是否拒绝某类管理员，只能由服务端或运行响应证明。

共享列表可读也不等于可以进入邀请注册或返利页面：受限 ADMIN 的 `/rewards` 仍经过 `BUSINESS_INVITES` 路由检查；源设置保留充值按钮这一事实，没有解除页面守卫或证明注册、备注、删除、返利调整等 API 的授权。

## 身份读取和导航异常

`guard-auth-errors` 明确区分：

- `AUTH_CONTEXT_CHANGED`：取消导航，不清空身份、不转登录。
- `ADMIN_DOMAIN_FORBIDDEN`：来源不是 login 时显示“账户密码错误”/“登录失败”，然后继续抛出错误。
- HTTP 401：转 `login?redirect=to.fullPath`。
- 其他身份读取异常：来源不是 login 时显示“暂时无法确认登录状态，请检查网络或稍后重试”/“页面打开失败”，随后抛出；不等同于登出。

独立导航错误钩子记录错误，按“账号槽 + 当前身份 id”限定归属；已被业务异常呈现或已有弹窗则不重复提示。未呈现的错误提示保存未提交内容，并提供“重试打开”；重试要求身份作用域与来源页都没变化。证据：`navigation-error-helper`、`navigation-error-binding`。这些条件适用于全部业务导航，不限微信入口。

## 矛盾组合与实现边界

下面是静态推导，不是源站已实际存在的账号或浏览器复现：

| 假设身份 | 静态结果 |
|---|---|
| `ADMIN+BOSS`，只有 `BUSINESS_ORDER_REVIEW` | 头栏统计明细可见；该页缺 `ORDER_REVIEW` 回首页；首页缺模块权限又选统计明细，可能循环 |
| `ADMIN`，只有 `BUSINESS_ISSUES` | 首页回退开奖；开奖缺 BOSS/SUPER_ADMIN 回首页，可能循环 |
| `SUPER_ADMIN`，无 `ORDER_REVIEW` | 不受 BUSINESS 模块门禁，但统计明细路由仍拒绝；非预览菜单也隐藏 |

源服务端可能总是成组授予这些权限，当前没有证据排除或证实。重建若过滤不可达候选、防止循环，或让菜单条件严格等于路由条件，应记录为本地一致性选择，不把它写成源原判断式。

这三份资源不能证明：API 方法级授权、跨账号/组织范围、用户可被赋予的角色集合、后台和业务身份的实际关联、会话内权限撤销何时生效、预览数据的隔离，以及到期账号完整服务端读写白名单。也不能把导航隐藏当作安全检查，或据有多个 `BUSINESS_*` 字符串认定现有后台已完整实现。
