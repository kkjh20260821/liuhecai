# 订阅管理与登录设备交付

更新：2026-11-26。按原站账户中心重建订阅三卡概览、五列充值记录、桌面/手机设备卡片和移除确认。原站86–90均为只读观察，移除确认已取消；没有付款、续费或撤销原站设备。

## 源站依据与本地实现

编码前的布局、字段、只读请求、状态、断点和来源哈希见 [订阅页契约](./subscription-page-contract.md)。原站订阅页只展示套餐与充值订单，钱包充值/续费表单不在此页面。已将原本混在主页面的本地钱包与购买控件收进仅在显式演示模式出现的“本地演示工具”，默认折叠；主页面不再把模拟入账、转账或返利当成充值订单。

86–90的截图、完整树与SHA-256见 [证据索引](./evidence/account-center-index.json)。浏览器截图实际返回JPEG，已按文件签名保存为.jpg；390px视口下源站完整页面截图为375px宽，本地完整截图为390px宽，不能据此宣称像素完全一致。

| 部分 | 文件 | 行为 |
|---|---|---|
| 页面分发 | `frontend/src/views/AccountView.vue` | 按既有 page 属性切换订阅和设备组件，保持原路由 |
| 订阅页面 | `SubscriptionView.vue`、`account-center.css` | 最大1160px居中、三张概览卡、到期日期、导出计数、五列记录、680px单列/表格横滚 |
| 公共标题 | `components/AccountPageHeader.vue` | 钻石/盾牌图标、标题说明、刷新；手机仅显示刷新图标并保留可访问名称 |
| 设备页面 | `DevicesView.vue`、`devices.css` | 当前设备、UA/IP/最后活跃/登录及到期、移除确认；390px改纵向卡片 |
| 演示工具 | `components/BillingDemoTools.vue` | 延续已配置的本地模拟入账/续费；请求编号按账号保存在sessionStorage，丢响应后刷新并重试仍使用原编号 |
| 只读服务 | `BillingService.php`、`OrderExportService.php`、`ApiController.php` | 独立充值记录投影、源字段兼容、本地导出范围与有效期标识；不新增资金写接口 |

订阅页面并发读取membership和payments，两个成功结果一起应用；首次失败不呈现假零/假空态，后续失败保留最后成功快照。15秒超时、取消、响应结构校验、账号切换与离页丢弃旧响应均已实现。源站进度条用90天作固定视觉基准、最少8%，不代表真实套餐剩余百分比；本地缺有效期时保持未知。完整日期与短日期统一使用Asia/Shanghai。

设备移除始终保留当前会话保护。取消不发送DELETE。删除响应丢失、返回5xx或404后读取有效列表；只有目标不在完整有效列表才确认移除。列表失败或格式不完整时不把它当空数组，保留“结果尚未确认”；“重新核对”只读列表，不重复删除。确认框支持Escape、焦点循环、关闭恢复和滚动锁。新会话/账号切换清空旧设备数据。

## API、存储与明确差异

- `GET /api/account/membership` 保留旧字段，补齐源站使用的顶层 `planCode`，并新增 `remainingDays/todayOrders/rankingLimit/exportScope`。本地remainingDays为真实到期时间差向上取整、最低0；缺到期为null。这是本地口径，原站后端取整方式未知。
- `todayOrders` 对应本地当前账号澳门当期累计导出数；2026-11-26增量后 `rankingLimit` 改为套餐绑定的查看上限，未绑定为 null，独立导出额度保留为 exportLimit/exportPeriods。`exportScope`明确彩种/期号/口径并标记 `sourceScopeKnown=false`。原有 `exportPeriods` 继续提供港澳分项，页面用“分彩种额度”折叠查看。原站没有彩种参数、样本为0，不能宣称本地澳门口径等于原站总口径。
- 新增 `GET /api/account/payments`，返回当前账号订阅订单数组：`id/orderNo/planName/amount/status/completedAt/createdAt/simulated/origin`。owner只由会话决定，匿名401；停用账号拒绝，过期账号可查自己的历史。
- 记录来自现有 `subscriptions`，用同账号、同referenceId的唯一 `SUBSCRIPTION_PURCHASE` 钱包事件及相同金额确认完成。全部当前可生成记录来自本地演示，带 `simulated=true,origin=LOCAL_BILLING_DEMO`，页面标注“演示/演示成功”。缺匹配事件、金额或时间时保持UNKNOWN/null，不伪造支付成功。
- 原membership里的 `payments` 仍为旧版钱包流水兼容字段；新订阅页面只使用独立 `/account/payments`。钱包/返利仍在对应奖励页面读取。源站SUCCESS/PENDING/FAILED/CANCELLED/REFUNDED显示分支通过受控页面样本验证，未实现正式付款/退款处理器。

没有新表、迁移或后台支付配置。JSON及MySQL的该读取均投影已有app_state订阅/钱包事件；账务原有规范化镜像保持不变。当前未增加MySQL专项验证，不能以页面通过代替正式支付接入。

## 验证与运行

