# 订阅管理页面契约与可补齐差异

更新：2026-11-24。范围为 `/subscription`，复用已有发布资源、历史界面记录与主任务本轮保存的现场截图/无障碍树。本子任务没有请求源站、操作浏览器、写应用代码或运行共享端口。**源站该页是订阅概览和充值订单的只读查询页；钱包入账、套餐购买和给下级充值并非此页可见表单。**

## 现场证据

| 证据 | 已观察行为与限制 |
|---|---|
| [12-subscription.txt](/D:/liuhecai/docs/evidence/12-subscription.txt) 与 [历史截图](/D:/liuhecai/docs/evidence/screenshots/12-subscription.jpg) | 专业版、生效中、2026年11月29日18:51到期、剩余7天、本期导出0、额度1888、到期短日期11/29；已有1笔充值记录。此证据不是空态 |
| [86 当前桌面](/D:/liuhecai/docs/evidence/86-subscription-current.jpg) 与 [完整树](/D:/liuhecai/docs/evidence/86-subscription-current.txt) | 主任务本轮只读观察；仍为上述套餐/到期/额度/记录，剩余变为5天 |
| [87 手机](/D:/liuhecai/docs/evidence/87-subscription-mobile.jpg) 与 [完整树](/D:/liuhecai/docs/evidence/87-subscription-mobile.txt) | 三张概览卡纵向堆叠，刷新仅显示图标但保留“刷新数据”名称；充值记录继续为可横向滚动表格 |

历史与本轮均显示订单 `RN-06ccd2d3-c8ad-49a5-8f27-e1e5d4eeda70`：专业版、¥1,888.00、支付成功、完成于2026年10月29日18:51。金额只是这条历史订单的展示值，不能当作当前售价或通用套餐周期。没有执行刷新失败、空列表、退款、待支付或付款流程；这些分支以静态证据为准。

截至本子任务读取，未发现保存的此页完整 HTTP 响应体；以下字段来自客户端消费关系和页面显示，不能当作已抓取的服务器完整 schema。源码版本也未在本次重新从线上获取。

## 页面结构与只读接口

路由 meta 为 `accountPage:'subscription'`，使用 `AccountCenterView`，共享业务头栏传 `compact`，不显示开奖期号条或业务员侧栏。页面标题“订阅管理”，副标题“查看当前套餐状态、有效期和历史充值记录”，左侧钻石图标，右侧刷新。

进入页面、accountPage 改变或点击刷新时，`X` 并发读取：

| 请求 | 消费结构 |
|---|---|
| `GET /api/account/membership` | 对象：`planName/status/expiresAt/remainingDays/todayOrders/rankingLimit` |
| `GET /api/account/payments` | 数组：每项 `orderNo/planName/amount/status/completedAt`，不是分页对象 |

两个 URL 都没有彩种、期号或分页参数。页面不提交充值、续费、退款、支付回调或导出请求。共享 `account-Delb_wQs.js` 另有 `POST /api/account/order-exports`，但此页没有调用它；此页“本期导出”是指标，不是导出按钮。

| 区域 | 内容与规则 |
|---|---|
| 当前订阅主卡 | 当前订阅标签、planName、大状态徽标、`套餐：{planName} · 服务有效期至 {完整日期}`、进度条、`剩余 {remainingDays} 天` |
| 导出指标卡 | “本期导出”大数字 todayOrders；“本期累计导出订单”；分隔线下“当前套餐本期额度”与 rankingLimit 条 |
| 到期卡 | expiresAt 的短日期；remainingDays>0 时“订阅服务正常”，否则“请及时续费” |
| 充值记录 | 标题、副标题“查看套餐开通、续费和退款状态”、`payments.length 条记录`；订单号/套餐/金额/状态/完成时间五列 |

记录保持服务器数组顺序，无客户端排序、分页、查询、详情点击、复制、导出或刷新单条操作。当前只有一条运行样本，不能推定服务器排序规则、数量上限或是否截断历史。

会员状态：`EXPIRED→已过期`、`TRIAL→试用中`、`PAID→生效中`，其他值原样显示。支付状态：`SUCCESS→支付成功`、`PENDING→处理中`、`FAILED→支付失败`、`CANCELLED→已取消`、`REFUNDED→已退款`，其他值原样显示。状态类名取状态小写；默认绿，expired/failed/cancelled为红，trial/pending为黄；当前 CSS 未为 refunded 单独定义颜色。

## 加载、失败、日期与额度

`Promise.all` 完成后才同时赋会员对象和支付数组；任一请求失败，两个新结果都不应用。首次成功标志存于 `W.subscription`。首次读取期间显示转圈、“正在读取套餐信息”、“请稍候，正在同步最新账户状态”；首次失败只有错误区，不显示假零套餐或假空记录。

