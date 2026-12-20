# Vue + webman 复建数据库设计草案

2026-11-28新增迁移026：`runtime_issue_catalog_state.current_issue_number`支持NULL。新整期清理最终事务移除活动目录期号和全部开奖结果版本；关系键可为私有审计保留。当前期删除后不自动改投历史期，26迁移/84表，详见[期次清理交付](issue-catalog-deletion-implementation.md)。

2026-11-28业务员时间投影修复：API `updatedAt` 保留秒.六位微秒的并发版本令牌，`salespersons.updated_at` 精确转换为上海时区 `DATETIME(6)`。只影响关系投影，无新DDL，当前仍25迁移/84表。实际HTTP录单、原单配置快照与结算SQL核对方法见[真实MySQL结算矩阵](financial-matrix-implementation.md)。下文各日期段落记录对应历史实现状态。

2026-11-28最新结算增量：[订单/业绩/导出统一回执](./order-settlement-receipt-implementation.md)接通已保存玩家净额，修复零派奖中奖被显示未中及隐藏退水改变导出净额的问题。服务57、MySQL11、新网页2/2、原导出4/4、原订单表10/10、单元178/178及211模块构建通过；无新DDL（025/84表），日常37业务键及28单/12业务员/2反馈保持。源非零资金等价仍未证明。

2026-11-28最新结算增量：[数据中心已保存结算回读](./data-center-settlement-implementation.md)已接通号码/组合、八类汇总与来源，明确玩家/收单方/占成后净额；仅使用已保存回执，撤销恢复未知，待结算/矛盾回执不显示部分合计。服务38、MySQL13、网页3/3、原数据中心11/11、单元175/175及211模块构建通过，无新DDL（仍025/84表）。日常37业务键及28单/12业务员/2反馈保持；源站非零公式与完整等价仍未证明。下文旧版本数字为历史记录。

2026-11-28当前增量：[当期解析质量与原单统计](./current-document-statistics-implementation.md)已接通Vue/webman后台任务、真实解析与缓存、去重来源、原因/玩法/账户筛选及组织隔离。服务36、MySQL15、网页4/4、后台入口回归4/4、单元172/172与209模块构建通过；迁移001–025共84表，日常37业务键及28单/12业务员/2反馈保持。源后台任务成功语义仍未证明。下文旧版本数字属于历史阶段。

2026-11-28整期删除已接通：所有账号范围统计、确认、持久后台任务、分批事务、未开始取消、失败续跑、丢响应查询及完成后期次封锁。服务34、MySQL13、网页3/3、原结算4/4与复核1/1、单元170/170、206模块构建通过。新增024两表，当前83表；日常37业务键及28单/12业务员/2反馈保持，未执行日常删除。[代码、范围与运行](./issue-deletion-implementation.md)。此前“未开放删除/81表”描述为对应历史版本；图片字节及私有审计保留，源真实删除语义仍未证明。

2026-11-28侧栏结算回读已接通：源形状`GET /api/bets/settlements`、正负金额、待结算/空账区分、SSE自动更新、断网保留上次值、彩种/账号与迟到响应隔离；服务29、MySQL9、网页3/3、原侧栏6/6、通知回归1/1、单元167/167、203模块构建通过。日常37业务键及28单/12业务员/2反馈保持，无新增DDL。[代码、语义与运行](./sidebar-settlement-implementation.md)。

2026-11-28待复核闭环已交付：历史原单重新解析、当前配置明确确认、多玩法拆单、带原因单条/批量软删除、丢失响应幂等恢复及手动重试原结算任务；服务27、MySQL12、网页完整流程1/1、结算网页回归4/4、单元160/160、构建201模块通过。复用023/81表，日常37业务键及28单/12业务员/2反馈保持。源资金语义及全站等价仍未证明。[使用、代码与复现](./settlement-review-implementation.md)。

2026-11-28本地整期结算与撤销已接通：后台按已保存七球和原单快照提交，订单/逐注/账号汇总/期次同事务保存；支持幂等重试、重启续跑、复核等待与原结果撤销。服务28、网页4/4、MySQL16、单元160/160、199模块构建通过。新增023迁移，当前新建库81表；日常28单/12业务员/2反馈及37业务键保持，未执行日常结算。[使用、事务与部署](./issue-settlement-implementation.md)。

2026-11-27订单结算试算无新增DDL：只读原单和开奖目录，关系表中的payout_amount、settlement_amount、settled_at不由试算填写，仍为77表/22迁移。[实现与SQL验证](./settlement-preview-implementation.md)。

## 客户端诊断回传（2026-11-26）

`clientDiagnostics` 是现有 `app_state.state_json` 中的账号哈希分区，保存两个客户端诊断端点的有限事件回执；每账号最多 500 条，事件只保留路径、状态、阶段、耗时和指标等已校验字段，不保存请求正文、Cookie、Authorization 或密码。无新增迁移；如果切换 MySQL，随 `app_state` 同事务保存。该桶用于协议兼容，不等同于桌面客户端日志包或微信运行数据。

## 回归案例实际持久化（2026-11-25）

根状态 `regressionState` 继续存于 `app_state.state_json`，无新DDL：`revision` 为全局写入版本，`cases` 保存不可变原文、来源、上下文、人工结论、完整预期、金标、软删除状态及不可变runs/events；`jobs`保存创建时案例与发布快照、逐项结果和真实进度，`receipts`保存请求摘要与响应。操作审计同事务追加到adminAudit，不修改或镜像业务订单/账务表。

单案例revision与预期hash、年度上下文、发布代次/快照及解析器/trace/回归代码版本一起约束运行可用性。每次worker tick在MySQL行锁内提交一项；异常SQL回滚整项，重启或多个worker均不会重复提交。40项独立MySQL验证通过，包含真实故障注入、并发、进程恢复和规范化表保持。完整结构及限制见[回归案例交付](./admin-regression-implementation.md)。

## 解析规则工作台实际持久化（2026-11-25）

新增根状态 `parserRuleConfig`，仍存于现有 `app_state.state_json`，无新增 DDL 或迁移。`revision` 是管理写入乐观锁；`generation` 是单调递增的发布代次，回滚也递增。`published/draft/history` 分别保存不可变生产、编辑草稿和历史快照；每份快照含规则、快捷条件号码、年度生肖/波色/默认条件基准。

`goldCases/goldRevision/goldRun` 保存预期状态/块/注/金额与绑定当前草稿、基准、引擎、案例版本的结果；`audit/receipts` 保存每次操作、目标快照、代次、原因及幂等回执。MySQL 全部在一个 InnoDB 状态事务中提交，业务账户只能只读投影发布快照。发布身份进入预览、trace、任务和订单配置快照。当前 `quick_tasks` 仍是设计表，真实任务运行仓储为 app_state，不能声称新增了独立规则或任务 SQL 镜像。

25 项独立 MySQL 验证包含实际写失败回滚、跨连接和新进程重载、成功/失效队列、历史订单以及两进程同 revision 只有一个提交。生产规模尚未压测，金标测试当前持全局锁。详细字段、可执行规则子集和复现见 [规则工作台交付](./admin-parser-implementation.md)。

## 角色与域名运行状态（2026-11-25）

本轮无新增DDL，复用001–018。`adminCredentials[sha256(login)]` 保存独立管理员id、login、displayName、bcrypt passwordHash、roles、15项permissions、status、version/revision、lastLoginAt与businessAccountId；业务accounts对应行用adminCredentialId反向关联。根超管保留原独立身份。MySQL时业务身份经NormalizedBillingRepository在同一app_state事务内镜像到规范化账号表；故障触发器验证两者一起回滚。

