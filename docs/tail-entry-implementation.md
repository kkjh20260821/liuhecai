# 尾数连选号页实现与交付

网页入口为 `/sales` → 尾数连；支持二、三、四、五尾连，普通与拖头模式。`TailCombinationEntry.vue`显示A/B赔率、分档返水、占成、带1–49号码及波色的尾数卡片、胆码/拖码转移和组合金额汇总。金额、下注权限、当前期及禁录校验继续由既有Vue状态和webman接口执行。

普通模式选择 n 个尾数，k尾连记为 C(n,k) 注；拖头模式必须有1至k−1个胆码，从拖码补足k个。例：三尾连普通选0/1/2/3，每注2.50元，4注共10.00元；拖头胆1、拖0/2/3，每注2.50元，3注共7.50元。点击下注先显示组合确认，再确认才写入；保存后清空选择和金额。含0尾的每一组合使用B档，其余使用A档。实际赔率与返水使用该单保存的配置快照。

`SalesView.vue`复用原状态、确认弹窗、香港休市提示、幂等回执与上下文失效保护。尾数页使用独立参数/操作区，其他玩法继续使用原表单；快速录入收起通用选号区时不隐藏尾数页。`tail-entry.css`由留存的两份源CSS提取相关选择器，隔离作用域并保留层叠、字体及容器断点；不加载源站JS，无新PHP业务代码、迁移或数据重算。

## 证据和复现

编码前范围见[契约](tail-entry-contract.md)和[本地基线](verification/tail-entry-before-20261128.json)。源站依据是2026-11-27保留的SalesView编译模板与CSS，以及既有尾数拖头页面快照。几何对照采用独立抄录的源模板HTML和完整原CSS在本地重放，不代表源站非空现场或全站像素等价。未新建源站订单或改变配置。

新增浏览器5项：结构；二至五尾的普通/拖头8单真实保存与32注回读；A/B不同赔率及返水快照；转移/胆码上限/重置与切换清空/金额和权限保护；390及320视口；1080/700/390/300容器的两模式布局。实际8单各2.50元/注，总80.00元，仅写入测试套件专用8789状态。布局测量共7196项，数值容差0.1px、颜色精确相等，0超差项；包含参数色块与彩球颜色。

验证记录与运行包见[机器汇总](verification/tail-entry-summary-20261128.json)。初次布局对照发现源继承行高、12px字号和分类参数色块遗漏，已补齐。原手工流程、工作台、197项单元及Vue构建均独立验证。源码发布清单中的解析版本曾固定为v16，本轮改为从包内ParserRuleRuntime读取，并增加清单身份验收；实际引擎仍为v17。

在 `D:\liuhecai` 运行：

```powershell
node tools/research/derive-tail-entry-style.mjs
python tools/verification/verify-tail-entry-preview.py
```

在 `D:\liuhecai\frontend` 顺序运行，浏览器套件独占5174/8789：

```powershell
npx playwright test --config=playwright.tail-entry.config.js
npx playwright test --config=playwright.manual-flow.config.js
npm run test:workbench
npm test
npm run build
```

## 部署与回退

最新源码运行ZIP及SHA256见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK说明Vue、webman、MySQL及Nginx部署；MODULES说明各页面入口和代码；BETTING说明下注、参考结算、复核与撤销。当前仍为25迁移/84表，没有新增DDL。既有结算为本地参考规则，源站非零财务等价尚未证明。

日常预览为前端5180、后端8896，日常Vite服务已读取新版源码，运行包附静态构建；保留37业务键、28单/12业务员/2反馈。旧构建在 `backend/runtime/deployment-backups/tail-entry-20261128/dist`，上一完整包为 `releases/dafuhao-web-20261128-004003.zip`。回退时成套替换前端源码及dist资源；无需回滚数据库，勿用旧状态JSON覆盖新增订单。Linux/systemd/TLS现场仍未验证。
