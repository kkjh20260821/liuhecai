# 年度生肖配置：模块交付与复现

2026-11-25。本地 Vue/webman 已接通年度配置的读取、选择、保存、并发核对以及业务消费。全站等价目标尚未完成；源后台没有有效管理员身份，源证据为发布文件和阻断外网的合成重放，不代表源服务端保存、金标回归或结算事务已经验证。

编码前页面结构、请求和消费点见 [调查契约](./admin-zodiac-contract.md)。源组件的十二种完整号码表已与本地服务对照。桌面为左侧两列号码卡、右侧选择器；390px先显示选择器、再显示单列号码卡。页面使用当前公历年，不增加年份输入。

## 代码与接口

| 范围 | 文件与行为 |
|---|---|
| Vue页面 | `frontend/src/components/AdminZodiac.vue`、`admin-zodiac.css`、`domain/zodiac.js`：十二种预览、保存、显式重读、DTO校验、桌面/手机布局 |
| 后台入口 | `AdminView.vue` 懒加载；草稿离开确认，保存中禁止导航/改密/退出；身份变化清空状态 |
| 服务 | `backend/app/support/AdminZodiacService.php`：权限/输入/版本校验、根事务与审计；`ZodiacConfig.php`：统一年度映射与快捷条件 |
| 业务投影 | `AccountStore.php` 只读投影根配置，业务写不能覆盖全局值 |
| 解析/任务 | `QuickParser.php`、`QuickTraceService.php`、`QuickTaskService.php`：映射、赔率档、来源范围与入单前版本核对 |
| 手工/历史 | `ApiController.php`、`OrderLedger.php`、`OrderDisplayProjection.php`：新单快照、手工旧版本409、历史快照优先 |
| 统计/开奖 | `DataCenterService.php`、`IssueReadService.php`、`IssueCatalog.php`、`OrderExportService.php`：号码/排序/来源版本、未结算开奖展示 |
| 展示消费 | `SalesView.vue`、`AppShell.vue`、`orderImages.js`：当前期版本、权威winningNumbers、手工冲突刷新 |

| 请求 | 本地契约 |
|---|---|
| `GET /api/admin/zodiac-configs/{year}` | 独立管理员会话且具有SUPER_ADMIN；读取配置 |
| `PUT /api/admin/zodiac-configs/{year}` | 同上；`{yearZodiac,expectedRevision?}`；配置与 `ZODIAC_CONFIG_UPDATED` 审计同事务 |
| `GET /api/zodiac-configs/{year}` | 业务登录，只读同一配置；该前缀PUT返回405 |

API接受1900–2199年，返回 `year/yearZodiac/groups/persisted/revision/updatedAt`；每组含 `groupNo/zodiac/numbers`。未保存时 `persisted=false,revision=0`，默认索引为 `((year-2020)%12+12)%12`。选中生肖对应01/13/25/37/49，其余逆排。首次保存才持久化；已保存的相同值不增版本、不重复审计。

`expectedRevision` 是本地扩展，源客户端只传 `yearZodiac`。本地页面始终带版本，旧版本返回 `ZODIAC_CHANGED/409`。请求上限15秒；坏DTO不能启用保存。冲突或写响应丢失后先显式GET核对，不自动重发。保留用户草稿并说明与服务器值的差异；晚到响应不能恢复已离开的页面。

## 联动与历史边界

- 根状态 `zodiacConfigs[year]={yearZodiac,revision,updatedAt}` 统一读取；JSON文件锁/MySQL现有app_state事务，无新表或迁移。
- 配置改变使旧 `previewCheck/traceCheck`、待执行任务及数据中心 `viewRevision` 失效。新任务记录两彩种当前 `zodiacVersions`；旧无版本任务在已有保存配置时拒绝入单，返回 `QUICK_PREVIEW_CHANGED`。
- 手工提交带 `zodiacRevision`，变化后409并刷新当前期供重新核对。相同已完成 `requestId` 优先返回原回执，不因后改配置重复入单。
- 新订单保存 `configSnapshot.zodiacConfig={year,yearZodiac,revision}`；之后不改历史价格/子项。旧单缺快照时沿用旧年度默认规则，不按后来配置重算。
- 已结算开奖保留导入元数据。未结算且存在保存配置时更新显示映射、保留已有五行；未保存配置时优先导入元数据。已结算无元数据时采用旧年度默认。这是读取显示，不包含结算、冲正或开奖写入任务。
- 2026以外生肖/完整生肖分组使用年度映射；跨年五行没有证据，移除并标记 `unavailableCategories:['五行']`。
- 正式解析和快捷选号按各彩种当前期号的公历年份派生当年生肖号码与未编辑的内置生肖分组；不要求跨年先同步/重发解析规则，也不回写已发布规则、草稿或历史版本。管理员保存的当年生肖配置优先；带显式编辑标记的号码映射和停用状态保留。澳门、香港分别按各自期号解析。
- 显式 `一肖 马 各100` 的来源展开已验证。通用 `马各100` 的号码/金额正确，但现有trace没有同样细化的selector来源节点，本模块不宣称全部trace类型完整。
- 未接入源规则草稿同步、生产发布或金标服务；成功文案只陈述本地实际保存与联动。完整结算、源后台角色和像素级一致性仍待完成。

