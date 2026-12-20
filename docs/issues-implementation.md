# 开奖历史与个人时间设置交付

更新：2026-11-26。已完成本地历史读取、分页、港澳独立切换、秒级个人开盘偏好和页面交互；没有实现自动开奖、定时开关盘或结算。本地显示的期次来自导入目录。

## 功能与代码

| 部分 | 文件 | 行为 |
|---|---|---|
| 页面 | `frontend/src/views/IssuesView.vue`、`frontend/src/issues.css` | 五列表格、20 条分页、当前期标记、三种状态、七球及历史元数据、720px 以下每期卡片 |
| 业务员侧栏 | `frontend/src/components/IssueSalesSidebar.vue`、`SalesSidebar.vue`、`state/salespeople.js` | 共用搜索、新增、修改/删除菜单、账号级选择及竞态保护；未知结算显示“—” |
| 读取与偏好 | `backend/app/support/IssueReadService.php` | 分页、有效子项计数、轻状态读取、秒级时间、香港继承、并发 revision 校验、按账号分区 |
| 目录校验 | `backend/app/support/IssueCatalog.php` | 严格日期、时间及时区验证，结果与号码一致性检查，按开奖时间选取当前期之前最近一期结果 |
| 授权 | `backend/app/controller/ApiController.php`、`frontend/src/router.js` | BOSS 或 SUPER_ADMIN；含 ADMIN 且不含 SUPER_ADMIN 时还要求 BUSINESS_ISSUES |

原站调查先于本模块编码，见 [源站契约](./issues-contract.md)。补充证据 79–81、6 条 GET 和 70 个精确资源切片保存在 [契约审计](./evidence/issues-contract-audit.json)。没有提交原站保存请求。

页面内部彩种独立于公共头栏。5 秒轻刷新只比较状态签名，不用轻接口中的 0 覆盖已有注数；状态变化或距完整读取满 30 秒时重新读取列表。隐藏页面停止发起轮询，退出中止请求；15 秒超时、切换请求版本检查、草稿保留、失败重试均已实现。切换市场或分页时保留旧列表和其正确彩种标题，加载遮罩标明目标彩种；成功后一起替换，失败时保留最后成功的数据。

澳门支持 `HH:mm` 和 `HH:mm:ss`，GET 统一返回秒。香港输入禁用且隐藏保存，服务端也拒绝对香港写入。保存冲突时保留草稿并回读新 revision，用户再次保存才覆盖；响应丢失后先 GET 核对，不自动重复 PUT。保存仅记录偏好，不改导入历史的时间或状态。页面明确显示“自动开盘尚未接入”。

## API 与存储

均要求本地登录 Cookie 或 Bearer 会话，响应沿用项目 JSON envelope 的 `data`：

| API | 返回/提交 |
|---|---|
| `GET /api/issues?lotteryCode=MACAU&page=1&pageSize=20` | `{items,total,page,pageSize,...}`；默认每页20，允许1–100；期号倒序 |
| `GET /api/issues/status?lotteryCode=MACAU&page=1&pageSize=20` | 行数组，`betCount=0`，跳过订单聚合 |
| `GET /api/issue-settings/MACAU` | 秒级 openTime、drawTime、currentOpenTime、revision、调度能力等 |
| `GET /api/issue-settings/HONG_KONG` | 香港开奖时间，openTime 继承澳门偏好 |
| `PUT /api/issue-settings/MACAU` | `{openTime:"16:25:37",expectedRevision:0}`；冲突409，无效时间422 |

`HONGKONG` 与 `HONG_KONG` 均接受；响应使用本项目的 `HONGKONG`。旧 `PATCH`、`dailyOpenTime` 和旧行字段保持兼容。`expectedRevision` 为本地附加契约，可选；本地页面始终提交。相同归一时间不递增 revision。香港写入返回422。

完整列表的 `betCount` 是当前账号有效订单子项数，排除已删除项及其他账号；`orderCount` 另计订单数。返回 `betCountBasis=LOCAL_ACCOUNT_ACTIVE_ORDER_ITEMS`、`sourceBetCountScopeKnown=false`。原站统计归属未证实，不能用本地计数解释原站历史数量。

JSON使用共享 `issueCatalog` 与账号业务分区 `issueSettings.macau/revision`；MySQL在同一事务把期次、结果版本、源生肖/颜色/五行元数据写入 `issues/draw_results`，另将完整市场目录、成员顺序和当前指针写入 `runtime_issue_catalog_state/runtime_issue_catalog_entries`，个人偏好写入 `account_issue_settings`；MySqlStore读取时以这些SQL投影覆盖目录/偏好，再保持原API兼容DTO。MySQL业务映射要求完整的期次、开奖结果、偏好和订单表集合；偏好根键已加入投影哈希，失败会与JSON状态一起回滚。2026-11-26新MySQL专项24/24通过（含目录成员/当前指针/开奖时间/源结果元数据/账号偏好的SQL读穿差分及事务回滚），21项迁移二次运行全部SKIP，75表；日志见[回归输出](./verification/normalized-business-mysql.txt)、[SQL读穿明细](./verification/normalized-issue-catalog-sql-readthrough-2026-11-26.txt)，设计边界见[规范化业务契约](./normalized-business-runtime-contract.md)。MySqlStore从SQL目录/结果投影读数据并保持原API DTO。

