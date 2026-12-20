# 意见反馈模块：页面与接口契约

本报告以已保存的站点资源、页面记录及 2026-11-26 对 `/feedback` 的只读浏览器复核为依据。复核只查看页面并打开/关闭新建表单，没有提交反馈、改变源站状态或执行资金操作。管理操作、成功写入、真实状态流转、权限隔离和 SSE 推送仍无源站运行时成功证据；其本地验证不代表源站行为。

机器证据在 [feedback-contracts-static.json](evidence/feedback-contracts-static.json)。其中 `evidenceType` 为 `custom-static-ast-inspection`；每个片段具有 `file`、`charOffset`、`end`、`source`。偏移是 **从零开始的 UTF-16 code unit，右端不包含**，不是 UTF-8 字节偏移。所有源文件另存 SHA-256。响应字段表示前端消费字段的下限，不代表服务器完整 schema。

复用既有 REA 分析 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`，没有重复执行全站分析。原 REA 报告明确存在资源和图覆盖限制；以下自建 AST 记录不冒充 REA Evidence ID。

## 页面结构及覆盖

| 页面/区域 | 已核对的内容 | 证据级别 |
|---|---|---|
| `/feedback` | 公共导航、意见反馈标题、私密沟通说明、实时更新状态、刷新、发布反馈 | 已保存页面 + 2026-11-26 只读 DOM 复核 |
| 状态卡 | 待处理、处理中、待我确认、已解决、已关闭；本次可见计数均为 0 | 标签/计数有页面记录及只读复核；点击逻辑来自静态代码 |
| 用户列表 | 全部反馈、未读消息、搜索、左列表右详情、最近更新、空态、分页、写作提示 | 空列表有页面记录；有数据布局来自静态代码 |
| 新建反馈 | 所属管理员、三种分类、标题 60 字、描述 1200 字、最多 3 张不超过 5 MB 的截图、取消/发送 | 已保存创建表单 + 只读复核；未提交 |
| 详情/沟通 | 工单信息、发起人/账号、接收管理员、提交/更新时间、进度条、对话、处理事件、截图预览、回复、跳到最新 | 静态代码 |
| 管理员工作台 | 当前工单/历史归档、年份/类型/页大小筛选、用户/内容搜索、普通沟通/批量管理切换、快速回复 | 静态代码；共享组件 `admin=true` 分支 |
| 管理员整理 | 本页选择、归档、移出归档、永久删除、数量/标题预览、删除确认复选框 | 静态代码 |
| 管理员关闭 | 关闭原因弹窗；已关闭工单可恢复处理 | 静态代码 |
| 桌面特有入口 | 有 `window.dafuhaoDesktop.exportCurrentEvidence` 才显示导出诊断日志按钮 | 静态条件；普通网页不应无条件显示 |

运行时记录：[10-feedback.txt](evidence/10-feedback.txt)、[11-feedback-create.txt](evidence/11-feedback-create.txt)。截图在 `evidence/screenshots/10-feedback.jpg` 和 `11-feedback-create.jpg`。用户列表当时总数和五种状态计数均为 0。“实时更新”文案本身不证明收到了 SSE。

2026-11-26 当前浏览器再次观察到 `/feedback`：五类状态均为 0，“我的反馈”为 0 条；新建表单显示三种分类（问题反馈/异常或使用问题、功能建议/分享你的好想法、其他问题/其他需要帮助的事）、标题计数 `0/60`、描述计数 `0/1200`、补充截图“最多 3 张，每张不超过 5 MB”。这些是该次已登录会话的空态和可见 UI 文案，不代表站点历史总量或服务端限制。[只读观察记录](evidence/live-feedback-readonly-2026-11-26.json)。未填写或发送表单。对应本地专项增加了可重复的 intake 回归测试。

## 状态、分类和按钮权限

| 状态代码 | 列表/详情标签 | 状态卡中的差异 |
|---|---|---|
| `OPEN` | 待处理 | — |
| `PROCESSING` | 处理中 | — |
| `CONFIRM` | 待确认 | 用户：待我确认；管理员：待用户确认 |
| `CLOSED` | 已解决 | 用户已确认处理结果 |
| `ADMIN_CLOSED` | 已关闭 | 管理员主动结束工单 |

分类：`PROBLEM` 问题反馈、`SUGGESTION` 功能建议、`OTHER` 其他问题。默认 `PROBLEM`。

| action | UI 角色及状态条件 | 入口/附加参数 | 可推导的业务含义 |
|---|---|---|---|
| `START` | 管理员，`OPEN` | 开始处理 | 开始跟进，预期进入 `PROCESSING` |
| `RESOLVE` | 用户，`CONFIRM` | 确认解决 | 用户确认，预期进入 `CLOSED` |
| `REOPEN` | 用户，`CLOSED` | 仍有问题 | 重新开放沟通；具体落入状态未被客户端赋值证明 |
| `ADMIN_CLOSE` | 管理员，任意非 `ADMIN_CLOSED` 状态 | 关闭工单；`reason` 必填、trim 后最多 300 字 | 预期进入 `ADMIN_CLOSED` |
| `ADMIN_REOPEN` | 管理员，`ADMIN_CLOSED` | 恢复处理 | 恢复沟通；具体落入状态未被客户端赋值证明 |

表中的权限是**客户端按钮条件**，不是已验证的服务端权限规则。action 完成后前端直接采用服务器返回的详情，没有自己计算下一个状态。管理员回复时勾选 `markProcessed=true`，文案表示等待用户确认；预期 `CONFIRM`，仍须本地实现与测试明确验证。

`CLOSED` 和 `ADMIN_CLOSED` 不显示回复表单，回复函数也直接拦截这两种状态。管理员关闭后用户不能自行重开，页面只给管理员“恢复处理”。`CONFIRM` 的用户既可确认解决，也可继续补充。关闭按钮仅检查不是 `ADMIN_CLOSED`，没有额外排除已解决或已归档工单；不要把更严格的本地规则误写成已观察事实。

关键证据：`FeedbackCenter.Te [9005,9083)`、`Ee [9084,9134)`、`ni [9603,10077)`；按钮分支 `[33482,33832)`、`[35547,37651)`；`Bi [15002,15566)`、`Vi [15566,16274)`。

## HTTP 契约

用户前缀 `P=/api/feedback`，管理员前缀 `P=/api/admin/feedback`。普通 JSON 请求成功条件为 HTTP 成功且响应 `code === "0"`，包装器返回 `response.data`。错误读取 `message`、`code`、`data`。成功码是字符串。

普通用户请求包含 Cookie 和 `X-DFH-Account-Slot`；用户通用请求包装器默认 `Content-Type: application/json`，另外添加追踪头。管理员普通 JSON 包装器使用 Cookie 和 JSON 头，没有在该函数中添加账号槽头。附件和 SSE 使用独立 fetch，具体见下文。

| 方法/路径 | 请求 | 成功 `data` 被消费的结构 |
|---|---|---|
| `GET P/overview` | 无 body；`cache:no-store` | `Overview` |
| `GET P?page=…` | 筛选参数见下节 | `{items: Thread[], total}` |
| `GET P/{id}` | 无 body；`cache:no-store` | `{thread: Thread, messages: Message[]}` |
| `POST /api/feedback` | 创建 payload | 同详情 |
| `POST P/{id}/replies` | 回复 payload | 同详情 |
| `POST P/{id}/actions` | action payload | 同详情 |
| `POST P/{id}/read` | `{version}` | 未消费，具体结构未知 |
| `GET P/attachments/{id}` | Cookie、账号槽头、`cache:no-store` | 原始图片 Blob，非 JSON envelope |
| `GET P/events` | Cookie、`Accept:text/event-stream`、账号槽头、`cache:no-store` | SSE 流 |
| `POST /api/admin/feedback/organize` | 整理 payload | `{affected}` |

请求构造证据：`ManagementHeader-CINVU7Z9.js [17583,18547)`；普通 envelope 证据：`auth-BVc-Uzok.js.Q [18629,20476)`、`index-DjsMS4mC.js.Z [42304,42737)`。

```js
// 创建：正文和标题 trim 后发送；requestId 在输入改变时重新生成。
{ requestId, title, category, body, attachments: [{ name, contentType, data }] }

