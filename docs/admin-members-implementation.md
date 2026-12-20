# 后台真实会员管理：阶段交付

2026-11-25。平台后台的会员管理现已读取真实登录账号，支持搜索、七类筛选、13 列表格、层级图、详情抽屉及改名、启停、强制下线、定向解锁、改密、单人/全部延期。原财务样本仍从财务工作台读取，不按相同邮箱与主站身份自动合并。

这不是完整后台交付。套餐扣款、临时可查看额度、真实账号钱包上下分、返佣写入、其他后台占位模块仍待完成；未知已录/已导、累计充值、查看额度显示“—”。主站既有导出额度不冒充源站的可查看额度。

## 证据与界面

编码前范围见 [实现契约](./admin-members-contract.md)。现行入口 JS、后台 JS/CSS 三个资源 HTTP 200，SHA-256 与归档一致，见 [资源复核](./evidence/admin-members-served-assets.json)。[静态审计](./evidence/admin-members-static-audit.json) 保存精确源片段、请求、权限与 CSS。源业务账号此前无后台权限，尚未获得可用后台身份，因此源服务端的权限范围、期限算法和实际写结果仍未验证。

`tools/research/admin_source_replay.mjs` 只在 localhost 执行已归档资源，使用合成数据并阻断外联。产生列表桌面/手机、详情、密码及延期五张截图；15 个请求、零 pageerror，未配置的三个附属 API 明确返回 403。此重放用于核对界面，不证明源后台实际行为。

本地匹配 238px 深色侧栏、手机横向菜单、1350px 表内滚动、510px 详情抽屉、430px 修改弹窗和手机底部表单。列表无分页，搜索后分类基于取回数组；层级图支持祖先补齐和展开/收起。新增键盘焦点、Escape、15 秒超时、请求取消和旧结果隔离。10 秒静默刷新在页面隐藏、输入聚焦、详情/表单打开及提交期间暂停，这是本地交互改进。

截图：

- [本地桌面列表](./verification/local-admin-members-desktop.png)
- [本地详情抽屉](./verification/local-admin-members-drawer.png)
- [本地手机列表](./verification/local-admin-members-mobile.png)
- [本地手机改密表单](./verification/local-admin-members-password-mobile.png)
- [源资源离线桌面参考](./evidence/admin-members-offline-desktop.png)
- [源资源离线详情参考](./evidence/admin-members-offline-drawer.png)

## 模块与接口

| 模块 | 文件 | 行为 |
|---|---|---|
| 管理外壳 | `frontend/src/views/AdminView.vue` | 按源权限过滤 19 菜单，异步加载会员组件；保存/未知结果时阻止切换、刷新、退出；保留财务模式 |
| 会员界面 | `frontend/src/components/AdminMembers.vue` | 列表、层级、详情、生命周期表单、请求/焦点/会话隔离 |
| 前端领域 | `frontend/src/domain/adminMembers.js` | DTO 校验、分类与关系树、能力校验、版本与冻结幂等请求 |
| 后端 | `backend/app/support/AdminMemberService.php` | 真实目录、明确管理范围、单事务修改/撤会话/回执/审计 |
| 身份与投影 | `AuthService.php`、`NormalizedBillingRepository.php` | 失败桶账号索引、最后登录/活跃信息、身份哈希/版本投影同步 |
| 路由 | `backend/app/controller/ApiController.php` | 新源路径，旧财务列表改显式名称，方法与参数校验 |

基础读取：`GET /api/admin/auth/me` 返回管理员对象；`GET /api/admin/members?keyword=...` 和 `/api/admin/relations` 返回 `data` 裸数组。详情直接使用列表选中行。原财务分页改为 `GET /api/admin/finance-members`；`/api/accounting-access/public/members` 保持原样。旧 `/api/admin/members/{financeMemberId}/wallet/...` 仍只作用于原财务 ID，不接收真实账号 ID。

单人动作以 `/api/admin/members/{userId}` 为前缀：

| 方法 | 后缀 | 业务字段 |
|---|---|---|
| PUT | `/display-name` | `displayName` |
| PUT | `/status` | `status: ENABLED/DISABLED`、必填 `reason` |
| POST | `/force-logout` | 无 |
| POST | `/unlock` | 无 |
| PUT | `/password` | `newPassword` |
| POST | `/extend-expiry` | `days` |

单人请求还须 `revision`、`requestId`，前端同传 `Idempotency-Key`。批量 `POST /api/admin/members/extend-all-expiry` 只传 `days`、`requestId`。重复请求返回原结果，不再次执行；同 ID 不同内容拒绝。网络/超时未知结果保留原草稿、请求体和 ID，允许重试；版本冲突必须先刷新版本并再次确认。

