# 临时查账授权：实现与重放

更新：2026-11-24。本地实现基于 [后台静态契约](./admin-finance-analysis.md) 的 `AccountingAccessView` 及财务访客分支。已验证本地流程；原站后台有效身份仍缺失，不能据此认定原站后台界面和业务完全一致。

## 交付文件

| 文件 | 内容 |
|---|---|
| `frontend/src/components/AccountingAccessView.vue` | 范围选择、开始/截止时间、1 天/7 天/1 个月/1 年、授权码复制、状态列表、撤销确认 |
| `frontend/src/views/AdminView.vue` | 财务管理员的“临时查账授权”入口；财务菜单“充值汇总”；访客范围过滤、期限、刷新失效处理 |
| `frontend/src/views/AdminLoginView.vue` | 授权失效提示与既有大写/字符过滤 |
| `backend/app/support/AccountingAccess.php` | 授权创建、范围和时间校验、码与会话哈希、访客认证、按请求校验、撤销及登录限流 |
| `backend/app/controller/ApiController.php` | 接口分发、独立身份检查；管理员登录支持源站的 `username` 字段 |
| `backend/database/migrations/003_accounting_access.sql` | 规范化授权、访客会话的两张目标表；实际业务状态暂存 `app_state` |
| `backend/scripts/accounting_smoke.php` | 59 项 HTTP 断言，从干净隔离状态运行 |
| `backend/scripts/verify-accounting-mysql.php` | 15 项 MySQL 结构/服务验证，最后恢复临时库状态 |
| `frontend/tests/browser/accounting.spec.js` | 管理员创建 → 独立访客 → 仅可见范围 → 撤销确认 → 旧访客失效 |

## 页面和行为

本地财务入口为 `http://127.0.0.1:5173/dfh-ledger-4f87c2a91b6d/login`。选择管理员登录后可进入“临时查账授权”；管理身份使用本项目 `.env` 的 `DEMO_ADMIN_LOGIN` 和 `DEMO_ADMIN_PASSWORD`。

创建时至少选择 `OVERVIEW / MEMBERS / PAYMENTS` 中一项，输入生效与截止时间，截止必须晚于生效时间及当前时间。时间选择器使用浏览器本地时区，提交明确包含时区的 ISO 时间。服务端再独立验证日期和范围。授权可以待生效；未到生效时间的码不能登录。

成功后返回完整授权码，列表仅保留掩码。码为 16 个随机 base32 字符，以连字符组成 19 字符（80 位随机量），与观察到的输入长度兼容；这是本地生成规则，不是对原站熵或算法的断言。完整码仅在创建响应中出现，服务端仅保存 SHA-256；刷新后不能重新取回明文。

访客成功登录时，创建仅含令牌哈希的独立会话，最长 1 小时且不超过授权截止时间。每次读取同时验证：会话期限、授权状态、账本标识、当前授权范围与登录时范围的交集。授权后续扩展范围不会让已有会话自动获得新权限；缩小范围立即影响后续请求。撤销操作记录时间、删除该授权的全部访客会话，并保留审计；重复撤销不生成重复审计事件。

页面区分生效中、待生效、已撤销、已到期。访客不显示管理菜单或钱包按钮；若刷新时发现授权失效，清空已加载数据并返回登录页。已显示在浏览器里的数据无法“收回”，服务端保证的是撤销返回后新请求不再读取数据。

`ACCOUNTING_DEMO_CODE` 仍是明确配置的本地演示入口，不属于用户创建的授权；设置为空会禁用该入口并使对应会话失效，不影响生成的授权。旧版未绑定授权、使用原始令牌键的财务 Cookie 需要重新登录；业务 Cookie 不受影响。

## 接口与状态

| 方法/路径 | 输入/输出 |
|---|---|
| `GET /api/admin/accounting-access` | 管理员自己的 `availableAdmins / outgoing / incoming` 摘要 |
| `POST /api/admin/accounting-access` | `{scopes,startsAt,expiresAt}`；返回 `{summary,accessCode,grant}`，201 |
| `DELETE /api/admin/accounting-access/{id}` | 撤销当前管理员自己的授权；返回更新后的摘要 |
| `POST /api/accounting-access/public/login` | `{accessCode}`；未生效/过期/撤销统一返回 403；同 IP 5 分钟 6 次失败后 429 |
| `GET /api/accounting-access/public/session` | `grantId,ownerUsername,ownerDisplayName,scopes,startsAt,expiresAt,sessionExpiresAt,expiresIn` |
| `GET /api/accounting-access/public/{dashboard,members,payments}` | 先校验授权，再要求对应范围；无 scope 403，失效会话 401 |
| `POST /api/accounting-access/public/logout` | 删除哈希会话并清 Cookie |

