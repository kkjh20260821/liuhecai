# 开奖数据页面契约

更新：2026-11-24。路由 `/issues`。本文件整理源站发布客户端、已保存的只读 HTTP/界面证据和升级前本地实现差异；没有执行源站保存，也不根据前端成功文案推导后端调度规则。机器可核对证据见 [issues-contract-audit.json](/D:/liuhecai/docs/evidence/issues-contract-audit.json)。

后续本地实施与验收已完成历史读取/偏好阶段，见 [开奖交付](./issues-implementation.md)。本文末尾的“升级前基线”保留调查当时事实，不代表最终实现仍有同样缺口；调度、结算等未证实边界仍然成立。

## 已观察到的页面与接口

[issues-runtime-20261124.json](/D:/liuhecai/docs/evidence/issues-runtime-20261124.json) 保存六条 HTTP 200 响应，时间 `2026-11-24T13:33:52.986Z` 至 `13:33:57.804Z`。采样仅 GET，没有改设置或期次。

| 采样 | 实际返回 |
|---|---|
| 澳门 `/api/issues?...page=1&pageSize=20` | `items` 7 行，`total=7/page=1/pageSize=20`；当前 `2026328`，`OPEN` |
| 澳门 `/api/issues/status?...page=1&pageSize=20` | `data` 为 7 行数组；每行 `betCount=0` |
| `/api/issue-settings/MACAU` | `openTime/currentOpenTime=17:30:00`，`drawTime=21:34:00` |
| 香港 `/api/issues?...page=1&pageSize=20` | `items` 8 行，`total=8/page=1/pageSize=20`；当前 `2026124`，`CLOSED` |
| 香港 `/api/issues/status?...page=1&pageSize=20` | `data` 为 8 行数组；每行 `betCount=0` |
| `/api/issue-settings/HONG_KONG` | `openTime/currentOpenTime=17:30:00`，`drawTime=21:30:00` |

两彩种设置均为 `autoMode=true/source=SYSTEM/pending=false`，`effectiveIssueNumber/effectiveAfterIssue=null`。这些样本没有展示个人覆盖、待生效设置或修改后的状态。

对应界面为 [79 澳门](/D:/liuhecai/docs/evidence/79-issues-macau.jpg)、[80 香港](/D:/liuhecai/docs/evidence/80-issues-hongkong.jpg)、[81 手机香港](/D:/liuhecai/docs/evidence/81-issues-mobile.jpg)，各有同名完整 `.txt` 无障碍树。81 为 390×844 视口。澳门输入可编辑、未修改时保存禁用；香港时间禁用且不显示保存按钮。

页面内的彩种切换独立于业务头栏。源码使用自己的 `g=ref('MACAU')` 和最后成功读取的 `P`；`Q` 只改本组件彩种、页码和反馈并加载列表，没有导入或调用全局 market setter。80/81 现场列表为香港 `2026124`，头部仍为澳门 `2026328`，与该静态行为一致。不要让页面内部切换意外改变其他业务录入所用彩种。

## 布局与功能清单

页面沿用业务头栏与业务员侧栏，主体分为控制卡、保存反馈、开奖记录卡。

| 区域 | 交互与字段 |
|---|---|
| 彩种切换 | 澳门/香港；初始澳门；保存中两按钮禁用，完整读取期间仍可切换，旧请求通过版本检查丢弃 |
| 每日开盘 | time 输入，`step=1/required`，无障碍名称“我的每日开盘时间”；澳门可改，香港只读 |
| 每日开奖 | 配置 `drawTime` 只读文本，含秒 |
| 保存反馈 | 成功 role=status；失败 role=alert；403 有专用权限提示 |
| 列表标题 | 使用最后一次成功读取彩种；说明“开盘时间与本期标记按当前账户显示，开奖结果与结算状态由后台统一维护” |
| 状态图例 | 开盘、关盘、已结算；手机布局隐藏 |
| 期号列 | `issueNumber`、彩种标签、`current` 为真时“本期”标记和整行高亮 |
| 注单列 | `betCount` 加“注”；计数单位不可仅由名称推断 |
| 状态列 | `OPEN→开盘`、`CLOSED→关盘`、`SETTLED→已结算`；未知值显示原字符串 |
| 时间安排 | `openAt` 和 `drawAt` 各一行，标记“开盘/开奖” |
| 开奖结果 | 原样遍历 `winningNumbers`，使用服务端号码、生肖、颜色；索引 6 前加 `+`，该球额外描边；空数组显示“等待开奖” |
| 分页 | 每页 20，上一页/页码/下一页；“第 n 页 · 共 total 条记录”，不显示计算后的总页数 |

