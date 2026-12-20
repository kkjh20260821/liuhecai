# 连码、不中与生肖连选号页交付

`/sales` 的连码5项、不中4–15共12项、生肖连2–5共4项，合计21个子玩法，已使用独立 `CombinationEntry.vue`。普通模式显示彩球及已选择状态；胆拖分为胆码、拖码两区，数字玩法各含1–49五列号码，生肖玩法显示当期生肖映射与号码卡片。参数区、模式/金额操作区、数量汇总和子玩法导航按留存源模板恢复；不中导航按源站显示数字形式“4不中”至“15不中”。

连码与生肖连普通模式为 C(n,k)，拖头为 C(拖码数,k−胆码数)，胆拖包含所有胆码且上限k−1。不中普通/胆拖均须恰好k个，只形成1注；超选不会加入。跨区选择会从原区移除。切换子玩法或模式、重置，以及既有业务员/彩种/期次切换会清空当前选择和金额。

生肖卡片及组合预览按当前期年度映射从本年生肖开始排列。例如马年：马、蛇、龙、兔、虎、牛、鼠、猪、狗、鸡、猴、羊；马卡片含01/13/25/37/49。`manualFlow.js`修正了此前固定生肖顺序的预览排列；改变年度配置会改变显示顺序，含本年生肖的组合仍为B档，其他为A档。既有后端负责真实组合与配置快照，不重新给历史订单定价。

前端继续复用现有组合确认、香港休市提醒、金额/权限/禁录/期次校验及幂等回读。源CSS保留数字选择区的宽表阅读方式，窄屏在组合组件内水平滚动，外层文档不随之变宽；可滚到末列选择49。没有添加原生客户端、PHP业务代码、迁移或新的结算口径。

## 验证与证据

编码前已记录[功能契约](combination-entry-contract.md)、三类玩法两模式[本地基线](verification/combination-entry-before-20261128.json)。本轮源证据为已保存发布模板/CSS和57–62连码选择/拖头/清空快照，没有对源站写单或变更配置。结构与CSS对照采用独立HTML抄录及完整源CSS本地重放，不能据此声称源站现场或全站完全一致。

21个子玩法、两模式共42单均用隔离8789的真实webman保存，逐注/幂等提交回执回读一致；共85注106.25元；金额、注数、胆码包含、不中恰好选满及生肖A/B快照均验证。其他专项涵盖跨区转移、胆码上限、模式/子玩法清空、重置、当期生肖映射和390px各模式末列可操作。几何、字号、背景和颜色以0.1px数值容差/颜色精确相等对照1080、700、390三个宽度、三类玩法两模式，14868项无超差。

初次布局对照发现继承输入文字色遗漏，已从源全局规则补齐 `#294047`；生肖顺序和不中数字标签在复核模板后补齐。原手工、上下文保护、尾数连及工作台回归结果、完整包与SHA256见[本轮验证汇总](verification/combination-entry-summary-20261128.json)。

在 `D:\liuhecai` 运行样式派生与日常只读校验：

```powershell
node tools/research/derive-combination-entry-style.mjs
python tools/verification/verify-combination-entry-preview.py
```

浏览器套件独占5174/8789，在 `D:\liuhecai\frontend` 顺序运行：

```powershell
npx playwright test --config=playwright.combination-entry.config.js
npx playwright test --config=playwright.manual-flow.config.js
npx playwright test --config=playwright.manual-context.config.js
npx playwright test --config=playwright.tail-entry.config.js
npm run test:workbench
npm test
npm run build
```

## 部署与回退

完整包入口见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK说明Vue/webman/MySQL及Nginx运行步骤，MODULES列各页面代码入口，BETTING说明下注、参考结算、复核和撤销。仍为25迁移/84表，解析引擎v17，PHP业务源码保持。

日常5180是Vite服务，已读取新版Vue源码；dist供运行包部署。8896只做健康检查，保留37业务键和28单/12业务员/2反馈。上一完整包为 `releases/dafuhao-web-20261128-010038.zip`；旧dist在 `backend/runtime/deployment-backups/combination-entry-20261128/dist`。回退时成套恢复前端源码/dist，不覆盖业务JSON或数据库。参考结算与源站非零财务、全站完全一致及Linux/systemd/TLS现场仍未证明。
