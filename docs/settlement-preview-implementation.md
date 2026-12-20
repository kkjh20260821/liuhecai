# 网页订单结算试算交付

2026-11-28后续[本地整期结算与撤销](issue-settlement-implementation.md)已交付；原文中的“尚未接通/不推断结算”描述保留为此前模块或源端证据边界，当前本地参考模型可提交订单结算。源站资金公式和分批语义仍未证明。

2026-11-27。[编码前契约](settlement-preview-contract.md)定义的原单→七球→逐注判定→金额汇总已接通Vue与webman，澳门、香港均可使用。它使用[29玩法参考模型](reference-settlement-implementation.md)，不代表源站公式已取得正式结算实证，也不把订单改为SETTLED。

## 网页怎么用

1. 打开`http://127.0.0.1:5180/sales`，选业务员与彩种，正常手工或快捷录单。
2. 在订单上打开“投注子项”，点击“结算试算”。
3. 核对原单赔率、返水、占成与生肖配置，明确选择“含本金”或“净利润”。
4. 有该期已保存七球时可直接使用；否则填六个正码和末位特码。手动输入不会保存为开奖号码。
5. 点击“开始试算”，查看逐注WIN/LOSE、A/B档、本金、派奖、返水及玩家/收单方净额、占成和保留净额。完成后返回原明细。

没有配置的旧单不能用当前模板补价。号码重复先在网页拦截；原单或已保存七球变化时须重新读取。切换输入后旧结果立即失效，网络失败保留输入重试。关闭或切换账号会中止请求，迟到响应不能恢复旧结果。390px布局已查看，结果表格在自身区域横向滚动。

## 代码与接口

- `backend/app/support/ReferenceSettlementService.php`：按认证owner和套餐查看范围读取真实订单，绑定修订与原配置；支持SAVED/MANUAL七球，严格拒绝客户端赔率/返水/占成字段。
- `backend/app/controller/ApiController.php`：新增GET上下文和POST只读试算，均no-store；匿名401、越权/不存在404、套餐超限403、原单/结果版本变化409。
- `frontend/src/components/ReferenceSettlementDialog.vue`：快照与七球表单、含本/净利选择、结果表、错误/取消/焦点处理。
- `frontend/src/components/OrderActionDialog.vue`：在既有“投注子项”窗口增加入口，订单列表布局不变。
- `frontend/src/domain/referenceSettlement.js`：核验规则/订单/结果范围、逐注与汇总守恒，金额使用BigInt与十进制字符串，不经浮点转换。

```text
GET  /api/bets/tema/{orderId}/settlement-context
POST /api/bets/tema/{orderId}/settlement-preview
```

POST示例，订单修订和模型版本须来自刚读取的context：

```json
{
  "expectedRevision": 0,
  "modelVersion": "local-mark-six-reference-20261127-v1",
  "drawMode": "MANUAL",
  "numbers": [1, 2, 3, 4, 5, 10, 7],
  "oddsMode": "GROSS"
}
```

SAVED模式用`expectedDrawCheck`替换numbers，核对值来自context。服务器只读原单/目录，不修改订单、开奖、钱包或回执。整数分按字符串返回，money为精确十进制字符串。现有77表及22个迁移不变，派奖/结算字段仍保持NULL，直到未来真正结算事务提交。

## 验证与运行

服务27项、计算器回归85项、结算网页4/4、原订单操作回归4/4、前端单元160/160、Vite197模块、变更PHP语法检查通过。网页覆盖真实本地手工下注→试算→明细不变、GROSS/NET差值、非法号码零请求、旧响应失效、畸形金额拒绝、503输入保留、旧修订重读及香港独立范围。

独立MySQL 8.0.43新库12项通过：真实录单关系表、原单赔率而非当前模板、手动/SQL目录七球、跨owner拒绝、过期七球拒绝，及独立连接确认原订单仍RECORDED、payout/settlement/settled_at未填写。首次测试的旧配置结构使“修改模板”未真正执行，已修正并明确断言当前模板确实变为1，再在另一新库通过原单仍按47计算的检查。22迁移重复全部SKIP、77表、触发器残留0，专用进程关闭。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/reference-settlement-smoke.php
php backend/scripts/settlement-preview-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite settlement-preview
```

在`D:\liuhecai\frontend`顺序执行（浏览器独占5174/8789）：

```powershell
npm run test:settlement
npm run test:orders
npm test
npm run build
```

## 部署与保存状态

PHP、Vue dist成套同步，无DDL、不seed；所有账号快捷队列空闲后备份状态与security sidecar并完整重启webman。日常5180→8896已部署。备份为`backend/runtime/preview-final-20261125.json.before-restart-20261127-235647`及`.security`。

本地既有订单的认证回读执行`python tools/verification/verify-settlement-preview.py`，确认规则版本、原单ID/修订/配置hash、整数分字符串、金额守恒及原明细不变，并注销。重启前基线用该脚本的`--capture-baseline`生成。37个非认证业务键摘要保持，28单、12业务员、2反馈不变。首页/下载/health为200，匿名业务接口401。

汇总为[验证摘要](verification/settlement-preview-summary-20261127.json)，截图为[手机结果](verification/local-settlement-preview-mobile-20261127.png)。回退应成套恢复前后端版本，保留当前业务数据，不能用升级前状态覆盖新增订单。

正式整期结算任务、事务保存、撤销与待复核仍在完整目标内待接入；源端正式资金语义和支付/清算也未取得实证。本轮完成的是可实际使用、无业务写入的网页试算链路。
