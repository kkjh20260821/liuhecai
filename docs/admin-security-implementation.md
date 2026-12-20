# 安全配置、限流与流量监控：实现与交付

更新：2026-11-27。本文记录本地重建实现，不表示源站的后端算法或规则已被证实。

## 范围与页面结构

本模块对应后台「安全配置」工作台：实时 API 流量、流量历史、安全态势与地区地图、规则草稿/发布/回滚。与源界面实现一致的桌面/手机结构，以及指标卡明细、事件主体调查、筛选、排序、趋势、地图交互均纳入前端。系统资源诊断、微信运行和每日订单统计是独立模块，不属于此页面。

页面结构、源端请求字段、静态证据边界及逐项功能清单见[编码前契约](./admin-security-contract.md)；完整组件和字段取证见 `docs/evidence/admin-security-static.json` 与 `docs/evidence/admin-security-fields-audit.md`。

## 实现位置

- Vue 页面/图表/规则操作：`frontend/src/components/AdminSecurityConfig.vue`、`frontend/src/components/AdminSecurityMonitor.vue`、`frontend/src/components/SecurityWorldMap.vue`。
- 规则、DTO 校验、统计与轮询域逻辑：`frontend/src/domain/adminSecurity.js`；地图静态数据位于 `frontend/src/data/security*`。
- Webman 接口：`backend/app/controller/SecurityController.php`；每个请求经 `backend/app/middleware/SecurityMiddleware.php` 做准入与完成统计。
- 规则服务、独立存储、身份/IP、进程资源、入口日志与地理查询：`backend/app/support/SecurityService.php`、`SecurityStore.php`、`SecurityIdentity.php`、`SecurityTraffic.php`、`SecurityProcess.php`、`SecurityEdge.php`、`SecurityGeo.php`。
- 路由由 `backend/config/route.php` 注册 `/api/admin/security-config`；统一 middleware 在 `backend/config/middleware.php` 启用。
- MySQL 增量结构：`backend/database/migrations/019_security_runtime.sql`，表为 `security_control` 和 `security_records`。JSON 开发模式使用与业务状态分离的 `.security` sidecar；MySQL 使用独立安全事务，不修改 app_state 或规范化业务表。

## API 与状态语义

| 方法 | 路径 | 作用 |
|---|---|---|
| GET | `/api/admin/security-config/rate-limits` | 读取当前草稿、发布版本和历史版本 |
| PUT | `/api/admin/security-config/rate-limits/draft` | 以 `expectedRevision` 保存规则草稿；需带 `requestId` |
| POST | `/api/admin/security-config/rate-limits/publish` | 发布已保存草稿；需带 `expectedRevision`、`requestId` |
| POST | `/api/admin/security-config/rate-limits/rollback` | 按 `targetVersion` 回滚并发布为新的递增版本；带 revision 与 requestId |
| GET | `/api/admin/security-config/monitor` | 读取已收集的拦截/观察命中和 IP 位置状态 |
| GET | `/api/admin/security-config/traffic` | 读取实时 API、网站入口、worker 资源和历史采集状态 |
| GET | `/api/admin/security-config/traffic/history?minutes=...` | 读取 15 分钟至 7 天的分钟汇总 |

类别为 GLOBAL/AUTH/WRITE/PARSE/WECHAT/ADMIN/READ/OTHER，主体为 IP/ACCOUNT，模式为 OBSERVE/ENFORCE/DISABLED。每分钟 1–100000、突发容量 1–10000、并发 0–1000；类别与主体组合唯一、最多 16 条且至少保留 1 条。草稿不会立刻改变线上规则。丢失响应可用原 requestId 重试；相同编号不能用于不同请求。revision 冲突不覆盖另一管理员的新版本，页面保留本地编辑供用户核对。

本地执行使用连续补充 token bucket 与在途请求计数；它是本实现的明确策略，不是源服务算法证据。观察命中继续放行并记录，拦截命中返回 429/Retry-After，停用规则放行。健康检查不进入业务请求计数；管理恢复入口只对已验证的超级管理员豁免业务规则。SSE 并发 lease 保持到连接关闭后再释放。未认证请求不构造账号主体；仅可信代理配置可影响客户端 IP 解析。