`adminRoleReceipts` 保存操作、目标、请求键、bcrypt处理后的请求摘要和无凭据响应；不存明文密码。`adminDomains[adminId]` 保存hostname、HTTPS失败跳转、PENDING/ACTIVE/ERROR、revision、challenge、checks、checkedAt和lastError；公开DTO剔除challenge。`adminDomainVersions` 在解绑后保留版本，`adminDomainHostHistory` 防止旧入口变成无限制主入口。域名检测网络阶段不持锁，写回再次核对绑定和身份版本。以上桶仍存app_state，不能宣称已建立独立角色/域名关系表。

审计进入adminAudit，改密不记密码值。详情、事务/跨连接验证、Host策略与部署见[模块交付](./admin-roles-implementation.md)。已配置域名后回退旧鉴权代码前应先关闭这些入口；数据库不通过回写旧备份丢弃新业务。


2026-11-25管理员本人改密新增根状态 `adminCredentials`（按账号 SHA-256 键存 login/id、bcrypt 哈希、version、roles/permissions、passwordChangedAt）及 `adminAuthAttempts`（失败次数与截止时间）。新会话保存 `credentialVersion`；同一 JSON 锁/MySQL `app_state` 事务内改密、撤销本人全部管理员会话并新增无敏感值审计。没有新规范化表，也不与业务 `accounts` 合并。MySQL 独立空库应用 001–018 后，11 项跨连接/全新 PHP 进程/真实 SQL 失败回滚检查通过；见[改密契约](./admin-password-contract.md)。

2026-11-25操作审计查询无新表/迁移。只读合并 `adminAudit/adminMemberAudit/membershipCatalogAudit`；JSON 与 MySQL `app_state.state_json` 使用相同事件投影。北京时间日期范围、精确操作匹配和分页均在内存完成，尚非独立索引审计表或大规模日志方案。安全摘要只返回已改变字段名和已保存合法 IP；见[审计交付](./admin-audit-implementation.md)。

2026-11-25套餐目录管理无新表/迁移。根状态新增 `membershipCatalog`（完整plans、catalogVersion、observedAt/updatedAt、每项revision及不可变history）、`membershipCatalogReceipts`与`membershipCatalogAudit`，JSON根锁或MySQL app_state事务同时提交。无配置只读参考seed；损坏配置拒绝fallback。历史规范化plans/subscriptions及账户/钱包/导出额度不被目录修改覆盖。独立33307新库15迁移和15项验证通过，包含实际SQL触发器失败完整回滚、重连/重放与旧表逐行不变；见[套餐后端交付](./admin-plans-backend-implementation.md)。本地钱包购买/邀请绑定随后由016–018迁移及购买快照表承载，仍不代表第三方支付。

2026-11-25真实会员管理无新表/迁移。目录来源为根状态 `identity/accounts`；`version` 控制认证、`revision` 控制资料并发。新增 `adminMemberReceipts`（按管理员/requestId哈希索引，含目标、规范请求指纹、原响应、bcrypt密码proof）和 `adminMemberAudit`（脱敏前后值、动作、原因、时间）仍存 JSON 或 MySQL `app_state`。`authAttempts` 新登录失败桶带kind/accountId索引，旧不可定位桶按TTL过期。MySQL根事务同写既有 `accounts/account_profiles/runtime_account_links`，不执行资金镜像。15迁移与24项新库验证确认投影拒绝时完整回滚、资金历史和版本不变。真实目录不与独立财务 `members` 按邮箱合并；细节见[会员后端交付](./admin-members-backend-implementation.md)。

2026-11-25到期访问模块没有新增表、迁移或持久化前端状态。继续由账号目录的 `expiresAt` 计算 `trialExpired`；奖励余额/流水使用现有账务服务。见 [到期访问交付](./membership-access-implementation.md)，正式付款与权益事件仍属待完善范围。

业务权限交付只新增无状态的webman直属下级只读投影 `GET /api/invites/wallet-recipients`；账号目录已有roles/permissions及钱包数据继续持久化，不新增表或迁移。见 [业务权限交付](./business-access-implementation.md)。

编制日期：2026-11-24，状态截至2026-11-26。**完整结构仍为设计草案，不能当作原站DDL。** `001–020` 迁移声明72张表（含 `app_state`），全新MySQL库另有迁移台账 `schema_migrations`，共73张。`013–015` 已接通账务规范化镜像；`020` 新增账号隔离的订单/业务员镜像。除这两条路径外，大部分运行态仍使用JSON/MySQL `app_state`。实际字段、事务与约束见 [后台财务实现](./admin-finance-implementation.md)、[反馈交付](./feedback-implementation.md)、[快捷任务交付](./quick-parse-implementation.md)、[本地账务演示](./billing-demo-implementation.md) 和 [账号组织契约](./account-organization-contract.md)。

本设计来自已保存的页面、接口调用和静态资源，用于独立重建。没有取得原站数据库 DDL、后端源码或完整结算规则，因此以下表名、索引和事务方案都是建议，不是对原数据库的还原声明。功能依据见 [静态分析](./static-analysis.md)；运行时字段和截图见 [证据目录](./evidence/)。

## 1. 数据边界与统一约定

建议生产数据库使用 MySQL 8.0、InnoDB、utf8mb4。所有业务时间以 UTC 的 `DATETIME(6)` 保存，展示和业务日归属按 `Asia/Shanghai` 计算。业务日边界必须按具体报表配置；资源中“近 30 个业务日”文案使用17:00区间，展示日期实际按UTC日生成，源服务端时间口径未证实，不能推广为其他报表规则。

已落地的邀请下级30日统计读取同一根`app_state`快照中的账号目录及业务分区，不新增表、迁移或预计算数据。当前按现存父订单`createdAt`统计；旧无offset值按历史写入时的`APP_TIMEZONE`解释，带offset值按自身偏移换算。此实现未切换规范化`orders`仓储，也没有新增MySQL专项验证，详细边界见 [统计契约](./invitation-orders-contract.md)。

| 约定 | 建议定义 |
|---|---|
| 主键 | 默认 `id BIGINT UNSIGNED`；对外使用字符串序列化，避免 JavaScript 精度丢失 |
| 账户隔离 | 所有业务表含 `owner_account_id`；不信任请求传入的所有者，由会话及权限计算 |
| 时间/并发 | 普通可编辑表含 `created_at, updated_at DATETIME(6)`、`version BIGINT UNSIGNED` |
| 业务金额 | 注单原值、计算中间值使用 `DECIMAL(20,4)`；界面金额通常显示两位，但输入精度与最终舍入点仍待样例确认 |
| 钱包货币 | 入账余额和流水金额使用 `DECIMAL(20,2)`；超过精度直接校验失败，不静默四舍五入 |
| 比例/赔率 | 占成、返水、返利用 `DECIMAL(8,3)`（百分数 0–100）；赔率用 `DECIMAL(12,4)`，要求大于零 |
| 未结算 | `payout_amount, settlement_amount, profit_loss` 可为 NULL；不得将未知/未结算当成零 |
| 标识/代码 | `lottery_code, play_code, status` 使用受约束的 VARCHAR；代码清单由迁移/字典定义 |
| 可变选择 | 号码、尾数、生肖组合使用规范化 JSON 数组并保留规范化键；不把金额、所属期号或权限仅放 JSON |
| 删除 | 普通业务资料软删除并保留审计；已结算单据及资金流水用作废/冲正记录，不直接擦除历史 |
| 跨所有者关联 | 子表外键尽量引用 `(owner_account_id,id)` 唯一键，防止串账户引用 |
| 敏感字段 | 仅存密码哈希、令牌哈希；登录口令、密码、原 Cookie 不写入种子数据、日志或文档 |

本设计中“账户”是能够登录或拥有套餐/钱包的主体，“业务员资料”是用于录单及参数归属的业务对象。二者是否一对一由角色场景决定，不能因为有业务员姓名就自动创建可登录账号。管理员补货配置归当前账户，不伪造普通业务员 ID。

## 2. 账户、组织与会话

