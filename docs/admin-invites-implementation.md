# 后台邀请代理交付（2026-11-25）

后台“邀请代理”已从旧账号启停列表替换为创建表单、四项统计、直属代理资料与七列操作历史。新建账号实际绑定当前 TRIAL 权益并可登录；删除撤销会话、恢复名额并保留历史。账号启停继续在“会员管理”完成。

## 调查依据与实现范围

编码前已形成[页面与接口契约](./admin-invites-contract.md)。来源是保存的发布组件、213 条组件 CSS、20 条公共主题规则，以及阻断外网后的 localhost 合成重放（24 条 GET、无写请求和 pageerror）。这些证据证明客户端结构，**不能证明源后台真实响应、组织/财务政策或写入行为**。本轮连接用户已打开的浏览器失败：CUA 返回 `GetCursorPos failed: 拒绝访问 (0x80070005)`，桌面后备接口返回 `failed to write kernel assets`；未声称重新观察了源站会话。

| 模块 | 已接通行为 |
|---|---|
| 创建 | 数字账号主体/只读生成候选、名称、密码/确认、返利上限、当前试用套餐、能力限制和剩余名额 |
| 身份与权益 | 独立业务账号、bcrypt 密码、真实目录快照与会员绑定、按目录计算到期时间 |
| 直属列表 | 账号/名称/备注搜索，套餐、状态、返利、邀请与到期时间，备注失焦保存 |
| 删除 | 试用账号确认删除、旧会话失效、名额恢复；正式账号、有下级或资金余额拒绝删除 |
| 历史 | 成功创建/删除事件长期保留；日期、动作、管理员、目标、详情、精确 IP；7/30/90 天、今年、全部；20/50/100 分页 |
| 异常处理 | 乐观锁、目录版本、幂等回执、丢响应原 key 重试、草稿保护、15 秒有界请求、迟到响应/身份切换保护 |
| 响应式与键盘 | 桌面双栏、手机重排；删除按钮可见，历史表局部横向滚动；确认弹窗焦点、Tab 循环与 Escape 关闭 |

超管首次创建时建立独立、禁用、不可登录的内部组织父节点 `invite_owner_<admin-id hash>`，不复用现有业务账号，也不改变超管凭据。普通管理员沿用其关联业务根，只能管理直属下级；其历史仅显示本人成功事件，超管可看全部邀请历史。内部节点不进入会员目录。

源页读取 `/api/admin/plans` 的试用项；本地在邀请列表增加 `trialPlan` 和 `catalogVersion`，让仅有 `ADMIN_INVITES` 的管理员可创建，不需要授予或放宽 `ADMIN_PLANS`。后端仍验证当前套餐 revision、免费价格及启用状态。默认上限 5，可通过 `ADMIN_TRIAL_INVITE_LIMIT` 配置，`0` 明确禁用名额；已存在的管理员组织可有独立限额。过期但未删除/转正的试用账号仍占用名额。

## 代码与 API

前端：`frontend/src/components/AdminInvites.vue`、`frontend/src/domain/adminInvites.js`、`frontend/src/admin-invites.css`，由 `AdminView.vue` 懒加载。后端：`backend/app/support/AdminInviteService.php`、`ApiController.php`；复用 `MembershipPurchaseService::snapshot()` 和 `MembershipPurchaseRepository::mirrorFreeInvitation()`。

| 方法与路径 | 本地契约 |
|---|---|
| GET `/api/admin/invites?keyword=` | 统计、权限/套餐、直属列表；只读，不创建内部父节点 |
| GET `/api/admin/invites/generated-account` | `{account}` 候选；不预留，创建时重新检查唯一性 |
| POST `/api/admin/invites` | `account,name,password,confirmPassword,rewardRate,planCode=TRIAL,catalogVersion,planRevision` |
| PUT `/api/admin/invites/{id}/remark` | `remark,expectedRevision` |
| DELETE `/api/admin/invites/{id}` | `expectedRevision` |
| GET `/api/admin/invites/operations` | `startDate,endDate,actionCode,operatorKeyword,targetKeyword,detailsKeyword,ipAddress,page,pageSize` |

全部写请求要求 `Idempotency-Key`（8–100 位字母、数字、`_`、`-`），成功后返回代理 DTO。无效输入 422，未登录 401，权限/能力不足 403，非直属/不存在 404，版本/名额/冲突 409。锁内重新认证与验证；未知结果只重试原请求，不生成新 key。

## 数据库与事务

复用迁移 **001–018**，无新增 DDL。JSON/MySQL `app_state` 是当前运行事实源：账号及组织、`membershipPlanSnapshots`、`membershipBindings`、`adminInviteOperations`、`adminInviteReceipts` 和 `adminAudit` 同事务更新。回执只保存 bcrypt 包装的请求摘要和成功 DTO，不保存明文密码。

