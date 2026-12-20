# 后台会员管理后端交付

2026-11-25。本轮实现基于 [会员契约](admin-members-contract.md) 的明确本地规则，源后台写行为、管理范围及延期算法尚未取得有效后台运行样例；这里的测试证明本地实现，不证明源端等价。

## 已实施范围

- 真实账号目录读取 `identity` / `accounts`，支持关键词、关系、在线设备、可定位的登录失败计数、已有真实钱包金额。未知充值/本期使用量/额度保持 `null`。
- 改名、启停、强制下线、定向解锁、密码重置、单人与全管理范围延期。
- 单人操作要求 `revision`；所有写操作要求 `requestId` 或 `Idempotency-Key`，同时提供时必须相同。同管理员、同请求编号绑定操作/目标/规范参数；密码以 bcrypt proof 验证重试，不持久化明文或快速密码摘要。
- 管理员身份、范围、revision、幂等回执、脱敏审计与必要会话撤销在同一根状态事务中完成。MySQL 启用现有正规投影时，同事务同步 `accounts` / `account_profiles`。

`SUPER_ADMIN` 管理全部非删除真实账号。`ADMIN` 必须同时具有 `ADMIN_MEMBERS` 和显式 `managedAccountIds`；空数组是空范围，未设置不默认全范围。越界和删除目标均为 404。范围外的上级信息、后代计数不会泄露。该范围为本地规则。

`GET /api/admin/auth/me` 只需合法 `ADMIN` / `SUPER_ADMIN` 身份。其他模块管理员可以进入后台外壳，但会员能力全部为 false，`memberScope.mode=NONE`；列表、关系和写操作继续严格检查会员权限与范围。

## 接口

所有成功响应使用源站兼容的字符串 `code: "0"`。列表 `data` 为裸数组，使用稳定真实账号 ID `userId`；各项携带 `revision`、`capabilities` 和 `scope`。

| 接口 | 作用 |
|---|---|
| `GET /api/admin/auth/me` | 管理身份、权限、会员能力与范围 |
| `GET /api/admin/members?keyword=&_=` | 真实账号列表 |
| `GET /api/admin/relations` | 可见真实账号关系；仅只读 synthetic relationship ID |
| `PUT /api/admin/members/{id}/display-name` | `displayName`，trim 后 1–64 Unicode 字符 |
| `PUT /api/admin/members/{id}/status` | `status=ENABLED/DISABLED`，`reason` 1–200 字 |
| `POST /api/admin/members/{id}/force-logout` | 撤销目标登录及记忆会话 |
| `POST /api/admin/members/{id}/unlock` | 只清目标索引登录失败桶 |
| `PUT /api/admin/members/{id}/password` | `newPassword` 至少 6 Unicode 字符、最多 72 UTF-8 字节、不得含 NUL |
| `POST /api/admin/members/{id}/extend-expiry` | `days` 为 1–3650 整数 |
| `POST /api/admin/members/extend-all-expiry` | 全可管理范围延期，不接受单人 revision 或搜索 query |
| `GET /api/admin/finance-members` | 旧分页财务成员模型，原查询契约不变 |

单人写 body 还要求 `revision`、请求编号。编号限定 8–100 个 `[A-Za-z0-9_-]`。bulk body 仅 `days/requestId`。错误包括：401 无有效管理会话、403 无管理能力/传入财务授权账本、404 越界或删除目标、409 revision/幂等/未知期限冲突、422 参数不合法、405 方法不匹配。

写结果含 `requestId/operation/replayed/affectedMembers/skippedMembers/targetCount/changes/skipped/revokedSessions/clearedAttempts/scope`。单人还返回最新 `member`。`queueRevocationPerformed=false`，不会声称已撤回排队业务任务。`legacyLockStateKnown=false`，升级前无账号索引的限流桶依原 TTL 到期。

## 持久化与边界

`version` 是认证版本；`revision` 是资料并发版本。改名仅推进 revision；启停、改密、下线同时推进认证版本并撤销目标登录/记忆会话；其他账号会话保留。改名后旧会话即时从真实身份读到新姓名。登录/活跃时间保存在身份上，不因普通活跃更新制造资料冲突。

新增 `adminMemberReceipts` 和 `adminMemberAudit` 保存在根状态（JSON 文件或 MySQL `app_state`）；没有声称这些记录已迁入独立正规表。MySQL 复用既有 `accounts`、`account_profiles`、`runtime_account_links` 和 001–015 迁移，本轮未添加或修改 SQL migration。身份镜像入口 `mirrorAccounts` 要求处于事务内，避免调用完整资金镜像而误改钱包版本、余额、历史流水或账务回执。