| 表 | 主要字段（除统一字段） | 约束/索引与用途 |
|---|---|---|
| `accounts` | `login_name VARCHAR(191), display_name VARCHAR(64), password_hash VARCHAR(255), parent_account_id BIGINT NULL, account_type VARCHAR(32), status VARCHAR(24), auth_version BIGINT, trial_started_at, trial_expires_at, disabled_until, deleted_at` | `UNIQUE(login_name)`；`INDEX(parent_account_id,status)`；组织账户禁止成环 |
| `account_closure` | `ancestor_id, descendant_id, depth SMALLINT` | `PRIMARY KEY(ancestor_id,descendant_id)`；`INDEX(descendant_id,depth)`；用于后台组织范围，普通页面仍按实际权限缩小 |
| `roles` / `permissions` | `code VARCHAR(64), name VARCHAR(100)` | 各自 `UNIQUE(code)`；包括已观察到的 `ORDER_REVIEW`、`WECHAT_AUTOMATION` 等 |
| `account_roles` / `role_permissions` | 各自两端 ID | 组合主键；如需账号例外权限，用独立 `account_permissions` 记录并明确优先级 |
| `account_domains` | `account_id, hostname VARCHAR(253), enabled` | `UNIQUE(account_id,hostname)`；独立管理员域名约束的建议模型，规则待后台验证 |
| `access_gates` | `name, secret_hash, enabled, rotated_at` | 入口口令独立于账号密码；不保存原站口令 |
| `access_grants` | `grant_hash BINARY(32), gate_id, expires_at, revoked_at` | `UNIQUE(grant_hash)`；与客户端入口验证上下文绑定，过期自动无效 |
| `sessions` | `account_id, session_hash BINARY(32), slot_id VARCHAR(64), device_label, user_agent, ip VARBINARY(16), created_at, last_active_at, expires_at, revoked_at, auth_version` | `UNIQUE(session_hash)`；`INDEX(account_id,revoked_at,expires_at)`；移除设备即撤销该会话 |
| `remembered_accounts` | `account_id, device_hash, selector, secret_hash, expires_at, revoked_at` | 持久登录与普通会话分开；`UNIQUE(selector)`；“忘记账号”同时撤销对应凭据 |
| `account_preferences` | `account_id, namespace, preferences JSON, version` | `UNIQUE(account_id,namespace)`；保存彩种/自动刷新等适合服务端持久化的偏好 |

多账号槽位仅用于选择会话上下文，不能凭槽位值读取其他账号数据。每个请求必须重新解析会话与权限；webman 常驻进程不能将当前用户保存在跨请求共享的静态变量中。

## 3. 业务员与玩法配置

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `salespersons` | `owner_account_id, linked_account_id NULL, name VARCHAR(64), share_rate, rebate_enabled, wechat_name VARCHAR(128), wechat_id VARCHAR(128), record_self_message, remark VARCHAR(500), status, deleted_at` | `INDEX(owner_account_id,status,name)`；同名是否允许待运行样例确认，暂不臆造唯一约束 |
| `salesperson_rules` | `owner_account_id, salesperson_id, sort_order, enabled, source_text, replacement_text, local_exclusions JSON, whole_skip_terms JSON` | `INDEX(owner_account_id,salesperson_id,sort_order)`；最多 50 条；局部排除与整条跳过互斥 |
| `play_definitions` | `code VARCHAR(40), group_code, label, selection_kind, selection_size, supports_drag_head, max_combinations, active` | `UNIQUE(code)`；当前证据共 8 类、29 个子玩法 |
| `play_config_sets` | `owner_account_id, salesperson_id NULL, scope VARCHAR(24), scope_key VARCHAR(100), name, version` | `UNIQUE(owner_account_id,scope_key)`；scope 为 `SALESPERSON / MANAGER_REPLENISHMENT / TEMPLATE`，scope_key 由服务端生成，避免 NULL 组合唯一键漏约束 |
| `play_configs` | `owner_account_id, config_set_id, play_code, enabled, odds_a, odds_b NULL, rebate_a, rebate_b NULL` | `UNIQUE(owner_account_id,config_set_id,play_code)`；A/B 分支条件由玩法定义与年份字典确定 |
| `number_attribute_sets` | `version_code, valid_from, valid_to, year_label, status, published_at` | `UNIQUE(version_code)`；生肖、五行、波色、快捷条件需可追溯版本 |
| `number_attributes` | `attribute_set_id, number TINYINT, zodiac_code, color_code, element_code, attributes JSON` | `PRIMARY KEY(attribute_set_id,number)`；号码限制 1–49 |
| `quick_conditions` | `attribute_set_id, code, category, label, numbers JSON, sort_order` | `UNIQUE(attribute_set_id,code)`；同类并集/不同类别交集由引擎处理 |

当前 `/sales` 页面参数、静态初始化参数和 `/sales/add` 模板参数存在差异。实施时优先加载业务员/管理员已保存配置；新建时采用明确选中的模板。每次录单必须保存参数快照，之后改赔率、返水或占成不得改写历史单据。

29 个子玩法：特码、平码、平特尾、平特肖；连码 5 种；四至十五不中 12 种；二至五肖连 4 种；二至五尾连 4 种。前端“二全中”和配置“二中二”的标签差异需映射到同一已观察代码 `ER_ZHONG_ER`，不能多计为两个玩法。

## 4. 彩种、期次与开奖

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `lotteries` | `code VARCHAR(24), name, timezone, default_draw_time TIME, calendar_config JSON, enabled` | `UNIQUE(code)`；澳门与香港期次日历独立 |
| `issues` | `lottery_code, issue_number VARCHAR(32), business_date DATE, open_at, close_at, draw_at, status, result_version INT` | `UNIQUE(lottery_code,issue_number)`；`INDEX(lottery_code,draw_at)` |
| `draw_results` | `issue_id, version INT, regular_numbers JSON, special_number TINYINT, attribute_set_id, source_ref, published_at, supersedes_id NULL` | `UNIQUE(issue_id,version)`；6 个正码+1 特码的互异与范围校验；实际来源待补 |
| `account_issue_settings` | `account_id, lottery_code, daily_open_time TIME, version` | `UNIQUE(account_id,lottery_code)`；个人开盘时间不修改全局开奖结果 |
| `settlement_runs` | `owner_account_id, issue_id, result_version, ruleset_version, status, started_at, completed_at, error_code` | `UNIQUE(owner_account_id,issue_id,result_version,ruleset_version)`；可重入结算任务 |

“开奖表的注单数”和“当前账号可见订单数”不是已证实的同一口径。接口和数据表需要分别命名统计范围；不能将全站数量当当前账户统计，更不能仅为展示相同数字扩大访问范围。

