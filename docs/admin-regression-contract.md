# 回归案例工作台：编码前清单与实现契约

2026-11-25。本清单在生产实现之前编写。目标是补齐现有只读“回归案例”摘要，使已观察的页面操作能够保存、运行和回读真实本地状态；不把客户端静态定义或localhost合成响应当作源后台运行证据。

## 证据与覆盖

当前直接GET三份发布资源均为200且与保存哈希一致，见[资源核对](./evidence/admin-regression-live-assets.json)。[静态清单](./evidence/admin-regression-static.json)定位14个请求helper、34个setup函数和三个组件；[格式化组件](./evidence/admin-regression-formatted.txt)与[作用域样式](./evidence/admin-regression-scoped.css)提供页面布局及交互依据，原组件范围为AdminDashboardView-DsqiYWN1.js UTF-16 301065–331522（末端不含）。详细字段和证据边界汇入[字段审计](./evidence/admin-regression-fields-audit.md)。源管理员会话仍不可用，源数据库及审核后端策略未知。

本轮覆盖清单：粘贴原文创建；澳门/香港、期号、关键字、状态过滤及20条分页；全部/待审核/待修改/待验收/已修复/解析正确/不确定计数与分布；金标与回收站；选中案例批量回归；整期回归及进度；去重；详情中的解析过程、手工预期、人工意见、回归记录与审核历史；导出；本环境cc133来源及JSON文件迁入；删除与恢复。以上已从客户端逐项定位，先依此编码，再以服务、HTTP、数据库、浏览器和截图验证实际实现。

## 页面和交互

主页面保留源布局：标题和迁入按钮、粘贴表单、状态概览、筛选和批量操作、案例列表/分页。详情以遮罩工作台展示原文与来源错误、年度生肖上下文、当前发布规则版本、解析过程、归一化/词元与来源、结果概览、期望明细和人工意见。记录页显示最近10次运行、最近20次审核，底层保留全部记录。导出提供该案例完整证据JSON。

录入原文最多60000字符，原样保存；业务快捷入口继续保持20000字符上限。导入文件最多5MiB、每批1–200条，须有sourceUrl、account、rows，account按源组件只接受cc133或cc133@qq.com；每条须有id、原文、彩种和期号。sourceUrl仅作来源元数据，不触发远程网络请求。默认本地无该账户或订单时显示实际空列表，不能用演示行替代。

关闭/换模块时保护未保存修改，写入中禁止重复动作；会话切换及迟到读取不能覆盖新状态。未知写响应保留原requestId和完整请求体重试；已知版本冲突保留输入，让用户读取新版本后主动重提。复用程序结果只填入预期编辑器，须人工勾选确认，不自动成为正确答案。解析没问题按钮需绑定当前可见运行记录，不能确认另一个案例或旧上下文。

## 接口

共同前缀 `/api/admin/regression-cases`，仅SUPER_ADMIN。所有GET只读；所有写操作增加本地requestId幂等字段，涉及单案例审核/动作沿用源revision；全局导入/去重等使用列表expectedRevision。这些并发字段是本地实现扩展。

| 方法与路径 | 已观察字段与结果用途 |
| --- | --- |
| GET `/` | issueNumber、keyword、lotteryCode、reviewState、page、pageSize；列表、summary、总数和当前页 |
| GET `/{id}` | 案例、详细expected、最近runs/events、来源证据 |
| POST `/` | rawText、lotteryCode、issueNumber、sourceAccount、category、reviewNote；创建后打开详情 |
| GET `/options` | 玩法选项 |
| GET `/context` | 当前referenceYear、yearZodiac、ruleVersion、各彩种issues |
| POST `/{id}/inspect` | referenceYear、yearZodiac；实际parseResult、actual、expected和differences |
| POST `/runs` | caseIds；所选案例真实运行结果 |
| POST `/{id}/audit` | revision、decision、category、note、expectedNote、context、expected、runId；保存人工审核 |
| POST `/{id}/actions` | revision、action、runId；ADD_GOLD/REMOVE_GOLD/DELETE/RESTORE/ACCEPT |
| GET `/import-preview` | issue；本地cc133来源订单预览 |
| POST `/import` | sourceUrl、account、rows；迁入数量及已存在跳过数量 |
| POST `/deduplicate` | issueNumber、lotteryCode；软删除重复数量、受保护数量 |
| POST `/run-period?progressId=...` | issueNumber；源组件长请求结束后消费完整items |
| GET `/progress/{progressId}` | state、total、completed及各解析状态、通过/失败/未审核计数 |

