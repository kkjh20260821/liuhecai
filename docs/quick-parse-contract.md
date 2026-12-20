# 快捷原文、解析过程与人工审核契约

更新：2026-11-24。本文核对三份已保存发布资源，未执行目标 JavaScript，未由本次静态分析访问源站或写入订单。证据 [quick-parse-contracts-static.json](./evidence/quick-parse-contracts-static.json) 包含 3 个来源文件散列、51 段原文及 15 个 import/export 绑定；全部与下载清单及字符范围校验一致。偏移为从 0 起算的 UTF-16 code unit，end 不包含末位。

简称 I = `index-DjsMS4mC.js`，S = `SalesView-C6eaJyV4.js`，T = `QuickParseTracePage-5n2w14q8.js`。沿用既有 REA Evidence `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的资源身份；本文件是自定义 AST 静态摘录，不是新 REA 分析，也不消除旧图的资源限制与不完整覆盖。

## 1. 主输入区的真实流程

源站按钮为 **“快捷统计”**，输入框提示“在这里粘贴或输入指令，也可拖入图片…”。不带修饰键的 Enter 调用同一提交函数。发布页面先请求 preview，用返回地区决定是否需要香港确认，再直接创建任务；没有通用的“展开全部拆单 → 点击确认”预览弹窗。独立“解析过程”才提供逐段展示及重新试算。依据 QP14、QP15、QP36，S `Yr`@73035。

主流程：

1. 对原文做 `trim()`；空白或正在提交时返回。固定本次业务员、彩种、自动识别开关、监听上下文；生成 `taskId` 和 `sourceBatchId`。
2. 当前期号必须是 7 位数字；缺失时先刷新。来源期号已经确定且不同于当前期时拒绝提交。后续异步步骤再次核对归属、期号、登录槽位和监听状态。
3. `POST /api/bets/quick/preview`，请求如下：

   ```json
   {"salespersonId": null, "rawText": "完整原文", "fallbackLotteryCode": "MACAU", "autoRegionDetect": true}
   ```

4. 返回值在本调用点仅消费 `lotteryCode`（单数）及 `previewCheck`。香港确认还依赖香港开奖日期判断和本页已经确认的标记；不能推断每次香港提交都会弹窗。
5. 如果 preview 返回对象却缺少真值 `previewCheck`，显示“预览校验信息缺失，请刷新后重新预览”。普通网页的 preview 异常会被捕获后继续尝试入队；桌面持久恢复器存在且错误属于可恢复类别时，保留原单并要求恢复连接后重新确认。静态发现的这一差异不能理解成服务端允许无校验入库。
6. 创建任务后清空的条件是提交时的原文仍等于输入框当前值；显示“已接收完整原单，新解析器将按已发布规则拆句并由后端复算后入库”。入队成功本身不证明订单已经落库。

任务创建请求（QP02、QP14）：

```text
taskId, salespersonId, rawText,
sourceBatchId, sourceRawText, sourceOrder:0,
sourceValidationRawText, sourceValidationOrder:0,
sourceLotteryCode, sourceIssueNumber,
fallbackLotteryCode, autoRegionDetect, deduplicate:false,
previewCheck
```

页面发送的三个 rawText 字段在该路径都为 `trim()` 后的完整输入，没有在客户端拆成多段；两个 sourceOrder 均为 0。原始未 trim 的输入可用于桌面草稿保留。`salespersonId:null` 表示当前管理员/补货上下文。初次提交包装器默认添加 `X-DFH-Submission-Intent: confirmed`，恢复重发可省略；这不是认证令牌。

## 2. previewCheck 与实际预览证据

静态代码仅检查 `previewCheck` 是否存在、随任务转发，并在桌面重试前把新预览值与原值用 `===` 比较（QP18、QP19）。**客户端没有暴露它的内部字段、哈希原文、密钥、失效期限或服务端验证算法。** 不应把它拆成自造对象后称为源站协议。

主任务另已保存 [源站预览 HTTP 实证](./evidence/quick-preview-live-20261124.json)：`特码 01 02 各10` 的 preview 返回 HTTP 200、业务 code `"0"`，`previewCheck` 是 64 字符字符串。该记录为主任务独立采集，本静态分析仅引用；记录未提交 task 或订单。此样例返回字段如下，不代表所有玩法必定填满这些字段：

```text
lotteryCode, issueNumber, playCode, playName,
numbers, combinations, selections,
selectionOdds, selectionRebateRates, selectionAmounts,
betCount, unitAmount, totalAmount, odds, oddsB,
rebateRate, rebateAmount, shareRate, normalizedText, previewCheck
```

上述运行响应覆盖范围大于 SalesView 实际消费范围。完整语法的等价实现应以其他独立样例继续扩大，不以一个成功样例推定所有文本。

## 3. 任务查询与可见队列

| 接口 | 已见请求/响应消费 |
|---|---|
| `POST /api/bets/quick/tasks` | JSON 为上一节字段；返回单个任务用于立即插入队列 |
| `GET /api/bets/quick/tasks/{taskId}` | 路径编码，`cache:no-store`；仅 404 且 code 为 `QUICK_BET_TASK_NOT_FOUND` 被桌面恢复器当作任务不存在 |
| `GET /api/bets/quick/tasks[?salespersonId=…]` | `null` 时省略业务员查询项；前端直接对返回数组进行 filter/map |

消费字段最低集合为 `taskId,status,rawText,orderId,errorMessage,playName,betCount,totalAmount`。完整服务端 schema 仍需实际响应。QP03、QP04、QP20–QP26、QP37。

| status | 页面文案/动作 |
|---|---|
| `PENDING` | 等待处理，继续轮询 |
| `PROCESSING` | 正在解析，继续轮询 |
| `PREVIEW` | 显示 playName、注数、金额，继续轮询；未见该队列项上的人工确认按钮 |
| `SUCCESS` | 已入单；成功追踪还要求 `orderId != null`；约 1.8 秒后隐藏队列项 |
| `FAILED` | 有 orderId 显示“错误已记录”，否则“处理失败”；显示 errorMessage 与“移除提示” |
| `CANCELLED` | 已取消，约 1.8 秒后隐藏 |

只要存在前三种状态，页面约每 750 ms 请求队列；队列更新后发现 SUCCESS 或 FAILED 携带 orderId 且状态变化，会触发订单回读。初次本地插入最多保留 30 条；服务器列表回读有自己的合并规则，不能把 30 解释为服务端分页上限。

“移除提示”只从本地集合删除并标记隐藏，不调用取消任务或删除订单 API（QP22）。自动剪贴板中的 `QUICK_BET_NO_RECOGNIZABLE_PLAY` 会过滤并清空仍匹配的原文，手动输入则显示错误。原站普通网页还有 500 ms 剪贴板读取，需用户允许读取；客户端桥接是另一分支，本报告不将它计为网页解析器能力。

桌面持久恢复与普通网页边界见 [手动/快捷任务契约](./manual-order-contract.md)。原期号、业务员、彩种、autoRegionDetect 必须匹配，新 previewCheck 必须严格等于原值，才允许用原 taskId/sourceBatchId 重发。

## 4. 解析过程 trace 的请求和消费模型

`POST /api/bets/quick/trace`（QP06）：

```text
rawText, issueNumber, defaultLotteryCode,
annotations:[{start,end,text}], salespersonId
```

默认 annotations 为空，默认 salespersonId 为 null。源文本范围用半开 `[start,end)` 显示，客户端回退读取 `sourceText.slice(start,end)`。需要保留原文位置，不能先把原文改写后沿用旧偏移。

| 层次 | 客户端已消费字段 |
|---|---|
| trace 顶层 | `rawText,issueNumber,ruleSetVersion,executable,executableTotal,executableBetCount,executionErrors,canonicalCommands,parseResult` |
| parseResult | `status,clauses,betCount,totalAmount,recognizedBetCount,recognizedAmount,unrecognizedCount,unresolvedBlocks,tokens,warnings,normalizationEdits,interpretations,interpretationSearchComplete` |
| clause | `order,blockOrder,status,play,region,sourceSpan,selectors,expandedNumbers,unitAmount,betCount,totalAmount,amountScope,declaredTotal,declaredTotalMatched,warnings` |
| selector 展示分支 | `number,zodiac,wave,tail,numberSet,property,members,left,right,bankers,drags,source`；这些是可递归组合的被消费结构，不是完整后端类型声明 |
| expandedNumbers 项 | `number,source.start,sourceSelector` |
| sourceSpan/source | `start,end,text,sourceText`；部分显示以 text 优先，缺失时 slice |
| warning | `type,message,sourceSpan` |
| unresolvedBlock | `reason,sourceSpan,statedAmount,knownTotal` |
| interpretation | `corrections:[{sourceSpan,replacement,reason}],interpretedText,clauses,betCount,totalAmount` |
| normalizationEdit | `type,originalText,normalizedText,sourceSpan` |

这是前端读取所需的下限，不是后端已证实完整 schema。QP38–QP51 保存访问点。解析状态文案包含 `CONFIRMED/AMBIGUOUS/UNSUPPORTED`；有 executable 才显示可进入正式流程，否则明确显示阻断。解析任务状态与解析结果状态是两套枚举，不得混用。

金额口径的展示分支为 `EACH_NUMBER / EACH_TAIL / EACH_ZODIAC / EACH_COMBINATION / PACKAGE_TOTAL`。前端按响应展示“逐个号码”“每个尾数”“生肖分别包额”“每组组合”“共享包额”；只在前端展示的乘法与 totalAmount 相差小于 0.005 时显示乘式，否则显示原文单价与段小计。**这些展示公式并不能证明服务端分摊、舍入和返水规则。** 声明总额对比也保留后端的 `declaredTotalMatched`，不强行以声明值覆盖正文金额。

界面会保留展开号码中的重复项，warning 文案区分 `DUPLICATE_NUMBER`（重复号码保留）与 `COMPOUND_POOL_DUPLICATE_REMOVED`（复式池去重），因此不能对所有玩法统一去重。

## 5. 人工核对、替换和附言确认

普通订单“过程”进入 `edit:false`，仅核对。编辑状态为 ERROR 的订单允许 canConfirm；编辑非 ERROR 订单进入 replaceMode。订单上下文传入 orderId、salespersonId、sourceBatchId、issue、lotteryCode、raw、amount（QP31、QP33）。

trace 页保存本次试算的身份签名：原文、annotations、orderId、initialRawText、issueNumber、defaultLotteryCode、salespersonId、sourceBatchId、replaceMode。用户改字会清空原试算结果与 annotations，必须重新试算。确认还要求 executable、返回 rawText 与当前编辑器一致、签名未变化、非处理中、尚未记录；replaceMode 不允许携带 annotations。QP40–QP43。

| 操作 | 方法与路径 | JSON |
|---|---|---|
| 读取本单确认记录 | `GET /api/bets/quick/text-review/{orderId}` | 无；客户端按数组消费 `originalText,rangeStart,rangeEnd,annotationText` |
| 确认 ERROR 文本审核 | `PUT /api/bets/quick/text-review/{orderId}` | `rawText,originalRawText,annotations,ruleSetVersion,issueNumber,totalAmount:executableTotal,betCount:executableBetCount` |
| 有 sourceBatchId 的替换 | `PUT /api/bets/tema/{orderId}/reparse-source` | `{rawText}` |
| 无 sourceBatchId 的替换 | `PUT /api/bets/tema/{orderId}/reparse` | `{rawText}` |
| 列表“新解析器重解析”对话框 | `PUT /api/bets/tema/{orderId}/save-modification` | `{rawText,fallbackLotteryCode}`；保存后回读 |
| 目标单下方插入 | `POST /api/bets/quick/{orderId}/insert-after` | `{requestId,rawText}`；同一未修改原文重复点击复用 requestId，输入上限 2000 字 |

当无 annotations 且非 replaceMode，trace 页把 reason=`UNCLASSIFIED_BOUNDARY_TEXT` 的未决块转成候选附言范围。勾选只标记当前订单附言，重新请求 trace 后再次核对全部玩法、注数与总额，才可入库。不会创建全局噪音规则。已记录附言按 originalText 与当前原文相同筛选，显示只读确认记录。

未决组 `INVALID_SELECTION_GROUP` 或 `EXCESS_COMBINATION_ARITY` 的 UI 说明是本组不计入金额、保留原文核对；其他待复核组可能保留 knownTotal。`interpretations` 可载入 interpretedText 重新试算，并清空旧 annotations；`interpretationSearchComplete:false` 明确提示搜索未穷尽。这些均不能当作可静默接受歧义的依据。

saveOnAnalyze 是组件可选能力，只有调用者开启时“保存入库”才把试算和确认连接执行。失败显示“未保存…”或“入库失败，请重新试算后核对”，清掉试算签名以阻止旧结果再次确认。

## 6. 删除与回读

静态接口（QP13）：

- `DELETE /api/bets/tema/{orderId}`：包装器存在；本 SalesView 的确认删除走批量包装器。
- `POST /api/bets/tema/batch-delete`，`{orderIds}`：响应消费 `deletedOrderIds`。20 秒中断显示“未确认是否已完成，请刷新列表后重试”，不能假定服务端回滚。
- `GET /api/bets/tema/{orderId}/items` 与 `DELETE /api/bets/tema/{orderId}/items/{itemId}`：子项删除确认后重新请求子项，无剩余项则关闭详情并刷新订单列表。
- `DELETE /api/bets/tema/current?lotteryCode=…&issueNumber=…[&salespersonId=…]`：响应按删除条数消费。

删除所选与删除当前范围共用确认状态。没有选中项且没有搜索词时可以请求删除当前范围；有搜索词且未勾选时要求先勾选，不能把搜索结果全量推断成删除范围。所有这些是客户端入口及响应使用的证据；已结算删除、资金冲正、级联删除、审计及服务端幂等仍未实证。

## 7. 语法与未决边界

这三份资源没有提供可当作后端金标的完整教学语法示例；输入框只给泛用提示。页面有玩法映射、金额口径、selector 和警告类型的展示能力，但没有恢复出原文解析器。上述运行记录中的 `特码 01 02 各10` 是操作者输入且服务端成功处理的样例，和资源内置示例应区分。

尚需补证：多段/混合地区、胆拖与重复、生肖年份、金额包额和舍入、歧义与附言、规则版本变化、previewCheck 绑定/失效、任务成功与错误单持久化、重解析替换范围、删除/结算最终状态。源站原始数据库与解析规则集未取得。对应本地实现可自行设计事务和数据表，但不得以通过本地测试声称上述未知行为已与原站相同。
