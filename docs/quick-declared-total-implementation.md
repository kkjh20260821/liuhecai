# 声明合计核对交付

2026-11-27。按[源端契约](quick-declared-total-contract.md)恢复“合计/总计”声明、精确金额核对、分段与整单范围及原文证据。声明不会成为新投注条目，不会覆盖明细金额。

“特码01各0.1 02各0.2 合计0.30”可计算并保存两条明细0.10、0.20；写“合计0.31”时preview仍返回实际0.30，trace标整单待核对、saveable=false，网页修改不发写请求，队列最终拒绝落单。本地队列拒绝是明确确认策略，不声称已验证源站任务最终状态。

## 代码

- backend/app/support/QuickDeclaredTotals.php：在已归一MappedText上提取声明，等字节遮罩保留所有选择和金额位置；以整数分核对，输出逐个checks、scope与source，不截断三位小数。
- QuickParser.php：复用实际明细语义计划，声明与标题/复式/双地区读取共存；preview继续返回真实明细金额。
- QuickTraceService.php：将声明附至实际子句，保留所有不匹配警告；整单状态和saveable独立于子句是否CONFIRMED。已确认无关附言不能绕过总额核对。
- QuickTaskService.php：最终复算发现声明不匹配或声明未决片段时，任务FAILED、QUICK_TOTAL_REVIEW_REQUIRED，订单不增加。
- ParserRuleRuntime.php：引擎v7；preview/trace版本v10，旧引擎任务/证明必须重做确认。
- frontend/src/components/QuickTraceDialog.vue：展示原文合计、本段/整单、实际明细和每次检查；错误保留黄色待核对与暂算金额，修正后才能保存。

无新增数据库迁移，也不增加任意可配置TOTAL_MARKER或条件DSL执行能力。历史订单与配置快照不重算。

## 验证与复现

~~~powershell
Set-Location D:\liuhecai
php backend/scripts/quick-declared-total-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite declared-total
Set-Location frontend
npm run test:quick
npm test
npm run build
~~~

26条源站preview/trace均HTTP200/code0，独立登录槽已注销，没有源任务/订单/配置写入。实际对照范围为声明字段、checks与匹配状态、子句/选择/上下文/声明词元的UTF-16范围、规范命令和不匹配警告；完整源解析token流、其他解释候选和所有诊断警告不在等价证明内。服务fixture及JSON落单/替换/幂等/错误拒绝/原文保护共186项通过。

快捷网页完整16/16，最终总额专项1/1；前端单元154/154，Vite194模块构建，改动PHP7文件语法检查通过。旧源预览73/73、trace74、计价范围67、复式143、共享标题124、规则运行109、定时41、队列18、规则管理101及回归案例121项通过。浏览器使用独立5174/8789，与其它套件顺序运行；截图为verification/local-declared-total-mobile-20261127.png。

MySQL8.0.43独立新实例/空validation库13项通过：0.10+0.20按关系表精确读回0.30；保存30.00时第二条明细SQL故障，旧订单/明细、审计、回执与app_state全部回滚；去故障后同请求重试一次，丢回执重放不新增版本。后台队列拒绝不匹配合计且SQL订单不增加。22迁移重跑全SKIP、77表、触发器残留0，专用进程已正常关闭。

## 部署

成套同步上述PHP与Vue dist，所有账号在途快捷队列为空时备份业务状态及安全sidecar，再完整重启webman；无DDL，不seed。日常5180→8896已部署v7，重启前队列为0；备份为backend/runtime/preview-final-20261125.json.before-restart-20261127-225433及对应.security。回退需先处理在途任务并保留新增订单与回执，不能以升级前整份状态覆盖新业务。

本地认证回读命令为python tools/verification/verify-declared-total-preview.py，仅读preview/trace并注销，使用本次预览基线。结果保存在[预览证据](verification/declared-total-preview-20261127.json)，完整索引为[验证摘要](verification/quick-declared-total-summary-20261127.json)。

源站正式落单、支付/结算、管理员/财务成功写语义、复杂规则DSL和全站视觉等价仍未证明。本轮只证明已观测声明文法与本地持久化。