## 5. 原始输入、解析任务、注单与结算

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `source_batches` | `owner_account_id, salesperson_id NULL, source_type, source_batch_key, raw_text LONGTEXT, raw_attachment_id NULL, source_lottery_code NULL, source_issue_number NULL, fallback_lottery_code, auto_region_detect, payload_hash BINARY(32)` | `UNIQUE(owner_account_id,source_type,source_batch_key)`；原文保留且不因解析改写 |
| `parse_tasks` | `owner_account_id, source_batch_id, request_key, ruleset_version, state, attempts, lease_owner NULL, lease_until NULL, available_at, result_digest, error_code, error_message` | `UNIQUE(owner_account_id,request_key)`；`INDEX(state,available_at,lease_until)`；提议内部状态 `QUEUED/RUNNING/REVIEW/SUCCEEDED/FAILED`，API 映射需按实测契约 |
| `parse_segments` | `owner_account_id, task_id, source_order, char_start, char_end, lottery_code, issue_id NULL, normalized_text, annotations JSON, result JSON, status` | `UNIQUE(owner_account_id,task_id,source_order)`；支撑港澳拆分、逐段修复、错误定位 |
| `orders` | `owner_account_id, salesperson_id NULL, source_batch_id NULL, parse_task_id NULL, lottery_code, issue_id, order_number, source_order, mode, raw_text LONGTEXT, status, total_amount, rebate_amount, payout_amount NULL, settlement_amount NULL, share_rate_snapshot, config_snapshot JSON, ruleset_version, attribute_set_id, submitted_at, settled_at NULL, deleted_at NULL` | `UNIQUE(owner_account_id,order_number)`；`INDEX(owner_account_id,lottery_code,issue_id,salesperson_id,submitted_at,id)`；当前期列表/筛选 |
| `order_items` | `owner_account_id, order_id, line_no, play_code, selection JSON, selection_key VARCHAR(255), combination_count, stake_per_unit, gross_amount, odds_a_snapshot, odds_b_snapshot NULL, rebate_a_snapshot, rebate_b_snapshot NULL, share_rate_snapshot, status, payout_amount NULL, rebate_amount NULL, settlement_amount NULL, result_branch NULL` | `UNIQUE(owner_account_id,order_id,line_no)`；`INDEX(owner_account_id,play_code,selection_key)`；金额与快照字段可直接查询 |
| `order_revisions` | `owner_account_id, order_id, revision, actor_id, reason, before_data JSON, after_data JSON, source_task_id NULL` | `UNIQUE(owner_account_id,order_id,revision)`；修改原文、重解析、删除/冲正保留记录 |
| `settlement_items` | `owner_account_id, settlement_run_id, order_item_id, result_version, calculation_version, win_status, branch_code NULL, payout, rebate, share_amount, final_amount, calculation_trace JSON, reversed_by_id NULL` | `UNIQUE(owner_account_id,settlement_run_id,order_item_id)`；结果修正创建新版本/冲正，不覆盖已入账记录 |
| `submission_receipts` | `owner_account_id, request_key, payload_hash, status, order_ids JSON, task_id NULL, response_data JSON, expires_at` | `UNIQUE(owner_account_id,request_key)`；提交超时后查回执，禁止直接重复下单 |
| `parse_rule_versions` | `version_code, state, dictionary_version, definition JSON, published_by, published_at, previous_version_id NULL` | `UNIQUE(version_code)`；规则草稿/发布/回退属于后台待验证范围 |
| `parse_test_cases` / `parse_case_results` | 案例原文、期次上下文、预期结构与金额、规则版本、实际结构、差异、执行时间 | 样例必须可追溯来源；只有独立核实的案例才能成为一致性金标 |

前端已发现 `preview → task → receipt/order` 链路，不能设计成提交后立即伪造成功。原站文本语法、图片 OCR 和完整结算算法还缺少样例；应先固定输入、预期输出、上下文与规则版本，再实现对应逻辑。未确定的舍入规则不以 PHP 浮点结果冒充原站行为。

2026-11-24 补查的 [录单契约](./manual-order-contract.md) 明确：API 任务状态为 `PENDING/PROCESSING/PREVIEW/SUCCESS/FAILED/CANCELLED`，上表建议内部状态若采用需显式映射；手动回执的解析后数据为 `MISSING/RECORDED/REMOVED`。不中的一组指定数量号码只计 1 注，不按连码方式扩展。桌面持久恢复与网页直接提交不同，但幂等及归属检查应由服务端统一保证。

订单多关键词搜索可先采用有范围约束的参数化查询。数据量验证后再选择全文检索或搜索索引，不能为性能将其他账户原文读入应用后筛选。

## 6. 汇总、风险与补货

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `replenishments` | `owner_account_id, issue_id, request_key, mode, target_value, odds_snapshot, total_amount, status, created_by, confirmed_at` | `UNIQUE(owner_account_id,request_key)`；mode 对应 `MAX_LOSS/AVERAGE/NUMBERS` |
| `replenishment_items` | `owner_account_id, replenishment_id, number, amount, source_order_id NULL` | `UNIQUE(owner_account_id,replenishment_id,number)`；号码 1–49，建议量和确认量分别记录 |
| `risk_preferences` | `owner_account_id, lottery_code, max_loss, retained_amount, replenishment_odds, version` | `UNIQUE(owner_account_id,lottery_code)`；是否持久保存以原交互为准 |
| `issue_aggregates` | `owner_account_id, issue_id, scope_key, play_code, selection_key, gross_amount, occurrence_count, rebate_amount, share_amount, replenishment_amount, projected_profit_loss NULL, actual_profit_loss NULL, calculated_version` | 组合唯一键；建议作为可重建投影，不是财务账本或唯一真值 |

汇总从当前有效订单、结算与补货事实重建。数据中心刷新需一个一致的快照版本/时间窗口，防止号码表与侧栏汇总来自不同批次。补货计划在客户端或只读预览接口计算，确认时服务端重新校验当前期、赔率和输入，再写事实表及幂等回执。最大亏损前端求解已能从静态资源复核，但其输入 `projectedProfitLoss` 的服务端公式仍待验证。

## 7. 套餐、邀请、返利与资金账本

2026-11-25新增的套餐目录与只读报价从版本化参考JSON及既有`app_state`读取；目录配置本身无新表，购买快照/锁价/绑定和账务投影由016–018迁移承载。续费与邀请购买的本地钱包实现保存不可变套餐快照、购买回执、钱包事件和会员绑定，但不连接第三方支付。目录与金额的源实证及本地公式限制见 [报价契约](./membership-renewal-contract.md)，不能用参考文件替代正式价格发布及历史成交快照。

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `plans` / `plan_versions` | 套餐代码/名称、版本、价格、服务天数、当期导出额度、权益 JSON、启停时间 | 套餐修改不得追溯改变既有购买记录；当前可见 6 套餐为观测值，不写死价格 |
| `subscriptions` | `account_id, plan_version_id, state, start_at, expires_at, source_payment_id, version` | `INDEX(account_id,state,expires_at)`；续费/升级保留历史区间 |
| `invitation_drafts` | `owner_account_id, allocated_login_name, plan_version_id NULL, expires_at, consumed_at NULL, request_key` | `UNIQUE(allocated_login_name)`、`UNIQUE(owner_account_id,request_key)`；账号分配与正式创建分离 |
| `invitations` | `inviter_account_id, invited_account_id, draft_id, trial_slot_used, created_at` | `UNIQUE(invited_account_id)`；试用名额的占用/释放在同一事务校验 |
| `rebate_allocations` | `parent_account_id, child_account_id, rate, effective_at, previous_id NULL, actor_id` | 版本化；上限由父级有效分配决定；只增限制来自静态代码，需补实测 |
| `payment_orders` | `owner_account_id, order_number, purpose, plan_version_id NULL, amount, currency, status, provider, provider_reference NULL, idempotency_key, completed_at NULL, refunded_amount` | `UNIQUE(order_number)`、`UNIQUE(owner_account_id,idempotency_key)`；保存套餐快照和升级抵扣明细 |
| `payment_events` | `payment_order_id, source, external_event_id, payload_hash, status, received_at, processed_at` | `UNIQUE(source,external_event_id)`；外部支付服务及回调协议目前未取得 |
| `wallets` | `account_id, currency, available_balance, frozen_balance, version` | `UNIQUE(account_id,currency)`；余额为受事务保护的账本投影 |
| `ledger_transactions` | `reference_type, reference_id, idempotency_key, currency, status, reversal_of_id NULL, created_by, posted_at` | `UNIQUE(idempotency_key)`；一笔充值/续费/返佣对应一个平衡事务 |
| `ledger_entries` | `transaction_id, wallet_id, account_id, direction, amount, balance_after, category, counterparty_account_id NULL, posted_at` | `INDEX(wallet_id,id)`、`INDEX(account_id,category,posted_at)`；posted_at 从事务头冗余且同事务写入；同事务借贷平衡 |
| `reward_accruals` | `payment_order_id, beneficiary_account_id, source_account_id, rate_snapshot, base_amount, reward_amount, transaction_id, status` | `UNIQUE(payment_order_id,beneficiary_account_id)`；自购返利与层级差额分开分类 |
| `export_events` / `export_items` | 账号、期次、导出类型、请求键、单据 ID、额度计入结果、文件引用、完成时间 | `UNIQUE(account_id,request_key)`；同请求重试不重复计费，跨请求是否重复计额待契约确认 |

