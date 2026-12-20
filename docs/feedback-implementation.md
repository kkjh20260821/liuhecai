# 意见反馈模块交付

本轮实现基于 [反馈页面与契约清单](./feedback-analysis.md)。2026-11-26 对源站页面及新建反馈表单完成只读复核，未发送反馈。下述成功写入、管理处理和权限验证均针对本地复刻实例，不代表已实测原站非空工单。

## 页面与代码

- 用户 `/feedback`：五张状态卡、搜索/未读、分页、双栏会话、内嵌发布表单、私密截图预览/下载、回复、确认解决、重新打开。
- 本地管理员入口 `/dfh-control-75d3957c717019e8` → 意见反馈：查看接收范围内工单、开始处理、回复并标记待确认、填写原因关闭、恢复处理、归档/还原/删除。
- `frontend/src/components/FeedbackCenter.vue` 复用两端流程；`frontend/src/feedback.css` 提供桌面及窄屏布局。反馈页不再显示彩种/开奖条。
- `backend/app/support/FeedbackService.php` 实现权限、会话、状态流转、请求防重、已读版本、列表筛选、附件和批量整理；`ApiController.php` 接入业务与管理端路由。

## 本地明确采用的规则

| 操作 | 执行者和前置状态 | 本地结果 |
|---|---|---|
| 创建 | 已登录业务账号 | OPEN，记录初始消息 |
| START | 接收管理员，OPEN | PROCESSING |
| 普通回复 | 所有未关闭工单的双方 | 管理员回复或用户补充 CONFIRM 工单后进入 PROCESSING；用户补充 OPEN 保持 OPEN |
| markProcessed 回复 | 接收管理员，未关闭 | CONFIRM |
| RESOLVE | 发起用户，CONFIRM | CLOSED |
| REOPEN | 发起用户，CLOSED | PROCESSING |
| ADMIN_CLOSE | 接收管理员，非 ADMIN_CLOSED；原因 1–300 字 | ADMIN_CLOSED |
| ADMIN_REOPEN | 接收管理员，ADMIN_CLOSED | PROCESSING |
| ARCHIVE / UNARCHIVE | 接收管理员，只有已结束工单可归档 | 改变管理列表位置；不改变业务状态，用户记录仍可见 |
| DELETE | 接收管理员，已经归档 | 逻辑删除；双方详情和截图即时不可读 |

重开已归档工单会自动回到管理员当前列表，并增加整理版本。重开的具体目标状态、普通回复如何影响状态、版本增量均是本地设计选择，原站客户端无法证明这些服务端细节。原站删除文案称永久删除；本地保留受保护的软删除状态和附件，尚未实现物理清理策略。

工单 `version` 每增加一条正文或状态事件增加 1。`organizationVersion` 在归档、还原、删除及重开自动还原时增加。已读只推进到已存在版本，不增加工单版本、不倒退。未读统计为未读工单数量；管理端活动统计不含归档，业务端保留本人归档记录。

`requestId` 在同一身份下唯一；相同请求重试不追加消息、不重复整理。不同内容复用同 ID 返回 409。批量操作同时检查全部工单的两个版本，任一项失败则整批不提交。重试成功返回当前权威详情。

## 接口与存储