初次无旧行的加载态为“正在读取开奖数据”；已有数据重新加载时保留旧列表与旧标题，表格淡化并显示“正在更新某彩种数据…”。空态为“暂无开奖记录”。请求失败显示错误；没有观察到独立的原站页面内“刷新”按钮，主要依靠共用头部和自动刷新。此审计没有确认共用头部刷新对该页的具体分发方式。

## 请求与响应契约

源站代码使用 `MACAU/HONG_KONG`。GET 包装器经 `boundedRead` 执行，默认 15 秒超时。以下响应指业务 envelope 的 `data`，现场 envelope 为 `{code:"0",message:"success",data:...}`。

| 接口 | 页面请求/消费内容 |
|---|---|
| `GET /api/issues?lotteryCode=...&page=...&pageSize=20` | 使用 `{items,total}`；现场另有 page/pageSize，但页面不读取响应页码。items 顺序直接显示，没有客户端排序 |
| `GET /api/issues/status?lotteryCode=...&page=...&pageSize=20` | **数组**，不是 `{items,total}`；用于轻量状态刷新 |
| `GET /api/issue-settings/{MACAU或HONG_KONG}` | 设置对象；初始化与合并字段见下文 |
| `PUT /api/issue-settings/MACAU` | `{openTime: 输入字符串}`；页面只允许澳门提交；返回设置对象用于合并、提示和随后完整重读 |

行字段为 `lotteryCode/issueNumber/current/betCount/status/openAt/drawAt/winningNumbers`。现场 `winningNumbers` 每项包含 `number`（两位字符串）、`zodiac`、`color`，另有空字符串 `element`，页面不使用 element。静态渲染不自行重排号码、不填充缺球，也不验证一定为七球；服务端结果合法性是另一个边界。

设置对象初始声明为：

```json
{
  "lotteryCode": "MACAU",
  "autoMode": true,
  "openTime": "",
  "drawTime": "",
  "currentOpenTime": "",
  "source": "SYSTEM",
  "pending": false,
  "effectiveIssueNumber": null,
  "effectiveAfterIssue": null
}
```

页面直接显示 `openTime/drawTime`，`pending/effective*` 用于提交后的提示；`autoMode/currentOpenTime/source` 在当前页面主要作为配置对象保留，不能仅因字段存在推断有自动模式开关或来源说明控件。

读取香港配置时先 GET 香港，再 GET 澳门，返回 `{...香港配置, openTime:澳门.openTime}`。只有 openTime 被覆盖；香港 drawTime、pending、currentOpenTime 等保留香港响应。当前两者时间相同，只有静态分支能证明不同时采用哪个值。

共享 `issues-DW9novsM.js` 还导出以下能力，但当前 IssuesView 没有调用，不能当成此页已启用功能：

- `/api/issues` 的 `includeBetCount=false` 包装器，默认 pageSize 100。
- `/api/current-issue?lottery=macau|hongkong`。
- `/api/current-issue/events` 或后台同类 events SSE，事件名 `draw-changed`，携带当前账号槽 header。

## 分页、计数与状态刷新

初始页为 1，切换彩种回到 1。上一页禁用条件为加载中、保存中或 page≤1；下一页为加载中、保存中或 page×20≥total。没有跳页、页大小选择、总页数显示或客户端排序。现场总量均小于 20，因此下一页请求、最大页大小、越界页以及服务端稳定排序尚未由运行样本证明。