钱包充值、付费开通、续费、返佣必须以数据库提交后的账本与套餐最终状态为成功依据。提供者返回成功不代表系统已完成入账。事务锁定钱包行，校验父子关系、余额、套餐和返利上限，写平衡流水、订阅更新及 outbox 后统一提交；禁止“先扣款后另一个无事务请求开通”。退款使用冲正事务并按明确规则处理权益，不删除原流水。

## 8. 反馈、公告、附件和下载

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `feedback_tickets` | `owner_account_id, assigned_admin_id, category, title VARCHAR(60), body VARCHAR(1200), status, latest_version, archived_at NULL, closed_reason NULL` | `INDEX(owner_account_id,status,updated_at,id)`、管理员收件范围索引 |
| `feedback_messages` | `ticket_id, author_account_id, body VARCHAR(1200), sequence, created_at` | `UNIQUE(ticket_id,sequence)`；用户与指定管理员之间的线程 |
| `feedback_transitions` | `ticket_id, from_status, to_status, actor_id, reason, version, created_at` | `UNIQUE(ticket_id,version)`；处理/待确认/解决/关闭/恢复可追溯 |
| `feedback_reads` | `ticket_id, account_id, last_read_version, read_at` | 组合主键；新回复不能被较旧的 read 请求抹去未读 |
| `attachments` | `owner_account_id, storage_key, original_name, mime_type, size_bytes, sha256, purpose, status, created_at` | `UNIQUE(storage_key)`；文件不置于未经鉴权的公开可枚举路径 |
| `feedback_attachments` | `ticket_id, message_id NULL, attachment_id, sort_order` | 附件关联由服务端验证所属关系；每次最多 3 张、每张 5 MB |
| `announcements` | `title, body, status, audience_type, audience_rule JSON, publish_at, expires_at NULL, version, author_id` | `INDEX(status,publish_at)`；正文展示做安全处理 |
| `announcement_receipts` | `announcement_id, account_id, version, read_at, acknowledged_at NULL` | 组合唯一；已观察有内容公告，未提交阅读回执，回执持久化行为待验证 |
| `client_releases` | `platform, channel, version, artifact_type, storage_key, sha256, size_bytes, min_os, enabled, released_at` | `UNIQUE(platform,channel,version,artifact_type)`；安装包与网页分离交付 |

反馈上传限制与业务 OCR 上传限制不同，不能共用一个宽松校验器。下载页出现平台卡片不代表安装包可用；Windows 安装/便携、Android 已见下载入口，macOS/iOS 运行时为“敬请期待”。

## 9. 微信客户端、后台与运维支持

以下为完整目标保留的设计位置，尚未取得成功绑定会话、桌面桥接、后台业务页或真实消息协议。

| 表 | 主要字段 | 约束/索引与用途 |
|---|---|---|
| `client_devices` | `owner_account_id, public_device_id, platform, app_version, credential_hash, status, last_seen_at, revoked_at NULL` | `UNIQUE(public_device_id)`；客户端身份与网页会话分离 |
| `pairing_sessions` | `pairing_id, device_id, token_hash, state, expires_at, approved_by NULL, approved_at NULL, consumed_at NULL` | `UNIQUE(pairing_id)`；原子完成 `PENDING → APPROVED → CONSUMED`；过期不可批准 |
| `wechat_bindings` | `owner_account_id, device_id, external_account_key, salesperson_id NULL, chat_key, record_self_message, enabled` | 按确认后的平台消息标识建立唯一键；不得凭昵称假定唯一 |
| `wechat_messages` | `owner_account_id, binding_id, external_message_id, message_type, raw_content, attachment_id NULL, message_at, status, source_batch_id NULL, revoked_at NULL` | `UNIQUE(binding_id,external_message_id)`；采集重连不重复录单 |
| `image_cases` | `owner_account_id, attachment_id, source_message_id NULL, ocr_provider, model_version, extracted_text, annotations JSON, review_status, parse_task_id NULL` | 图片采集/识别/人工复核/解析各状态独立 |
| `accounting_access_codes` | `code_hash, owner_account_id, granted_by, scope JSON, starts_at, expires_at, revoked_at NULL` | `scope` 对应 `OVERVIEW/MEMBERS/PAYMENTS`；每次读取检查所属账本、生效/到期与撤销。原服务端会话数量上限未知，不据此设计前端限制 |
| `accounting_sessions` | `access_code_id, session_hash, expires_at, last_seen_at, revoked_at NULL` | 建议与可写管理员会话分开；授权撤销或到期后失效，不能仅在登录时检查 |
| `audit_events` | `actor_id, actor_session_id NULL, action, entity_type, entity_id, owner_account_id NULL, request_id, before_digest, after_digest, metadata JSON, created_at` | `INDEX(owner_account_id,created_at)`、`INDEX(actor_id,created_at)`；脱敏、追加式写入 |
| `outbox_events` | `event_key, topic, aggregate_type, aggregate_id, owner_account_id, payload JSON, available_at, published_at NULL, attempts` | `UNIQUE(event_key)`；业务事实提交与异步发布一致 |
| `system_settings` / `settings_versions` | 配置键、作用域、版本、值、发布人、发布时间 | 禁录窗口、接口频率、开关和字典配置可版本化；具体后台字段待核对 |
| `security_events` / `traffic_metrics` | 脱敏请求标识、账号范围、事件类别、接口、时间桶、计数/时延 | 监控数据有保留期限；不记录认证令牌和完整敏感原文 |

授权字段来自 [后台与财务补充](./admin-finance-analysis.md) 的客户端请求；表名、会话存储和索引仍是重建设计。当前“系统配置”只呈现自动清理已停用；预留配置版本表不意味着开启自动删除。资源监控中的浏览器告警阈值也不应误作服务端告警配置。

## 10. 必须实现的事务与数据不变量

1. **录单幂等**：按账号+请求键插入唯一回执；相同键不同 payload 返回冲突，相同键相同 payload 返回已有结果。解析任务、订单、子项、汇总事件在一次提交中关联，不依赖浏览器不重复点击。
2. **期次一致性**：接单时校验彩种、期号、账号开盘时间和系统禁录状态；排队期间换期需保留原期语义或明确退回，不静默归入新期。
3. **结算可重放**：确定开奖号码版本、生肖版本、赔率/返水/占成快照和规则版本，整批结果可重建；同结算批次不重复支付，修正用新的版本与冲正。
4. **配置乐观锁**：编辑提交 `version` 或与原契约兼容的 `expectedUpdatedAt`；冲突提示重新加载，不能静默覆盖其他操作。
5. **组织隔离**：直属业务员操作、下级充值、返利分配及后台查看范围由后端验证；单测需覆盖猜测其他账号 ID 的情况。
6. **金额守恒**：订单头合计等于有效子项合计；导出、页面、结算采用同一有效数据口径；每个账本事务平衡且钱包余额与累计流水一致。
7. **异步恢复**：工作进程崩溃后 lease 到期可重取；外部调用必须可幂等或经 outbox 协调；超过重试限制转人工可见失败，不能无限重复。
8. **事件隔离**：SSE/推送按账户权限和事件游标发出；客户端断线后补读变化，禁止将全站事件推送后仅前端隐藏。
9. **删除一致性**：单项/整单/批量删除检查状态、引用、已结算影响并一次性更新汇总；超时后查最终状态，不盲目重试。

