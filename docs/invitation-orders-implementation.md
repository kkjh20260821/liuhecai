# 邀请账号30日订单明细交付

2026-11-24。新增邀请列表下级行“展开详情”，以及对应webman只读统计接口。页面依据发布资源还原，服务端统计单位没有原站非空实证；本地明确按现存父订单计数，不能称统计口径已经与原站一致。

## 实现

- [InvitationOrderService.php](../backend/app/support/InvitationOrderService.php)：GET读取的30日统计；直属权限与订单数据来自同一根快照。
- [ApiController.php](../backend/app/controller/ApiController.php)：`GET /api/invites/{id}/orders`，业务会话认证；本人/兄弟/祖先/孙级/删除或未知目标404。
- [AccountStore.php](../backend/app/support/AccountStore.php)：提取无写入的静态snapshot投影，原账号读取/事务入口复用同一逻辑。
- [InviteOrderHistory.vue](../frontend/src/components/InviteOrderHistory.vue)：完整30日、账号ID、唯一连续日期、区间、计数及总和校验；加载/失败/重试、15秒超时、身份与请求代次保护。
- [RewardsView.vue](../frontend/src/views/RewardsView.vue)、[rewards.css](../frontend/src/rewards.css)：单行展开、aria控制、列表成功刷新保留目标并更新详情；分页/搜索使目标消失、切tab/账号时关闭，手机保留入口及内部滚动。

编码前定义见 [统计契约](./invitation-orders-contract.md)。原站当前账号没有直属下级，本轮未为此创建原站账号或提交订单；非空展示依据已保存JS/CSS，截图和HTTP验证均是隔离本地fixture。

## 统计与持久化

窗口使用请求时刻UTC日期作为最后展示日，返回30行，每行上海时间前一天17点至当天17点，左闭右开。17点不自动切换窗口，以保留源前端可证明的日期行为。每条非DELETED父订单计一笔，含ERROR和SETTLED；跨彩种/期次/业务员，按`createdAt`归属，不按49个子项、金额或导出数量计数。晚于asOf的记录不计入。

带offset的时间按自身时区解析；无offset旧记录按`APP_TIMEZONE`（默认上海）解释，scope返回`legacyTimeZone`。该配置应与历史写入配置一致；改变配置前需要迁移历史时间。缺失新账号分区为确定的空历史，显式损坏分区、null集合、未知归属、重复订单ID或无效时间会报409，不返回假的0。

只返回账号公开标识、日期区间和笔数，没有原文、金额、号码、订单ID或密码。只读既有JSON/MySQL app_state，不新增表、迁移或预计算缓存。MySQL规范化订单仓储仍未接入，本轮没有新增MySQL专项验证。

## 运行与验证

最终验证结果如下；服务与浏览器均使用独立fixture，没有修改日常预览业务数据。

| 验证 | 结果 | 日志 |
|---|---|---|
| 30日统计服务 | 48/48 | [服务断言](./verification/invitation-orders-service.txt) |
| 原账号组织及业务分区 | 54/54 | [账号服务回归](./verification/invitation-orders-accounts-service.txt) |
| 明细HTTP与浏览器 | 5/5 | [专项最终结果](./verification/invitation-orders-browser-final.txt) |
| 邀请奖励三页 | 10/10 | [邀请页回归](./verification/invitation-orders-rewards-regression.txt) |
| 账号注册与隔离 | 3/3 | [账号浏览器回归](./verification/invitation-orders-accounts-browser.txt) |
| 前端单元 | 27/27 | [单元结果](./verification/invitation-orders-unit.txt) |
| Vite生产构建 | 成功，113模块 | [构建结果](./verification/invitation-orders-build.txt) |

6个修改/新增PHP文件语法检查通过。服务断言覆盖UTC展示日、上海17点边界、无offset历史时间、闰年/跨年、直属权限、损坏分区、归属缺失、重复ID、只读无写和重启读取；浏览器验证真实fixture的4笔/2笔、单行展开、刷新保留、390px内部滚动、首错无假零、错误合计拒收、旧请求取消、搜索/tab/身份切换及15秒超时。

已目视检查 [桌面明细](./verification/local-invitation-orders-desktop.png)、[手机明细](./verification/local-invitation-orders-mobile.png)、[手机内部滚动](./verification/local-invitation-orders-mobile-scrolled.png) 和 [刷新失败保留快照](./verification/local-invitation-orders-refresh-error.png)。这些是本地fixture截图，原站非空统计尚无运行截图。最终构建产物为`index-VrCFRCic.css`和`index-BuZDk0KG.js`。

在backend运行服务断言，在frontend依次运行浏览器套件，5174/8789由测试自动独占管理：

```powershell
Set-Location D:\liuhecai\backend
php scripts/invitation-orders-smoke.php
php scripts/account-organization-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:invitation-orders
npm run test:rewards
npm run test:accounts
npm test
npm run build
```

更新本轮PHP代码后，正式部署需要完整重启webman进程，并将构建后的frontend/dist发布到现有站点目录；无数据库迁移。Nginx路由沿用已有`/api`代理。默认新安装步骤见 [部署说明](./deployment.md)。

本次没有重启日常预览8895、8894，也没有启动5179，因此现有8895尚未加载本轮新增接口；不能把旧预览当本轮完整验收。浏览器专项使用新PHP进程已验证接口。此前对8894重启及5179启动的自动审批拒绝没有重试。前后端版本未同步时，详情会显示读取错误，不会显示空记录冒充成功。最终端口检查确认5174/8789已经释放、5179未运行；8895仍由原PID 22832监听。

## 未完成边界

原站`orderCount`对应父单还是子项、删除/错误单口径、服务端归属时间、区间闭合规则尚缺实证。源前端使用本地减天再转UTC日期，本地固定上海统计并由服务端给出统一时间，其他浏览器时区及DST场景不宣称逐行为一致。原站手机隐藏详情入口，本地保留并滚动；加载、错误和取消也是本地改进。

续费目录和报价预览已由 [后续模块](./membership-renewal-implementation.md) 接入。正式注册/续费扣款、退款/提现、结算、开奖源、完整后台及客户端仍属于总目标缺口。这些只读模块不新增付款能力，不改变全站未完成状态。
