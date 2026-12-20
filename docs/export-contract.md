# 订单导出：已发布前端的契约与验收边界

核对日期：2026-11-24。范围为已保存的发布资源及既有页面记录，**未向原站发送请求、未执行源站脚本、未生成或下载真实业务导出文件**。本文件用于 Vue/webman 复建的接口与交互核对，不是后端实现说明。

所有 `charOffset` 都是解码后 JavaScript **UTF-16 code unit，从 0 开始**，不是 UTF-8 字节偏移；同名函数可能存在不同作用域，定位时必须同时使用文件名与偏移。源文件均位于 [source-assets](/D:/liuhecai/docs/evidence/source-assets)。

## 1. 实测与静态证据分开

| 证据层级 | 可以证明的内容 | 不能证明的内容 |
|---|---|---|
| 已观察页面 | [03-sales-actions.txt](/D:/liuhecai/docs/evidence/03-sales-actions.txt) 有“导出简约图 / 导出表格 / 导出详情图”；[05-bet-details.txt](/D:/liuhecai/docs/evidence/05-bet-details.txt) 与 [06-sales-statistics.txt](/D:/liuhecai/docs/evidence/06-sales-statistics.txt) 的统计明细导出按钮在空态禁用 | 非空文件、额度变化、跨页和失败恢复 |
| 已观察套餐 | [12-subscription.txt](/D:/liuhecai/docs/evidence/12-subscription.txt) 显示本期累计导出 0 条、当期额度 1,888 条 | 所有套餐额度相同、重新导出是否重复计额、图片失败后是否返还额度 |
| 发布前端静态控制流 | 下文的请求构造、消费字段、校验顺序、CSV/canvas 生成与提示文案 | 服务端实际返回、权限落实、账本事务、浏览器已将文件写入磁盘 |

## 2. 请求契约

共同请求包装器为 `auth-BVc-Uzok.js` 的 `Q`（`charOffset:18629`）。默认 GET，`credentials:include`；附账户槽位、请求追踪和页面标识。成功条件是 HTTP 成功且 JSON `code === "0"`，调用方获得 `data`。非 JSON、HTTP 或业务错误会抛异常；账号上下文变更也会中止使用旧响应。这是前端要求，尚未通过本次导出请求验证服务端。

| 请求 | 调用方与输入 | 页面消费/限制 | 静态位置 |
|---|---|---|---|
| `GET /api/bets/tema` | 查询 `lotteryCode, issueNumber, page, pageSize, allSalespeople, keyword`；可选 `status`；`salespersonId` 非 null 才附带 | 普通列表及统计明细导出分页读取；详见第 3、4 节 | `index-DjsMS4mC.js`，`nc`，83205 |
| `GET /api/bets/tema/image-export` | 查询 `lotteryCode, issueNumber, status`（未筛错误单时空字符串）、`variant`（页面传 `simple` 或 `detail`）；非 null 的 `salespersonId` | 业务员页面图片专用聚合读取；包装器没有 page/pageSize，也不传 keyword；关键词随后在客户端过滤 | `index-DjsMS4mC.js`，`rc`，83760；`SalesView-C6eaJyV4.js`，`ff`，112271 |
| `POST /api/bets/tema/cancel-read?requestId=…` | 上述读取附 `X-DFH-Read-Id`；中止且仍为同一账户槽位时发送取消通知，`keepalive:true` | 取消通知失败被忽略，不能据此确认服务端已停止计算 | `index-DjsMS4mC.js`，`nc`，83205；`rc`，83760；`zs`，80786 |
| `POST /api/account/order-exports` | JSON `{exportType:"TABLE"或"IMAGE", orderIds:[…]}` | 等待成功后才继续生成；所查请求体未含客户端幂等键，也不上传 CSV/PNG | `account-Delb_wQs.js`，变量 `r`，118 |
| `GET /api/issues` | 业务员图片的开奖页眉资料：`lotteryCode, page, pageSize:100, includeBetCount:false`，分别读取澳门及香港 | 分页直至收齐 total；读取异常回退为不可用/未开奖提示，不阻断整份导出 | `issues-DW9novsM.js`，变量 `o`，519；`SalesView-C6eaJyV4.js`，`gr`，37750；`hr`，37130 |

前两类 GET 使用 `Rs`（`index-DjsMS4mC.js`，80325）默认 15 秒超时及调用方 AbortSignal；取消通知单独限时 3 秒。所查额度 POST 包装器未设置同样的超时或 AbortSignal。`Bs`（80967）生成读取 ID，**读取取消 ID 不是额度计费幂等键**。

