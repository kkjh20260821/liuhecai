# 快捷录单操作附言：编码前契约

2026-11-28。先取得源站27条preview/trace响应，仅登录、读取、计算、退出，没有入队、提交订单或更改配置。采集文件为 `quick-exclusion-observation`、`quick-entry-note-observation`、`quick-entry-note-boundaries`、`quick-entry-note-followup`、`quick-entry-note-duplicates`，均在 `docs/evidence/*-live-20261128.json`；账户凭据仅在临时进程环境使用。

已证明：“除03”不是已支持的排除语法；“不要”被规范为两个空格，编辑类型 `CONFIRMED_MANUAL_ENTRY_NOTE`，并不减去或取消后面的投注。前缀、后缀、独立行及完整价格块之间可用。`特码01各10不要02各20`为两注30元；`特码01不要02各10`为两注20元；`不要复式`仍声明复式，不表示取消。

同一选择组中含重复号码且附言位于选择之间时，trace显示识别内容但整单UNSUPPORTED、无可执行命令、总额0，并附 `EXPLICIT_REJECTION`。前后独立金额块可重复同一号码，附言在完整选择组之外也不改变其重复计价。`特码01各10不要02`及没有完整金额的选择均不可执行，不能借用孤立数字当金额。源preview已明确对缺失右价格返回 `QUICK_BET_NEW_UNSUPPORTED`。

实现仅覆盖已观察的字面“不要”，与共用MappedText、原文UTF-16范围、玩法/地区继承、范围展开、复式和精确金额相接；不开放任意附言词或推断排除DSL。后端预览、trace、队列、原单修改必须使用同一语义和新解析身份，旧排队任务不能悄然获得新语义。保持已配置REJECT/REVIEW规则先执行，不让附言归一隐藏拒绝词。

验收须比较源27条响应的可执行状态、金额、命令、归一编辑和选号原文范围，执行本地隔离落单→回读→修改→重试、非法输入不入账、旧任务失效，并验证关系SQL事务和网页流程。日常预览只作preview/trace检查，不提交业务写入；37业务键与28单/12业务员/2反馈保持。无新增DDL。
