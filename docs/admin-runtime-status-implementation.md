# 后台“数据管理”运行状态（本地实现）

## 范围与证据

源站路由/页面清单记录了后台“数据管理”入口，但当前没有有效的源站后台身份和对应接口实证。因此本模块只实现**本地重建的只读运行状态**，不声称与源站监控页等价，也不主动清理或改写任何数据。

页面呈现：存储驱动、状态文件大小/更新时间、SQL迁移文件数量、本地状态桶的当前行数；未采集的 CPU、内存、磁盘、worker 和队列指标显示为不可用，而不是假造零值。

## 实现

- Vue：`frontend/src/views/AdminView.vue` 的“数据管理”标签，读取中/错误/空态复用后台容器。
- webman：`GET /api/admin/data-management/status`。
- 服务：`backend/app/support/AdminRuntimeStatus.php`，只读取部署配置和当前存储快照。
- 权限：仅独立管理员会话可读取，访客账本和普通业务会话均拒绝。
- 数据库：不新增表或迁移；接口不提供写操作。

## 验证

- `php -l backend/app/support/AdminRuntimeStatus.php`
- `php -l backend/app/controller/ApiController.php`
- `php scripts/admin_smoke.php http://127.0.0.1:8897`：现为 63 项通过，含未授权拒绝、只读状态与未知遥测为 `null`；新增订单统计和期次目录断言见[验证记录](./verification/admin-runtime-status-http.txt)。
- `cd frontend && npm run test:admin`：现为 7/7 浏览器流程通过。
- `cd frontend && npm run build`：135 模块构建通过。

运行状态API不得公开暴露；目前会话鉴权只适用于本地演示管理员配置。生产部署需另行启用正式管理员身份、HTTPS、最小权限与日志脱敏。该页面不是系统完整遥测采集器。