额度异常通过 `ORDER_EXPORT_QUOTA_EXCEEDED` 和字符串 message 识别：`index-DjsMS4mC.js` 的 `Yo`（65946）、`Xo`（66087）向全局订阅者分发提示。`account-Delb_wQs.js` 的 `r` 先分发再重抛；各导出页捕获该类别后抑制重复局部错误。其服务端状态码、计额规则和最终权益状态未取得。

## 3. 统计明细 /bet-details

入口文件：[BetDetailsView-BrFY0yeG.js](/D:/liuhecai/docs/evidence/source-assets/BetDetailsView-BrFY0yeG.js)。

1. `kt`（6826）将业务员范围转换为：全部 `{salespersonId:null,allSalespeople:true}`；管理员补货 `{salespersonId:null,allSalespeople:false}`；具体业务员 `{salespersonId:Number(id),allSalespeople:false}`。
2. `K`（6156）只接受当前期状态中符合 7 位数字的期号；此导出没有额外历史期选择器。
3. 普通列表 `Y`（7068）每页 50 条；导出 `qt`（10814）另从第 1 页逐页读取，每页 **200** 条，直至 `hasMore=false`，保留第一页 `summary`。范围来自当前彩种、期号、业务员和已提交关键词，**不以删除复选框所选行作为导出范围**。
4. 相邻返回的 `viewRevision`、`visibleTotal ?? total` 不一致时中止，报“可查看范围已变化，请刷新后重新导出”。比较函数为 `orderViewLimit-BJdIIzQi.js` 的 `r`（545）。同文件 `i`（637）的提示明确“汇总包含全部记录”，不能将受限可见行数等同汇总范围。这不是全部订单内容哈希验证，也不能证明后台提供了数据库一致性快照。
5. 空 rows 报“当前没有可导出的订单”；非空才调用额度 POST，传全体已取回行的 ID。

### CSV

`Jt`（11121）顺序是：分页取数 → 空列表检查 → `TABLE` 额度登记 → 构造 Blob → 触发下载。文件名固定 `统计明细.csv`。

列为 `# / 期号 / 业务员 / 处理时间 / 原文 / 金额 / [退水] / 中奖`；尾部追加合计、结算金额、记录数。显示退水由 `q`（6258）决定：全部/管理员范围显示，具体业务员仅在 `rebateEnabled !== false` 时显示。期号前加澳/港，时间用 `Asia/Shanghai`；编号为总行数减行下标。来源：`Jt`、`xe`（3826）、`Ut`（10277）。

编码为 UTF-8 BOM、CSV MIME，逐单元格双引号包裹并将引号双写；非数字值若以空白后 `= + - @` 开头则加前导单引号，见 `Gt`（10643）、`Kt`（10738）。这与业务员页 CSV 的处理并不相同，不能合并成一个未经核对的导出器。

### PNG

`Zt`（11888）顺序是：分页取数 → 空列表检查 → `IMAGE` 额度登记 → 创建全部图片 Blob → 逐个触发下载。

- 每张最多 **250 行**；canvas 宽 1500，逻辑高度为 `150 + 34 × (本页行数 + 1)`。
- 文件名 `统计明细-1.png`、`统计明细-2.png` 等。
- 页眉是全体取回行的汇总、记录数及页码；列包含期号、业务员、处理时间、原文、金额、可选退水和中奖。
- 图片的未结算行中奖显示 `—`；CSV 在对应列使用返回的 `win` 值。
- `Yt`（11671）按列宽截短文本并加省略号；这一路图片**不是保留全部长原文的详情图**。
- 不支持 2D canvas 或 `toBlob` 返回空值会失败（`Xt`，11795）。全部 Blob 准备好后才下载，所以中途生成失败可能一个文件都未触发，但额度 POST 已成功；未找到此函数内的额度回退请求。

## 4. 业务员 /sales

入口文件：[SalesView-C6eaJyV4.js](/D:/liuhecai/docs/evidence/source-assets/SalesView-C6eaJyV4.js)。

### CSV 与图片的数据范围不同

CSV 函数 `lf`（110741）直接复制并反转 `P.value`，**不会像统计明细页那样主动遍历导出分页**。`P` 是当前已加载列表，普通读取 `zl`（88918）每页 50 条，并由滚动/加载更多追加；`L` 为接口返回的 summary。因此不能仅凭按钮文案声称 CSV 必然包含所有当前期订单，也不能假定它的行合计必然等于 summary。

