# 订单下方插入弹窗交付

业务员页具有AUTO_PROCESS权限的账号，可从订单行点击“在此订单下方插入”。新 `OrderInsertDialog.vue`恢复源模板的720px宽度、单行目标信息、原文引用、六行2000字符编辑器及单一提交按钮，打开即聚焦原文。`order-insert.css`从保留的InsertOrderDialog独立作用域派生，不加载源站脚本。

输入非空后点击“插入并入账”，原文首尾空白完整发送，后端继承目标业务员并按原解析器展开全部玩法。网页刷新后，新组紧跟目标单下方，逐注金额和原请求回执均可查询。源站真实服务端插入排序未取得写入证据；此排序与事务属于本地已实现行为。

相同已提交原文复用上次requestId。只编辑又还原为原文后重试，也保持同一请求；实际提交另一段原文才生成新请求。提交失败保留编辑器，20秒或网络中断只表示结果尚未确认；原文重试读取后端已有幂等回执，不能推断没有保存。既有 `expectedRevision` 和后端权限/禁录/期次/解析复核校验保留。

补充本地生命周期保护：账号、业务员、彩种、期次改变时关闭旧弹窗并取消等待，卸载后不再处理迟到结果。已在后端保存的单据不会因取消等待而撤销，仍可按原请求回读。基线实证旧通用弹窗在彩种切换后仍保留；当前已修正。键盘Tab圈定、Escape/遮罩关闭、关闭后焦点恢复；提交中不允许关闭。极低手机视口内弹窗可滚动，保留所有操作。

`OrderList.vue`接入独立插入弹窗；`OrderActionDialog.vue`删除旧插入分支，继续处理原删除和子项明细。没有新增PHP业务代码、数据表、解析规则或资金算法。

## 验证与复现

编码前见[契约](order-insert-dialog-contract.md)、[界面基线](verification/order-insert-before-20261128.json)和[切换彩种基线](verification/order-insert-context-before-20261128.json)。源依据为保留SalesView编译模板与CSS，见[静态证据摘要](evidence/order-insert-dialog-static-20261128.json)；本轮没有源站网络请求或业务写入。

11项新网页专项全部通过：多玩法真实插入两组5.75元、位置/原文/逐注/回执回读、丢失响应后改又还原原文不重复、另一原文新请求、无效输入、20秒中止再试、忙时关闭阻断、账号/人员/彩种/期次/卸载隔离、UTF-16长度及键盘焦点、390×400短视口操作。源模板结构用独立HTML抄录并配完整原CSS在1440/800/390宽度本地重放，270项几何/字体/样式无超差（数值容差0.1px、字符串精确相等）；不代表源站现场或全站等价。

原订单操作、实际结算回读、单元197项及229模块构建的结果与源码运行包见[本轮验证汇总](verification/order-insert-summary-20261128.json)。浏览器测试独占5174/8789，在 `D:\liuhecai\frontend` 顺序执行：

```powershell
npx playwright test --config=playwright.order-insert.config.js
npm run test:orders
npm run test:order-receipt
npm test
npm run build
```

在 `D:\liuhecai` 可重新派生CSS、验证日常运行：

```powershell
node tools/research/derive-order-insert-style.mjs
python tools/verification/verify-order-insert-preview.py
```

## 部署与回退

完整包及SHA256见[发布汇总](verification/web-release-summary-20261128.json)，包内RUNBOOK说明Vue、webman、MySQL和Nginx运行，MODULES列模块入口，BETTING说明下注、参考结算和撤销。仍为25迁移/84表，解析引擎v17，没有新DDL。

日常5180的Vite服务已读取当前源码，8896只做健康检查；37业务键和28单/12业务员/2反馈保持。旧dist在 `backend/runtime/deployment-backups/order-insert-20261128/dist`，上一包为 `releases/dafuhao-web-20261128-012859.zip`。回退时成套恢复前端源码和dist，不覆盖业务JSON或数据库。源非零财务与全站完全一致仍未证明，Linux/systemd/TLS现场未验证。
