# 后台套餐管理：静态契约草案

2026-11-25。本轮只解析现有发布资源，不联网、不启动浏览器、不执行目标代码、不修改生产应用。复用已有后台与会员审计的源身份及 AST 工作方式。

证据：[admin-plans-static-audit.json](./evidence/admin-plans-static-audit.json)，含三个源文件 SHA-256、99 个精确片段、四组 import/export 请求别名以及有边界的否定搜索。P01–P26 为组件与父级逻辑，A01–A06 为接口包装器，C001–C067 为全部该组件作用域 CSS。偏移是零起算 UTF-16 code unit，end 不包含。自定义 Babel AST/PostCSS 摘录不冒充新 REA Evidence；本轮没有源后台执行或保存成功样本。

## 1. 页面、权限与初始化

`plans` 是 `AdminDashboardView` 的内部标签，菜单名“套餐管理”，permission=`ADMIN_PLANS`；不是额外 URL。正常管理模式按 `SUPER_ADMIN || permissions.includes('ADMIN_PLANS')` 显示该菜单。财务模式只保留 overview/members/payments 等账务标签，不显示套餐管理。客户端菜单过滤不能代替服务器授权。（P17）

标签分支挂载 `AdminMembershipPlansView`，只传 `super-admin=roles.includes('SUPER_ADMIN')`；没有传入父级套餐数据、没有保存事件监听。子组件 props 只有 superAdmin（Boolean，默认 false），没有 emits、公开 refresh 或共享目录状态。（P01、P18）

子组件本地数组初始为空；onMounted 调用 `GET /api/admin/plans`，期望 data 是**裸数组**，经响应适配 h 映射后 splice 替换全部卡片。初次加载不额外排序，保持 API 顺序。没有分页、搜索、筛选、显式加载态、独立刷新按钮；整页顶部刷新按钮只在 overview/members/payments/audit 出现，plans 不出现。（P04、P10、P26）

父组件初始化还独立请求套餐：管理员拥有 ADMIN_PLANS、ADMIN_MEMBERS 或 ADMIN_PAYMENTS 任一权限，或 SUPER_ADMIN 时读取同一 GET；授权码访客读取 `/api/accounting-access/public/plans`。结果保存在父级 `$e`，供会员调整套餐、层级标签、资金筛选等使用。进入 plans 后子组件再读一次，两个数组不是同一个数据源实例。（P19、A02、A05）

## 2. 页面结构与字段可编辑性

顶部：`MEMBERSHIP LEVELS`、“会员级别与权益”、说明“统一配置邀请注册和续费可选的会员级别、价格与功能权限”，按钮“＋ 新增会员级别”。下方三张摘要卡为套餐总数、已启用、已停用；它们基于**当前本地卡片数组**，因此新增未保存卡和未保存 active 切换也会即时改变计数。（P02、P05、P10）

每张套餐卡包含编号（普通01/02…、试用“试”）、名称、编码、启停开关或“系统固定 · 全权限”标记、四个基础字段、功能选择、可查看条数、同步/未保存状态和保存按钮。

| 字段 | 普通现存套餐 | 新增套餐 | TRIAL 试用套餐 | 提交规则 |
|---|---|---|---|---|
| planCode / code | 输入框只读，不能更换编码 | 可输入 trim；保存路径中转大写 | 只读 | 编码在 URL 路径，不在 JSON body；正则 `^[A-Za-z][A-Za-z0-9_]{1,15}$`，即2–16字符 |
| planName / name | 可改展示名称 | 默认“会员级别 N” | 所有角色只读 | body.planName；只检非空，绑定 trim，无显式最大长度 |
| price | 可改 | 默认0 | 所有角色只读 | body.price；加载时 `Number(price)`；number/min=0，显式校验仅 `<0` |
| durationDays | 可改 | 默认31 | 所有角色只读，说明使用返回值 | body.durationDays；number/min=1，显式校验仅 `<1` |
| active | 可切启用/停用 | 默认true | 不显示开关；系统固定标记 | body.active；只改本地，不即时请求 |
| sortOrder | **无显示或编辑控件** | 默认 `(当前卡数+1)*10` | 无控件 | 读取并原样回传；保存成功后用于本地排序 |
| rankingLimit | 可改 | 默认10 | 只有 SUPER_ADMIN 可改 | body.rankingLimit；number/min=1/step=1；必须 Number.isInteger 且>=1，无前端上限 |
| permissions | 七个已知功能中四项可选、三项必选 | 初始仅三项必选 | 强制七项全开，所有角色不可切 | body.permissions，详见下一节 |

证据：P02–P08、P10–P16。

“改名”指 planName 展示名称可改，**不含已保存编码更名**。未发现删除套餐、移除新增草稿、批量保存、拖拽排序或 sortOrder 编辑入口。停用不能称作删除。（P01、P10、JSON boundedSearches）

## 3. 功能权限处理

