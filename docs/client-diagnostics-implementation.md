# 客户端诊断回传：实现与验证

源后台“Windows 错误日志”与“客户诊断日志包”列表、关联查询和 ZIP/JSON 下载字段的静态契约另见[客户端错误日志契约](./admin-client-diagnostics-contract.md)。本地浏览器 telemetry 不满足 Windows 日志 DTO，故本次没有伪造查询路由或成功数据。

更新：2026-11-26。本模块补齐已保存发布客户端使用的两个业务会话端点，不等同于 Windows/Android 客户端桥接或微信采集实现。

## 接口

- `POST /api/diagnostics/client`：接受登录/页面请求异常事件，返回 `accepted`、`acceptedEventIds`、`durableTraceIds`。
- `POST /api/diagnostics/image-export`：接受导出性能事件，返回 `accepted`、`acceptedIds`。

两个端点都要求业务会话；服务端使用当前会话账号作为归属，不信任 body 中的 owner/account 字段。请求只能包含 `events` 数组，单批最多 40 条，正文最多 256 KiB。事件中的路径、状态、时间、耗时、阶段和 metrics 均有格式/范围限制。

## 存储边界

实现位于 `backend/app/support/ClientDiagnostics.php`，路由在 `ApiController`。事件写入现有 `app_state` 的 `clientDiagnostics` 分区，每个账号最多保留 500 个去重事件，无新增数据库迁移。只保留必要的诊断字段，不保存请求正文、Cookie、Authorization、密码或上传内容；账号键在存储中使用 SHA-256。

重复事件返回同一回执并覆盖同一键，不增加记录数量。畸形事件、未知字段、越界时间/耗时和超大批次返回校验错误；匿名请求返回 `401`。

## 验证

```powershell
Set-Location D:\liuhecai\backend
php scripts/client-diagnostics-smoke.php
```

隔离 Webman HTTP 重放先在终端 A 启动专用 JSON 状态服务：

```powershell
$env:APP_HOST='127.0.0.1'; $env:APP_PORT='8897'; $env:DB_DRIVER='json'
$env:DFH_STATE_PATH=(Join-Path (Resolve-Path runtime).Path 'verification-client-diag-http.json')
$env:DEMO_ACCESS_CODE='local-demo-gate'; $env:DEMO_LOGIN='demo@example.test'; $env:DEMO_PASSWORD='ChangeMe_12345'
php windows.php
```

终端 B 设置相同的 `DB_DRIVER`、`DFH_STATE_PATH` 与 demo 登录环境变量，再执行 `php scripts/client-diagnostics-http-smoke.php http://127.0.0.1:8897`。隔离 HTTP **5/5**：匿名 POST 为 `401`；认证 client/image-export 回执匹配；重复事件不增存储行；畸形事件为 `422`。停止终端 A 后可删除本次 `verification-client-diag-http.json`（它不属于日常状态）。验证未触碰日常预览。

前端验证：`cd frontend && npm test`（137/137）与 `npm run test:client-diagnostics`（浏览器 1/1）；后者登录隔离 demo，在订阅读取返回合成 503 后确认 API 错误事件自动上传、身份/正文未进入 payload。单元测试另覆盖localStorage中的陈旧与未来时间戳清理、源站静态路由映射。`npm run build`（193 modules）通过。

JSON 模式无需迁移；MySQL 模式沿用 `app_state`。发布需同步 PHP 代码并完整重启 webman，前端不需重建；PHP lint 99 个 app 文件通过。

日常预览已部署：重启前状态备份为 `backend/runtime/preview-before-client-diagnostics-20261126.json` 与同名 `.security` sidecar；Webman `8896/health` 与前端 `5180` 均为 HTTP 200，匿名 `/api/diagnostics/client` 返回401。部署前后订单/业务员/反馈仍为 28/12/2，自动开奖保持关闭；打开的本地浏览器标签产生的诊断事件仅落入 `clientDiagnostics` 分区，不改变业务数据。

## 限制

Vue API 客户端已记录已登录会话中的失败/慢请求、运行时错误和未处理 Promise，脱敏后批量提交；切换账号时不会发送旧账号队列。仍未实现桌面客户端 `sessionEvidence` host bridge、持久化断线队列及 image-export profiler，也不提供后台诊断查询页面；这些能力不能由本端点覆盖宣称为完成。源站的精确留存周期、host API 和日志包格式仍未知。

