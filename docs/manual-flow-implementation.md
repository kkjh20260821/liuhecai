# 网页下注路径、组合清单和香港休市提醒

当前232835包包含本页模块与[投注来源弹窗对齐](data-center-source-dialog-implementation.md)，此前包及其验收结果保留。

2026-11-28。普通网页的特码、平码、平特肖/尾填写金额后点击“下注”直接提交；连码、不中、生肖连、尾数连先打开“确认组合下注”。组合确认新增逐组清单、A/B档位、胆拖来源和前100注上限，后端仍完整生成所有有效组合。香港仅在完整排期证明今日休市时提醒，取消保留草稿，继续后本页的手工和快捷入口不再重复提醒；换账号重置。

[编码前契约](manual-flow-contract.md)与[保留源资源证据](evidence/manual-flow-static-20261128.json)记录Rr/Od/Sd、of/cf、Ud/nf/af以及br/Jr的发布代码与CSS哈希。此前64/65页面证据已实测组合确认但没有提交。本轮不访问源站、不创建源单，源纯函数回放不等同于源后端成功保存或非零结算实测。

本地[修改前金额玩法](verification/manual-flow-direct-before-20261128.json)第一次点击POST为0且弹出通用确认，[修改后](verification/manual-flow-direct-after-20261128.json)POST为1且无确认；原[组合确认清单0行](verification/manual-flow-combination-before-20261128.json)改为[四码三中三的4组](verification/manual-flow-combination-after-20261128.json)。没有因为统一弹窗更容易测试而保留与源不符的路径。

`frontend/src/domain/manualFlow.js`根据玩法顺序生成只读组合预览，最多100行，不向API发送展开后的清单；号码补两位，生肖本命和0尾显示B，三中二/二中特显示“ A/B 开奖判定”。`CombinationConfirmDialog.vue`按保留CSS重建五项汇总、列表、返回修改及确认按钮，并处理窄屏滚动、Escape/Tab和焦点返回。普通金额玩法结果未知时保留原请求，显示“重试本次下注”；同归属仍沿原requestId恢复，不把新草稿当旧请求。

`useHongKongIntakeWarning.js`与`HongKongIntakeWarning.vue`供SalesView和QuickEntry共用。完整读取`GET /api/issues?lotteryCode=HONG_KONG&page=…&pageSize=100&includeBetCount=false`，按上海日期判断无今天且同时有过去和未来记录。总量变化、重复/错彩种记录、缺页、错误日期或读取失败不能证明休市，不据此弹出休市提示；最终能否入单仍由后端期次校验决定。归属改变、卸载时取消等待并忽略旧结果；确认休市不是改变期次/解锁关盘。

快捷入口严格依据preview.lotteryCode；双地区bookingIssues存在不等于应提示。保留源preview确实存在lotteryCode为MACAU且bookingIssues含香港的回执，原来“任何香港内容都确认”的本地测试已改为验证该源形状。当前新增测试同时覆盖香港单提示取消/继续、混合MACAU预览不提示及账号变化取消，不删去取消保护。

[源纯函数对照](verification/manual-flow-source-20261128.json)21/21：11组普通/胆拖/不中/生肖尾数及100行截断，10组完整/开奖日/单侧/重复/缺页/错市场/坏日期/离线排期。仅把已保留纯函数片段放入VM，不加载原模块、不联网。新增单元9/9，完整单元197/197；新增网页10/10，原归属回归9/9及工作台13/13通过。原1579×901空工作台布局回归保持通过。

快捷整组初次27通过/1失败，失败是共享地区标题用例仍等待旧“确认香港录单”弹窗。保留发布代码及源preview证明该输入主彩种为MACAU，已改为验证直接入队和港澳各一笔、30元及原文追踪；相关两项定向复跑2/2通过，28个唯一用例在两轮覆盖，本轮没有声称单次整组28/28。新增休市专项另证明取消不入队、草稿保留、接受共用和账号变化取消。

真实隔离网页用10码三中三、每注2.50验证：确认显示120注/300.00元、列表仅100行，提交后Webman实际保存120个子项，回读仍300.00元。四种直接金额玩法也均回读RECORDED。首轮完整网页9通过/1测试失败是断言不存在的order.betCount；改用实际order.items及子项GET核验后10/10，没有为该错误改产品。首轮单元第100组期望也经独立itertools核对修正为04/09/10；源回放随后全部一致。

[桌面组合图](verification/local-manual-combination-desktop-20261128.png)、[390px组合图](verification/local-manual-combination-mobile-20261128.png)及[休市提示图](verification/local-hong-kong-warning-20261128.png)已人工检查。它们为本地合成排期/真实隔离录单的截图，不冒充源站现场非空图。源截图级全站视觉等价仍未完成。

在`D:\liuhecai\frontend`顺序复验，浏览器专项独占5174/8789：

```powershell
npx playwright test --config=playwright.manual-flow.config.js --reporter=line
npx playwright test --config=playwright.manual-context.config.js --reporter=line
npm run test:workbench -- --reporter=line
npm run test:quick -- --reporter=line
npm test
npm run build
```

在`D:\liuhecai`：

```powershell
node tools/verification/verify-manual-flow-source.mjs
python tools/verification/verify-manual-flow-preview.py
python tools/research/audit_inventory.py
```

不要用baseline环境变量覆盖修改前记录。本轮只改Vue网页及测试/文档，无PHP、规则、赔率或DDL变化；仍001–025/84表、引擎v16。日常预览5180已读取新模块，37业务键摘要不变，仍28单/12业务员/2反馈。部署发布完整新dist；旧dist保存在`backend/runtime/deployment-backups/manual-flow-20261128/dist`，回退不覆盖业务状态。各项结果与日志见[验证汇总](verification/manual-flow-summary-20261128.json)。

最新[源码运行包](../releases/dafuhao-web-20261127-230728.zip)含922文件、PHP vendor、Vue/webman完整源码、预构建dist及25份迁移，3,746,536字节，SHA256为`012245b70b946b19c2dfae18d542412c4ec164545b06eb05ccb31cc7e8f21a4e`。[构建报告](../releases/dafuhao-web-20261127-230728.build.json)和[验包报告](../releases/dafuhao-web-20261127-230728.validation.json)按包保留，旧223531包不覆盖。包内RUNBOOK.md为运行步骤，BETTING.md为下注结算操作，MODULES.md为模块入口。源非零账本/后台成功写回及Linux/systemd/TLS现场验收仍未证明，结算继续明确标识为本地参考模型。

全新解压16项验包通过：npm ci、197单元、219模块构建、88个dist文件逐字节一致、真实webman的30元落单/同ID重试/持久回读。最新dist的真实Nginx28项也通过，进程停止且端口释放。[新旧包应用源码比较](verification/manual-flow-release-diff-20261128.json)766个共同文件中仅SalesView.vue/QuickEntry.vue变化，新增4个前端模块，完整backend树保持逐字节相同。此UI变更没有重跑此前44项代理结算财务专项。
