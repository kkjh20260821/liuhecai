# 数据中心权益与来源入口契约

2026-11-28，编码前记录。基于已有 HomeView 发布资源的 `SALESPERSON_VIEW` / `FREQUENCY_RANK` 分支、原始金额大于零可查看来源的分支，以及当前真实 webman 读模型。

问题：DataCenterService 对没有次数排行权益的账号删除 `betCount`，仍返回 `amount`、`averageOdds`、`hasSource`。本地 DataCenterTable 与父页面却用 `betCount` 决定赔率和来源入口，导致已录金额非零但无法追溯原单；次数和业务员筛选控件也始终显示。

本轮只修网页：来源及赔率依据原始非零金额；次数入口以当前账号权益和快照 `frequencyAvailable` 为准，无权益时不显示次数字段，已选次数遇权益失效回金额；业务员筛选只在 SALESPERSON_VIEW 权益存在时显示，失效清空已选范围及迟到请求。后端仍是实际权限边界，不放宽服务校验，不更改投注金额、配置快照、结算、补货或DDL。

先用独立 dashboard-access fixture 的真实绑定权益复现：无 SALESPERSON_VIEW 的合法套餐，网页不应显示业务员筛选，直接指定人员的后端请求仍403。FREQUENCY_RANK是当前新套餐必选项，首个同时删去该项的fixture被正确拒绝，不能把它当合法购买。省略次数字段的浏览器分支改用真实快照的明确受控投影：只去掉betCount/itemCount并标记frequencyAvailable=false，保留实际13.00元/48赔率/hasSource和真实来源接口13单；网页须能打开10+3分页。再验证八类单项/组合来源、0金额无入口、次数状态恢复与同账号业务员权益撤销的范围保护。受控投影不冒充源站角色或成功购买记录。使用独立8789/5174，日常8896不写业务。

最大亏损前端公式已有独立对照；后端预计输赢仍缺非零源样本，本轮不凭空填入。REA CLI已对留存HomeView做静态图分析，完整Evidence在 docs/verification/dashboard-rea-analysis-20261128.json；它只证明留存客户端结构，不能代替实时服务端账务证据。
