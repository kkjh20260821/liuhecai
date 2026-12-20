# 数据中心功能契约与当前实现

更新：2026-11-28。范围为业务首页 `/` 的数据中心，包括八类明细、业务员筛选、汇总、投注来源、选号、风险与补货入口。本文件区分源站现场观察、已发布客户端静态行为和本地实现；完整证据定位见 [证据索引](./evidence/dashboard-evidence-index.md)。

当前交付为真实订单驱动的**已录原始金额聚合、来源追溯及本地已保存结算回读**。尚不能宣称占成、预计输赢、补货账本、结算或全页视觉已经与源站等价。源站本次当前期为空账，没有提交投注或补货。

2026-11-28增量：新增settlement DTO，逐注验证版本/策略/配置摘要、身份、保存金额和守恒后显示本地实际净额；PENDING/INCOMPLETE金额为null，已结算空范围才为零，撤销使来源版本失效。源playerWinlose/hedgeWinlose/winlose保持未知。详细状态、API、代码和复现见[数据中心结算交付](data-center-settlement-implementation.md)。

## 页面结构与八类覆盖

页面上方是共享彩种/期号和数据日期、业务员筛选、金额/次数模式、自动刷新。主区域显示当前玩法，侧边汇总看板可切换八类。特码额外包含赔率、最大亏损、吃平均数、吃个数、批量补货、吃号记录、风险提示和生肖金额分布。来源列表、选号、补货确认及历史补货详情是弹窗，不是独立路由。

2026-11-27视觉复核：源站宽屏存档的生肖金额分布为12列；本地 `dashboard.css` 在 `min-width:1251px` 使用12列，手机断点继续使用3列。`test:dashboard` 10/10 已加入 1265/1564px 列数断言；本地截图 `docs/verification/local-dashboard-source-desktop-1265-2026-11-26.png` 已更新。该修正只涉及布局，不改变金额、风险或结算语义。

| 分类 | 聚合代码 | 源站布局与观测 | 本地布局与数据 |
|---|---|---|---|
| 特码 | `TEMA` | 49 号码；13/13/13/10 四列；现场零值 | 49 号码与生肖分布，读取已录子项 |
| 平码 | `PINGMA` | `NUMBER`，现场 49 零行 | 完整 49 行 |
| 平特尾 | `PINGTEWEI` | `SELECTION`，现场 `0尾` 至 `9尾` 共 10 行 | 完整 10 行，含零尾 |
| 平特肖 | `PINGTEXIAO` | `SELECTION`，现场 12 生肖行 | 完整 12 行，按期号年份映射 |
| 连码 | `LIANMA` | `COMBINATION`，现场空数组 | 按具体子玩法与规范化组合分组 |
| 不中 | `BUZHONG` | 分类和组合布局由静态客户端确认；本次未单独抓取该分类 HTTP | 按具体子玩法与组合分组 |
| 生肖连 | `XIAOLIAN` | 同上 | 按具体子玩法与规范化生肖组合分组 |
| 尾数连 | `WEILIAN` | 同上 | 按具体子玩法与规范化尾数组合分组 |

本地单项来源查询使用具体玩法代码 `TE_MA`、`PING_MA`、`PING_TE_WEI`、`PING_TE_XIAO`，组合行使用其 `playCode`。这些代码与上述八个聚合代码不是同一层级。

## 源站已确认的运行行为

`dashboard-runtime-20261124.json` 保存九次只读 HTTP 200 响应。观察时澳门当前期为 `2026328`，上一开奖期为 `2026327`；展示窗口为 `displayAt=2026-11-24T13:01:25.3092847Z`、`endsAt=2026-11-25T17:30:00+08:00`。这些是历史证据，不能直接用于后续当前期请求。

特码返回 49 个零金额、零次数的完整号码行；汇总八类的 `grossAmount/replenishmentAmount/netAmount` 为零，`playerWinlose/hedgeWinlose/winlose` 为 `null`；补货记录为空。平码、尾、肖详情分别有 49/10/12 个零值行，连码为 `COMBINATION` 空行数组。空账响应不能证明非零状态下的金融公式、来源记录顺序、写入校验或结算结果。

