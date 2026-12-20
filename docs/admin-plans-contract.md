# 后台套餐目录与报价：实现契约

2026-11-26更新：普通试用新注册已接入当前TRIAL目录快照/权益绑定，天数与查看上限从目录读取；既有历史账号的期限和数据不迁移。此前本地7天策略属于旧实现，详见[订单查看上限与试用权益](./order-view-limit-implementation.md)。

2026-11-25，编码前范围。精确源字段、菜单、请求与布局详见[静态契约](./admin-plans-contract-draft.md)和[99段证据](./evidence/admin-plans-static-audit.json)。本轮实时打开源站邀请页确认六档正式套餐的名称、价格、31天周期和可查看条数仍与参考快照一致；未提交注册/付款。后台内部只能依据当前发布资源及localhost隔离重放，不能把合成运行当作源后端证据。

本轮完整实现套餐管理页面的新增/逐卡修改/停用/试用条数编辑，接入持久化版本目录，并让邀请目录、续费选项与只读报价使用相同状态快照。已保存编码不可更名，无删除/批量保存/排序编辑。当前正式购买、会员调套餐扣款和实际查看额度执行仍是后续模块；本轮不把可配置权限/条数冒充已购权益即时生效，也不把rankingLimit映射成exportLimit。

## 数据与 API

- `GET /api/admin/plans`：`data`裸数组。源八字段 `planCode,planName,price,durationDays,active,sortOrder,rankingLimit,permissions`，额外 `revision,catalogVersion,capabilities`。所有价格统一两位小数字符串。
- `PUT /api/admin/plans/{code}`：源七字段（编码在URL），另含 `revision,catalogVersion,requestId`；前端同传 Idempotency-Key，返回单个已保存plan，含新revision/catalogVersion。初始现有计划revision=1，新建revision=0；全局版本变更拒绝旧草稿，UI刷新版本时保留并要求再次核对草稿。
- `GET /api/admin/auth/me` 补 `planCapabilities`：read/write（SUPER_ADMIN或ADMIN_PLANS），trialRankingLimit（仅SUPER_ADMIN）。合法其他管理员仍可读取本人身份；业务与查账身份无管理权限。服务每次写在根锁内重新验证管理身份、范围和能力，不仅靠前端。
- 根状态 `membershipCatalog` 存当前完整目录、全局版本/更新时间、每计划revision与不可变版本历史；首次写冻结整个已核实参考快照。读取无配置时不写入；损坏配置不能fallback seed。
- `membershipCatalogReceipts`、`membershipCatalogAudit` 同事务存写回执和前后快照。回放先校验身份/能力和请求指纹，再返回原结果，不因当前版本变化重复执行。新建不得覆盖已有（含停用）编码。没有目录写自动重算历史订单/订阅/钱包/账号权限/到期。
- MySQL复用现有app_state根事务；本轮无新SQL表/迁移、不镜像到历史plans表、不调用完整账务镜像。规范化套餐版本表属于后续权益/交易模块，不宣称已实现。

## 明确本地校验

源前端的数值上限不足，以下为本地边界：编码2–16位大写字母/数字/下划线且首位字母；名称trim 1–64 Unicode字符；价格0–99,999,999.99元且最多两位小数；周期1–366整数天；rankingLimit为1–2,147,483,647整数；sortOrder为0–1,000,000整数；active必须boolean。普通零价格套餐允许配置（源min=0）；当前报价支持非负套餐价，支付始终关闭。

七特性白名单：AUTO_PROCESS、WECHAT_AUTOMATION、IMAGE_BET、SALESPERSON_VIEW、FREQUENCY_RANK、ADMIN_REPLENISHMENT、ORDER_REVIEW；拒绝未知/后台权限和重复。IMAGE_BET、FREQUENCY_RANK、ADMIN_REPLENISHMENT 必选，缺失拒绝。现有未知历史权限不悄悄删除后保存，返回格式错误待修正。

TRIAL 固定现有名称、0价格、周期、active、sortOrder和全部七项权限，只有超级管理员可改rankingLimit；普通ADMIN不能借新建TRIAL覆盖固定卡。既有本地试用注册仍使用既有7天策略，不能因参考目录为3天自动改写历史期限。

## 报价消费与界面

`MembershipQuoteService` 一次读取根快照，目录/账号/钱包都基于该快照。初始metadata仍REFERENCE；首次编辑变为LOCAL_CONFIGURED并带更新时间，paymentAvailable=false，quotePolicy.sourceVerified=false。active=false仅从可购候选中排除，当前付费套餐即使停用仍可识别。价格/名称/周期变更立即作用于新的options/quote，旧options与新quote版本不符应提示重新读取，不能展示混合金额。

本地原抵扣公式仍以当前目录价格/周期估算，既有多期/未知套餐错误保持；不是历史成交价值重建。新目录版本为未来绑定/交易留存不可变快照，本轮报价不制造交易或权限绑定。

前端按源两列卡、三摘要、七权益、试用蓝白渐变卡、手机单列还原；源新增默认N=卡数+1、LEVEL_N、名称会员级别N、价格0/31天/条数10/三必选。选择不碰撞的LEVEL_N作为本地改进。dirty摘要含未保存草稿，单卡保存后按sortOrder/价格排序；保留其他未保存草稿。15秒超时、保存中禁重复操作、未知结果冻结body/key并阻止离开，账号切换清空旧数据，显式刷新不得丢草稿，版本冲突支持保留草稿重新核对。无需新增假删除按钮。

验收覆盖真实HTTP持久化→用户选项/报价变化→下架拒绝、试用/管理员权限、非法字段、版本/并发/幂等、草稿/超时/迟到响应/会话隔离、桌面390px截图；MySQL独立库验证重启和事务失败回滚、旧正规plans/subscriptions/wallet/ledger不变；现有续费/账号/会员/财务回归。