接口族见 [静态契约](./feedback-analysis.md#http-契约)：业务 `/api/feedback`，管理 `/api/admin/feedback`，包含 overview、list、detail、replies、actions、read、attachments、events、organize。创建只允许业务账号；财务访客不能进入反馈。列表和详情不返回内部会话、文件路径、接收权限或请求摘要。

`GET /events` 接受 `Accept: text/event-stream` 时保持 SSE 连接，发送 `ready` 和 `feedback-changed`，ID 为按身份过滤的不可逆 revision；普通 JSON 请求仍返回 `{revision}`，供诊断与原有回归使用。前端使用 fetch + ReadableStream，只根据通知重新读取有权限的列表/详情，不从事件 payload 合并数据。150 ms 合并刷新；隐藏页面暂缓，恢复可见后补读；提交中保留刷新标记，有草稿时只更新列表并提示新消息。

`FeedbackStream.php` 使用 Workerman 定时器，每秒核对会话与可见数据版本、每 15 秒发送心跳，5 分钟轮换连接；这些是本地设计参数，未实测源站服务端参数。退出、设备撤销、过期或管理角色失效会结束旧流。连接关闭时清理定时器，慢连接缓冲区满时关闭。前端 65 秒无数据中断重试，使用 1/2/4/8/16/30 秒退避；401/403 停止重连。使用 HTTP chunked 编码，避免代理传来的 `Connection: close` 提前关闭事件响应。当前支持多个业务身份和单管理员演示模型；工单、事件 revision 与附件按 `ownerAccountId/assignedAdmin` 授权。

截图仅 PNG/JPEG/WebP，每条最多 3 张，每张不超过 5 MiB。后端检查 Base64、实际 MIME、图片尺寸和文件名，校验 SHA-256 后鉴权返回，带 `private, no-store` 与 `nosniff`。附件文件名不参与存储路径。默认存于 `backend/storage/feedback-attachments/`，不能放入 `public/`；可用 `DFH_FEEDBACK_STORAGE` 指定私有目录。Workerman 和 Nginx 请求上限同步为 24 MiB，反馈应用上限 22 MiB，以容纳三张截图的 Base64 JSON。

`JsonStore::upgrade()` 将旧中文状态和分类转换为枚举，保留标题、正文、旧回复与时间，补入原始消息、身份和版本。升级不清除订单、业务员、钱包或旧反馈。

`004_feedback_workflow.sql` 增加五张规范化目标表：`feedback_ticket_metadata`、`feedback_message_metadata`、`feedback_reads`、`feedback_attachments`、`feedback_request_receipts`。现共有 29 张规范化目标表，连同 `app_state/schema_migrations` 共 31 张。**运行时仍使用 JSON 或 MySQL app_state 保存反馈元数据，规范化表只完成结构与约束设计。** 图片在私有文件目录，数据库事务失败会清除当次写入文件；进程崩溃可能留下未引用文件，未加入自动回收。

## 重放与验证

在后端终端启动隔离实例，环境变量仅对该终端及其子进程有效：

```powershell
Set-Location D:\liuhecai\backend
$env:APP_PORT='8788'
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-feedback-20261124.json'
$env:DFH_FEEDBACK_STORAGE='D:\liuhecai\backend\runtime\verification-feedback-files-20261124'
php windows.php
```

另开终端，设置同样的 `DB_DRIVER/DFH_STATE_PATH/DFH_FEEDBACK_STORAGE` 后运行：

```powershell
Set-Location D:\liuhecai\backend
php scripts/feedback_smoke.php http://127.0.0.1:8788
php scripts/smoke.php http://127.0.0.1:8788
Set-Location D:\liuhecai\frontend
npx playwright test -c playwright.feedback.config.js --reporter=line
npm test
npm run build
```

专用反馈 HTTP 测试会重置该隔离 JSON 状态；不得把它指向日常预览状态。浏览器测试独立运行，不需要先启动 8788：配置自动启动并关闭 `5174 → 8789` 的 Vite/webman，`browser-server.php feedback` 每次生成新的 `runtime/verification-browser-feedback-*.json` 和专用附件目录。使用本机 Edge，无源站访问；测试数据保留用于排查。两个浏览器配置共用 5174/8789，须顺序执行。

已观察结果：反馈 HTTP **163 项通过**；实际接受 **20,971,887 字节**的 JSON 请求（三张各 5 MiB），下载逐一校验长度及 SHA-256。原有业务 HTTP 回归 **65 项通过**。独立 MySQL 8.0.43 的 `004` 首次 APPLIED、再次 SKIP；规范化约束与跨连接工单/幂等/已读/事务回滚验证 **16 项通过**。MySQL 测试恢复原状态，临时实例已关闭，原有 MySQL80 服务未改动。

浏览器验证现覆盖 5 条流程：工单与附件完整生命周期、窄屏与失败保留草稿、与源站可见文案对照的三种分类/60 字标题/1200 字描述/最多三张图片配额、成功响应丢失后的幂等重试，以及 SSE 连接失败恢复/实时状态/草稿保护/退出失效。2026-11-26 最近一次 `npm run test:feedback -- --reporter=line` 为 **5/5**（34.9 秒）。原有单元测试 13 项、生产构建通过。历史专项证据位于 `docs/verification/feedback-browser-tests.txt`、`feedback-smoke.txt`、`feedback-business-regression.txt`、`feedback-mysql.txt` 和 `feedback-migration-*.txt`。

## 部署与备份

安装依赖、Windows/Linux 运行方式沿用 [部署文档](./deployment.md)。MySQL 模式先执行 `php scripts/migrate.php`，再重启 webman；JSON 模式启动时自动升级旧反馈。PHP 需要 `fileinfo` 与图片信息函数支持（标准 PHP 图片元信息功能，无需 GD 解码）。

备份必须同时包含状态数据库/JSON与私有附件目录，并保留一致的时间点。恢复到旧代码前，应恢复升级前状态备份；升级后的结构不应交给旧反馈代码继续写入。测试附件与业务附件使用不同目录，避免恢复时混入。