持久状态增加 `accountingGrants` 与 `accountingAttempts`，并将新 `accountingSessions` 使用哈希键保存。授权记录包含账本、所有者、码摘要/掩码、scope、开始/结束/撤销/创建时间。时间内部为 Unix 秒，对外统一 ISO UTC。代码/会话明文均不写入状态、审计或验证日志。

## 数据库迁移

`003_accounting_access.sql` 增加：

- `accounting_grants`：主键、公开 ID、所有者账户外键、账本 key、唯一码哈希、掩码、scope JSON、开始/结束/撤销时间、创建/最近使用时间。约束截止晚于开始，scope 必须是长度 1–3 的数组。
- `accounting_guest_sessions`：令牌哈希主键、授权外键、登录时 scope、创建/结束/撤销时间。每次访问仍须联合授权状态校验，不能只读会话表。

在项目数据库中执行 `php scripts/migrate.php`。现有 `001/002` 文件未修改，已应用的迁移仍按校验摘要跳过。当前共 26 张验证表：24 张规范化目标表、`app_state` 和迁移记录表。API 运行时仍用 JSON/MySQL `app_state`，未声称已迁移到这两张新表。

## 重放

使用独立 webman 端口和专用状态文件，避免修改日常预览：

```powershell
Set-Location D:\liuhecai\backend
$env:APP_PORT='8788'
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-grants-check.json'
php windows.php
```

第二个终端：

```powershell
Set-Location D:\liuhecai\backend
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-grants-check.json'
php scripts/admin_smoke.php http://127.0.0.1:8788
php scripts/accounting_smoke.php http://127.0.0.1:8788
Set-Location ..\frontend
npm ci
npm run test:admin
```

两个 PHP 脚本分别重置上述专用状态并核对 HTTP 服务的随机标识；断言数分别为 55 和 59。浏览器测试共有 3 条，独立自动启动/关闭 5174 的本地 Vite 和 8789 的 webman；每次生成含 23 位会员的新 JSON，无须预先执行 PHP smoke 或保持 8788 在线。默认使用已安装的 Edge；其他机器按 [后台财务说明](./admin-finance-implementation.md) 设置 Playwright 浏览器。

MySQL 验证要求显式设置 `DB_DRIVER=mysql`，指向本机独立的 `*_validation` 库，再运行迁移及：

```powershell
php scripts/verify-accounting-mysql.php
```

脚本在事务内验证规范化表约束并回滚，再验证 MySQL `app_state` 上的创建、登录、跨连接读取、撤销及钱包幂等，最后恢复原临时状态。它不是规范化表上的完整业务 API 验证。

## 已取得证据及剩余范围

- [授权 HTTP](./verification/accounting-access-smoke.txt)：59/59。包括时间边界、授权/登录范围交集、两个并存访客、跨所有者拒绝、撤销不可重登、失败限流及资金状态不变。
- [财务 HTTP](./verification/admin-finance-smoke.txt)：55/55，确认新认证层没有破坏原财务功能。
- [浏览器](./verification/admin-browser-tests.txt)：3/3。含桌面和 390px，无页面级横向溢出。
- [MySQL](./verification/accounting-mysql.txt)：迁移首次 APPLIED、重跑 SKIP；15 项验证通过。
- [创建页面](./verification/local-accounting-grant-created.png)、[移动页面](./verification/local-accounting-grant-mobile.png)、[旧访客失效](./verification/local-accounting-grant-revoked.png)。截图内的测试授权已在流程结束时撤销。

本阶段仍是单账本。`availableAdmins` 与 `incoming` 真实返回空数组，不伪造其他管理员或收到的授权；跨管理员授权、`accountingGrantId` 切换账本、组织范围、原站完整会员字段与视觉一致性仍未完成。固定演示码的存在、80 位码格式、1 小时会话、限流阈值和单次明文显示均是本地实现选择，需与原站有效后台样例核对后才能作等价验收。
