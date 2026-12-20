# 共享地区与玩法标题交付

2026-11-27。已根据[源站契约](quick-shared-title-contract.md)补齐独立标题、后置标题、多地区展开和trace原文证据。例：“澳门→特码01各10→香港→三中三→02 03 04各20”（各行独立）现在可预览为2注30元，香港确认后在本地分别保存两个市场的正确期号与金额。

## 代码与范围

- QuickHeaderPlan.php在规则归一后的MappedText上规划标题及地区范围，保留字节位置；支持前文回填、连续地区、行内地区并用和独立玩法标题。
- QuickParser.php逐地区验证期号、玩法、价格和选择，复用现有分金额块及组合算法；同一行失败时撤回该行全部展开计划。
- QuickTraceService.php消费同一语义段，不二次猜测上下文；保留原文UTF-16、标题来源、别名替换与待核附言。词数显示与未决块独立，未决块仍阻止保存。
- ParserRuleRuntime.php引擎身份升为literal-mapped-runtime-20261127-v5；preview/trace版本升为20261127-v8。旧身份队列/预览须重新确认，原订单快照不重算。

这些文件位于backend/app/support。没有新增数据库迁移或新增可配置规则category；此处是已观察的基础文法，不等于启用了REGION_TITLE或复杂条件DSL的任意配置。

## 实际验证

| 验证 | 当前结果 |
|---|---|
| 源站只读preview/trace | 27条，HTTP200/code0，独立登录槽全部注销 |
| 新服务/源fixture/最终JSON状态 | 124项通过 |
| 旧源预览基线 | 73/73，覆盖29玩法 |
| trace/范围/运行层/定时 | 74/67/109/41项通过 |
| 快捷队列/规则管理/回归案例服务 | 18/101/121项通过 |
| 真实网页提交与香港确认、取消、双地区订单回读、手机trace | 快捷套件14/14 |
| 独立MySQL8.0.43 | 12项；第二地区SQL故障后第一地区、明细、回执和app_state整笔回滚，原任务恢复后幂等重试 |
| 前端单元与构建 | 154/154，194模块 |
| 改动PHP语法检查 | 6/6，无错误 |

MySQL使用新建loopback实例和空validation库；22项迁移重复执行全SKIP，77表，测试触发器残留0，专用进程已关闭。其余服务与浏览器使用隔离状态；日常预览未写测试订单。源端从未入队或提交订单，本地写回结果不等同源站真实落单实证。

## 运行

~~~powershell
Set-Location D:\liuhecai
php backend/scripts/quick-shared-title-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite shared-titles
Set-Location frontend
npm run test:quick
npm test
npm run build
~~~

浏览器专项独占5174/8789，与其它浏览器套件顺序执行。源试算复采需要进程环境DFH_SOURCE_ACCESS、DFH_SOURCE_LOGIN、DFH_SOURCE_PASSWORD，可执行probe_quick_preview.mjs并传入本模块inputs JSON及一个新的输出路径；不要覆盖历史fixture。

## 部署与保留

已有环境同步上述PHP文件，确认所有账号没有PENDING/PROCESSING/PREVIEW任务，备份状态及安全sidecar，完整重启webman。无DDL、无需seed。日常8896已部署v5；重启备份为backend/runtime/preview-final-20261125.json.before-restart-20261127-221353及对应.security。

本地5180→8896认证只读回读已确认：双地区预览2注30元、trace为CONFIRMED、引擎v5；登录槽已注销，37个非认证业务键内容摘要不变，28单/12业务员/2反馈保持。回读命令为python tools/verification/verify-shared-title-preview.py；它仅适用于当前预览与本次基线，不创建任务。

回退须成套恢复兼容PHP并先处理在途任务；旧引擎不能正确复算新标题原文。保留已新增订单、任务回执和历史快照，不能用升级前整份状态覆盖新增业务。当前整体网站仍缺正式支付/非空结算、源后台成功写回和复杂规则DSL的等价性证明。

证据：[服务日志](verification/quick-shared-title-service-20261127.txt)、[网页日志](verification/quick-shared-title-browser-20261127.txt)、[MySQL摘要](verification/shared-titles-mysql-summary.json)、[预览回读](verification/shared-title-preview-20261127.json)。
