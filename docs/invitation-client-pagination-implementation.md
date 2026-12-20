# 邀请账号完整快照与浏览器内筛选分页

2026-11-27。本轮将邀请账号列表从按页查询改为完整账号范围读取，再在浏览器内筛选和分页。

## 源证据

发布组件的 `mi/hi/gi/_i` 从完整账号数组计算状态计数、关键词匹配和10条分页；状态切换仅回第一页。查找和刷新会重新读取完整账号集合，查找应用trim后的词，刷新清空词并保留状态。按id合并刷新结果时保留展开状态。哈希、位置和片段见[源客户端证据](./evidence/invitation-list-client-contract-2026-11-27.json)。源账号没有直属下级，非空服务端返回及写策略仍未观察到。

## 接口与代码

| 表面 | 当前实现 |
|---|---|
| 无查询参数 `GET /api/invites` | 返回 `complete:true,self,items,summary`；items为本人及全部直属未删除账号，保留公开本地DTO和注册元数据 |
| 带page/status/keyword等查询的 `GET /api/invites?...` | 保留旧的服务端分页/筛选，供既有本地消费者使用 |
| Vue邀请列表 | 无page/status/keyword参数读取完整快照；状态切换和翻页不发请求，查找/刷新重新读取 |
| 注册/备注/删除/续费 | 写路径和事务保持原实现，成功后重新读取完整快照 |

`InvitationService::snapshot()` 只读一次根状态，复用当前账号目录及直属边界；不保存新的集合、不写业务数据。客户端 `invitationSnapshot()` 要求完整标志、本人记录、当前会话身份、有效版本和唯一的直属账号集合，并核对“本人+直属人数”与实际数组长度，不能将一个分页响应当成完整列表。未知状态（含原型属性名）不参与计数。

返利组织响应同时提供源客户端使用的 `nodes/ownRate/totalCount` 别名和本地页面使用的 `items/self/total` 字段；邀请快照也提供 `ownAccount/invites` 及统计别名，页面仍以 `self/items/summary` 为权威。所有别名来自同一只读集合，行内编辑继续提交本地版本/比例事务。别名只对齐已观察的字段名，不声称源服务端身份或写入政策相同。

`invitationPage()` 从同一完整集合计算显示页与四类状态计数。计数包括本人，搜索不改变计数；请求中的页码超出新集合范围时收敛。迟到读取应用当前筛选和页码，旧请求不能盖过更新的显式查找。失败/畸形读取保留上次完整集合，仍可从该集合切状态和翻页。

展开的账号暂时因搜索或分页不可见时保留其ID；清空搜索后可恢复。只有新的权威完整集合移除了账号，或切账号/标签时才清理其展开上下文。订单统计仍由既有本地接口读取，服务端业务日/计数政策未因此视为源站等价。

实现位置：`backend/app/support/InvitationService.php`、`backend/app/controller/ApiController.php`、`frontend/src/domain/rewards.js`、`frontend/src/views/RewardsView.vue`。无DDL、新环境变量或数据迁移。

## 验证

| 检查 | 结果 | 记录 |
|---|---|---|
| 单元：完整性、身份/直属范围、状态计数、查询、分页与缩短收敛 | 154/154 | [单元](./verification/invitation-client-unit-2026-11-27.txt) |
| 服务：本人+25直属、完整读取、公开字段、排除外人/间接/删除、旧分页及无写入 | 8项通过 | [快照服务](./verification/invitation-client-service-2026-11-27.txt) |
| 奖励：筛选/翻页无HTTP、重新读取、取消/迟到及不完整回执 | 21/21 | [浏览器](./verification/invitation-client-browser-2026-11-27.txt) |
| 真实账号隔离、超过一页的账号、手机查询/备注 | 3/3 | [账号回归](./verification/invitation-client-accounts-2026-11-27.txt) |
| 最终读取边界：纯分页/筛选、迟到读取和完整标志下的错误人数 | 3/3 | [定向复验](./verification/invitation-client-boundaries-2026-11-27.txt) |
| 近30业务日统计、展开恢复、迟到/超时与身份隔离 | 5/5 | [邀请订单](./verification/invitation-client-orders-2026-11-27.txt) |
| 锁价/购买/未知结果恢复 | 7/7 | [续费](./verification/invitation-client-renewal-2026-11-27.txt) |
| 到期访问、独立余额与身份恢复 | 9/9 | [到期](./verification/invitation-client-access-2026-11-27.txt) |
| 演示续费/转账/返利及实时通知 | 1/1 | [计费](./verification/invitation-client-billing-2026-11-27.txt) |
| 生产构建 | 194模块 | [构建](./verification/invitation-client-build-2026-11-27.txt) |

套餐卡片测试的fixture现明确声明“不可创建试用”。原fixture通过覆盖掉整个summary意外省略该字段；完整快照合并元数据后恢复了试用选项，导致原本用于验证六种正式套餐的场景多出试用卡。修正的是测试前提，未放宽六卡断言。

浏览器套件共用5174/8789，顺序运行：

```powershell
Set-Location D:\liuhecai
php backend/scripts/invitation-snapshot-smoke.php
Set-Location frontend
npm test
npm run test:rewards
npm run test:accounts
npm run test:invitation-orders
npm run test:membership-renewal
npm run test:membership-access
npm run build
```

## 部署与边界

前后端成套发布完整dist和上述PHP，重启Webman；也可先发布新PHP，再发布Vue。新Vue要求无查询GET返回显式完整标志，不能连接旧PHP。带查询的旧接口保留，旧Vue分页读取与现有余额摘要读取继续走该接口。保留JSON/MySQL状态，不运行seed。

日常5180/8896已更新，重启备份为 `backend/runtime/preview-final-20261125.json.before-restart-20261127-210619` 及同名前缀security副本。回读确认完整快照 `complete:true`、带查询读取仍有分页、匿名401；新Vue含客户端分页代码，37个非认证状态键保持一致，仍为28单/12业务员/2反馈。当前账号无直属下级，不能用日常空组织替代非空服务验证；非空范围由25直属服务fixture和真实隔离Webman账号流程覆盖。回执见[预览核验](./verification/rewards-transport-preview-2026-11-27.json)。

```powershell
Set-Location D:\liuhecai
python tools/verification/verify-rewards-transport-preview.py
node tools/verification/verify-local-stack.mjs
```

本地完整快照仍是本地DTO；没有将其描述成源站 `ownAccount/invites` 字段的逐项协议等价。此次对齐的是已证客户端读取、筛选和分页流程。源后台成功会话、非空返佣/结算和完整视觉等价仍未证明。
