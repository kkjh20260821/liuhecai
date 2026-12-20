# 后台会员管理：实现契约

## 本轮实施及证据边界

现行三个核心资源已 HTTP 200/SHA-256 复核，见 `evidence/admin-members-served-assets.json`。主代理在localhost隔离重放发布前端并阻断外联，产生 `admin-members-offline-*`，合成数据仅帮助核对排版，不证明源服务授权或写行为。源后台有效身份已请求，尚未获得；原业务账号曾被拒绝。下文保留独立静态审计的原范围说明。

本轮先实施真实会员目录、13列表/分类/搜索、层级与详情、改名/启停/强制下线/定向解锁/改密、单人与全部延期。数据来自 identity/accounts，不能把 members 财务样本当作登录身份。`GET /api/admin/members`采用源形状裸数组及keyword；原分页财务读迁入 `/api/admin/finance-members`，只读财务接口继续使用其已存在账本，不按同邮箱自动绑定两种身份。旧钱包/资金记录和回执不改写。

管理员全范围由SUPER_ADMIN控制；普通ADMIN必须同时有ADMIN_MEMBERS和显式managedAccountIds，本地未配置范围不默认为全部。只读授权和业务会话不得调用写操作。该范围模型为本地明确规则，仍待源后台样例验证。

生命周期改动同事务写账号版本、回执和脱敏审计，改密/启停/强制下线使原会话与记忆会话失效；后台操作均保留幂等键和并发revision。解锁只清目标账号可定位的登录失败桶，不清共享入口/IP桶；升级前无账号索引的旧限流桶按原TTL自然到期。MySQL有现行账务投影时，同事务同步账号投影。

延期按界面声明的本地规则：1–3650整数天，未来有效期从原期限开始，已过期从当前时刻开始，每天24小时。对无期限的本地演示账号不凭空创建收费期限；跳过并返回计数及原因。全部操作的范围不受前端搜索/分类限制，冻结本次目标集合，重试同requestId不重复延长。源端期限算法仍无实测。

本轮不以未验证资金规则实现套餐扣款，不用现有导出额度冒充临时可查看额度。这两个功能及实际账号钱包/返佣动作仍保留后续实现范围；列表可读取已有真实值，未知统计不填假零。交付必须明确这些剩余项。

2026-11-25。本次只解析已有 `AdminDashboardView-DsqiYWN1.js`、`index-DjsMS4mC.js` 与相关 CSS，未联网、未打开浏览器、未执行发布代码、未修改应用。复用 [后台分析](./admin-finance-analysis.md) 和 [原静态证据](./evidence/admin-contracts-static.json)。

证据为 [admin-members-static-audit.json](./evidence/admin-members-static-audit.json)：M01–M37 是主组件片段，A01–A25 是请求包装器/工具函数，R01–R04 是路由/守卫，C001–C110 是精确 CSS 规则。全部偏移从 0 开始，按 JavaScript UTF-16 code unit 计数，右端不包含。它们是自定义 Babel AST/PostCSS 摘录，不是新的 REA Evidence，也不证明服务器行为。

## 1. 已确认范围和明确缺口