| code | 页面名称 | 普通套餐 |
|---|---|---|
| AUTO_PROCESS | 快捷解析 | 可选 |
| WECHAT_AUTOMATION | 全自动化 | 可选 |
| IMAGE_BET | 图片投注 | 必选 |
| SALESPERSON_VIEW | 按业务员查看 | 可选 |
| FREQUENCY_RANK | 次数排行 | 必选 |
| ADMIN_REPLENISHMENT | 管理员补货 | 必选 |
| ORDER_REVIEW | 订单核对 | 可选 |

普通套餐响应适配会执行 `Array.from(new Set([...e.permissions,...required]))`：自动补入三项必选并去重。已有但不在七个按钮内的未知权限字符串仍留在数组、计入 `permissions.length/7`，且会随保存回传；当前客户端没有权限白名单过滤。所以不要因页面只显示七项就宣称响应最多七项。（P02、P03）

TRIAL 响应适配直接以七项定义生成 permissions，忽略后端返回的权限数组；点击所有按钮均 no-op。普通套餐点击必选项也是 no-op；四个可选项增删数组并标 dirty。按钮未设原生 disabled，但有 required/locked 样式。（P03、P07、P10）

试用判断有细微差异：卡片判断 m 使用 `code.toUpperCase()==='TRIAL'`；加载适配 h 使用 `planCode==='TRIAL'`。发布代码预期标准大写编码，混合大小写响应不保证一致。新增输入一旦变为 TRIAL，m 会把该卡锁为试用样式；没有重复编码预检，服务器如何拒绝或更新同码记录未知。（P03、P05、P11）

## 4. 新增、修改、保存与响应

新增只 push 一张本地卡：

```js
{
  code: `LEVEL_${N}`, name: `会员级别 ${N}`, price: 0,
  durationDays: 31, active: true, sortOrder: N * 10, rankingLimit: 10,
  permissions: ['IMAGE_BET', 'FREQUENCY_RANK', 'ADMIN_REPLENISHMENT'],
  isNew: true, dirty: true, saving: false, saved: false
}
// N = 当前卡片数组长度 + 1
```

没有 POST 创建动作。新增和既有卡统一走 **单行 PUT**。本地 N 不检查历史编码是否重用，也不验证新卡编码与其他卡是否重复；不能据此假设后端支持无限制 upsert。（P05、P08、A03）

点击“保存套餐”（试用超级管理员为“保存试用条数”）时先校验：

1. TRIAL 且非超级管理员直接提示“只有超级管理员可以修改试用套餐条数”。
2. 编码正则、名称非空、durationDays>=1、price>=0、rankingLimit为正整数；失败统一“请完整填写套餐信息和可查看条数”。
3. 校验通过把该卡 saving=true，提交以下请求。

```http
PUT /api/admin/plans/{encodeURIComponent(code.toUpperCase())}
Content-Type: application/json

{
  "planName": "会员级别名称",
  "price": 100,
  "durationDays": 31,
  "active": true,
  "sortOrder": 20,
  "rankingLimit": 100,
  "permissions": ["IMAGE_BET", "FREQUENCY_RANK", "ADMIN_REPLENISHMENT"]
}
```

源客户端没有 Number.isFinite(price/durationDays)、金额两位精度、天数整数或上限、名称长度、编码唯一性等显式检查。number 输入的 min 是 UI 属性，卡片不是 form，保存为 click handler，不能视为浏览器一定已执行表单原生约束校验。实际服务端可接受边界未验证。（P08、P10、P13/P14）

TRIAL 保存虽然仅开放 rankingLimit 控件，**仍提交完整七字段 body**，不是只发 rankingLimit。其余字段来自加载的固定卡片状态，权限为前端强制的七项。后端是否只允许查看条数变化未知。（P03、P08）

GET data 的最低消费形状以及 PUT data 的期待返回形状相同，PUT 返回单个套餐对象：

```js
{
  planCode: 'BASIC', planName: '基础版', price: '100.00',
  durationDays: 31, active: true, sortOrder: 20,
  rankingLimit: 100, permissions: ['AUTO_PROCESS', 'IMAGE_BET']
}
```

以上是**合成形状示例，非源返回样本**。非TRIAL的 permissions 必须可展开迭代；组件没有 DTO 验证。PUT 成功后 h(result) 转换并覆盖原卡，isNew/dirty/saving/saved 先由 h 归零，随后 saved=true；编码因此锁定。全部本地卡按 sortOrder 升序、价格升序排序。（P03、P04、P08）

成功文本：“{planName} 已保存，邀请注册和续费套餐已同步”；试用：“试用套餐可查看条数已调整为 {rankingLimit} 条”。前者只证明客户端显示该文字，**不证明邀请/续费/现有用户权限已真正同步**。失败保留当前卡和草稿，显示 API 错误或“套餐保存失败”；错误提示4秒后清除。成功通知交给导入的 ae；本地 a 清空。（P08、P09）

