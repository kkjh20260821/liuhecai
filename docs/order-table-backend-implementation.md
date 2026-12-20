# 订单展示与业务员业绩：后端交付

2026-11-25。根据 [编码前契约](./order-table-contract.md) 实现只读展示。正常录单仍是 `RECORDED`，没有新增结算引擎、错误订单生产、数据表或迁移。仅新增两项服务、调整查询汇总和API读取出口；未修改前端或日常预览状态。

## 接口和字段

- `GET /api/bets`、`GET /api/bets/tema`：保留原 `status/totalAmount/salespersonName`，增加 `displayStatus/amount/salesperson/rebate/win/settlement/rebateDerivedFromSnapshot`。`RECORDED` 的展示状态为 `PENDING`，真实状态不变。分页、筛选及revision语义不变；汇总覆盖全部匹配订单。
- `GET /api/bets/tema/{id}/items`：保留子项身份、历史赔率和归属，增加规范化 `orderStatus/resultStatus`、`rebateAmount/winAmount/rebateDerivedFromSnapshot`。只有父子都已结算且持久中奖额有效、结果标记不矛盾时，才返回可中奖高亮的 `SETTLED/WON`。
- `GET /api/bets/tema/salesperson-report?date=YYYY-MM-DD`：date必须为严格合法日期；额外查询参数和缺失date为422。POST/PUT/PATCH/DELETE/HEAD为405；未登录401；沿用共享订单的业务模块权限，受限ADMIN需要 `BUSINESS_SALESPERSONS` 或 `BUSINESS_ORDER_REVIEW`。

report响应为 `date/rows/summary/scope/viewRevision`。每行含 `salespersonId/salesperson/amount/rebate/win/settlement`，summary含同样四项金额。金额统一两位小数字符串或null。目录顺序为初始行序；有历史订单的删除业务员追加在活动目录后，同一人的历史姓名使用该日账本中首条保留姓名。

scope明确声明本地 `Asia/Shanghai` 的 `createdAt` 日历日，起点含、次日午夜不含，跨市场/期次，不计manager及软删除订单；当前目录无单业务员返回零行，删除业务员的历史单仍参与统计。无时区记录按上海解释，带偏移时间先换算。无效持久时间不计入任一日，`excludedInvalidDateCount`记录当前账号非manager、非删除账本中的无效时间数量。`sourceScopeKnown=false`，不宣称该口径等于源站日结。

## 金额读取规则

`OrderDisplayProjection`为纯函数，不读取存储或当前业务员配置：

1. 金额最多12位整数、2位小数；不接受科学计数法、空白、布尔、非有限数或额外精度。转换和累计使用整数分，输出不经过浮点格式化。
2. 子项返水优先使用持久 `rebateAmount`；缺字段时才按子项持久比例或父单历史 `configSnapshot` 推导，按每子项分四舍五入并标记来源。无效比例/历史开关/变体保持未知；缺配置不取现行默认配置。
3. 父金额与非空子项金额相矛盾、父返水与完整子项返水相矛盾、父中奖与子项中奖相矛盾，分别返回null。旧订单没有子项时，有效持久父金额仍可展示；没有子项返水且无父返水时保持未知。
4. 中奖只读已结算订单/子项的持久 `winAmount`。结算只读已结算订单的持久 `settlementAmount` 或 `settlement`，允许负数，前提是金额、返水和中奖已知；不依据公式推导或校正结算方向。两个持久结算字段相矛盾时为null。
5. 某项汇总只要含一个未知值，该项为null；空集合四项都是`0.00`。因此未结算业绩可以有已知投注、退水，同时中奖和结算未知。

`OrderQuery::page`仍返回原始订单，revision仍对原始筛选内容计算；只用纯投影生成summary。`ApiController::orders`在HTTP出口追加别名。导出继续读取原始行并执行其独立严格投影，不形成循环或对展示行二次派生。既有导出保留父返水尾差的规则与本次保守展示的“矛盾为null”不同，未修改导出行为。

`SalesReportService`只读一次账号业务快照，目录和订单来自同一版本；不会从分页数据或目录现行配置计算金额。损坏的目录/账本、重复业务员ID或匹配日重复订单ID返回409。服务无写入；现有JsonStore初始化和认证会话维护机制仍由通用框架负责，HTTP验证比较初始化后的完整状态内容及业务状态。

## 验证与回放

服务专项与HTTP测试位于 `backend/scripts/order-table-smoke.php`。独立运行服务断言：

```powershell
Set-Location D:\liuhecai\backend
php scripts/order-table-smoke.php
```

HTTP使用独立8898端口和 `verification-order-table-*.json`；不要复用日常预览或浏览器测试8789端口。终端一：

```powershell
Set-Location D:\liuhecai\backend
$env:APP_HOST='127.0.0.1'
$env:APP_PORT='8898'
$env:DB_DRIVER='json'
$env:DFH_STATE_PATH='D:\liuhecai\backend\runtime\verification-order-table-replay.json'
$env:QUICK_WORKER_ENABLED='false'
$env:WEBMAN_WORKERS='1'
php scripts/order-table-smoke.php --serve
```

终端二设置相同 `DB_DRIVER/DFH_STATE_PATH` 后执行：

```powershell
php scripts/order-table-smoke.php http://127.0.0.1:8898
php scripts/order-read-smoke.php http://127.0.0.1:8898
php scripts/order-export-smoke.php
```

测试构建独立合成状态，覆盖上海/UTC/负偏移跨日、严格日期和方法、跨市场及历史期次、账号分区、模块权限、历史配置、未知值、持久结算值、manager/软删除/删除业务员、205条全量汇总、原始revision、完整状态内容保持和服务零写入。合成中奖/结算不是实际开奖或结算实现。

最终 **87项专项（65项服务、22项HTTP）**、**28项既有读取**、**34项导出**通过，5个修改PHP文件语法检查通过。专项还验证直接投影旧单时，与 `OrderLedger::normalize/items` 相同的确定ID、label、selectionText和历史赔率，以及已保存ID/文本的优先级。

日志：`backend/runtime/order-table-20261125-a6dc7612a2-verification.log`、`backend/runtime/order-table-read-regression.log`、`backend/runtime/order-table-export-regression.log`。隔离状态为 `backend/runtime/verification-order-table-20261125-a6dc7612a2.json`；仅保留本地合成测试数据。专用8898服务已停止，未占用8789。

旧 `order-read-smoke.php:33` 的null断言针对无子项/无历史配置fixture，仍通过；无需改变断言值，但其“unimplemented settlement”标签不能解释为所有返水永远未知。全站真实结算、源非空业绩算法和源查看额度仍未覆盖。

部署需同步新增两个support类并重启webman；无数据库迁移。当前日常8896/5180预览未由本子任务重启。回退本模块时同步回退读取出口与OrderQuery，避免缺类调用；不删除任何业务数据。
