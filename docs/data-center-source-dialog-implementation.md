# 数据中心投注来源弹窗对齐

2026-11-28。数据中心金额来源弹窗已改为紧凑八列表格：源标题包含玩法/选择/期数，第一列显示“期数＋时分秒”，赔率使用蓝色两位小数，金额使用千分位，分页位于表格下方滚动区。去掉本地额外的汇总条、实现说明和底部关闭按钮；未知占成仍为“—”，历史订单、金额、结算和补货记录不改。

[编码前契约](data-center-source-dialog-contract.md)及[静态证据](evidence/data-center-source-dialog-static-20261128.json)来自保留的HomeView-DzT5Jejt.js（SHA256 `6263367f3f77a9df6b7cae5402fdeec776061871fcdf6fec8cc09df2da4a1e19`）与index-DcC56Mes.css。证据保存模板、X/Z/Mi纯格式函数、35条相关CSS和5条遮罩层叠规则。本轮没有源站网络请求或写入，没有源站非空来源现场截图。

在同一隔离本地10条来源数据下，桌面宽度由1080px改为800px、头栏107.78px改为55px、首行52.89px改为51px；完整日期改为10:00:00。[修改前1440](verification/data-sources-1440-before-20261128.json)和[修改后1440](verification/data-sources-1440-after-20261128.json)保留实际DOM测量，390px亦有[修改前](verification/data-sources-390-before-20261128.json)和[修改后](verification/data-sources-390-after-20261128.json)。

对照页使用保留的完整发布CSS、来源模板结构和相同的本地合成DTO生成静态HTML，不加载执行源站HomeView。1440×1000、390×844各32个盒模型/列宽值与本地差值均为0，遮罩颜色、模糊和padding也一致；1440×560矮屏确认最终CSS层叠位置一致。这是静态模板重放验证，不能称源站非空运行或全页逐像素等价。初期手机差异来自旧flex容器遗留的justify-content、最小宽度以及误用被后续规则覆盖的矮屏设置，已依据最终级联修正。

生产源码仅改`frontend/src/components/DataCenterSources.vue`。组件内采用隔离样式，避免修改数据中心其他弹窗；GET读取增加15秒超时、关闭/换账号/卸载取消与请求代次隔离。标题、10条分页和冲突刷新仍绑定原query/viewRevision，关闭后焦点回原金额入口。未知占成、赔率和退水均保留—，没有把源Number(null)隐式零值应用到本地未知账务。有效值格式按源X/Z/Mi对照；异常日期亦不抛出渲染错误。

新增网页6/6：两视口64项几何及遮罩样式、矮屏最终层叠、金额/退水/原文tooltip、10+3分页和手机横滚/键盘、超时与切选项/账号迟到读取。原数据中心11/11继续通过，包含八类汇总、历史赔率、来源修订冲突、选号和本地补货记录。旧测试对额外汇总/关闭按钮的断言改成实际分页及金额单元格核验，仍保留删除后409、刷新后正确金额等业务断言。

[格式对照](verification/data-sources-display-20261128.json)15/15：金额千分位/负数/小数、退水舍入及午夜/UTC/无时区时间，另4个未知/异常值保护。脚本只在VM执行保留纯函数与本地格式表达式，TZ为Asia/Shanghai，不加载源模块或联网。完整单元197/197、构建220模块通过；只改网页，没有重复运行MySQL或财务专项。

[桌面截图](verification/local-data-sources-1440-after-20261128.png)及[手机截图](verification/local-data-sources-390-after-20261128.png)已人工检查。长表底部分页按源布局需在内容区滚动到达；手机表格横滚不会扩大页面宽度。截图里的历史来源来自隔离fixture，不是日常或源站数据。

在`D:\liuhecai\frontend`顺序验证，浏览器专项独占5174/8789：

```powershell
npx playwright test --config=playwright.data-sources.config.js --reporter=line
npm run test:dashboard -- --reporter=line
npm test
npm run build
```

在`D:\liuhecai`只读检查：

```powershell
node tools/verification/verify-data-sources-display.mjs
python tools/verification/verify-data-sources-preview.py
python tools/research/audit_inventory.py
```

不要设置`DFH_SOURCE_DIALOG_BASELINE`覆盖修改前证据。5180已服务新模块，日常37个业务键摘要保持，仍28单/12业务员/2反馈。无PHP、DDL、解析器、赔率或结算改动，仍001–025/84表、v16。部署完整dist；回退备份在`backend/runtime/deployment-backups/data-sources-20261128/dist`，不覆盖业务状态。

最新[源码运行ZIP](../releases/dafuhao-web-20261127-232835.zip)含922文件、完整Vue/webman源码、PHP vendor、预构建dist和25份迁移，3,749,179字节；SHA256 `14657781c4273fb8d83dd10e0785dd2b696dae3706f7c821a3bf507b45b2fad2`。全新解压[16项验包](../releases/dafuhao-web-20261127-232835.validation.json)通过：npm ci、197单元、220模块构建、88个预构建文件逐字节一致及30元实际录单/幂等/持久回读，隔离webman已停止。[包构建记录](../releases/dafuhao-web-20261127-232835.build.json)与[新旧源码比较](verification/data-sources-release-diff-20261128.json)按包保留；770个共同应用/后端文件中仅本组件不同，整个backend树保持逐字节相同。旧230728包保留。

证据和结果汇总见[JSON](verification/data-sources-summary-20261128.json)，包内RUNBOOK.md为部署运行步骤。源非零占成/风险、补货账本、管理员成功写回与全站等价仍未证明；当前结算是显式本地参考模型。Linux/systemd/TLS尚无现场验收，本轮亦未重跑上版真实Nginx28项或代理结算44项。
