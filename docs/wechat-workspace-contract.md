# 微信自动工作台入口契约

2026-11-25本地补充：无桌面桥回首页时保留明确的 `mobile=1`，避免后续到期钱包或登录跳转丢失手机模式；其他 query/hash 不转交。统一到期守卫先于原生工作台打开，8条原入口测试回归通过，见 [到期访问交付](./membership-access-implementation.md)。

更新：2026-11-24。静态审计复用已捕获发布资源，未请求源站写接口、未执行工作台模块或连接微信。已有 [页面清单](/D:/liuhecai/docs/site-inventory.md) 和 [静态分析](/D:/liuhecai/docs/static-analysis.md) 的桌面依赖结论继续有效；本次补齐入口的准确返回行为，并实现本地入口适配。

**`/wechat-auto-prototype` 是桌面内嵌工作台启动入口，与 `/wechat-bind` 配对确认页不同。普通浏览器没有 `window.dafuhaoDesktop` 时，源代码先转首页，不显示配对失效页。** 未登录时，首页自身的认证守卫随后可能转登录；不能把首页跳转理解为跳过认证。

主任务已用源站普通浏览器真实导航确认：访问该入口后最终 URL 为 `https://www.dafuhao.co/`。[85-wechat-browser-redirect.txt](/D:/liuhecai/docs/evidence/85-wechat-browser-redirect.txt) 保留的是最终首页 DOM，无完整网络 trace，不能单独用于证明每个中间请求。其 SHA-256 为 `9f54bb1afb09dd3b5e7035b224e8165532ca61b5260911e5a9789d96ef0d9f9e`。

## 路由守卫的顺序与结果

源路由名 `wechat-auto-prototype`，组件为 `WechatAutoPrototypeView`，meta 要求 `WECHAT_AUTOMATION`。完整守卫按以下顺序处理这个入口：

| 顺序 | 条件 | 结果 |
|---|---|---|
| 1 | `vc(to,from)` 要求继承/规范化 `mobile=1` | 先 replace 到同路径的规范 query，随后重新走守卫；不是桌面豁免 |
| 2 | 没有 `window.dafuhaoDesktop` | `{name:'home'}`；此分支早于本次入口的登录/权限读取 |
| 3 | 有桥，读取当前登录身份失败 | 按下方认证异常分支处理 |
| 4 | 当前身份 `trialExpired` | 转 `rewards?tab=rewards` |
| 5 | 缺少 `WECHAT_AUTOMATION` | 转 `home?forbidden=WECHAT_AUTOMATION` |
| 6 | 账号含 ADMIN、不含 SUPER_ADMIN，且缺 `BUSINESS_SALESPERSONS` | 跳第一个可访问业务页，均无权限则 `admin-dashboard` |
| 7 | 以上通过 | 调用 `Ao()` 启动桥接；失败时显示错误弹窗，标题“全自动工作台” |
| 8 | 启动调用结束，无论成功或被第7步捕获失败 | 有 `from.name` 返回 **false**，取消路由导航、保留当前页；初始直达没有 from.name 则转首页 |

第6步候选依次为数据中心、业务员、统计明细、开奖数据、邀请、账户、下载，按相应 `BUSINESS_*` 权限选第一个。路由本身没有 requiredRole/requiredRoles；不能将开奖页等其他路由的角色条件套到这里。

认证异常分支：`AUTH_CONTEXT_CHANGED` 返回 false；HTTP401 转 `login?redirect=to.fullPath`；`ADMIN_DOMAIN_FORBIDDEN` 在来源不是登录页时提示“账户密码错误”（标题“登录失败”）并继续抛错；其他身份读取异常在来源不是登录页时提示“暂时无法确认登录状态，请检查网络或稍后重试”（标题“页面打开失败”）并抛错。

没有 `embedded` query 或其他内嵌环境绕过守卫的分支。`embeddedAutomation` 是下面启动函数要求的桥接能力。正常通过权限的入口并不会导航去渲染一张新路由页，而是由共用 `AutomationWorkspaceHost` 载入工作台；host 依据 `Q.mounted/Q.compact` 显示完整或悬浮界面，支持拖动/缩放，并在登录、账号切换或失去权限时清理工作台状态。

## 启动及退出桥接

`Ao` 的完整静态调用契约：

```js
async function Ao(){if(Oo)throw Error(`正在退出自动模式，请稍候再打开`);let e=window.dafuhaoDesktop;if(!e?.embeddedAutomation||!e.openAutomationWorkspace)throw Error(`请更新 Windows 客户端后使用页面内工作台`);let t=Do,n=G();if(await e.openAutomationWorkspace({accountSlot:n,embedded:!0}),t===Do&&n===G())return Q.mounted=!0,Q.compact=!1,{opened:!0}}
```

