# 计价范围与多金额分组交付

本轮已补齐 `每注 / 每组 / 各肖 / 各尾`、同一行多金额分句及组合池待复核显示。`特码 01 每注10 02 每注20`显示两段、分别10和20；明确组合保存后也保留各组价格。编码前的源站观察见 [契约](./quick-scopes-contract.md)，完整范围仍以 [交付状态](./delivery-status.md) 为准。

## 代码与行为

- `backend/app/support/QuickParser.php`：共用金额边界及各组玩法/选择/金额；各肖按生肖包额分配；支持源站规范命令中的“平特一肖”及裸尾数；每组独立检查目的玩法权限。预览版本 `observed-preview-20261125-v4`。
- `backend/app/support/QuickTraceService.php`：直接消费解析器分组，保留原文UTF-16范围、后续组的玩法来源证据、生肖/尾数展开、明确组合成员。规范命令可回读为相同选择和金额。trace版本 `local-trace-20261125-v4`。
- `backend/app/support/OrderReviewService.php`：原文修改继续以trace校验值绑定整个来源批次；待复核组合不能替换已存订单。拒绝提示涵盖组合待复核。
- `frontend/src/components/QuickTraceDialog.vue`：分组显示金额；AMBIGUOUS显示橙色“待复核”、暂算金额及正确待核数量，明确组合后可保存。
- `backend/scripts/quick-scopes-smoke.php`、`frontend/tests/browser/quick.spec.js`：新增源响应对照、规范命令回读、权限、原文范围、队列恢复、实际单据回读、批次修改和浏览器流程。
- `tools/verification/verify-scopes-preview.mjs`：仅连接本机预览，登录/preview/trace/注销，并在共享文件锁下比对升级前业务内容。

原站“平特肖 鼠 各肖10 牛 各肖20”会把第二组视为特码生肖包额，已按新证据实现；不能根据通常理解改成两注平特肖。源站组合池trace可执行但状态为AMBIGUOUS，已与preview成功区分；本地修改要求拆成明确组合再保存，这是当前已知契约下的本地限制，未声称源站复核写接口已复刻。

## 已完成验证

| 项目 | 结果 |
|---|---|
| 新专项 | **67/67**，含10条源preview及10条源trace投影、规范命令回读、来源范围、持久化与修改 |
| 既有预览 | **73/73**，29子玩法；数量词专项另含9条，累计**92条**独立源preview |
| 全角数字、生肖包额、原文修改 | **30 / 26 / 74** 项通过 |
| 队列、订单操作 | **18 / 42** 项通过 |
| 快捷浏览器 | **9/9**；待核汇总文字校正后新增流程再次 **1/1** |
| 前端单元与构建 | **27/27**；118模块生产构建成功 |
| PHP语法 | 三个改动服务及新增专项脚本通过 |
| 当前预览HTTP | 5180代理8896，新trace版本、多金额、混合生肖、AMBIGUOUS状态通过；原28单/12业务员/2反馈及业务桶逐内容相同 |

日志 `docs/verification/scopes-*.txt`；当前预览证据 `scopes-preview-http.json`。截图 `local-quick-scopes-mobile.png`（390×844）与 `local-quick-scopes-review.png`（1440×1000）已检查：多金额两卡清晰、待核数量与状态一致、没有页面横向溢出。浏览器使用专用5174/8789及新建隔离状态，无源站写订单。

```powershell
Set-Location D:\liuhecai\backend
php scripts/quick-scopes-smoke.php
php scripts/quick-parser-golden.php
php scripts/quick-normalization-smoke.php
php scripts/quick-trace-smoke.php
php scripts/zodiac-package-smoke.php
php scripts/quick-task-smoke.php
php scripts/order-actions-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:quick -- --reporter=line
npm test
npm run build
Set-Location D:\liuhecai
node tools/verification/verify-scopes-preview.mjs
```

最后命令针对本工作区当前预览和指定升级前备份；有意修改预览业务数据后，比较失败是预期结果，不能用旧备份覆盖新数据来让检查通过。

## 部署与回退

同步前端dist及三个PHP服务文件，确认队列已结束，再完整重启webman主进程。无数据库迁移、环境变量变更或业务数据迁移。旧preview/trace校验值必须重新试算。

当前5180前端保持运行，8896已由新进程加载本次代码，`BILLING_DEMO_MODE=false`。重启前确认所有业务分区无活动任务，在共享读锁内备份至 `backend/runtime/preview-before-scopes-20261125.json`。原预览业务数据保持一致，其他旧端口未重启。

回退解析器、trace及弹层可使用 `docs/verification/scopes-before/` 保存的升级前文件，重新构建前端并重启后端。OrderReviewService只增加了拒绝提示中的“组合待复核”文字，回退不影响数据结构。备份用于故障恢复，不应覆盖用户后来产生的数据。

完整tokens、解释搜索、任意同一行玩法切换、复杂预处理、OCR、客户端、结算和真实资金流程仍未完成；MySQL现有业务仍主要通过app_state保存，本轮没有验证规范化业务表迁移。源站订单创建/复核写接口未实测，不能把本地持久化测试当作源站全流程等价证明。
