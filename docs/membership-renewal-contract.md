# 套餐目录与续费报价契约

2026-11-24，编码前记录。本模块推进现有邀请页的续费入口、套餐权益和报价明细；全站等价目标保持不变。后续同日增加本地账户钱包锁价/购买实现，见[购买契约](./membership-purchase-source-contract.md)；不接外部支付，也不证明源站支付规则。

## 已观察

- 原站桌面本人“续费”打开弹窗，先不选套餐；显示账号、当前套餐、当前到期、钱包、套餐卡片和费用。当前专业版有效，只显示专业/企业/至尊/定制4档，注册区仍有6档正式套餐。手机列表隐藏续费入口；桌面打开后缩窄的弹窗可以继续查看。
- 2026-11-25实时只读复核：从邀请页本人行打开续费弹窗，确认4个可选套餐且初始未选；选择同档专业版后显示31天、原价/实付¥1888、0.00%消费返利/¥0.00、实际成本¥1888、预计到期2026/12/30，当前钱包¥0.00导致余额不足且购买按钮禁用。随后关闭弹窗；没有点击锁价/确认续费，也没有产生资金操作。
- GET `/api/invites/plans`返回TRIAL与6档正式套餐裸数组，字段为`planCode,planName,price,durationDays,active,sortOrder,rankingLimit,permissions`；不能根据英文代码推测中文名称，例如ENTERPRISE是专业版，CUSTOM是企业版。续费元数据读取使用本地扩展 `/api/invites/catalog`。
- GET `/api/account/membership`返回当前ENTERPRISE、专业版、PAID、到期时间、剩余天数和额度。
- GET `/api/invites/self/renewal-quote?planCode=ENTERPRISE`返回RENEWAL，原价/实付1888、抵扣/返利0、到期从原到期增加31天。
- 同一路径CUSTOM返回UPGRADE：原价2888、抵扣291.90、实付2596.10、返利0；到期从本次报价时刻增加31天。
- BASIC返回409 `MEMBERSHIP_DOWNGRADE_NOT_ALLOWED`，有效期内不能购买低价套餐。
- 发布资源显示：本人消费返利率为本人比例；为下级续费显示父子比例差；余额与钱包实付比较，不能用返利后净成本判断可支付。未执行原站付款，也没有非零比例、过期、试用、直属代付、多期剩余或改价样例。

运行证据见 [5项接口响应](./evidence/membership-runtime-20261124.json) 和97–100页面记录，文件SHA-256见 [证据索引](./evidence/membership-renewal-index.json)。97仅DOM，fullPage截图超时，98–100有视口JPEG。静态资源为已保存的InviteRewardsView及ManagementHeader；观察值只代表本次响应，不是对未来价格的承诺。

## 本地实现接口

编码前阶段仅提供只读目录与报价；当前实现已增加本地账户钱包锁价/提交购买。默认目录仍为上述已观察的版本化参考快照，外部/银行支付仍关闭；现有显式本地演示资金流程继续保留并与新购买分离。

| 路径 | 响应 |
|---|---|
| GET `/api/invites/catalog` | `{catalogVersion,catalogMode,observedAt,paymentAvailable,plans}`，plans使用本地锁价字段，金额为两位小数字符串 |
| GET `/api/invites/{self或直属ID}/renewal-options` | `{account,payer,walletAmount,catalogVersion,catalogMode,observedAt,paymentAvailable,asOf,plans,activePaid,unavailableReason}`；account带id/login/displayName/planCode/planName/expiresAt/rewardRate，plans仅有效非TRIAL且按当前有效套餐价格过滤；self=当前会话 |
| GET `/api/invites/{self或直属ID}/renewal-quote?planCode=...` | `{accountId,payerId,catalogVersion,catalogMode,observedAt,paymentAvailable,asOf,action,currentPlanCode,currentPlanName,targetPlanCode,targetPlanName,planPrice,creditAmount,paymentAmount,rewardAmount,netCost,rewardRate,walletAmount,canAfford,expiresAt,quotePolicy}` |

本地安全与计算定义：

- `payer`仅为`{id,login,displayName,rewardRate}`公开对象，所有金额和比例均为两位小数字符串；`quotePolicy`对象包括`id,sourceVerified:false,description`及公式说明，`unavailableReason`为null或中文原因。目录中观察到TRIAL的3天仅记录原站参数，不修改本地已有7天试用配置，也不将参考套餐权益赋给本地账号。
- 同一根状态快照校验当前ACTIVE身份、本人或未删除直属目标；兄弟、孙级、其他组织、删除/未知目标404。停用下级不可报价；过期ACTIVE身份可读取。
- activePaid表示PAID且到期在未来，必须有可识别的planCode和有效到期。旧PAID没有planCode或日期不合法返回明确不可报价原因/409，不能猜测当前套餐或抵扣。新DEMO/试用/已过期从当前时刻起算，属于本地定义，尚无源实证。
- 本人返利率为本人rate；直属代付为payer.rate-account.rate，不低于0。金额以整数分计算。只接受0–100且最多2位小数的比例；坏余额、坏状态不替换成0。
- 同档RENEWAL按max(now,expiresAt)+durationDays、抵扣0；有效期升级UPGRADE从now+durationDays；本地剩余价值按当前目录单期价格×剩余时长/单期时长，四舍五入至分。剩余超过单期或当前套餐缺失时拒绝升级计算，避免猜测多期抵扣规则。报价明确标识该公式为本地规则，源样例只有1条零返利升级。
- price-credit=payment、payment-reward=netCost；余额应覆盖payment。所有金额非负，credit不超过price。单独GET不扣款、不续期、不变更权限；后续本地钱包POST成功才写购买回执、钱包和权益。
- 目录读取本地已记录版本，服务端每次核验。报价显示版本和观察日期，不向原站代理本地账号请求。

## 前端验收

邀请页本人及直属下级均可打开独立续费弹窗，保留已有演示续费入口。卡片布局、权益、当前账号概览、同档与升级费用字段按已观察页面还原。没有套餐时显示明确原因；初始不默认选择，单选后读取报价；切套餐、关闭、换账号取消旧请求，15秒超时可重试。结构不完整/金额不平衡/账号或套餐不匹配拒收，不能显示假零报价或旧套餐金额。移动端保留入口、弹窗内部滚动、固定底部关闭和禁用付款按钮；键盘Escape/Tab焦点与关闭回焦。

服务断言应覆盖原站样例的固定时钟回放、日期与金额边界、降档拒绝、直属隔离、损坏/未知资料及读前后状态不变；浏览器验证真实API、卡片选择、旧响应竞态、超时重试、身份切换及桌面/390px布局。购买路径另有016/017迁移；MySQL购买并发/故障回滚需运行独立专项，不能把JSON测试记成MySQL验证。