2026-11-26 对当前源站数据中心再次只读观察：澳门当前期、特码 49 行金额/输赢/补货全零；“计算并刷新”可用，而“批量补货”“吃平均数”“吃个数”均禁用，近期补货记录和风险行均为空。只切换到特码视图并回到原页面，没有打开提交流程或执行任何业务写。证据摘要见[空数据补货控件状态](./evidence/dashboard-replenishment-empty-state-2026-11-26.json)。这只证明源站在当前零值/无权限数据状态下的控件可用性；不补足非零订单、权限变化、HTTP POST、幂等和落账的证据缺口。

视觉与完整无障碍树 `74`–`78` 确认了桌面结构、赔率输入 `47`、自动刷新 `30/45/60/90` 秒、号码弹窗、平码/尾/连码布局。`75` 记录保留金额 `100`，选择 `01、02、49`，焦点落在“生成补货方案”；没有源站补货提交证据。`77` 只有截图，没有 TXT。

## 源站接口与本地接口差异

2026-11-26 已接入 `GET /api/data-center/display-window` 的本地只读兼容层，并在首页显示倒计时。未知窗口状态截图见[本地“时段未知”展示](./verification/local-dashboard-window-countdown-2026-11-26.png)，有效目录窗口接入截图见[期次目录集成](./verification/local-dashboard-window-api-e2e-2026-11-26.png)。桌面/手机刷新栏显示“距开奖：HH:MM:SS”。倒计时仅在 `available=true`、`lotteryCode/issueNumber` 与当前范围完全相符、时间格式有效且结束晚于开始时出现；否则显示“时段未知”。展示窗口遥测查询失败不会阻塞已录数据加载，延迟旧期响应会因本地请求代次失效被丢弃。预览仍保持期次目录未提供已验证窗口的未知状态；没有把 `drawAt` 或客户端时钟当作结束时间。

源站读接口共用当前期、展示时间和业务员范围。源站 `salespersonId === undefined` 表示全部，发送 `allSalespeople=true`；`null` 表示管理员，发送 `allSalespeople=false` 且不发人员 ID；数字 ID 表示指定业务员。源站香港代码为 `HONG_KONG`，本地规范代码为 `HONGKONG`。

| 源站接口 | 证据与主要字段 | 当前本地对应 |
|---|---|---|
| `GET /api/current-issue` | 现场：彩种、当前期、上一开奖信息 | 使用共享期号状态，数据中心仅接受当前期 |
| `GET /api/data-center/display-window` | 现场：`displayAt/endsAt` | 已新增只读兼容出口，并在数据中心刷新栏显示倒计时；页面仅接受 `available=true`、彩种/期号匹配、开始/结束时间可解析且结束晚于开始的响应。当前本地目录没有已核实窗口，因此接口返回 `available=false`、两个时间为 `null`，不从 `drawAt` 或墙上时钟推导 |

发布资源的 `HomeView` 还会请求 `GET /api/data-center/summary` 并带 `allSalespeople=true|false`。本地保留旧的聚合对象（省略该参数的调用），并在存在该参数时投影八行 `{code,name,grossAmount,replenishmentAmount,netAmount,playerWinlose,hedgeWinlose,winlose}`；`false` 且未给业务员时按管理员补货范围处理，非法范围明确返回 422。金额只来自本地已录订单，源形状八行输赢字段仍为 `null`；本地聚合对象的新增settlement使用经验证的持久回执，不替这些源字段赋值。

