# 套餐目录与报价后端交付

2026-11-25。实现 [正式契约](admin-plans-contract.md) 的持久套餐配置与报价消费。保存名称、价格、周期、启停后，用户目录、续费选项及报价立即读取相同配置。权限和rankingLimit本轮仅配置与展示，不改变已购权益、账户权限、期限或查看范围；不改变exportLimit。后续新增的本地钱包购买见[购买契约](membership-purchase-source-contract.md)，不接入外部支付。

## 文件与接口

- `backend/app/support/MembershipCatalog.php`：共同目录读取与完整校验，未配置时只读参考种子，配置后仅消费根状态完整快照，不回读或覆盖参考证据文件。
- `backend/app/support/AdminPlanService.php`：管理权限、单卡保存、目录/单行revision校验、幂等回执、不可变版本快照及审计。
- `MembershipQuoteService.php`：账号、钱包和目录来自同一次根状态读取；兼容REFERENCE/LOCAL_CONFIGURED和零价普通套餐，停用当前套餐仍可识别历史身份。
- `ApiController.php`：GET/PUT接线；`AdminMemberService.php`仅在auth/me追加planCapabilities，原会员行为保留。

| 请求 | 返回/约束 |
|---|---|
| `GET /api/admin/plans` | 源站兼容字符串`code:"0"`，data为裸计划数组；支持可选`_`，无分页 |
| `PUT /api/admin/plans/{code}` | data为已保存单对象，新增/修改同路径；只支持PUT |
| `GET /api/admin/auth/me` | 追加`planCapabilities={read,write,trialRankingLimit}` |
| `GET /api/invites/plans` | 源站兼容裸数组，仅返回套餐字段 |
| `GET /api/invites/catalog` | 本地续费 UI 的目录版本/钱包支付元数据与 plans 对象包装 |
| `GET /api/invites/{self或直属ID}/renewal-options` | 仅返回active正式候选，仍执行既有当前套餐/升级规则 |
| `GET /api/invites/{self或直属ID}/renewal-quote?planCode=...` | 用当前版本返回本地钱包购买报价；外部支付关闭 |

计划字段为`planCode/planName/price/durationDays/active/sortOrder/rankingLimit/permissions`；管理行额外`revision/catalogVersion/capabilities`。capabilities仍是read/write/trialRankingLimit三字段，TRIAL的write仅超级管理员为true。PUT另返回requestId/replayed，重放时能力取当前角色。

PUT body包含除planCode外七字段和`revision/catalogVersion/requestId`；也可只由Idempotency-Key提供请求编号，同传必须一致。新计划revision=0，初始既有计划=1。全局目录版本变更后其他旧草稿也需重新核对。编码不能更名，revision=0不能覆盖已有或已停用计划。

401表示无管理会话，403表示无ADMIN_PLANS或无试用权限；422参数错误，405方法错误；409分别使用`CATALOG_CHANGED`、`PLAN_CHANGED`、`IDEMPOTENCY_CONFLICT`、`MEMBERSHIP_CATALOG_INVALID`。源服务端这些并发语义尚无运行证据，为明确本地实现。

## 状态、校验与不变项

目录存储在根状态`membershipCatalog`：全局版本、模式、原observedAt、本地updatedAt、完整plans及不可变history。读取未配置目录不写入。首次成功保存冻结完整七档种子并追加配置版本；以后只追加历史版本。损坏配置不会fallback种子。初始种子与每个持久历史/当前快照均通过同一严格字段校验。

`membershipCatalogReceipts`、`membershipCatalogAudit`与目录同事务提交。写锁内重新验证管理会话和能力；幂等匹配在当前revision检查前，因此已完成请求不因后续目录变更而重做。相同key不同内容409；能力撤销后不能通过旧回执访问。价格和权限排序规范化后参与指纹。

本轮MySQL仅使用既有`app_state`事务，无新SQL migration或独立目录表；绝不调用资金镜像，也不写历史`plans/subscriptions`。旧财务样本、真实钱包/流水/账务回执、账号roles/permissions/期限、业务数据/导出额度与计数均不变。`DEMO_BILLING_PLANS`继续只属于原演示购买入口，与本目录不混用。

本地边界：编码2–16位大写字母/数字/下划线首字母；名称trim1–64 Unicode字符；价格0–99,999,999.99，最多2小数，响应两位字符串；周期1–366整数天；rankingLimit1–2,147,483,647；sortOrder0–1,000,000；active必须boolean。只接受契约七特性，拒绝重复、未知/管理权限，三必选不得移除。TRIAL固定原名称、0价格、周期、active、sortOrder、七特性，仅SUPER_ADMIN可改rankingLimit。

