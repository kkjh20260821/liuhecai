# 订单表与业务员统计：实现契约

## 本轮证据与实现边界

2026-11-25：实时截图 107–113、当前资源 HTTP 200 与 SHA-256 复核见 `evidence/order-table-served-assets.json`，两个日期的只读业绩响应见 `evidence/sales-report-live-20261125.json`。两次响应均为八名业务员和零合计；没有源站订单写入。下方 T01–T40 保留静态证据出处，不能把静态分支当成非空运行验证。

本轮实施：共享侧栏的统计页、两张订单表的列/格式、业务员业绩弹窗、只读金额投影与统计 API、独立修改原文入口。已确认页面结构与接口消费形状后开始编码。

本地业绩口径明确采用 **Asia/Shanghai 日历日的 createdAt，跨彩种/期号，当前账号的未删除订单**；不计 manager，仍计入已删除业务员的历史订单并按订单保留的姓名显示。当前目录业务员无订单时各项为零。无时区的本地持久日期按上海解释，带偏移日期先换算上海；无效日期不进入任何日。源站日界线、跨彩种范围和历史目录规则仍未证实，该本地口径由 API scope 元数据声明，不宣称真实日结等价。

金额展示只读取持久值或有效的历史配置快照：保留 totalAmount/salespersonName/status，增加 amount/salesperson/displayStatus 等展示别名。未知或矛盾字段为 null；汇总遇任一未知值时该项为 null，空集合为 0。不由当前业务员配置重算历史值、不执行结算、不把失败快捷任务伪装成订单、不将导出额度当作查看额度。中奖和结算只使用已保存且有效的值，已记录订单保持真实 RECORDED 状态。

修改原文采用源站简洁弹窗。保存前内部执行本地 trace 校验以取得并发令牌；来源已删除内容需要显式确认，原单/期次已变或不支持修改时保留错误。该额外校验是本地保护，不冒充源服务行为。

2026-11-25。仅静态审计已保存的发布资源；没有访问源站、没有运行发布代码、没有提交订单。主代理的本轮实时页面调查另行记录。以下 T01–T40 为 [独立摘录](./evidence/order-table-static-audit.json) 中的零起算 UTF-16 范围，右端不包含；所有摘录及四份资源 SHA-256 已校验。它们是自定义 AST/文本证据，不冒充新的 REA Evidence。

## 业务员页 `/sales`

桌面特码明细列共 11 列，隐藏退水时 10 列：**勾选、序号、期号、业务员、时间、原文、解析、金额、退水、中奖、操作**。没有独立玩法、订单状态或结算列。结算仅在上方汇总。（T01）

| 列/样式 | 字段与精确规则 |
|---|---|
| 勾选 | 行 `selected`；标签“选择第 total-index 条单据”；全选仅当前已加载且匹配原文关键词的行 |
| 序号 | 使用接口 `total-index`，不是当前页大小；普通 `status===ERROR && !disputed` 显示“错误”；`QUICK_IMAGE_` 错误仍显示序号，判定优先于普通错误 |
| 期号 | `lotteryCode===MACAU` 时“澳”加 `issueNumber`，否则“港”加期号；`issue-market-badge` 分港澳样式 |
| 业务员 | API 的 `salesperson`；单元格 title 同值 |
| 时间 | `new Date(createdAt).toLocaleTimeString('zh-CN',{hour12:false})`；使用浏览器本地时区，源代码未指定上海时区 |
| 原文 | 经 `ol(rawText)`；按钮 title 为 `errorMessage || raw`，点击先尝试图片订单，再回退子项明细；不把普通文本当作 HTML |
| 解析 | 所有行都有“过程”按钮，title/aria-label“查看解析过程”；不是状态徽标 |
| 金额 | `disputedRecognizedAmounts[String(id)] ?? amount` 经有限数转换。另存 `accountedAmount=amount` 用于本地删除时减汇总，不能用显示的争议金额代替账面金额 |
| 退水 | `disputedRecognizedRebates[String(id)] ?? rebate`；仅当前业务员 `rebateEnabled !== false` 时显示 |
| 中奖 | `status===PENDING` 显示“待结算”，其他状态显示数字 `win`；title依次为PENDING“待结算”、ERROR“未结算”、win>0“已中奖”、否则“未中奖” |
| 普通错误 | 行类 `parse-error-row`，仅 `ERROR && !disputed`；原文下显示 `errorMessage || '内容无法识别，请重新解析'` |
| 争议 | 是否在接口 `disputedRowIds` 内；行类 `parse-disputed-row`，原文前上箭头图标；不显示普通错误附文 |
| 图片 | `status===ERROR && errorCode?.includes('QUICK_IMAGE_')` 为错误图片行；接口 `successfulImageOrderIds` 是另一组成功图片标记，原文前显示图片图标，两者不可混用 |