CSV 顺序为：当前列表非空检查 → `TABLE` 额度登记 → 构造 CSV → 点击下载链接 → 提示“导出成功！共 N 条记录”。文件名为 `业务员名称或统计明细_统计明细_本地时间.csv`，见 `sf`（110557）、`of`（110341）。

列包含业务员、带彩种的期号、原文、金额、可选退水、中奖、结算及旁侧汇总列。行结算用 `win - amount + rebate` 或隐藏退水时 `win - amount` 计算，页内 summary 来自 `L`。**这是导出展示的计算，不是后端结算规则的证明。**

`cf`（110617）会将连续空白压成一个空格、trim，并双写引号；未见统计明细页 `Gt` 的公式前缀中和。该差异是静态事实，重建时应明确安全的文本输出策略，不应把任意原文当可执行表格公式。

### 简约图与详情图

共同入口 `vf`（113881），参数默认 `detail`，简约按钮传 `simple`。`ff`（112271）调用专用 image-export 接口，并消费：

- `rows, total`：要求行数和唯一行 ID 数均等于 total。
- `details:[{orderId,items,error?}]`：不允许重复 orderId；PENDING/SETTLED 行必须有非空、无错误的明细。
- `disputedRowIds, disputedRecognizedAmounts, disputedRecognizedRebates`：通过 `cl`（87768）转换行，争议识别金额/返水可覆盖展示值；原始入账 amount 另存为 `accountedAmount`。
- 行字段至少被使用为 `id, salespersonId, issueNumber, lotteryCode, salesperson, createdAt, rawText, amount, rebate, win, shareRate, status, errorCode, errorMessage, sourceBatchId`。
- 明细项消费 `id, sourceOrder, playCode, betNumber, zodiac, selectionText, odds, oddsB, amount, rebateRate, rebateAmount, winAmount, orderStatus, resultStatus`（外层 details 的 `orderId` 用于索引）。详情图需要赔率；简约图不展示选项/赔率，但仍依赖子项汇总。

这些是**字段依赖**，不是已验证的服务端完整 schema，也不代表全部字段均必填或从不为 null。

关键词在获取聚合结果后转小写、按空白拆分，并要求原文同时包含所有关键词。只看错误单时请求 `status=ERROR`。导出期间账户槽位、期次、彩种、业务员或错误筛选变更会中止；`pf`（113255）、`mf`（113406）还固定业务员名称、返水显示和关键词。开奖资料读取后再检查上海日期是否变化。所查快照字符串不含玩法 `N`，报告标题却使用当前玩法/参数；不能由该快照声称所有界面上下文均被冻结。

### 金额校验并非“所有返水完全相等”

`Mn`（26969）跳过 ERROR/CANCELLED 行，对有效订单：

1. 要求明细完整、订单状态在已知枚举内，`rebateAmount` 有限。
2. 只计入明细状态 PENDING/SETTLED；不允许重复明细 ID。
3. 金额和实际返水不得为负，返水率有限且非负。
4. 逐订单明细金额之和必须等于订单金额；全部有效中奖子项之和必须等于已结算订单中奖汇总。
5. **订单返水与子项返水存在差额时不立即失败。** 返回 `rebateDifference`，在图片中注明“订单与子项返水尾差……合计以订单为准”。`dr`（33950）展示实际保存金额逐项累加，与按总额乘比例计算不一致时标为近似并注明逐项取整。

辅助 `V`（26729）检查有限数，将 `toFixed(2)` 结果转为整数分并检查 `Number.isSafeInteger`。它说明前端如何核对，不证明服务端原始精度或舍入点相同。有效子项谓词为本模块顶层 `jn`（26910），不要与 setup 内同名桌面剪贴板变量混淆。

### 图片生成、额度和成功提示的先后

`vf` 的静态顺序：

```text
image-export 读取与完整性检查
→ 关键词过滤、反转行序
→ 读取澳门/香港开奖页眉
→ 核对上下文与日期
→ 构造报告并执行 Mn
→ POST order-exports {exportType: IMAGE, orderIds: 过滤后行 ID}
→ 再次核对上下文
→ pr 生成 PNG
→ 再次核对上下文
→ 单图且页面有焦点时尝试写剪贴板
→ 不满足剪贴板条件或写失败时触发 PNG 下载
→ 显示复制/生成提示，恢复刷新
```

