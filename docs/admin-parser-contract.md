# 解析规则工作台：编码前范围与验收契约

2026-11-25。先完成本清单，再进行本模块生产代码实现。全站索引见 `site-inventory.md`；本模块完成不等于全站完成。

## 证据与边界

- 当前原站入口和后台 JS/CSS 与已保存资源逐字节一致，见 `evidence/admin-parser-live-assets.json`。
- `AdminParserRulesView`、407 条作用域 CSS、41 个 category 的字段审计见 `evidence/admin-parser-fields-audit.md`、`admin-parser-component.txt`。
- 源业务会话仍可只读使用，但没有有效源管理员身份。保存资源在 localhost 的合成接口重放仅证明组件如何渲染、请求和交互，不能证明源后台数据和执行语义。
- 完整条件 DSL、两个动态 targets 列表、优先级冲突政策、复杂修复规则的源后端行为未知。本地实现必须显式列出支持能力，禁止忽略启用但不支持的配置后报告通过。

## 页面结构与交互

同一个后台内嵌页面有 13 个菜单，不是 13 个独立 URL：

| 菜单 | 内容与交互 |
| --- | --- |
| 彩种与年份 | MACAU 固定彩种、业务年度/生肖、草稿年度/生肖、来源是否已保存、同步快照、跳转生肖配置 |
| 生肖号码表 | 12 组 01–49 号码、启用状态；只读，统一同步到草稿 |
| 波色号码表 | 红蓝绿号码、启用状态；只读，统一同步到草稿 |
| 快捷条件号码表 | 八类条件卡片、新建/编辑、号码和别名、排序/启用；保存只改变草稿 |
| 玩法与别名 | 7 类规则，列表点击编辑、新建、名称/别名/结果/条件/优先级/启用/生效时间/说明 |
| 金额作用域 | 8 类规则，同一编辑器；特定类别有专用结果类型 |
| 地区与共享标题 | REGION_ALIAS、REGION_TITLE |
| 分隔符和噪声词 | 13 类，包括 REVIEW_WORD、REJECT_WORD；确认/拒绝词有固定状态结果 |
| 特殊业务规则 | 11 类，包括条件、包额、拖码和上下文策略 |
| 规则试算区 | 相同原文分别按发布/草稿解析；展示金额、注数、状态、来源范围、差异与命中规则；可确认当前解析为金标 |
| 金标测试案例 | 新建/编辑、预期状态/块/注/金额、暂定/停用、分类/关键词/结果过滤、运行、诊断修复方案 |
| 版本发布 | 基础快照状态、金标结果、显式发布、不可变历史、原因至少 5 字的回滚 |
| 操作日志 | 版本、摘要、动作、操作人、时间、IP、对象类型 |

41 类及全部字段以字段审计为准。保留源布局：顶部横向工作台标题/版本；左侧菜单、右侧内容；号码卡、规则列表和内嵌编辑器；桌面/390px 验收。源码未证实的服务策略用本地设计明确标注。

## HTTP 合同

全部接口位于 `/api/admin/parser-rules`，本地仅 SUPER_ADMIN；不可向普通业务身份开放草稿 override。返回沿用 `{code,data,message}`。

| 方法/相对路径 | 功能 |
| --- | --- |
| GET / | published、draft、history、rules、动态 targets、本地能力 diagnostics |
| GET /mappings | 业务来源年度与快照状态、生肖/波色/快捷条件集合 |
| GET /audit | 操作日志数组 |
| POST /reference-snapshots/sync | 复制业务年度生肖/波色到草稿，不修改业务生肖配置 |
| PUT /mappings/number-sets | propertyKey、displayName、category、numbers、aliases、displayOrder、enabled |
| POST /rules；PUT /rules/{id} | name、category、aliases、conditionJson、resultType、amountScope、priority、enabled、effectiveTime、description |
| POST /tryout?sourceTable=true | `{sourceText}` → oldVersion、newVersion、differences、affectedRules；可直接返回原文字符串 |
| POST /gold-tests；GET /gold-tests/cases | 运行金标；读取案例 |
| POST /gold-tests/cases；PUT /gold-tests/cases/{id} | caseKey、category、sourceText、expectedStatus、expectedBlocks、expectedBets、expectedTotal、provisional、enabled、sourceReference |
| POST /gold-tests/cases/confirm-parsed | 将当前可完整确认的草稿解析保存为案例；不改变规则 |
| POST /gold-tests/cases/{id}/repair-plan | 当前/预期/拟议结果与证据；不能用“修改预期值”伪造修复 |
| POST /gold-tests/cases/{id}/repair-plan/apply | 只允许有可执行、重新验证证据的草稿修复；未知方案明确拒绝 |
| POST /publish | `{force:false,reason:""}`；全通过、非空正式金标且基础快照一致才能发布；不提供无证据强制绕过 |
| POST /versions/{id}/rollback?reason=... | 回滚到历史快照，保留历史，增加发布代次 |