REFERENCE和LOCAL_CONFIGURED可供本地账户钱包报价，`externalPayment=false`、`quotePolicy.sourceVerified=false`。本地updatedAt不替代源observedAt。报价仍按现目录价格/周期估算余期抵扣，不回算历史成交；修改现用计划可能改变下一次参考估价，但不会改变会员已购权益。已停用当前计划保留身份识别，仅不可再作为报价目标；所有正式计划停用后，空候选是合法结果。

## 观察到的验证

| 验证 | 结果 | 日志 |
|---|---:|---|
| 服务与独立8898 HTTP | 103 / 103 | [admin-plans-smoke.log](evidence/admin-plans-smoke.log) |
| 既有只读续费报价 | 198 / 198 | [admin-plans-renewal-regression.log](evidence/admin-plans-renewal-regression.log) |
| 会员管理服务 | 75 / 75 | [admin-plans-members-regression.log](evidence/admin-plans-members-regression.log) |
| 账号组织 | 54 / 54 | [admin-plans-accounts-regression.log](evidence/admin-plans-accounts-regression.log) |
| 演示账务 | 23 / 23 | [admin-plans-billing-regression.log](evidence/admin-plans-billing-regression.log) |
| MySQL 8.0.43专项 | 15 / 15 | [admin-plans-mysql.log](evidence/admin-plans-mysql.log) |
| 新验证库001–015迁移 | 全部APPLIED | [admin-plans-mysql-migrations.log](evidence/admin-plans-mysql-migrations.log) |

MySQL使用独立33307实例、新库`dafuhao_admin_plans_20261125_validation`。先产生真实旧演示订阅、SQL plan和资金流水，再逐行比较全部旧表。两连接观察保存/重试/并发版本冲突；实际BEFORE UPDATE trigger拒绝app_state写入，确认目录/历史/审计/回执全回滚，移除测试trigger后同key首次提交；独立全新PHP进程重连并重放原key，结果仍为原版本且无新写。测试trigger已移除，验证状态/库保留供检查。

专项还覆盖零价初始/配置目录、失效配置拒绝fallback、配置后不再依赖seed文件、现用套餐停用仍识别、单次不可变读取快照、TRIAL固定字段、未知权限拒绝、历史快照未修改、角色降权后重放权限刷新、HTTP保存后用户报价/下架实时变化。浏览器外观验证由主任务单独记录，本文件不将HTTP验证称为视觉等价。

## 运行与重放

部署同步更新PHP代码和配套前端（前端响应校验需接受LOCAL_CONFIGURED），重启webman主进程，无新迁移。参考种子仍随应用部署且不可由管理写覆盖。通用运行见[部署文档](deployment.md)。

PowerShell项目根目录服务测试：

```powershell
php backend/scripts/admin-plans-smoke.php
php backend/scripts/membership-renewal-smoke.php
php backend/scripts/admin-members-smoke.php
php backend/scripts/account-organization-smoke.php
php backend/scripts/billing-demo-smoke.php
```

HTTP在两个终端分别设置相同环境。专用8898不能已有进程；状态文件必须用verification-admin-plans前缀并位于backend/runtime，脚本会覆盖这份测试状态。

```powershell
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:/liuhecai/backend/runtime/verification-admin-plans-replay.json'
$env:APP_HOST='127.0.0.1'
$env:APP_PORT='8898'
$env:WEBMAN_WORKERS='1'
$env:COOKIE_SECURE='false'
# 终端A
php backend/scripts/admin-plans-smoke.php --serve
# 终端B
php backend/scripts/admin-plans-smoke.php http://127.0.0.1:8898
```

MySQL专项需本地独立33307实例与全新库；不能指向preview或系统MySQL80。脚本拒绝已含账号/根状态的库，不会清空它：

```powershell
$dbName='dafuhao_plans_'+[guid]::NewGuid().ToString('N')+'_validation'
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
php backend/scripts/verify-admin-plans-mysql.php
```

回滚应用需保留已生成目录历史与回执；旧版本Quote不认识LOCAL_CONFIGURED，回滚时只能明确切回只读参考界面，不能删除目录或伪装保存未发生。现有会员仍不受目录编辑影响，后续付费提交、权益版本绑定、实际查看范围/权限执行应按[后端审计](evidence/admin-plans-backend-audit.md)另行实施和验收。
