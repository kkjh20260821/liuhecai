# 管理员本人改密

2026-11-25。已接通后台及管理员财务工作台的“修改登录密码”、持久化凭据、全部本人管理员会话失效和重新登录。源发布客户端契约见 [编码前说明](./admin-password-contract.md)、[带哈希静态切片](./evidence/admin-password-static.json)。源管理员身份尚不可用，以下成功行为均来自本地重建验证。

## 页面与接口

桌面侧栏提供入口，手机头栏提供入口；授权码访客不显示。430px 弹窗/手机底部弹窗包含当前、新、确认三项密码。新密码至少 6 个 JavaScript UTF-16 单位且 UTF-8 最多 72 字节，两次一致、与当前不同；后端使用相同边界并拒绝 NUL、非法编码和未知字段。关闭清空草稿，提交中禁止重复提交及关闭。

`PUT /api/admin/auth/password` 接收 `{currentPassword,newPassword}`；只接受独立管理员 Cookie。成功返回 `{changed:true,reauthenticationRequired:true}` 并清除 Cookie，前端清除旧页面数据、提示所有管理员设备已退出，回到对应后台/财务登录页。响应丢失时不会伪报成功或自动重提，提供重新登录核对。

管理员登录仍为 `POST /api/admin/auth/login`，接受兼容的 `username` 或 `login`，禁止两者冲突。首次成功登录才从环境初值创建 bcrypt 凭据；后续只用保存的哈希，不因环境变量或重启改变密码。只实现现有管理员的本人改密，角色创建/改权/域名管理仍未完成。

同一状态事务保存新哈希、增加 credentialVersion、撤销该账号所有管理员会话，并追加 `ADMIN_PASSWORD_CHANGED` 审计。会员、套餐、反馈流、公告、财务和后台公共鉴权统一检查会话有效期及凭据版本；旧版本会话即使意外重新出现也无效。其他管理员、业务账号和授权码访客会话保留。失败尝试按动作/账号/来源地址限流，默认 6 次/300 秒；该具体策略是本地设计。

凭据及失败计数存于 JSON 或 MySQL `app_state`，没有新表/迁移。审计只包含账号、动作、时间和实际 IP，不保存密码、哈希或密码的快速摘要。本轮不是外部身份服务、角色系统或源后台完整认证验收。

## 文件

- 后端：`backend/app/support/AdminAuthService.php`；`ApiController.php`、`AdminMemberService.php`、`AdminPlanService.php` 的登录/会话接入；`AdminAuditLog.php` 的改密事件目标类型。
- 前端：`frontend/src/components/AdminPasswordDialog.vue`；`AdminView.vue` 入口与失效清理；`AdminLoginView.vue` 重新登录提示。
- 服务测试：`backend/scripts/admin-password-smoke.php`；MySQL：`backend/scripts/verify-admin-password-mysql.php`。
- 浏览器：`frontend/tests/browser/admin-password.spec.js`，独立 `playwright.admin-password.config.js`。

## 可复现检查

```powershell
Set-Location D:\liuhecai\backend
php scripts/admin-password-smoke.php

Set-Location D:\liuhecai\frontend
npm run test:admin-password
npm run test:admin
npm run test:admin-members
npm run test:admin-plans
npm test
npm run build

Set-Location D:\liuhecai
node tools/research/admin_password_contract.mjs
node tools/research/admin_source_replay.mjs --password
```

浏览器用例使用独立测试服务，测试密码在结束时改回，仅限测试状态；不会修改日常预览的密码。改密专项包含两个管理员会话、旧密码拒绝/新密码登录、访客隔离、取消清空、错误反馈、手机布局及服务端成功后丢弃响应的恢复。

MySQL 测试只接受本机 33307、新建 `dafuhao_admin_password_*_validation` 数据库，并拒绝已有根状态。设置标准 DB 环境变量、运行 `php scripts/migrate.php` 后执行 `php scripts/verify-admin-password-mysql.php`。本轮新库 `dafuhao_admin_password_20261125_validation` 已应用 001–018；11 项检查确认实际 SQL trigger 写入失败时整笔回滚，移除 trigger 后成功写入可从另一连接和新 PHP 进程验证。测试 trigger 已移除，测试 MySQL 已正常关闭，日常预览继续使用 JSON。

源组件离线重放用合成身份且阻断外网，没有提交源站改密；14 条本地请求、无页面异常，3 个无关通知接口未映射。[重放记录](./evidence/admin-password-offline-replay.json)。本地桌面/390px 截图已检查：[桌面](./verification/local-admin-password-desktop.png)、[手机](./verification/local-admin-password-mobile.png)。源组件的手机页面在合成重放中存在底层页面横向溢出，本地弹窗及页面未出现横向溢出，不将该截图视为源站运行结果。

## 本轮验证结果

- 改密服务专项 37 项、MySQL 事务与跨进程持久化 11 项通过。
- 后台 HTTP 回归 80 项、会员服务 75 项、套餐服务 86 项、审计服务 32 项通过。
- 改密浏览器 3/3、后台 12/12、会员 8/8、套餐 8/8 通过；前端单元 79/79、141 模块生产构建通过。构建仍提示主包超过 500 kB，未将其视为运行失败。
- 套餐旧测试仍断言不支持付款，现已按已交付的账户钱包契约修正为 `ACCOUNT_WALLET`、锁价意图和非外部支付；续费入口位于默认邀请注册页。修改后单跑目录更新用例及完整 8 条套件均通过，没有修改续费产品逻辑。
- 日常预览 `5180 → 8896` 已运行新版 PHP。只执行登录、读取、退出；未修改预览密码。验证保存 bcrypt 凭据、新弹窗已提供、匿名/退出后拒绝后台读取；17 个业务/审计桶与重启前备份完全相同，保留 28 条订单、12 名业务员、2 条反馈。

日志：[服务](./verification/admin-password-service.txt)、[MySQL](./verification/admin-password-mysql.txt)、[套餐浏览器](./verification/admin-password-plans-browser.txt)、[单元](./verification/admin-password-unit.txt)、[构建](./verification/admin-password-build.txt)、[预览 HTTP 与数据保留](./verification/admin-password-preview-http.json)。预览验证可用 `node tools/verification/verify-admin-password-preview.mjs` 重现；它不提交改密。

## 部署与回退

成套发布 PHP 源码与完整前端 dist，重启 webman；保留状态，不运行 seed，无数据库迁移。原管理员环境初值在首次登录后不再承担重置密码作用。

回退必须保留能识别 `adminCredentials` 和 `credentialVersion` 的认证实现；旧版仅验证环境密码，直接降级会重新启用旧口令并绕过保存的密码。应向前修复或使用兼容版本，不删除凭据桶、不用旧状态覆盖新的业务数据。
