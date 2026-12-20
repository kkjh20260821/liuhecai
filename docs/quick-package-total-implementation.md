# 选择池包总额网页交付

2026-11-27。编码前的[源站契约](quick-package-total-contract.md)明确了31条只读响应。现在支持`包/共`的总额分摊、选择顺序与重复保留、生肖展开、显式复式/胆拖、分块和双地区，以及声明合计核对。`包额`混杂语法和三位小数仍列为明确的诊断差异，不宣称31条全部逐字段等价。

例如`特码03 01 02包10.01`生成3.34、3.34、3.33，共10.01。`三中三复式01 02 03 04包10.01`生成四个组合，金额2.51、2.50、2.50、2.50。未声明复式的同类超长包额组合不可执行。六肖前缀的`包`分摊整个展开池，不采用`各肖`的逐生肖计价规则。

## 代码

- `backend/app/support/QuickParser.php`：解析金额块并在实际选择/组合展开后按整数分分摊，余分给原顺序前面的条目；保留原文、重复及映射来源。小到会产生0元条目的包额明确拒绝。
- `backend/app/support/QuickTraceService.php`：输出PACKAGE_TOTAL，trace的unitAmount保留原始包总额；规范命令使用各明细实际金额，特码按金额分组，其他玩法逐条目输出。
- `backend/app/support/ParserRuleRuntime.php`：引擎升级为`literal-mapped-runtime-20261127-v8`，QuickParser/QuickTraceService为v11；旧v7任务身份不可跨版本使用。
- `frontend/src/components/QuickTraceDialog.vue`：显示“选择池包额”和精确分摊明细，继续使用整单saveable控制原文修改。
- 复用现有队列、原文修改事务及数据库表，没有新增DDL。任意自定义PACKAGE_TOTAL别名或DSL未启用。

## 验证

31条源站响应中，28条验证受支持的预览字段/trace投影；另外3条检查明确的保守诊断差异。98项服务与JSON状态断言通过，覆盖规范命令重放、原文UTF-16范围、余分顺序、重复、原文修改、合计失配拒绝与任务幂等。测试使用临时状态，没有写日常预览业务区。

独立MySQL 8.0.43新实例12项通过：关系表精确金额、独立连接读回、第二条明细SQL故障全事务回滚、同请求重试、回执重放、合计失配拒绝及跨玩法组合替换。验证脚本首次把公开订单ID当SQL主键读取，修正为runtime_order_links映射后在另一新建库重跑通过。22迁移重复执行全部SKIP，77表，触发器残留0，专用进程已关闭。

网页快捷流程17/17通过，包含新增包额录入→订单明细→解析过程→390px布局→非法语法零写入→复式原文替换。截图为[手机解析过程](verification/local-package-total-mobile-20261127.png)，已人工查看，没有横向溢出。单元154/154、Vite194模块、变更PHP lint5/5通过。

相关服务回归：合计186、显式复式143、共享标题124、金额范围67、trace74、字面规则109、定时41、队列18、管理员规则101、管理员回归121均通过。完整索引见[本轮验证摘要](verification/quick-package-total-summary-20261127.json)。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/quick-package-total-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite package-total
```

浏览器专项独占5174/8789，应顺序运行。在`D:\liuhecai\frontend`执行：

```powershell
npm test
npm run build
npm run test:quick
```

## 部署与回读

PHP文件与Vue dist成套同步。确认所有账号分区没有PENDING/PROCESSING/PREVIEW任务，备份状态与安全sidecar，再完整重启webman；不seed。现有日常5180→8896已部署v8。

```powershell
# 在 D:\liuhecai 执行；仅当前日常预览实例适用
python tools/verification/verify-package-total-preview.py --capture-baseline
.\tools\deploy\restart-webman-preview.ps1 -Port 8896 -Restart -Confirm:$false
python tools/verification/verify-package-total-preview.py
node tools/verification/verify-local-stack.mjs
```

本次备份为`backend/runtime/preview-final-20261125.json.before-restart-20261127-230607`及对应`.security`。认证只读回读确认v8、3.34/3.34/3.33、PACKAGE_TOTAL、未声明复式拦截、合计失配拦截。37个非认证业务键摘要不变，28单、12业务员、2反馈保持，会话已注销。前端首页/下载及health为200，匿名业务接口401。

代码回退也必须成套并先处理在途任务；升级后已产生新订单时不可用旧状态整份覆盖。包额仅是本地持久化与已观察语法交付，源站正式任务落单、管理员/财务成功写入、支付/非零结算、复杂规则DSL和全站像素一致性仍未证明。