旧财务 `members/payments/walletReceipts/adminAudit`、业务数据与真实钱包均不会因会员动作改变。相同 login 的财务成员不会自动成为真实身份。公开临时查账成员接口继续读取旧财务模型；旧 `/api/admin/members/{id}/wallet/*` 仍属于旧财务账本，没有变为真实账号钱包。

延期每天 86400 秒。未来期限从原期限开始；过期期限从当前时刻开始。无期限 DEMO 明确跳过；其余未知/非法期限导致整个事务失败。bulk 在事务中冻结当前管理范围，包含试用、到期、停用账号，不受搜索影响；同编号重试沿用原目标集合。重试仍验证现行管理范围，不泄露已越界目标的旧响应。

套餐扣款、临时查看额度、实际账号钱包操作、返佣修改未实现，对应能力均为 false。强制下线不撤回已提交队列任务。JSON 模式提供文件锁和异常回滚，但不保证崩溃时原子落盘；生产应使用 MySQL。

## 已观察验证

| 验证 | 结果 | 证据 |
|---|---:|---|
| 服务 + 独立 `8898` HTTP 会员专项 | 95 / 95 | [日志](evidence/admin-members-smoke.log) |
| 账号组织回归 | 54 / 54 | [日志](evidence/admin-members-account-regression.log) |
| 旧财务回归 | 55 / 55 | [日志](evidence/admin-members-finance-regression.log) |
| 临时查账回归 | 59 / 59 | [日志](evidence/admin-members-accounting-regression.log) |
| 认证与设备回归 | 44 / 44 | [日志](evidence/admin-members-auth-regression.log) |
| MySQL 8.0.43 专项 | 24 / 24 | [日志](evidence/admin-members-mysql.log) |
| 新库 001–015 迁移 | 全部 APPLIED | [日志](evidence/admin-members-mysql-migrations.log) |

MySQL 使用本轮新库 `dafuhao_admin_members_20261125_validation`，独立实例 `127.0.0.1:33307`。测试通过真实 SQL trigger 拒绝状态更新，独立连接确认真实身份/登录会话/记忆会话/审计/回执以及此前发生的正规账号更新全部回滚；移除测试 trigger 后相同请求编号成功首次提交。钱包、流水、账务回执及钱包版本逐行比较保持一致。还验证首登密码升级和本人改密同步正规认证版本。测试 trigger 已删除，独立 MySQL 已正常 shutdown；未操作系统 MySQL80 或日常预览库。

## 重放

PowerShell 在项目根目录执行服务测试：

```powershell
php backend/scripts/admin-members-smoke.php
```

HTTP 专项需要两个终端使用相同变量；终端 A 启动，终端 B 运行专项。只用专用 8898 和全新 verification 文件。

```powershell
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:/liuhecai/backend/runtime/verification-finance-admin-members-replay.json'
$env:APP_HOST='127.0.0.1'
$env:APP_PORT='8898'
$env:WEBMAN_WORKERS='1'
$env:COOKIE_SECURE='false'
# 终端 A
php backend/scripts/admin-members-smoke.php --serve
# 终端 B（依次执行，不能同时修改同一测试状态）
php backend/scripts/admin-members-smoke.php http://127.0.0.1:8898
php backend/scripts/admin_smoke.php http://127.0.0.1:8898
php backend/scripts/accounting_smoke.php http://127.0.0.1:8898
```

认证回归另开同端口服务器（先停止前一个），改用全新 `verification-auth-admin-members-*.json` 状态并启动 `php backend/windows.php`；相同环境运行 `php backend/scripts/auth-smoke.php http://127.0.0.1:8898`。

MySQL 专项要求独立本地 33307 实例，绝不能指向日常或生产库。每轮使用新库名，脚本发现已有账号/状态时会拒绝覆盖：

```powershell
$dbName='dafuhao_members_'+[guid]::NewGuid().ToString('N')+'_validation'
$env:DB_DRIVER='mysql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='33307'
$env:DB_NAME=$dbName
$env:DB_USER='root'
$env:DB_PASSWORD=''
mysql --protocol=TCP -h 127.0.0.1 -P 33307 -u root -e "CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
if ($LASTEXITCODE -ne 0) { throw 'Use a fresh validation database' }
php backend/scripts/migrate.php
if ($LASTEXITCODE -ne 0) { throw 'Migration failed' }
php backend/scripts/verify-admin-members-mysql.php
```

日常部署仍按 [部署文档](deployment.md) 启动 webman，前端应一起更新到裸列表契约；旧财务调用者迁移到 `/api/admin/finance-members`。回滚需恢复同版本前后端，并保留已有回执/审计与已更新密码哈希；不要恢复旧密码或旧会话快照。