金额、退水和非PENDING中奖采用 `Number(value.toFixed(2)).toString()`：最多两位小数、去掉末尾零、没有千分位。映射函数 `sl` 把非有限 Number 值变为0；这是源客户端行为，不能据此把本地尚无结算证据的 null 值说成真实零。（T02、T04、T05、T06、T07、T14、T30）

原文 `ol` 识别 `#数字. special|normal|tail|zhengxiao 选择 金额元` 后，显示“手动投注： #1 特码 01，10元； …”，为special/normal补两位号码。无该格式时，仅把四个英文单词（不分大小写、词边界）替换为特码/平码/平特尾/平特肖。其他原文不改写。客户端关键词以空白拆词、忽略大小写，要求原文包含全部关键词。（T03、T15）

### 行操作及重解析入口

- **查看子项**：原文按钮先调用图片订单读取；成功进入图片核对，失败后仅 `QUICK_IMAGE_` 错误保留图片错误，其余执行子项读取。不要把“过程”按钮当作查看子项。（T09）
- **过程**：`Lu(row)` 遇图片错误走上面的图片分支，普通行挂载 `Tu={row,edit:false}` 的过程弹层。该入口只读，带原订单错误、订单号、期号、业务员、原金额和当前规则核对。（T08、T31、T32）
- **修改原文**：`Gu(row){return true}`，对所有行恒显示，包括错误、手动单和已结算行，前端没有AUTO_PROCESS可见性限制。`Ku` 打开独立 `OrderTextDialog`，标题“新解析器重解析”、订单号、6行textarea（aria-label“订单原文”）、关闭和保存修改；初值为映射后的 `row.raw`。不是打开过程弹层的编辑模式。（T10–T12）
- 保存直接调用 `PUT /api/bets/tema/{id}/save-modification`，body仅 `{rawText, fallbackLotteryCode}`；fallback来自顶部当前彩种，非行内彩种。保存中禁用输入/关闭/保存；错误留在弹层，成功关闭并提示“保存成功”、刷新单据。此直接入口没有预览按钮或前端空白禁用条件；服务端如何校验、幂等和替换仍未知。（T12、T25、T32–T33、T36、T38）
- **插入**：仅 `permissions.includes('AUTO_PROCESS')` 时显示“在此订单下方插入”；继承既有插入弹层。**删除**：始终显示“删除整条订单”，走已审计的删除确认。（T01、T13；详见[订单操作契约](./order-actions-contract.md)）

## 统计明细页 `/bet-details`

10列，隐藏退水时9列：**勾选、#、期号、业务员、处理时间、原文、金额、退水、中奖、操作**。没有解析、修改或插入入口；没有玩法、状态、结算单元格。此页含共享业务员侧栏。（T17、T39–T40）

| 项目 | 静态契约 |
|---|---|
| 序号 | `total-index`，包括错误行，不作“错误”替换 |
| 期号/业务员 | `issueNumber` / `salesperson`，没有Sales的港澳徽标 |
| 时间 | `Intl.DateTimeFormat('zh-CN',{hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false,timeZone:'Asia/Shanghai'})` |
| 原文 | `rawText` 原值及同值title；点击只读“投注子项”弹层，不运行Sales的手动原文转换 |
| 金额/退水 | `Number(value||0).toLocaleString('zh-CN',{maximumFractionDigits:2})`，最多两位小数、千分位，无强制“.00”；退水为0加 `refund` 类 |
| 中奖 | 只有 `status===SETTLED && Number(win)>0` 显示格式化数字及 `win` 类；其他（含已结算0）均显示“—” |
| 操作 | 仅删除图标，title“删除整条订单”；无过程/修改/插入 |
| 退水可见 | 范围all或manager始终显示；指定业务员且 `rebateEnabled===false` 才隐藏 |
| 四项摘要 | 总金额、总退水（可隐藏）、中奖金额、结算金额。`Number(value||0).toFixed(2)`，固定两位且不加千分位，与行金额格式不同 |