已补齐发布资源的只读数据中心路径：`GET /api/data-center/play-details` 复用当前账号/期次/业务员过滤，返回本地 `snapshot` 的玩法行；`GET /api/data-center/tema-numbers` 返回 49 个号码行；`GET /api/data-center/tema-bet-records` 将号码与分页参数映射到共用来源服务，回执分页与 `/play-bet-records` 一致。`remainingPayout`、预测盈亏保持 `null`；实际profitLoss仅在已保存本地参考回执校验通过后返回收单方净额，并附settlement口径，不使用空态的源站零值伪造结算。
| `GET /api/data-center/tema-numbers` | 现场：号码、生肖、金额、次数、平均赔率、补货、剩余赔付、预计输赢等 | 已接通专用只读投影；本地未知 `remainingPayout` 保持 `null` |
| `GET /api/data-center/summary` | 现场：八类占成后/补货/净额和三类实际输赢 | 发布形状的 `allSalespeople` 查询已投影八行；输赢字段仍未知，旧省略参数聚合对象继续兼容 |
| `GET /api/data-center/play-details` | 现场部分分类；静态确认 `code/name/layout/rows` | 已接通专用只读投影，复用 `snapshot` 的账号/期次过滤 |
| `GET /api/data-center/tema-bet-records` | 静态：号码、page、固定 pageSize 10 | 使用本地通用 `play-bet-records`，`playCode=TE_MA`、`selection=1` 等 |
| `GET /api/data-center/play-bet-records` | 静态：具体玩法、selection、分页、范围、displayAt | 本地同路径，但增加 `viewRevision` 与 `totalAmount`；当前页面将已验证窗口作为独立只读信号，源项读取仍无 displayAt 语义 |
| `GET /api/bets/tema/context` | 静态：只在赔率输入为空时初始化赔率 | snapshot 提供本地管理员配置 `replenishmentOdds` |
| `GET /api/data-center/tema-replenishment-records` | 源站现场为空数组；静态列出操作记录字段 | Webman HTTP 现在按源站返回裸记录数组；服务层仍保留本地 `total/settlementStatus` 包装供内部读模型使用。记录明确为本地操作日志，不表述为源站钱包/结算账本；源站空数组仍不足以证明非空字段语义 |
| `POST /api/data-center/tema-replenishment` | 仅静态 payload，未实测源站写入、服务端校验或最终结果 | 本地只允许经服务端重算验证的 `AVERAGE`/`NUMBERS`，写入隔离操作日志；requestId幂等/冲突保护；不创建投注、钱包流水、支付或结算 |

源站补货记录包装函数没有添加业务员范围参数；本次只读采样 URL 含 `allSalespeople=true`。该额外查询不能用于推断服务器存在人员筛选语义。

本地快照/来源接口通过账号专属 `businessStore` 和 `OrderLedger::visible` 读取可见订单。snapshot 返回 `lotteryCode/issueNumber/businessDate/issueStatus/salespersonId/viewRevision`、当前分类 `code/name/layout/rows`、八类 `groups`、`replenishmentOdds`，并显式标注 `amountBasis=RECORDED`、`calculationBasis=LOCAL_RECORDED_ESTIMATE`、`riskAvailable=false`；有目录/权限/本地记录存储时才启用平均/指定号码日志提交，MySQL缺少022迁移时会关闭写入口。来源响应增加 `items/total/page/pageSize/hasMore/totalAmount/playCode/playName/selection`。补货历史/明细结构见[模块说明](./data-center-replenishment-implementation.md)和[数据库设计](./database-design.md)。

## 金额、来源和排序

源站特码显示 `max(0, amount - replenishmentAmount)`，按此净持货金额降序，号码升序兜底；次数模式按 `betCount` 降序、号码升序。原始 `amount>0` 时允许打开来源，即使扣除补货后显示为零。赔率取 `averageOdds` 并保留两位；无金额显示短横线。生肖分布使用相同净持货值。常规用户特码“输赢”使用 `projectedProfitLoss`；后台嵌入视图存在使用 `profitLoss` 的分支。

源站其他 NUMBER/SELECTION 行按金额或次数降序，再按号码和中文 selection 排序；COMBINATION 不随该开关改变主排序，而按 `profitLoss` 升序、中文 selection 排序。组合按 `groupName` 分组，每组先展示 50 行，每次增加 50 行，组总额包含该组全部已加载行。

本地每个可见订单子项以整数分累计，排除其他账号、已删除、旧期及其他彩种。`betCount/itemCount` 表示子项数；`averageOdds` 是以子项金额为权重的历史赔率平均，保留四位，任一相关赔率未知则为 `null`。前端表格显示两位。尾数与生肖组合通过 `PlayRules::selection` 规范化后汇总和溯源，不依赖输入顺序或尾字写法。