| 问题 | 静态结论 | 证据 |
|---|---|---|
| 页面和路由 | `members` 是 AdminDashboard 内部标签，不是新增 URL；初始标签 `overview` | M01、M03、M22、R01 |
| 列表响应 | `data` 是裸会员数组；直接赋值到 `ne`，随后 `filter/map/find/slice`；不是 `{items,total}` | M04、M05、M20、M24、A04 |
| 列表分页 | 当前 members 分支没有分页、page/pageSize、加载更多或服务端分类参数；会员搜索只传 keyword、时间戳和可选账本授权 ID | M24、M35、A04 |
| 详情 | 管理按钮直接设置选中的会员对象；层级入口从已有会员数组按 userId 查找，没有详情 GET | M19、M24–M26 |
| 账号动作 | 改名、启用/停用、强制下线、解除锁定、重置密码、套餐调整、单人/全部延期、临时查看额度、钱包上下分 | M07–M16、M24、M26–M32 |
| 层级操作 | 展开/收起、查看会员和修改返佣比例；没有在此分支编辑上下级归属的表单 | M04、M19、M20、M25 |
| 所属管理员 | members 分支未发现“所属管理员”字段或变更操作；`parentAccount` 是上级会员显示，不能直接等同所属管理员 | M25、M26、M35 |
| 旧审计事件 | `MEMBER_PARENT_CHANGED` 出现在主组件审计枚举和文案映射；members 渲染分支没有该入口，索引包装器也未发现相应 `/parent` 写请求 | M35–M37、JSON boundedSearches |
| 后端验证 | 管理范围、幂等、会话撤销、账户锁定、钱包事务、期限计算及权益到期均未获得后台执行证据 | 本次静态范围 |

不把“没有分页”扩大为后端无结果上限；当前静态证据只说明客户端消费完整数组，没有展示或传递分页参数。

## 2. 初始化、权限和只读条件

角色与权限来自 `GET /api/admin/auth/me`。普通管理路由的守卫要求 `roles` 含 `SUPER_ADMIN` 或 `ADMIN`，失败转管理员登录页。主组件再读一次 auth/me；菜单按 `SUPER_ADMIN || permissions.includes('ADMIN_MEMBERS')` 显示会员管理。后端是否同样实施数据范围和写权限，需要独立验证。（R01、R04、M03、M05）

三个模式变量：`s=accountingMode`、`c=accountingGuestMode`、`b=c || (s && activeGrant!==null)`。财务管理员路由设置 s=true；授权码访客路由同时设置 s=true、c=true。（M01、R02、R03）

| UI 或请求 | 精确客户端条件 |
|---|---|
| 会员菜单 | 普通管理员按 ADMIN_MEMBERS / SUPER_ADMIN；授权码访客还须 scopes 含 MEMBERS；切换授权账本也按该 scope |
| 会员页标题 | b=true：“会员资料查询”，说明“当前为临时查账只读模式，不提供任何修改操作”；其他：“会员资料与账号管控” |
| 模式切换、全部延期、会员姓名编辑、已录/已导列、管理会员列 | `!s`；全部延期另要求 `nt==='list'` |
| 财务模式分类 | s=true 时只保留全部会员、付费会员、试用中 |
| 返佣修改 | 有关系记录且 `!s`；s=true 显示两位百分比文本 |
| 抽屉写操作 | `!b`；b=true 显示只读说明。单人延期另要求 `!s` |
| 钱包下分 | 抽屉按钮在余额 <=0 时禁用 |
| 强制下线 | activeSessions===0 时禁用 |
| 解锁区域 | `!b && lockedUntil > 当前时间` |
| 恢复套餐额度按钮 | temporaryRankingLimit 为真值 |

财务自账的 b 可以为 false，但 s 条件仍隐藏此分支的管理入口；不能把 b=false 单独解读为页面一定有可点击的管理按钮。上述只是客户端呈现条件，不是后端授权规格。（M22–M32）

初始化 `kn` 在 SUPER_ADMIN、非财务、非访客模式下依次执行：先 auth/me，再并行 dashboard、members、relations、payments、audit-logs、plans。`An` 随后读取最近上分和最近下分两组 payments，各 pageSize=10，再显示前 7 条。当前标签进入 members 时再次刷新会员；每 10 秒调用刷新，正在总加载/会员搜索或当前标签不是 members 时跳过；visibilitychange 到可见时也刷新。定时器本身没有 document.hidden 检查。（M05、M21、M33）

列表响应使用递增请求序号避免旧读取覆盖新读取；刷新后按 userId 替换已打开的详情和临时额度对象，找不到则置 null。搜索只刷新 members，关系数组和返佣编辑值由整页刷新重新读取。切换账本清空列表、详情、姓名和钱包弹层并递增读取序号；不能据此声称所有写请求都有账号切换防护。（M05、M06、M17）