导入提供的 `openAt` 优先；缺失时使用业务日固定 `17:30:00` 并标记 `scheduleSource=LOCAL_DEFAULT`。这不是已证明的源站调度规则。服务始终返回 `autoMode=false/schedulingAvailable=false`，不虚构 pending 生效期。历史 `winningNumbers` 元数据优先；未提供时用期号年份及本地字典推导，仅作兼容显示，不证明原站农历生肖切换规则。

## 验证与回放

```powershell
Set-Location D:\liuhecai\backend
php scripts/issues-smoke.php
php scripts/issue-catalog-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:issues
npm run test:dashboard
npm run test:orders
npm test
npm run build
```

浏览器套件须顺序执行，独占5174/8789，自动建立隔离数据；不会修改日常预览或源站。测试目录含25期澳门、3期香港、跨年元数据、非零有效子项、删除项及其他账号样本。

| 验证 | 实际结果 | 记录 |
|---|---|---|
| 读取、偏好、账号隔离 | 82/82 | [issues-service.txt](./verification/issues-service.txt) |
| 目录格式、乱序及时间边界 | 124/124，随后读取82项回归通过 | [issue-catalog-service.txt](./verification/issue-catalog-service.txt) |
| 开奖浏览器 | 8/8（2026-11-26 复验，含桌面源站布局对照） | [issues-browser-recheck-2026-11-26.txt](./verification/issues-browser-recheck-2026-11-26.txt) |
| 数据中心回归 | 6/6 | [issues-dashboard-regression.txt](./verification/issues-dashboard-regression.txt) |
| 订单操作回归 | 4/4 | [issues-orders-regression.txt](./verification/issues-orders-regression.txt) |
| 前端单元/构建 | 24/24；97模块生产构建通过 | [单元](./verification/issues-unit.txt)、[构建](./verification/issues-build.txt) |
| PHP语法 | 本模块7个修改/新增文件通过 | ApiController、IssueReadService、IssueCatalog、browser-server及3个测试文件 |

浏览器验证包括20+5分页、港澳切换不改头栏、历史生肖保留、设置持久化但历史不变、revision冲突、丢响应回读、旧请求竞态、换市场加载/失败时旧数据与标题保持一致、失败重试、自动刷新保留草稿与非零计数、390px无页面级横向溢出、侧栏跳转及角色接口拒绝。自动刷新使用受控完整响应将3注变为4注，证明页面应用完整读取结果；该模拟不用于证明后端计数公式。初次测试30秒快进误触15秒请求超时，改为单独调整系统时钟与逐次推进短计时后通过，没有放宽产品超时。

已目视核对 [1440px桌面](./verification/local-issues-desktop.png) 和 [390px手机](./verification/local-issues-mobile.png)，并对照源站79/81截图。主结构、分页及手机卡片已实现。后续已用共享侧栏补齐“更多”菜单及删除确认，开奖7条回归再次通过，记录见 [sidebar-issues-regression.txt](./verification/sidebar-issues-regression.txt)；共用行为与5条专项见 [侧栏交付](./sidebar-implementation.md)。字体、公共头栏和部分反馈文案仍有差异，未宣称逐像素一致。

2026-11-26 对当前源站 `/issues` 做同视口只读 DOM 几何复核（1579×901），基于当页四条开奖记录及历史卡分别测量控制卡、表头、结果列表和分页栏；对应本地加入 1px 误差限的桌面几何回归。复核发现本地顶部留白少2px、控制卡高度多约1.4px、历史标题行多约3.5px；已调整桌面开奖页顶部内距/最小高度、控制卡与历史表头盒模型。完整 `test:issues` **8/8** 通过，截图见[本地源站尺寸回归](./verification/local-issues-source-desktop-2026-11-26.png)，源站只读尺寸与状态快照见[机器记录](./evidence/live-issues-desktop-readonly-2026-11-26.json)。本轮未更改源站开盘时间；整页字体、共有头栏和数据内容仍未完成逐像素或业务等价验收。

## 当前预览与升级

预览：[http://127.0.0.1:5178/issues](http://127.0.0.1:5178/issues)，后端8894。入口 `local-demo-gate`，账号 `demo@example.test`，密码 `ChangeMe_12345`。

整个 webman 主进程已重启加载本轮 PHP。HTTP 验证完整列表当前期 `2026327`、80个有效子项；轻状态返回0但不会冲掉完整注数。既有个人偏好 `21:30:00` 保留，香港一致。验证前后28订单、12业务员、2反馈、偏好与期次目录内容逐项比较一致，验证会话已注销；结果见 [预览HTTP记录](./verification/issues-preview-http.json)。

升级前备份为私有 `backend/runtime/preview-before-issues-20261124-215130.json`，不公开下载。部署时更新代码、构建前端并完整重启 webman；常规端口及 MySQL 配置见 [部署说明](./deployment.md)。没有数据库迁移需要回滚，恢复旧应用前应注意旧版本时间校验可能只接受分钟输入；不要直接覆盖包含后续业务变更的整个状态文件。

实际开奖来源、香港正式日历、个人时间生效与自动开关盘规则、29玩法结算仍缺决定性材料，未计入本模块已完成范围。

2026-11-26 补充：在认证源站 `/issues` 当前页只读核对两市场历史后，新增可选浏览器 DOM 快照 `backend/database/seeds/issues-source-20261126-dom.json`（澳门4条、香港8条，账户计数不复制），`php scripts/issues-live-snapshot-smoke.php` **93项**通过。它不替代现有演示目录、不改现有 `app_state`，不作为实时开奖源；隔离空状态如何显式使用见[证据导入说明](./issues-evidence-import.md)。
