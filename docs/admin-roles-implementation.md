# 角色、权限与专属域名交付

2026-11-25。编码前范围见 [契约](./admin-roles-contract.md)。源站依据为保存的发布 JS/CSS、15 项权限目录和 localhost 合成重放；没有有效源后台身份，没有执行源站管理员或域名写入。以下验证均针对本地重建，不能作为源服务端等价证明。

## 已交付

后台“角色管理”包含标题、四张统计卡、三级关系图、搜索列表、新增/编辑、分组权限选择、启停、重置密码及域名弹窗；桌面和手机布局采用保存的组件样式及公共主题。超管不可从此处编辑，无删除管理员操作。新增身份可登录后台和业务系统；两套会话仍独立，密码、姓名、权限和状态通过显式身份关联同步。角色修改和改密立即撤销本人两套会话。

源权限共 8 项后台和 7 项业务页面权限。普通管理员的会员、邀请、数据中心、财务读取和开奖计数按当前所属组织过滤；审计仅本人事件。组织移动立即更新范围，订单汇总不重复计算业务根。后台套餐权限沿用现有共享目录管理能力，试用额度仅超管可改；它不是按管理员独立的套餐目录。财务工作台菜单按权限显示，旧平台财务写入和临时查账授权仍仅超管可用。

域名保存进入 PENDING，实际检查 DNS、证书、首页应用标识和当前绑定的 API challenge，四项通过才 ACTIVE；失败为 ERROR，展示原因。绑定域名限制所属管理员及其当前后代，停用、替换或解绑立即生效，未知/历史域名不能成为无约束入口。不使用 X-Forwarded-Host。平台入口由部署配置指定，仍能访问。

角色写接口增加本地 `Idempotency-Key` 和 `expectedRevision`，域名接口增加 revision。丢角色响应可原键重试，域名丢响应先重新读取；409 保留草稿直到明确重读。无效列表/配置 DTO 禁止编辑，身份切换或迟到请求不会覆盖新状态。密码不写明文日志或回执；幂等回执将请求摘要再次用 bcrypt 保存。

## 代码与存储

| 模块 | 文件 |
|---|---|
| 角色服务、身份关联 | `backend/app/support/AdminRoleService.php`、`AdminIdentity.php` |
| 域名验证、入口约束 | `AdminDomainService.php`、`DomainRouting.php` |
| 普通管理员读取范围 | `AdminScopedReadStore.php`、`ApiController.php` |
| 会话与改密同步 | `AdminAuthService.php`、`AuthService.php` |
| Vue 页面、权限目录、跳转 | `frontend/src/components/AdminRoles.vue`、`src/domain/adminRoles.js`、`domainRouting.js` |
| 菜单/财务权限 | `frontend/src/views/AdminView.vue` |

无新增迁移，复用 001–018。`adminCredentials` 保存管理员凭据和 `businessAccountId`；对应业务账号保存 `adminCredentialId`。`adminRoleReceipts`、`adminDomains`、`adminDomainVersions`、`adminDomainHostHistory` 保存在 app_state。MySQL 下业务身份镜像与状态同事务提交；域名/角色回执仍不是独立关系表。完整设计见 [数据库文档](./database-design.md)。

## 验证与复现

- 角色 47、域名 37、非空组织范围 17 项服务断言通过。域名服务测试使用明确标记的合成网络适配器。
- [实际 HTTPS/HTTP 19 项](./verification/roles-domain-https.json)通过：私有测试 CA、真实 PHP cURL、两个独立 webman 进程；不可信证书、错误首页、错误 probe、超时、恢复、跨 Host 拒绝、停用及解绑均检查。测试没有向外网请求，成功不证明公网 DNS/反向代理已经部署。
- MySQL 13 项通过，含真实触发器故障下账号镜像和 app_state 一起回滚、跨连接和新 PHP 进程登录；独立 33307 实例已正常 Shutdown complete。
- 角色专项 5 条浏览器流程；后台 12、本人改密 3、生肖 5、业务权限 8、账号 3 条回归通过。手机错误提示、桌面标题及域名弹窗截图保存于 `docs/verification/local-admin-roles-*.png`。
- 业务认证 44、业务权限 30、组织 55、会员 75、套餐 86、生肖 52、本人改密 37、审计 32 项回归通过；81 项前端单元和 149 模块生产构建通过，63 个 app PHP 文件语法通过。主 JS 约 552 kB，仍有 Vite 500 kB 提示。

