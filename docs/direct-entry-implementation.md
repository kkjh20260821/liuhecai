# 平码、平特尾与平特肖金额页交付

`/sales` → 平码/平特尾/平特肖使用独立 `DirectAmountEntry.vue`。平码恢复五列1–49彩球金额表；平特尾和平特肖恢复“尾数/正肖、号码、赔率、金额”四列表格。参数区显示赔率、分档返水及占成，0尾和当期本年生肖的行显示B档赔率，其他行显示A档。

生肖表按当前期年度配置排序并展示号码，本年生肖行包含01/13/25/37/49。例如马年第一行是马；换年度配置后顺序和号码映射随之更新。配置缺失或无效时不允许提交生肖玩法。`SalesView.vue`以显示顺序构造直接金额条目，不再按用户填写先后排列生肖；金额、选择值和原单快照仍由既有webman校验、展开和保存。

每个有正金额的号码/尾数/生肖为1项，空或0不形成项。输入保留源网页的number/step属性，本地保存仍要求正数且最多两位小数；点击下注直接提交，无组合确认。保存成功只清空仍与原请求一致的输入；提交前失败可用原请求重试，提交后丢失响应先读回执，不重复写单，新编辑金额不会被旧回执清掉。香港休市提示、账号/人员/彩种/期次保护继续使用已有流程。

`direct-entry.css`隔离派生留存原CSS的相关规则与全局输入样式，保留普通网页宽表。窄屏在录入区内部横向阅读，可滚到最后一项；没有采用原生客户端布局。其他玩法及后端业务代码、解析引擎、迁移、金额算法和参考结算不变。

## 验证与复现

编码范围见[契约](direct-entry-contract.md)；[旧版基线](verification/direct-entry-before-20261128.json)由上一完整运行包的两份原Vue入口恢复后独立采集。初次基线在尚未结束时被源码修改打断，随后校正了模板属性闭合和测试中的玩法误字，保留失败日志并重新从上一包采集通过。最终专项在新版源码下完整运行。

新增网页6项验证三页结构、71项全选真实保存、逐注与原请求回读、A/B不同赔率/返水快照、反向填写仍按显示顺序提交、两位小数金额、重置及切换清空、无年度配置/未开放玩法阻断、丢失响应原请求恢复、手机最后一项可操作。全选3单71项17.75元；另有真实回执恢复7.25元。均仅写测试专用8789环境，日常8896无业务写入。

源证据为保留的21/22/23页面快照及SalesView编译分支/CSS。本地对照用独立HTML抄录配完整原CSS，在1080/700/390三个宽度比较三页，10557项几何、字号、颜色、边色与圆角无超差（数值容差0.1px，字符串精确相等）。初次发现输入边色/圆角遗漏，已按源全局输入规则补齐。此方法属于留存模板本地重放，不能代替源站现场或全站等价证明。

验证日志、源码差异、运行包和SHA256见[本轮汇总](verification/direct-entry-summary-20261128.json)。在 `D:\liuhecai` 运行：

```powershell
node tools/research/derive-direct-entry-style.mjs
python tools/verification/verify-direct-entry-preview.py
```

在 `D:\liuhecai\frontend` 顺序运行，网页套件独占5174/8789：

```powershell
npx playwright test --config=playwright.direct-entry.config.js
npx playwright test --config=playwright.manual-flow.config.js
npx playwright test --config=playwright.manual-context.config.js
npm run test:workbench
npm test
npm run build
```

## 部署与回退

完整包及SHA256见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK说明Vue/webman/MySQL及Nginx运行，MODULES列模块与代码，BETTING说明下注、参考结算、复核和撤销。仍为25迁移/84表、解析引擎v17，无新DDL。

日常5180是Vite服务，读取当前源码；运行包附dist供部署。8896仅做健康检查，保留37业务键与28单/12业务员/2反馈。旧dist保存在 `backend/runtime/deployment-backups/direct-entry-20261128/dist`；上一完整包为 `releases/dafuhao-web-20261128-011417.zip`。回退时成套恢复前端源码/dist，不覆盖业务JSON或数据库。源非零财务、全站完全一致和Linux/systemd/TLS现场仍未证明。
