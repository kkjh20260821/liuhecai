# 解析规则运行层：已实现能力与复现

本文件描述本地 PHP 运行语义，不代表已验证原站所有 41 类规则的后端算法。入口为 `ParserRuleRuntime`、`MappedText`、`QuickParser`；`QuickTraceService` 只渲染同一解析器产生的语义选择项与原文来源。

当前执行引擎版本为 `literal-mapped-runtime-20261128-v10`（新增[连续选号与范围](quick-number-sequence-implementation.md)；[中文金额与财务大写](quick-chinese-amount-implementation.md)；内置包总额见[包额交付](quick-package-total-implementation.md)；自定义规则类别的运行限制仍按下表）；合计/总计的整单与分段核对、精确小数和保存门禁见[合计交付](./quick-declared-total-implementation.md)。v6显式复式/复试、组合池重复证据与中途声明门禁见[复式交付](./quick-compound-implementation.md)。v5共享地区/玩法标题仍复用同一映射文档，递增身份使旧的预览、trace和排队任务证明失效，见[标题交付](./quick-shared-title-implementation.md)。v4的日期、毫秒边界和回归作业时钟语义继续保留，见[定时规则交付](./parser-scheduling-implementation.md)。

## 14 类明确支持的子集

全部启用规则要求 `aliases: string[]`、空对象条件字符串 `conditionJson: "{}"`；`effectiveTime` 可留空或填写有效的含时区 ISO 时间。所有匹配都是连续、区分大小写的字面匹配，不执行正则或条件 DSL。

| category | 支持的 resultType / amountScope | 作用位置与行为 |
| --- | --- | --- |
| PLAY_ALIAS | `PlayRules::codes()` 中的实际 code | 行首或地区前缀之后替换为规范玩法名 |
| ZODIAC_ALIAS | 鼠牛虎兔龙蛇马羊猴鸡狗猪之一 | 替换为对应生肖字 |
| DIGIT_ALIAS | `0` 至 `9` 的单个数字字符串 | 字面转数字；不实现中文金额倍率 |
| REGION_ALIAS | MACAU / HONGKONG / HONG_KONG | 段首替换为澳门/香港 |
| WAVE_ALIAS | RED / BLUE / GREEN 或红波/蓝波/绿波 | 替换为冻结快照中的波色名称 |
| NUMBER_PROPERTY_ALIAS | 快照已有条件的 key、名称或别名 | 转为对应号码集合选择项 |
| AMOUNT_UNIT | YUAN 或元 | 数字之后转为元；倍率严格为 1 |
| AMOUNT_BINDER、AMOUNT_SCOPE | amountScope 为 EACH_NUMBER / EACH_TAIL / EACH_ZODIAC / EACH_COMBINATION；resultType 可为空、EACH 或相同 scope。也可将合法 scope 单独放在 resultType | 只在金额之前替换。实际玩法计算出的作用域必须一致，否则拒绝，不改价伪装支持 |
| SEPARATOR | SPACE / COMMA / CLAUSE / NEWLINE；也接受 `,` / `;` | 转为空格、选择项逗号或原单段边界 |
| DRAG_MARKER | DRAG 或拖 | 将受控别名替换为 QuickParser 已支持的“拖”标记；不改变胆码/拖码组合约束 |
| NOISE_WORD | 空或 IGNORE | 替换为空格，防止两侧数字被悄悄拼接 |
| REVIEW_WORD | AMBIGUOUS | 原文任意连续位置命中则整单待复核；去词后仍可展示金额，严格预览/任务不允许录入 |
| REJECT_WORD | UNSUPPORTED | 任何原文连续命中都会拦截整单；trace 金额、注数及执行命令均为零 |

其他 27 类、PACKAGE_TOTAL、自定义倍率、非空条件 DSL、未知规则选项均有 diagnostics；启用时抛 `PARSER_RULES_BLOCKED`。规则的 `effectiveTime` 支持包含时区的 ISO 时间：发布后先保留在不可变快照中，达到 UTC 时间才参与解析；激活集合变化会改变 parser identity，旧预览/排队任务必须重新确认。发布门禁检查完整启用集合；生产运行只对当前已激活集合检查别名冲突，避免未来规则提前阻断。业务员 `localExclusions`、`wholeSkipTerms` 仍明确不支持。

