# 解析规则工作台：实现、验证与部署

2026-11-27编辑器对齐增量：按留存发布组件的实际loopback回放修复分类切换的目标保留/清空、后置拖的EQ条件回显，并补齐两段条件规则说明。[修改与复现](./parser-editor-source-alignment.md)。本增量不扩展PHP执行能力。

2026-11-25。先完成[编码前清单](./admin-parser-contract.md)，再实现本模块。当前交付贯通本地草稿、试算、金标、发布、业务解析及回滚；**不代表源站全部 41 类规则语义、源后台服务或全站已复刻完成**。

## 调查与页面

原站当前入口、后台 JS 和 CSS 与保存资源哈希一致，见[资源核对](./evidence/admin-parser-live-assets.json)。[字段审计](./evidence/admin-parser-fields-audit.md)覆盖 13 个内嵌菜单、41 个 category、号码集合和特殊条件表单；407 条作用域 CSS 用于布局参考。

[源组件离线重放](./evidence/admin-parser-offline.json)在 localhost 合成数据下访问 13 个菜单，记录 19 次请求、零页面异常及 390px 无页面横向溢出。外网被阻断；无关的后台通知接口没有映射，不把它们计入本模块接口覆盖。该重放不是原站后台登录成功，也不证明合成数据是源后台数据。

Vue 已实现彩种年份、生肖/波色快照、快捷条件、五组规则列表/编辑、试算对比、金标管理/筛选、受控修复、发布/回滚及日志。编辑内容与读取结果分开；保存带版本与请求编号，丢响应可用同一编号重试。离开未保存编辑需确认，提交期间阻止重复操作，换会话后的迟到响应不能覆盖新页面。

首次进入无当前结果的金标页、保存或确认案例后会自动运行金标，使用最新revision和新的运行请求编号。归一化变化、真实词元及原文范围先以可读卡片展示，JSON仅作折叠详情；交互和视觉验证见[前端交付](./admin-parser-frontend-implementation.md)。

## 实际运行能力

| category | 当前本地可执行的明确子集 |
| --- | --- |
| PLAY_ALIAS | 句首（可位于地区后）的字面别名；目标为已实现 PlayRules 代码 |
| ZODIAC_ALIAS | 字面词映射到单个标准生肖 |
| DIGIT_ALIAS | 字面词映射到单个 ASCII 数字 0–9 |
| REGION_ALIAS | 句首字面词映射 MACAU / HONGKONG / HONG_KONG |
| WAVE_ALIAS | RED/BLUE/GREEN 或红波/蓝波/绿波 |
| NUMBER_PROPERTY_ALIAS | 映射到当前快照实际存在的号码属性 |
| AMOUNT_UNIT | 金额后缀 YUAN/元，元值不作倍数转换 |
| AMOUNT_SCOPE、AMOUNT_BINDER | EACH_NUMBER、EACH_TAIL、EACH_ZODIAC、EACH_COMBINATION；与实际选择类型共同校验 |
| SEPARATOR | SPACE、COMMA、CLAUSE、NEWLINE 或指定逗号/分号 |
| NOISE_WORD | 连续字面词替换为空白，保留来源编辑 |
| REVIEW_WORD | 原文连续完整词命中则待复核，展示去词后暂算值，不能直接记账 |
| REJECT_WORD | 原文连续完整词命中则整单拒绝，不计算金额 |

以上为 **14 个 category 的受限实现**（含已由 QuickParser 消费的 `DRAG_MARKER`）；完整目标与顺序说明见 [运行层支持矩阵](./admin-parser-runtime.md)。规则先按分隔/数字/地区/玩法/选择/金额等固定阶段执行，每个阶段采用本地确定性排序（priority 降序、id 升序）与单次字面替换；这不是对源后端冲突策略的断言。能力检查逐项校验目标、条件、时间、冲突与号码映射。非空条件 DSL、正则、PACKAGE_TOTAL、其余复杂类别等启用项会阻止试算/发布；`effectiveTime` 经过 ISO 校验并按运行时钟延迟激活，未到时间不会命中。

快捷条件号码表覆盖八类，严格接受 1–49 唯一整数。启用/停用、别名、号码既影响解析，也影响业务快捷条件接口；发布前正式版本不变。同步年度基线会更新未编辑的默认生肖分组；显式编辑过的号码集合保留其内容。跨年不存在的默认五行条目不会伪造。 正式解析另外按当前彩种期号临时派生年度生肖号码和默认生肖分组，不修改不可变发布快照；因此公历跨年不需要为生肖自动映射单独手工同步或重新发布。

`MappedText` 记录 UTF-8 字节处理与原文 UTF-16 范围。变长、链式替换及非连续来源保留来源集合；QuickParser 产生真实 selector 和展开信息，QuickTrace 使用相同结果解释，解决波色解析成功却无选号结构的问题。源 trace 的 CRLF 展示字段保留已捕获行为，真正用于解析的 `effectiveNormalizedText` 和完整 `mappingEdits` 单独提供，不能把展示换行偏移用于原文定位。

`tokens` 来自解析器实际消费的前缀、selector和金额捕获，包含REGION、PLAY、NUMBER、ZODIAC、TAIL、NUMBER_PROPERTY、AMOUNT_BINDER和AMOUNT；每项保留normalizedText、sourceSpan/sourceSpans与sourceMapping，不运行第二套分词推测。

## 状态、门禁和修复

`ParserRuleConfig` 的 published 是不可变快照，draft 可编辑；发布代次 generation 只能递增，回滚也递增。身份 `{generation,snapshotHash,engineVersion}` 进入预览校验、trace 校验、任务和订单配置。历史订单不随配置改写。AccountStore 仅向业务分区提供发布快照和代次，不能把业务写入回传到全局规则配置。

