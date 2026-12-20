# 真实解释候选与明确修正

后续更新：[录入起始词与短复式](quick-entry-aliases-implementation.md)已在限定位置补齐4条直接识别样例，当前engine v17/preview v19/trace v20。下文v16/v19及未实现直接别名属于本模块当时状态；当前实例复验请使用后续文档的verify-entry-aliases-preview.py，旧验证器保留对应版本证据。

2026-11-28。订单解析过程现在能收到真实后端候选。例如`三中三 假复式 01 02 03 04各10`保留原文不可保存，同时给出`三中三 复式 01 02 03 04各10`、四注40元的解释。点击“载入此解释重新试算”只改变编辑器和重新核对；原单仍保留，必须另行明确修改原文或提交新单。

## 源站观察与实现范围

先写[编码前契约](quick-interpretation-search-contract.md)，保存22条本地零候选基线，再取得两组源站只读trace（10+12条，登录槽已注销）：[第一组](evidence/quick-interpretations-live-20261128.json)、[单字编辑对照](evidence/quick-interpretation-edits-live-20261128.json)。没有提交源任务、下注、修改、配置或结算。

源7条非空候选证明`假复式/真复式/复假式/复式假`删除一字得到“复式”、`特假码`得到“特码”、`特码假红波`修正前3字“特码假”。同一原文有两处需要修改、两字距离或残留emoji时未取得候选。`红玻/红波波`无候选；源`复是/复始/复/特吗`有直接识别路径，这些直接别名仍存在本地缺口，不能借候选搜索伪造同等行为。未标价样例末尾04可被源解析为金额4；候选重新解析保持该结果，不补成各10。

`backend/app/support/QuickInterpretationSearch.php`从本地支持玩法/复式词生成单字删除候选，按原文位置和固定词序遍历。同一候选去重，不合并多处编辑、不改数字/金额/地区、不猜附言。每个结果先通过严格QuickParser，再用相同业务员、市场、期次和已发布快照复核整单saveable。拒绝词不能通过建议删除来绕过，停用玩法不会给出候选。原始trace的状态、金额、保存资格和解析明细保持原逻辑。

搜索最多2000字符、128位置、64次候选验证及8个结果；长文本仍保留正常解析，只跳过该搜索。规则生效时刻由ParserRuleRuntime::pin固定，候选验证不递归调用搜索。返回interpretedText、原文UTF-16半开corrections、replacement/reason、clauses、betCount和totalAmount。保留`interpretationSearchComplete=false`，本地有限词集并不是完整源词库/搜索，不能把搜完本范围说成源搜索穷尽。

`QuickTraceService.php`升级为`local-trace-20261128-v19`，旧traceCheck需重新核对；下注QuickParser版本、engine v16、previewCheck语义和既有订单不变。API/数据表无新增。前端复用已交付的候选展示与载入事件，没有变更Vue源码或dist。

## 验证与重放

22条源回执的候选有无、修正范围/文字、展开选择、注数及金额投影逐项通过，其中7条非空。不宣称原始状态/完整词法tokens或直接错字别名全字段等价。

服务66项覆盖源候选、明确重放、原文不自动放行、拒绝规则/玩法停用、UTF-16与CRLF、长度/尝试上限、真实任务拒绝坏词、明确40元落单、80元原文修改幂等及结算本金。11项既有服务套件均通过，详见[服务回归](verification/interpretations-service-regression-20261128.json)，包含原preview73、队列18、trace74、复核门禁44、图片门禁4、复式143、包额98、条件组合143、报价164、管理员回归121及当期统计36。

新建独立MySQL8.0.43、33307端口13项通过：候选读取零业务变更、坏词零单、明确四注40元、独立连接原文与金额、重启回执、80元建议不改原40、原建议不授权保存、第二项SQL故障全事务回滚、原请求重试及单次审计、重开订单结算80本金/1注中奖。25迁移重复SKIP，84表，触发器0，专用MySQL已关闭。

真实网页新增2项：实际候选→手机展示→载入只读核对而原单仍10元，以及明确原文修改→80元→丢失响应复用同请求。截图[手机候选](verification/interpretations-candidate-mobile-20261128.png)已检查。完整快捷回归、结算待复核回归和干净解压包证据见[本轮汇总](verification/interpretations-summary-20261128.json)。

首次服务脚本把配置allowed写为enabled，并误用参考计算器参数/金额字段；修正测试夹具后66项通过。MySQL首次以PHP严格类型比较内存80.0与JSON回执80失败，改为已有规范digest比较，未改产品。首次网页测试猜了不存在的重试按钮名，改用实际“保存修改”后2项通过。失败日志均保留。

```powershell
# D:\liuhecai；只运行隔离fixture/数据库
php backend/scripts/quick-interpretations-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite interpretations
python tools/verification/run-interpretations-regression.py

# D:\liuhecai\frontend；浏览器套件独占5174/8789，顺序执行
npx playwright test --config=playwright.interpretations.config.js --reporter=line
npm run test:quick -- --reporter=line
npm run test:settlement-review -- --reporter=line
```

## 部署与回退

升级前排空所有账号快捷/OCR、结算、删除、回归及统计任务，备份业务状态与安全sidecar。发布PHP后完整重启webman，不seed或改写历史原单。旧traceCheck只需重开/重试算，不能直接复用确认；原已持久化幂等回执仍应回读。

日常5180→8896已备份并重启，只调用认证、只读trace和preview验证40/20/170候选及两类无候选原文，未提交任务/订单/结算。37个非认证业务键SHA256、28单/12业务员/2反馈保持，无在途任务。备份`backend/runtime/preview-final-20261125.json.before-restart-20261128-082211`及对应.security；[只读回读](verification/interpretations-preview-20261128.json)。

```powershell
# 仅当前本地预览；只认证和只读核对，不提交业务
python tools/verification/verify-interpretations-preview.py
node tools/verification/verify-local-stack.mjs
```

最新完整源码/运行ZIP及校验见[发布汇总](verification/web-release-summary-20261128.json)，包内RUNBOOK有webman/Vue/MySQL部署，MODULES列模块，BETTING说明下注结算。上一包`releases/dafuhao-web-20261128-000532.zip`保留。回退时排空任务后成套恢复旧PHP，移除仅本轮新增的QuickInterpretationSearch.php并完整重启，前端/DDL不需回退；不能用旧业务JSON覆盖新增订单。本轮不重跑Nginx/TLS现场，源非零财务等价和完整搜索仍未证明。
