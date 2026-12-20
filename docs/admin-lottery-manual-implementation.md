# 开奖管理手动维护与定时录单交付

后续增量已接通[自动来源采集与期次应用](./admin-lottery-sync-implementation.md)，自动模式不再固定false；日常预览仍保持部署开关关闭。以下未实现描述属于手动模块发布时边界，结算/撤销/复核/删除任务继续未完成。

2026-11-26。后台开奖管理由旧只读双表升级为发布客户端结构的港澳页签、来源/本期/最近开奖卡、手动设置、分页七球表、设本期确认、结果编辑和下一期开期弹窗。编码前字段与边界见 [契约](./admin-lottery-manual-contract.md)。原站后台成功写语义仍无运行实证，以下为真实本地Vue/webman链路；整体等价目标尚未完成。

本轮接通手动管理和账号定时开关盘。自动来源采集/应用、统一组织开盘时间、结算/撤销/复核/删除任务仍未开放；UI保留状态说明与禁用控件，不制造成功反馈。

## 模块与接口

`backend/app/support/AdminLotteryService.php`：角色鉴权、只读当前/列表/设置/开期准备、原子维护、版本和保存回执；`IssueSchedule.php`：统一纯时间投影；`ApiController`注册路由。`AccountStore`携带全局管理元数据，使业务GET/订单事务/快捷worker均读取同一调度。`IssueReadService`返回实际调度能力/待生效期次，`WorkbenchReadSnapshot`签名加入状态/开盘/开奖时间，避免同一期关盘后签名不变。

`frontend/src/components/AdminLotteryManual.vue` 替换后台旧双表，复用 `AdminLotterySources` 的嵌入弹窗；`domain/lotteryManual.js` 严格验证DTO和北京时间输入，样式按现行AdminIssueView提取至 `admin-lottery-manual.generated.css` 并附加局部适配。原表兼容接口 `/api/admin/issues` 仍保留，改用同一有效状态投影。

| 方法 | 接口 | 行为 |
|---|---|---|
| GET | `/api/admin/lottery/current?lotteryCode=...`、`/current/managed` | 有效当前、已安排目标、最近实际结果及版本 |
| GET | `/api/admin/lottery/issues?lotteryCode=...&page=1&pageSize=20` | 真实分页、个人/组织范围本地注数、七球与状态 |
| GET | `/api/admin/lottery/issues/status?...` | 同一页的轻量状态数组 |
| GET/PUT | `/api/admin/lottery/settings/MACAU` 或 `HONG_KONG` | 手动开盘基准/每日开奖设置与版本 |
| PUT | `/api/admin/lottery/issues/{issue}/current?lotteryCode=...` | 确认指定当前期，仍执行实际时间窗 |
| PUT | `/api/admin/lottery/issues/{issue}?lotteryCode=...` | 修改openAt/drawAt及全填或全空七球 |
| GET/POST | `/api/admin/lottery/next-opening?lotteryCode=...` | 准备/确认明确填写的新期号与开奖时间 |

兼容 `HONGKONG` 别名，响应使用 `HONG_KONG`。仅SUPER_ADMIN修改全平台目录；ADMIN且含ADMIN_ISSUES可读，分页注数由现有AdminScopedReadStore限制组织；财务身份拒绝。匿名401、无权限403、冲突409、非法输入422。

本地扩展 `expectedRevision`（界面始终携带）、`requestId`（根事务保存最近300个回执，按管理员/请求号隔离）。开期还携带 `expectedCurrentIssue`；同ID改变请求拒绝，丢响应后同请求返回原结果。所有变更与审计同事务。保存失败/503/断网在界面标未确认、冻结原请求可重试；409保留草稿、禁止盲目重交，需显式重读核对。自动刷新保留未保存设置及其原始版本，防止刷新后暗中取得新revision而覆盖别人的变更。

## 调度与结果规则

GET不写状态。只有 `lotteryManagement[market].managedIssues` 明确管理的期次才按时间投影OPEN/CLOSED；SETTLED不随时间改写。新开期同时把尚未管理的上一当前期接入时间窗，避免旧演示OPEN状态在过期后仍允许下注。其它导入历史和日常旧数据不会因为发布代码自动改状态。

新期原始目录指针保存已安排目标；每账户在其开盘之前仍返回上一当前期，到个人时刻切到新期；到开奖时间立即CLOSED。无需依赖后台tick及时运行，读和写事务均按当前时钟计算，快捷worker和订单修改同样受约束。账户个人澳门开盘设置优先，香港沿用已有继承规则；无个人值时用平台基准。当每日开盘时刻不早于开奖时刻，采用开奖前一日的该时刻。这是明示的本地政策，源跨日/账户归期仍待进一步实证。已有订单保留原期号及历史配置。没有保存个人偏好的账号继承平台基准；MySQL默认投影行不被当成用户已保存偏好，兼容状态以personalOpeningConfigured保留这一区别。保存同旧默认值也能建立明确个人偏好，响应立即反映新值。

新期需管理员明确输入7位非零期号与带时区未来开奖时间；期号年份/开奖年份一致，时间晚于已安排期次，不按日历自动生成香港期号或下期日期。开期准备GET无可靠建议时返回空值；不会因打开弹窗发起外部采集。