## 11. 建库前仍须锁定的规则

| 待定项 | 对数据设计/验收的影响 | 决定证据 |
|---|---|---|
| 每种玩法中奖、返水、占成和舍入 | 结算引擎与快照字段、结果口径 | 覆盖 29 子玩法及 A/B 分支的输入/开奖结果/期望账单 |
| 预计输赢公式 | 风险看板与最大亏损方案输入 | 非空单据及已知可核算结果 |
| 原文与图片语法 | parser/OCR 实现和规则版本 | 成功、失败、混合地区、拖头、图片样例及预期输出 |
| 账户角色/范围 | 组织约束与后台接口 | 各角色可用账号或完整接口权限契约 |
| 开奖来源与香港日历 | 期次导入、定时任务和更正机制 | 指定数据源、接口和历史样例 |
| 套餐扣款/返佣/升级/退款 | 钱包事务、精度和账本类型 | 完整业务规则及可回放结算样例 |
| Windows/Android 采集与配对 | 设备、绑定、消息幂等键和事件协议 | 客户端包/桥接定义/受控配对流程 |

这些缺口不意味着从最终目标删除对应功能。实现前应将已证实行为、采用的设计选择和仍待补证的部分逐项确认，最终验收时分别检查，不能用数据库设计完成替代网站功能完成。

## 12. 原文核对模块实际落地（2026-11-24）

`006_order_reviews.sql` 新增3张已迁移验证的目标表：`order_revisions` 按来源范围保存before/after和trace，`order_text_reviews` 按UTF-16半开范围保存附言，`order_review_receipts` 以owner+target+request唯一保证重试。复合外键禁止跨owner引用，范围不得为空。运行API仍通过app_state事务写入对应状态桶；规范化表尚未接入repository。006交付时34张规范化目标表、总36张；详细字段以迁移文件为准，见 [核对实现与验证](./quick-trace-implementation.md)。

## 13. 订单操作模块实际落地（2026-11-24）

`007_order_actions.sql` 新增 `order_actions` 和 `order_action_receipts`，保存删除/插入前后快照及owner+operation+request唯一回执；复合外键拒绝跨账号审计引用。规范化目标表累计36张，连同app_state/schema_migrations共38张，14项MySQL验证通过。运行服务仍在app_state事务写入订单、orderActions、orderActionReceipts，未接入规范化repository。

运行状态保留DELETED订单和removedItems，子项身份独立于金额与显示序号。最终子项删除后totalAmount=0，而002规范化orders的CHECK要求total_amount>0；迁移到规范化订单表前必须新增版本调整该约束，或明确定义删除订单保留原始正金额/有效金额独立投影的模型。当前实现不能直接视为关系型订单落库已完成。已结算订单修改/删除和结算冲正仍未接入，详见 [订单操作模块](./order-actions-implementation.md)。


## 14. 导出额度模块实际落地（2026-11-24）

`008_order_exports.sql` 新增 `order_exports`（请求与范围快照）、`order_export_usage`（owner+彩种+期号+订单唯一计数）和 `order_export_receipts`（请求幂等回执）。复合外键校验账号归属，期号/彩种CHECK及唯一约束已验证。累计39张规范化目标表，含app_state/schema_migrations共41张；14项MySQL验证通过，API仍使用app_state事务。

本地TABLE/IMAGE共用额度，重复订单不重计、删除不返还、新期独立计数；源站服务端政策未实测。登记、全范围额度校验及回执在同一事务中完成，混合彩种任一超额时整体回滚。详情见 [导出实现](./order-export-implementation.md)，不能把规范化DDL迁移成功视为repository已接入。


## 15. 公告模块实际落地（2026-11-24）

009新增公告正文/生命周期、定向接收人、阅读、图片、写回执五张表；010新增定向接收人名称快照与最小审计两张表，已应用迁移不回改。公告删除通过外键级联清除接收/阅读/图片/快照；应用事务删除旧正文回执，保留不含正文的删除回执及审计标识。时间、状态、图片位置/大小、跨连接事务20项验证通过；公告模块交付时累计46张规范化目标表、总48张，后续011/012后50张目标表、总52张；013–015账务镜像后为56张目标表、总58张。公告运行时仍使用app_state，账务例外见 [本地账务演示](./billing-demo-implementation.md)。详见 [公告交付](./announcement-implementation.md)。

## 16. 账号与邀请目标表（011）

`011_account_invitations.sql` 向既有 `accounts` 增加父级/层级/状态版本等组织字段，新增 `account_profiles`（公开身份、套餐状态、过期时间、角色/权限、返利比例、备注和乐观锁版本）与 `invite_account_drafts`（账号预留、消费关联、请求摘要和密码证明）。唯一约束防止重复保留登录名；外键保证草稿 owner/新账号存在；CHECK 约束阻止半消费草稿和自邀请。迁移约束和跨连接行为20项 MySQL 验证通过。当前运行时仍写 `app_state`，MySQL 表属于后续 Repository 接入的规范化目标。

## 17. 账务运行镜像（013–015）

`013_normalized_billing_runtime.sql` 增加字符串运行账号到 `accounts` 的映射、账务回执和返利累计；`014_normalized_wallet_events.sql` 增加钱包事件投影；`015_billing_projection_state.sql` 记录一次性首启回填标记。`MySqlStore` 在迁移完成后首次锁定 `app_state` 并回填已有钱包/流水，之后 `BillingService` 在同一个数据库事务内写入 JSON 状态与规范化钱包、双边账务交易、订阅和返利；规范化读取用于 MySQL 模式的余额、分页流水、详情和 SSE revision。独立 MySQL 8.0.43 验证库通过20项，包含失败回滚和跨连接幂等。支付 provider、退款、提现、冲正仍未实现。


## 18. 数据中心读取投影（2026-11-24）

`DataCenterService` 通过 `AccountStore` 读取当前账号的orders/salespersons及期次目录，沿用 `OrderLedger` 的归属与软删除过滤；遍历有效子项，按彩种、当前期、业务员、子玩法及规范化selection聚合。金额以分累加，赔率按原单配置和子项金额加权，来源直接返回稳定itemId/orderId，不再创建第二套订单账。组合selection按相同规则规范排序，避免生肖/号码顺序不同拆成两个汇总。

新增接口是运行状态的只读投影，无新表/迁移；JSON及MySQL app_state存储抽象沿用既有实现，本轮专项验证使用JSON和真实HTTP，没有新增MySQL专项验证。viewRevision绑定期次、筛选和完整订单内容，同数量修改也会改变版本；来源分页要求与当前视图匹配。

## 19. 开奖历史与偏好运行实现（2026-11-24）

`IssueReadService` 从共享 `issueCatalog.markets` 读取历史，在 AccountStore 的业务分区内按账号有效订单子项聚合betCount，orderCount另计订单头；轻状态读取跳过聚合并返回0。源站计数归属未知，响应显式标记本地统计口径。历史winningNumbers元数据优先，缺失时的年份生肖推导仅为兼容显示。

个人偏好存于账号分区 `issueSettings.macau`，支持HH:mm:ss；`issueSettings.revision` 用于并发写校验，相同时间不加版本。香港继承澳门偏好，不另写香港。历史开盘时间取目录openAt，缺失时标记LOCAL_DEFAULT并采用业务日17:30:00；保存个人偏好不修改历史或状态。目录导入验证真实日期、严格时间/时区、六正码一特码及可选元数据一致性。

