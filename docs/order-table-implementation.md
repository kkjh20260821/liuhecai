# 统计明细、订单表与业务员业绩交付

2026-11-28后续：[本地持久结算回读](order-settlement-receipt-implementation.md)已接通原回执校验、零派奖中奖、实际A/B赔率和隐藏退水保持净额。无本地回执标记的历史单仍沿用下文兼容口径，源财务等价未证明。

2026-11-25。先形成 [实现契约](./order-table-contract.md)，再补齐统计页和订单读取界面。[证据索引](./evidence/order-table-index.json)包含107–113页面、当前资源哈希、两个日期只读GET。全站状态见 [总清单](./delivery-status.md)。

## 代码与行为

| 模块 | 文件 | 行为 |
|---|---|---|
| 统计页 | `frontend/src/views/BetDetailsView.vue`、`order-table.css` | 共享侧栏、绿色页头、四摘要卡、范围/关键词、导出、空态、窄屏表格滚动 |
| 订单表 | `components/OrderList.vue`、`domain/orderDisplay.js` | Sales11列/统计10列，退水可隐藏，全量倒序号、港澳徽标、分别格式化时间和金额 |
| 定时读取 | `OrderList.vue` | Sales2秒、统计5秒；读取已加载分页；输入/弹窗/导出时暂停，统计勾选期间暂停；失败保留数据 |
| 业绩 | `components/SalesReportDialog.vue`、`domain/salesReport.js` | 固定本次上海日期、API合计、排序、null排最后、15秒超时、账号隔离 |
| 修改原文 | `components/OrderTextDialog.vue` | 简洁6行文本弹窗，保存内部trace校验；丢响应复用请求；恢复删除内容需明确勾选 |
| 后端 | `OrderDisplayProjection.php`、`SalesReportService.php`、`OrderQuery.php`、`ApiController.php` | 只读历史金额/快照，真实status不改、展示别名、全量汇总、业绩API |

金额范例：Sales `1234.5`，统计行 `1,234.5`，统计摘要 `1234.50`，业绩 `1,234.50`。未知为“—”，空集合为已知零。主表没有状态/玩法/结算列。RECORDED仅展示为“待结算”；统计主表只显示已结算且大于零的中奖数值。

原文显示转换不修改持久值，`initialText`与`originalRawText`分开。修改入口对所有行显示，本地仍限制原单状态、期次、来源和权限，不能说任意错误/已结算/手动单都能修改。顶部fallback按接口传入，本地校验仍以原单彩种为准。

## 数据与限制

`GET /api/bets/tema/salesperson-report?date=YYYY-MM-DD` 返回 `{date, rows, summary, scope, viewRevision}`。本地按上海createdAt日历日、当前账号、跨彩种/期次、未删除订单汇总；排除manager，保留删除业务员的历史金额。源站两个日期样本均零，真实日界线/跨彩种/历史目录/结算算法未证实，故 `scope.sourceScopeKnown=false`。合计不能由分页行重算。

无新增表或迁移，使用现有 `app_state` 账号分区与历史快照；不把规范化目标表设计宣称为已接入Repository。详细字段和金额校验见 [后端交付](./order-table-backend-implementation.md)。FAILED任务不伪装成订单，导出额度不等于查看额度；仅收到真实viewLimited元数据时展示查看范围说明。

## 验证与回放

2026-11-26 追加源站与本地同视口只读尺寸对照：源站 `/bet-details` 空态在 1579×901 下 `.records-card` 为 x270/y121/1289×505，摘要网格为 x271/y192/1287×121，空态为 x271/y375/1287×250。隔离本地 fixture 回归要求 `.order-list`、`.stat-strip`、`.statistics-empty` 各边界误差 ≤1px。该测试发现通用侧栏 CSS 将统计页 padding 覆盖为24px；已加统计页专属响应式padding，并校准标题行/摘要卡高度。截图：[统计页空态源尺寸](./verification/local-statistics-empty-source-viewport-2026-11-26.png)。源站保持空态，没有提交或删除数据。

**40条浏览器流程通过**：统计/表格10（含上述布局回归）、快捷/修改11、订单操作4、导出4、工作区11。涵盖54条真实本地单分页/业绩回读、250行图片导出、选择暂停刷新、失败保留、退水隐藏、跨午夜日期、超时、旧账号响应及保存幂等。非空/ERROR/已结算源展示分支使用合成fixture，不证明源站写入或真实结算。

**87项后端专项（65服务+22HTTP）、28项读取、34项导出、46项前端单元及128模块构建通过**。最终日志哈希见 `verification/order-table-summary.json`。

```powershell
Set-Location D:\liuhecai\backend
php scripts/order-table-smoke.php
php scripts/order-export-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:order-table
npm run test:quick
npm run test:orders
npm run test:exports
npm run test:workbench
npm test
npm run build
Set-Location D:\liuhecai
node tools/verification/verify-order-table-preview.mjs
```

浏览器套件顺序运行，自动管理独立5174/8789和测试状态。后端HTTP按后端交付启动专用8898。最后一条登录当前预览后只GET并注销，逐内容比较本轮备份；不要覆盖用户后来的数据以通过比较。

五张本地截图已目视检查（另含 2026-11-26 宽屏工具栏回归图）：`verification/local-statistics-desktop.png`、`local-statistics-mobile.png`、`local-order-performance-desktop.png`、`local-order-performance-mobile.png`、`verification/local-statistics-toolbar-2026-11-26.png`。业绩截图故意使用不等于逐行相加的API合计，验证summary直显，不是业务账务样本。源图107/108为625×880，109/110为1440×1000，112/113为375×812；实际图片尺寸不等于临时viewport请求。

## 预览与部署

[5180预览](http://127.0.0.1:5180/bet-details)已更新。8896确认无活动队列、共享读锁备份后完整重启，原进程环境保留，资金演示仍关闭。健康、业绩API和前端资源通过；原28单/12业务员/2反馈及9业务区逐内容不变。备份：`backend/runtime/preview-before-order-table-20261125.json`。

正式部署同步PHP服务和控制器、完整dist，再重启webman；只更新Vue会缺业绩API。无迁移或数据重算。回退配套前后端版本并重启，不删除或覆盖业务数据。

仍缺源站非空业绩/日结规则、真实结算/开奖源、争议与图片单、完整快捷语法、OCR/客户端、支付及完整后台角色页面。全站等价验收未完成。


## 宽屏统计工具栏微调（2026-11-26）

统计明细搜索框与查找/清除动作改为组合控件，调整业务员筛选、应用与删除按钮的宽度，并收紧页头按钮高度，减少宽屏下搜索组偏短及筛选组右移。新增 1580×900 桌面布局断言和 390×844 横向溢出/控件可见断言；统计订单专项 **9/9**、工作台 **11/11**、前端单元 **113/113**、Vite 构建 **166 模块**通过。截图：[`local-statistics-toolbar-2026-11-26.png`](./verification/local-statistics-toolbar-2026-11-26.png)；专项输出见[`order-table-layout-regression-2026-11-26.txt`](./verification/order-table-layout-regression-2026-11-26.txt)。
