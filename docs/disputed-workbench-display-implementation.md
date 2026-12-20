# 工作台争议记录显示交付

2026-11-28。Vue工作台现在读取源发布组件已明确消费的争议元数据：原入账金额单独保留，列表可展示识别金额/退水，争议ERROR行标黄、显示箭头和正常序号，普通ERROR仍显示错误原因。

[范围契约](disputed-workbench-display-contract.md)写于实现前。[发布资源证据](evidence/disputed-workbench-display-static-20261128.json)保留两个文件的SHA256与6段UTF-16偏移；这是读取已保留JS/CSS，未执行源站写入，也不是新增REA结果。

`frontend/src/domain/workbenchOrders.js`负责逐页显示映射，`OrderList.vue`在首次读取、追加、后台刷新中使用。`accountedAmount`保存原显示金额，`amount/rebate`接收识别覆盖；`totalAmount/rebateAmount/settlementRead`、子项和状态保留。0有效，null回退，格式错误拒绝当次更新；安静刷新失败时保留已确认列表。summary直接取API值。统计页不应用工作台覆盖。

未带元数据的现有webman响应保持兼容。本轮未新增争议单写入口、数据库表或PHP变更，仍迁移001–025、84表，解析引擎v16；本地待核任务继续拒绝自动生成普通订单。界面支持读取这组字段，不代表已经实现源端争议单持久化。此显示模块交付时尚未覆盖导出；后续[CSV与图片读取](disputed-order-export-implementation.md)已补齐识别金额覆盖，正式结算仍采用原回执契约。

在 `D:\liuhecai\frontend`：

```powershell
npm test
npm run test:order-table -- --reporter=line
npm run build
```

单元182/182、完整订单表网页12/12通过；最后校正标黄样式后，新增的工作台/统计专项2/2再次通过，实际检查单元格背景为`rgb(255, 242, 198)`。构建212模块。浏览器使用隔离5174/8789，争议响应为已知客户端形状的本地注入数据，不冒充非空源回包。用例覆盖各页独立覆盖、0/null、服务端汇总、错误刷新保留、恢复后双页重载、手机无页面溢出和统计页原金额。[最终专项日志](verification/disputed-workbench-browser-20261128.txt)、[构建日志](verification/disputed-workbench-build-20261128.txt)与[手机截图](verification/local-workbench-disputed-mobile-20261128.png)保留；截图已人工检查箭头、标黄与表内滚动。

在 `D:\liuhecai`：

```powershell
python tools/research/capture-disputed-display-static.py
python tools/verification/verify-disputed-workbench-assets.py
python tools/verification/verify-review-gate-preview.py
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

日常5180/8896健康及只读解析检查通过。5180是Vite开发服务，已读取实际提供的组件及helper并检查映射入口和箭头；[模块证据](verification/disputed-workbench-preview-assets-20261128.json)记录源文件与服务变换后各自的SHA256，不将开发服务误称为dist发布。37个业务键摘要保持`6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552`，28单/12业务员/2反馈；未在日常提交录单、统计、结算或删除任务。完整构建已输出dist；构建前的dist保存在`backend/runtime/deployment-backups/disputed-display-20261128/dist`。生产环境可发布完整新dist，无须重启PHP或seed；回退时将该完整备份dist作为发布目录，保留业务数据。

源争议记录如何生成、是否入账及怎样结算仍没有正式成功回执。现有29玩法结算是明示的本地参考模型，操作和金额口径见[下注与结算流程](betting-settlement-workflow.md)；全站等价仍未完成。