本地金额列和生肖分布均显示已录原始金额，按该值降序；没有用其冒充源站净持货。组合组总额亦为已录金额。未知输赢排序置后，同值以中文 selection（numeric 比较）兜底；已保存且完整的本地回执可提供实际收单方净额，尚不等价于源站非零风险排序。四列及每组 50 行加载结构已实现。

来源弹窗列为期数/时间、账号、期数、下注内容@赔率、下注金额、占成金额、退水、类型，类型“下注”带原文 tooltip。本地记录保留历史赔率、历史退水和已保存的 `shareRate`，`shareAmount` 仍为 `null`。原站静态格式只显示 `HH:mm:ss`，本地当前显示完整 `createdAt`。

源站静态来源分页固定 10 条，使用 `items/page/total/hasMore`；没有非空运行证据证明其服务端排序。本地支持 pageSize `10/20/50`，页面固定 10；按 `createdAt` 降序、`itemId` 降序稳定排序，`totalAmount` 是全部筛选结果之和，不是当前页之和。来源选择与列表快照绑定，分页不能跨快照继续。

## 未知字段边界

| 字段/能力 | 源站可证明的内容 | 本地处理 |
|---|---|---|
| `amount` | 源站服务器返回；普通汇总标签涉及占成后口径，但零值不足以证明公式 | 行金额为已录原始金额，显式标注 `RECORDED` |
| `grossAmount` | 源站常规看板标签“占成后”，后台嵌入可用“原始业务金额” | 保持 `null`，新增 `recordedAmount` 表达已知原始金额 |
| `shareAmount` | 来源行服务器字段 | `null`；不能直接用 amount × shareRate 冒充已验证规则 |
| `replenishmentAmount/netAmount` | 源站字段，客户端可见减法关系；源零值不能证明账本口径 | 本地号码/汇总可显示自行记录的操作金额；它不等于源站补货账本；未核实的 `netAmount` 继续为 `null` |
| `profitLoss/projectedProfitLoss/remainingPayout` | 服务端提供，客户端不能反推出完整金融口径 | profitLoss仅在本地持久回执核验后显示收单方实际净额；预测和remainingPayout仍null |
| `playerWinlose/hedgeWinlose/winlose/won` | 源站当前汇总结算为null；详情零态有won:false | 前三项仍null；won仅在完整本地回执存在时显示实际命中，待结算/空行仍null |

源站所有实际输赢为 null 时，若有业务或补货额显示“未开奖”，否则“暂无数据”；null 不等于已知的零。本地看板结合回执与期次显示“未结算 / 已关盘 / 结算待核对 / 已结算”；汇总卡明确显示本地已保存参考结算，尚未证明与源站非零分支等价。

## 静态补货算法、记录与权限

已审计客户端纯函数与本地算法模块对应如下。源文件字节散列及 UTF-16 偏移见证据索引；本地只复现建议计算，不据此声明服务端记账已实现。

| 能力 | 可重放规则 |
|---|---|
| 号码解析 | 抽取数字 token，限定 01–49，去重并升序；与已有选择取并集 |
| 吃平均数 | `B[i] = max(0, round(max(0, amount[i] - replenishmentAmount[i]) - target))`，target 为正数、赔率大于 1 |
| 吃个数 | 相同公式仅作用于选中号码，其他号码建议额为零 |
| 最大亏损 | 后端已知预计输赢 `P[i]`、赔率 `O>1`、最大亏损 `L>0`；从 `S=0` 迭代 `B[i]=max(0, ceil((S-L-P[i]-1e-8)/O))`，`Snew=sum(B)`，相等收敛；检查不可能条件、安全整数及 10000 次上限 |
| 风险列表 | 只取预计输赢为负的号码，最差在前，最多 20 个；最大亏损输入不是列表阈值 |
| 方案复制 | 每行“澳门或香港 + TAB + 两位号码 + TAB + 不分组、最多两位金额”；小数金额后才加“元”，LF 换行 |