上述来自T17–T21。`orderViewLimit` 的中奖子项 helper 要求 `orderStatus===SETTLED && resultStatus===WON && Number(winAmount)>0`，它是**子项高亮**条件，不是两张主表行的中奖条件；不可混用。（T24）

## 可查看范围提示

两页从完整列表响应读取：`visibleTotal ?? total` 为可查看计数；行序号仍用 `total-index`。当 `viewLimited` 为真显示：“当前账号本期最多查看最新 {viewLimit??0} 条，所有业务员共用；当前筛选可查看 {visibleTotal??total} 条。汇总包含全部记录。”（T22–T24、T34）

Sales在底部另显示“还有更多可查看单据”/“已展示当前套餐可查看单据”/“当期单据已全部展示”；按钮“加载中...”/“加载更多”/“已达可查看范围”/“已全部加载”。统计页按钮为“加载更多（50 条）”，其余终态相同。无更多时按钮仍显示但禁用。响应的账号限制是否正确执行需后端证据；仅前端提示不是权限控制。（T16、T23）

## “业务员统计”弹层

页头按钮将 `w=true` 并条件挂载 `SalesReportModal`，没有路由跳转。标题“业务员业绩统计”；右上×、点击遮罩关闭。不是当前业务员选择的汇总表。（T27–T29）

请求 `GET /api/bets/tema/salesperson-report?date=YYYY-MM-DD`。date在弹层创建时使用 `en-CA`、`Asia/Shanghai`、年月日格式化当前日期。刷新按钮再次使用同一date，不跨午夜重新计算。请求不附加当前彩种、期号或业务员筛选；不能从客户端推断服务端日期窗口、跨彩种合并、账本或结算算法。（T26、T27、T35、T37）

响应的客户端最低消费形状：`{date?, summary:{amount,rebate,win,settlement}, rows:[{salespersonId,salesperson,amount,rebate,win,settlement}]}`。

- 四卡总投注、总退水、总中奖、总结算；无业务员退水禁用条件，始终四卡。总结算 Number>=0 为positive，否则negative。
- 日期显示 `response.date || 请求日期`，右侧“↻ 刷新数据”，请求中“加载中”并禁用按钮。
- 表列：业务员、投注金额、退水金额、中奖金额、结算盈亏。初始不排序，按API数组顺序；点击任一金额标题首次降序，连续点击同一项在升/降序间切换。排序在复制数组上执行，`(a[field]-b[field])*方向`；图标未选↕、降↓、升↑。
- 每行业务员首字头像、名称；行key为salespersonId。最后合计行来自summary，不是前端重新加总rows。
- 所有金额统一 `Number(value||0).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})`，千分位并固定两位。
- 首次加载、加载失败、暂无业务员为空态；已有数据时刷新保留旧摘要，成功替换，错误显示错误行；没有日期选择器、分页或导出入口。

## 仍需主代理处理的边界

1. 本地订单列表常用 `items/totalAmount/salespersonName/RECORDED`，源客户端使用 `rows/amount/salesperson/PENDING`。应通过明确适配层处理，不能为匹配外观改变真实业务状态。
2. disputedRowIds/recognized金额、图片订单读取及成功图片标记目前缺服务端完整实现，不应凭本地记录编造争议或图片成功状态。
3. `save-modification`直接重解析与既有“试算后替换”不是同一交互。接口安全校验可由本地设计补足，但不要把已有过程弹层称为原站桌面编辑流程已一致。
4. report 两个日期的零样本已补采；源前端排序/格式明确，真实日结口径尚未由此证明。
5. 限额提示及非空行静态分支仍需在有对应数据的运行环境中验证；当前证据不能证明源站写入/结算成功。

统计页发布资源 `jt()` 已补核：5秒、可见窗口才后台读取，选择了订单或打开操作弹窗时暂停；重新读取此前已加载的页数，检查代际与跨页版本，不清空现有列表。本地还在输入焦点、业绩弹窗和导出期间暂停，错误保留原列表并提示。Sales仍使用已交付的2秒/账号级开关规则。