本地所有改变状态的接口额外要求 `expectedRevision`、`requestId`。服务端事务内校验版本、写状态/日志/幂等回执；同 requestId 同 payload 重试返回原结果，不重复发布。草稿修改、案例修改都使旧金标失效。客户端保留未保存编辑、阻止提交中离开，未知结果使用相同 requestId 重试。

## 运行层与持久化设计

新根键 `parserRuleConfig` 保存在当前实际使用的 `app_state`（JSON 文件或 MySQL 单行事务），不是假装已有独立任务 SQL mirror。结构：`revision, generation, published, draft, history, goldCases, goldRevision, goldRun, audit, receipts`。

Snapshot：`id,versionNo,name,status,lotteryYear,yearZodiac,rules[],numberSetMappings[],reference`。reference 保存 `{year,yearZodiac,zodiacRevision,zodiacMappings,waveMappings,numberSets,hash}`；`numberSets` 为年度基础快捷条件。snapshotHash 根据规则/集合/基准内容计算，排除状态时间等展示字段。已发布快照与历史不能原地编辑。

统一接口由 `ParserRuleConfig` 提供：

```text
get(state): config（未持久化时确定性生成，读接口不写入）
reference(state): reference
hash(snapshot): sha256 内容身份
identity(state): {generation,snapshotHash,engineVersion}
published(state): snapshot
withSnapshot(state,snapshot): 内部试算 state 副本（HTTP 输入不能设置）
```

`ParserRuleRuntime` 提供 `diagnostics(snapshot): []` 能力检查。仅对已有明确解释的字面别名/标记和号码集合开放运行；检查具体目标、条件、时间、冲突，不能因为 category 名称已知就默认全部支持。复杂类别可保存停用草稿；启用不支持项使草稿试算 BLOCKED、金标不可发布。其余 41 类的执行等价仍列为未完成范围。

统一解析流为：发布配置 → 带原文映射的文本 → QuickParser 的解析段/selector 来源 → QuickTrace 的显示结果。变长替换、链式替换、CRLF、全角数字必须保留原文 UTF-16 区间；不得在归一化文本 offset 上冒充原文位置。trace 消费 parser 来源，不再独立猜测 selector。

发布代次 generation 单调递增（回滚也增），与 snapshotHash、engineVersion 一起进入 previewCheck、traceCheck、排队任务及订单配置快照。发布后旧预览/任务失效，回滚后也不能重新有效。AccountStore 只读注入发布配置，不加入业务可写 KEYS。所有直接解析写路径（含插入订单、复核、任务）受同一规则与不确定状态限制。旧订单配置保持原值。

## 验收步骤

1. 新草稿规则在草稿试算有效，正式预览不变；原文映射和金额可逐项检查。
2. 保存/运行金标，验证状态/块/注/金额四项；修改草稿/案例/年度来源使旧结果失效；未支持项不能被忽略。
3. 普通发布后业务预览按新快照执行；已有预览/队列失败且不记账；回滚后新请求恢复旧结果但旧请求仍无效。
4. 确认解析仅保存金标；诊断与修复不修改生产、资金或订单。
5. 验证权限、严格输入、幂等重试、版本冲突、锁内原子提交、失败回滚、账户隔离。
6. 已有预览/trace/包额/任务/修改/生肖回归通过；专项服务、HTTP、浏览器与桌面/手机截图检查。
7. 日常预览更新前锁读备份，更新后只登录/GET/退出，并核对原订单/业务员/反馈等业务键逐内容保持。

仍未知：源后台非空 DTO、全部规则 DSL 和复杂类别真实执行、自动修复策略、强制发布政策及源端并发保护。不得将本地成功记录为源端成功。
