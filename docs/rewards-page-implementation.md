# 邀请奖励三页交付

2026-11-27 邀请与返利接口增量：无查询 `GET /api/invites` 返回完整快照并附 `ownAccount/invites` 源别名，Vue本地筛选/搜索/10条分页；返利组织附 `nodes/ownRate/totalCount` 别名。单元154/154、奖励21/21、快照服务8项、预览GET、PHP lint 610文件0错误通过；5180/8896已更新且37个非认证业务键保持。[交付记录](./invitation-client-pagination-implementation.md)。









2026-11-27更新：分页/余额改读 `/api/invites/rewards-ledger`，每页10条；原 `/api/invites/rewards` 为完整公开本地事件数组。奖励16/16、续费7/7、到期8/8、计费1/1、JSON7项与MySQL25项通过。前后端已成套更新至5180/8896；范围、命令及未证实字段见[接口交付](./rewards-transport-implementation.md)。
2026-11-26 源站当前邀请页只读复核：确认账号列表副标题包含“和续费”，搜索 placeholder 为“查找账号或备注”，按钮为“查找”；已同步本地页面文案，保留原提交式查询和刷新清空条件行为。专项回归重跑 **14/14**，生产构建 **166模块**通过。证据和范围见[文案复核记录](./verification/rewards-copy-recheck-2026-11-26.txt)。源账号仍无直属下级和奖励流水；没有在源站注册、续费、删除或转账。

2026-11-25追加：[到期访问交付](./membership-access-implementation.md) 已补齐到期奖励钱包、两标签、注册/代续隐藏、余额异常恢复和统一路由限制。正式付款仍未开放；源到期UI仅有现行发布资源静态证据。

2026-11-25追加：[业务模块权限交付](./business-access-implementation.md) 为邀请页路由/页面API添加 `BUSINESS_INVITES` 检查；为共享下级充值保留独立直属列表API，避免权限分离误断共用入口。

2026-11-24。此次只改前端展示和异步交互，复用已有webman接口，没有新增数据库表、迁移或后端部署要求。全站等价目标仍未完成。

## 页面与代码

- [RewardsView.vue](../frontend/src/views/RewardsView.vue)：邀请注册、本人/直属列表、返利组织及奖励流水；注册确认、备注、删除和比例调整保留。
- [rewards.css](../frontend/src/rewards.css)：1440px/390px布局、360px注册栏、分栏账号行、组织根节点、三列账本行及余额详情。
- [rewards.js](../frontend/src/domain/rewards.js)：父子关系排序、重复/孤立组织拒绝、响应结构校验、未知套餐保持“—”。
- [AppShell.vue](../frontend/src/views/AppShell.vue)：邀请页采用独立页面边距。

编码前补查见 [页面契约](./rewards-page-contract.md)，原站91–96三页桌面和手机证据见 [索引](./evidence/rewards-page-index.json)。源账号没有下级或奖励记录，非空组织和流水布局依据已保存的发布资源；本地截图使用显式fixture，不是原站真实交易。

## 交互与故障恢复

邀请列表只在搜索提交时应用关键词，刷新清空搜索并保留状态；邀请/账本分别保留页码。翻页失败仍显示成功快照对应页码，重试请求失败的目标页，不跳页。筛选失败同时显示原快照条件。

普通读取、领取草稿、详情有15秒超时及身份/代次保护。切tab取消旧请求，切账号清空数据、密码、草稿和弹层；迟到响应不能显示旧账号内容。首次失败不生成假空态，刷新失败保留原快照。注册返回丢失或结构不完整时保留原确认payload，重试消费同一草稿，避免重复创建；尚未实现注册确认跨浏览器刷新恢复。

详情加载期间支持关闭，关闭即取消读取；Escape及Tab焦点约束和焦点恢复已加入。金额字段缺失用“—”，不补造财务计算或来源账户。

SSE在邀请模块存活期间连接，钱包变化可刷新邀请页金额及当前账本；页面隐藏时标记待刷新，重新可见再读取。事件去重、65秒无数据重连、1–30秒退避、401/403及auth-expired停止重连、online重连、断连提示均已实现。重连ready即使版本未变也重新读取，恢复之前失败的快照。服务端原有15秒心跳无需修改。

