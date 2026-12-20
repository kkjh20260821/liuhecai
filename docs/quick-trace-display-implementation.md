# 解析过程：选号、计价公式与核对说明

后续更新：[真实解释候选](quick-interpretation-search-implementation.md)已接通有界单字删除及整单复核。下文“候选搜索未实现”描述本显示模块交付当时的状态；当前完整源词库/多编辑搜索仍未还原。

2026-11-28。订单“查看解析过程”按源站发布模板展示选号结构与计价公式，补齐逐段警告、声明合计差额、整单提醒和自动兼容记录。弹窗为760px，窄屏订单信息换行，720px以内全屏，字号与保留源样式最终层叠一致。原文修改、正式下注和结算仍由原有接口执行。

## 展示行为

`frontend/src/domain/quickTraceDisplay.js`依据源b/x/O/S等纯函数，递归解释胆/拖、集合交集、固定组合、生肖、尾数与属性。公式读取已返回注数、单价、总额；包额显示“本段共包”，没有在前端重新计价或分配余分。按源标签区分“二中二”“平码生肖”“每个生肖包额”等，展开号码保留顺序、重复与来源。

`QuickTraceResult.vue`显示每段合计与声明差额、待复核原文、逐段和整单提醒、原文UTF-16位置及全角/大写金额兼容记录。后端返回完整解释候选时，可以载入解释重新试算；此操作只更新编辑器和调用只读trace，不修改原单。当前本地服务的解释候选仍为空，本轮只验证返回DTO的展示与载入契约，没有实现候选搜索引擎。

`QuickTraceDialog.vue`按源订单信息头和正文结构组织上述组件；`quick-trace.css`由保留的两份CSS派生，用单一`.quick-trace-presentation`前缀隔离，保留原层叠和断点。`node tools/research/derive-quick-trace-style.mjs`可重新生成。没有把源站脚本作为生产依赖。

有三处明确的本地适配：

- 本地`executable`可表示已确认的部分条目，整单通过提示同时要求`saveable=true`。待复核/合计失配仍阻断，并展示已识别或待复核金额；展示金额不代表已入账。
- 内部引擎及缓存哈希仅用于现有后端校验；页面按市场和真实配置代次显示简短版本，保持源站`MACAU-v78`一类显示角色，不伪造源站版本号。
- 本地未完成解释搜索不说明原因；提示“解释结果待核对，搜索未穷尽，请分段核对”，不推断一定是文字或候选过多。每个属性组继续使用既有中文名称。

勾选附言时保留已有结果与其余勾选框，签名改变仍使旧确认失效；重新试算后才可核对新结果。此处修复了组件重组后第一项勾选导致整个选项区隐藏的问题。既有原单保存幂等回执、原文、逐注金额及结算接口保持。

## 证据与验证

修改前先保存[契约](quick-trace-display-contract.md)、[源资源摘要/片段](evidence/quick-trace-display-static-20261128.json)及[三宽度差异](verification/trace-display-geometry-before-20261128.json)。源发布资源在本轮没有重新网络请求。

离线执行源纯函数，对283条保留trace、315个子句核对选号、玩法标签、公式、声明范围及辅助边界，1276项通过。新增浏览器3项覆盖真实20元重复单及原文留存、全角/大写金额兼容与声明、部分识别阻断、返回解释载入但零写单；候选展示用受控DTO，真实记录保持原20元。

三宽度1440×1000、980×900、390×844共135项几何测量差值0。比较方法是源子组件原编译渲染函数配本地Vue及只读DTO，外框按保留SalesView模板组装；内部规则标识映射为同一展示版本。此为保留模板重放，不能代替源站非空页面现场或全站像素等价。截图见[桌面](verification/trace-display-1440-after-20261128.png)、[手机](verification/trace-display-390-after-20261128.png)。

完整快捷28项、结算回读专项及初次失败/修复过程见[本轮机器汇总](verification/trace-display-summary-20261128.json)。197项单元和222模块构建通过。原快捷断言改用源展示的公式、已识别金额、状态和声明差额；逐注金额、写入次数、原文替换及七球试算断言保留。

在仓库根运行：

```powershell
node tools/verification/verify-quick-trace-display.mjs
python tools/verification/verify-trace-display-preview.py
```

浏览器套件独占5174/8789，必须在`D:\liuhecai\frontend`顺序运行：

```powershell
npx playwright test --config=playwright.trace-display.config.js --reporter=line
npm run test:quick -- --reporter=line
npm run test:order-receipt -- --reporter=line
npm test
npm run build
```

## 运行包与回退

最新ZIP、SHA256和干净解压验收见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK包含Vue、webman和MySQL运行步骤；MODULES列模块，BETTING说明下注、参考结算、复核和撤销。生产改动为上述4份前端文件，PHP、迁移、解析身份和金额算法没有改变。

上一完整包`releases/dafuhao-web-20261127-234428.zip`及旧构建`backend/runtime/deployment-backups/trace-display-20261128/dist`保留。需要回退时成套替换Vue源码/dist及其index引用资源；无需回滚数据库，不用旧JSON覆盖已新增订单。日常37业务键、28单/12业务员/2反馈保持。本轮未重跑Nginx资金专项或Linux/systemd/TLS现场；源非零财务等价仍未证明。
