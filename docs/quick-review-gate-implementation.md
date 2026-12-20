# 快捷任务与解析页复核门禁修复

2026-11-28。按[修改前契约](quick-review-gate-contract.md)，修复本地同一原文在两个入口的矛盾：`三中三01 02 03 04各10`的解析页显示AMBIGUOUS、不可保存，但后台任务此前仍生成一张40元普通订单。修改前后都在独立JSON中实际运行，见[修改前](verification/implicit-pool-review-gap-before-20261128.json)与[修改后](verification/implicit-pool-review-gap-after-20261128.json)。源站正式任务写策略尚未取得，此处不将本地拒绝当作源端已证明行为。

现在仍可预览4注40元、查看原文和待核原因，但任务返回FAILED及`QUICK_COMPOUND_REVIEW_REQUIRED`，不生成订单。改为`三中三复式01 02 03 04各10`，或拆成明确三号码固定组合后再用新任务提交。`每注/每组`只是金额口径，不能代替“复式”声明。明确胆码/拖码不需要另补复式。

`QuickParser::implicitPool()`使用本次实际解析的segment判定是否为未声明的超量组合池。`QuickTraceService`和`QuickTaskService`复用这个判定，不增加第二套词法，也不重新解析原文猜测。队列在PROCESSING和PREVIEW处理时都检查，写入任何订单前拒绝；包含正常单据或其他彩种的整段同样不部分提交。失败任务保留原文和错误，相同ID重试返回原失败回执。

既有原单修改仍使用saveable门禁；OCR录单的真实RECORDING阶段通过同一快捷任务，失败回到REVIEW_REQUIRED。原始图片及已识别文字保留，用户明确修正后可保存。已记录的历史订单不因此删除或重新解析，结算继续使用保存的条目和配置，避免改变历史本金。

本轮运行时为 `literal-mapped-runtime-20261128-v16`；preview/trace语法版本仍v18，因为未改变选号和金额解释。旧引擎PREVIEW也需重新核对，不能跨版本继续提交。无新DDL，仍001–025、84表及29玩法/41配置分支。

在 `D:\liuhecai` 执行：

```powershell
php backend/scripts/quick-review-gate-smoke.php
php backend/scripts/quick-review-gate-image-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite review-gate
```

服务44项通过：号码/生肖/尾数组合、不中超量选择、生肖展开号码池、金额口径、跨玩法/彩种原子拒绝、PREVIEW恢复、明确复式和胆拖、原文修改、旧版本失效与历史明细结算。图片4项用合成识别文本隔离测试真实RECORDING/任务/修复链路，不冒充真实OCR识别引擎结果。MySQL14项验证持久失败、重启幂等、0订单/0子项、有效修正后关系明细、修改故障回滚、独立连接回读及唯一审计；专用33307测试实例结束后已停机。

在 `D:\liuhecai\frontend` 顺序执行，浏览器专项独占5174/8789：

```powershell
npm run test:quick -- --reporter=line
npm test
npm run build
```

新增网页流程验证失败原因可见、0订单、同ID重试仍失败、补写复式后生成4条各10元明细以及重新读取解析结果。[手机任务截图](verification/local-review-gate-task-mobile-20261128.png)已人工检查。完整快捷网页28/28、单元178/178及211模块构建通过；原复式、条件别名、平码/尾数、属性、队列、trace、统计、图片修复及结算回执服务回归通过，计数与日志见[汇总](verification/review-gate-summary-20261128.json)。

日常5180→8896已更新v16。升级前排空所有账号快捷/OCR、结算/删除/回归/统计任务，备份业务状态和SecurityStore或MySQL，发布Parser/Trace/Task/Runtime及完整dist后重启webman，不seed。[重启与备份记录](verification/review-gate-preview-restart-20261128.json)保留原状态和安全sidecar。

```powershell
# 只做认证、preview/trace和栈检查；不在日常提交任务
python tools/verification/verify-review-gate-preview.py
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

当前只读核验确认两个待核输入、明确复式、胆拖与分开的固定组合，金额和saveable一致；37个业务键摘要及28单/12业务员/2反馈保持。回退恢复配套PHP/dist、排空任务后重启，不覆盖业务状态；旧缓存重新核验。

源发布网页确实消费`disputedRowIds/disputedRecognizedAmounts/disputedRecognizedRebates`并显示独立争议行，见[静态读取证据](evidence/disputed-workbench-read-static-20261128.json)。这证明源客户端支持服务端返回的争议单，但不能推断哪个任务原文会生成它、是否入账或怎样结算。因此本地“待核不自动生成普通订单”仅修复本地一致性，不等于完整复制源端争议单持久化。源正式队列/非空争议单写回、非零结算账本和全站等价仍未证明。
