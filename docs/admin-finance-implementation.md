# 后台会员与资金模块：实现及验证

更新：2026-11-24。此模块是本地可运行实现，不是原站后台运行验收。来源为 [后台静态契约](./admin-finance-analysis.md)；提供的源站业务账号没有后台权限。原站内部排版、会员非空字段和真实钱包业务规则仍待补证。

## 交付内容

| 层 | 文件 | 实际行为 |
|---|---|---|
| Vue 页面 | `frontend/src/views/AdminView.vue` | 三类工作台：平台管理员、财务管理员、授权码访客；数据总览、会员分页/搜索、资金筛选/分页/汇总、钱包确认、加载/错误/退出 |
| 登录 | `frontend/src/views/AdminLoginView.vue` | 管理员登录；财务授权码大写/字符过滤/19 字符上限；财务管理员保留财务入口 |
| webman 路由 | `backend/app/controller/ApiController.php` | 独立管理员和授权码 Cookie 验证；按 URL 前缀选择身份；每次读取验证 scope 与有效期 |
| 账本服务 | `backend/app/support/AdminFinance.php` | 分单位整数金额、原子余额/流水/回执/审计写入、重复提交保护、筛选后完整汇总 |
| 存储 | `JsonStore.php`、`MySqlStore.php` | 旧状态补齐缺少的集合；已有余额和业务记录不覆盖；JSON 文件锁/MySQL app_state 行锁 |
| API 验证 | `backend/scripts/admin_smoke.php` | 63 项隔离 HTTP 断言，重置到确定的独立测试数据 |
| 浏览器验证 | `frontend/tests/browser/admin.spec.js`、`frontend/playwright.admin.config.js` | 7 条本地 API 浏览器流程；Edge 无头模式；1440px/390px 截图；页面无横向溢出 |

平台导航现含 19 项（补齐订单统计），本次只实现其中的数据总览、会员列表/钱包、资金汇总。会员修改密码/状态/套餐/组织树等仍未实现；其余后台页面仍是待接入状态。财务临时授权创建/撤销已补齐，详见 [授权模块](./accounting-access-implementation.md)。跨账本切换、完整权限矩阵尚未实现，不能用本地固定演示码代替这些能力。

## 本地访问

保持 README 的 webman `8787` + Vite `5173` 启动方式。

- 平台后台：`http://127.0.0.1:5173/dfh-control-75d3957c717019e8/login`。
- 财务入口：`http://127.0.0.1:5173/dfh-ledger-4f87c2a91b6d/login`。
- `.env.example` 的本地管理员为 `admin@example.test` / `ChangeAdmin_12345`；财务演示码为 `LOCAL-LEDGER-DEMO`。实际以本项目 `.env` 为准，不使用源站密码。
- 新状态只建立本地业务身份对应的一名演示会员，余额从 `0.00` 开始，流水为空；没有导入原站余额或生成初始资金。
- 原站页面尚未提供有效后台身份，以上布局仅验证本地可用性，不能当作源站逐像素一致证据。

## 接口与边界

所有响应包裹为 `{code,message,data}`。

| 方法/路径 | 行为 |
|---|---|
| `GET /api/admin/dashboard` | 会员数、流水数、已入账上分/下分/净额 |
| `GET /api/admin/members` | `keyword,status,page,pageSize`；返回 `items,total,page,pageSize` |
| `GET /api/admin/payments` | 资金检索、分页、全部筛选结果的 `grossAmount,debitAmount,netAmount` |
| `POST /api/admin/members/{id}/wallet/recharge` | 手工上分，body `{amount,remark}` |
| `POST /api/admin/members/{id}/wallet/debit` | 手工下分，余额不足返回 409，body 同上 |
| `GET /api/accounting-access/public/{dashboard,members,payments}` | 只读同一演示账本；分别要求 `OVERVIEW/MEMBERS/PAYMENTS` |
| `POST /api/admin/auth/logout` | 撤销管理员会话并清 Cookie |
| `POST /api/accounting-access/public/logout` | 撤销授权码会话并清 Cookie |

钱包写请求额外要求 `Idempotency-Key` 请求头（8–100 个英文字母、数字、下划线、连字符）。这是本地实现为可靠重试增加的约束，未声称原站存在同样要求。Vue 自动生成该值；首次 201、相同内容重试 200 且同一流水 ID、同编号改内容 409。已知校验失败可修改重试，网络结果不确定时保留原确认参数和请求编号。

资金查询支持 `startDate,endDate,keyword,orderNo,memberKeyword,parentKeyword,payerKeyword,planCode,status,channel,transactionType,minAmount,maxAmount,sortBy,sortDirection,page,pageSize`。前端呈现关键词、类型、状态、日期、金额区间、排序和分页；其余细项可通过 API 查询，尚未完成源站全部筛选控件对齐。

