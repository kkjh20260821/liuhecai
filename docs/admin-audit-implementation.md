# 操作审计：页面、查询与本地持久事件

更新：2026-11-25。本地端到端流程已实现；源后台没有有效管理员身份及非空审计响应，因此尚不能宣称源服务端等价。

## 证据与界面

编码前契约见 [admin-audit-contract.md](./admin-audit-contract.md)，发布文件的哈希、11 段 JS 和 66 条 CSS 切片见 [静态证据](./evidence/admin-audit-static.json)。

已实现“审计记录查询”标题、开始/结束日期、操作类型、关键词、查询/重置、近 7/30/90 天/今年/全部时间、五列表格和 20/50/100 条分页。默认近 30 天、50 条；翻页和顶部刷新使用已提交条件，不应用未提交草稿。桌面表格最小宽度 1120px；手机表内横滚，不撑大整个页面。

临时错误保留上次成功结果，重试仍使用失败请求的目标页；401/403 清空旧数据，401 通知父页面退出。15 秒超时、取消、请求序号及卸载保护阻止旧响应覆盖新查询。

在 localhost 运行已保存源发布组件，所有非本地请求均阻断。两条事件是合成样例，仅用于排版；14 条本地请求、无页面异常，反馈概览/事件和公告通知 3 个非审计接口未映射。[离线重放记录](./evidence/admin-audit-offline-replay.json)不是源服务器证据。已目视对照桌面和 390px 截图，未完成像素级验收。为保证可操作性，本地手机日期/关键词输入框至少 38px 高，另增加本地事件范围和错误提示；源发布组件没有这些本地说明。

## 接口与数据

| 项目 | 当前行为 |
|---|---|
| 主接口 | `GET /api/admin/audit-logs`，默认 50 条 |
| 旧接口 | `GET /api/admin/audit`，默认 20 条 |
| 查询 | `startDate/endDate/actionCode/keyword/page/pageSize`；旧 `actor/action/source` 继续兼容 |
| 授权 | 独立 `dfh_admin` 会话，现有服务端要求 `SUPER_ADMIN`；普通管理员细粒度授权未完成 |
| 事件来源 | `adminAudit/adminMemberAudit/membershipCatalogAudit`，对应 `source=ADMIN/MEMBER/PLAN` |
| 日期 | 严格日历校验；无 offset 的历史时间按 Asia/Shanghai，其他时间先换算北京时间再筛选，含结束日 |
| 操作筛选 | `actionCode` 显式映射后精确匹配；旧 `action` 保留子串查询 |
| 分页 | 时间、ID、来源稳定排序；1–100 条/页；越界页为空，page=0 拒绝 |
| 详情 | 只展示已保存金额、请求编号及真正改变的白名单字段名；不返回原因、密码或 before/after 值 |
| 来源 IP | 仅显示事件已有的合法 IP；缺失保持 null，页面显示“未记录” |
| 无效事件 | 不按 PHP 宽松日期或相对时间猜测；`omittedCount` 报告未纳入数量 |

旧财务账本会员与真实登录账号钱包保持不同目标类型。关键词只匹配允许返回的内容，不能通过搜索隐藏原因或字段值推断记录。

本轮无数据库迁移。读取 JSON 状态或 MySQL `app_state.state_json` 的既有事件桶；未改为独立索引审计表。当前需在内存中筛选和排序全部已保存事件，尚未验证大规模日志性能或保留策略。

代码：`frontend/src/components/AdminAudit.vue`、`frontend/src/domain/adminAudit.js`、`frontend/src/views/AdminView.vue`；后端 `backend/app/support/AdminAuditLog.php`、`ApiController.php::adminAudit()`。

## 已运行验证与复现

- 服务专项：32 项，覆盖 UTC 跨日、日期边界、精确操作匹配、敏感字段搜索隔离、跨桶分页和查询不修改文件哈希。
- 隔离 webman HTTP：80 项，含独立鉴权、旧/新审计接口、真实钱包持久回读与其他后台模块兼容。
- 后台浏览器：12/12；日期格式和手机输入高度修改后审计专项再次 3/3。覆盖分页草稿、503 重试、权限撤回、迟到响应及手机横滚。
- 前端单元：79/79；Vite 138 模块构建通过，仍有主包超过 500 kB 的提示。

```powershell
Set-Location D:\liuhecai\backend
php scripts/admin-audit-smoke.php

Set-Location D:\liuhecai\frontend
npm test
npm run test:admin
npm run build

Set-Location D:\liuhecai
node tools/research/admin_audit_contract.mjs
node tools/research/admin_source_replay.mjs --audit
```

`npm run test:admin` 自动启停隔离 8789/5174 测试服务，不改动日常预览。

复现 HTTP 回归，在独立终端启动：

```powershell
Set-Location D:\liuhecai\backend
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-audit-replay.json'
$env:APP_HOST='127.0.0.1'
$env:APP_PORT='8897'
$env:WEBMAN_WORKERS='1'
$env:BILLING_DEMO_MODE='false'
php windows.php
```

另一个终端使用同一隔离状态：

```powershell
Set-Location D:\liuhecai\backend
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-finance-audit-replay.json'
$env:BILLING_DEMO_MODE='false'
php scripts/admin_smoke.php http://127.0.0.1:8897
```

完成后在测试服务终端 Ctrl+C。smoke 会重建指定的 `verification-finance-*` 测试状态，不能指向日常预览文件。

## 部署与限制

发布成套前端 dist 和 PHP 源码，重启 webman；保留现有状态，不运行 seed，无需迁移。完整步骤见 [deployment.md](./deployment.md)。后台入口 `/dfh-control-75d3957c717019e8` → “操作审计”；本地管理员 `admin@example.test` / `ChangeAdmin_12345`。

当前 5180 → 8896 预览已更新。`node tools/verification/verify-admin-audit-preview.mjs` 验证健康、匿名 401、登录后的新/旧接口默认 50/20 条、page=0 拒绝及退出失效。日常预览审计总数为 0，没有插入合成事件；28 单、12 业务员、2 反馈和 17 个业务/审计桶内容与重启前相同。[预览证据](./verification/admin-audit-preview-http.json)。原状态备份：`backend/runtime/preview-before-admin-audit-ui-20261125.json`。

回退应恢复相互兼容的前后端版本并保留业务状态；不要为了代码回退覆盖重启后新增的数据。本轮没有数据迁移需要逆转。

截图：[本地桌面](./verification/local-admin-audit-desktop.png)、[本地手机](./verification/local-admin-audit-mobile.png)、[源组件合成桌面](./evidence/admin-audit-offline-desktop.png)、[源组件合成手机](./evidence/admin-audit-offline-mobile.png)。

尚缺源管理员实测、非空真实详情/失败样本、普通管理员授权范围、完整历史事件生成规则及全站视觉验收。安全策略/限流发布和实时监控已由独立安全模块接入本地Webman；手动开奖维护、来源测试及可选采集/期次应用也有本地实现。仍未实现的端点包括独立微信诊断、源消息级每日解析/订单追踪、结算/撤销/待复核/整期删除，不以空列表模拟成功。
