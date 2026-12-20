# 显式复式声明与组合池契约

2026-11-27，先保存源端试算再编码；追加的late-boundaries用于细化中途声明的拒绝边界。四份独立会话的preview/trace共28条样例，仅计算、没有源端任务或订单写入；采集器在finally注销。证据为quick-compound-live、quick-compound-followup-live、quick-compound-boundaries-live和quick-compound-late-boundaries-live-20261127.json，均位于docs/evidence。

## 已证实行为

- 三中三四码未声明时4注40元但状态AMBIGUOUS；声明复式或复试后同金额为CONFIRMED。
- 声明可在玩法前、玩法后、选号后及独立标题出现。新玩法重置声明；同一玩法的后续金额块与行可继承。每块独立组池，不跨价格块组合。
- 显式池即使恰好达到玩法位数，trace仍保留扁平池选择项；规范命令一池一条。胆拖仍保留bankers/drags并逐组合生成命令。
- 组合池重复项保留在selectors及原文范围，计算/入单只使用第一次，重复位置产生COMPOUND_POOL_DUPLICATE_REMOVED。未声明池去重后仍保持AMBIGUOUS。
- 前置声明共享多个金额块时，每块保留共享玩法、首末选择、金额、声明和计价词的contextEvidence；后置声明共享多个金额块时，仅补声明的上下文范围。源范围可以重叠，不强制裁成互斥片段。
- 第一金额块没有声明而在第二金额块中才插入复式，源preview拒绝；trace保留诊断子句，但整单执行为0、UNSUPPORTED，不能让前半单入库。
- 中途声明的诊断有细分：前一块是已确认固定组或已声明池时，trace保留前块的暂可执行金额，后一块作为INVALID_SELECTION_GROUP，整单AMBIGUOUS且不可保存。前块是未声明超位数池时，后块超位数的诊断导致整单UNSUPPORTED、执行0；相邻行也按该边界处理。
- 单号玩法中的复式声明不被当成噪音；源trace为UNSUPPORTED、金额0，保留INVALID_SELECTION_GROUP。
- 源端把独立“不要复式”也作为可用于后文的声明标题，并非取消语义；位于末尾时不追溯确认前面的隐式池。这是实测行为，不按自然语言反向推定。

## 本地实施边界

在实际消费的语法位置识别声明，保留原文UTF-16证据；不使用全原文出现词即确认的判断。preview、trace、队列与原文修改复用同一选择/金额计划。声明不能绕过玩法权限、组合数量、金额精度、胆拖重叠检查或未决片段门禁。升级引擎身份，避免旧任务获取新语义。

本轮是已观察的基础文法，不推断POOL_MARKER等配置类别的任意resultType/条件DSL。源端真实落单、结算和管理写回依旧需要独立证据。

源trace对生肖连、尾连使用ER_XIAO_LIAN/ER_WEI_LIAN等显示代码；正式订单/表单继续采用XIAO_LIAN_2/WEI_LIAN_2等既有业务代码。仅在trace投影边界转换，不能全局替换数据库主键。