保存按钮 disabled=`saving || !dirty`，状态文字按 saved→dirty→同步顺序显示。但保存期间其他字段和新增按钮没有 disabled，也没有全局保存锁、abort、timeout、代际校验、离页草稿提醒或幂等/并发版本字段。两个不同套餐可以同时保存；响应覆盖该卡可能覆盖请求等待期间继续输入的内容。以上是本段静态可见的保护缺口，不是已复现服务器问题。（P01、P08、P10、JSON boundedSearches）

## 5. 请求包装器与别名

| 子/父组件名称 | index 内实现 | 请求 |
|---|---|---|
| V | Li（export Ft） | `GET /api/admin/plans` |
| it | Ri（export rn） | `PUT /api/admin/plans/{code}`，body直接 JSON.stringify 参数 |
| Ae | fa（export cn） | `PUT /api/admin/members/{id}/membership`，`{planCode,reason}` |
| de | Xi（export St） | `GET /api/accounting-access/public/plans` |

管理包装器 Z 使用 fetch、credentials=include、cache=no-store、Content-Type=application/json；读取文本再 JSON.parse；成功要求 HTTP ok 且 envelope `code === "0"`（**字符串**），返回 data。管理401（非登录）跳登录页。公开查账包装器 Ui 也要求字符串 "0"，但本函数没有管理401跳转。（A01–A06、JSON bindings）

套餐 GET/PUT 包装器没有查询参数、requestId、revision或Idempotency-Key，也没有 DELETE/批量 API。不能根据一个 PUT 包装器推断服务器创建、字段白名单、唯一约束、历史版本或事务实现。

## 6. 与会员 membership 调整的关联

会员抽屉“调整套餐”位于非只读控制区域。其候选目录来自父组件 `$e`：排除 TRIAL；允许 active 套餐，或该会员当前 planCode（即使它已停用）。试用会员打开时选空，其余默认当前编码；**没有“新套餐必须不同于当前套餐”的检查**。（P21、P22、P24）

扣款预览为 `walletBalance - Number(selectedPlan.price || 0)`，找不到选中套餐价格时使用0；余额<0禁用并提示“会员钱包余额不足，无法调整为该套餐”。保存只提交 `{planCode,reason}`，不传价格、有效天数、rankingLimit或permissions。理由 trim，选填且textarea maxlength200。成功忽略会员接口返回内容，关闭并重新执行父级 An 读取。（P21–P23、A04）

**两个需要保留的矛盾/范围差异：**

1. 管理目录允许普通套餐 durationDays 可编辑；会员调整表单却硬编码“扣款、套餐权限、31 天有效期、套餐订单及账务流水将在同一事务内完成。”没有引用 selectedPlan.durationDays。不能据此选择“永远31天”或“使用目录天数”为源后端真相；需要真实响应和前后期限/账本证据。
2. plans 子组件保存只更新自己的 i 数组，没有 emit、共享写入或父刷新。父级 `$e` 在初始化/整页 An 时读取；切换到 members 的 watcher 只刷新成员，**不会重新读取套餐目录**。因此静态上可能出现保存后会员选择/价格预览仍用旧缓存；没有运行重现，不宣称已观察到该问题。（P18–P26）

套餐价修改是否影响现有会员、套餐停用是否影响当前权益、权限是否立即同步、rankingLimit是否被后端查询强制、普通管理员是否管理全局目录、试用期限是否不可改、付款是否扣真实钱包与事务是否原子，均不能由当前组件判断。

## 7. CSS 布局依据

| 区域 | 精确发布样式 |
|---|---|
| 页面 | min-height620px；独立白色头卡，边框/14px圆角/padding22px24px。C001/C002 |
| 摘要 | 三列、gap14px；卡片圆角11px/padding17px20px。C007/C008 |
| 套餐卡 | 桌面两列、gap15px；每卡圆角13px/padding20px；停用 opacity.72。C011–C014 |
| 字段 | 基础字段2列/gap11px；input高35px；数字前后币种/天数附加。C027–C035 |
| 权限 | 灰底容器/padding14px；三列功能按钮、高31px；条数输入70px×29px。C036–C048 |
| 试用卡 | 蓝白渐变、蓝边，固定权限标记；禁用字段浅灰蓝。C057–C063 |
| 响应式 | <=1050px卡片1列；<=700px头部竖排，摘要和基础字段1列，功能按钮2列。C064–C067 |

这些是 CSS 声明，不是新浏览器尺寸测量；本轮没有视觉运行验收。

## 8. 实施前结论

足以直接形成可审阅设计的是“读取目录→逐卡编辑/新增→单行保存→用服务端返回重建该卡”，包括明确的试用卡和必选权限呈现。界面没有删除或批量保存，不能自行将其列为源功能。

生产写入前仍应由主代理确定：唯一权威套餐目录、可变配置是否创建版本、普通管理员范围、试用全字段提交的服务器限制、已有会员/引用订单的继承规则、有效期规则与并发/幂等策略。页面同步文案和31天文案应保留来源证据，但不能用其证明后端逻辑已完成。本代理仅交付审计，未选择实施范围或编写生产实现。