## 3. 列表、搜索、层级与详情

### 列表与筛选

普通管理页 13 列：**会员、已录、已导、当前套餐、会员状态、账号状态、在线、返佣比例、累计充值、钱包余额、注册时间、到期时间、操作**。财务模式隐藏已录、已导、操作，剩 10 列。会员单元格含账号、可编辑姓名及 remark（空时“无备注”）。（M24）

- 分类：all 全部、paid `membershipStatus==='PAID'`、trial `TRIAL`、online `online`、expired `EXPIRED`、disabled `accountStatus==='DISABLED'`、locked `lockedUntil` 在当前时间之后。分类按钮数量从当前已取回 ne 数组按分类单独统计。
- 搜索点击或 Enter 后 trim 输入赋给已提交关键字 te，并读取服务端 members；本地仍对 account、displayName、parentAccount、remark 做不区分大小写的包含匹配，再叠加分类。输入清空且已有已提交关键字时同步触发重新读取。输入尚未提交时不会改变 te。
- 没有前端列排序。API 行序保持，列表 relation 由 userId 与关系数组 join。
- 正在搜索显示“正在加载会员…”；无匹配显示“没有找到符合条件的会员”。后台每 10 秒刷新失败静默，显式搜索失败走错误通知。
- 已录/已导为 null 显示“—”；periodUsageComplete=false 时显示“≥数量”。已录 tooltip 声明本期原单删除不扣减；已导声明图片与表格合并去重。这是显示语义，计数真实性需后端证据。
- 状态文案：TRIAL 试用中、PAID 已付费、EXPIRED 已过期、ENABLED 正常、DISABLED 已停用。账号状态列优先显示“登录锁定”；在线列同时显示 activeSessions 个有效会话。
- 金额使用 zh-CN/CNY currency；时间使用 zh-CN 年月日时分、24 小时制，没有显式 timeZone，依赖浏览器本地时区。无时间显示“-”。

证据：M04–M06、M18、M20、M23、M24。

### 层级图

按关系数组的 parentUserId 建子节点映射，从父节点不在数组中的记录开始 DFS；用 userId 去重，再遍历剩余记录兜底。深度由此形成。搜索匹配会员后补齐祖先；输入 H 非空时忽略折叠集合，显示匹配及祖先，否则折叠节点的后代隐藏。切换到层级图把分类改为 all。（M04、M20、M22、M25）

显示全部下级数 re.length、直属代理数 depth===0、当前在线数（从会员数组查在线状态）。各行左内边距 `18 + depth*34` px，L1–L5+ 五组颜色；级别文字到十级有名称，之后为数字级。行包含账号、姓名、套餐、上级、在线、账号状态、返佣比例和“管理会员”。返佣只能回列表修改。全部展开清空折叠集合；全部收起把有下级的 userId 全部加入集合。（M04、M19、M20、M25）

返佣输入的下限是该会员直接下级 rewardRate 的最大值（至少 0），上限来自本关系的 parentRewardRate。保存要求有限数、在区间内且不同于原值；输入 step=0.01，但函数未检查精确小数位数。请求标识用 **inviteId，不是 userId**。成功后刷新整页。（M19、A20）

### 详情抽屉

右侧抽屉展示账号首字头像、账号、planCode、上级会员、账号状态；在线/有效会话/最后登录/最后活跃四项；钱包余额和累计上分；锁定次数/截止时间；登录与会员控制；账号注册/到期/全部下级/累计充值。（M26）

遮罩自身点击或 × 关闭。此源分支没有专门的详情请求，也没有在本段实现 Escape/焦点约束；复刻时新增焦点或竞态保护应标注为本地实现改善，不冒充源观察。

## 4. 写操作、请求和确认文案

所有 A01 管理包装器携带 credentials=include、cache=no-store、Content-Type=application/json。成功包要求 **`code === "0"`**，返回 data；数值 0 不符合该发布资源判断。401（非登录请求）触发管理登录页跳转。下表为构造出的请求，不是已成功执行记录。

