# 大富豪 0.2.2 微信后台收件接入与升级

## 从桌面版 0.2.1 升级

1. 先核对待补推及异常消息。从托盘完整退出，备份 Electron 用户目录下的整个 `wechat-delivery` 目录。备份含明文消息，请妥善保存。旧客户端保留在 `desktop/release/0.2.1`。
2. 确认服务端已部署本项目的 `WechatInboxService` 和 `WechatRecallService`，并支持 `recallTarget`。本次只更新桌面端。在已使用当前后端的环境，无需重新执行旧版后端补丁或变更 MySQL。早期后端见下方首次部署步骤。
3. 运行 `desktop/release/0.2.2` 中的安装版或免安装版。第一次确认微信身份时，客户端自动以事务升级该账号的本地队列表，保留游标、原有待发件、重试时间和异常行。切换消息来源后只显示和发送当前来源的队列。要补推其他来源的消息，重新连接对应来源和账号。
4. **回退前先退出新版并另存新版队列。** 旧版不能直接写入新版队列表。核对升级期间新增和未投递的消息，恢复升级前的整个 `wechat-delivery` 目录，再启动旧版。对缺失记录按原消息 ID 核对补投，避免同时运行两个版本。

## 首次部署与早期版本升级

1. 在旧版处理待发件，退出客户端并备份用户目录、服务端、MySQL 与业务状态。保留 0.1.6 和 0.2.0 发行版。历史收件、订单和旧成员绑定继续保留。旧成员的自动录单权限不会扩大到整个群。0.2.0 的队列文件和进度继续保留，缺少可验证群配置的待发件须人工核对。0.1.6 的旧 JSON 队列不自动导入。
2. 在维护时段暂停 API 和 worker 写入。将 `Dafuhao-0.2.1-backend-patch.zip` 按相对路径合并到项目根目录。若服务器有本地定制，请先比对 PHP 文件。增量包依赖现有 webman、vendor、业务配置及迁移 001 至 028。独立部署网页端时需另行构建并更新 Vue，桌面版已内置新界面。
3. 核对目标 MySQL 实例和库名。从项目根运行 `php backend/scripts/migrate.php`。确认 `029_wechat_watch.sql` 和 `030_wechat_salesperson_watch.sql` 已执行。重复执行应显示 SKIP。`wechat_watch_group` 记录发现信息，`wechat_salesperson_watch` 按业务账号、微信账号和业务员保存群 ID、监听起点、配置版本与开关。保留收件唯一约束。MySQL DDL 会隐式提交，回退时使用匹配的备份。
4. 为业务服务器和受信任的桌面进程分别设置相同的环境变量 `DFH_WECHAT_INGEST_KEY`。建议由管理员生成 32 字节随机值并以 64 位十六进制字符串交付。不要写入前端、安装包、仓库或聊天。重启 webman 和独立任务进程。确认当前期号、`openAt`、`drawAt`、业务权限和系统时钟正确。
5. 安装或运行 0.2.2。选择下列一种消息源，环境变量须在启动客户端前设置。改配置后从托盘退出再启动。登录业务账号，在「收件审核」点「开始采集」或「扫码连接」。未配置时显示「未配置消息源」。外部服务认证失败或心跳过期时检查来源状态。
6. 在「业务员」维护全名。每个名字对应一个同名微信群，无需填写群 ID 或绑定成员。回到「收件审核」查看匹配结果，点击业务员筛选收件和关联订单，结合「仅显示异常和重复」定位异常。确认群与业务员后，再按群开启自动录单。

## 匹配和录单

- `name` 和 `group_name` 去除首尾空白后精确匹配。主账号、删除和停用人员不参与。未发现群时等待带群名和真实群 ID 的消息。首次匹配的新消息会保留。业务员或群重名时暂停对应匹配。改名以来源返回的新群名为准，匹配关系改变后需重新开启自动录单。
- 新业务员默认开启监听。整群自动录单默认关闭，开启后群内所有人的合格文本归同一业务员。发送人昵称和 ID 仅供追踪。来源消息精度为秒，开启当秒保留人工审核，从下一秒开始自动录单。关闭再开启不会自动补录旧消息。
- 关闭窗口可驻留托盘。退出业务账号或更换服务器会停止原连接。完整退出后重新登录并开始采集。各群可独立暂停、恢复。扫码和回调可能缺少暂停期间的消息。

## 配置来源