已有业务权限测试的一处旧断言要求撤权后权限数组完全为空，但当前会员实现保留三项已记录的 legacy 权益；改为精确检查仅剩这三项，同时仍断言业务页面请求被拒绝，没有放宽业务授权逻辑。

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-roles-smoke.php
php backend/scripts/admin-domain-smoke.php
php backend/scripts/admin-role-scope-smoke.php
node tools/verification/verify-admin-domain-https.mjs
Set-Location D:\liuhecai\frontend
npm.cmd run test:admin-roles
npm.cmd run test:admin
npm.cmd run test:admin-password
npm.cmd test
npm.cmd run build
```

HTTPS 验证脚本要求本机 443/8792/8793 空闲，启动自己的测试服务，结束后关闭它们并删除测试证书与私钥；隔离 JSON 状态保留在 `backend/runtime/domain-https-*`。不要将此状态用于日常预览。MySQL 验证脚本只允许全新 `*_validation` 库，完整命令与输出见 `verification/roles-mysql.txt` 和脚本的环境校验。

## 部署与运行

当前 [5180 预览](http://127.0.0.1:5180) → 8896 已更新，后端重启后 PID 23836（操作前须重新核对）。本地后台 `/dfh-control-75d3957c717019e8`，开发账号 `admin@example.test` / `ChangeAdmin_12345`；此账号仅供当前本机预览，公开部署应改为独立凭据。角色列表为空是原数据状态，没有向日常预览添加测试管理员或域名。只读验证确认原 28 单、12 位业务员、2 条反馈及 33 个非认证数据键逐内容一致。备份 `backend/runtime/preview-before-admin-roles-20261125.json`，证据 [roles-preview-http.json](./verification/roles-preview-http.json)。

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-admin-roles-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-admin-roles-20261125.json
```

该命令只登录、读取、退出并比对备份；如果之后已有正常业务写入，不能继续要求它与这份历史备份内容一致，须为当前版本另建锁读基线。

现有项目安装命令见 [部署说明](./deployment.md)。本模块须成套发布前端 dist、全部修改的 PHP 文件和域名配置，完整重启 webman；无需 seed，不要覆盖业务数据。示例：

```dotenv
DOMAIN_PLATFORM_HOSTS=app.example.test
DOMAIN_TARGET_ADDRESSES=192.0.2.10
DOMAIN_BINDABLE_IPS=
DOMAIN_CA_FILE=
WEBMAN_WORKERS=4
COOKIE_SECURE=true
```

以上主机和 IP 是文档占位值，必须换成实际部署值。目标地址是平台拥有的服务器地址；IP 直绑仅允许 `DOMAIN_BINDABLE_IPS` 中的地址，平台主入口不能分配给某管理员。公共 CA 证书不设置 `DOMAIN_CA_FILE`；专用 CA 才指定可读证书文件，不能关闭 TLS 校验。

反向代理为每个域名配置有效证书，提供构建后的首页，保留真实 Host：

```nginx
location / { try_files $uri $uri/ /index.html; }
location /api/ {
    proxy_pass http://127.0.0.1:8787;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_read_timeout 20s;
}
```

首页必须包含构建保留的 `<meta name="dfh-app" content="dafuhao-rebuild">`。检测从服务器访问该域名的 443；DNS 的全部 A/AAAA 必须落在配置目标内，重定向不跟随。原生 DNS 在独立 PHP 子进程中执行，最长 2.5 秒，因此部署须允许 `proc_open` 并提供可执行的 `PHP_BINARY`。网络检测总预算 10 秒，单次连接 2 秒/响应 4 秒；不持有状态写锁，提交时再次检查角色和绑定版本。锁等待不计入网络预算。

Linux 至少两个 HTTP worker（建议 4），否则同步检测访问自身 API 会等待正在检测的唯一 worker。Windows 单实例固定一个 worker，需两个独立 webman 实例共享同一状态/数据库，验证流量转到另一个实例；本轮测试明确用了两个进程。当前单 worker 日常预览仅供界面/业务演示，未配置公网目标，不能直接验证自己的单进程入口。

回退前保留最新状态和附件备份。旧代码不识别新角色/Host 约束，因此已开放专属域名后不能只回退鉴权文件；应先停止这些域名入口，再回退配套前后端。不得用验收前快照覆盖验收后新增业务。

## 保留边界

源后台身份、非空 GET、真实写响应、组织策略、DNS 和失败跳转响应均未实测。失败跳转的 `{redirectUrl}` 是本地契约。邀请代理页目前仍是列表/启停，没有完整后台邀请创建表单；普通管理员资金汇总按旧财务桶过滤，尚未合并真实账号钱包的全部事件。其他安全/微信/解析规则/回归等后台写模块、客户端、真实支付与完整结算仍未完成。授予页面权限不等于这些模块已经实现，完整目标继续保留。
