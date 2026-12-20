# 回归案例后端实现

2026-11-25。按照[编码前契约](./admin-regression-contract.md)实现；源发布组件定义了页面字段与调用路径，源后台实际审核政策尚未验证。以下为当前本地执行模型。

## 文件和接入

- `backend/app/support/AdminRegressionService.php`：列表、创建、审核、动作、迁入、去重、运行记录、持久作业及进度。
- `backend/app/support/RegressionCaseParser.php`：历史上下文副本、实际解析、语义投影、完整预期校验和差异比较。
- `QuickParser::parse(..., bool $partial=false, int $maxRawLength=20000)` 与 `QuickTraceService::analyze(..., int $maxRawLength=20000)` 增加内部长度参数；业务入口仍默认20000，回归服务明确使用60000。HTTP输入不能改写此内部参数，5000注上限保持。
- HTTP集成调用 `handle($token,$method,$path,$input=[],$query=[],$ip='')`；其中path为去除 `/api/admin/regression-cases` 后的相对路径。
- 后台worker调用 `tick(): void`，每次只提交一个真实案例。GET进度不驱动作业。

## 存储、权限和请求回执

实际保存于既有 `app_state.state_json.regressionState`：全局revision、cases、jobs、receipts。无新增DDL。cases包含不可变原文与来源、人工版本、预期、审核状态、金标标记、软删除、全部runs/events；列表省略大体积证据，详情完整返回，前端仅限制展示数量。jobs保存开始时的案例快照、发布快照、运行身份、累计结果和逐项计数。所有GET都不初始化持久桶。

全部端点要求独立管理员会话及SUPER_ADMIN。所有POST要求requestId；幂等键按管理员登录身份与requestId区分，同时绑定动作、完整正文及查询。精确重放先返回旧回执，随后才判断当前版本；相同编号不同内容返回409。创建/迁入/去重/整期运行要求expectedRevision；审核/动作要求case.revision；inspect/runs自行绑定运行快照，不要求全局列表版本。

人工动作提高案例revision和全局revision；解析只追加运行并提高全局revision。MySQL使用现有根状态事务及行锁，SQL提交失败连同事件、进度、计数、回执整体回滚。JSON开发存储不具备数据库级进程崩溃保证。完整原文与历史可能使JSON状态持续增长，本实现未证明大规模案例吞吐能力。

## 真实解析与通过条件

试算复制当前状态，并在副本中恢复案例明确指定的年份/生肖、相应号码表及临时期次。它读取已发布规则，不运行草稿；不保存全局生肖、发布配置或业务单据。未经编辑的默认生肖号码集合随历史上下文恢复，显式编辑的集合保留。缺少跨年依据的五行不自动编造。

actual由QuickTrace的真实selector、展开号码、金额和未识别片段生成。选择字符串遵循已观察的源显示helper：数字两位、生肖为“兔肖”、尾数为“1尾”、固定组为“[兔肖、鼠肖]”、拖头为“胆：01；拖：02、03”；保留顺序和重复。该helper来自 `QuickParseTracePage-5n2w14q8.js` 的 `b/x`，源后端actual字段精确串行化仍未知，不能把示例JSON当作源API响应。

原QuickTrace把已解析的胆码和拖码压平成选号列表，本次补齐parser-owned `bankerSelectorCount`，再由trace将实际消费的selectors分成bankers/drags。每个选择仍保留UTF-16原文来源，组合来源覆盖原文中的拖头段；不运行第二套文字解析。QuickParser/QuickTrace语义版本均升至v7，RegressionCaseParser升至v2，旧预览、运行和审核证据不会按新语义复用。

详细预期比较全部字段：允许的整单statuses集合、amountComplete、分金额、betCount、按序clauses的region/play/selection/expandedNumbers/amountScope/unitAmount/betCount/totalAmount，以及unresolvedTexts。金额按分比较；选择不排序、不去重。没有预期为UNREVIEWED，真实解析异常为ERROR。纯解析异常会保存一条ERROR证据，不会让整期作业永久卡在相同案例；数据库异常仍抛出并回滚，不被此捕获吞掉。

只有已知确定性CONFIRMED且没有未决、歧义或能力诊断，或明确命中整单拒绝词时，`comparisonComplete=true`。此时范围为 `LOCAL_SUPPORTED_GRAMMAR`。原 `interpretationSearchComplete=false` 继续表示完整候选解释搜索未实现；前端区分这两个状态。AMBIGUOUS或未知片段即使金额投影相等，也不能PASSED。人工金标允许保留这些真实失败，不能为了让测试通过放宽解释能力门禁。

运行身份绑定发布generation/snapshotHash/runtime版本，以及QuickParser、QuickTrace、RegressionCaseParser各自语义版本。MySQL对JSON对象键重排不会改变上下文或摘要判断。更换发布版本后旧run不能验收；代码版本更新后旧作业直接FAILED，不把新代码执行结果贴上旧版本标签。

## 审核和作业

人工auditState为PENDING、INCORRECT、CORRECT或UNCERTAIN；VERIFY/FIXED由证据推导。错误或待确认案例在当前人工预期下通过后进入VERIFY；ACCEPT须指定最新有效通过run。相同版本再次通过保持已验收状态，后续失败回到INCORRECT。CORRECT只确认当前可见运行，不生成详细预期或金标。

ADD_GOLD要求已保存的合法详细预期、上下文和意见，允许当前失败案例成为金标；它只改回归案例gold，不改规则工作台发布金标。删除移入回收站、移出金标并保留原文/来源/全部证据；恢复不自动恢复gold。

整期POST返回持久作业，页面轮询真实进度。每个tick处理一个案例并在同一根事务提交run和计数，重启从已完成数量后继续，多worker争用根锁不会双提交。作业固定期号下全部地区的初始案例（不偷偷应用当前地区筛选）；单期超过2000条会明确拒绝，请分批选中运行，不能静默截断。案例revision、预期、上下文或当前发布身份变化后，结果保留为STALE，不替换案例当前结果。管理员凭据消失、停用、降权或版本改变会终止作业。

## 迁入和去重

导入仅接受cc133/cc133@qq.com、1–200行、最多5MiB；sourceUrl只是元数据，不发网络请求。所有行先完整验证，后统一提交；同sourceUrl、规范化来源账号和来源id只迁入一次，回收站中的来源记录也不会再次复制。来源id仅允许非空字符串或正整数；不把数组/布尔值强制转换成来源编号。来源原始记录完整留存，来源意见不能自动成为本地审核或金标。

本地预览只读取本环境cc133账户指定期次的真实已保存原文；无账户或无单据返回空rows。去重按同一期次、地区、来源身份和精确原文分组，优先保留含人工审核内容的案例；额外受保护案例不删，其余软删除并记录保留目标。不同来源不会合并。

## 复现

在项目根目录运行以下隔离验证，不使用日常预览数据：

```powershell
php backend/scripts/admin-regression-smoke.php
php backend/scripts/quick-parser-golden.php
php backend/scripts/quick-trace-smoke.php
php backend/scripts/parser-rule-runtime-smoke.php
php backend/scripts/admin-parser-smoke.php
```

独立MySQL与真实HTTP验证由主任务汇总；脚本分别为 `backend/scripts/verify-admin-regression-mysql.php` 和 `tools/verification/verify-admin-regression-http.mjs`。MySQL脚本仅接受本机33307的全新 `dafuhao_regression_*_validation` 库，不能指向业务库。服务日志 `docs/verification/admin-regression-service.txt`；关联解析日志均为 `docs/verification/admin-regression-*.txt`。
