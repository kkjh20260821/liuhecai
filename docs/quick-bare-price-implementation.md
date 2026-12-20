# 省略计价词的特码报价交付

2026-11-28。依据[编码前契约](quick-bare-price-contract.md)，修正会影响实际本金的解析差异。先取得26条源站只读响应；本轮逐项对照24条范围内trace及1条preview，保留1条平码生肖别名的独立缺口。没有向源站提交任务、订单或配置，采样会话均已退出。

| 原文 | 本轮确认的金额 |
|---|---|
| `特码红波10`、`红波10`、`特码红波10元` | 红波17条明细合计10元 |
| `特码红波各10` | 每个号码10元，合计170元 |
| `特码红波蓝波10` | 两集合按原顺序共33条，合计10元 |
| `特码红波10蓝波20` | 红波共10元，蓝波共20元，合计30元 |
| `特码红波10 蓝波各20` | 红波共10元，蓝波每号码20元，合计330元 |
| `特码01 02 10`、`特码01 02 10元` | 两条各5元，合计10元 |
| `平码01 02 10` | 两条各10元，合计20元 |
| `特码红波01各10` | 仅确认前段红波共1元；后段待核，整单不保存 |
| `特码红波10.01` | 源站确认前段共10元，尾段01未定价；整单不保存，不能当10.01元 |

`QuickPropertySelection.php`增加前缀读取模式，复用已发布集合、最长名称及停用检查。`QuickParser.php`从同一属性读取结果识别整数包价及相邻多组，再复用原计价解析器处理后续显式报价。没有“各/包”等词的已验证特码报价按PACKAGE_TOTAL；平码数字保留EACH_NUMBER。每个集合或整池仍按整数分、原顺序分摊，重复号码不去重，保留5000注上限。

未完成尾段有明确原文范围及诊断token；`QuickTraceService.php`保留已确认部分、INVALID_SELECTION_GROUP及源警告类型，给出AMBIGUOUS和saveable=false。严格preview、队列和原文修改均拒绝这种完整原文，不能将尾段标成附言绕过。没有用trace显示的部分金额直接入单。

当前解析身份为 `literal-mapped-runtime-20261128-v13`，preview/trace为v16。旧预览及排队任务必须重新核对，不自动获得包总额语义；既有订单及结算回执不重算。无新增DDL，仍为迁移001–025、84表。

在 `D:\liuhecai` 执行服务和持久化验证：

```powershell
php backend/scripts/quick-bare-price-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite bare-price
```

服务164项通过，包括源站状态/总额/注数/规范命令/选择结构/范围/警告、真实队列、幂等及原文修改、修改后10元本金结算、停用映射、旧v12任务失效和附言不可豁免。独立MySQL13项通过，覆盖独立连接回读、重启幂等、第二条明细写故障后整笔回滚及相同请求重试、部分识别不入单。MySQL使用新建validation库和33307端口，验证后已停机。

网页专项在 `D:\liuhecai\frontend` 顺序执行，独占5174/8789：

```powershell
npm run test:quick -- --reporter=line
npm test
npm run build
```

新增真实网页测试贯通33条30元落单→手机查看1元已确认部分和待核尾段→原文修改为两条各5元→七球试算本金10元、命中1注、派奖235元。写入使用隔离fixture。[手机解析截图](verification/local-bare-price-review-mobile-20261128.png)已人工检查。全套快捷网页25/25、单元178/178、211模块构建通过；相关属性/中文金额/连续号码/计价范围/包额/复式/附言/队列/trace/规则运行/结算回执专项均通过，详见[机器汇总](verification/bare-price-summary-20261128.json)。

当前5180→8896已更新到v13。升级前确认所有账号快捷/OCR、结算、删除、回归和统计任务空闲，备份JSON及SecurityStore或MySQL，成套发布PHP和前端dist后重启webman，不运行seed。此次备份及进程身份见[重启回执](verification/bare-price-preview-restart-20261128.json)。

```powershell
# 此命令仅调用认证、只读preview/trace，不提交下注或后台任务
python tools/verification/verify-bare-price-preview.py
node tools/verification/verify-local-stack.mjs
```

日常预览已回读10/30/10/170/20元五种报价及两类待核尾段；37个业务键摘要、28单/12业务员/2反馈保持。回退恢复配套PHP与dist、排空任务后重启，不覆盖日常业务数据；旧解析缓存必须重新核验。

剩余边界：本轮原有`平码鼠10`的源生肖别名缺口已由[平码选号交付](quick-pingma-selector-implementation.md)接通；解释token DTO及所有省略报价语法不宣称完全等价。源小额分摊可出现CONFIRMED但0注，本地继续拒绝0元明细。源非零结算账本、后台成功写回及完整网站等价仍未证明。