本地规则：金额拒绝超过两位小数，不做浮点四舍五入；单次 0.01–1,000,000,000.00，余额上限 9,999,999,999.99，停用会员拒绝操作。上分与下分均产生 `POSTED/MANUAL` 流水。汇总只计 `POSTED`，净额可为负数；日期按当前服务时区的自然日筛选。上述上限、时区边界和入账口径属于明确的本地实现选择，仍需原站样例验证。

管理员 Cookie 不代替授权码 Cookie，授权码 Cookie 不能访问管理接口。匿名/过期返回 401，缺少 scope 返回 403。访客界面不显示钱包按钮，服务端仍独立拒绝写入。`accountingGrantId` 非空时直接拒绝，防止未实现的跨账本选择静默返回当前账本。

## 数据持久化和 SQL 对应

仍使用 `001_demo_state.sql` 的 `app_state.state_json`，或开发环境 `storage/state.json`。`002_domain_schema.sql` 的规范化业务表尚未接入本模块；不能将 SQL 设计误报为已落库。该模块没有修改已执行迁移。

| 当前集合/字段 | 规范化目标 | 事务要求 |
|---|---|---|
| `members[id,login,displayName,status,planCode,balance]` | `accounts`、`subscriptions`、`wallets` | 查找目标会员后锁定钱包；已有余额不因初始化覆盖 |
| `payments[id,orderNo,memberId,transactionType,amountCents,balanceBefore,balanceAfter,status,channel,remark,payerName,createdAt]` | `ledger_transactions`、`ledger_entries` | 余额和流水同一次提交；保留变更前后值 |
| `walletReceipts[sha256(actor+requestKey)]` | 唯一幂等键及请求摘要/响应快照 | 余额检查之前查回执；内容冲突不得写入 |
| `adminAudit` | `audit_events` | 每笔成功写入一条事件；失败和重复请求不产生新事件 |
| `adminSessions`、`accountingSessions` | 管理会话、授权及独立访客会话表 | 每个请求校验身份、时效、scope |

当前是单账本的手工余额调整，不是完整双向平衡账本、在线收付款或跨组织财务系统。原站的充值渠道、套餐权益、返佣、退款和结算联动尚未接入。MySQL 适配器已补与 JSON 一致的集合升级；本次财务 HTTP/E2E 实际运行在 JSON；新增 MySQL 服务验证确认授权生命周期和钱包幂等跨连接持久化，但没有宣称完成 MySQL 规范化表的 HTTP 验收。

## 重放验证

先启动专用的隔离后端（不要与日常预览共用状态）：

```powershell
Set-Location D:\liuhecai\backend
$env:APP_PORT='8788'
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-check.json'
php windows.php
```

另开终端，运行 API 验证；脚本会重置此专用文件，并确认 HTTP 服务读取的是同一份随机标识的测试数据后才执行钱包写入：

```powershell
Set-Location D:\liuhecai\backend
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-check.json'
php scripts/admin_smoke.php http://127.0.0.1:8788
```

浏览器测试可独立执行，不再依赖上述 HTTP 测试遗留的会员数据：

```powershell
Set-Location D:\liuhecai\frontend
npm ci
npm run test:admin
```

默认使用本机 Microsoft Edge；其他机器可安装 Playwright Chromium 后设置 `$env:PLAYWRIGHT_CHANNEL='chromium'`。测试自动启动/停止 `5174` 的 Vite 和 `8789` 的 webman；`browser-server.php admin` 每次建立全新专用 JSON，固定 23 位会员。`DFH_API_TARGET` 只配置开发代理。测试增加一笔带 `browser-finance-smoke` 备注的 1.25 入账并验证刷新后余额。状态保留在 `runtime/verification-browser-admin-*.json` 供排查；日常预览不受影响。管理员与反馈浏览器测试共用 5174/8789，须顺序执行。

财务基础流程及本地只读统计模块结果：

- [HTTP 输出](./verification/admin-finance-smoke.txt)：原财务基础流程 55 项；新增数据管理、订单统计和期次目录读接口检查，最新隔离 run 合计 63 项，见[本轮输出](./verification/admin-runtime-status-http.txt)。后台浏览器另含系统配置停用状态检查。
- [浏览器输出](./verification/admin-browser-tests.txt)：3/3；首次检查发现移动页面宽 1015px，修正容器最小宽度后 390px 无页面级横向溢出。
- [桌面资金页](./verification/local-admin-payments-desktop.png)、[移动资金页](./verification/local-admin-payments-mobile.png)、[只读会员页](./verification/local-accounting-readonly.png)。这些是本地演示截图。
- 测试数据在 `backend/runtime/verification-finance-grants-20261124.json`；主预览升级前快照在 `backend/runtime/state-before-finance-20261124.json`（包含会话，仅作本机私有备份）。

旧版 11 项 smoke 曾只检查响应字段，未捕获余额未落盘；现已替换，不计入本次验收。修复后的验证从 0.00 开始，确认 0.10 + 0.20 − 0.10 = 0.20，且读请求、状态文件和流水净额三者一致。
