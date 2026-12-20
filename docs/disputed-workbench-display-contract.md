# 工作台争议行读取契约

2026-11-28。在既有页面清单的工作台订单模块补齐读取层，不新增争议单录入或资金规则。

依据保留的源发布 `SalesView-CYGQki3z.js` 中 `ll` 映射及列表加载：`disputedRowIds`决定标黄；`disputedRecognizedAmounts[id] ?? original.amount`决定展示金额；`disputedRecognizedRebates[id] ?? original.rebate`决定展示退水。`accountedAmount`独立保存原金额。汇总直接读取接口summary，不由识别金额重算。源ERROR且disputed的记录显示正常序号、争议箭头，不显示普通错误提示。

本次范围：Vue工作台首次加载、分页追加、自动刷新均逐页应用对应元数据；保留本地订单`totalAmount/ rebateAmount / settlementRead`及其子项、状态、错误信息；统计页沿用账本读取，不套用工作台元数据。未返回元数据的现有webman接口保持兼容。null覆盖值回退，0保留；格式错误拒绝本次加载，安静刷新保留上一确认列表。

不在本轮推断源争议记录创建条件、确认写入、撤销或结算算法；不新增数据库字段，不给本地失败任务制造争议订单。CSV与图片仍执行已交付的账本/回执契约，源争议导出等价另列未完成项。

验证使用隔离浏览器服务，注入的是已观察到的客户端响应形状，不声称获得源站非空争议回包。覆盖两页各自覆盖值、0/null、普通ERROR与争议ERROR、服务器汇总、静默刷新、账本统计不受影响。日常预览只读核验业务摘要，禁止seed及提交任务。
