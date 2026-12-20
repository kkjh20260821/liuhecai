# 网页下注操作附言交付

2026-11-28。按[编码前契约](quick-entry-note-contract.md)接通源站实际支持的字面“不要”：网页预览、解析过程、持久队列和原单修改使用同一份语义及原文映射。新增功能不需要改变现有Vue控件；解析过程页继续显示归一编辑、确认条目及整单是否可执行。

## 已证明的输入规则

| 原文 | 源站与本地结果 |
|---|---|
| `特码01各10不要02各20` | 两笔独立价格，共30元 |
| `特码01各10不要01各20` | 同号码两笔价格仍保留，共30元 |
| `特码01不要02各10` | 01、02各10元，共20元；“不要”不表示排除 |
| `不要`作为前缀/后缀/独立行 | 在已证明上下文作附言，不产生投注 |
| `不要复式`换行后接`三中三01 02 03 04各10` | 仍为明确复式，四注40元 |
| `特码01 02不要02各10` | 识别条目可供核对，但整单拒绝、执行金额0 |
| `特码01各10不要02` | 缺少独立完整价格，拒绝，不能把02借作新金额 |
| `特码01至05除03各10` | “除”没有取得可执行排除语义，拒绝 |

前缀/后缀附言不改变原选择组的重复计价，完整价格块之间也不去重。同一选择组含重复项、附言位于选择之间时，保留诊断条目但取消全部执行命令，`saveable=false`。条目显示“已确认”并不代表整单可写入，必须同时核对整单执行状态。

## 代码与映射

`backend/app/support/QuickEntryNotes.php`定位MappedText中的字面附言，在不移动映射字节偏移的情况下处理显式玩法/地区重启，并核对选号/金额边界。仅在同一选择组的附言与重复项发生关联、或附言落在不完整内容中时拒绝；不按中文自然含义自行减去号码。

`ParserRuleRuntime.php`在已配置拒绝/复核策略检查后，将“不要”作两个空格归一，类型为 `CONFIRMED_MANUAL_ENTRY_NOTE`，随后执行范围展开。`QuickParser.php`消费同一文档生成真正入单明细；`QuickTraceService.php`输出相同选择、命令和整单拒绝状态，不能从展示结果绕过写入检查。

源站有展示差异：直接成功的非重复选择内附言、前后完整条目之间的独立附言行，`normalizedText`仍保留“不要”，但normalizationEdits记录两个空格；其他已观察路径展示替换后的空格。本地保留该区别，实际解析始终使用有效归一文本。原始UTF-16位置、范围扩展、中文金额、复式声明均来自MappedText；历史原文从不被改写。

当前解析身份：`literal-mapped-runtime-20261128-v11`，preview/trace分别v14。旧预览、排队任务和统计解析缓存因身份变化重新核对，不自动套用新语义。无新DDL，迁移001–025仍84表；既有结算回执不重算。

## 复现命令

```powershell
Set-Location D:\liuhecai
php backend/scripts/quick-entry-note-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite entry-note
Set-Location frontend
npm run test:quick -- --reporter=line
npm test
```

源响应位于 `docs/evidence/quick-{exclusion-observation,entry-note-observation,entry-note-boundaries,entry-note-followup,entry-note-duplicates}-live-20261128.json`，共27条，包含有效、拒绝与对照。重新采集沿用 `tools/research/probe_quick_preview.mjs`，从临时进程环境读取凭据；每个inputs文件对应同名研究JSON，不覆盖已保存证据。仅入口、登录、当前期、preview、trace与退出，无源站任务/订单/规则写入。

服务138项通过：源金额/执行状态、命令、归一编辑、选择原文范围、真实持久任务、原单修改、幂等回执、旧任务失效和先行REJECT/REVIEW规则。MySQL13项通过：原文及新解析身份、关系明细精确价格、独立连接、重开回执、第二明细故障回滚、失败后原请求重试、修改审计唯一及非法原文不落单。所有写入均使用独立fixture。

连续选号161、复式143、中文金额170、规则运行109及当期原单统计36项回归通过；单元175/175通过。本模块无前端生产代码变化，沿用已验证的211模块前端构建。完整快捷网页22/22通过；最终原文范围修正后，新增流程单项复验1/1通过。数据中心已保存结算38项回归通过。当前预览已部署v11，37个业务键摘要与28单/12业务员/2反馈保持；结果以[机器摘要](verification/entry-note-summary-20261128.json)为准。

## 升级与回退

先确认各账号快捷/OCR以及结算、清理、回归和统计作业空闲，备份JSON及SecurityStore或MySQL，再重启webman。无需重新seed、无需额外迁移，前端可沿用现有完整dist。当前本地预览地址为 <http://127.0.0.1:5180>，API <http://127.0.0.1:8896/health>。

升级后的只读复验命令为 `python tools/verification/verify-entry-note-preview.py`；首次升级前用 `--capture-baseline`记录日常摘要。它只调用认证、preview/trace并退出，不提交任务、下注、结算或统计。回退同样先排空任务再还原上一版代码并重启，保留业务数据；旧任务需要人工重新预览。不要用隔离MySQL脚本或fixture重建已有日常库。

本模块不支持任意操作附言词，不扩大排除DSL或资金语义。源非零结算、源管理身份成功写回及全站等价继续未证明。
