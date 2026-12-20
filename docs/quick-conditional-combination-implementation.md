# 条件组合别名、号码池与结算交付

2026-11-28。依据[编码前契约](quick-conditional-combination-contract.md)，接通26条源只读preview/trace所证明的条件组合路由与生肖号码池。source preview与trace并非同一提交门禁：部分别名的preview可计算，trace仍要求复核。本地保留计算结果，队列与原文替换要求改为明确玩法后保存。

| 原文 | 解释及金额 |
|---|---|
| `二全中鼠牛各10` | 二肖连1注10元，别名待复核 |
| `二肖连鼠牛各10` | 明确生肖玩法，1注10元可保存 |
| `二中二复式鼠牛各10` | 生肖展开8个号码，组成28对，共280元 |
| `二中二复式鼠牛包10` | 同样28对，20条0.36元、8条0.35元，共10元 |
| `二中二复式鼠07各10` | 鼠展开与显式07重叠；池内去重后6对，共60元 |
| `三全中01 02 03各10` | 三中三1注10元；四码显式复式为4注40元 |
| `三全中鼠牛虎各10` | 三肖连1注10元，别名待复核；独立标题同样保留来源 |
| `四全中鼠牛虎兔各10`、`五全中鼠牛虎兔龙各10` | 四/五肖连各1注10元；对应纯号码输入拒绝 |
| `二全中1尾2尾各10` | 固定1/2组成一注，实际保存号码01/02，共10元 |
| `二全中复式1尾2尾3尾各10` | 三尾展开15个号码，105对，共1050元 |

当前号码来自2026年度已发布快照；不把示例的鼠号码写死。没有声明复式的长号码池继续按原逻辑待核，不因出现生肖就隐式授权。`二全中鼠拖牛虎各10`保持生肖胆码/拖码角色并待核；混合生肖与号码的二全中按源站暂算号码池，仍需复核。固定组合不能把0尾转换成非法00号码。

## 实现与写入边界

`QuickConditionalCombination.php`提供已观察的二/三/四/五全中字面路由和号码池词法；它不执行任意管理员条件表达式。`QuickParser.php`将当前选择形状、金额及来源交给同一解析过程，读取实际目标玩法配置，保存原生肖、尾数及号码selector与去重后的组合。独立标题、复式、包总额、原文修订继续使用共用结构。

`QuickTraceService.php`保留源状态、规范命令、来源和警告，新增本地解释字段`reviewReason=CONDITIONAL_PLAY_ALIAS`。`QuickTraceDialog.vue`将此情况显示为“玩法别名待复核”，提示改成明确玩法，而非误提示只需添加复式。`QuickTaskService.php`拒绝新增待核别名任务入单；`OrderReviewService`沿用saveable门禁，不以有previewCheck代替复核。源站实际队列写策略没有被本地门禁测试证明。

解析身份为 `literal-mapped-runtime-20261128-v15`，preview/trace为v18；29玩法/41配置分支不变。旧队列与预览不能静默获得条件路由或新的号码展开语义。无新DDL，仍001–025、84表；既有订单和结算回执不重算。

## 验证与复现

在 `D:\liuhecai` 执行：

```powershell
php backend/scripts/quick-conditional-combination-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite conditional-combination
```

服务143项通过，包括26条源样例的金额、状态、规范命令、selector角色、context和UTF-16来源，真实队列拒绝、明确修正落单、28条整数分分摊、跨玩法修改/幂等、实际目标权限、旧v14任务失效和不同中奖条件。3条source preview都允许返回计算结果，其中条件生肖别名的trace仍待核。拒绝样例只验证不可提交，不声称完全复制全部错误DTO。

独立MySQL14项通过：待核无订单、明确生肖单保存、修改到第28条号码组合时故障全事务回滚、相同请求重试、关系表真实号码对、幂等、正式整期结算、独立连接读回及撤销审计。以正码01/02/03/04/05/06、特码07验证：鼠牛生肖连按既有参考模型中奖并按原赔率4派奖40元；展开后的号码二中二只有06一个正码命中，派奖0元。撤销恢复两种原单及待结算财务字段，保留审计。MySQL使用专用33307新建validation库，结束后已停机。

在 `D:\liuhecai\frontend` 顺序执行，浏览器专项独占5174/8789：

```powershell
npm run test:quick -- --reporter=line
npm test
npm run build
```

新增网页测试覆盖待核队列不写入→明确二肖连保存→手机黄色别名提示→原文修改仍待核时0个PUT→改成二中二复式包10后保存28条→投注子项七球试算本金10元、0注中奖。[手机待核截图](verification/local-conditional-combination-review-mobile-20261128.png)已人工检查，无页面横向溢出。完整快捷网页27/27、单元178/178及211模块构建通过；相关计价、属性、生肖/尾数、复式、标题、队列、trace及结算回读回归也通过，完整计数见[机器汇总](verification/conditional-combination-summary-20261128.json)。

## 部署与回退

5180→8896已更新到v15。新文件`QuickConditionalCombination.php`、Parser/Trace/Task/Runtime及完整Vue dist必须一起发布；升级前排空所有账号快捷/OCR、结算/删除/回归/统计任务，备份JSON与SecurityStore或MySQL，再重启webman，不运行seed。

```powershell
python tools/verification/verify-conditional-combination-preview.py
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

当前预览仅认证和preview/trace回读，已确认6组玩法/金额、28条分摊、待核原因及3类拒绝，37个业务键摘要、28单/12业务员/2反馈保持。[重启备份](verification/conditional-combination-preview-restart-20261128.json)保留原状态和安全sidecar。回退恢复配套PHP与dist、排空任务后重启，不覆盖业务数据；重新核验旧缓存。

源站自定义条件DSL的完整运行、正式队列写回、非零结算公式及全站等价仍未证明。本模块是已观察字面子集和明确的本地结算闭环。
