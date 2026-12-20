# 网页下注中文金额交付

2026-11-28。先取得34条源站preview/trace响应及[编码前契约](quick-chinese-amount-contract.md)，再补齐PHP解析、真实任务落库和网页回读。仅网页端，无客户端代码。

## 使用

业务员工作台原文框可填写 `特码01各十`、`特码01各一百二`、`特码01各两百`、`特码01各壹佰贰拾叁`、`特码01各十二点五`。已观察的一百二/一千二/一万二分别按120/1200/12000；一百零五=105，1.5万=15000。

包额可填写 `特码03 01 02包十点零一 合计十点零一`，实际子项按原选号顺序保存3.34/3.34/3.33元。大写金额重解析保留原文，展示逐字符来源归一；注数、金额、原单修改、重复请求回执沿用现有确认与并发规则。

一二、十百、零点零零一、零及超限拒绝，不截断小数或仅取金额前缀。中文合计不符可展示已识别明细，但任务和保存门禁拒绝入账。普通中文金额不被全局改为数字，号码选择也不通过金额解码器改写。

## 代码与精度

- `backend/app/support/QuickAmount.php`：共用金额语法、普通/大写中文位值、观察到的省略末位、万倍率和精确分值；逐注仍限制七位整数/两位小数，声明合计支持十二位整数，先检查范围避免溢出。
- `QuickParser.php`、`QuickDeclaredTotals.php`：同一金额词扫描与解码，金额来源范围不变；多金额块、组合、包总额和声明合计共用实现。
- `ParserRuleRuntime.php`：逐字财务大写归一并保留映射；当前版本 `literal-mapped-runtime-20261128-v9`。`QuickParser/QuickTraceService`同步递增v12，旧预览与排队任务不能自动获得新语义。
- `QuickTraceService.php`：保留源端观察到的金额token、财务大写编辑、中文小数提示和合计失配掩码；规范命令以数值金额回放。

不新增数据库迁移，当前001–025共84表。运行时和规范化SQL都保存原文、精确金额及解析身份；历史订单不重算，不改赔率或结算模型。

## 验证与复现

```powershell
Set-Location D:\liuhecai
php backend/scripts/quick-chinese-amount-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite chinese-amount
Set-Location D:\liuhecai\frontend
npm run test:quick
npm test
npm run build
```

服务170项覆盖34条源响应（含三条“角”写法的明确不兼容）、金额/规范命令/有效来源范围、财务归一、分摊、旧身份、原单修改与幂等。拒绝样例对照状态、金额和不可执行性；本地拒绝诊断不宣称与源 `EXPLICIT_REJECTION` 的所有词法token完全等价。

MySQL13项覆盖独立连接读回、进程重开、第二明细写入故障后的完整回滚、同请求重试和超精度不落单。网页两项覆盖实际录单、刷新、原文重解析、大写归一、手机布局、错误不落单及小数分值；完整快捷录单19/19、单元172/172及构建210模块通过。汇总见[验证记录](verification/chinese-amount-summary-20261128.json)。

单独MySQL实例仅监听33307，自动关闭；浏览器fixture监听5174/8789，与其他套件顺序执行。源观察脚本位于 `tools/research/probe_quick_preview.mjs`，所需 `DFH_SOURCE_ACCESS/DFH_SOURCE_LOGIN/DFH_SOURCE_PASSWORD` 只从临时进程环境读取；只允许入口、登录、当前期、preview、trace和退出，不向源站提交任务/配置/订单。

## 部署与限制

先等待所有账号快捷/OCR/结算/清理/统计作业空闲，备份JSON及SecurityStore或MySQL，再重启webman。前端本轮无生产改动；完整dist重新构建仍可发布。日常预览已排空作业并备份后重启，发布后仅preview/trace核对，37个业务键及28单/12业务员/2反馈保持。回退同样先排空任务并恢复上一版后端，保留现有业务数据；旧解析身份任务需要人工重新预览。

“角”并非已证明的货币倍率：源preview与trace存在截取/待核差异，本地保守拒绝，不作角分换算。亿、更复杂中文组合、自定义金额倍率类别和业务员局部排除仍没有本轮等价证明。新增语法不代表源站结算或资金规则已验证。
