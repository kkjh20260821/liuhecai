# 业务员目录及数据中心汇总增量

2026-11-28侧栏结算回读已接通：源形状`GET /api/bets/settlements`、正负金额、待结算/空账区分、SSE自动更新、断网保留上次值、彩种/账号与迟到响应隔离；服务29、MySQL9、网页3/3、原侧栏6/6、通知回归1/1、单元167/167、203模块构建通过。日常37业务键及28单/12业务员/2反馈保持，无新增DDL。[代码、语义与运行](./sidebar-settlement-implementation.md)。

本轮范围：修复已确认的业务员列表协议、前端 API 解码和数据中心金额语义。源站依据为 `evidence/source-business-read-2026-11-26.json`；本轮桌面浏览器重新连接仍返回 `GetCursorPos: 拒绝访问`，没有新增源站视觉验收。

## 实现

- `backend/app/controller/ApiController.php`：业务员列表为裸数组、不含内置 manager；详情/编辑及管理员补货接口保留。列表目前仍返回本地扩展资料字段，新增本地业务员 ID 仍是字符串。
- `frontend/src/domain/salesDirectory.js`、`state/salespeople.js`：兼容裸数组/旧包装，统一字符串 ID，严格验证数据，侧栏合成 manager。请求代次与账号 owner 隔离保留；失败时保留已有选择与记录。
- `frontend/src/domain/apiResponse.js`、`api.js`：支持 `0`/`"0"`；显式 null 不回落为整个 envelope；无效 JSON、畸形成功包和非成功 code 抛错。
- 数据中心带 `allSalespeople` 的 summary 复用既有 `DataCenterService` 的严格范围与精确金额读模型。八行中的 `recordedAmount` 为已录注额，`grossAmount/replenishmentAmount/netAmount` 和盈亏未知时为 null；不是源站占成后财务计算。本地日志金额另放 `localReplenishmentAmount`，不冒充源站正式补货金额。省略该参数的旧聚合对象暂保留原实现。
- `order-table.spec.js`：午夜用 `setFixedTime` 固定 Date，避免登录耗时越过日期；刷新请求仍必须沿用弹窗打开当天，账号变化必须关闭并忽略旧响应。

原删除测试失败时 trace 中 DELETE 的 `route.fetch()` 尚未返回，不能据此断定产品删除逻辑错误。独立重跑和原五项侧栏回归通过；本轮没有延长断言等待或修改删除业务逻辑。

## 运行与验证

先依照 [部署手册](./deployment.md) 完成 PHP/Node 依赖。浏览器套件共享 5174/8789，必须顺序执行；它们自动创建隔离状态，不能与其他浏览器测试并发启动。

```powershell
Set-Location D:\liuhecai\frontend
npm test
npm run build
npm run test:sidebar
npm run test:order-table
npm run test:accounts
npm run test:dashboard

Set-Location D:\liuhecai\backend
php -l app/controller/ApiController.php
php -l scripts/smoke.php
php scripts/data-center-smoke.php
```

`scripts/smoke.php` 会写入业务数据，只能对隔离 HTTP 实例运行，不可指向日常 8896。在上述浏览器套件全部结束后运行：

```powershell
Set-Location D:\liuhecai
python tools/verification/run-isolated-business-smoke.py
```

运行器先确认 8789 空闲，再创建独立服务和 `runtime/verification-browser-*` 状态；为封盘测试传递同一状态路径，执行 `php scripts/smoke.php http://127.0.0.1:8789`，最后停止它创建的具体进程并核对日常业务内容。输出为 `docs/verification/business-directory-http-2026-11-26.txt`。

本轮日志位于 `docs/verification/*directory-2026-11-26.txt`、`dashboard-summary-2026-11-26.txt`、`directory-unit-2026-11-26.txt` 和 `data-center-service-2026-11-26.txt`。最终结果：前端单元 **121/121**，生产构建 **174 模块**；侧栏浏览器 **6/6**、订单表 **10/10**、账号隔离 **3/3**、数据中心 **10/10**；数据中心服务 **35/35**、隔离 Webman HTTP **77/77**、修改 PHP 文件 lint 通过。

侧栏另一个偶发测试失败已用 trace 定位：菜单可见与开始点击时 URL 仍为 `/sales?salesperson=1`，随后才跳转 `/issues` 并触发正常关菜单。测试已等待目标 URL 和页面挂载，产品逻辑未改；脱敏时序见 `verification/sidebar-navigation-race-2026-11-26.json`。账号移动端测试同时修正了上一轮文案同步后仍查找旧“搜索”按钮的过期选择器，仍验证查找、备注与组织信息。

## 部署边界

日常预览 `http://127.0.0.1:5180` → `8896` 已更新，后端 PID 26200（历史值，操作前重新核对）。重启时在内存保留原进程环境；资金演示原变量未设置且 `.env` 无启用配置，仍为关闭。备份为 `backend/runtime/preview-before-sales-directory-20261126.json`，原 **28 单 / 12 业务员 / 2 反馈**及 12 个业务键内容核对一致。认证后 GET 验证目录为 11 个真实业务员、无 manager，summary 八行与规范读模型一致、旧期返回409。

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-sales-directory-preview.mjs
```

证据：`docs/verification/sales-directory-preview-http.json`。前端自行补入 manager 后仍显示原有全部业务员；列表协议变化没有删除后端管理员资料。

本轮无数据库迁移或 seed。发布完整前端构建与 PHP 控制器并重启后端；旧对象列表的前端兼容保留。回退代码需成套回退前后端，保留当前业务数据；备份只用于灾难恢复，不因代码回退覆盖后续合法业务。

完整清单见 [页面结构](./site-inventory.md) 和 [覆盖矩阵](./feature-coverage-matrix.md)。本轮不覆盖支付/结算/OCR/微信客户端或其他角色的源站真实写入行为，不将局部测试通过算为全站等价完成。