## 回放与部署

本轮最终验证：

| 验证 | 结果 | 日志 |
|---|---|---|
| 邀请奖励专项 | 12/12（含正式套餐邀请注册） | [浏览器最终结果](./verification/rewards-browser-final.txt) |
| 账号注册、隔离、手机操作 | 3/3 | [账号回归](./verification/rewards-accounts-regression.txt) |
| 演示续费、转账、返利与SSE | 1/1 | [账务回归](./verification/rewards-billing-regression.txt) |
| 公共设置、下级钱包及丢响应重试 | 5/5 | [公共入口回归](./verification/rewards-shell-regression.txt) |
| 前端单元 | 27/27 | [单元结果](./verification/rewards-unit.txt) |
| Vite生产构建 | 成功，112模块 | [构建结果](./verification/rewards-build.txt) |

专项覆盖多级组织排列/直属编辑入口、桌面360px注册栏/390px无横向溢出、提交式搜索与刷新、独立页码、失败快照、首次错误、详情加载关闭/迟到响应/焦点、15秒超时、账号切换延迟草稿、真实钱包事件刷新、失败翻页恢复、注册200空响应重试和相同revision重连恢复。最新测试先以本人、零下级的初始空态生成邀请页截图，再注入合成下级核对组织层级；摘要数量从当前fixture动态计算，避免截图或列表出现不一致的伪数据。早期布局运行使用旧CSS、另一次测试把成功201误断言为200；修正后最新专项11条通过，未放宽业务断言。

已目视检查 [桌面邀请](./verification/local-rewards-invite-desktop.png)、[手机邀请](./verification/local-rewards-invite-mobile.png)、[桌面组织](./verification/local-rewards-organization-desktop.png)、[手机组织](./verification/local-rewards-organization-mobile.png)、[桌面空态](./verification/local-rewards-empty-desktop.png)、[手机空态](./verification/local-rewards-empty-mobile.png)、[桌面详情](./verification/local-rewards-detail-desktop.png) 和 [手机详情](./verification/local-rewards-detail-mobile.png)。非空真实演示账本截图见 [账务回归画面](./verification/local-billing-rewards.png)。

以下在独立验证环境运行，测试自动管理5174/8789；不要同时执行：

```powershell
Set-Location D:\liuhecai\frontend
npm run test:rewards
npm run test:accounts
npm run test:billing
npm run test:shell
npm test
npm run build
```

该三页布局阶段的生产发布只需更新`frontend/dist`，沿用已有Nginx/API代理配置。本次没有重启既有预览进程。后续30日订单明细新增了PHP接口，当前最新版须同步更新前后端并完整重启webman；现有8895亦未加载统计接口，单独启动5179代理8895不能验收新版详情。后端和数据迁移步骤见 [部署说明](./deployment.md) 与 [订单明细交付](./invitation-orders-implementation.md)。

最终端口检查仅8895在所查的5174/8789/5179/8895中监听；测试服务器已退出，5179没有运行。当前构建产物为`index-C-NAmdQO.css`、`index-Kz-p4aZn.js`，没有改动预览业务状态文件。

## 差异与未完成项

邀请账号近30业务日订单已在 [后续模块](./invitation-orders-implementation.md) 实现，新增30行明细、直属权限与异常保护；原站服务端统计口径仍未证实。本人/直属续费弹窗和只读参考费用见 [报价模块](./membership-renewal-implementation.md)。本地钱包正式套餐邀请注册另见[专项交付](./invite-registration-implementation.md)，但退款/提现、真实奖励计算和源站支付仍未等价实现；试用和演示资金仍是本地配置规则，演示默认关闭。原站编辑比例为上调且取决于editable，本地继续使用已实现的直属权限和父/子比例边界，未冒充真实规则。

源站按API节点顺序缩进，本地按父子关系重排BFS响应；手机保留原站隐藏的搜索、备注和删除等操作。公共手机头栏、字体、部分高度和非空数据仍有视觉差异。无新MySQL专项或服务层断言，不把前端验证记成新的账务正确性证明。
