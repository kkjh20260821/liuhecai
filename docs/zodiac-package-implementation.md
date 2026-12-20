# 生肖包额与简写解析交付

更新：2026-11-24。已实现本轮源站实测的 `一肖`、`二肖`至`五肖`简写及`六肖/七肖`包额。完整输入、输出和适用边界见 [运行契约](./zodiac-package-contract.md)。源站请求均为只读预览/过程，没有提交源站订单。

## 行为与代码

`QuickParser.php` 增加统一玩法前缀识别；`一肖`展开号码后按每号码金额计注，`二肖`至`五肖`映射到相应生肖连，`六肖/七肖`将每生肖金额按字典号码顺序以整数分分摊。余分逐一分配给最前面的号码，重复生肖保留，不合数量的输入拒绝。

例如 `六肖 鼠牛虎兔龙马 各10.01` 在已核验2026字典下生成25注，总60.06：鼠4码为2.51/2.50/2.50/2.50，马5码为2.01/2.00/2.00/2.00/2.00。每个号码金额和有效订单金额一致，不通过浮点平均后分别四舍五入。

`QuickTraceService.php` 使用同一前缀识别，保留每个生肖的原文UTF-16范围和展开号码的来源指针；包额过程显示“每个生肖”，规范命令按生肖/金额分组。trace中的unitAmount是生肖包额，preview中的unitAmount是首个号码金额。解析版本和trace版本均升至v2，使旧校验不会被新规则静默接受。

队列、插入和原文修改共用解析器，因此本次直接贯通任务→订单→子项→汇总，以及删除子项后的显式重解析恢复。没有新增数据库结构，仍为JSON/MySQL app_state存储。

## 实际验证

| 验证 | 结果与证据 |
|---|---|
| 源站预览对照 | **73/73**，原58条加15条，覆盖29子玩法；`verification/zodiac-package-preview-golden.txt` |
| 新模块服务 | **26项**，包含2条独立trace的规范命令、金额、注数、生肖/号码来源范围，及队列重启、持久金额、幂等、汇总、删除/重解析/插入；`zodiac-package-service-tests.txt` |
| 原文核对回归 | **74项**，原13条trace全部核心投影通过，原先未支持的六肖不再排除；`zodiac-package-trace-regression.txt` |
| 队列与订单回归 | **18项 + 42项**；`zodiac-package-task-regression.txt`、`zodiac-package-order-regression.txt` |
| 浏览器 | 快捷 **7/7**、订单 **4/4**；新增包额入单→刷新→子项金额→过程→极小金额拒绝；`zodiac-package-browser-tests.txt`、`zodiac-package-orders-browser-regression.txt` |
| PHP | 56个app/config/scripts文件语法检查通过；`zodiac-package-php-lint.txt` |
| 更新预览 | 8790健康；真实HTTP预览25注/60.06，首项2.51、马首项2.01；`zodiac-package-preview-health.txt` |

截图：[390×844 生肖包额解析过程](./verification/local-zodiac-package-mobile.png)，已目视检查弹层和长条目换行，没有页面级横向溢出。上述新增26项不宣称完整trace JSON逐字段相同；其余词法tokens、解释搜索仍未还原。

## 运行与回放

```powershell
Set-Location D:\liuhecai\backend
php scripts/quick-parser-golden.php
php scripts/zodiac-package-smoke.php
php scripts/quick-trace-smoke.php
php scripts/quick-task-smoke.php
php scripts/order-actions-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:quick
npm run test:orders
```

浏览器测试使用独立5174/8789，须顺序执行。服务测试创建新的verification文件，不修改日常预览。

本会话预览：[http://127.0.0.1:5175/sales](http://127.0.0.1:5175/sales)。8790已重启加载v2；入口`local-demo-gate`，本地账号`demo@example.test` / `ChangeMe_12345`。选择业务员，快捷输入上述原文，等待成功，打开“过程”核对25注和60.06，再打开子项核对2.51/2.01。原28张订单、12位业务员、2条反馈保留；升级前私有备份为`backend/runtime/preview-before-zodiac-packages-20261124.json`。

新部署按 [部署文档](./deployment.md) 重启对应webman worker。此次无需新迁移；全项目最新仍为007、38张表。升级前等待队列清空或保留失败回执后重新预览；旧previewCheck/traceCheck会失效，不能绕过校验继续写入。回退时停止队列处理，保留订单及审计，避免旧解析器处理已不支持的包额原文。

## 剩余差异

- `六肖 鼠牛虎兔龙马 各0.01`原站返回500，没有可比业务结果；本地返回明确的解析失败，禁止零金额子项，未将其算作通过样例。
- 八肖至十二肖、其他包额/总额口语、预处理范围映射、其他年份字典尚未确认。当前年份与字典不符会拒绝，不沿用2026号码。
- 源站任务入库、订单变更和结算没有新增写入实证；本地测试通过证明本地闭环，不代表全站等价验收完成。