| 操作 | 请求与 body | 客户端交互、校验与结果 |
|---|---|---|
| 改名 | `PUT /api/admin/members/{userId}/display-name` `{displayName}` | trim 后必填、<=64 字符；“修改会员姓名”，按钮“确认修改”；说明不改变登录邮箱/关系/已有数据。成功“会员姓名已更新”并整页刷新。M16/M32/A19 |
| 状态 | `PUT /api/admin/members/{userId}/status` `{status,reason}` | ENABLED 切 DISABLED，其他值切 ENABLED；prompt“请输入停用/启用 {account} 的原因”，trim 非空后 confirm“确认停用/启用该会员？”。成功“会员状态已更新”并整页刷新。M07/A09 |
| 强制下线 | `POST /api/admin/members/{userId}/force-logout` 无 body | confirm“确认强制下线 {account} 的全部设备？”；成功“会员已强制下线”并整页刷新。M07/A10 |
| 解锁 | `POST /api/admin/members/{userId}/unlock` 无 body | confirm“确认解除 {account} 的登录锁定？”；成功“登录锁定已解除”并整页刷新。M07/A11 |
| 重置密码 | `PUT /api/admin/members/{userId}/password` `{newPassword}` | 独立两次 password 输入，`.length` 为 6–72 **UTF-16 code unit**、两次一致；按钮“确认重置”。此处不同于管理员自改密码的 UTF-8 字节限制。成功“会员密码已重置，全部设备已下线”，清空关闭并整页刷新。M08/M27/A12 |
| 套餐调整 | `PUT /api/admin/members/{userId}/membership` `{planCode,reason}` | 排除 TRIAL，可选 active 套餐或当前套餐；试用会员初始未选择。理由选填/maxlength=200。预览 walletBalance−price，余额不足禁用；按钮“确认扣款并调整”。成功“套餐已更新，套餐费用已从会员钱包扣除”，关闭刷新。M09/M10/M28/A13 |
| 单人延期 | `POST /api/admin/members/{userId}/extend-expiry` `{days,requestId}` | 整数 1–3650；“延长会员有效期”→“确认延期”。读取 affectedMembers。M11/M12/M29/A15 |
| 全部延期 | `POST /api/admin/members/extend-all-expiry` `{days,requestId}` | “延长全部会员有效期”→“确认全部延期”；说明包含试用、到期、停用会员，**搜索和筛选不限制范围**。M11/M12/M29/A15 |
| 临时查看额度 | `PUT /api/admin/members/{userId}/temporary-ranking-limit` `{rankingLimit}` | 初值 effectiveRankingLimit；整数>0，客户端无最高值；“确认临时调整”。成功“临时额度已调整为 {n} 条，24 小时后自动恢复”。M13/M30/A14 |
| 恢复套餐额度 | `DELETE /api/admin/members/{userId}/temporary-ranking-limit` 无 body | confirm“确认立即恢复为套餐额度 {planRankingLimit} 条？”；成功“已恢复会员套餐额度”。M13/M30/A16 |
| 返佣 | `PUT /api/admin/relations/{inviteId}/reward-rate` `{rewardRate}` | 区间和变更校验；行内“保存”，没有二次确认；成功文案含账号及两位返佣百分比。M19/M24/A20 |
| 钱包上分 | `POST /api/admin/members/{userId}/wallet/recharge` `{amount,remark}` | 有限数>0、<=1,000,000、最多两位小数；备注最多200；“确认上分”。M14/M15/M31/A17 |
| 钱包下分 | `POST /api/admin/members/{userId}/wallet/debit` `{amount,remark}` | 同上且 amount<=当前余额；“确认下分”。成功消费返回 walletBalance，显示操作金额和余额，再整页刷新。M14/M15/M31/A18 |

