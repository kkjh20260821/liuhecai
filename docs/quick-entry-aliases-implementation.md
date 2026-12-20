# 录入起始词、短复式与语句规范

2026-11-28。网页快捷录入与原文修改已支持源站观察到的“特吗”、单字“复”及录入起始“是”，并保留各自位置限制。原文仍保存，语句规范记录在解析过程显示；本轮未改Vue源码或界面布局。

## 可以怎样输入

| 原文 | 已验证结果 |
|---|---|
| `特吗01 02各10` | 规范为特码，两注20元 |
| `特吗01各10是02各20` | 两个独立金额块，分别10/20，共30元 |
| `三中三 复是01 02 03 04各10` | “复”声明复式，“是”引入选择，四注40元 |
| `复`换行`三中三01 02 03 04各10` | 独立复式标题，四注40元 |
| `二全中复01 02 03各10` | 三对30元 |
| `三中三 复始01 02 03 04各10` | 在该词边界规范为复式，四注40元 |

“特吗”在已观察的整段开头（可有空格或“澳门 ”）规范；第二行、同一行后续及“香港特吗”不规范。“复始”在首个标题范围内且左侧有词边界时规范；紧贴“三中三复始”、后续金额块不擅自替换。夹在两个未定价选择之间的“是”不能当作分隔符删除；“恢复”“假复”和中途复式继续阻断或待核。

## 源证据与代码

先保存[编码前契约](quick-entry-aliases-contract.md)和30条[本地基线](verification/entry-aliases-before-20261128.json)，再按16+14条新源回执核对：[基本范围](evidence/quick-entry-aliases-live-20261128.json)、[边界](evidence/quick-entry-alias-boundaries-live-20261128.json)。前轮4条特吗/复/复是/复始基础回执另行对照。全部为认证preview/trace，只退出自建会话，没有源站任务、订单、配置或结算写入。

`QuickEntrySyntax.php`通过MappedText做有条件LANGUAGE_INTERPRETATION，精确保留原文UTF-16位置。录入“是”使用等UTF-8字节的parser-only空白遮盖，正文展示和规范化记录仍保留“是”；NOISE token指向原字，独立标题前缀也保留原范围。显式已发布字面规则先执行，拒绝词先在原文检查，不会被遮盖绕过。

`QuickCompoundSyntax.php`将单字复纳入既有复式前缀、标题和选择结构，继续使用原中途声明、重复池和复核门禁。`QuickParser.php`复用该虚拟解析计划，不另写价格或选择器算法。`ParserRuleRuntime.php`升级engine v17，QuickParser v19，QuickTrace v20；旧v16预览/排队任务不能自动取得新含义，需重新核验，历史订单不重价。没有新增表或DDL。

30条新源回执中21条对照给定字段（preview原文/注数/金额或trace状态/选号范围/规范化记录），另外9条明确保留源部分诊断/preview差异：源可保留已确认部分，部分preview甚至接受未完成词，本地仍拒绝整单保存；不声称原始tokens和所有部分金额全字段等价。前轮4条直接识别缺口已在本轮给定输入关闭。

## 验证与运行

服务109项通过，含源回执投影、原文范围、精确规范记录、真实30元独立报价任务、40元组合修改、幂等、结算本金/中奖数、v16任务拒绝、字面规则优先及拒绝词不绕过。11个既有服务套件全过，另有解释候选66项回归保持。新网页2项通过，包含实际录单→解析记录→手机→修改→逐注回读，以及独立复标题与坏词/中途声明不写单。

独立MySQL8.0.43的13项通过：原文/新引擎快照/10元20元关系明细、跨连接、重启幂等、规范后40元报价、第二条组合写入故障全事务回滚、原请求重试、旧单审计保留、一次修订及重开订单结算40元本金/1注中奖。25份迁移重复SKIP、84表、残留触发器0，33307专用实例已关闭。首次SQL测试误把保留的旧DELETED单明细算入新单，改为只查当前有效明细，产品没有为该测试改变。

源无空格`三中三复始...`的preview可接受部分结果，本地严格preview不接受；首次服务验证把它当成应完全一致而失败，现将此差异单列，不把它变成自动落单语法。原始失败和最终证据见[本轮汇总](verification/entry-aliases-summary-20261128.json)。

```powershell
# D:\liuhecai，均为隔离状态/数据库
php backend/scripts/quick-entry-aliases-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite entry-aliases
python tools/verification/run-interpretations-regression.py --prefix entry-aliases

# D:\liuhecai\frontend，浏览器5174/8789须顺序运行
npx playwright test --config=playwright.entry-aliases.config.js --reporter=line
npm run test:quick -- --reporter=line
npm run test:settlement-review -- --reporter=line
```

完整快捷/结算复核回归和干净解压验收见上述机器汇总；包内197项单元与222模块重建保持。手机[规范化记录截图](verification/entry-aliases-normalization-mobile-20261128.png)已检查。

## 部署与回退

排空所有账号快捷/OCR、结算、删除、回归及统计任务，备份业务状态和安全sidecar后完整重启webman，不seed。当前日常5180→8896已更新v17，只读核对4种有效输入和3种待核边界；37业务键摘要、28单/12业务员/2反馈保持，未提交日常任务或订单。

备份`backend/runtime/preview-final-20261125.json.before-restart-20261128-083833`及.security；[部署只读核对](verification/entry-aliases-preview-20261128.json)。当前实例复验：

```powershell
python tools/verification/verify-entry-aliases-preview.py
node tools/verification/verify-local-stack.mjs
```

最新源码/运行ZIP及SHA256见[发布汇总](verification/web-release-summary-20261128.json)，RUNBOOK含Vue/webman/MySQL部署，BETTING说明下注结算。旧包`releases/dafuhao-web-20261128-002348.zip`保留；回退应排空任务、成套恢复旧PHP及解析身份并完整重启，移除仅本轮新增QuickEntrySyntax.php，不覆盖已有业务JSON。前端和DDL无需回退。源部分诊断、全部语言词库及非零财务等价仍有缺口；本轮不替代Nginx资金或Linux/systemd/TLS现场验收。
