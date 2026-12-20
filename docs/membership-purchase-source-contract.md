# 钱包套餐购买源站契约

更新：2026-11-25。本轮补查仅以源站现有会话做只读页面核对，并解析已保存的发布资源与历史运行证据；没有执行付款、注册、转账、退款或修改应用代码。重点串起本人续费、直属代付、报价与提交、奖励流水、订阅订单及后台会员套餐调整。现有报价实现和本地财务规则不作为源站证据。

证据包：[membership-purchase-source-audit.json](/D:/liuhecai/docs/evidence/membership-purchase-source-audit.json)。下文 `I/H/U/A/S` 编号均对应其中的原文切片；偏移为零起始 UTF-16 `[start,end)`。共 7 个发布资源、67 个切片和 13 条已核对的 import/export 绑定，不是新的 REA 运行证据。

## 结论与证据等级

| 问题 | 当前结论 | 等级与限制 |
|---|---|---|
| 报价是否锁价 | 已保存报价没有 `quoteId`；提交调用不携带报价 ID、报价金额或目录版本 | 已观察响应 + 静态。不能排除服务端按会话缓存报价，也不能证明按提交时价格重算 |
| 本人/直属如何提交 | 本人 `POST /api/invites/self/renew`，直属 `POST /api/invites/{id}/renew`；两者 body 都只有 `{planCode}` | 静态 H03/H04、I04。未执行源站付款 |
| 谁的钱包支付 | 两种弹窗均使用当前登录账号的 `walletAmount`；本人显示消费返利，直属显示父子差额返佣 | 静态 I19/I20/I29。源服务端实际扣款账户及返利入账对象尚无写入 trace |
| 成功后刷新什么 | 先消费提交返回值并显示成功，再刷新账号/钱包和奖励流水；本人另刷新 `/api/auth/me` 及返利组织 | 静态 I04/I05/I07、U02。没有直接刷新订阅页面 |
| 退款/撤销是否存在 | 在本轮限定页面、API 包装器与后台资源中，未定位到套餐订单关联的退款或撤销操作 | 有界静态检索；`REFUNDED/CANCELLED` 标签不证明操作能力，后台通用下分也不等于退款 |
| 后台套餐调整 | `PUT /api/admin/members/{id}/membership`，body `{planCode,reason}`；预览扣完整套餐价 | 静态 A01–A13。31 天和同事务只见于 UI 文案，不能当作已验证的数据库行为 |

## 已观察的运行边界

复用 [membership-runtime-20261124.json](/D:/liuhecai/docs/evidence/membership-runtime-20261124.json) 中 5 项只读响应，采集时刻为 2026-11-24 15:49 UTC。成功 envelope 为 `{code:"0",message:"success",data:...}`，其中 `code` 是字符串。

| 响应 | 已确认值 |
|---|---|
| `/api/invites/plans` | 裸数组；TRIAL 0 元/3 天，正式 BASIC 399、PROFESSIONAL 888、ENTERPRISE 1888、CUSTOM 2888、LEVEL_6 3888、LEVEL_7 8888 元，正式套餐均 31 天 |
| `/api/account/membership` | 当前 ENTERPRISE/专业版、PAID；到期 `2026-11-29T10:51:21.541846Z`，remainingDays 5，rankingLimit 1888，todayOrders 0 |
| 本人 ENTERPRISE quote | RENEWAL；planPrice/paymentAmount/netCost 1888，creditAmount/rewardAmount 0；到期 `2026-12-30T10:51:21.541846Z` |
| 本人 CUSTOM quote | UPGRADE；planPrice 2888，creditAmount 291.9，paymentAmount/netCost 2596.1，rewardAmount 0；到期 `2026-12-25T23:49:35.8306148+08:00` |
| 本人 BASIC quote | HTTP 409，`MEMBERSHIP_DOWNGRADE_NOT_ALLOWED`；有效期内不能买低价套餐 |

quote 的已观察字段为 `action,currentPlanCode,currentPlanName,targetPlanCode,targetPlanName,planPrice,creditAmount,paymentAmount,rewardAmount,netCost,expiresAt`。这个样本能证明当时报价输出；无法确定剩余权益抵扣的一般公式、舍入点、多期累计、原购价与当前目录价的选取、非零返利、过期/试用报价或并发改价规则。

97–100 页面记录确认：本人续费初始不选套餐，当前有效专业版只显示专业/企业/至尊/定制四档；手机账号列表隐藏入口，桌面打开后缩窄可以查看弹窗。原账号没有可用直属和非零奖励流水样本。资源和截图散列见 [membership-renewal-index.json](/D:/liuhecai/docs/evidence/membership-renewal-index.json)。

## 本人及直属购买流程