`pr`（35173）当前返回 **一个 PNG Blob**，通过 `Math.min(2,30000/逻辑高度)` 缩放长图；本函数没有统计明细页的“每 250 行分页”。调用端虽支持多张结果的命名循环，不能据此把当前实现描述成已分页。简约/详情布局主要区别是 `nr`（28901）去掉/保留“中奖情况”列；具体样式仍需真实非空文件比对。缩放常量 `Vn=30000`（28452）、`Hn=2`（28459）。

所查开奖读取失败被 `gr` 捕获，`hr` 产生香港 CLOSED 或澳门 UNAVAILABLE 等占位状态；不能用页眉缺球认定当期真实停盘。赔率缺失由 `gf`（113638）直接抛“详情图赔率未完整加载，请重试”。

剪贴板失败会回落下载；上下文变化、canvas/PNG 失败、超时/取消等进入失败提示。额度登记发生在 PNG 生成与剪贴板/下载之前，所查 `vf` 未见额度补偿请求，不能保证取消后额度未消耗。

## 5. 最终验收所需的决定性材料

当前缺少有数据的可测试身份/副本，以下仅列验收要求，**尚未执行**：

| 场景 | 要验证的最终状态 |
|---|---|
| 统计明细超过 200/250 行 | 请求分页、可见范围、CSV 行数、图片数量与页眉汇总一致；不把受限可见范围称为全部业务订单 |
| 业务员列表超过 50 行 | CSV 在尚未加载全部/加载全部两种状态的范围；与 summary 的差异是否为源站预期 |
| 简约/详情图含待开奖、中奖、错误、取消及争议行 | 行与子项完整性、实际返水尾差、长原文、赔率、开奖占位、PNG 尺寸和可读性 |
| 额度已满、重复导出、混合彩种订单、不同 exportType | 服务端计额主键、当期归属、重复 ID 去重、重试幂等、跨账户拒绝及最终额度回读 |
| 额度 POST 成功后 canvas、剪贴板、下载或上下文失败 | 是否消耗额度、能否补偿、重新导出是否重复计额；不只看前端 toast |
| 文件完成 | 实际保存文件存在，内容/编码/行数/图片可读；点击链接或 `presented()` 本身只证明前端已触发呈现 |

文件触发帮助函数：统计明细 `Wt`（10492）、业务员 `af`（110184），均创建 object URL 和下载链接后点击并回收 URL；没有浏览器下载落盘确认协议。因此当前没有“成功导出”的运行证据，也不能用 quota 成功响应补足。

## 6. 来源身份与复核定位

哈希由本次读取的原始字节计算，需与 [资源清单](/D:/liuhecai/docs/evidence/source-assets-manifest.json) 一致。未修改原始资源。

| 文件 | 字节数 | SHA-256 |
|---|---:|---|
| `BetDetailsView-BrFY0yeG.js` | 21809 | `0ffd9cda12cf4ed2ecf440075d114a0d561ef251b03b629ff60b58ca743ca831` |
| `SalesView-C6eaJyV4.js` | 167049 | `f2070304e7370c49e6f7ab71e79f3a033ce1fa612859f07ca479484dc196ed4c` |
| `index-DjsMS4mC.js` | 100629 | `ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b` |
| `account-Delb_wQs.js` | 446 | `f199c4cbf68f0ad3fddf1f35b73467a3132289ed86d05d365e0509e49c1fc877` |
| `orderViewLimit-BJdIIzQi.js` | 864 | `1cf443484b4394c69ba8ebc14cfbd4e00cef549a54ba70a0a7013104b9966394` |
| `issues-DW9novsM.js` | 1952 | `bd9d1b9cf541cb6930d9f011f1c57fe37b05b14dcf99ac013c9072ec83b85ffe` |
| `auth-BVc-Uzok.js` | 22472 | `2fc42b62a05795b284b50b6fcf2880e2c1afe3663cc4dccc24e75b10b75a2c5e` |

快速复核一处原样函数，不执行目标代码：

```powershell
Set-Location D:\liuhecai
node -e "const fs=require('node:fs'); const s=fs.readFileSync('docs/evidence/source-assets/SalesView-C6eaJyV4.js','utf8'); console.log(s.slice(110741,111898))"
```

输出应为业务员 CSV 入口 `async function lf()`。此命令仅按 UTF-16 字符偏移打印文本，不是导出功能测试。


## 本地实现关联

2026-11-24交付 [图片/CSV与导出额度](./order-export-implementation.md)。本地实现与验证不改变本文件证据等级：原站生成文件与额度写入尚无运行证据，计额去重、默认演示额度、回执及并发保护均按文档标明的本地设计验收。