延期弹层创建 UUID 风格 requestId。失败后同一天数重试保留 ID；若已提交后更改天数，生成新 ID；关闭重开生成新 ID。成功 affectedMembers>0 显示“已为 {n} 位会员延长 {days} 天”，否则“管理范围内暂无会员”，随后 `kn` 刷新；失败留弹层，普通未知异常提示“未能取得延期结果，可重试本次操作”。客户端此设计表达了可重试意图，**不证明服务端实现了幂等**。（M12、A15、A25）

重要原文和待验证边界：

- 套餐表单声称“扣款、套餐权限、31 天有效期、套餐订单及账务流水将在同一事务内完成。”代码只发送 planCode/reason，既没有发送 31，也没有提交价格。事务性、价格来源和期限计算属于后端未知。
- 延期表单声称“未到期从原到期时间起算，已到期从当前时间起算。延期免费，每天按 24 小时计算。”客户端未做期限计算；全部范围文案按 SUPER_ADMIN 区分平台全部/本人管理范围。
- 临时额度声称从保存成功起算 24 小时恢复套餐额度；客户端未启动恢复定时任务，没有 expiry 字段提交。
- 停用、强制下线和改密后的设备退出均是界面说明/成功文案，必须在会话权威状态验证，不能以提示框作为通过证据。
- 所有异步动作均有失败提示，但本段没有给状态、强制下线、解锁增加重复提交锁；密码等主要表单的关闭函数检查 saving 状态。不要把这些函数解释成完整并发或授权保护。

## 5. 视觉结构依据

这里只是发布 CSS，不是实际浏览器测量；最终布局需离线合成重放或有权限的运行页面验证。

| 部位 | CSS 依据 |
|---|---|
| 列表 | table min-width:1350px；日期列 min-width:155px；首列230px、返佣205px、钱包112px；外层横向滚动。C081–C085 |
| 筛选 | flex，间隔9px，按钮高度35px；<=760px 横向滚动、不换行；<=480px padding12px。C001–C005、C092/C093/C095 |
| 层级 | 顶部蓝紫渐变摘要最小980px；节点左彩边、分级淡底色，最终节点 min-height72px。C026、C051 等 |
| 抽屉 | 固定全屏遮罩，z-index30/2px模糊；右侧宽 min(510px,100vw)，背景#f7f9fc，独立纵向滚动。<=760px 内边距缩小。C006/C007/C094 |
| 修改弹窗 | 遮罩 z-index50、3px模糊；弹窗宽 min(430px,100%)、圆角16px、padding24px。<=480px 底部贴边、上圆角，后续规则仍施加 max-height:calc(100dvh - 40px)。C066/C067/C097/C098/C109/C110 |

## 6. 离线合成重放的最低 fixture

本节只用于本机阻断外联后的合成 UI 复现，不能称作源后台运行样本。主组件与路由守卫的接口最低形状如下。请求包装统一返回 `{ "code": "0", "data": VALUE }`，非空金额可以是有限数字；这里使用数字避免未知转换。

| 请求 | VALUE 最低形状 |
|---|---|
| `GET /api/admin/auth/me` | `{id:9001,username:"offline-admin",displayName:"离线合成管理员",roles:["SUPER_ADMIN"],permissions:[]}`；路由守卫和主组件都会调用 |
| `GET /api/admin/dashboard` | 下面 dashboardFixture |
| `GET /api/admin/members?keyword=&_=...` | `[memberFixture]`，**裸数组**；keyword 参数和 `_` 时间戳应允许变化 |
| `GET /api/admin/relations` | `[relationFixture]`，**裸数组** |
| `GET /api/admin/plans` | `[planFixture]`，**裸数组** |
| `GET /api/admin/payments?...` | `{items:[],total:0,page:1,pageSize:50,grossAmount:0,debitAmount:0,netAmount:0}`；也响应 pageSize10 的 RECHARGE/DEBIT 两次请求 |
| `GET /api/admin/audit-logs?...` | `{items:[],total:0,page:1,pageSize:50}`，路径不是 `/audit` |