// 回复：markProcessed 对用户强制 false。
{ requestId, version, body, markProcessed, attachments: [{ name, contentType, data }] }

// 状态操作：reason 仅在存在时加入。
{ requestId, version, action, reason? }

// 批量整理：所有选择项都携带两个并发版本。
{ requestId, action: "ARCHIVE" | "UNARCHIVE" | "DELETE",
  items: [{ id, version, organizationVersion }] }
```

`requestId` 生成器构造 UUID v4 形式，优先使用 `crypto.getRandomValues`。创建失败重试可复用当前 requestId；输入变化重置。回复按工单缓存完整 payload，网络失败后的重试可复用它；编辑回复清缓存。action 在工单、action、reason 相同时保留缓存 payload。它们说明客户端为幂等重试做了准备，不能单凭前端证明服务器已实现幂等。证据：`zi`、`Bi`、`Vi`、`Si`、`Ci`，以及 `index-DjsMS4mC.js.Bs [80967,81376)`。

## 响应字段下限

```ts
// 仅列前端直接读取的字段，不保证字段必填性及服务器原始类型。
type Overview = {
  counts: { open, processing, confirm, closed, adminClosed },
  unread, archived, years: [],
  recipient?: { displayName, username } | null,
  unavailableReason?
}

type Thread = {
  id, title, category, status,
  ownerName, ownerUsername, adminName,
  createdAt, updatedAt, archivedAt,
  version, organizationVersion, unread,
  latestSide, latestMessage, messageCount
}

