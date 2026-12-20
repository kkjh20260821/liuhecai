# 后台数据管理：资源监控交付

2026-11-26。本地后台“数据管理”已从旧状态摘要替换为 Vue 运行监控页，并由 webman 提供真实系统/PHP进程指标、分钟历史和只读诊断。源客户端的调用路径、组件及样式在编码前整理为 [契约](./admin-resources-contract.md)。源站管理员身份尚不可用，本模块不证明源后端采集算法或管理写事务等价。

页面包括5秒自动刷新/暂停、手动刷新、4张资源卡、6组趋势、15分钟/1小时/24小时历史、实例选择、采样点及当时接口线索、持续告警阈值、冻结问题详情、复制/下载诊断JSON、当前接口与数据库活动现场。阈值仅保存到本浏览器，不发送服务端告警。390px布局已检查实际卡片边界。历史有采样缺口时，指针按真实时间轴选最近点，避免按样本序号误选；有独立稀疏时间场景验证。

## 代码与接口

前端入口为 `frontend/src/views/AdminView.vue` 的“数据管理”，组件位于 `frontend/src/components/AdminResourceMonitor.vue`、`ResourceTrendChart.vue`、`ResourceFindingDetail.vue`、`ResourceDiagnosticTable.vue`。DTO/告警规则在 `frontend/src/domain/adminResources.js`、`resourcePolicy.js`，独立作用域样式为 `frontend/src/admin-resources.css`。

后端使用 `backend/app/support/ResourceProbe.php`、`ResourceMonitor.php`，由 `SecurityService::tick()` 周期驱动；`SecurityService::handle()` 经既有独立超级管理员鉴权提供：

| 方法 | 路径 | 含义 |
|---|---|---|
| GET | `/api/admin/security-config/resources` | 当前worker最近样本；首样本未就绪503，超过15秒标stale |
| GET | `/api/admin/security-config/resources/history?minutes=15\|60\|1440` | 实际分钟快照，按实例分开；缺口不补零 |
| GET | `/api/admin/security-config/resources/diagnostics` | 已完成接口统计、本库权限可见的非Sleep数据库活动 |

客户端不能输入PID、系统路径或SQL。普通管理员、业务账号、财务访客不能读取全局监控；接口不提供资源配置写入。历史状态为 `OK`、`DEGRADED`（近期采集错误）、`STALE`（采集已过期）、`UNAVAILABLE`（无采集状态），异常时仍返回已留存的真实点。当前实例首样本503时也可独立查看/导出历史与读取诊断；历史不会回填当前资源卡。

Windows使用 `tools/windows-resource-probe.ps1`，通过固定PowerShell5.1进程调用 `GetSystemTimes`、`GlobalMemoryStatusEx` 和目标PHP进程计数，异步轮询、不在HTTP循环等待采样。需要保留仓库的tools目录及启用 `proc_open`；脚本只接收当前worker PID。子进程10秒超时、输出16KB上限，使用私有临时文件并清理。CPU需前后计数差分，首样本为null；进程CPU按可见核心数归一。

PHP分配内存/上限、应用卷磁盘及GC次数取实际运行值；无限制内存上限、数据库池计数、GC耗时、线程峰值等未知字段保留null。Linux `/proc` 分支已实现，但本次Windows会话未运行验证；容器采集范围是可见操作系统范围，不承诺cgroup配额。uptime表示采集器观察时间，不冒充进程启动时间。

MySQL诊断使用独立PDO连接（连接超时2秒、SELECT执行上限1秒），仅选本库非Sleep活动的ID/COMMAND/TIME/STATE，排除诊断连接，最多20行并返回truncated。TIME按秒转换ms，事务耗时和等待类型未知；不读取SQL正文、账号、Host或密码。无数据库/权限失败明确不可用。

## 存储、部署与回退

没有新增DDL，复用 `019_security_runtime.sql` 的 `security_records/security_control`；JSON模式使用 `DFH_STATE_PATH + '.security'` 或显式 `SECURITY_STATE_PATH`。空间为 `resource_current`、`resource_status`、`resource_minutes`，每worker UUID独立、每分钟首样本不可变，采样事务包含当前值/状态/历史。留存24小时，查询最多4320点，旧当前实例与状态清理周期为1小时。最多保存20项历史接口线索。监控GET不初始化或写业务 `app_state`。

全新安装按 [部署手册](./deployment.md) 安装Composer/npm依赖、配置独立账号和数据库、运行全部迁移，再启动webman与Vue。已有安装备份业务状态及整个 `.security` 目录；MySQL同时备份019监控表。更新PHP后重启webman，前端生产运行 `npm run build` 并部署dist。不要对已有数据运行seed。Windows需要一并部署tools脚本；Linux不依赖PowerShell。

本地预览保持 `http://127.0.0.1:5180` / 后端8896，超级管理员 `admin@example.test` / `ChangeAdmin_12345`，后台路径 `/dfh-control-75d3957c717019e8` → 数据管理。该凭据仅用于本地演示，正式安装须自行配置。预览业务备份为 `backend/runtime/preview-before-admin-resources-20261126.json`；监控sidecar备份为 `backend/runtime/preview-before-admin-resources-20261126.security`，在worker停止后复制（含恢复日志）。回退时停止进程、恢复旧代码及匹配状态/sidecar后按原环境重启；单独删除历史不会恢复业务数据，也不应在运行时复制覆盖监控文件。

## 可重放验证

以下服务、浏览器及MySQL脚本均使用隔离状态；共享5174/8789的浏览器套件须顺序运行。MySQL runner只启动自己新建的33307临时实例并验证PID/UUID，禁止接入日常库。

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-resources-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite admin-resources
Set-Location frontend
npm run test:admin-resources
npm run test:admin
npm run test:admin-security
npm test
npm run build
Set-Location ..
python tools/verification/run-isolated-business-smoke.py
node tools/verification/verify-admin-resources-preview.mjs http://127.0.0.1:5180
```

源静态证据：`docs/evidence/admin-resources-static.json` 记录3个组件、195条相关CSS及数据管理调用偏移；同日公开入口和当前后台JS/CSS三个GET均200、SHA-256与保存资源一致，见 `admin-resources-release-recheck.json`。REA分析压缩为 `admin-resources-rea.json.gz`，解压字节SHA-256为 `536c86f0d8d8183a3f7b3fe2ac1356da34dac906f50e46705c2c5a944e23b32f`；它仍只是发布客户端静态证据。`tools/research/admin_resources_contract.mjs` 重放提取时将CSS写到证据目录，避免覆盖本地移动布局修复。

最终验证：服务24项、MySQL22项（8.0.43；22迁移重跑SKIP、77表、无遗留trigger、自有实例已关闭）、资源浏览器7/7、后台回归14/14、安全回归10/10、前端单元125/125、183模块生产构建及198个PHP文件语法检查通过；隔离业务HTTP77项通过。Windows真实采样专项最大单次轮询36.42ms（非同步等待采样）；该数值仅为此次观测。

截图与测试日志位于 `docs/verification/local-admin-resources-*.png` 和 `admin-resources-*.txt/json`（预览升级摘要为 `admin-resources-preview-upgrade.json`）。告警、迟到响应等浏览器故障场景含明确合成DTO；真实Windows计数及本地HTTP/SQL验证另行记录。完整目标仍有支付结算、微信客户端、源后台真实写语义和全站视觉验收缺口。
