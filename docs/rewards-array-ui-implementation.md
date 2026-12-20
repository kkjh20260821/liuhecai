# 奖励数组读取、浏览器分页和详情展示

2026-11-27。此增量将奖励页从本地分页接口切换到源站使用的完整数组读取方式，接续[接口拆分交付](./rewards-transport-implementation.md)。

## 源依据与实现

现行发布资源中的请求构造、导入/导出链、`map` 和每页10条 `slice` 均已保存哈希及位置，见[数组协议证据](./evidence/rewards-transport-contract-2026-11-27.json)。详情的事件类型、正负金额、说明和订单字段消费来自[购买与奖励源契约](./membership-purchase-source-contract.md)。源账号的真实流水仍为空，非空展示验证使用明确的本地fixture。

- Vue只请求无 `page` 参数的 `/api/invites/rewards`，采用 `cache:no-store`。完整数组经校验后保存，翻页仅切片，不触发HTTP；刷新后的记录减少时将页码收敛到有效页。失败或畸形回执保留最后成功数组和页码。
- 支持发布资源中的 `id,entryType,title,sourceAccount,createdAt,amount,balanceAfter`；源 `amount` 的正负号决定展示方向。既有本地 `type`/绝对金额事件继续按真实事件类型显示方向，未改写原账本。数字ID转字符串并检查重复；未知余额显示“—”。
- 详情支持同样的源字段和本地字段。来源、对象、事件解释和关联订单使用返回值；仅在 `orderNo` 及公式所需金额/比例齐全时显示对应订单计算。显示回执中的返利和净成本，不在浏览器重算真实账务；缺字段不补零，不把普通钱包事件当成套餐订单。
- 到期账号的余额从独立的 `/api/invites?page=1` 账号摘要读取。余额和流水具有各自的请求、取消、超时、错误和最后成功快照；一个读取变慢或失败不阻止另一个应用。余额重试只重读余额。
- 预取受15秒取消、账号/标签代次及身份检查约束；切换账号或页面取消旧读取。续费成功后的刷新也使用数组端点，仍保留原购买回执及幂等重试。

`/api/invites/rewards-ledger` 保留为本地兼容/统计接口，奖励网页不再调用它。PHP公开数组仍返回本地钱包事件DTO，没有将本地事件伪装成源付款流水，也没有补造来源账号或订单计算字段。

## 代码

| 文件 | 内容 |
|---|---|
| `frontend/src/domain/rewards.js` | 数组/字段校验、源与本地事件显示、10条分页、余额校验、事件解释和有证据才显示的公式 |
| `frontend/src/views/RewardsView.vue` | 数组读取、本地翻页、独立余额控制器、详情消费、竞态与取消 |
| `frontend/src/rewards.css` | 详情订单计算区，窄屏换行 |
| `frontend/tests/rewards.test.js` | 重复/畸形记录、符号、精确小数、分页及缺失订单证据 |
| `frontend/tests/browser/rewards.spec.js` | 翻页无HTTP、失败刷新保留、缩短后页码收敛、源DTO详情及390px布局 |
| `frontend/tests/browser/membership-access.spec.js` | 独立读取在慢/失败时分别应用，以及旧身份迟到回执保护 |

到期访问测试修正了自身启动时序：必须先确认初始账号已加载，再触发到期检查。原先在路由身份读取完成前触发，可能没有启动待测试的身份确认，最终等待超时。生产身份切换保护没有放宽。

## 验证与运行

日志分别保存为 `docs/verification/rewards-array-ui-unit-2026-11-27.txt`、`rewards-array-ui-browser-2026-11-27.txt`、`rewards-array-ui-access-2026-11-27.txt`、`rewards-array-ui-renewal-2026-11-27.txt`、`rewards-array-ui-billing-2026-11-27.txt`、`rewards-array-ui-routes-2026-11-27.txt` 和 `rewards-array-ui-build-2026-11-27.txt`。

本轮结果：单元146/146、奖励17/17、到期钱包9/9、续费7/7、计费1/1、路由3/3、Vite194模块通过。到期专项额外证明余额读取仍在等待时流水可以先更新，以及流水失败时余额仍更新、原流水快照保留。手机详情已目视检查；源字段fixture的计算、余额卡和长账号在390px内换行。

浏览器套件共享5174/8789，顺序运行：

```powershell
Set-Location D:\liuhecai\frontend
npm test
npm run test:rewards
npm run test:membership-access
npm run test:membership-renewal
npm run test:billing
npm run test:site-inventory
npm run build
```

源字段详情手机fixture截图为 `docs/verification/local-source-reward-detail-mobile-2026-11-27.png`。它只验证前端消费和布局，不是源站真实交易截图。

## 发布边界

此增量没有PHP、DDL或业务数据迁移。后端须已包含上一轮的完整数组端点；更新整个前端dist即可，日常5180开发预览直接加载当前Vue代码，不需要再次重启8896。保留原有JSON/MySQL状态，不运行seed。

日常预览回读的两个模块均包含当前数组/独立余额代码，奖励Vue不含元数据端点调用；37个非认证状态键与重启备份逐项一致，仍为28单/12业务员/2反馈。证据见[当前预览模块与数据核验](./verification/rewards-array-ui-preview-2026-11-27.json)。22条业务路由的最新首屏读取记录无页面异常；对照为源独有8、本地独有5、共有schema差异17，见[运行差异](./evidence/live-local-api-diff-2026-11-27.json)。此计数只是初始化采样，不作为全站等价证明。

源站管理员/财务成功会话、非空奖励值及实际支付/结算写回仍没有运行证据。客户端详情消费方式已实现，不能据此宣称源服务端账务语义相同。
