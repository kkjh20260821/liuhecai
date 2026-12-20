# 数量词与全角数字模块交付

更新：2026-11-25。按 [编码前契约](./quick-normalization-contract.md) 实现三个计价词和全角0–9解析，保持原文、金额和UTF-16来源范围一致。

## 行为与代码

`特码 ０１ ０２ 每个号码１０.２５` 现在得到两注、各10.25、总计20.50；预览保留原文，过程页显示01、02和正确金额，修改原文后可重新试算、保存及回读。

- `backend/app/support/QuickParser.php`：共用“各数 / 每个数 / 每个号码 / 各”计价词，选择和金额只转换已验证的全角数字。修复使用多字节中文逗号作为PHP trim字符集导致全角数字被截坏、随后产生内部错误的问题。
- `backend/app/support/QuickTraceService.php`：原文定位完成后转换数值，记录逐字符 `UNICODE_WIDTH`；CR/LF分别归一，保留原文UTF-16范围。数字单选的相同金额规范命令合并号码且保留重复。
- `backend/scripts/quick-normalization-smoke.php`：9条新源预览、2条新源trace对照，原文/金额/归一化编辑/来源范围验证及本地持久化流程。
- `frontend/tests/browser/quick.spec.js`：新增实际录入、刷新、过程页、390px显示、原文修改与权威单据回读。

源站9条preview和2条trace来自独立会话，只读计算后注销；没有向源站提交任务/订单/配置。当前8位业务员的预处理规则均禁用，复杂排除算法仍未验证。证据及摘要见 [索引](./evidence/quick-normalization-index.json)。

## 已完成验证

| 验证 | 结果 |
|---|---|
| 新语法、来源与持久化专项 | 30/30；包含9条preview全字段语义对照、2条trace的金额/范围/编辑/规范命令 |
| 原解析样例回归 | 73/73，覆盖29子玩法；加新增9条为82条预览样例 |
| 原文核对/修改回归 | 74项通过 |
| 队列、生肖包额、订单操作 | 18 / 26 / 42项通过 |
| 快捷录入浏览器 | 8/8，包含新增全角/计价词完整流程 |
| PHP语法 | 2个修改文件及新增脚本通过 |
| 现有预览HTTP | 新进程健康、登录、20.50预览、8处归一化编辑及规范命令通过；原28订单/12业务员/2反馈逐内容比对一致 |

日志在 `docs/verification/normalization-*.txt`，HTTP记录为 `normalization-preview-http.json`。本地手机截图 `local-quick-normalization-mobile.png` 已目视检查。浏览器套件使用专用5174/8789服务和隔离状态，不修改日常预览。

```powershell
Set-Location D:\liuhecai\backend
php scripts/quick-normalization-smoke.php
php scripts/quick-parser-golden.php
php scripts/quick-trace-smoke.php
php scripts/quick-task-smoke.php
php scripts/zodiac-package-smoke.php
php scripts/order-actions-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:quick -- --reporter=line
```

## 运行与升级

当前 [5180预览](http://127.0.0.1:5180) 继续代理8896，独立状态仍为 `backend/runtime/preview-final-20261125.json`。更新前确认全部业务分区无运行中任务，在共享读锁内保存备份 `backend/runtime/preview-before-normalization-20261125.json`，仅替换本任务的8896进程；旧8894/8895未重启，前端5180未重启。`BILLING_DEMO_MODE=false` 保持不变。

部署只需同步两个PHP文件并完整重启webman主进程，无数据库迁移，无前端产物变动。解析版本已更新，旧预览/旧trace凭证需要重新试算；升级前应让已有队列完成，避免旧版本校验失败。回退使用升级前代码；本次没有业务数据写入，无需覆盖现有状态文件。备份用于故障恢复，不应覆盖用户随后产生的新记录。

全角小数点、其他Unicode数字、完整token/解释搜索、其他语法、复杂排除、OCR、结算和真实资金流程不在本轮等价证明内。新增source对照不改变原站实际入单未实测的边界。
