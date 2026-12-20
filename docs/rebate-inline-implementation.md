# 返利节点行内编辑与草稿过期恢复

2026-11-27。此前本地返利组织通过弹窗调整比例；现按发布组件改为节点内的比例输入和“保存比例”按钮。

## 源证据和边界

[源节点证据](./evidence/rebate-inline-contract-2026-11-27.json) 保存了现行组件SHA-256、UTF-16位置和请求/渲染片段：`editable` 控制编辑入口，最小值为当前比例+0.01、最大值为本人可分配比例、步长0.01，未上调或超过上限时不能保存。客户端提交前再次校验严格上调。

源账号的组织仍为空，未提交源站PUT。源服务端 `editable` 的计算与真实修改规则未验证。本地沿用已有直属关系、父/子比例和revision事务校验；只读新增的本地 `editable` 投影表示“直属、本人未到期、有上调空间”，不冒充源能力算法。前端只允许上调，未用静态客户端推断并替换后台API的历史政策。

## 交互和实现

- `InvitationService::organization()` 在返回DTO上添加布尔 `editable`，不修改持久状态、钱包或订单；间接节点、已达本人上限、本人零额度或已到期时只读。
- `RewardsView.vue` 用每节点输入/保存替代原比例弹窗；输入有当前比例、只能上调提示及明确的min/max/step。保存期间该节点输入和按钮禁用；其他节点可继续查看。
- `rewards.js` 检查直属/版本/能力标志，按百分之一精确校验；畸形比例或非布尔能力不会成为可写节点。
- 常规读取保留未改变版本节点的草稿；节点版本/比例改变时采用新的权威值，手动刷新显式重置草稿。保存返回必须匹配账号、递增revision和请求比例，不能用空200或其他目标DTO宣称成功。
- 已知保存成功后组织读取失败，提示已保存并保留新值，重读不重复PUT；结果不明时不显示成功，刷新组织核对实际值。保存和读取均绑定账号/标签代次，旧响应不能跨身份应用。

浏览器回归同时发现并修复真实的草稿恢复竞态：原先SSE/手动刷新会因 `!ready` 自动重新领取已经过期的账号草稿，导致用户点击前按钮消失。自动领取现仅在首次无草稿、无领取错误时发生；已过期/领取失败需显式重领。付费注册模式的重领按钮也已补齐，不再仅对试用开放。

## 验证与回放

| 检查 | 结果 | 记录 |
|---|---|---|
| 前端单元，含比例精度/能力/畸形组织 | 149/149 | [单元日志](./verification/rebate-inline-unit-2026-11-27.txt) |
| 本地能力投影及读取不写入 | 6项通过 | [能力检查](./verification/rebate-inline-service-2026-11-27.txt) |
| 账号服务、隔离、名额和草稿 | 55项通过 | [服务回归](./verification/rebate-inline-account-service-2026-11-27.txt) |
| 奖励、行内保存、未知/失败回执、真实HTTP与付费重领 | 20/20 | [奖励浏览器](./verification/rebate-inline-browser-2026-11-27.txt) |
| 账号隔离、手机查询/备注和只读组织 | 3/3 | [账号浏览器](./verification/rebate-inline-accounts-2026-11-27.txt) |
| 锁价、续费和丢响应重试 | 7/7 | [续费回归](./verification/rebate-inline-renewal-2026-11-27.txt) |
| 到期钱包、独立读取和身份恢复 | 9/9 | [到期回归](./verification/rebate-inline-access-2026-11-27.txt) |
| 前端生产构建 | 194模块 | [构建日志](./verification/rebate-inline-build-2026-11-27.txt) |

行内编辑专项先在明确fixture中验证范围、未改草稿、首次503重试、空回执核对和已保存后GET失败；再用隔离Webman创建真实直属测试账号，连续上调至5.25%和20%，确认revision递增及达到上限后控件转只读，钱包事件逐项未变。手机390px截图已目视检查，未横向溢出：[桌面](./verification/local-rebate-inline-desktop-2026-11-27.png)、[手机](./verification/local-rebate-inline-mobile-2026-11-27.png)。这些图不是源站非空数据。

以下浏览器套件共用5174/8789，顺序运行：

```powershell
Set-Location D:\liuhecai
php backend/scripts/rebate-editability-smoke.php
php backend/scripts/account-organization-smoke.php
Set-Location frontend
npm test
npm run test:rewards
npm run test:accounts
npm run test:membership-renewal
npm run test:membership-access
npm run build
```

## 发布

同步 `backend/app/support/InvitationService.php`、Vue领域逻辑、页面、CSS与完整dist，完整重启Webman以加载只读能力投影。无DDL、数据迁移或新环境变量，不运行seed。5180/8896已更新，重启备份为 `backend/runtime/preview-final-20261125.json.before-restart-20261127-204639` 及同名前缀security副本。只读探针确认两个奖励接口和返利组织GET成功、匿名401、新Vue含行内保存，37个非认证状态键与备份逐项一致，仍为28单/12业务员/2反馈。当前日常组织为空，不能把它当成非空能力证明；非空控件/政策仅由隔离fixture和服务断言覆盖。回执见[当前预览核验](./verification/rewards-transport-preview-2026-11-27.json)。

```powershell
Set-Location D:\liuhecai
python tools/verification/verify-rewards-transport-preview.py
node tools/verification/verify-local-stack.mjs
```

已有安装须保留当前JSON/MySQL状态，回退代码时同样成套回退，不能用旧数据快照覆盖之后的合法变化。

本轮没有操作源站账号、比例、订单或资金。总目标中的源后台写行为、实际返佣/结算及完整视觉等价仍未证明。