已成功读取后再次刷新会保留旧内容，设置 `aria-busy=true` 和 `content-refreshing` 类，刷新按钮 disabled 且文字“刷新中”。在本轮读取的 CSS 中没有找到该类的具体样式规则，不能宣称一定淡化/遮罩。失败保留旧数据，role=alert 展示 Error.message（非 Error 为“数据加载失败”）和“重新加载”。只有支付数组成功返回为空时才显示钱包图标、“暂无充值记录”、“套餐充值完成后，订单会显示在这里”。

组件没有轮询、可见性定时器或导出完成事件监听；未直接注册头栏刷新事件。主任务可以保留本地已有的请求 generation、导出后刷新和重试改进，但应与源页面静态触发范围区别说明。

日期明确使用 `Asia/Shanghai`：完整日期为 `Intl.DateTimeFormat('zh-CN',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Shanghai'})`；短日期为 `{month:'2-digit',day:'2-digit',timeZone:'Asia/Shanghai'}`。空日期显示 `—`。源函数对非空值直接 `new Date(value)`，未检查 Invalid Date；本地可继续使用可靠的无效日期降级，不必复刻异常。

金额为 `Number(value||0).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})`，前缀 `¥ `；todayOrders/rankingLimit 用 zh-CN 分组数字。**remainingDays 由后端提供，客户端不根据 expiresAt 重新计算**；源端向上/向下取整、整日边界和服务器时钟口径未知。

进度条只是以下显示公式：

```js
Math.max(8, Math.min(100, (remainingDays ?? 0) / 90 * 100))
```

它固定用90天作视觉基准，最少8%，所以0天、5天和7天均会显示至少8%。这不是剩余套餐权益百分比，也不能用来推断套餐天数。

`todayOrders` 虽有 today 字样，UI 文案明确为本期导出。没有彩种参数，现有零值样本无法判定按澳门、香港、共享期次还是账号聚合；也不能把充值金额1888与额度1888相等推成业务公式。rankingLimit是否受套餐、临时额度或权限覆盖，需要后端或非零运行证据。

## 样式与移动布局

样式来自共享 `index-DcC56Mes.css` 后段，晚出现的账户页规则覆盖早期泛化规则：背景 `--ui-bg:#f5f7fb`，白卡、边线 `#e6eaf0`、圆角14；主区域 `34px clamp(18px,4vw,54px) 60px`，内容最大1160px居中。标题25px，套餐29px，指标26px/到期22px。

概览 grid 为 `minmax(0,1.7fr) minmax(170px,.65fr) minmax(170px,.65fr)`，间距14px；主卡padding26px 28px，指标卡padding25px。记录面板距上16px；表头42px、行58px，单元格nowrap，外层overflow:auto。

| 断点 | 行为 |
|---|---|
| ≤900px | 概览两列，主卡跨两列 |
| ≤680px | 主区域padding20px 12px 40px；三卡单列；标题21px；主卡padding22px、指标最小高118px；刷新按钮36px、文字字号0但仍有可访问名称；记录表继续横向滚动 |

这与本轮手机截图一致；不要把记录表误改为逐笔卡片，也不要要求所有五列在窄屏同时挤进视口。

## 本地基线差异及可直接实施的工作

以下为本子任务开始时读取的基线，后续主任务可能已经修改：

| 本地位置 | 差异及建议 |
|---|---|
| [AccountView.vue](/D:/liuhecai/frontend/src/views/AccountView.vue) | 标题“订阅与充值”，单条membership-banner；缺源三卡、剩余天数/进度、短日期与源状态标签。可独立订阅视图或分支复刻，保留登录设备行为 |
| 同页钱包/套餐区 | 当前主要显示钱包、模拟入账、可用套餐、续费和资金流水。源订阅页没有这些控件；已有本地演示能力可折叠为明确的辅助区，避免抢占源只读页面布局 |
| [ApiController.php](/D:/liuhecai/backend/app/controller/ApiController.php) | membership合并OrderExportService和BillingService结果，未见 GET `/api/account/payments`。可补独立只读投影，不需要接真实支付 |
| [BillingService.php](/D:/liuhecai/backend/app/support/BillingService.php) | summary的payments实际为当前账号walletLedger，包含模拟入账、返利、下级转账、套餐购买等，并非源充值订单。不得把这些全部标成“支付成功”充值记录 |
| 已存在subscriptions记录 | 本地演示purchase事务已有id、ownerId、planName、price、createdAt/startAt/expiresAt，可投影已成功演示套餐记录；须显式标simulated/本地演示，不伪造支付渠道、退款或待支付状态 |
| [OrderExportService.php](/D:/liuhecai/backend/app/support/OrderExportService.php) | 本地exportUsed/exportLimit默认取澳门当前期；exportPeriods另有两彩种，按owner+lottery+issue的去重已导出订单计算。可供布局展示，但必须保留明确scope或两彩种详情，不冒充已证源统计口径 |
| 日期/身份数据 | 本地有效期可能为空或“待配置”；保持未知显示—，不伪造到期日/剩余天数。已有Asia/Shanghai格式可复用；本地remainingDays算法应明示为本地口径 |
| 请求状态 | 现版已有generation防旧响应、失败提示、导出后刷新；新只读双请求应保持原子更新、首次错误不显示空充值、刷新失败保留上次完整快照 |