```mermaid
flowchart TD
  A[账号行：续费] --> B[选择套餐]
  B --> C[GET 本人或直属 renewal-quote]
  C --> D[显示实付、抵扣、返利、净成本与到期]
  D --> E[POST 本人或直属 renew：仅 planCode]
  E --> F[读取提交返回并显示成功]
  F --> G[刷新 invites 与 rewards]
  G --> H{本人续费}
  H -->|是| I[刷新 auth/me 与 rebates]
```

账号行数据来自 `GET /api/invites?keyword=`；`ownAccount` 被标记 `isSelf=true` 并放在 `invites` 前面。客户端把源字段 `version` 映射为行的 `planCode`，还消费 `id,account,displayName,invitedAt,remark,status,expiresAt,rewardRate`。当前账号过期时仍可点本人续费，直属行显示“账号到期后不可代续”，判断依据是当前身份 `trialExpired`。这是前端入口限制，不是已证实的接口鉴权规则。（I06、I21、I27）

续费候选为 active 且非 TRIAL 的目录，按 `sortOrder` 再按 `price` 排序。目标处于 PAID 且 `rawExpiresAt > Date.now()` 时，只保留同 code 或价格更高的套餐；若当前 code 找不到，则回退显示所有正式档。续费候选没有使用注册区的可用权限过滤。目录映射额外并入 `IMAGE_BET,FREQUENCY_RANK,ADMIN_REPLENISHMENT` 三个显示权限，这不能证明后端实际赋权。（I08/I17/I18/I24/I25）

点击续费清空当前选择、quote 和错误。选择套餐后发出以下只读请求；编码只用于 `planCode`，目标 ID 来源于账号行。（I01–I03、H05/H06）

```http
GET /api/invites/self/renewal-quote?planCode=ENTERPRISE
GET /api/invites/{inviteId}/renewal-quote?planCode=ENTERPRISE
```

组件用递增序号拒收旧套餐报价；关闭弹层使旧 quote 失效。没有报价 TTL、报价到期展示、提交前重取报价或向服务器回传 quote 内容。确认按钮在未选套餐、无 quote、余额不足、正在提交或正在报价时禁用；余额比较是 `walletAmount >= paymentAmount`，不是与 `netCost` 比较。（I02/I03/I20/I29）

```http
POST /api/invites/self/renew
Content-Type: application/json

{"planCode":"ENTERPRISE"}
```

直属请求仅将路径换成 `/api/invites/{inviteId}/renew`，body 不变。当前发布调用与通用 transport 没有注入支付幂等键；transport 添加账号槽位、trace 和页面头，并带 cookie。trace ID 用于请求诊断，源代码没有把它定义成支付幂等键。`fr` 只防组件内同时触发，不足以证明重试、刷新或多标签页幂等。（I04、H03/H04、U01）

通用 transport 仅在 HTTP 成功且 `code === "0"` 时返回 `data`。续费函数把返回 data 赋给成功弹窗并关闭原弹层；它没有核验返回账号/套餐是否与提交目标一致。失败时保留续费弹窗错误，并出现约 3 秒提示；代码没有将网络结果不明与明确拒绝分开。本地可加强结果核对和幂等，但不能描述为源端已实现。（I04、U01）

成功弹窗消费的完整字段集合只有：`account,action,creditAmount,planPrice,paymentAmount,expiresAt,rewardAmount,walletAmount`。其中 `action === "UPGRADE"` 改变标题和文案；creditAmount>0 才显示原价、抵扣、实付；总是显示新到期、返利已到账和当前可用奖励。客户端未消费 commit 的 `orderNo` 或支付状态字段；这不意味着服务端一定不返回其他字段。（I29）

## 金额、返利对象与成功刷新

| 项目 | 客户端展示/计算 | 证据边界 |
|---|---|---|
| 本人消费返利比例 | 目标账号 `rewardRate` | 比例文字来自账号列表，金额来自 quote |
| 直属差额比例 | `max(0, currentRewardRate - target.rewardRate)` | 当前比例也可能由 `/api/invites/rebates` 的 ownRate 刷新；非零差额未运行验证 |
| 原价/抵扣/实付 | quote `planPrice/creditAmount/paymentAmount` | 前端没有自行重算 |
| 返利/净成本 | quote `rewardAmount/netCost` | 不能仅从字段名推成已证服务端公式 |
| 计算说明 | 升级“旧套餐剩余价值已按剩余时间抵扣；返利按实际补差价计算”；其他“返利按奖励钱包实际支付金额计算” | 源 UI 声明，无非零财务样本 |
| 日期 | 本页 `toLocaleString('zh-CN',{hour12:false})` | 使用浏览器时区；订阅页另显式使用 Asia/Shanghai，二者不同 |

