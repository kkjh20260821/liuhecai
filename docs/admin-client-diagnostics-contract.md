# Windows 客户端错误日志契约（静态证据）

更新：2026-11-27。本文来自已保存的 `AdminWindowsErrorLogs` 发布组件切片，仅描述客户端消费的请求与字段，不证明源后台接口成功，也不把浏览器端诊断事件伪装成 Windows 客户端日志。

## 查询接口

组件构造的请求为：

```text
GET /api/admin/wechat-config/windows-error-logs?source=&keyword=&page=1
GET /api/admin/wechat-config/diagnostics?ownerUserId={ownerUserId}&traceId={traceId}
```

错误日志查询消费 `{items,total,page}`，每页 20 条；`source` 为空表示全部来源，`keyword` 最长 80 字符，用于账号、追踪编号、接口、版本或错误说明搜索。页面固定来源枚举：`MAIN_PROCESS`、`CHILD_PROCESS`、`RENDERER`、`IMAGE_READ`、`MESSAGE_SYNC`、`DEVICE_AUTH`、`AUTO_UPDATE`、`WORKSPACE_ATTACH`、`AUTO_RECONNECT`、`ACCOUNT_DISCOVERY`、`ACCOUNT_CONNECT`、`SESSION_LIST`、`WECHAT_LAUNCH`。

## 日志行字段

每条 `item` 至少消费：

| 字段 | 页面用途 |
| --- | --- |
| `id` | 行 key |
| `occurredAt` / `receivedAt` | 发生时间与服务器接收时间 |
| `username` | 绑定业务账号 |
| `deviceId` / `clientVersion` | 设备和客户端版本 |
| `source` / `errorCode` | 来源枚举和错误码 |
| `message` | 错误详情 |
| `occurrenceCount` / `lastOccurredAt` | 同类错误合并次数与最近发生时间 |
| `diagnosticContext` | JSON 字符串；页面解析 `traceId`、请求方法/路径、页面、耗时、HTTP 状态、服务器处理耗时、可用/总内存、客户端主进程内存 |
| `stack` | 已脱敏堆栈，折叠显示 |

关联诊断响应消费 `{items}`，每行使用 `at`、`kind`、`route`、`status`、`durationMs`、`mapperMs`、`outcome`。页面明确提示“最近 2,000 条采集记录”，不能把缺失记录解释为没有发生。

## 本地边界

当前 `POST /api/diagnostics/client` 只接受浏览器业务会话的脱敏请求事件，字段为 `traceId/route/page/method/status/durationMs/outcome/at/timings`，没有 Windows 日志所需的 `deviceId`、`clientVersion`、`source`、`errorCode`、堆栈或客户端资源快照。因此：

- 不注册上述管理员查询路由，不返回合成的空分页或伪造的客户端错误。
- 不把 `clientDiagnostics` 分区中的浏览器事件直接映射为 Windows 日志行。
- 拿到真实客户端发行包/桥接协议后，先补充受限上传 DTO、30 天留存、同类聚合、账号权限和下载脱敏日志包，再接入后台页面。

静态来源：`docs/evidence/source-assets/AdminDashboardView-DsqiYWN1.js` 的 `AdminWindowsErrorLogs` 区段（UTF-16 `[336643,341156)`）及 `docs/evidence/admin-contracts-static.json`。

## 诊断日志包列表

同一后台组件还构造：

```text
GET /api/admin/wechat-config/log-bundles?page=1&keyword=...
GET /api/admin/wechat-config/log-bundles/{id}/client
GET /api/admin/wechat-config/log-bundles/{id}/server
```

列表页固定保留文案“保留 30 天”，每页使用 `{items,total}`，搜索框按账号、账号编号或排查编号筛选。每条记录消费 `id`、`username`、`receivedAt`、`manifest.records`、`manifest.systemEventCount` 和 `manifest.problems[]`，并提供客户端 ZIP 与服务器 JSON 两个下载链接。`problems` 的静态代码包括当期开始时段缺失、无采集记录、写入失败/旧日志轮换、记录不完整、读取失败、系统事件不可用、会话记录缺失、容量/写入异常等；这些是日志包范围提示，不是业务失败结论。

本地目前没有客户端日志包上传、服务器快照生成或脱敏 ZIP/JSON 下载存储，因此上述三类路由保持未注册。拿到真实 host bridge 后，应先验证账号归属、30 天清理、下载权限和 ZIP/JSON 内容脱敏，再实现列表页。
