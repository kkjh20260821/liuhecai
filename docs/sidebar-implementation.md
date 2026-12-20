# 共享业务员侧栏交付

2026-11-28侧栏结算回读已接通：源形状`GET /api/bets/settlements`、正负金额、待结算/空账区分、SSE自动更新、断网保留上次值、彩种/账号与迟到响应隔离；服务29、MySQL9、网页3/3、原侧栏6/6、通知回归1/1、单元167/167、203模块构建通过。日常37业务键及28单/12业务员/2反馈保持，无新增DDL。[代码、语义与运行](./sidebar-settlement-implementation.md)。

更新：2026-11-24。业务员录单、业务员配置和开奖页面已使用同一套侧栏；搜索、选择、新增、修改、删除确认与账号隔离均已验证。未知结算金额保持“—”。

## 源站证据与边界

原站82/83记录了普通业务员的“修改资料 / 删除业务员”菜单及删除确认；确认已取消，没有发送删除。84记录切换业务员后的 `/sales` 页面，不携带 salesperson query；账号级选择记忆还由发布资源核对。管理员补货项只有修改入口。证据与资源身份见 [契约审计](./evidence/sidebar-contract-audit.json)，可在项目根目录执行 `node tools/research/sidebar_contracts.mjs` 重建六段静态证据和文件哈希；该命令只读取本地资源。

原站确认文案提到业务员登录账号停用、退出登录及保留历史。当前本地业务员资料尚未映射为独立登录账号，所以本地只执行既有业务员软删除：从有效列表及后续录单中隐藏，保留历史订单；不会禁用拥有这份资料的主账号。不能把确认框文案当作已验证的源站最终写入行为。

## 代码与行为

| 文件 | 作用 |
|---|---|
| `frontend/src/state/salespeople.js` | 按当前账号管理列表与选择；账号切换清空旧列表并拒收旧响应；15秒超时、请求合并、强制刷新与失败重试 |
| `frontend/src/components/SalesSidebar.vue` | 共用搜索、人员卡片、新增、修改/删除菜单、确认与结果回读；键盘及焦点管理 |
| `frontend/src/sales-sidebar.css` | 桌面250px侧栏、760px以下横向人员卡片、不会被滚动容器裁切的菜单；配置页宽度修正 |
| `frontend/src/views/SalesView.vue`、`SalesFormView.vue` | 录单、配置共用列表与选择；保存/删除回读列表；保留旧 salesperson query 兼容 |
| `frontend/src/components/IssueSalesSidebar.vue` | 保留既有组件路径，内部复用 SalesSidebar |
| `frontend/tests/browser/sidebar.spec.js` | 五项隔离端到端验证，含真实本地账号切换与延迟旧响应 |

选择仅以ID保存到 `dfh:salesperson:v1:<encodedAccountId>`，不把姓名、配置、密码写入该存储。跨页、刷新及同账号其他标签可恢复选择；列表确认所选人员已被删除时回到管理员。点击卡片进入 `/sales`，同时清除过时的 salesperson query，保留 mobile/preview 参数。

删除需要确认，取消不发写请求。若成功响应丢失，菜单先回读详情；确认404后更新列表，不重复删除订单。管理员没有删除菜单且后端也拒绝删除管理员。配置页原有删除按钮继续沿用既有实现；本轮的丢响应恢复专项覆盖共用侧栏删除入口。

配置表单同时兼容源站预处理规则的空排除字段。简单文本替换已可用于本地快捷统计；局部排除、整条跳过等复杂算法仍缺有效运行样本，详见 [预处理契约](./preprocess-contract.md)。本轮未增加猜测规则。

## 验证与回放

在 `D:\liuhecai\frontend` 依次执行：

```powershell
npm run test:sidebar
npm run test:pairing
npm run test:issues
npm run test:orders
npm run test:quick
npm test
npm run build
```

浏览器套件依次运行。侧栏、开奖、订单与快捷套件自动使用独立5174/8789与新JSON状态；配对/微信入口使用5176及API拦截，不启动业务后端。不会写入源站或日常预览。

| 验证 | 实测结果 | 日志 |
|---|---|---|
| 侧栏 | 5/5 | [sidebar-browser.txt](./verification/sidebar-browser.txt) |
| 微信入口及原配对 | 10/10 | [wechat-entry-browser.txt](./verification/wechat-entry-browser.txt) |
| 开奖回归 | 7/7 | [sidebar-issues-regression.txt](./verification/sidebar-issues-regression.txt) |
| 订单回归 | 4/4 | [sidebar-orders-regression.txt](./verification/sidebar-orders-regression.txt) |
| 快捷统计回归 | 7/7 | [sidebar-quick-regression.txt](./verification/sidebar-quick-regression.txt) |
| 开奖服务 | 82/82 | [sidebar-issues-service-regression.txt](./verification/sidebar-issues-service-regression.txt) |
| 单元及最终构建 | 24/24；104模块生产构建成功 | [单元](./verification/sidebar-unit.txt)、[构建](./verification/sidebar-build.txt) |

五项侧栏流程覆盖跨页/刷新选择、修改菜单、取消不删除、丢成功响应回读、历史两个子项10/20保留、管理员保护、键盘菜单、390px菜单/表单无溢出、列表失败重试后恢复管理员，以及旧账号迟到响应不会覆盖新账号。跨账号测试发现测试fixture缺失membershipStatus等身份字段，已补齐 `backend/scripts/issues-fixture.php` 并通过语法与82项服务回归；没有修改应用PHP逻辑。

已目视检查 [配置页](./verification/local-sidebar-form.png)、[390px菜单](./verification/local-sidebar-mobile-menu.png) 和 [删除确认](./verification/local-sidebar-delete.png)。这证明本模块当前布局与交互可用，不代表全站逐像素一致。

## 部署与存储

当前预览 [http://127.0.0.1:5178/sales](http://127.0.0.1:5178/sales) → 8894。入口 `local-demo-gate`，账号 `demo@example.test`，密码 `ChangeMe_12345`。本轮应用改动仅在前端，现有开发预览热更新即可；生产运行 `npm ci`、`npm run build` 后发布 dist。本轮无需重启已有最新webman或执行新迁移。

收尾只读健康检查两端均返回200。与开奖升级前私有备份比较，28订单、12业务员、2反馈、0附件、个人偏好及邀请/会员/账务/配对字段内容均未变，记录见 [sidebar-preview-health.json](./verification/sidebar-preview-health.json)。该报告不含会话或凭据。

列表与软删除继续使用已登录账号的既有API和业务分区；JSON/MySQL app_state存储结构不变，没有新增表或MySQL专项验证。恢复前端旧版本无需恢复业务状态文件，也不应覆盖部署后新增业务数据。

微信入口的权限、桥接及单Cookie账号槽限制另见 [微信工作台契约](./wechat-workspace-contract.md)。真实桌面工作台、业务员登录账号联动、源站删除落库结果及结算金额尚未完成等价验证。