POST 包装器成功后先派发 `dafuhao:reward-wallet-changed`。邀请页同时监听该事件与奖励流，页面可见且初始化完成时触发账号及账本刷新。提交函数之后还显式 `Ui(isSelf)`：并发刷新 accounts 和 rewards；本人续费再读取 `/api/auth/me` 更新 `trialExpired/permissions`，恢复有效后刷新 rebates。若账号资料刷新失败，提示“续费已成功，账号资料刷新失败，请重试刷新，无需再次付款。”重试调用 `Ui()`，不会再次 POST。（H01、I05/I07/I30、U02）

账号/钱包与账本使用两个独立读取控制器，各自应用成功结果和保留旧数据，并非一组原子快照。成功弹窗钱包来自 commit 返回，列表钱包来自随后查询，期间可能暂不一致。无直接 `/api/account/payments` 或 `/api/account/membership` 刷新调用；订阅页进入/刷新时自行读取。（I21/I22、S01）

## 订阅订单与奖励流水

两者不是同一数据集，不能用所有钱包流水填充“充值记录”。

| 表面/接口 | 消费字段与行为 |
|---|---|
| `/subscription` → GET `/api/account/payments` | 裸数组 `orderNo,planName,amount,status,completedAt`；只读五列表格，无详情/退款/取消操作。状态 SUCCESS/PENDING/FAILED/CANCELLED/REFUNDED，仅为显示映射 |
| GET `/api/account/membership` | `planName,status,expiresAt,remainingDays,todayOrders,rankingLimit`；与 payments 并发完成后才应用订阅新快照 |
| `/rewards?tab=rewards` → GET `/api/invites/rewards` | 裸数组 `id,entryType,title,sourceAccount,createdAt,amount,balanceAfter`；amount 有正负号，余额空值显示“—”；客户端每页 10 条，标“已入账” |
| GET `/api/invites/rewards/{id}` | `id,title,entryType,amount,createdAt,ownerAccount,sourceAccount,balanceBefore,balanceAfter`；有 `orderNo` 才展示套餐计算区 |
| 有订单的计算字段 | `orderNo,planName,grossAmount,parentRewardRate,childRewardRate,spreadRewardRate,rewardAmount,selfRebateAmount,netAmount,creditAmount,planPrice` |
| 转账故事字段 | 可选 `transferRecipientAccount,transferSourceAccount`，不存在时回退 sourceAccount；不属于套餐订单证据 |

奖励详情按 entryType 的静态展示如下。（I23/I28）

| entryType | 对象与计算显示 |
|---|---|
| REFERRAL_REWARD | sourceAccount 产生套餐付费，当前流水所属账号获得差额奖励；公式 `grossAmount × (parentRewardRate% − childRewardRate%) = rewardAmount`，另列 spreadRewardRate |
| CONSUMPTION_REBATE | 自己的钱包购买套餐，按分配比例获消费返利；公式 `grossAmount × childRewardRate% = selfRebateAmount` |
| RENEWAL_PAYMENT | 当前钱包为 sourceAccount 支付套餐费用；若同单存在差额返佣，另一笔正流水返还 |
| 其他有 orderNo 的分支 | 展示 `grossAmount − (selfRebateAmount>0 ? selfRebateAmount : rewardAmount) = netAmount`；有抵扣时另列 `planPrice − creditAmount = grossAmount` |
| ADMIN_RECHARGE / ADMIN_DEBIT | sourceAccount 管理员对 ownerAccount 钱包上分/下分，不自动等同购买/退款 |
| DOWNLINE_TRANSFER_OUT / IN | 当前账号向直属转出/从直属上级转入；独立账务类型 |

以上公式是前端解释文本，不能证明逐分舍入、祖先返利层数、未成年节点/停用关系规则或多笔账务原子性。也不能由一个“已入账”标签推断源数据库状态机。订阅历史确有一笔 RN 订单显示专业版 ¥1888、SUCCESS、2026-10-29 18:51 完成；它是界面证据，没有对应本轮成功 POST/完整 payments 响应。详见 [订阅页面契约](/D:/liuhecai/docs/subscription-page-contract.md)。

## 后台会员套餐调整

会员行打开弹窗后，非 TRIAL 默认选当前 planCode；TRIAL 不预选。候选排除 TRIAL，保留 active 或当前套餐；没有前台“只同档/升级”的价格过滤。扣款预览直接用成员 `walletBalance − selectedPlan.price`，余额不足时拒绝提交，不使用升级 quote 或抵扣。（A01–A04/A07/A10）

```http
PUT /api/admin/members/{userId}/membership
Content-Type: application/json

{"planCode":"ENTERPRISE","reason":"调整原因，可为空"}
```