当时没有新增迁移；2026-11-26新增 `021_normalized_issue_catalog.sql`，将市场目录当前期/可见成员顺序、源站开奖结果元数据写入专用表，并将个人开盘时间继续投影到既有 `account_issue_settings`；与 `app_state` 同事务更新，MySqlStore从SQL读回规范化目录和结果并转换为兼容DTO。JSON模式不变。随后迁移022增加本地补货操作日志的MySQL父表与号码行表。最新独立验证为24项规范化业务断言，22项迁移重跑全部SKIP、77张表；真实Webman HTTP + MySQL开奖/补货链路25项断言通过，含补货故障整事务回滚。详见[规范化运行契约](./normalized-business-runtime-contract.md)、[本地补货实现](./data-center-replenishment-implementation.md)与[HTTP验证日志](./verification/issues-http-mysql.txt)。

`amountBasis=RECORDED` 明示原始录单口径。grossAmount/netAmount/shareAmount/profitLoss/projectedProfitLoss/replenishmentAmount等未知值保持null，不能借用raw amount或0。当前read-model不具备源站display-window/aggregateScope和已结算更正语义；正式接入时须先明确占成、补货、结算账本，再用账本投影替换，避免靠前端数值反推数据库规则。

## 24. 本地补货操作记录（022）

`022_normalized_replenishment_log.sql` 为明确确认的本地特码补货试算新增 `tema_replenishments` 与 `tema_replenishment_items` 两张关系表。父记录按账户、彩种/期次与客户端请求ID唯一；号码金额按明细行保存；`request_payload_hash` 与 `response_payload` 保留原提交的幂等回执。执行端只接收 `AVERAGE` / `NUMBERS`，在 AccountStore 根事务中重新校验当前期、套餐特性、业务员范围、快照revision与已录特码金额，重算支持的平均/选号方案，再将 operation log/receipt、父子SQL记录和 `app_state` 同事务提交。不得写钱包、订单投注、开奖结果或结算金额。

MySQL 模式只有022两表齐全才开放本地记录按钮；JSON开发模式沿用原子状态文件。规范化日志在读取时覆盖兼容状态，并反映到号码/汇总页已记录的补货金额。最大亏损因未核实的预计输赢仍拒绝计算，汇总 `netAmount`、占成、赢家/风险和结算保持未知。专用HTTP回归注入SQL明细行故障，确认父记录/子行/回执/app_state一同回滚；另一独立MySQL库最新有22项迁移、77张表、规范化业务24项，来源/目录/开奖/偏好及补货真实HTTP断言25项。测试仅用临时 *_validation 服务，执行后正常关闭；详见[本地补货实现与验证](./data-center-replenishment-implementation.md)。这不是源站交易/资金账本的行为证明。

## 20. 共享侧栏与微信入口（2026-11-24）

共享侧栏继续使用账号业务分区内的salespersons及既有软删除接口，不新增关系表或迁移；历史订单及配置快照保持独立。浏览器仅按账号保存选中业务员ID，列表不持久化到浏览器。源站业务员删除涉及的登录身份停用在本地尚无映射，不得将业务资料owner账号当作待停用身份。

微信工作台入口仅调整前端路由与桥调用，配对数据结构不变。源站多账号槽请求协议尚未接入本地单Cookie会话，不能将桥提供的accountSlot视为已验证的数据库租户隔离。此次无新MySQL专项验证；完整行为与回放见 [侧栏交付](./sidebar-implementation.md) 和 [微信入口契约](./wechat-workspace-contract.md)。

## 21. 订阅管理读取投影（2026-11-24）

GET `/api/account/payments` 从当前账号的app_state.subscriptions生成只读充值订单列表，以同owner、同referenceId的唯一walletLedger.SUBSCRIPTION_PURCHASE及金额/时间核对完成状态。不把余额入账、上下级转账、返利或后台手工账本payments桶纳入。记录带simulated/origin，缺少匹配事件或金额时返回UNKNOWN/null。该读取没有新增表/迁移，不代表正式支付订单Repository或退款流程已接入。

membership新增remainingDays、本地澳门导出别名及exportScope；账号分区、港澳独立exportPeriods和既有额度计数不变。旧membership.payments保留钱包流水兼容语义，新订阅UI另取独立充值接口。JSON服务24项、真实HTTP账号隔离及导出回归已通过，本轮无新MySQL专项；账务写入镜像仍由既有实现负责。详见 [账户中心交付](./account-center-implementation.md)。

## 22. 年度生肖配置运行实现（2026-11-25）

本模块使用现有JSON/MySQL `app_state`，没有新增表或迁移。根状态 `zodiacConfigs[year]` 保存 `{yearZodiac,revision,updatedAt}`，年份1900–2199；不存在时按年度默认读取，明确 `persisted=false,revision=0`。首次保存revision=1，此后实际变化递增；相同已保存值不增版本。`AdminZodiacService` 在根事务中同时写配置与 `adminAudit` 的 `ZODIAC_CONFIG_UPDATED`，可选 `expectedRevision` 在锁内校验，冲突409。

`AccountStore` 只读投影全局年度配置，不把该键加入业务可写字段。新订单 `configSnapshot.zodiacConfig` 保存 `{year,yearZodiac,revision}`，供历史赔率/映射读取；旧单缺快照时沿用旧年度默认。快捷任务 `zodiacVersions` 保存两彩种当前期映射，执行前核对；旧无版本任务在已有保存映射时拒绝。previewCheck/traceCheck与数据中心viewRevision均包含配置，避免过期预览入单或旧来源混入新映射。

开奖结果通过 `ZodiacConfig::winningNumbers` 读取投影：已结算优先保留导入元数据，未结算在有保存配置时生成有效生肖；不追溯改写issueCatalog或历史订单，也不新增结算账本。跨年五行未证实，返回不可用类别而非复用2026表。

52项服务断言、10项独立MySQL检查已通过，包含两连接、真实SQL拒绝触发器导致的配置/审计整笔回滚、新进程读取并解析。MySQL测试库使用001–018迁移，触发器已清理，临时服务已正常关闭。完整复现与约束见 [年度生肖交付](./admin-zodiac-implementation.md)。


## 23. 后台邀请代理运行实现（2026-11-25）

`AdminInviteService` 使用根事务写账号、TRIAL不可变权益快照/绑定、邀请操作与幂等回执，无新DDL。超管内部归属 `invite_owner_<admin-id hash>` 禁用且不可登录；普通管理员使用关联业务根。`adminInviteOperations[]` 保存事件id、actorId、ownerId、targetId、当时管理员/目标名称账号、动作、时间、摘要和IP；删除不移除历史。`adminInviteReceipts[sha256(actorId|key)]` 保存bcrypt包装请求摘要、成功DTO和时间，无明文密码。

MySQL复用001–018，`mirrorFreeInvitation()` 在同一事务写 `accounts/runtime_account_links/account_profiles` 与 `membership_plan_snapshots/membership_bindings`；source_type为INVITE_REGISTRATION，source_id指向邀请事件。免费创建不写购买、钱包或ledger。软删除同步账号状态与版本，撤销业务会话，保留会员快照和业务历史；备注仅更新资料revision及通用审计。操作/回执仍在app_state JSON，未迁至独立关系表。

## 23. 订单与业务员规范化运行镜像（020）

`020_normalized_business_runtime.sql` 新增 `runtime_salesperson_links`、`runtime_order_links` 和 `business_projection_state`，并允许日期/开盘时间/提交时间/开奖发布时间未知时保持 `NULL`；全新库目前有72张迁移表声明（含 `app_state`）及 `schema_migrations`。MySQL模式下只有 `013–015` 账号映射与 `020` 三张桥接表全部可用时才启用投影；首次启动锁住 `app_state` 回填，后续业务身份、业务员、订单、期次/开奖目录发生变化时，同一InnoDB事务内同时更新兼容状态和 `salespersons/issues/draw_results/orders/order_items`。

投影保留原 `app_state` 作为运行时兼容结构，当前读取Repository尚未切换到规范化订单表；不宣称完成全量关系型迁移。号码、玩法、账号归属或金额不合法时整笔事务回滚。未核实的结算字段继续为 `NULL`，目录外历史期次使用 `UNKNOWN` 状态和空日期；删除明细保留为状态墓碑。13项独立MySQL断言通过，涵盖全部29个服务端玩法码、跨账号隔离、真实SQL回滚、未知数据保留和重启幂等；部署/验证见 [运行契约](./normalized-business-runtime-contract.md)。