即桥对象存在仍不够：须支持 `embeddedAutomation` 和 `openAutomationWorkspace`，传入当前账号槽与 `embedded:true`。调用 resolve 后，仅当生命周期版本和账号槽均未变化才设置 mounted。代码没有检查桥返回对象的 `opened` 或布尔值，因此仅凭 resolve 不能推断原生层已连接微信。失败提示取 `Error.message`，非 Error 值用“工作台打开失败”；提示后仍按来源保留页面/回首页。

退出调用 `closeAutomationWorkspace()`，必须返回 `closed` 真值才清理本地挂载；否则提示“未能停止自动采集，请重试”。桥不支持该方法则提示更新客户端，且说明当前采集仍运行。关闭窗口、折叠悬浮与停止采集不能视为同一个操作。

## 页面主要区域与依赖边界

| 区域 | 已发布组件/操作 | 依赖 |
|---|---|---|
| 总览与窗口 | 已接收、已入库、已撤回、待人工处理、图片、订单变动；刷新、返回业务员页、悬浮/完整模式 | Vue 展示可实现；真实计数和窗口生命周期依赖 API/桌面 |
| 微信账号及会话 | 连接状态、账号选择、会话搜索、已绑定会话、联系人/群聊、业务员绑定/解绑（批量最多50） | 账号/会话读取与采集开关依赖本地桥；绑定关系还需服务器接口 |
| 聊天与图片 | 历史消息、新消息、图片查看/原图、开启采集、重试同步、工作台消息清理 | 本地微信数据库、文件与图片能力；普通浏览器不能直接提供 |
| 业务处理 | 待人工处理、解析记录、原文修订、重新处理、跳过、撤回/订单变动 | 独立后端接口与真实账本语义；本次只识别调用，未验证写入 |
| 运行诊断/外观 | 连接、同步、待上传、版本/更新；经典黑白/清蓝/浅绿主题 | 主题可在 localStorage 实现；真实设备诊断/更新依赖客户端 |

主组件静态定义 `workspace/review/library/images/activity` 五个区域，标签分别为主页面、待人工处理、解析记录、微信图片、运行诊断；部分入口由概览卡片/弹窗触发，不应仅凭数组认定始终有五个横向 Tab。

核心桥接名及证据位置：

| 桥能力 | 静态消费者 |
|---|---|
| `getDeviceInfo/getWechatConnectionState/heartbeatWechatDevice/connectWechatDevice` | `Hl`，先获取设备/账号状态，必要时注册设备，再用服务端 deviceToken 连接；非普通网页初始化 |
| `wechatDatabase(action,payload)` | 数据面板 `Hn`；payload 追加 ownerUserId、accountSlot，除 attach 外按可用值带 bindingRevision；版本变化拒收结果 |
| `onWechatBindingState/getWechatBindingState` | 绑定/连接状态读取与事件 |
| `onWechatImageReady/onWechatConnectionAttempt/onWechatMessageActivity` | 图片、连接尝试、消息活动回调 |
| `onAutomationCloseToCompact/getAutomationCloseState` | 原生关闭动作与悬浮模式联动 |
| `focusBusinessWindow/checkForUpdates/reportError` | 返回业务窗口、客户端升级、诊断上报 |

已确认的 `wechatDatabase` action 包括 `accounts/openLogin/sessions/contacts/connect/disconnect/status/attach/history/avatar/image/originalImage/downloadOriginal/recentImages/pendingMessages/watch/watchMany/retrySync/dismissRecallWarning/clearHistory`。这些是客户端调用约定，不是已获得原生实现；部分 action 受 capability 检查约束，例如会话清理、静默原图与手动原图下载。不得放置同名空桥或虚构成功回执来宣称采集功能实现。

源工作台还静态调用设备注册、微信消息列表/修订/重处理/跳过/清理、会话绑定等 `/api/wechat-*` 接口。没有执行它们，也未恢复其鉴权、幂等、持久化、撤回及最终入账规则；现有网页配对接口不能替代这一组能力。

## 本地入口修正与保留差异

升级前，[router.js](/D:/liuhecai/frontend/src/router.js) 将 `/wechat-auto-prototype` 挂在 AppShell 下并复用 [WechatBindView.vue](/D:/liuhecai/frontend/src/views/WechatBindView.vue)。该组件要求 pairingId/token，无参会显示“二维码已失效”，有参则可能调用配对详情/确认接口。与工作台启动契约不一致。

本轮已解除复用，`/wechat-bind` 保持独立配对页。工作台路由无桥时先回首页，有桥时依次执行认证、到期/权限判断与打开调用；打开成功/失败均保留现有路由，初始直达回首页。本地已有路由大多未命名，因此使用 `from.matched.length` 区分既有页面与初始位置，避免照抄 from.name 导致误回首页。错误使用独立全局 alertdialog，复用现有 dialog/button 样式，支持确定、Escape、焦点循环与关闭后恢复焦点。