每 5 秒在 `document.visibilityState === 'visible'` 且未完整加载、未保存时尝试刷新；回到可见状态同样触发一次。执行顺序：

1. 读取当前彩种/页的 `/api/issues/status`，检查是否取消及版本、彩种、页码、加载/保存状态。
2. 比较 `lotteryCode/issueNumber/current/status/openAt/drawAt/winningNumbers` 序列签名，**不把 betCount 放入签名**。
3. 按 `lotteryCode:issueNumber` 合并状态，保留完整列表原有 betCount；轻合并不追加新行。
4. 签名变化，或距最后完整读取已达 30 秒，则再 GET 完整列表；同时总会读取配置，香港配置仍涉及两次 GET。
5. 再检查版本/彩种/页码及未保存后应用；完整返回更新 items、total、成功彩种与读取时间。配置只有在输入仍等于刷新前 openTime 时才同步到输入框，保留正在编辑的值。

这里保留计数不是推测：现场澳门完整列表 `2026323=223`、`2026322=13647`，轻状态响应对应值均为 0；香港完整列表也有 13、1708、2、1425、1055 等非零数，轻响应均为 0。因此用状态响应覆盖 betCount 会把已有注数错误清零。具体 betCount 是订单、批次还是子项数仍未知。

共用刷新控制器 `Ls` 合并普通并发刷新，默认 15 秒超时，dispose 终止控制器并禁止后续应用。页面退出时版本递增、清计时器、移除 visibilitychange 并 dispose。页面检查刷新 signal，但未将该 signal 逐层传入每个 GET 包装器；不能声称所有底层 HTTP 会立即取消。各 GET 自己仍有 boundedRead 超时。

完整加载 `Y` 会无条件用配置 openTime 替换输入，和自动刷新保留编辑值的逻辑不同。读取失败时可保留旧数据并显示错误，自动错误文案为“开盘状态刷新失败，请刷新页面确认当前状态”。

## 开盘时间保存、权限与时间口径

保存入口仅在澳门显示。输入支持秒，禁用条件为加载中/保存中/香港。按钮额外要求非空；若输入与配置相同且 `pending=false` 则禁用，`pending=true` 时相同值仍可提交。客户端没有自写时间正则，HTML 控件约束不能替代后端验证。

静态成功反馈分支：

| 返回状态 | 文案 |
|---|---|
| `pending=false` | “已保存：{openTime}，已立即对本期生效，开盘/关盘状态已重新计算。” |
| pending 且有 effectiveIssueNumber | “已保存：{openTime}，{期号} 期起生效。” |
| pending 且只有 effectiveAfterIssue | “已保存：{openTime}，{期号} 期之后的下一期起生效。” |
| pending 且两者皆无 | “已保存：{openTime}，沿用默认时间。” |

成功后合并返回配置并完整重载列表/设置。失败时认证异常 status=403 专门显示“当前账户没有修改开盘时间的权限，请联系管理员。”，其他 Error 使用其 message。没有看到本页的幂等键或请求 revision，也没有执行 PUT；接受 HH:mm 还是必须 HH:mm:ss、生效规则、重复请求、并发覆盖、跨账号范围及历史期是否变更均不能从这些字符串确定。

`/issues` 路由 meta 要求 `SUPER_ADMIN` 或 `BOSS` 至少一个角色。共享守卫不满足时回首页并附 forbidden；含 ADMIN 且不含 SUPER_ADMIN 的账号还会检查 `BUSINESS_ISSUES`。页面内部没有独立的“有权修改开盘时间”权限开关，写权限由后端403兜底；服务器实际角色/权限规则仍未探明。试用状态、登录失效等还受全局守卫约束，单一路由 meta 不是服务端授权证明。

日期函数为：

```js
value ? value.replace('T', ' ').slice(5, 19) : '—'
```