API 统计范围为进入 Webman middleware 的应用 HTTP 请求，不包括 CDN/Nginx 静态资源/TCP 开销。路由以模板维度记录，不存原始查询、请求正文、Cookie、Authorization 或密码。外部 Nginx 入口统计需显式设置 `SECURITY_EDGE_LOG_PATH`，未配置时显示不可用，不用 API 数值冒充入口流量。离线地理数据库可用 `SECURITY_GEO_PATH` 指定；无命中保留未知或内网状态。`SECURITY_TRUSTED_PROXIES` 为空时仅信任 TCP 对端，`SECURITY_ALLOWED_HOSTS` 可选限制受认可 Host。资源字段说明 PHP 当前 worker 口径；没有连接池观测值时数据库等待为 null，而不是 0。

缺失采样和采集停机区间保留为未知，不补成零。实时面板无样本时显示「尚未采样」和破折号；读取错误保留最后一次成功快照并提示过期。前端轮询仅在页面可见时运行，4 秒超时、迟到响应隔离；卡片明细分页与来源主体列表上限彼此独立。

## 部署与运行

遵循[项目部署说明](./deployment.md)配置 PHP 8.1+、Node 22+ 与 Webman。开发预览可使用项目既有 Windows 命令：在 `backend` 运行 `php windows.php`；在 `frontend` 运行 `npm ci`、`npm run dev -- --host 127.0.0.1`。Vite 通过 `/api` 代理到 Webman；不要代理或写入原站。

JSON 本地模式无需新建表。MySQL 部署需先备份数据库，使用迁移账号在 `backend` 执行 `php scripts/migrate.php` 应用 `019_security_runtime.sql`，然后用应用账号及 `DB_DRIVER=mysql` 启动/重启 Webman。不要直接修改已应用的迁移，不要对日常或生产业务库运行专项破坏性测试。超级管理员应先以 DISABLED/OBSERVE 规则确认监控与采样，再按业务风险发布 ENFORCE 规则。

检查命令：

```powershell
npm test --prefix frontend
npm run test:admin-security --prefix frontend
npm run build --prefix frontend
```

专项浏览器配置会自行启动隔离的 Webman 实例（8789）和 Vite（5174），结束后应确认端口释放；同一端口测试串行执行。构建报告中 `index` bundle 超过 500 kB 的 Vite 提示是优化建议，当前构建成功。

## 验证结果与证据

- 前端域逻辑 11/11（本轮复验保持通过）：`docs/verification/admin-security-unit.txt`。
- 安全工作台浏览器 10/10（2026-11-26 修订后复验）：`docs/verification/admin-security-browser.txt`。覆盖规则草稿/发布/回滚、requestId 重试、revision 冲突、完整监控和地图、卡片分页、历史/缺测、错误与迟到请求隔离、390px 手机布局、会话过期。
- 后端真实本地 HTTP 验收 **44 项通过**（2026-11-27复验）：`docs/verification/admin-security-http.json`，含授权、草稿/发布、429、流量采集、SSE 生命周期、脱敏及业务根状态未改变检查。
- 隔离 MySQL 8.0.43，019 迁移及 **55 项** SQL 并发/回滚/多进程断言（2026-11-27复验）：`docs/verification/admin-security-mysql.txt`、`admin-security-migrations.txt`、`admin-security-mysql-summary.json`。测试数据库与进程已关闭，验证库不得复用为日常数据。
- 最新 Vite 构建成功；构建产物输出记录见 `docs/verification/admin-security-build.txt`。目视截图位于 `docs/verification/local-admin-security-desktop.png`、`local-admin-security-source-detail.png`、`local-admin-security-mobile-viewport.png` 和 `local-admin-security-mobile-rules-viewport.png`。
- middleware 关联回归：后台、解析规则、回归案例、快捷录入、账号、反馈、共享导航与微信入口 8 组浏览器流程 66/66 通过，记录见 `docs/verification/admin-security-regression.txt`。其中修复了两个只影响测试时序/选择器的问题：反馈 SSE 重连计数改为轮询等待；后台数据中心测试明确定位一级标题。
- 日常 JSON 预览 5180/8896 已加载新版代码，升级前状态文件完整备份；前后 SHA-256 相同、28 单/12 业务员/2 反馈未变。健康接口与匿名拒绝读安全配置分别返回 200/401；摘要见 `docs/verification/admin-security-preview-upgrade.json`。

专项 UI 的监控/地图浏览器 fixture 是显式合成 DTO，验证的是页面结构和交互；真实采集另由本地 HTTP 与 MySQL 测试验证。未配置真实 Nginx 日志时的网站入口数据仍不可用。源站后端限流算法、真实发布权限和未知地区解析策略没有证据，不宣称与源端这些行为完全一致。功能测试不能推导生产吞吐能力；部署后仍需按站点并发、代理拓扑和日志轮转配置实测。