配额计算当前直属且未删除的TRIAL账号，过期仍占位，转正/删除释放；根事务防止并发超额。现有资金余额、有下级及正式账号拒绝删除。22项真实MySQL验证证明创建/删除故障的整笔回滚、跨连接幂等及新进程登录；内部父节点正式返佣的归集尚未贯通，见[模块交付](./admin-invites-implementation.md)。

## 24. 本地每日快捷任务活动统计（无新表/迁移）

当前快捷任务运行仍以 JSON/MySQL 的 `app_state.quickTasks` 与 `app_state.accountBusiness[ownerId].quickTasks` 为兼容写模型；当前 `quick_tasks` 迁移表是未被任务 API 用作权威读写的目标结构。任务执行记录在实际调用 `QuickParser::parse` 前后用单调时钟测得的 `parseDurationSamplesMs[]` 附加到对应任务状态。新样本只表达解析函数执行耗时，不包含排队/OCR或源平台处理；历史任务无该字段时按没有样本处理。

`GET /api/admin/order-statistics/local-task-activity` 从此持久状态统计当地任务创建日与当前任务状态，不在来源日志缺失时补数据。地区归属要求快捷任务关联到仍保留、同 owner、同 taskId 的订单，并且仅存在一个有效彩种；未归类/混合市场只出现在 ALL。该报表由 `AdminDailyTaskActivity` 生成，不访问或改变账本，没有新SQL表，也不增加业务事务外写。若后续改为规范化的 `quick_tasks` Repository，必须把耗时样本作为可验证持久列/事件迁移后才能继续支持报告。

## 2026-11-26 普通试用权益绑定读取

无需新表。普通 InvitationService.register 复用016–018的 membership_plan_snapshots/membership_bindings 和 runtime_account_links，以草稿ID为INVITE_REGISTRATION来源。与身份/草稿消费同事务写入；免费注册不生成membership_purchases或金融流水。OrderViewPolicy读取AccountStore携带的有效权益，rankingLimit来源为原不可变快照；订阅接口显示配置上限，列表执行有效上限，导出计额仍独立。历史无绑定账号不自动填充源站额度。隔离MySQL13项验证及22迁移重跑/77表证据见[交付](./order-view-limit-implementation.md)。

## 2026-11-26 图片OCR持久状态

无新迁移。既有账号分区quickImageCases新增requestHash、sourceIssueNumber、ocrRawText、ocrEngine/ocrLanguage、ocrPhase、leaseToken/leaseUntil、ocrAttempt、repairReceipts、taskId/orderIds及manuallyCorrected；quickImageCaseReceipts继续按owner/sourceKey摘要引用案例。MySQL通过app_state根事务持久化这些字段，未新增独立图片关系表；原图保存在DFH_IMAGE_CASE_STORAGE，需随数据库备份。确定QuickTask ID关联原解析队列与规范化orders/order_items，崩溃后先回读任务成功回执再补案例关联。修复请求摘要在同一案例事务提交，SQL故障时不产生任务/订单。13项隔离MySQL验证见[图片OCR交付](./image-ocr-implementation.md)。

## 27. 图片核对与只读修复建议（2026-11-26）

无新迁移。空body修复只读实际状态，不写案例/任务/回执；非空人工确认在案例保存可选repairTraceCheck，worker把sourceTraceCheck交给QuickTaskService在同一事务复核后才创建任务。原sourceIssueNumber不再随重试刷新。关联单据从现有orders/order_items及案例orderIds生成读投影，订单列表imageCaseId为只读派生字段。MySQL专项已扩大到16项，含实际SQL状态字节不变、独立连接关联读取及故障回滚。详见[图片核对交付](./image-review-implementation.md)。

## 28. 数据管理资源快照（2026-11-26，无新DDL）

复用019 SecurityStore的security_records/security_control；JSON为独立.security sidecar，不在app_state持久化。resource_current/resource_status按worker UUID存当前样本/错误，resource_minutes按UTC分钟时间戳.UUID保存首样本及最多20项接口线索。当前、状态和历史在同一监控事务提交，24小时留存，查询最多4320点且显式truncated；旧实例当前值/状态1小时清理。GET不初始化业务状态，不触发新采样。MySQL22项真实隔离验证覆盖独立连接、INSERT/UPDATE故障整笔回滚、21个活动连接截断及监控/业务表不变；没有保存SQL正文。详见[资源监控交付](./admin-resources-implementation.md)。

## 29. 开奖来源配置与测试记录（2026-11-26，无新DDL）

兼容app_state.lotterySources按MACAU/HONGKONG分区，sources按source UUID保存name/endpoint/format/priority/enabled/revision/ordinal与时间；logs最多30条CONFIG/TEST规范化快照，receipts最多200个requestId/请求摘要/原结果。配置、回执及adminAudit在同一根事务提交；网络请求在锁外读取，提交时再次核对身份及版本。测试不写issues/draw_results/orders或金融表；MySQL24项验证了整笔SQL失败回滚、独立连接及新进程重建。尚无周期采集表/worker或正式开奖应用事务，详见[交付](./admin-lottery-sources-implementation.md)。

## 30. 手动期次维护与账号时间投影（2026-11-26，无新DDL）

app_state.lotteryManagement按市场保存autoMode=false、openTime/drawTime、全局revision和managedIssues；每期记录revision/accountOpening/previousCurrent。lotteryManagementReceipts按管理员+requestId摘要保存最近300个请求/结果。issueCatalog仍保存原始目录和已安排指针，API按账户个人时间与当前时钟投影有效当前/OPEN/CLOSED；未管理导入期次不自动改状态。规范化issues/draw_results/021目录在同根事务同步，清球时issues.result_version明确归0，旧draw_results版本保留。

后续自动同步增量见下方31节，autoMode不再固定false。

兼容issueSettings.personalOpeningConfigured区分明确个人偏好与关系表默认投影，避免新账号SQL读回后错误地把17:30当成已保存值。具体调度状态不是独立SQL计时任务，恢复时必须保留app_state管理元数据、规范化表及兼容代码。业务投影签名版本升至6，记录管理结果来源；手动新结果使用LOCAL_ADMIN_MANUAL，未修改旧导入结果来源。29项MySQL隔离验证覆盖四处实际SQL故障全表回滚、清球/新进程、账户继承与保存响应；详见[手动开奖交付](./admin-lottery-manual-implementation.md)。

## 31. 自动采集租约与目录应用（2026-11-26，无新DDL）

app_state.lotterySyncHeartbeatAt保存系统采集心跳；lotterySync按MACAU/HONGKONG保存leaseToken/leaseExpiresAt、lastAttemptAt/lastSuccessAt/nextAttemptAt、state/message。根行锁内取得120秒租约，网络锁外执行，提交时验证租约与配置摘要。lotterySources[market].active保存采用sourceId/sourceName/revision/adoptedAt、drawnIssueNumber/nextIssueNumber和snapshotHash；logs沿用最多30条并新增SYNC用途。lotteryManagement.autoMode实际保存布尔模式，managedIssues.resultSource记录新结果真实来源。

七球、目录指针、时间窗政策、active和日志与规范化issues/draw_results/runtime_issue_catalog_*在同根事务应用。重复快照不新增结果版本或期次；已结算/冲突/陈旧结果拒绝，所有订单和资金不改。SQL故障覆盖结果、目录和最终状态三阶段，22项隔离MySQL通过。尚无结算表/任务实现，本模块不把CLOSED当SETTLED。部署开关默认false；完整说明见[自动采集交付](./admin-lottery-sync-implementation.md)。