号码集合使用 `reference.numberSets` 加 `numberSetMappings` 覆盖：同一 propertyKey 可以修改或停用原基础条件，新增集合可带多个别名；生肖/波色权威名称不能被自定义集合覆盖。解析仍只支持完整选择段的集合名称，不把任意混合文字猜成集合表达式。组合约束、金额精度、最多 5000 注等既有约束继续生效。

运行顺序是原文拒绝/复核词检测、CRLF 归一、业务员规则串联，然后依次处理分隔/噪声/复核词/拖码标记、数字、地区、玩法、生肖/波色/属性、金额规则，最后转全角数字。每个阶段内优先级从高到低；同优先级按规则 id 稳定排序。一个规则内部最长别名优先、单遍匹配；不同启用规则不能重复占用同一别名。这是明确的本地策略，未冒充源站优先级合同。

## 原文范围与版本

`MappedText` 以 Unicode 标量保存字符，以原文 UTF-16 单位保存来源。正则字节偏移只用于查找映射边界。变长替换产生的字符均关联完整命中来源，串联替换合并来源；删除形成的不连续来源通过 `sourceSpans` 明示。复核不能把规则生成的未知文字伪装成原文附言。

`normalizedText` 保留已有源捕获的展示合同，包括原站 trace 的 CRLF 双换行表现；它不参与来源位置计算。`effectiveNormalizedText` 是实际执行文本，`mappingEdits` 是包含换行在内的完整变化记录。已有 `normalizationEdits` 字段继续保留源端已证实的展示规则。`ruleHits` 返回命中规则、原文范围和替换。

`tokens` 直接投影解析器实际消费的前缀、selector和金额捕获，提供REGION、PLAY、NUMBER、ZODIAC、TAIL、NUMBER_PROPERTY、AMOUNT_BINDER、AMOUNT及其UTF-16原文来源；归一化文本与sourceSpans并存，不再返回固定空数组，也不另行运行推测性分词器。

发布 `generation + snapshotHash + activationHash + engineVersion` 进入 previewCheck、traceCheck、任务排队快照、订单 configSnapshot。校验使用递归规范化 JSON，MySQL JSON 对象键重排不会误判。回滚增加 generation，因此相同内容不能复活旧预览。已有订单不随规则发布重算。

`AccountStore` 只读注入 `{generation,published}`，不暴露草稿，不写回全局配置。插入订单复用 trace 的可保存判定，保留原解析错误码。共享快捷选码接口可调用 `ParserRuleRuntime::conditions(state,year)`：无全局配置时输出与原 `ZodiacConfig::conditions` 完全一致，已发布配置时展示相同冻结基线与集合覆盖。

## 验证

在项目根目录运行：

```powershell
php backend/scripts/parser-rule-runtime-smoke.php
php backend/scripts/parser-scheduling-smoke.php
php backend/scripts/quick-parser-golden.php
php backend/scripts/quick-normalization-smoke.php
php backend/scripts/quick-scopes-smoke.php
php backend/scripts/quick-trace-smoke.php
php backend/scripts/quick-task-smoke.php
php backend/scripts/zodiac-package-smoke.php
php backend/scripts/admin-zodiac-smoke.php
php backend/scripts/order-actions-smoke.php
```

脚本仅创建隔离 fixture，不修改日常预览数据。运行层专项覆盖草稿/生产分离、14 类子集（含 `DRAG_MARKER`）、规则阶段组合顺序、引擎身份、严格拒绝、链式和变长替换、UTF-16/emoji/CRLF/全角、不连续来源、快捷面板一致性、JSON 键重排、排队失效、回滚、历史订单、账户投影、直接插入保护及真实词元来源，共109项通过。新增定时专项41项验证毫秒边界、严格日历、队列三个阶段、金标及回归作业快照；日志为[当前运行层验证](./verification/parser-runtime-2026-11-27.txt)和[定时验证](./verification/parser-scheduling-service-2026-11-27.txt)。较早的102/87项记录保留为历史证据。