```powershell
Set-Location D:\liuhecai\backend
php scripts/subscription-read-smoke.php
php scripts/billing-demo-smoke.php
php scripts/order-export-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:account-center
npm run test:billing
npm run test:exports
npm run test:shell
npm test
npm run build
```

浏览器套件顺序运行，独占5174/8789并新建隔离JSON数据；演示操作只写测试状态。不得把浏览器测试状态路径改成日常预览。

| 验证 | 实测结果 | 日志 |
|---|---|---|
| 订阅读取、账户隔离、不完整历史、只读及导出范围 | 24/24 | [subscription-read-service.txt](./verification/subscription-read-service.txt) |
| 账户中心浏览器 | 8/8（2026-11-26；新增源站桌面几何对照） | [历史日志](./verification/account-center-account-center-regression.txt)、[几何回归](./verification/account-center-subscription-geometry-2026-11-26.txt) |
| 账务服务/页面回归 | 23/23、1/1 | [服务](./verification/account-center-billing-service.txt)、[浏览器](./verification/account-center-billing-regression.txt) |
| 导出服务/页面回归 | 34/34、4/4 | [服务](./verification/account-center-export-service.txt)、[浏览器](./verification/account-center-exports-regression.txt) |
| 设置与下级钱包回归 | 5/5 | [account-center-shell-regression.txt](./verification/account-center-shell-regression.txt) |
| 最终布局回放 | 2/2，CSS调整后重拍 | [account-center-final-layout.txt](./verification/account-center-final-layout.txt) |
| 前端单元/最终构建 | 24/24、111模块构建成功 | [单元](./verification/account-center-unit.txt)、[构建](./verification/account-center-build.txt) |
| PHP语法 | 4个修改/新增文件通过 | ApiController、BillingService、OrderExportService、subscription-read-smoke |

浏览器覆盖真实HTTP鉴权/账号隔离、原站字段形状与支付状态展示、会员/充值任一失败时原子保留旧快照、错误结构不当空列表、刷新重试、旧账号迟到响应、演示扣款/入账丢成功响应后跨刷新复用幂等编号、当前设备不可撤销、取消无写、其他设备立即失去API访问、撤销成功但响应丢失后的回读，以及回读错误时再次只GET核对。

已目视检查 [订阅桌面](./verification/local-subscription-desktop.png)、[订阅手机](./verification/local-subscription-mobile.png)、[设备桌面](./verification/local-account-devices-desktop.png)、[设备手机](./verification/local-account-devices-mobile.png) 和 [移除确认](./verification/local-account-device-confirm.png)。2026-11-25在源站与本地预览对照订阅、设备页面后，将账户主区桌面顶部内边距收敛至34px；2026-11-26又用归档的1440×1000源截图为公共头栏加了品牌logo/两侧间距几何回归，并把桌面边距定为20px、logo定为30px。设备页当前新增摘要/两张设备卡坐标与尺寸门禁，源截图坐标误差≤1px；订阅页1579×901结构回归最大差0.5px。账户中心浏览器 **8/8**、设置导航/钱包 **5/5**。源站截图见[evidence/86/88](./evidence/account-center-index.json)，本地截图与测量见[几何验证记录](./verification/account-center-subscription-geometry-2026-11-26.txt)。订阅样本使用测试拦截，设备身份/时间为隔离本地fixture；此范围不是全站逐像素验收。

部署需要更新前后端、构建dist并完整重启webman主进程；不只是热更新前端，因为增加了payments接口。默认演示模式保持关闭，页面不会显示模拟购买工具。既有部署、MySQL配置和备份步骤见 [部署说明](./deployment.md)。

收尾时自动审批拒绝了停止/重启现有8894预览的命令，返回 `blocked by policy`，因此该进程保留。已另启**8895后端**，使用独立 `backend/runtime/preview-account-center-20261124.json` 与 `preview-account-center-files-20261124` 副本，演示模式关闭。健康200、匿名充值记录401、登录后新字段/空记录/当前设备读取、退出200均已实测；与原数据比较28订单/12业务员/2反馈及设置、财务、配对等字段一致，见 [预览HTTP记录](./verification/account-center-preview-http.json)。

自动审批随后也拒绝了启动5179 Vite预览的命令，仍仅返回 `blocked by policy`；该前端端口没有运行，不能把原5178→8894当作新版账户页预览。已生成的 `frontend/dist` 和独立浏览器验证结果可审阅。若在用户终端启动新版开发预览，执行：

```powershell
Set-Location D:\liuhecai\frontend
$env:DFH_API_TARGET='http://127.0.0.1:8895'
npm run dev -- --host 127.0.0.1 --port 5179 --strictPort
```

随后打开 `http://127.0.0.1:5179/subscription`。本地入口 `local-demo-gate`，账号 `demo@example.test`，密码 `ChangeMe_12345`。以上地址是启动后的访问地址，非当前已运行前端。两个预览数据副本互不回写；回退本轮代码无需回滚数据库，也不应覆盖之后新增业务数据。

仍未实现正式支付、退款、真实套餐权益、原站导出统计归属及全站逐像素一致性。此次只修正有已观察/静态证据支持的账户页面和本地读取语义。
