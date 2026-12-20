# 后台订单统计：发布资源契约与本地实现边界

更新时间：2026-11-26。此文档以存档发布 JS 对组件模板和请求构造进行静态梳理；不代表已访问后台成功数据、源站响应或写入结果。源文件与 offset 清单见 [`admin-contracts-static.json`](./evidence/admin-contracts-static.json)。

## 页面与交互

### 订单统计主视图

- 标题/说明：`订单统计`；说明其面向最近三期有效录单与错误单，普通微信聊天不计入。
- 日期范围按“开盘日”查询，可选全部彩种、澳门、香港，支持快捷“最近三期”和重置。
- 质量摘要区显示系统录入、成功录入、错误单、识别胜率、错误类型/高峰与近期变化；错误类型、错误码排行榜及按开盘日的趋势/胜率明细通过图表和表格呈现。
- 错误单表在上方时间/彩种结果内进一步按代理、业务员、期号、消息来源、记录类型和关键词筛选，支持分页和每页 10/20/50/100 条。
- “单据来源查询”跳转到只读“单据全链路追踪”。
- 资源含 `GET /api/admin/order-statistics?…` 与 `GET /api/admin/order-statistics/daily-parsing?day&region&interval` 请求构造。主查询消费者读写 `summary`、`dailyStatistics`、`errorTypeStatistics`、`errorCodeStatistics`、错误明细及分页数据；没有对应的源站成功响应作为字段类型/空值语义的证据。

### 单据全链路追踪

- 只读查询最近三期保留单据；按账户、业务员、原文进行查找。输入最少 2 字，允许原文片段，空格/换行不影响匹配，最多显示 30 条；不触发重新解析或入账。
- 候选按订单 ID、彩种/期号、时间、原文、金额、状态呈现，可选择一单查看详情。
- 详情消费 `order`、`relatedOrders`、`sender`、`sourceDescription`、`wechatMessages`、`images`、`tasks`、`stages`。订单信息包括账户/业务员、原始发送者、创建人、期号、规则版本、明细金额与原始文本；时间线逐条标注时间、说明、证据来源。页面明确提醒缺失节点不等于操作未发生，也不重建已清理数据。
- 客户端请求构造：`GET /api/admin/order-statistics/trace/salespeople?ownerUserId=…`；`POST /api/admin/order-statistics/trace/search`，JSON `{ownerUserId,salespersonId,rawText}`；`GET /api/admin/order-statistics/trace/{orderId}?ownerUserId=…&salespersonId=…`。账户选择器来自相邻的管理数据中心账户选择器。

### 当期解析质量与历史原单

- 可切换全部彩种、澳门、香港；按账户实际期号展示当前统计快照；使用“更新统计”开始一次后台任务，并每约 2 秒查询进行状态。页面展示排队/处理/完成/失败、进度计数、任务耗时、失败说明，避免重复提交。
- 质量区展示程序确认、待复核、拒绝/不支持、异常、未识别、去重前来源单、去重后原文及重复数，并按原文去重结果分布；按玩法、原因、账户筛选原文明细，重复数量可进入来源单列表并分页。
- 统计只能表述程序解析判断；发布资源明确提示其不等于人工业务正确性，且黄色待核对单的入账金额不受该统计改变。
- 客户端请求构造：`GET /api/admin/order-statistics/current-documents/latest?lotteryCode=…`；`POST /api/admin/order-statistics/current-documents/runs?lotteryCode=…`；`GET …/runs/{id}` 读取任务状态/结果；`GET …/runs/{id}/documents?filter&page&play&reason&account` 读取明细。静态消费者字段包括 `status`、`id`、`result`、`resultId`、`stale`、`progress`、`quality`、`documents` 等；字段语义仍需有效源响应确认。

### 每日统计

- 按日期、彩种与每小时/30分钟/10分钟调整时间粒度；重新读取时取消旧请求，提供当天采集范围及局部覆盖提示。
- 展示消息总量与状态、程序确认率、解析耗时分位数/分布、入库耗时、全天趋势、按入口/账户统计、小时热力图和分时表；无耗时样本保持未知。UI明确说明这些是接收消息级记录，不等同拆分订单张数或人工业务正确率。
- 发布组件含 `GET /api/admin/order-statistics/daily-parsing?day&region&interval`，字段消费者包括 `summary`、`buckets`、`hourly`、`accounts`、`sources`、`durationBuckets`、引擎与状态计数等。页面资源支持一个明确标记为“本地模拟/虚构数据”的预览分支；本地产品不启用该虚构分支。

## 证据边界

目前可证明的是发布资源中存在以上视图、标签、筛选控件、请求 URL / 方法 / 部分字段以及这些视图读取的对象属性名。没有可验证的后台权限主体、非空响应、错误响应或任务/追踪写入行为。因此不能把本地订单金额/状态统计等同于源站解析引擎质量、每日接收统计、微信/OCR来源、结算或服务端追踪。

## 当前重建范围

- 本地 `GET /api/admin/order-statistics?lotteryCode=ALL|MACAU|HONG_KONG` 是已保存订单的只读快照；使用本地数据且明确标记结算未知。
- 本地快捷解析任务和订单只保存各自实际存在的记录。若接入订单追踪，只能将留存订单、明确关联的快捷任务和本地时间字段作为证据；无证据的微信消息、图片识别、来源发送者、接收时刻、源解析规则版本必须保持未知，不得用空列表解释为“未发生”。
- 每日原站消息解析统计仍缺少接收消息、OCR/微信处理、解析过程与入库遥测，不能从本地订单/任务外推消息量或源站解析率。本地现在提供独立的**快捷录单任务活动统计**，范围限定已保留的任务状态/任务创建时间和新采集的实际解析函数执行耗时；不是源接口的等价实现。地区只有在关联仍保留订单可证明单一彩种时归类，未归类或跨彩种任务只在全部范围展示。当期留存原单统计作业及持久复用现已实现，见[当期原单交付](current-document-statistics-implementation.md)；每日活动仍为本地任务遥测范围。