标准时间字符串显示 `MM-DD HH:mm:ss`，去掉年、毫秒和时区尾部。现场字符串如 `2026-11-24T17:30:00+08:00` 显示 `11-24 17:30:00`；没有 Date.parse、Intl 或浏览器本地时区转换。它没有证明任意偏移字符串都代表上海时间，也没有进行跨浏览器时区实验。`Date.now()` 在此页仅用于刷新龄期，不计算开盘、关盘、结算或期号。开盘边界、开奖历法、改时间后的有效期及服务器时区规则仍需服务端或写后回读证据。

## 响应式样式

发布 CSS 的桌面主区域 padding 24，卡片圆角 14，控制卡 `275px minmax(0,1fr)` 双列，表格最小宽 980。五列宽度 16%/10%/12%/24%/38%，表头高 42、正文行高 80，号码球 28×28。主色 `#3378d4`，底色 `#f3f6fa`；开盘绿、关盘黄、结算灰，本期行有左侧蓝线。

| 断点 | 源 CSS 行为 |
|---|---|
| ≤1280 | padding 16，控制左列 250，缩紧输入与单元格 |
| ≤980 | 控制卡变单列，表格最小宽 920 |
| ≤720 | 表格改为每期一张两列网格卡；隐藏 thead/状态图例，单元格用 data-label 显示标题；时间和号码结果横跨两列；不是单纯横向滚动 |
| ≤460 | 每日开奖区域竖排、占满宽度 |

81 手机证据与卡片布局对应；完整静态 CSS 片段包含在 audit 中。未宣称本地逐像素复刻已通过。

## 初始本地基线与实施边界

下面是本子任务开始时读取的升级前基线，文件散列和时间保存在 audit 的 `localBaseline`；主任务可能随后更新实现，不能用此表描述未复核的最终代码。

| 文件/能力 | 已读取基线 | 与源契约差异 |
|---|---|---|
| [IssuesView.vue](/D:/liuhecai/frontend/src/views/IssuesView.vue) | 共享 market 切彩种，全量列表，无页码；刷新清空旧行 | 页面内切换会影响全局，与源站独立 ref 不同；缺 20 条分页和保留旧行状态 |
| [ApiController.php](/D:/liuhecai/backend/app/controller/ApiController.php) | `/issues` 返回 items/current/drawTime/dailyOpenTime；不读 page/pageSize | 缺 total、status 轻读及 settings GET；字段 orderCount、numbers/special、中文 status 与源 schema 不同 |
| 设置写入 | 小写 macau/hongkong 路径，`{dailyOpenTime:"HH:mm"}`，两彩种可改 | 源站大写标识、openTime 含秒、香港只读；本地只存偏好，没有配置生效/期次状态计算 |
| [IssueCatalog.php](/D:/liuhecai/backend/app/support/IssueCatalog.php) | 当前期与状态取显式目录，号码校验六正码一特码且互异 | 不凭日期虚构期号是保留边界；缺个性化 openAt/调度证据不能随意补公式 |
| 结果展示 | 本地 NumberBall 用 waveColor、未传生肖 | 源站按每球服务端 color/zodiac 展示 |
| 刷新与样式 | mount、共享刷新事件、彩种 watch；无 5 秒循环；全 drawAt 字符串 | 缺 status/config/30 秒完整刷新、编辑值保留与手机卡片 |
| 本地期次样本 | `local-demo-fixture`，澳门2026327/香港2026124，各2行 | 与源站澳门2026328/香港2026124及7/8行不同，不是同一账本或实时开奖源 |

实施决定：在没有源站写入/调度规则证据时，本地可以保存个人开盘偏好，但以 `schedulingAvailable:false` 明示调度未实现。不得因此重开/关盘、改历史 openAt、回滚结算或捏造 effectiveIssue/pending。此处记录主任务的边界决定，不声称后续代码已经通过测试；最终实现与验收应另有实际日志。

## 源文件身份、片段与重放

