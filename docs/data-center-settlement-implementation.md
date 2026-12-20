# 数据中心：已保存结算回读交付

2026-11-28。数据中心已接通本地整期结算保存的逐注回执：号码/组合行显示收单方净额，汇总卡分别显示玩家净额、收单方净额和占成后净额。撤销后恢复未知状态。实现依据[编码前契约](data-center-settlement-contract.md)，不调用计算器重新定价，也不产生订单、账本或任务写入。

源站发布资源有实际输赢展示，但现有身份只取得空账/全零读取，无法证明非零资金口径。本模块标记 `basis=LOCAL_PERSISTED_REFERENCE_RECEIPTS`、`sourceFormulaProven=false`。源字段 `playerWinlose/hedgeWinlose/winlose` 和未经证明的占成金额继续未知；本地回执不作为源站账务等价证明。

## 页面操作与金额

1. 按[下注与结算流程](betting-settlement-workflow.md)保存订单，再以本地管理身份完成整期结算。
2. 回到数据中心，选择同一彩种、当前期及业务员范围，刷新后读取“已保存参考结算”。号码/组合行输赢为收单方净额，鼠标提示说明口径。
3. 打开投注来源，逐注结果来自同一份持久回执。更改当前业务员赔率不改变这些历史金额。
4. 撤销结算后再次刷新，实际净额恢复未知。旧来源分页的版本失效，要求重新加载。

全部金额为精确两位小数字符串；PHP整数分汇总，Vue用BigInt验证和格式化，不经浮点数转换。玩家净额=派奖+返水−本金；收单方净额=−玩家净额；分配占成+保留净额=收单方净额。占成后展示的是回执中的 `retained`，不重新乘当前配置。

隔离网页样例中，两注特码各10元，保存结果为玩家450.80、收单方−450.80、占成后−383.18。该样例仅用于验证本地模型，不是源站非零回包。手机布局已目视复核，长金额保持一行并允许横向查看：[手机截图](verification/local-data-center-settlement-mobile-20261128.png)。

## 数据与校验

`GET /api/data-center/snapshot` 的根、八类groups和当前rows增加 `settlement`；带 `allSalespeople` 参数的 `/summary` 八行分组、`/play-details`、`/tema-numbers` 和投注来源也携带相应结果。八行summary的原有未知金融字段仍保持原约定；不带该参数的旧summary对象不新增结算投影。

聚合DTO包含 `status/basis/sourceFormulaProven`、`rowCount/settledRowCount/pendingRowCount/invalidRowCount` 和 `money`。money的七个字段为 `stake/payout/rebate/playerNet/operatorNet/allocatedShare/retained`。

| 状态 | 金额与页面行为 |
|---|---|
| SETTLED | 全范围逐注回执校验通过，展示精确保存值 |
| EMPTY | 目标期已结算、当前范围没有投注；嵌套汇总为0，无投注的行不显示命中或输赢 |
| PENDING | 有未结算单，或空范围的目标期尚未结算；聚合七项金额均null |
| INCOMPLETE | 缺失或矛盾回执；七项金额均null，显示核对提示，不输出部分合计 |

后端核对参考模型版本、明确策略及其摘要、订单/彩种/期号/玩法身份、配置快照hash、逐注ID与选号、实际A/B档、保存赔率、中奖状态、整数分守恒、逐注及父订单已存金额、笔数与中奖数。先按当前账户、市场、当前期、业务员过滤再汇总。缺失可选旧版item.cents不误拒绝，但存在时必须相符。组及号码索引避免逐行扫描全部投注。

Vue在API边界再校验状态、金额格式、守恒、行输赢视角和完整分组合计；矛盾响应清空视图并提示刷新。`projectedProfitLoss/remainingPayout`保持null、`riskAvailable=false`，MAX_LOSS仍不可用。已结算实际输赢不能用作开奖前49种结果预测，补货操作日志不参与结算。

## 代码入口

| 层 | 文件 |
|---|---|
| 回执验证与聚合 | `backend/app/support/DataCenterSettlementProjection.php` |
| 账户范围/分组/行/来源投影 | `backend/app/support/DataCenterService.php` |
| 精确字符串与响应核验 | `frontend/src/domain/dataCenterSettlement.js` |
| 页面与金额列 | `frontend/src/views/DashboardView.vue`、`frontend/src/components/DataCenterTable.vue`、`frontend/src/dashboard.css` |
| JSON/MySQL验证 | `backend/scripts/data-center-settlement-smoke.php`、`backend/scripts/verify-data-center-settlement-mysql.php` |
| 隔离网页fixture | `backend/scripts/data-center-settlement-fixture.php`、`frontend/playwright.data-center-settlement.config.js` |

复用既有结算回执和迁移001–025，共84表，无新DDL。

## 运行与已观察验证

在工作区根目录运行；浏览器专项独占5174/8789，应顺序执行。MySQL脚本需本机MySQL8安装，创建专用临时数据库并自行停机，不连接日常预览数据库。

```powershell
Set-Location D:\liuhecai
php backend/scripts/data-center-settlement-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite data-center-settlement
Set-Location frontend
npm test
npm run test:data-center-settlement
npm run test:dashboard
npm run build
Set-Location ..
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

| 验证 | 已观察结果 | 日志 |
|---|---|---|
| JSON服务 | 38断言；29玩法、混合未结算、配置变化、损坏回执、撤销 | [服务](verification/data-center-settlement-service-20261128.txt) |
| MySQL | 13断言；真实提交、独立连接、回滚、只读拒写触发器、撤销审计 | [SQL](verification/data-center-settlement-mysql.txt) |
| 网页完整流程 | 3/3；结算→回读→撤销、真实子账号隔离、矛盾DTO恢复 | [网页](verification/data-center-settlement-browser-20261128.txt) |
| 原数据中心网页 | 11/11 | [回归](verification/data-center-settlement-dashboard-regression-20261128.txt) |
| 原服务回归 | 数据中心35、整期结算28 | [数据中心](verification/data-center-settlement-original-regression-20261128.txt)、[结算](verification/data-center-settlement-issue-regression-20261128.txt) |
| 单元/构建 | 175/175、Vite211模块 | [单元](verification/data-center-settlement-unit-20261128.txt)、[构建](verification/data-center-settlement-build-20261128.txt) |

MySQL13项通过后增加了策略摘要校验；最终JSON38项和网页3项均在该校验及手机样式修正后通过。各套件独立执行，不声称一次全量集成测试。

## 部署与回退

当前预览为 <http://127.0.0.1:5180>，API <http://127.0.0.1:8896/health>；后端已重启并只读复验。保持37个非认证业务键、28条订单、12位业务员、2条反馈，业务摘要 `6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552` 不变；两个市场仍PENDING，没有进行日常下注、结算、删除或统计任务。[预览报告](verification/data-center-settlement-preview-20261128.json)。

升级时发布后端代码及完整构建dist，再按[部署手册](deployment.md)重启webman；前端与API应同版本发布。已有环境不重新seed，无额外迁移。回退使用上一版应用代码与完整dist，重启进程即可；本模块没有写业务数据，不需要回滚结算。重启前保存的JSON及security备份位置记录于[重启报告](verification/data-center-settlement-preview-restart-20261128.json)，正常代码回退不要覆盖日常数据。

机器摘要见[验证汇总](verification/data-center-settlement-summary-20261128.json)。完整源站等价、真实支付和源管理员成功写回仍未验收。