推荐优先顺序：先补三卡与记录五列/空态/响应式；再加独立账号隔离的 GET payments 和显式演示记录投影；最后核对本期导出统计scope与remainingDays定义。以上均无需实现支付通道、回调、退款或改价。

有意义的后续验证包括：会员成功但记录失败时不呈现部分新快照；首次失败后重试；刷新失败保留旧记录；未知日期/空数组；五个状态标签；大额分组；上海时区跨日；桌面三卡/手机单卡与横向表格；账号A不能看到B的记录；钱包返利/转账不混入充值；演示续费仅产生一条本地演示记录；原有配额和账务回归。此子任务未运行这些测试。

正式支付规则仍未知：渠道/商户、套餐价格与有效期、计费日界、订单成功判定、续费叠加、退款/冲正、充值记录范围、导出额度计数粒度与期次划分。只读页面补齐不能据此算作正式支付闭环完成。

## 资源身份与精确定位

本轮复用 REA 父证据 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的已捕获资产，用本地 Babel AST/PostCSS 作聚焦只读定位，没有全树读取大型证据。以下源散列均与既有 manifest 匹配：

| 文件（`docs/evidence/source-assets/`） | 字节 | SHA-256 |
|---|---:|---|
| `AccountCenterView-IoeOmBYU.js` | 10732 | `79728de6f8085c4e0544dcd6c9587df374a0d3c469815f5de91518cd38d781a3` |
| `account-Delb_wQs.js` | 446 | `f199c4cbf68f0ad3fddf1f35b73467a3132289ed86d05d365e0509e49c1fc877` |
| `index-DcC56Mes.css` | 305265 | `19bb994fb4eb51351928a561da9502f6b6827f5225833c27486e8a8334e0c15c` |

偏移为零起始 UTF-16 `[start,end)`，不是 UTF-8 字节；CSS同样按原字符串定位：

| 文件/范围 | 可核对内容 |
|---|---|
| AccountCenter `[1855,1974)` | 首次加载K/刷新q标志 |
| AccountCenter `[1975,2195)` | 标题/副标题配置 |
| AccountCenter `[2229,2299)` | 固定90天基准与8%最低进度 |
| AccountCenter `[2788,3056)` | X：Promise.all、错误及finally |
| AccountCenter `[3281,3575)` | 上海时区两个formatter及日期函数 |
| AccountCenter `[3575,3866)` | 金额、会员/支付状态转换 |
| AccountCenter `[4874,6801)` | 完整订阅渲染分支：加载、三卡、五列、空记录 |
| account `[83,117)` / `[269,301)` | membership / payments GET包装器 |
| CSS `[262225,262488)` | 最终账户区域背景、padding、最大宽度 |
| CSS `[264253,266131)` | 三卡、状态、进度、额度 |
| CSS `[266131,267337)` | 记录面板、表格、空态 |
| CSS `[272416,272504)` | 900px布局规则（父media条件需同时读取） |
| CSS `[272658,273115)` | 680px账户布局规则（父media条件需同时读取） |

历史TXT SHA-256为 `852c0fe527717621d9a9f14d56d4e6c732c16b9f49822aea381ab55482994e81`；本轮86 TXT为 `54c51d1c63d1e4a4a09116281a024b1cfce676ba815af7ddb6ceb08055229842`；87 TXT为 `a4ebc71a0d6787f3cb50e86180375f462a6ddcd62f7ff87a47cd98f84dfb3483`。它们证明当时显示，不是完整HTTP trace。

交付复核：文档中10个本地链接均存在；3个发布资源的字节数与SHA-256、3份界面TXT的SHA-256全部匹配；上表所有UTF-16片段已逐段重读确认。仅校验文档与捕获证据，未运行应用测试。

只读复核关键片段：

```powershell
Set-Location D:\liuhecai
@'
const fs = require('node:fs');
const s = fs.readFileSync('docs/evidence/source-assets/AccountCenterView-IoeOmBYU.js','utf8');
for (const [start,end] of [[2229,2299],[2788,3056],[3281,3866]]) {
  console.log(`[${start},${end})\n${s.slice(start,end)}`);
}
'@ | node
```