已有 REA 父证据为 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`。本轮采用已捕获源文件、Babel AST、PostCSS 与只读运行捕获核对，没有执行整站模块。当前会话没有 REA MCP 工具；只读 `rea doctor --client codex --json` 显示 CLI 6.5.0、注册缺失/config_drift，未修改配置或安装引擎。已有 REA 摘要提示 issues 共享模块的展开关系超出父预算，因此以下精确切片直接以原文件为准，不把图关系当作完整。

| 发布文件 | 字节 | SHA-256 |
|---|---:|---|
| `IssuesView-Ct37Uu_q.js` | 8131 | `8cc266b1fa60b0f98cab4a76cc3c8925a6c9fb46105650b81e145a21953f191d` |
| `IssuesView-we8VXVI_.css` | 13501 | `4d9bd98c2933b91b021334363e42bb8d98f477526f77b524bf7159bb96cd18e4` |
| `issues-DW9novsM.js` | 1952 | `bd9d1b9cf541cb6930d9f011f1c57fe37b05b14dcf99ac013c9072ec83b85ffe` |
| `visibleIssueRefresh-R4JYddsx.js` | 358 | `fdb849463235cf941e2373f353826d4285f03a0e2f62e8545878ea5dba83e776` |
| `index-DjsMS4mC.js` | 100629 | `ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b` |
| `boundedRead-CqwPfUCz.js` | 402 | `fafc4fdf1d6a853b44ad256976113af9acab7e34df8134415be657102f3f7baa` |

六个文件均与已有 `source-assets-manifest.json` 散列一致。audit 保存 70 段带 SHA-256 的精确片段；偏移为零起始 UTF-16，end 不包含在内。关键位置：

| 文件/符号 | `[charOffset,end)` | 作用 |
|---|---|---|
| IssuesView `Y` | `[2172,2492)` | 完整读取/旧响应检查 |
| IssuesView `Be` | `[2492,2881)` | 保存及反馈 |
| IssuesView `X` | `[2881,3002)` | 香港开盘时间取澳门 |
| IssuesView `Z` | `[3002,3060)` | 日期字符串裁剪 |
| IssuesView `Q` | `[3212,3283)` | 独立页面彩种切换 |
| IssuesView mounted-refresh | `[3296,3980)` | 轻刷新与配置应用 |
| IssuesView page-render | `[4000,7490)` | 输入、表格、状态、分页 |
| issues `d/f` | `[970,1101)`、`[1101,1288)` | 状态签名/保留计数合并 |
| index `Ls` | `[79588,80325)` | 刷新并发/超时控制器 |
| index issues-route | `[93014,93210)` | 角色元信息 |

只读复核命令（不请求源站、不执行发布模块）：

```powershell
Set-Location D:\liuhecai
@'
const fs = require('node:fs'), crypto = require('node:crypto');
const audit = JSON.parse(fs.readFileSync('docs/evidence/issues-contract-audit.json', 'utf8'));
const hash = v => crypto.createHash('sha256').update(v).digest('hex');
const texts = new Map();
for (const s of audit.sources) {
  const bytes = fs.readFileSync(s.path);
  if (bytes.length !== s.bytes || hash(bytes) !== s.sha256) throw Error(s.file);
  texts.set(s.file, bytes.toString('utf8'));
}
for (const s of audit.snippets) {
  const value = texts.get(s.file).slice(s.charOffset, s.end);
  if (value !== s.source || hash(value) !== s.sha256) throw Error(s.id);
}
const r = audit.runtimeCrosscheck;
if (hash(fs.readFileSync(r.file)) !== r.sha256) throw Error(r.file);
for (const f of r.uiFiles) if (hash(fs.readFileSync(f.file)) !== f.sha256) throw Error(f.file);
console.log(`${texts.size} sources, ${audit.snippets.length} slices, 1 runtime capture, ${r.uiFiles.length} UI files verified`);
'@ | node
```

本次实际核对输出 `6 sources, 70 slices, 1 runtime capture, 6 UI files verified`；CSS 片段均与完整 PostCSS 节点匹配，8 个本地文档链接有效。本子任务仅新增本契约与 audit JSON，没有修改应用代码，也没有新增或宣称应用测试通过。仍未解决的核心项为保存后的调度和权限规则、betCount计数口径、分页边界、真实开奖源与跨时区行为。
