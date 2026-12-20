# 业务员侧栏结算：源证据与实现约定

2026-11-28。网页端，延续用户重点“如何下注、如何结算”。发现已交付结算任务后，共享侧栏仍固定“结 —”；本模块补齐源接口形状及实时回读。

## 证据

- 当前留存发布资源`docs/evidence/live-assets-2026-11-27/SalesSidebar-BUFT9Ldm.js`：`GET /api/bets/settlements?lotteryCode=...&issueNumber=...`，数组行消费email、settlement；`/api/bets/updates`接收settlement-changed后重读。
- `docs/evidence/sidebar-contract-audit.json`留存原金额格式和提示：正数`结 +460.40`，负数`结 -9.60`，零`结 0.00`；失败保留上次已验证值加“· 未更新”，无历史值则暂不可用；加载、连接状态与彩种/期号均有提示。
- 源客户端按账号、彩种、期号和人员集合缓存，最多8个范围，旧请求取消，失败最多5次退避重读，隐藏页面暂停请求，恢复可见/在线重新读取。
- [源运行摘要](evidence/live-settlements-summary-2026-11-27.json)只证明九行有限零值；非空汇总公式、金额视角及微信范围没有运行成功证据。
- 使用reverse-engineer-anything的现有REA CLI对单份发布脚本做惰性静态分析，未执行脚本。[证据摘要](verification/sidebar-settlement-rea-20261128.json)保留资源/原始输出SHA-256、证据ID、限制和关键片段。首次输出因D盘空间不足中断，成功重跑输出保留于C盘。

## 本地接口

只接受GET和lotteryCode、issueNumber两个查询字段；香港兼容HONG_KONG，规范回执为HONGKONG。必须为授权账号当前期，旧期409，未知参数/无效期号422，匿名401，写方法405；成功响应no-store。

数组保留email、settlement，并增加salespersonId、lotteryCode、issueNumber、status、orderCount、pendingOrderCount和scope。本地资料未绑定独立email时，email字段使用稳定的`salesperson:<id>`键，不伪造邮件地址；本地Vue按salespersonId关联。管理员email来自当前账号身份。非空源端没有证据，不声称本地新增字段是源协议必填项。

当前有效业务员包含管理员；删除人员不展示。订单必须属于当前账号、当前彩种和期号，排除软删除；先应用账号套餐的全局订单查看窗口，再按业务员分组，不能逐人重置额度。仅有开奖/数据中心权限的共享侧栏用户可读摘要及无内容通知，不能据此读取原订单列表；无业务模块权限仍403。

金额不按当前赔率重新计算：读取`OrderDisplayProjection`对原单已保存字段的严格投影。无订单为EMPTY和0.00；只要组内尚有非SETTLED原单则PENDING和null；全部已结算且字段完整才返回SETTLED和精确有符号金额；缺少财务字段为INCOMPLETE和null。这里金额为已交付参考结算的玩家净额，不声称等于源端资金视角。

本地状态源仍是账号业务快照，MySQL规范表按现有事务镜像，不新增DDL。现有001–023、81表不变。scope明确includesRemoteWechat=false/sourceFormulaProven=false；源提示中的两地当前期微信记录尚未取得非空证据，本模块不合成远程微信账或将其归零。

## 网页回读

采用源脚本的正负格式、最多8范围缓存、5次退避、10秒超时、可见性恢复和通知失效后重读。PENDING本地扩展显示“结 待结算”，不把未知数显示为零；失败保留同账号同彩种同一期上次值并标记未更新。切换账号清空旧缓存，切换彩种取消旧请求，迟到响应不得覆盖当前范围。金额用BigInt按分格式化，保留超过JavaScript安全整数范围的精确值。

仅通知变更，不在SSE里传账号业务内容；通知不会直接改金额。结算COMPLETED和撤销后，浏览器重新GET权威金额，显示已保存结果或待结算。