提交不带金额、天数、旧套餐、到期时间或 quote。reason 在页面 trim，最大 200 字符。成功不使用响应 body，关闭弹层，提示套餐费用已从会员钱包扣除，随后 `An()` 重载后台数据。（A04/A05/A12）

UI 写明“扣款、套餐权限、31 天有效期、套餐订单及账务流水将在同一事务内完成。”这只能确认源页面承诺；无法验证是否总为 31 天、是否从当前到期续加、是否按配置 durationDays、是否有返利、改低价是否抵扣/退款或事务失败能否回滚。尤其不能把后台完整价格预览套到前台升级补差价。（A10）

后台另有通用上分/下分，接受正金额和备注，校验两位小数、单次不超过 100 万、下分不超过当前余额；“会员申请提现、账务冲正”只是下分原因输入框 placeholder。没有从本轮关联到原套餐 orderNo、恢复有效期/权限或反向冲销返利的调用。审计标签 `MEMBER_MEMBERSHIP_WALLET_CORRECTED` 也仅证明存在此显示词，不能推出可达补记接口。（A08/A11；完整检索上下文在 JSON）

## 退款/撤销的有界结论

对本证据包前六个 JS 全文件检索 `refund,revoke,rollback,cancel,退款,撤销,冲正`，保存全部匹配位置和邻近原文，再核对相关接口、续费/订阅/奖励/会员调整渲染与 handler。

- AccountCenter 的退款仅为 `REFUNDED→已退款` 和“查看套餐开通、续费和退款状态”；CANCELLED 也仅是状态映射。
- AdminDashboard 的 REFUNDED 仅为支付状态映射；通用下分有“账务冲正”备注提示。其他撤销/rollback 命中属于结算、任务清理、解析/安全配置、临时查账授权、对话框或 URL 对象释放。
- InviteRewards、ManagementHeader、account API 包装器没有 refund 路径；续费弹窗“取消”只清理界面状态。它不撤销已经发出的 POST，支付期间关闭也不能理解为取消订单。

因此本轮可答“未在限定可达前端流程中找到套餐退款/撤销入口”，不可答“整个源站没有退款后端”。未包含的动态资源、后端管理工具与服务器实现仍未知。

## 相邻购买分支和本地实现边界

正式套餐注册是另一个写入入口：`POST /api/invites`，body 为 `draftId,name,password,confirmPassword,rewardRate,planCode`，没有走 renewal-quote。确认页按目录价展示全额扣款、父子差额预计返利；实际返回只核对 account 是否与确认账号一致，再刷新账号及账本。源包含 draft 过期/消费/请求不匹配处理，不能将这套 draft 语义自动套到 renew 幂等。（I14/I15/I26、H11）

本地可依此实现接口外形、弹窗、对象区分、成功刷新和账本投影。以下仍须明确标记为本地财务规则：quote ID/TTL、锁价版本、幂等回执、确定性整数分计算、事务扣款/套餐订单/返利、多期抵扣、到期续加、退款冲正。源站保存的报价响应没有 `quoteId` 或支付幂等字段；本地购买接口额外返回锁价与账户钱包支付元数据（`paymentAvailable=true`、`paymentMethod=ACCOUNT_WALLET`、`externalPayment=false`），这些字段属于本地实现而非源响应事实。

需要补充的最小决定性证据是一个受控套餐购买的完整 POST 请求/响应，以及同一操作前后 invites、membership、payments、rewards 和关联流水详情快照；直属及非零返利应分别取样。价格变更、重试与多期规则不能用现有只读样本补猜。本审计没有执行这些写入。

## 复核

本轮校验了 7 个资源 SHA-256、67 段原文、13 条 AST 绑定和 7 个历史证据文件散列。未执行应用测试，因为没有修改生产代码。资源身份、每段偏移、完整关键函数和检索范围均保存在 JSON，可离线复核：

```powershell
Set-Location D:\liuhecai
@'
const fs = require('node:fs');
const crypto = require('node:crypto');
const audit = JSON.parse(fs.readFileSync('docs/evidence/membership-purchase-source-audit.json', 'utf8'));
for (const item of [...audit.sources, ...audit.runtimeEvidence]) {
  const bytes = fs.readFileSync(item.file);
  if (bytes.length !== item.bytes || crypto.createHash('sha256').update(bytes).digest('hex') !== item.sha256) {
    throw new Error('hash mismatch: ' + item.file);
  }
}
for (const item of audit.snippets) {
  if (fs.readFileSync(item.file, 'utf8').slice(item.start, item.end) !== item.source) {
    throw new Error('slice mismatch: ' + item.id);
  }
}
console.log(`Verified ${audit.sources.length} sources and ${audit.snippets.length} slices`);
'@ | node
```
