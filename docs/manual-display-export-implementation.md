# 手工投注摘要与导出一致性修复

2026-11-28。工作台原先把`#1. special 1 10元`显示为中文摘要，但CSV及图片仍使用机器文本，图片按中文摘要筛选也会漏单。现在CSV、图片文本和图片客户端筛选均复用既有salesRaw，与工作台显示一致；原文、子项、金额和已保存结算仍保留。

[编码前契约](manual-display-export-contract.md)明确只改显示读取。12组保留源码sl离线对照由[修改前](evidence/manual-display-export-before-20261128.json)9组不一致变为[修改后](evidence/manual-display-export-after-20261128.json)0组不一致。片段含sl/ll、CSV的hf及图片的vf，记录发布JS的SHA256和UTF-16偏移。这不是源站现场录单、非空账本或新增REA结果。

`frontend/src/domain/orderRead.js`的工作台CSV原文列采用salesRaw；`orderImages.js`新增displayRaw供关键词筛选和排版。rawText/selectionText不覆盖，统计CSV及统计图片仍展示原账本文本；修改原文、重新解析和API提交也继续使用原字段。特殊/正码补两位、四种类型名称、重排编号及部分命中行为均沿用已有源兼容转换，不增加第二套识别器。

在 `D:\liuhecai\frontend` 顺序运行浏览器专项，独占5174/8789：

```powershell
npm test
npm run test:exports -- --reporter=line
npm run test:order-receipt -- --reporter=line
npm run build
```

单元188/188、完整导出网页7/7、真实本地结算回读2/2及构建212模块通过。后端导出服务34项亦通过；本轮只修改测试用export-fixture的一条历史机器文本，其`特码07/10元`与真实子项一致，不修改生产PHP接口。

浏览器实际输出[CSV](verification/local-manual-display-export-20261128.csv)、[简约图](verification/local-manual-display-export-simple-20261128.png)和[详情图](verification/local-manual-display-export-detail-20261128.png)。真实canvas文字及人工看图确认`手动投注： #1 特码 07，10元`、本金10和退水0.40；API回读仍为原文`#1. special 7 10元`及RECORDED状态。中文摘要关键词另用真实图片API数据调用客户端报告函数核验，未伪造服务端中文检索行为。现有争议金额/错误行合计、活动金额不一致拒绝、额度幂等、取消与迟到快照等导出用例一并通过。

在 `D:\liuhecai`：

```powershell
node tools/verification/verify-manual-display-export-source.mjs
node tools/verification/verify-disputed-export-source.mjs
python tools/verification/verify-manual-display-export-preview.py
php backend/scripts/order-export-smoke.php
node tools/verification/verify-local-stack.mjs
python tools/verification/verify-review-gate-preview.py
python tools/research/audit_inventory.py
```

手工摘要源对照12组通过；原争议金额源纯函数16组继续通过。不要用`--baseline`重写已保留的修改前证据。各项范围、日志和代码摘要见[验证汇总](verification/manual-display-export-summary-20261128.json)。图片中的待结算汇总是既有、明确标注的展示差额，正式结算继续依据原回执。

5180为Vite开发服务，实际模块已只读核对；dist单独完成构建。8896健康及解析核验通过，37业务键摘要保持，仍28单/12业务员/2反馈；没有日常录单、导出登记、结算或删除写入。无生产PHP、DDL、赔率或解析引擎修改，仍001–025/84表、引擎v16。

生产发布完整新dist，回退使用`backend/runtime/deployment-backups/manual-display-export-20261128/dist`，不覆盖业务状态、不seed或重启PHP。源手工单创建的实际原文格式、服务端中文摘要检索、争议单正式写入及非零结算账本仍未证明；不将本轮显示兼容称为全站等价完成。操作流程见[下注与结算](betting-settlement-workflow.md)，部署见[总交付](web-delivery.md)。
