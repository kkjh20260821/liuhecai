# 争议记录的CSV与图片导出交付

2026-11-28。工作台原来能显示识别金额，但CSV仍读取原订单金额，图片没有应用争议元数据。现在三处复用同一映射：例如原金额40元、识别金额30元，列表和导出行均可显示30元，原金额、子项和正式结算回执保留。

[编码前契约](disputed-order-export-contract.md)限定显示读取及验证范围。[源函数证据](evidence/disputed-export-source-functions-20261128.json)保存发布JS的SHA256、UTF-16片段和16组离线对照。实际执行的是保留源码中的纯映射ll和图片汇总Pn，数据为合成DTO；未执行源站网络、任务或资金写入，也不是新增REA结果。

源图片最终汇总由gr调用Pn，后者排除ERROR/CANCELLED。故争议错误行显示30元、0.30退水时，图片有效本金和退水合计仍可为0；不能沿用上层wf的临时reduce冒称最终图片合计。活动单识别金额与子项不一致时，两端均拒绝导出，不修改原子项来凑齐。

| 代码 | 最终行为 |
|---|---|
| `frontend/src/domain/workbenchOrders.js` | items/rows共用workbenchRows，保留accountedAmount及accountedRebate，0有效、null回退 |
| `frontend/src/domain/orderRead.js` | 工作台CSV行读取显示金额/退水，服务端summary保留；统计CSV仍读取原账本字段 |
| `frontend/src/domain/orderImages.js` | 全量图片rows先应用元数据再过滤关键词；ERROR行仅展示，活动单继续校验子项；正式回执用原金额/退水核对 |

带本地settlementRead的净额继续读取保存的playerNet，隐藏退水不改变它。源hf对未结算行也输出展示差额，本地无正式结果时仍保留未知；源非零资金公式及争议单写入/结算尚未取得，这些仍是明确的等价限制。

在 `D:\liuhecai\frontend` 运行，浏览器专项依次独占5174/8789：

```powershell
npm test
npm run test:exports -- --reporter=line
npm run test:order-receipt -- --reporter=line
npm run test:order-table -- --reporter=line
npm run build
```

单元186/186、导出网页6/6、真实本地结算回读网页2/2及订单表网页12/12通过，构建212模块。导出测试实际下载[CSV](verification/local-disputed-export-20261128.csv)、[简约图](verification/local-disputed-export-simple-20261128.png)和[详情图](verification/local-disputed-export-detail-20261128.png)，捕获真实canvas文字并人工检查两图：行金额30、退水0.30、合计0及解析错误状态均可见。浏览器争议状态和元数据为注入的已知客户端形状，登记走隔离webman；直接API回读原单仍RECORDED、10元，不声称后端已经创建争议单。活动单金额不一致时，0登记、0下载。原有全分页导出、额度幂等、响应丢失、canvas失败、取消及过期快照拒绝也通过。

源纯函数16组包含14组金额一致及2组共同拒绝，覆盖错误/取消/待结算/已结算、0/null、隐藏退水和关键词。初次单元用例误带了用于另一个测试的无效回执，初次网页用例误将可见“搜索”文字当作实际aria-label；修正测试fixture/定位后通过，初始日志保留。本轮未修改产品搜索按钮。

原金额或原退水为null时，识别金额不得用于替代原值通过正式回执核验；使用字段存在性判断而非null合并回退。该保护追加后，单元、构建及真实结算回读重新核验。详细计数、各次范围及日志见[验证汇总](verification/disputed-export-summary-20261128.json)。

在 `D:\liuhecai` 运行只读核验：

```powershell
node tools/verification/verify-disputed-export-source.mjs
python tools/verification/verify-disputed-export-preview.py
python tools/verification/verify-review-gate-preview.py
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

5180的Vite实际提供模块已核对，[记录](verification/disputed-export-preview-20261128.json)保存源文件和服务变换后各自的SHA256；构建dist独立验证。8896健康及只读解析通过，37业务键摘要保持，仍28单/12业务员/2反馈。没有日常录单、导出登记、统计、结算或删除写入。

无PHP/DDL修改，仍001–025、84表和解析引擎v16。生产发布完整新dist即可；构建前dist位于`backend/runtime/deployment-backups/disputed-export-20261128/dist`，回退恢复该完整发布目录，保留业务状态，不seed或重启PHP。总交付和下注/结算操作分别见[网页交付](web-delivery.md)、[流程说明](betting-settlement-workflow.md)。
