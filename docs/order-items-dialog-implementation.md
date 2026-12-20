# 业务员投注子项弹窗交付

`/sales` 点击原文后打开独立 `OrderItemsDialog.vue`，恢复源网页820px“📋 明细”、原文引用、玩法/内容/倍数/金额/返水/操作六列表格、波色彩球和生肖。组合或分类项显示selectionText；pending读取原单A/B赔率，已结算优先显示实际保存的settlementOdds。金额按源两位小数去尾零显示，未知值保留—。统计明细页 `/bet-details` 继续使用原只读三列表。

原单解析错误单独显示ERROR行，可进入整单删除确认。网络失败、超时或畸形响应显示读取错误，保留上次明细并禁用新删除，不伪装成解析错误或空单。读取带15秒取消和代次检查，校验稳定ID、唯一性、统一revision及数组结构。账号、人员、彩种、期次改变或卸载后，取消等待并忽略迟到响应。

删除子项需二次确认，仍按原itemId、expectedRevision和requestId操作；丢失响应原请求可重试。删除已提交但重新读取失败时，保留旧内容并说明已提交，确认按钮改为“重新读取明细”，此后只读而不再重复DELETE。成功读取后替换明细，最后一项删除后关闭弹窗并从订单列表移除。重复号码仍按不同itemId操作，不能按显示号码删除。

源中奖样式要求已结算、WON且winAmount>0；本地参考模型明确扩展：完整已保存结算回执为SETTLED且结果WON时，即使派奖四舍五入为0仍保留中奖标记。零派奖不被误当作未中；撤销结算后恢复pending并移除标记。金额和结算算法没有改变。

“刷新明细”和“结算试算”是保留的本地入口，不冒充源模板原有操作。嵌套试算使用3600层，位于源明细3400层之上；子项确认3500层，焦点圈定/恢复、Escape和手机短视口均验证。`ReferenceSettlementDialog`仅新增可选zIndex属性，原调用默认1400不变。

## 证据与复现

编码前见[契约](order-items-dialog-contract.md)、[旧界面基线](verification/order-items-before-20261128.json)；源发布模板/CSS/helper哈希见[静态证据](evidence/order-items-dialog-static-20261128.json)。本轮未访问或写入源站。

新增网页专项覆盖结构、实际30.00元原单删除一项后20.00元回读、成功后读失败/恢复、最后一项移除、网络与畸形读取保留旧内容、受控ERROR列表显示及真实整单删除、读取15秒超时、账号/人员/市场/期次/卸载隔离、手机焦点及试算层级。另两项独立真实参考结算验证470.00元中奖显示、0.00派奖WON/-0.01玩家净额及撤销恢复pending。ERROR展示采用受控读取DTO，真实删除和结算回执由隔离webman保存，不能推导源端错误单创建语义。

三宽度1440/900/390、三类数字/分类/ERROR视图共1872项几何/字体/颜色对照0超差（数值容差0.1px、字符串精确相等）。对照使用独立HTML抄录配完整原CSS，并临时隐藏本地刷新/试算按钮；属于留存模板重放，不是源站现场。首轮功能10/11通过，焦点测试误将带关闭按钮的三控件顺序视为二控件循环；已明确把取消/确认作为确认层的键盘循环，完整复跑通过。源删除重读失败会被当作空数组，本地保留成功/读取失败的区别。

最终网页、订单、结算试算、回执、快捷及197单元/231模块构建结果见[本轮验证汇总](verification/order-items-summary-20261128.json)。所有写入仅使用测试专用8789。浏览器套件独占5174/8789，在 `D:\liuhecai\frontend` 顺序运行：

```powershell
npx playwright test --config=playwright.order-items.config.js
npx playwright test --config=playwright.order-items-receipt.config.js
npm run test:orders
npm run test:settlement
npm run test:order-receipt
npm run test:quick
npm test
npm run build
```

在 `D:\liuhecai` 运行样式派生与日常只读校验：

```powershell
node tools/research/derive-order-items-style.mjs
python tools/verification/verify-order-items-preview.py
```

## 部署与回退

完整包及SHA256见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK说明Vue/webman/MySQL/Nginx运行，MODULES列代码，BETTING说明下注、参考结算和撤销。PHP源码、解析身份v17、25迁移/84表保持，没有新增DDL。

日常5180是Vite服务，读取当前源码；8896只做健康检查，37业务键与28单/12业务员/2反馈保持。旧dist在 `backend/runtime/deployment-backups/order-items-20261128/dist`，上一包为 `releases/dafuhao-web-20261128-014229.zip`。回退成套恢复前端源码和dist，不覆盖业务JSON或数据库。源非零财务和全站完全一致仍未证明，Linux/systemd/TLS现场未验证。