## 验证结果

| 验证 | 已观察结果 |
|---|---|
| 服务专项 | [52项](./verification/zodiac-service.txt)：十二源DOM号码表、权限/字段、乐观锁、同值保存、全局投影、解析/赔率/trace、旧任务/来源失效、历史保持、开奖/导出/审计 |
| MySQL专项 | [10项](./verification/zodiac-mysql.txt)：独立新库001–018、两连接、真实BEFORE UPDATE拒绝触发器整笔回滚、新进程解析；触发器已删，临时实例正常关闭 |
| 服务回归 | `verification/zodiac-regression-*.txt`：quick-task18、quick-trace74、quick-scopes67、quick-normalization30、zodiac-package28、data-center35、issues82、order-export34、order-table65、admin-audit32 |
| 生肖浏览器 | [5/5](./verification/zodiac-browser.txt)：保存联动、手机冲突/离开确认、丢成功响应仅写一次、坏DTO/晚到响应、手工旧版本与历史赔率 |
| 浏览器回归 | [后台12](./verification/zodiac-admin-browser.txt)、[数据中心6](./verification/zodiac-dashboard-browser.txt)、[快捷11](./verification/zodiac-quick-browser.txt)、[开奖7](./verification/zodiac-issues-browser.txt)、[导出4](./verification/zodiac-exports-browser.txt)全部通过 |
| 单元/构建 | [81项](./verification/zodiac-unit.txt)、[144模块构建](./verification/zodiac-build.txt)通过；主包550.69kB，仍有超过500kB的体积告警 |
| 日常预览 | [HTTP记录](./verification/zodiac-preview-http.json)：匿名401、管理员/业务配置、两彩种各49号码与条件/数据中心一致、新组件、登出401 |

已目视 [桌面](./verification/local-admin-zodiac-desktop.png) 和 [390px](./verification/local-admin-zodiac-mobile.png)，无横向溢出。手机共享改密/刷新头栏额外占高度，未宣称逐像素一致。

备份前确认所有账号无活动快捷任务；共享锁读取并独占创建 `backend/runtime/preview-before-zodiac-20261125.json` 后只重启8896。5180/8896已加载新版。与备份相比35个业务/审计/配置键保持（含原本缺失的issueCatalog/zodiacConfigs），28单/12业务员/2反馈保留。检查只改变认证会话和登录活动时间，没有改年度配置、订单或密码。

## 运行与复验

已有 [本地后台](http://127.0.0.1:5180/dfh-control-75d3957c717019e8) 使用 `admin@example.test` / `ChangeAdmin_12345`，点击“生肖配置”。业务预览使用入口 `local-demo-gate`、`demo@example.test` / `ChangeMe_12345`。这些是本地演示身份。

```powershell
Set-Location D:\liuhecai\backend
php scripts/admin-zodiac-smoke.php
php scripts/zodiac-package-smoke.php
Set-Location D:\liuhecai\frontend
npm test
npm run test:admin-zodiac
npm run test:admin
npm run test:dashboard
npm run build
Set-Location D:\liuhecai
node tools/verification/verify-admin-zodiac-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-zodiac-20261125.json
```

浏览器套件串行独占5174/8789，自动创建隔离状态；服务专项也使用隔离基线。最后一项只读检查目前5180开发预览与指定备份；若之后有合法业务变更，需重新锁读备份，不能要求新业务数据等于旧备份。

MySQL复验先启动独立本机33307实例，创建全新 `dafuhao_zodiac_<标识>_validation` 库，设置相应 `DB_DRIVER=mysql/DB_HOST=127.0.0.1/DB_PORT=33307/DB_NAME/DB_USER/DB_PASSWORD`，依次运行 `php scripts/migrate.php`、`php scripts/verify-zodiac-mysql.php`。脚本要求空app_state，会创建并清理故障触发器，不可指向已有业务库；该检查不等同于并发压测。

## 部署与回退

同步发布整套PHP、Vue及快捷条件seed，执行 `npm ci`、`npm run build`，完整重启webman。升级前保留数据库/状态和旧代码，确认无活动快捷任务；保留状态、不重新seed。完整Windows/Linux命令见 [部署说明](./deployment.md)。无本轮新增迁移，全新安装仍需已有001–018。

不能直接回退到忽略zodiacConfigs/订单快照的旧解析代码，否则新单映射与历史展示会分叉。优先前滚修复；必须回退时保留已写配置、快照、任务、审计和回执，使用能识别这些字段的兼容代码。修改年度值应通过版本保护的保存形成新审计，不删除历史或覆盖整份旧业务备份。