金标四项核对状态、有效块数、注数和分金额。UNSUPPORTED 的执行数量为零，诊断段仍保留在 trace。零案例、暂定案例、能力诊断、基线未同步或任一失败都不能发布。结果绑定草稿 hash、基线 hash、引擎版本及案例 revision/hash；发布时在锁内重新检查并重跑。MySQL 对 JSON 对象重新排序不会造成误判，内容身份使用规范化摘要。

“确认解析”只保存案例。修复只支持一种可证明方案：从已保存停用规则中找到唯一能修复当前正式案例的候选，且启用后全部金标和基线门禁通过；应用时重新计算，只启用草稿规则，不发布、不下单、不修改预期答案。没有候选、多个候选、其他案例失败或复杂 DSL 时返回明确诊断，应用被拒绝。完整源自动修复算法仍未实现。

每次写入要求 `expectedRevision`、`requestId`；同编号同请求返回原回执，不同内容冲突。审计保存每次目标快照、代次、动作和原因，后次回滚不会覆盖历史原因。没有强制跳过金标的发布路径。

## 文件与数据库

- 页面：`frontend/src/components/AdminParserRules.vue`、`frontend/src/admin-parser.css`、`frontend/src/domain/adminParser.js`；由 `AdminView.vue` 接入。
- 管理与版本：`backend/app/support/AdminParserService.php`、`ParserRuleConfig.php`；接口由 `ApiController.php` 分发。
- 执行：`ParserRuleRuntime.php`、`MappedText.php`、`QuickParser.php`、`QuickTraceService.php`；队列、插入、复核和账户投影同步接入。
- 真实存储：现有 `app_state.state_json` 中的 `parserRuleConfig`，结构含 revision、generation、published、draft、history、goldCases、goldRevision、goldRun、audit、receipts。没有新增规范化表或迁移；现有任务也实际保存在 app_state。不能将设计表 `quick_tasks` 误称为已接入仓储。

MySQL 使用 InnoDB `SELECT ... FOR UPDATE` 与同事务提交；JSON 文件模式仅供开发，不提供进程崩溃时的数据库级保证。当前把金标运行放在全局锁内以保证门禁一致，适合此版本的受限数据量；大规模规则、案例和多账号吞吐尚未压测。

## 复现与验证

完整数字、日志和截图索引见 [验证摘要](./verification/admin-parser-summary.json)。核心命令：

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-parser-smoke.php
php backend/scripts/parser-rule-runtime-smoke.php
node tools/verification/verify-admin-parser-http.mjs
Set-Location frontend
npm test
npm run test:admin-parser
npm run build
```

HTTP 脚本独占 8791 并自动创建隔离状态。浏览器套件独占 8789/5174，应与其他浏览器套件顺序执行。测试不使用日常预览状态，也不调用原站写接口。

MySQL 专项使用新的本机 validation 库，不能在已有业务库执行。启动独立本机 33307 实例并创建全新 `dafuhao_parser_<唯一后缀>_validation` 数据库，再设置环境变量：

```powershell
$env:DB_DRIVER='mysql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='33307'
$env:DB_NAME='dafuhao_parser_<唯一后缀>_validation'
$env:DB_USER='<验证账号>'
$env:DB_PASSWORD='<验证密码>'
php backend/scripts/migrate.php
php backend/scripts/verify-admin-parser-mysql.php
```

实际 MySQL 8.0.43、001–018 迁移和 25 项断言通过，包括两个真实 SQL 失败回滚、跨连接/新进程读取、旧任务失败、新任务记账、历史订单保持、两进程争同 revision 只有一个提交。故障注入 trigger 在 finally 中删除。

人工功能回放：后台“规则配置”新增 PLAY_ALIAS，别名 `组合别名`、目标 `ER_ZHONG_ER`、条件 `{}`，保存；试算 `组合别名 01 02 各10`，草稿应为 1 注/10 元；确认加入金标、运行金标、发布，再在业务预览核对 1 注/10 元。回滚到基线后，发布代次继续增长，之前的预览/任务不能复用。此操作应在隔离验证账号执行，日常预览验收没有创建这条规则。

## 升级和剩余范围

成套部署 PHP 与构建后的 Vue，完整重启 webman；安装步骤见 [部署文档](./deployment.md)。升级前确认所有账号队列没有 PENDING/PROCESSING/PREVIEW，备份当前状态；不重新 seed。读取工作台本身不持久化默认 parserRuleConfig，首次成功管理写入才初始化冻结快照。

一旦发布规则，不能回退到忽略 parserRuleConfig、代次或订单快照的旧解析代码。业务回退使用“回滚版本”，保持审计和代次；不要覆盖整份旧数据库丢弃新单据。代码回退只能使用兼容此状态结构的版本。

尚未完成：其余复杂规则和完整条件 DSL、源后台动态 targets/真实数据/政策、源端全量自动修复、完整解析语法、支付与结算、OCR/桌面客户端、其他后台模块和全站视觉等价验收。总目标继续保留。


当前日常预览已更新：前端 `http://127.0.0.1:5180`、webman `8896`（更新时 PID 22180）。模块升级前备份 `backend/runtime/preview-before-admin-parser-20261125.json`，词元补齐前另备份 `backend/runtime/preview-before-admin-parser-tokens-20261125.json`；[只读预览核对](./verification/admin-parser-preview-http.json)证明 28 单、12 个业务员、2 条反馈及 33 个非认证键逐内容保持。没有在日常预览创建规则、金标或发布版本，GET 仍返回未持久化基线 revision/generation=0。

```powershell
node tools/verification/verify-admin-parser-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-admin-parser-20261125.json
```

该对照命令仅适用于备份之后没有其他合法业务变更的情况。测试数据库 33307 已正常关闭，故障注入触发器已移除。