| 环境变量 | 要求 |
|---|---|
| `DFH_WECHAT_PROVIDER` | 每个客户端实例选择 `sqlite`、`callback`、`car` 或 `gwpad` 之一 |
| `DFH_WECHAT_INGEST_KEY` | 客户端与服务端一致，至少 32 个 ASCII 字符。持有者可签发采集数据，只分发到受控终端 |
| `DFH_WECHAT_BUSINESS_ORIGIN` | SQLite 和回调必填。与客户端设置完全相同的规范化服务器源地址，不带末尾斜线、路径或 `/api` |
| `DFH_WECHAT_BUSINESS_ACCOUNT` | SQLite 和回调必填。`/api/auth/me` 中的业务账号 ID，区分于登录名 |
| `DFH_WECHAT_ACCOUNT` | SQLite 和回调必填。授权来源实际登录的微信账号 ID |
| `DFH_WECHAT_DB` | SQLite 明文消息库绝对路径。由外部授权程序维护，客户端只读 |
| `DFH_WECHAT_PORT`、`DFH_WECHAT_CALLBACK_KEY` | 回调端口 1 至 65535 和独立随机 Bearer 密钥，至少 32 个 ASCII 字符 |
| `DFH_WXAUTO_RESOURCES_DIR`、`DFH_WXAUTO_SERVICE_DIR`、`DFH_WXAUTO_LICENSE_CACHE` | 车载适配器使用的外部资源目录、服务目录和授权缓存路径，按现有部署设置 |
| `DFH_GWPAD_ACCESS_TOKEN`、`DFH_GWPAD_ACCOUNT_ID`、`DFH_GWPAD_BUSINESS_ORIGIN` | iPad 适配器使用的有效授权节点凭据、业务账号 ID 和业务源地址 |

本机来源的实际登录和心跳由提供方维护，不能仅凭安装桌面版获得微信登录。扫码来源需要对应服务和手机本人确认。外部服务、授权缓存和节点凭据均未随包分发。如二维码过期或节点掉线，停止后重新扫码。每次只连接一个微信账号，可同时启用多个群。

## SQLite 明文表

由授权提供方创建和写入独立的 SQLite 数据库。生产端持续更新已核实身份的心跳，建议每 20 秒一次。时间采用 Unix 秒，允许的心跳偏差为 60 秒。离线写入 `online=0`，不要用定时伪造心跳替代真实登录状态。

```sql
CREATE TABLE wx_identity (
  wx_account TEXT PRIMARY KEY, online INTEGER NOT NULL, heartbeat INTEGER NOT NULL
);
CREATE TABLE wx_messages (
  seq INTEGER PRIMARY KEY AUTOINCREMENT,
  wx_account TEXT NOT NULL, group_id TEXT NOT NULL, group_name TEXT NOT NULL DEFAULT '',
  sender_id TEXT NOT NULL, sender_name TEXT NOT NULL DEFAULT '', msg_id TEXT NOT NULL,
  msg_time INTEGER NOT NULL, msg_type INTEGER NOT NULL, content TEXT NOT NULL
);
CREATE INDEX wx_messages_by_group ON wx_messages(wx_account, group_id, seq);
```

`seq` 使用单调递增的正整数，不能回绕、重用或超过 9007199254740991。按微信账号和群分别读取 `seq > 上次游标`。首次在确认微信身份时保存该账号当前最大 `seq`，只用已有记录的群名和 ID 发现群，不导入历史正文。新业务员另外核对监听开始时间。每条新消息需要携带准确的 `group_name`。暂停和停止群都保留游标和待发件，重新启用时补收仍存在的记录。提供方删除旧数据或更换为从 1 开始的新库会影响补收。消息写入本地队列和游标推进使用同一事务。

## 撤回消息

`msg_type` 为 `10000` 时，事件自身的 `msg_id` 必须与原消息编号不同。回调使用 `recallTarget`，SQLite 来源可增加可空列 `recall_target TEXT`，也兼容 `recallTarget TEXT`。两列并存时优先读取 `recall_target`。旧表无需改动即可收件。若添加列，请同步更新来源程序的 INSERT 列清单并重启采集。

原消息编号必须为十进制字符串，范围为 `1` 至 `18446744073709551615`，不接受前导零、浮点数或 JSON 数字。普通消息忽略撤回目标。目标无效或缺失时不会自动撤销订单。自动处理还要求同一账号和群、有效的监听配置、权限及可撤销的订单状态。可对照原收件、撤回事件及订单的撤销原因核验。请按原消息、撤回事件的先后顺序投递，客户端只能保持已经入队的顺序。

## 本机事件回调

仅在启动回调来源后监听 `127.0.0.1`。授权提供方向 `http://127.0.0.1:<端口>/wechat/events` 发送 POST，使用 `Authorization: Bearer <独立回调密钥>` 和 `Content-Type: application/json`，不接收带 Origin 的浏览器请求。先发空消息心跳，等待界面确认身份后投递带真实群名的新消息。下例表示字段形式，时间须由提供方实时填写。

```json
{
  "wx_account": "wx_self",
  "online": 1,
  "heartbeat": 1797200000,
  "messages": [{
    "wx_account": "wx_self", "group_id": "g01@chatroom", "group_name": "测试群",
    "sender_id": "wx_member", "sender_name": "测试成员", "msg_id": "9223372036854775807",
    "msg_time": 1797200000, "msg_type": 1, "content": "收件测试"
  }]
}
```

