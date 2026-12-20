# 下注工作台长表阅读位置与横向滚动

此页保留222222包的工作台滚动增量；后续223531包包含本模块和[手工下注归属修复](manual-submission-context-implementation.md)。

2026-11-28。特码工作台在缩放、同范围自动刷新后保留首个仍存在的可见行；桌面表格横向溢出时显示辅助滚动条，并与表格双向同步。手机和其他玩法隐藏该条，切账号、期次、玩法或筛选条件不沿用旧阅读位置。统计页继续使用原有表格行为。

[编码前契约](workbench-viewport-contract.md)和[源资源证据](evidence/workbench-viewport-static-20261128.json)来自保留的发布SalesView JS/CSS。JS SHA256为`99a1c2b81f3ef6686f96615ca04c062d9a63510c40a4760f53f4b2b2e05851ca`。本轮未对源站非空长表执行现场验证，也未新增源网络请求。

新增`frontend/src/state/useWorkbenchViewport.js`，由OrderList和SalesView接入，负责可见行锚定、ResizeObserver、滚动位置同步及卸载清理。只改Vue交互；不改PHP、解析器、赔率、订单金额或数据库，仍001–025迁移/84表、解析引擎v16。

在相同50行只读测试数据中，100%→110%缩放的首行纵向位移从[修改前](verification/workbench-viewport-before-20261128.json)433.171875px降至[修改后](verification/workbench-viewport-after-20261128.json)0.171875px。自动刷新新增行、删除原锚点、双向横滚、980px对齐、390px隐藏及切页清理均通过；[桌面截图](verification/local-workbench-viewport-desktop-20261128.png)已人工检查。

在`D:\liuhecai\frontend`顺序运行，浏览器专项使用隔离5174/8789：

```powershell
npx playwright test --config=playwright.workbench-viewport.config.js --reporter=line
npm run test:workbench -- --reporter=line
npm run test:order-table -- --reporter=line
npm test
npm run build
```

结果为新增浏览器3/3、原工作台13/13、共用订单表12/12、单元188/188、构建213模块。原1579×901工作台几何回归保持通过。初次刷新用例因测试在滚动后读取开关，Playwright将开关滚入视口而失败；调整为滚动前开启真实轮询后通过，产品无需为该测试失败改动。

在`D:\liuhecai`可复查当前预览和离线库存：

```powershell
python tools/verification/verify-workbench-viewport-preview.py
python tools/research/audit_inventory.py
```

真实Nginx代理28/28项通过，资产、下注幂等回读、SSE及上传验证均使用隔离状态。此前代理结算44项记录仍在[结算部署说明](nginx-settlement-implementation.md)，本轮没有重跑财务专项。5180开发预览已读取新模块；日常37业务键摘要保持，仍28单/12业务员/2反馈，无日常下注、结算或删除写入。

最新[源码与运行ZIP](../releases/dafuhao-web-20261127-222222.zip)含917文件、PHP vendor、完整Vue/webman源码、预构建dist和25份迁移；大小3,733,274字节，SHA256为`74bc0e98d9368c8331fb87ad140bc8a422659fecb8610fa4f9ca9a1ec817f611`。[全新解压验包](../releases/dafuhao-web-20261127-222222.validation.json)16项通过，包括npm ci、188单元、213模块构建、88个dist文件逐字节一致及实际30元下注幂等回读。包旁保留独立build/validation报告，旧220840包及其验收报告也保留。包内运行步骤见RUNBOOK.md，模块见MODULES.md。

生产发布完整新dist；本轮前端回退备份在`backend/runtime/deployment-backups/workbench-viewport-20261128/dist`，不覆盖业务状态。网页下注→开奖七球→结算→回读→撤销已在本地模型验证；源非零账本、管理员成功写回以及全站视觉等价仍未证明。Linux/systemd/TLS没有现场验收。本轮证据汇总见[JSON](verification/workbench-viewport-summary-20261128.json)，整体使用见[网页交付](web-delivery.md)及[下注结算流程](betting-settlement-workflow.md)。