```js
const dashboardFixture = {
  totalMembers: 1, todayNewMembers: 0, trialMembers: 0, paidMembers: 1,
  expiredMembers: 0, disabledMembers: 0, onlineMembers: 1,
  expiringInSevenDays: 0, todayRecharge: 0, monthRecharge: 0,
  totalRecharge: 1200, totalDebit: 0, netFunding: 1200, payingMembers: 1
}
const memberFixture = {
  userId: 1001, account: 'offline-member@example.test', displayName: '合成会员甲',
  remark: '离线排版样例', parentAccount: null,
  planCode: 'BASIC', planName: '基础版', membershipStatus: 'PAID', accountStatus: 'ENABLED',
  online: true, activeSessions: 2, failedLoginCount: 0, lockedUntil: null,
  walletBalance: 1200, totalRecharge: 1200, totalChildren: 0,
  createdAt: '2026-11-01T04:00:00Z', expiresAt: '2026-12-20T04:00:00Z',
  lastLoginAt: '2026-11-25T01:30:00Z', lastActiveAt: '2026-11-25T02:00:00Z',
  periodRecordedOrders: 123, periodExportedOrders: 45, periodUsageComplete: true,
  planRankingLimit: 100, effectiveRankingLimit: 100,
  temporaryRankingLimit: null, temporaryRankingLimitExpiresAt: null
}
const relationFixture = {
  inviteId: 7001, userId: 1001, parentUserId: 9001,
  account: memberFixture.account, parentAccount: null,
  accountStatus: 'ENABLED', rewardRate: 10, parentRewardRate: 30
}
const planFixture = {planCode: 'BASIC', planName: '基础版', active: true, price: 100}
```

初始 payments 查询：日期为浏览器本地今天及前29天，sortBy=TIME、sortDirection=DESC、page=1/pageSize=50；随后最近资金两次查询去掉日期、pageSize=10、分别 transactionType=RECHARGE/DEBIT。audit-logs 初始也用前29天到今天。不要对时间戳、查询参数顺序或当前日期写死匹配。（M05、M33、M34、A01–A08、R04）

主组件 setup 还调用从 `ManagementHeader-CINVU7Z9.js` 导入的 `bt(true)`，取 unread overview；该被导入函数不在本次限定源文件内，**附加反馈请求仍需主代理补查**。其他入口模块的全局初始化/遥测同样不能由本节保证覆盖。隔离重放应记录未知请求，不把未知 API 全部伪造成成功。此代理不启动重放，不写入合成服务。

## 7. 最优先实施的完整流程与依赖

建议首组为 **带权限的会员列表 → 搜索/分类 → 打开管控抽屉 → 改名/禁止登录/恢复登录/改密 → 重新读取验证**。这组的输入、请求、界面和刷新逻辑最完整，不依赖尚未证实的套餐扣费算法。必须依赖管理员身份/ADMIN_MEMBERS/管理范围校验、用户状态与密码存储、会话撤销，以及审计写入；范围和撤销不能仅写在前端。

第二组为 **单人与全范围延期**：沿用明确的 days/requestId 契约；本地实施时需要请求去重键、输入一致性检查、并发写保护、按管理员范围锁定目标集合、旧/新到期值和影响数量审计。源前端文案可作为本地产品规则，但必须标注该规则尚无源后端执行证据。批量延期必须明确显示不受当前搜索筛选限制。

第三组为 **临时查看额度及恢复 → 套餐调整与钱包上下分 → 返佣层级约束**。依赖既有套餐/权益、钱包账本、成员关系和数据范围模型。金额结果以持久钱包及流水验证，额度以实际后续可查看范围验证；不能只比较弹窗提示。

尚未回答：源后端真实管理员数据范围、成员分类的计算时点、结果数组上限、关系图缺失/环数据处理、会话撤销时效、密码服务端字节上限、批量幂等保存期限、套餐到期算法、钱包并发事务和历史账本完整性。这些缺口不能通过本地合成 UI 重放补成真实行为。