修改七球要求全部填写或全空，范围1–49且互异，未来不能填“已经开奖”的球；已结算目录或任何已结算订单对应结果禁止修改。手动记录结果只关闭录单，不执行结算或资金变化。清空球将SQL `issues.result_version` 设0，同时保留append-only `draw_results` 历史版本；此前仅非零才更新的逻辑已修正，防止SQL读回或重启恢复旧球。手动结果的source_ref明确使用LOCAL_ADMIN_MANUAL，版本6投影签名包括结果来源；没有把原导入来源套用到新结果。

## 数据、部署与回退

无新DDL，MySQL继续使用001–022。兼容 `app_state.issueCatalog` 保存原始目录；`lotteryManagement` 保存每市场手动配置/revision/managedIssues（accountOpening/previousCurrent/期次revision），`lotteryManagementReceipts`保存受限回执。规范化 `issues/draw_results` 和021目录结构随同根事务同步。SQL行状态是持久基线，API有效开关盘状态由持久调度元数据与当前时间计算；这两者不可脱离备份或仅复制单张issues表。

成套部署PHP/Vue，构建前端并完整重启webman；已有安装先等队列空闲，备份JSON或MySQL完整兼容状态与规范化表，不seed。已产生管理期次后不可回退到忽略lotteryManagement的旧代码，否则会失去时间窗校验；优先前滚。确需恢复时停止服务并恢复配套代码/整套数据备份，不覆盖后续合法业务单据。

新安装沿用 [部署说明](./deployment.md)，本模块无新增环境开关或周期worker；自动同步仍false，PUT true会503明确拒绝。后台 `/dfh-control-75d3957c717019e8` → 开奖管理。5180/8896已更新。升级前业务备份 `backend/runtime/preview-before-lottery-manual-20261126.json`，监控sidecar备份同名 `.security`。源站和日常预览没有用于此模块的试验写入，所有维护测试在隔离状态执行。只读核验命令：`node tools/verification/verify-lottery-manual-preview.mjs http://127.0.0.1:5180`，对比18个业务/配置/审计键，不创建管理配置或期次。

## 验证重放

```powershell
Set-Location D:\liuhecai
php backend/scripts/lottery-manual-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite lottery-manual
php backend/scripts/issues-smoke.php
php backend/scripts/workbench-read-smoke.php
Set-Location frontend
npm run test:lottery-manual
npm run test:lottery-sources
npm run test:admin
npm run test:issues
npm run test:workbench
npm test
npm run build
Set-Location ..
python tools/verification/run-isolated-business-smoke.py
```

共享5174/8789的浏览器套件顺序运行，来源专项额外用8794；MySQL runner独占自有33307新库，核对PID/UUID、迁移重放与退出，禁止指向日常数据库。主预览业务数据应保持28单/12业务员/2反馈，且不新增手动设置、期次或回执。

当前证据包括36项服务、29项实际MySQL（draw_results INSERT、issues UPDATE/INSERT、最终app_state UPDATE故障均整笔回滚；清空后独立连接/新PHP进程不复活旧球）、前端单元129项，207个PHP文件语法检查。来源6/6、后台14/14、业务开奖8/8与工作台12/12回归通过；开奖服务82项、工作台签名11项、快捷任务18项通过。浏览器验证记录在 `docs/verification/lottery-manual-browser.txt`，其中真实时钟案例先成功保存有效订单，到12秒后的关盘边界拒绝同样合法的新请求并返回ISSUE_CLOSED，刷新签名随之改变；不是用无效payload推断关盘有效。其它浏览器覆盖结果/清空→业务回读、分页/当前确认、未来开期/丢回执、并发草稿、会话撤销与移动宽度。

测试目录中的25期分页/两账户时间场景是明确合成本地fixture，不代表源非空后台实证。桌面/手机截图 `local-lottery-manual-*.png` 已目视检查。189模块生产构建、基础HTTP77项及核心规范化业务MySQL24项回归通过。最终汇总/备份/预览核验见同目录 `lottery-manual-summary.json`、`lottery-manual-preview-upgrade.json`、`lottery-manual-preview-http.json`。

## 旧状态兼容与预览核验

日常预览的旧状态没有持久化 `issueCatalog`，此前业务读取回退至配置目录，而新增后台管理读取直接访问缺失字段，导致500。服务现对读取快照使用同一 `IssueCatalog::seed()` 回退；GET不把目录或默认管理配置写入存储，只有显式维护事务才持久化配置目录。新增4项服务断言覆盖港澳当前/列表/轻状态/设置/开期准备、只读不落盘及首次维护保存，合计36项。此修复不生成新期次，不改变导入结果。

修复代码重启前另备份 `backend/runtime/preview-before-lottery-manual-legacy-20261126.json` 和同名 `.security`，原模块升级备份继续保留。5180经8896实际HTTP回读港澳接口通过；匿名401、非法分页和跨归属参数422、新组件已服务，18个业务/配置/审计键与原升级备份逐内容一致，仍为28单/12业务员/2反馈。未向日常预览提交配置、开期或结果编辑请求。精确重放仍使用上方 `verify-lottery-manual-preview.mjs` 命令。