type Message = {
  id, kind, side, actorName, body, createdAt,
  attachments: Array<{ id, name }>
}
```

以上代码是字段说明，**不是可编译的完整 TypeScript 声明**。列表未显示全部 Thread 字段，但详情/版本判断用到它们。列表 `latestSide === "ADMIN"` 且预览文本不以“管理员”开头时添加“管理员：”；管理员列表显示 `ownerName`，用户列表显示 `adminName`。详情使用 `ownerUsername`。时间经 `new Date` 格式化为中文年月日/时分；服务器时间字符串具体格式未知。

`recipient.displayName || recipient.username` 显示接收人；没有 recipient 时禁用创建按钮/发送按钮，`unavailableReason` 可显示提示。`overview.counts` 被求和为“全部”计数。导航徽标使用 `overview.unread`，超过 99 显示 `99+`。不能由此断定 unread 是消息数还是工单数，需服务器或本地语义明确。

消息 `side === "ADMIN"` 显示管理员样式，其他值走用户样式，未证明其他 side 的枚举。事件消息 `kind` 为 `START/RESOLVE/REOPEN/ADMIN_CLOSE/ADMIN_REOPEN` 时走事件行；`PROCESSED` 走普通消息并附“已标记处理完成，等待用户确认”；其他普通 kind 的全集未知。附件渲染至少需要 `id/name`，上传则需要 `name/contentType/data`，两种结构不能混同。

`thread.messageCount ?? messages.length` 是记录数显示的回退。管理员关闭说明取倒序首个 `kind === "ADMIN_CLOSE"` 的 `body`。证据：`FeedbackCenter.De [9135,9195)`、`mi [10878,10956)`、`render [18968,40650)`。

## 已读、筛选、分页与归档

详情加载后，只有 `thread.unread` 为真、文档可见、没有新建表单、没有提交中操作、没有批量管理视图时才 `POST /read {version: thread.version}`。成功后将当前详情标成已读；列表项仅在版本仍匹配时去掉未读标记，并刷新 overview。响应 data 没有读取。不能补写一个“原站 read 返回值”。证据：`wi [11404,11955)`。

列表参数 `page` 总会传入；非空 `status/query/year/category/pageSize` 才加入；`unreadOnly/archived` 仅为真时发送字符串 `true`。默认每页 20，管理员可选 20/50/100；页码从 1 开始。搜索内容 trim，输入框 maxlength=100。搜索、筛选变化重置第一页、选择项和详情。用户只有状态/未读/搜索控件；管理员另有年份、分类、页大小。`years` 来自 overview，具体是否随归档切换重新限定不能从字段消费证明。

列表先采用服务器 `items/total`，再计算总页数；当当前页超出末页时回到末页重新加载。沟通视图没有已选工单时自动打开第一项。排序文案为当前工单“最近更新”、归档“最近归档”，服务器排序和搜索匹配算法仍未知。

管理员整理规则：

- 当前工单只可选择 `!archivedAt && status in [CLOSED, ADMIN_CLOSED]`。
- 归档视图只可选择有 `archivedAt` 的工单；当前工单不能永久删除。
- 支持单条或本页批量，最多 100 条来自最大页大小；未发现跨页选择。列表变化会移除已不在本页、已不符合条件、`version` 或 `organizationVersion` 改变的选择。
- `ARCHIVE` 文案明确保留用户端记录、完整沟通和图片；`UNARCHIVE` 只恢复当前列表显示，保留已解决/已关闭状态。
- `DELETE` 要求复选框二次确认，文案明确删除用户端记录、全部回复及附件；这仍是 UI 所宣称的行为，不是已验证的源站删除。
- 整理成功只读取 `affected`；清空选择、详情并刷新。

整理遇到 `FEEDBACK_CHANGED`、`FEEDBACK_ORGANIZATION_CHANGED`、`FEEDBACK_ARCHIVE_ACTIVE`、`FEEDBACK_DELETE_NOT_ARCHIVED`、`FEEDBACK_NOT_FOUND` 时关闭确认弹窗并清空选择。普通操作遇到 `FEEDBACK_NOT_FOUND` 清掉工单；`FEEDBACK_CHANGED/FEEDBACK_ADMIN_CLOSED` 清掉缓存请求并重新取详情。

关键证据：`ManagementHeader...gt [17795,18166)`；`Q [12064,12750)`；`Hi [16274,16379)`、`Ui/Wi/Gi [16379,16916)`、`Zi [17376,17924)`、`Qi [17924,18647)`。

## 输入与截图约束

创建标题/正文不能为空白；标题 input maxlength=60，正文 textarea maxlength=1200。回复必须有非空白正文，不能只发截图；回复 textarea maxlength=1200。管理员快捷回复追加正文后截断到 1200。关闭原因 trim 后必填，函数显式检查最多 300。以上长度按照前端 JS/HTML 字符串计数，不证明服务器采用 Unicode code point、UTF-16 或字节计数。

截图选取代码检查：

- 现有 + 新选合计最多 3 张。
- 每张最多 5,242,880 字节，刚好等于上限时通过客户端检查。
- MIME 仅 `image/png`、`image/jpeg`、`image/webp`；文件名最长 160 个 JS 字符串单位。
- 用 `FileReader.readAsDataURL` 读取，再取逗号后部分，输出 `{name,contentType,data}`。`data` 是纯 Base64，不能包括 `data:image/...;base64,` 前缀。
- 上传在创建/回复的 JSON 内，没有单独上传接口和 FormData。读取期间发出 `reading` 状态，相关发送按钮停用。
- 预览用 data URL。已有附件通过鉴权 GET 取 Blob、创建 object URL；点击图片打开 dialog，失败可重试，卸载时 abort 并回收 URL。

客户端仅根据 `File.type/size/name` 检查，没有在这些片段中验证图片魔数、解码后尺寸、压缩炸弹、Base64 合法性。后端防护属于本地实现责任，不是原站已证实行为。证据：`FeedbackImageInput.u [2104,2778)`、`FeedbackAttachment.d [709,972)`、`ManagementHeader...St [18354,18547)`。

## SSE、刷新与连接恢复

反馈复用 `rewardWalletStream-DY7uI37-.js` 的流读取器，但显式设置事件名 `feedback-changed`，不是默认的 `wallet-changed`。使用 fetch + ReadableStream，而不是原生 EventSource。

- 接受事件 `ready` 和 `feedback-changed`。解析 `event:` 与 `id:`，以空行提交；不消费 `data:` 内容。
- 无 id 的每个事件都会触发变化；有 id 的事件按当前连接内最后一次 id 去重。去重标记在新连接重置；请求没有 `Last-Event-ID` 头。
- 事件触发本地 revision 增加和 overview 刷新，反馈页监听 revision 再请求列表/详情，不直接把 SSE payload 当工单合并。
- overview/list 的调度约 150 ms 合并；文档隐藏时暂缓获取。变成可见时触发刷新；提交中或列表加载中保留待刷新标志。
- 65 秒没有流数据则 abort。失败采用 1、2、4、8、16、30 秒退避，之后最多 30 秒；收到有效事件重置退避。401/403 停止自动重连，在线事件也不能解除该终止标记。
- 成功响应必须 content-type 包含 `text/event-stream` 且有 body；过长未结束行（超过 8192 字符）判无效。
- 流关闭/失败置断线状态，页面保留已有内容并显示“正在重连”。手动刷新仍可用。
- 共享连接按 `admin标记:账号槽` 建 Map，引用计数最后一个消费者卸载时清理。管理员 SSE 使用账号槽头值 `admin`；用户使用当前账号槽。附件 GET 则始终取当前账号槽值。

客户端发送的头名 `X-DFH-Account-Slot` 来自 `accountSlots-D3b2i2pk.js.a [676,698)`。连接实现证据为 `ManagementHeader...Ct [18547,19506)`、`Tt [19521,19672)`，以及 `rewardWalletStream...n [86,1458)`。尚未观察源站事件实际发送、事件 id 格式、心跳格式和断线恢复。

## 证据身份与复核

| 源文件 | UTF-8 字节数 | SHA-256 |
|---|---:|---|
| `FeedbackCenter-CulR-LPg.js` | 45118 | `64e15d57109b7ab66fdacfa6b0f3d7a993cdf5a585dc0896627a80904684eb20` |
| `ManagementHeader-CINVU7Z9.js` | 31921 | `fa9b5c22c44c1d42672cc5e431b9094e6eda730ed93a19c66b33861f89e41462` |
| `rewardWalletStream-DY7uI37-.js` | 1494 | `181a11c1720c98472c793f16682d8d9b5c0f879dc5709c05e9dfbd901cbb6fa4` |

其他 6 个源文件的完整身份见 JSON。用 PowerShell 在工作目录运行下列命令，可验证全部源文件散列、片段偏移和引用；只读取本地文件，不执行打包 JS、不发请求：

```powershell
Set-Location D:\liuhecai
@'
const fs = require('node:fs');
const crypto = require('node:crypto');
const j = JSON.parse(fs.readFileSync('docs/evidence/feedback-contracts-static.json', 'utf8'));
const sources = new Map();
for (const s of j.sources) {
  const bytes = fs.readFileSync(s.file);
  const hash = crypto.createHash('sha256').update(bytes).digest('hex');
  if (hash !== s.sha256 || bytes.length !== s.bytes) throw Error('Source changed: ' + s.file);
  sources.set(s.file, bytes.toString('utf8'));
}
const ids = new Set();
for (const e of j.evidence) {
  if (ids.has(e.id)) throw Error('Duplicate evidence: ' + e.id);
  ids.add(e.id);
  if (sources.get(e.file).slice(e.charOffset, e.end) !== e.source) throw Error('Bad span: ' + e.id);
}
for (const api of j.contracts.api) for (const id of api.evidence) {
  if (!ids.has(id)) throw Error('Missing evidence: ' + id);
}
console.log(`PASS: ${sources.size} source identities; ${ids.size} exact source spans; ${j.contracts.api.length} API contracts`);
'@ | node
```

本次交付覆盖静态客户端契约所需问题：状态/分类、按钮权限、创建/回复/actions/read、附件、筛选/分页/归档、错误冲突处理、SSE 均已核对。仍未知：服务端完整 schema、read data、真实鉴权与可见性隔离、具体状态迁移、版本增长规则、幂等保存期限、搜索/排序算法、服务器附件校验、真实 SSE 心跳与事件投递。后续实现应把这些作为明确设计与本地验收项，不标称为已经复现的源站行为。
