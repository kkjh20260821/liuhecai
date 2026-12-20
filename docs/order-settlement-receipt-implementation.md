# 订单、业绩、CSV与图片统一读取结算回执

2026-11-28。已解决两处结算回读差异：实际中奖但派奖舍入为0的明细被显示为未中奖；隐藏退水列后，导出重新计算并改变保存净额。依据[编码前契约](order-settlement-receipt-contract.md)，带本地结算标记的订单现在统一读取校验通过的原回执，数据中心、订单表、业务员业绩和导出的金额一致。

本模块使用明确标识的本地参考结算。源站非零资金公式和实际管理员写回仍无证据；源旧导出的展示差额算法继续用于无本地结算标记的兼容单据，不将其冒充已核验回执。

## 用户操作与结果

1. 依据[下注与结算流程](betting-settlement-workflow.md)保存投注并完成整期结算，再回到业务员订单表。
2. 查看金额、中奖及结算汇总；进入“统计明细→业务员统计”查看同一日历日业绩。日历日仍按上海原单创建日期，跨彩种/期次且排除管理员补货，源日结边界未证明。
3. 导出表格或简约/详情图片。已保存结算读取玩家净额；退水列隐藏不改变结算。详情中的中奖档位赔率读取实际保存的A/B结果，不重新取当前配置。
4. 撤销结算后刷新，订单和业绩的最终中奖/净额恢复未知，不能继续展示撤销前已结算金额。

隔离网页样例：两注各10元，中奖派奖470.00、两注返水合计0.80，玩家净额450.80；单注分别460.40与−9.60。关闭当前业务员的退水显示后，CSV和图片仍保存这些金额：[CSV](verification/local-order-receipt-hidden-rebate-20261128.csv)、[图片](verification/local-order-receipt-hidden-rebate-20261128.png)。该数据是本地测试回执，不是源站账单。

另以0.01元本金、0.01赔率实际结算，命中结果为WIN，派奖四舍五入为0.00、玩家净额−0.01。订单逐注与图片保留命中号码及实际赔率，不再以派奖为0推断未中奖：[零派奖图片](verification/local-order-receipt-zero-payout-20261128.png)。

## 后端与接口

| 文件 | 行为 |
|---|---|
| `backend/app/support/OrderDisplayProjection.php` | 对本地结算标记复用持久回执验证，提供根/逐注settlementRead，覆盖展示中奖、返水、净额与结果状态；无回执兼容单据沿用原投影 |
| `backend/app/support/DataCenterSettlementProjection.php` | 复用既有版本/策略/配置hash、订单与逐注身份、金额及守恒验证；不调用计算器重算 |
| `backend/app/support/IssueSettlementService.php` | 新结算父单WON/LOST依据实际winCount；不改变计算公式，不回写旧历史结果 |
| `backend/app/support/OrderExportService.php` | 本地已结算图片数据使用已验证保存值；回执不完整或矛盾返回EXPORT_DATA_INCOMPLETE，禁止退回旧公式 |
| `frontend/src/domain/orderRead.js` | CSV验证保存回执与行金额一致，结算直接输出精确playerNet字符串 |
| `frontend/src/domain/orderImages.js` | 隐藏退水时保留保存净额，使用实际中奖状态/档位赔率；有已保存结果且混合待结算时净额合计未知 |

现有路径不变：`GET /api/bets/tema`、`/{id}/items`、`/salesperson-report?date=YYYY-MM-DD`、`/image-export`。本地已结算根/逐注增加 `settlementRead`，复用数据中心的 `status/basis/sourceFormulaProven/counts/money` DTO；basis为LOCAL_PERSISTED_REFERENCE_RECEIPTS，sourceFormulaProven为false。业绩仍使用原summary字段，金额来自同一投影。

损坏或缺失的本地回执使中奖、返水及净额未知，导出拒绝；已有记录原始本金仍可阅读。未结算/混合未结算净额不补0。当前配置变化不重算历史。负数以精确字符串保留，图片汇总采用经过安全整数检查的分值，CSV不会因浮点数或隐藏列重新定价。导出登记/额度仍由原事务处理，与只读图片数据分开。

无新增DDL，继续使用迁移001–025共84表。GET读取不修改订单、回执、审计或账户汇总；新父单状态只在真正的结算事务内写入。

## 复现与验证

```powershell
Set-Location D:\liuhecai
php backend/scripts/order-settlement-receipt-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite order-receipt
Set-Location frontend
npm test
npm run test:order-receipt -- --reporter=line
npm run test:exports -- --reporter=line
npm run test:order-table -- --reporter=line
npm run build
```

MySQL脚本需要本机MySQL8，在独立33307端口新建专用validation库并自行停机。网页专项独占5174/8789，须顺序运行；所有下注、结算、撤销及导出额度写入均在隔离fixture中。

已观察结果：服务57项、MySQL11项、网页完整流程2/2、单元178/178、Vite211模块。原订单投影服务65、导出服务34、数据中心回执38、整期结算28及侧栏29项回归通过。旧导出网页4/4、原订单表格10/10及手机撤销流程复拍1/1通过，详见[验证汇总](verification/order-receipt-summary-20261128.json)。首轮网页1过/1失败，原因是测试将弹窗“业务员业绩统计”误写为“业务员统计”；定位修正后2/2通过。

MySQL验证真实32单结算、零派奖与负净额SQL精度、独立连接、跨账号隔离、日历业绩、只读拒写触发器、失败撤销保留原值、成功撤销清空实时财务并保留32份私有审计。未用合成SETTLED字段代替真实结算流程。

## 部署与回退

当前预览 <http://127.0.0.1:5180>、API <http://127.0.0.1:8896/health> 已更新。升级先排空各账号快捷/OCR和结算/删除/统计作业，备份状态及SecurityStore或MySQL，再发布后端与完整dist并重启webman；无额外迁移，不重新seed。

日常只读复验 `python tools/verification/verify-order-receipt-preview.py`；升级前使用 `--capture-baseline`记录摘要。此次澳门27单、香港1单仍待结算，37个业务键摘要、28单/12业务员/2反馈保持，没有在日常预览结算或登记导出。回退恢复上一版配套代码与完整dist、排空任务后重启；不要覆盖升级以来的日常业务数据。备份位置见[重启报告](verification/order-receipt-preview-restart-20261128.json)。

代码与视觉结果完成本地参考结算回读，不能证明源站非零公式或全站逐像素等价。