本地 `parseNumbers/netHolding/planAverage/planMaxLoss/formatPlan` 对缺失/null/非有限值明确拒绝，最大亏损还要求完整且唯一的 49 个号码。输出 `{items,total,odds,mode,value}`，items 号码升序、建议额为整数。测试仅在受限 VM 中调用审计过的四个源纯函数 `je/Me/Ne/Fe` 作差分；没有执行整个源站模块。

源站静态 POST 为 `{requestId,salespersonId:null,lotteryCode,issueNumber,odds,replenishmentMode,replenishmentValue,items:[{number,amount}]}`。即使读视图选择业务员，写 payload 仍为管理员范围。每次源站提交调用生成新 requestId；未见 expectedRevision，不能据此认定源服务网络重试安全。源客户端的复制先后及成功提示只来自静态分支。

本地确认 UI 在 POST 前展示本地试算金额/总额，并以同一不可变 request body 与 requestId安全重试；服务端检查当前市场/期次、未结算、权限、业务员范围、viewRevision 和号码金额重算。只支持平均及指定号码模式；最大亏损对未验证 P/L 返回 `RISK_DATA_UNAVAILABLE`。成功仅记录 `LOCAL_OPERATION_LOG`，`affectsWallet=false`、`settlementStatus=UNVERIFIED`；不代表源端真实补货成功、服务端会计入账或最终赔率结算。

补货记录静态字段包含账号、时间、操作类型/值、赔率、号码数、总额、`numbers` 逗号列表和 `numberAmounts` 的 `number:amount` 对。类型映射为吃平均数、吃个数、最大亏损补货、历史补货，未知类型为批量补货；详情的金额 × 赔率只是理论返还展示，不是实际结算证据。

源站补货入口要求 ready、展示窗口未过期、期号未结算、非后台嵌入/汇总模式及 `ADMIN_REPLENISHMENT` 权限；次数模式涉及 `FREQUENCY_RANK`，业务员筛选涉及 `SALESPERSON_VIEW`。自动刷新 30/45/60/90 秒，在计算、选号、确认、提交时暂停，范围改变会关闭弹窗并使旧响应失效。本地尚未逐项复刻该权限矩阵和展示窗口失效语义。

## 本地刷新与错误处理

本地只读当前期，旧期返回 `ISSUE_CHANGED`（409）；未知业务员返回 `SALESPERSON_NOT_FOUND`（404）；非法彩种、分类、范围、selection 和分页拒绝。接受 `HONG_KONG` 并归一到 `HONGKONG`。空人员 ID 表示全部，`allSalespeople=false/0` 且无人员 ID 表示管理员。

`viewRevision` 对彩种、当前期信息、人员范围与完整可见订单内容计算 SHA-256；同数量金额修改也会变更 revision。来源请求携带它，变化时返回 `DATA_CENTER_CHANGED`（409）。页面提供“关闭并刷新”，普通读取失败提供重试。切换玩法/人员/彩种/当前期关闭弹窗，并通过请求 generation 丢弃旧响应。

本地自动刷新在加载、选号、来源弹窗、方案确认/提交及文档隐藏时暂停。来源与选号/试算弹窗支持 Escape、滚动容器及键盘可达性，专项浏览器流程已通过。TEMA本地可基于已录原始金额生成显式标记的建议方案；超时/冲突不会静默重算或生成新请求ID，用户刷新后需重新计算。按钮只在本地存储可用、权益允许、当前期状态/窗口有效并存在特码金额时启用。`amountBasis=RECORDED` 不允许将试算值解释成占成后风险，最大亏损仍不可用。

## 实现文件与验证