账号槽有明确限制：源 `accountSlots-D3b2i2pk.js` 先取 `bridge.automationContext.accountSlot`，再取会话/记忆槽，最终可生成随机槽；源请求另带 `X-DFH-Account-Slot`。本地 API 与登录仍为单 Cookie 身份，尚无该隔离协议，故仅消费桥明确给出的有效 accountSlot（1–32 个字母、数字、下划线或连字符），不复制随机生成/浏览器存储恢复，也不伪造默认槽。缺失或非法上下文会提示从客户端重新打开，不调用打开桥。这比源站后备策略更严格，是尚未集成桌面账号体系的限制。

实现为 [入口规则](/D:/liuhecai/frontend/src/domain/wechatWorkspaceEntry.js)、[提示状态](/D:/liuhecai/frontend/src/state/wechatWorkspaceEntry.js)、[提示组件](/D:/liuhecai/frontend/src/components/WechatWorkspaceEntryNotice.vue) 及 App.vue 挂载。未实现 AutomationWorkspaceHost、原生退出锁、采集或账本接口，也不把模拟桥 resolve 当作真实客户端运行成功。

新增 [wechat-entry.spec.js](/D:/liuhecai/frontend/tests/browser/wechat-entry.spec.js) 8 条浏览器流程，覆盖普通/匿名入口、权限顺序、桥调用参数、初始/现有路由、能力/账号槽拒绝、错误提示/焦点及身份异常。所有 API 为专用测试拦截，未访问源站或真实账本；原有 2 条配对测试保持不改。合并到 `playwright.pairing.config.js`，仅使用专用前端5176，不启动后端。已实际通过 **10/10** 浏览器流程，日志见 [wechat-entry-browser.txt](./verification/wechat-entry-browser.txt)；最终104模块生产构建也成功，见 [sidebar-build.txt](./verification/sidebar-build.txt)。这些是本地模拟桥验证，未运行真实Windows客户端。回放：

```powershell
Set-Location D:\liuhecai\frontend
npm run test:pairing
```

## 文件身份与精确定位

复用 REA 父证据 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的已采集资源。本轮通过本地 Babel AST 对照原文本，只读核对三文件与既有 manifest 的 SHA-256 一致。没有全树读取大型 REA JSON。

| 文件（`docs/evidence/source-assets/`） | 字节 | SHA-256 |
|---|---:|---|
| `index-DjsMS4mC.js` | 100629 | `ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b` |
| `WechatAutoPrototypeView-CTiIJnte.js` | 171982 | `6a67871ab0c3ecf06d7d3750a9be038ab4f5179df58e613e6ba22424348f7a8e` |
| `accountSlots-D3b2i2pk.js` | 2527 | `b597ffc8b25796a024c3ff2660043d6fe8a6a0f571ee20ee88b1be1053bd04ad` |

以下为零起始 UTF-16 `[start,end)`，不是 UTF-8 字节偏移：

| 文件 | 片段范围 | 内容 |
|---|---|---|
| index | `[91598,91748)` | `/wechat-bind` 独立 public 路由 |
| index | `[92211,92434)` | 工作台路由及 WECHAT_AUTOMATION |
| index | `[94334,96765)` | 完整 beforeEach，认证、权限及全部返回分支 |
| index | `[94445,94525)` | 无桥先转首页 |
| index | `[96296,96438)` | 打开失败提示及 from.name 返回分支 |
| index | `[58967,59286)` / `[59286,59625)` | `Ao` 打开 / `jo` 退出 |
| index | `[61348,65838)` | `AutomationWorkspaceHost` |
| 工作台模块 | `[81515,82465)` | 主组件及五区域定义（截取 setup 开头） |
| 工作台模块 | `[30101,30414)` | `Hn` 通用数据库桥调用 |
| 工作台模块 | `[104145,104792)` | `Hl` 设备注册/连接初始化 |
| 工作台模块 | `[107655,107927)` | 关闭到悬浮事件与状态 |
| 工作台模块 | `[91237,91911)` | 检查更新与版本反馈 |
| accountSlots | `[965,1188)` | `m`：原生上下文/会话/恢复/随机槽优先序 |

可在 PowerShell 用下面只读命令复核关键入口片段；不会执行发布代码：

```powershell
Set-Location D:\liuhecai
@'
const fs = require('node:fs');
const s = fs.readFileSync('docs/evidence/source-assets/index-DjsMS4mC.js','utf8');
for (const [start,end] of [[94445,94525],[58967,59286],[96296,96438]]) {
  console.log(`[${start},${end})\n${s.slice(start,end)}`);
}
'@ | node
```

剩余未知：当前线上是否仍服务同一 bundle、真实 Windows 预加载桥方法及版本、跨账号槽隔离的原生实现、连接/监听/图片采集时序、服务器消息与正式账本的一致性。普通浏览器回首页已有现场导航支持；桌面分支仍只有发布代码和后续本地桥模拟测试，不能冒充真实桌面运行验证。