- 空心跳传 `messages: []`。离线发送相同账号和 `online: 0`，不夹带消息。持续心跳规则同 SQLite。
- 每批最多 1000 条且不超过 2 MiB。每条 `wx_account` 须匹配顶层账号。群 ID 需要 `@chatroom` 后缀，前缀限 1 至 55 位英数字、点、短横线和下划线。账号和发送人 ID 限 1 至 64 位英数字、点、短横线、下划线和 `@`。必须提供个人发送人 ID。名称最多 128 字符。
- `msg_id` 为原始正无符号 64 位整数的十进制字符串，禁止转为 JS 浮点数。`msg_time` 为原消息 Unix 秒，重推不能改写。仅 `msg_type=1` 的非空文本可自动处理，正文限 20000 字符。图片、语音和撤回事件使用提供方相应的非文本正整数类型，不变更订单。
- HTTP 204 表示批次已处理，符合监听条件的消息已持久化。未匹配、暂停、重名和早于监听起点的消息被过滤，不阻塞同批有效消息。业务收件和最终录单另查回执。503 表示批次未接受，可能是全局暂停、容量不足或业务连接未就绪。提供方应保留原始消息并退避重试。400、403、409、413、422 分别检查格式和心跳、认证、账号、体积、批次结构。断线或超时未获确认也要按原 ID 重投。

## 运行与异常处理

- `GET /api/wechat/groups?wx_account=...` 返回业务员监听目录、匹配状态、统计和配置版本。`POST /api/wechat/groups/discover` 使用与入站相同的签名，提交 `wx_account`、`startedAt` 和 `rooms` 中的真实 `group_id`、`group_name`。服务端核对当前账号内的有效业务员和群名唯一性。
- `PUT /api/wechat/groups` 使用 `wx_account`、`salespersonId` 和 `mode` 调整单群监听。批量用 `all:true` 和 `mode`。整群开关提交 `autoSubmit`、当前 `group_id`、`generation` 和业务员、微信账号。入站附带 `watchGeneration` 和 `watchOwner`，旧成员绑定不会改变新消息归属。
- 主进程将每条原始 JSON 提交到 `POST /api/wechat/ingest`。签名头为 `X-Wx-Source`、`X-Wx-Time`、`X-Wx-Signature`。使用密钥对业务账号 ID、来源、Unix 秒、原始 JSON 以 LF 拼接的 UTF-8 字节做 HMAC-SHA256，输出小写十六进制。时间偏差限 90 秒。来源值为 `sqlite`、`callback`、`ipad` 或 `car`。只通过可信业务服务器和受控电脑传递数据。无来源的手工导入只用于人工审核。
- Electron 用户目录 `wechat-delivery` 下使用 SQLite 按服务器、业务账号、微信账号分文件保存。队列包含明文，请限制目录访问和备份权限。每个来源的待补推队列默认上限 20000 条，满时停止继续接收并提示，不会删旧消息。网络或回执异常会保留待发件，同群后续消息等待前一条重试，其他群可继续投递，恢复连接并重新启用原群后补推。存在格式错误或同 ID 内容冲突时，异常行单独计入「待核对」，界面展示最近 10 条，不自动改写或删除。异常记录仍占用磁盘，请定期核查。扫码来源及未实现持久重投的回调可能缺少离线或暂停时的消息。
- 业务端按业务账号、微信账号、群 ID、原消息 ID 幂等。仅明确开启整群自动录单且匹配有效的文本消息可自动录单。需要采集和自动处理权限，自动解析沿用地区识别，缺省彩种为澳门。自动处理检查开盘时间、消息时间、当前期次和封盘状态。任务执行时复核绑定、权限和期次。
- `PENDING` 等待审核，`QUEUED` 等待录单，`RECORDED` 已录单，`FAILED` 失败，`IGNORED` 已忽略或未匹配。用「仅显示异常和重复」定位失败记录。解析或业务校验失败时人工核对绑定、原文和期次，再预览及确认。确认前要检查预览中的目标期号，尤其是跨期消息。最终查看收件详情的 `orderIds` 并在订单表核对。HTTP 成功或队列清空本身无法证明录单成功。

## 实机验收与回退

在授权测试账号、测试群和隔离订单环境联调。本人完成扫码并对照微信身份。先关闭自动开关，核对不同群和发送人的消息。再开启指定群的自动录单，隐藏到托盘后发送不同编号的测试文本，核对每条收件、订单编号和业务员。断网、恢复和重启后比对发送端原始 ID，检查漏收及重复。确认未启用群、停用业务员、跨期、权限失效和非文本都没有生成自动订单。

真实扫码、真实群投递和正式 HTTPS 环境均待验收。需要回退时，先停采集、停止写入并保存升级后新增的订单和收件，核对差异后按备份恢复兼容的服务端和数据库。保留各版本的队列副本，避免旧版和新版同时投递。恢复后启动与备份匹配的旧版并核对订单。