本地整期运行采用明确的异步时序扩展：POST提交持久作业后返回progressId/state/total，Vue继续轮询至COMPLETED/FAILED并读取真实items。Windows单HTTP进程不能在同步长解析期间响应进度，故不制造计时百分比。worker每次在事务内处理一条并保存计数；GET不能驱动作业或写入数据。同progressId及requestId重试不得创建第二份作业。

## 数据和运行不变量

使用既有 `app_state.state_json.regressionState`，包括全局revision、cases、jobs和receipts；cases保留不可变原文、来源、revision、审核/工作流状态、expected、gold、软删除时间、完整runs/events。无新DDL，不把已有设计表误称为已接入仓储。MySQL沿用根状态行锁与事务；JSON模式为开发存储。

运行使用当前已发布解析快照及案例显式年度生肖，临时上下文只存在于运行副本；不发布规则，不修改年度配置，不下单，不改业务原文、钱包或历史订单。整期作业固定开始时的案例revision、预期hash、年度上下文和发布身份，重启续跑；案例或发布版本变化后旧结果标STALE并保留证据，不更新为当前通过。

expected结构为statuses（允许的整单状态集合）、amountComplete、totalAmount、recognizedAmount、betCount、按序clauses及unresolvedTexts。clauses含region/play/selection/expandedNumbers/amountScope/unitAmount/betCount/totalAmount；选择文本及展开文本保持顺序和重复，金额按分比较。比较全部这些字段，不能只用总额判定正确。未设置预期为UNREVIEWED，解析异常为ERROR，不得当作PASSED。

已有业务trace尚未实现完整候选解释搜索，interpretationSearchComplete为false。回归专用comparisonComplete只在当前已实现语法中可证明完整的确定性CONFIRMED分支（无未决/歧义/诊断）或明确REJECT_WORD拒绝时为true，comparisonScope标为LOCAL_SUPPORTED_GRAMMAR；该分支可进行全字段预期比较。未完成解释核对的其他分支不能PASSED，即使现有投影字段相等。前端必须区分“当前语法核对”与“完整解释搜索”，不得同时宣称不能判定通过又显示通过，更不能将受限本地核对当作源站语法等价证明。

人工decision包括PENDING、INCORRECT、CORRECT、UNCERTAIN；VERIFY/FIXED根据人工状态与运行证据转换。INCORRECT案例在有效预期下回归通过进入VERIFY，人工ACCEPT必须绑定当前最新通过记录才能进入FIXED；后续失败必须显示回退。CORRECT仅确认当前运行，不暗中生成详细预期。ADD_GOLD要求有效人工预期、上下文和意见，允许尚未修复的失败案例；回归金标与规则工作台金标独立，不擅自改写发布门禁。

去重以相同期号/彩种/来源账号/精确原文识别，保留来源与历史，不跨来源账号合并；已有人工审核、预期或金标的案例受保护，其他重复项软删除并记录合并目标，可恢复。来源列纳入键由源按钮title直接支持；源后台更精细的来源识别与保护政策未实证，该部分属于本地明确实现。

## 验收与剩余边界

验收必须包含完整审核闭环、失败金标保留、所有预期字段差异、上下文还原、发布/审核并发与旧运行拒绝、任务进度/重启/幂等、导入去重/回收、越权拒绝、无业务状态污染，以及桌面和390px界面核对。先完成这些测试再更新日常预览；预览数据须备份并逐内容比较，不在预览创建案例。

源管理员实际行为、完整解析语法与其余28类规则、支付结算、OCR/客户端和全站视觉等价仍未证明。本工作台只能运行已实现的解析能力；应展示真实失败/诊断，不能让案例“通过”掩盖解析器能力缺口。
