# 解析规则定时生效：代码、部署与验证

更新时间：2026-11-27。仅网页端及 webman 运行层；源站提供了生效时间字段，本文件描述本地实现语义，不将其当作源后台成功写回证据。

## 页面与接口

管理员「规则配置 → 新建/编辑规则」中的生效时间按浏览器本机时区填写，Vue 保存为含 `Z` 的 ISO 时间。留空随版本发布生效；设定未来时间不会绕过草稿、金标和发布步骤。

已有 `POST /api/admin/parser-rules/rules`、`PUT /api/admin/parser-rules/rules/{id}` 的 `effectiveTime` 字段继续使用，无新接口或数据库迁移。例：`2030-01-01T08:00:00.500+08:00` 与 `2030-01-01T00:00:00.500Z` 指向同一时刻。前后端拒绝非法日历日期、缺时区、24点、闰秒及超出 ±14:00 的时区，不会将 2 月 30 日自动纠正为 3 月。

## 执行与历史

- `ParserRuleRuntime` 的 `literal-mapped-runtime-20261127-v4` 使用毫秒精度时间比较；未到时间的规则不参与替换、拒绝词或复核词检查。停用规则始终不参与执行。
- 完整草稿能力诊断仍检查所有启用规则，未来别名冲突也不能通过发布门禁。生产运行只诊断当前激活集合，避免未来规则提前干扰现行解析。
- 不可变 `snapshotHash` 保持不变；当前激活规则 ID 集合的 `activationHash` 进入 parser identity、预览校验、trace 校验、工作台刷新签名及显示版本。时间自然越过边界时，不修改已发布快照或历史订单。
- 每次解析与任务阶段共用一次采样时钟，防止执行规则与返回的身份分属边界两侧。`PENDING/PROCESSING/PREVIEW` 任一阶段跨边界均拒绝入账并要求重新预览；成功回执仍按原幂等键重放。
- 金标按运行时刻试算，绑定当前草稿的激活集合；生效状态改变后 GET 不再返回可复用的旧金标，发布必须重新运行金标。金标不会自动预演所有未来时刻，管理员仍应维护覆盖实际业务原文的案例。
- 整期回归作业保存 `parserAt`。重启后继续使用创建时的发布快照及激活时刻；生产激活集合已改变时，历史结果标为 `STALE`，不能作为当前通过或人工验收依据。单次批量试算使用相同时钟。
- `_parserRuntimeNow` 只存在于内部传给解析器的临时数组；HTTP 不接受该参数，根业务状态不保存它。

## 模块代码

| 文件 | 职责 |
|---|---|
| `backend/app/support/ParserRuleRuntime.php` | 严格日期解析、毫秒边界、激活集合与固定时钟 |
| `backend/app/support/ParserRuleConfig.php` | 发布身份附加 activationHash |
| `backend/app/support/QuickTraceService.php` | trace 版本与校验证据 |
| `backend/app/support/QuickTaskService.php` | 队列接收、阶段与解析使用同一时钟；跨边界拒单 |
| `backend/app/support/AdminParserService.php` | API 校验、旧金标失效与当前阶段试算 |
| `backend/app/support/AdminRegressionService.php` | 创建时钟持久化、重启回放与过期结果 |
| `frontend/src/domain/adminParser.js` | 表单时间严格校验和 UTC 转换 |
| `frontend/src/components/AdminParserRules.vue` | 本机时区表单及提示 |

## 可复现验证

工作区根目录为 `D:\liuhecai`。以下服务测试均使用独立临时状态，无源站写入或日常预览数据修改。

```powershell
Set-Location D:\liuhecai\backend
php scripts/parser-scheduling-smoke.php
php scripts/parser-rule-runtime-smoke.php
php scripts/admin-parser-smoke.php
php scripts/admin-regression-smoke.php
php scripts/quick-task-smoke.php
```

实际结果：定时专项 **41/41**、运行时 **109/109**、管理规则 **101/101**、案例回归 **121/121**、快捷队列 **18/18**。定时专项不使用 sleep，通过固定内部时钟验证毫秒边界、三个持久队列阶段、携带/不携带预览、独立实例续跑、金标失效及历史案例结果。

```powershell
Set-Location D:\liuhecai\frontend
npm run test:admin-parser -- --reporter=line
npm run test:admin-regression -- --reporter=line
Set-Location D:\liuhecai
python tools/verification/run-normalized-business-mysql.py --suite admin-parser
```

规则浏览器 **13/13**（新增本机时间到 UTC 保存、未来不命中/过去命中），案例浏览器 **10/10**；MySQL **29/29**，含独立连接、新 PHP 进程毫秒回读及跨生效边界拒单。专用 MySQL 8.0.43 使用独立 datadir/端口 33307，22 个迁移重放全 SKIP、77 张表、0 个残留触发器，验证后已关闭；未使用生产库。SQL 中直接布置的发布快照仅用于隔离持久化测试，发布门禁另由真实管理服务和浏览器测试验证。

原始证据：`docs/verification/parser-scheduling-service-2026-11-27.txt`、`parser-runtime-2026-11-27.txt`、`parser-scheduling-admin-regression-2026-11-27.txt`、`admin-parser-mysql.txt` 和 `admin-parser-mysql-summary.json`。

最终前端日期校验后单元 **138/138**、生产构建 **193 modules**、定时表单定向浏览器 **1/1**；PHP 应用/配置/脚本/support及两个启动文件语法检查 **227/227**。案例模块独立 MySQL 同步重跑 **40/40**，副实例已关闭。相关输出见 `parser-scheduling-frontend-unit-2026-11-27.txt`、`parser-scheduling-build-2026-11-27.txt`、`parser-scheduling-php-lint-2026-11-27.txt`、`admin-regression-mysql.txt`。

## 部署与回退

配套部署上述 PHP、Vue 源码和新构建的 dist；无新迁移，已有 MySQL 001–022 结构继续使用。确认快捷/图片/回归队列空闲后，备份业务状态、`.security` 目录及私有原图，再完整重启 webman；不要重新 seed 或替换已有数据。Windows 使用 `php windows.php`；Linux 使用 `php start.php restart -d`。

运行时版本升级会使旧预览、旧未完成任务及旧回归作业失效，需要重新预览/创建作业，不能把它们静默升级到新规则。回退需配套恢复此前前后端发行代码，保留已经提交的订单与不可变快照；不能仅修改运行时版本字符串或恢复过期状态文件。

本地预览已更新：`http://127.0.0.1:5180` → webman `8896`。更新前使用 PHP 的排他状态锁确保没有截断中的写入，保留原进程环境，仅重启8896；8787旧实例未改动。备份 `backend/runtime/preview-before-parser-scheduling-20261127-095402.json` 及同名 `.security`，重启证据 `docs/verification/parser-scheduling-preview-restart.json`。只读登录/GET/登出核对 `admin-parser-preview-http.json` 和 `admin-regression-preview-http.json` 证实运行时v4已提供、39个非认证状态键及28单/12业务员/2反馈保持；没有在预览中创建定时规则或测试单。