SUPER_ADMIN 使用全目录；普通 ADMIN 必须有 ADMIN_MEMBERS 和显式 `managedAccountIds`，未配置不默认全量，越界目标返回 404。基础 auth/me 允许其他合法 ADMIN 读取本人身份，但无会员范围时能力全为 false。普通管理员范围已通过隔离 fixture 验证；日常管理员登录仍使用本地环境配置的单个管理员，后台管理员创建/角色配置尚未实现。

状态、改密和强制下线撤销该账号现有登录与记忆会话；启用不复活旧会话。解锁只清目标可定位的登录失败桶，旧无索引桶按原 TTL 到期。已提交任务不宣称被撤销。密码至少 6 个 Unicode 字符，UTF-8 最多 72 字节，避免 bcrypt 截断。

延期采用明示本地规则：整数 1–3650 天，未过期从原期限、已过期从当前时刻开始，每天 24 小时；无期限 DEMO 跳过。批量冻结管理员范围内目标集，与搜索/分类无关。源期限算法仍待真实后台实证。

## 持久化与验证

无新表和迁移。真实身份、会话、失败桶、`adminMemberReceipts`、`adminMemberAudit` 存根状态；MySQL 模式根事务锁 `app_state`，同事务更新 `accounts`、`account_profiles`、`runtime_account_links`。只同步账号投影，不触发钱包镜像。密码回执使用 bcrypt proof，不保存明文或快速密码摘要。详细字段、限制与 MySQL 回放见 [后端交付](./admin-members-backend-implementation.md) 和 [数据库设计](./database-design.md)。

本轮验证：

- 会员浏览器/HTTP **7/7**；旧财务/查账 **3/3**、账号 **3/3**、反馈 **4/4**、公告 **5/5**，共 **22 条**。
- 前端单元 **58/58**（新增会员领域 12 项）；生产构建 **132 模块**。会员代码单独分包，主 JS 494.53 kB。
- 后端会员服务/HTTP **95**，账号组织 **54**、旧财务 **55**、查账 **59**、认证 **44**，共 **307 项**。
- 全新独立 MySQL 验证库的 15 个迁移成功，新增 **24 项**通过；真实 SQL trigger 拒绝证明账号、会话、记忆会话、回执/审计和账号投影完整回滚，钱包、流水与其版本保持原值。
- 后端涉及的 9 个 PHP 文件 lint 通过。测试端口 5174/8789、8898、33307 验证后释放。

日志在 `docs/verification/admin-members-*.txt` 及 `docs/evidence/admin-members-*.log`；汇总见 [验证摘要](./verification/admin-members-summary.json)。

## 运行与当前预览

当前 [5180 平台后台](http://127.0.0.1:5180/dfh-control-75d3957c717019e8) 已接入新接口；本地管理员 `admin@example.test` / `ChangeAdmin_12345`。这些是本地演示凭据。财务入口为 `/dfh-ledger-4f87c2a91b6d/login`，选择“管理员”后使用相同本地管理配置。

8896 确认队列空闲、加读锁备份后完整重启，保留原进程环境，资金演示仍关闭。只读 HTTP 验证确认真实目录与独立财务目录均可读取，随后注销。本次原 **28 订单、12 业务员、2 反馈及 12 个业务数据区逐内容不变**。备份 `backend/runtime/preview-before-admin-members-20261125.json`，验证结果 [preview-http](./verification/admin-members-preview-http.json)。预览原本仅一个真实账号，因此非空多会员/层级写流程使用独立 fixture 验证，没有向日常预览加入测试会员。

复核命令（浏览器套件串行运行）：

```powershell
Set-Location D:\liuhecai\frontend
npm test
npm run test:admin-members
npm run test:admin
npm run test:accounts
npm run test:feedback
npm run test:announcements
npm run build

Set-Location D:\liuhecai
php backend/scripts/admin-members-smoke.php
node tools/research/admin_source_replay.mjs
node tools/verification/verify-admin-members-preview.mjs
```

会员 PHP 专项的端口/状态配置及 MySQL 独立实例命令以 [后端交付](./admin-members-backend-implementation.md) 为准。部署时同时更新四个后端生产文件和完整前端 dist，完整重启 webman；旧前端依赖分页 members 的调用必须一起迁移到 finance-members。回退时配套恢复上一版前后端，保留当前业务、密码、会话与审计状态。本轮备份用于事故恢复核对，不应覆盖后续修改或恢复已撤销会话。
