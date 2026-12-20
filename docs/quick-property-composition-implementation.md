# 快捷下注属性组、交集与分摊交付

2026-11-28。按[编码前契约](quick-property-composition-contract.md)接通已观察的特码属性组合。已取得26条源站只读trace响应；21条有确定非零执行结果的样例逐项对照金额、注数、命令、选号结构、展开顺序和原文范围，其余5条用于拒绝/待核边界。没有向源站提交任务、订单或配置。

## 如何填写

| 原文 | 结果 |
|---|---|
| `特码红波各10` | 单个属性按每个展开号码计价，17注170元 |
| `特码红波蓝波各10` | 两个属性组各共10元，33注总20元 |
| `特码红波蓝波各数10` | 每个号码10元，33注总330元 |
| `特码红波蓝波包10` | 全部33条明细共10元 |
| `特码1头2头各10` | 每个头组共10元，20注20元 |
| `特码1尾2尾各10` | 每个尾组共10元，10注20元 |
| `特码鼠牛各10` | 每个生肖组共10元；号码来自已发布年度快照 |
| `特码红波大各10` | 红波与大号码交集，7注70元 |
| `特码红波大单各10` | 红波与大单交集，29/35/45三注30元 |
| `特码红波蓝波大各10` | 依次取红波、蓝波与大集合交集，共16注160元 |
| `特码大红波各10` | 依序两组各共10元，总20元；7个重叠号码重复保留 |
| `特码红波1尾各10` | 并列展开，每号码10元，重叠01也保留；22注220元 |

顺序决定语义，不能把“大红波”自动交换成“红波大”。单个属性的“各”与多个同类属性组的“各”也不相同。“各数/每个号码”明确按号码计价；属性后使用未绑定组合结构的“每注/每组”不可直接当作号码计价。

每个10元的红波组17条明细分成14条0.59、3条0.58；蓝波组16条分成8条0.63、8条0.62。整池包10则按全部33条顺序分成10条0.31、23条0.30。以上均使用整数分，不能将两种分摊方式混用，也不去重重叠投注。

## 代码与运行方式

`backend/app/support/QuickPropertySelection.php`从已发布numberSets按最长名称读取号码，支持已观察的大小/单双空格写法和波色左组→命名属性右组交集。自定义映射仍来自快照，不按标签自行推算。停用“大单”后不能退回拆成“大”加“单”；停用较短“大”又不会误封仍独立启用的“大单”。

`QuickParser.php`用同一选择结构生成实际逐注、原配置快照和分摊；`QuickTraceService.php`展示相同选号、EACH_NUMBER_SET/EACH_TAIL/EACH_ZODIAC/EACH_NUMBER/PACKAGE_TOTAL、嵌套left/right、交集每个号码的来源及规范命令。`frontend/src/components/QuickTraceDialog.vue`新增“每个属性组”说明，保持原文与明细可核对：[390px截图](verification/local-property-pools-mobile-20261128.png)。

当前解析身份 `literal-mapped-runtime-20261128-v12`，preview/trace分别v15。旧预览、排队任务及统计解析缓存需重新核对，不能自动获得新语义。无新增DDL，迁移001–025仍为84表；历史订单及结算回执不重算。属性展开在分配逐注明细前检查原有5000注上限。

```powershell
Set-Location D:\liuhecai
php backend/scripts/quick-property-composition-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite property-composition
Set-Location frontend
npm run test:quick -- --reporter=line
npm test
npm run build
```

MySQL验证使用独立33307端口和新建validation库，验证后自行停机。浏览器专项独占5174/8789，须顺序执行；所有录单/修改写入均为隔离fixture。

## 已观察验证

服务169项通过：源站确定样例、规范命令金额重放、递归选号与UTF-16来源、重复明细、实际队列/原单修改/幂等、配置停用及旧任务身份失效。MySQL13项通过：原文及身份、33条关系明细、每组余分、独立连接、第二组写入故障全事务回滚、同请求重试、42条含重复选号、整池余分、交集及禁止0元明细。

连续号码161、金额作用域67、操作附言138、复式143、中文金额170、包总额98、规则运行109、归一30、任务18、trace修改74及订单结算回执57项回归通过；单元178/178、211模块构建通过。完整快捷网页24/24通过，最终代码新增流程2/2复验通过，结果见[机器摘要](verification/property-composition-summary-20261128.json)。这些是分开执行的专项，不是一次全量集成测试。

源证据为 `docs/evidence/quick-property-composition-live-20261128.json`、`quick-property-scopes-live-20261128.json`、`quick-property-composition-boundaries-live-20261128.json`。复采沿用 `tools/research/probe_quick_preview.mjs`及对应研究inputs文件，凭据仅从临时进程环境读取；不覆盖已存证据。

## 部署、回退与限制

本地预览 <http://127.0.0.1:5180>、API <http://127.0.0.1:8896/health> 已更新。升级前排空全部账号快捷/OCR及结算/删除/回归/统计任务，备份状态和SecurityStore或MySQL，再发布后端与完整dist并重启webman，不重新seed。

升级前 `python tools/verification/verify-property-composition-preview.py --capture-baseline`；升级后不带该参数只读验证preview/trace。此次确认20/330/10元三种计价、29/35/45交集及非法输入不可执行；37个业务键摘要与28单/12业务员/2反馈保持。没有提交日常任务、下注、结算或统计。回退恢复配套代码/dist、排空任务后重启并重新预览旧任务，不覆盖日常业务数据。备份路径见[重启报告](verification/property-composition-preview-restart-final-20261128.json)。

仍有明确差异：此前`红波01各10`的局部AMBIGUOUS诊断缺口已由[省略计价词交付](quick-bare-price-implementation.md)接通，整单仍不可保存；`红波蓝波各0.01`源trace可能CONFIRMED但0注，本地明确拒绝，避免产生0元投注。错误词法与所有token DTO并未全部等价。平码多波色、组合直接使用波色及其他未取得证据的复合语法不开放自动入单。其他解析差异继续保留在总目标中；源非零结算和全站等价仍未证明。