| 文件 | 职责 |
|---|---|
| [DataCenterService.php](/D:/liuhecai/backend/app/support/DataCenterService.php) | 账号/当前期范围、八类子项聚合、历史赔率、来源分页与 revision |
| [TemaReplenishmentService.php](/D:/liuhecai/backend/app/support/TemaReplenishmentService.php) | 权益/期次/版本检查、本地模式重算、幂等与只读操作列表 |
| [NormalizedBusinessRepository.php](/D:/liuhecai/backend/app/support/NormalizedBusinessRepository.php) / migration022 | SQL父子记录和幂等回执同事务投影 |
| [ApiController.php](/D:/liuhecai/backend/app/controller/ApiController.php) | 快照/来源/操作历史读取、本地补货提交API |
| [DashboardView.vue](/D:/liuhecai/frontend/src/views/DashboardView.vue) | 首页筛选、刷新、八类布局、选号/本地试算确认/记录显示 |
| [DataCenterTable.vue](/D:/liuhecai/frontend/src/components/DataCenterTable.vue) | 明细表格及来源触发 |
| [DataCenterSources.vue](/D:/liuhecai/frontend/src/components/DataCenterSources.vue) | 来源弹窗、分页、冲突重试 |
| [replenishment.js](/D:/liuhecai/frontend/src/domain/replenishment.js) | 已审计纯算法与严格参数检查 |
| [dashboard.css](/D:/liuhecai/frontend/src/dashboard.css) | 数据中心桌面/移动布局 |

常规安装、webman 启动、数据库及前端构建见 [部署文档](/D:/liuhecai/docs/deployment.md)。模块验证命令：

```powershell
Set-Location D:\liuhecai\backend
php scripts/data-center-smoke.php
php -l app/support/DataCenterService.php
Set-Location D:\liuhecai\frontend
node --test tests/replenishment.test.js
npm run test:dashboard
npm run test:orders
npm test
npm run build
```

浏览器测试使用 `playwright.dashboard.config.js`，独立后端 `8789`、前端 `5174`，`reuseExistingServer=false`。不要与占用同端口的其他浏览器套件并行运行。测试通过 `browser-server.php dashboard` 建立独立本地样本，不访问源站。

已记录结果：服务 **35/35** 断言、算法 **8/8** 用例通过，原始日志分别为 [data-center-service.txt](/D:/liuhecai/docs/verification/data-center-service.txt) 和 [replenishment-algorithms.txt](/D:/liuhecai/docs/verification/replenishment-algorithms.txt)。本轮数据中心 Playwright **6/6**（最终复查29.0秒）、订单浏览器回归 **4/4**（26.8 秒）、前端单元 **24/24**、生产构建（95 模块）和 5 个新改 PHP 文件语法检查均通过；这些执行结果见 [阶段验收记录](/D:/liuhecai/docs/verification/data-center-validation.md)；最后统一号码格式并补全组合长截图后，另保存 [浏览器原始日志](/D:/liuhecai/docs/verification/data-center-browser.txt) 和 [构建原始日志](/D:/liuhecai/docs/verification/data-center-build.txt)。订单回归、单元与lint为执行汇总。没有新增 MySQL 专项验证。

六张本地验收截图位于 `docs/verification/`：`local-dashboard-desktop.png`、`local-dashboard-mobile.png`、`local-dashboard-sources-desktop.png`、`local-dashboard-sources-mobile.png`、`local-dashboard-picker-mobile.png`、`local-dashboard-combinations.png`。截图与专项通过不等于全页逐像素一致或源站非零金融结果等价。

常规预览为 [http://127.0.0.1:5178](http://127.0.0.1:5178)，后端 `8894` 已重启并 HTTP 回读八类和来源金额一致性；证据为 [data-center-preview.json](/D:/liuhecai/docs/verification/data-center-preview.json)。保留已有 28 订单、12 业务员、2 反馈、0 附件；重启前备份为 `backend/runtime/preview-before-data-center-20261124-212232.json`（私有状态备份）。本地当前期为 **2026327**，源站本次观察当前期为 **2026328**，不将这两个数据集当作同一期对账。

服务样本覆盖八类、特码同号 13 子项的 10+3 分页、历史赔率加权 48、0.10+0.20 整数分精度、零尾、组合规范化、连码 56 行分组和 60 元总额、人员/彩种/旧期/删除/外账号隔离，以及同数量修改触发 409。该脚本写独立 `verification-data-center-<随机值>.json` 样本，不替换常规预览账本。

仍需后续证据：非零占成与盈亏账、补货成功及幂等回读、真实补货记录、开奖号/结算关联、源站非空来源排序和权限差异。取得这些证据后才能补齐财务公式和写入流程；纯算法通过不能代替这部分验收。