MySQL 在同一事务镜像 `accounts`、`runtime_account_links`、`account_profiles`、`membership_plan_snapshots`、`membership_bindings`。绑定 `source_type=INVITE_REGISTRATION`，`source_id` 指向邀请事件。免费试用不生成购买、wallet、ledger 或返利流水。邀请历史/回执仍存 app_state JSON，未另建关系型审计表；详见[数据库设计](./database-design.md)。

内部组织父节点将来涉及正式续费返佣时，其资金管理/归集尚未贯通。该模块不意味着完整财务闭环、第三方支付或结算完成；也没有用本地保护策略替代源政策实证。

## 验证与复现

当前专项：服务层 **78 项**、MySQL **22 项**、浏览器 **7 条**、前端全套单元 **84 项**、PHP **149 文件**语法及 Vite **150 模块**构建通过。主入口仍有约 549 kB 压缩前大小提示。独立 MySQL 8.0.43 使用新库 `dafuhao_invites_20261125_a_validation`，应用 18 个迁移；真实 SQL trigger 故障验证创建/删除完整回滚，跨连接幂等和新 PHP 进程登录通过。测试触发器清理，33307 服务已正常 shutdown。

浏览器测试包括真实创建→会员目录→业务登录→备注→删除→旧会话失效→名额恢复；仅邀请权限且无套餐权限；跨组织拒绝；创建/删除丢响应重试；冲突保草稿；坏 DTO 禁写；字面查询参数；错误日期；历史失败；保存中禁导航；迟到读取拒绝覆盖。两个独立 PHP 进程争最后一个名额只允许一个成功。日期验证覆盖上海午夜及稳定分页。

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-invites-smoke.php
node tools/research/admin_invites_contract.mjs
# 仅本地合成源组件重放，不访问源后台
node tools/research/admin_source_replay.mjs --invites
Set-Location D:\liuhecai\frontend
npm run test:admin-invites
npm test
npm run build
```

MySQL 专项仅接受本机 33307 的全新 `dafuhao_invites_*_validation` 库，避免碰日常库。启动隔离测试实例并创建空库后，设置 `DB_DRIVER=mysql`、`DB_HOST=127.0.0.1`、`DB_PORT=33307`、`DB_NAME`、测试 `DB_USER/DB_PASSWORD`，依次执行 `php backend/scripts/migrate.php` 和 `php backend/scripts/verify-admin-invites-mysql.php`。测试账号需有触发器权限；仅用于该隔离验证库。

桌面/手机与删除确认截图已目视检查：[桌面](./verification/local-admin-invites-desktop.png)、[手机](./verification/local-admin-invites-mobile.png)、[确认弹窗](./verification/local-admin-invites-delete-mobile.png)。本地直属表在窄容器重排，修复了源合成重放里的裁切；不是逐像素相同。关联浏览器回归 **39条**（角色5、会员8、账号3、业务权限8、购买/续费7、套餐8）及服务回归 **339项**通过，加本模块合计46条浏览器/417项服务。关联模块回归与预览结果见[验证摘要](./verification/admin-invites-summary.json)。

## 运行与部署

本地后台入口：[5180 平台管理](http://127.0.0.1:5180/dfh-control-75d3957c717019e8)，本地管理员 `admin@example.test` / `ChangeAdmin_12345`，点击“邀请代理”。这些凭据仅供当前本地演示。

5180/8896已完整更新，PHP PID 14828。重启前检查各账号队列空闲并锁读备份至 `backend/runtime/preview-before-admin-invites-20261125.json`；只登录、GET读取及退出，未创建测试代理。原28单/12业务员/2反馈和33个非认证键逐内容不变。新接口返回0直属、5名额和3天TRIAL，当前会员目录为1个真实账号。见[预览验证](./verification/admin-invites-preview-http.json)。可复核：`node tools/verification/verify-admin-invites-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-admin-invites-20261125.json`；若后续已产生业务修改，请改用新的锁读基线，旧基线不再适用。

新安装按[通用部署](./deployment.md)安装依赖并配置数据库；Linux 运行 `php start.php start -d`，Windows 运行 `php windows.php`。已有实例同步上述后端文件、API 路由和完整前端 `dist`，先备份运行状态/数据库，确认迁移到 018，**完整重启 webman**；不要在已有库运行 seed。前端开发运行 `npm run dev -- --host 127.0.0.1`，生产由 Nginx 托管 dist 并代理 `/api`。

回退需成套恢复前后端代码，并保留已创建身份、权益、历史和撤销状态；不要把旧状态备份直接覆盖新数据或复活被撤销的会话。本轮不会在日常预览创建测试代理。全站剩余范围以[交付状态](./delivery-status.md)为准。
