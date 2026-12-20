# 组织统一开盘时间：编码前清单与源客户端契约

2026-11-26。只读调查既有发布文件，未访问源写接口、未修改日常预览。本模块属于全站复刻剩余范围；不能以统一时间实现代替29玩法结算、撤销/复核/删除、正式支付、真实客户端或全站视觉验收。

## 证据身份

复用 REA Evidence `ev_adaa1cb67823972eb3bf8fb9b3eb8d3af08df3f85fc0ceb619fc1fd505d46723`，本地保存于 `docs/evidence/admin-resources-rea.json.gz`。该分析选择 `AdminDashboardView-_3XljjCF.js`，是未执行组件的静态语法分析。此次普通文件核对不新增 REA Evidence，不重复全树分析。

| 文件 | SHA-256 | 证据用途 |
|---|---|---|
| `docs/evidence/live-assets-2026-11-26/AdminDashboardView-_3XljjCF.js` | `c88d1b96d7243f461a8a7eb329bfac3d2011189f63c9ea5fb2771723f661dd97` | AdminIssueView；UTF-16 `[192846,223303)` 与 `admin-lottery-static.json` 对应组件原文相同；父后台权限导航 |
| `docs/evidence/live-assets-2026-11-26/index-NHwpJoMY.js` | `078ad20884d5ef068f62093b21b8c80767f34aa146d1f98832d284705109bdec` | Na/Pa/Fa 三个请求包装器，亦与静态快照区间一致 |
| `docs/evidence/live-assets-2026-11-26/issues-D0CwN6QD.js` | `49b7022193935a546211532f155541dbf96efd4cb026e12d49ade08adb197da8` | 效果文案函数 l，经export c在Dashboard导入为St |
| `docs/evidence/live-assets-2026-11-26/AdminDashboardView-B88ovarQ.css` | `a21f23edaa56aa4b9c571f0504dae15e81f91615bd8ac325d8ef4142dfc525bd` | 统一时间表单/确认弹层样式；静态快照包含相关规则 |

注意：`admin-lottery-static.json` 的顶层file/hash是Dashboard，但requests偏移属于index，不应混淆。三包装器区间单位均为UTF-16、end exclusive：Na `[48835,48926)`、Pa `[48930,49073)`、Fa `[49077,49123)`。

## 请求与响应的真实消费

| 方法/路径 | 源包装器及调用 | 已确认请求/消费字段 |
|---|---|---|
| GET `/api/admin/lottery/opening-times/{market}` | Fa → It → U；页面初始化/刷新与settings/current/list等并行读取 | 读取结果只赋 `H=openTime`，设置 `Be=true`。客户端未展示其他当前DTO字段 |
| GET `/api/admin/lottery/opening-times/{market}/preview?openTime=...` | Na → Yt → xe；`openTime` 用encodeURIComponent编码，表单提交调用nt | 返回对象原样存W；弹层消费 `lotteryCode/affectedAccounts/openTime/effectiveIssueNumber/effectiveAfterIssue`；后续提交还消费 `previewToken` |
| PUT `/api/admin/lottery/opening-times/{market}` | Pa → on → Qe；确认调用it | 请求体严格为 `{openTime:W.openTime,previewToken:W.previewToken}`；URL彩种取 `W.lotteryCode`。成功响应消费 `affectedAccounts/effectiveIssueNumber/effectiveAfterIssue` |

market为 `MACAU` 或 `HONG_KONG`。未观察到该组织接口复用普通用户香港继承澳门的限制；组织表单对当前两个市场都出现。不可把普通 `/api/issue-settings/{market}` 的已知继承行为直接当作该组织接口的源端限制。

源客户端在以上三文件未出现 `effectType` 字段。效果函数实际为：若 `effectiveIssueNumber` 有值，显示“N期起生效”；否则若 `effectiveAfterIssue` 有值，显示“N期之后的下一期起生效”；否则“沿用默认时间”。不能凭字段名猜测额外effect枚举。

`allAccounts` 在AdminIssueView只用于**next-opening**弹窗（显示全平台账户/你及全部下级账户），统一开盘预览没有读取它。若本地组织预览增加 `allAccounts` 用于准确显示范围，它是本地扩展字段，不能声称已取得源预览DTO；源后端可能仍返回未消费字段，当前未知。

## 页面流程与失败状态

表单标题“统一账户开盘时间”。时间为 `type=time`、`step=1`、required，初值17:30:00只用于载入前，随后以GET实际结果覆盖。读取失败不把默认值当成已确认值：输入在 `g||m||!Be` 禁用；预览按钮还要求 `ze`（开奖设置加载成功）。组件 `g` 是操作忙，`m` 是页面读取忙。

预览提交立即置g=true，GET完成后将W设为响应，弹层自然显示；失败提示服务器错误或“预览失败”，finally释放g。确认要求W存在且不忙；PUT中取消和确认均禁用，确认文案“保存中…”。成功清W并完整刷新页面，刷新无错误才提示“已统一 N 个账户，{效果文案}”。失败同样清W，提示服务器错误或“统一失败，请重新预览”，不保留原token盲目重交。取消只清W；点击遮罩空白且不忙时可取消。弹层role=dialog、aria-modal=true、aria-labelledby=uniform-title；此组件不是原生dialog。

切彩种逻辑在g、任务确认、来源弹窗、统一预览W或开期弹窗I存在时拒绝切换；轻状态刷新也在W期间暂停应用。保存后重新读取当前账户时间/设置/列表，不能只在界面替换一行时间然后宣称成功。

## 权限、范围、模式与继承文案

父后台菜单 `issues` 需要 `ADMIN_ISSUES`，SUPER_ADMIN绕过菜单权限；财务只读模式仅保留overview/members/payments，因此不出现开奖入口。AdminIssueView统一表单本身没有额外SUPER_ADMIN判断；与源码原文一致，应允许有开奖管理权限的组织管理员操作其组织范围，不能仅限总管理员而缩小目标。

源页面原文明确：

- “顶级管理员统一全部账户，其他管理员统一自己及全部下级；下级之后仍可自行修改。北京时间。”
- 自动模式：“已开盘期保留原安排。”
- 手动模式：“未开奖的本期可反复修改，未到新开盘时间将恢复关盘。”
- 预览说明：“影响自己及下级（顶级管理员为全平台），共N个账户。”
- 仅手动模式预览补充：“未开奖本期按新时间重新判断当前期及新记录归期，已有订单保留原期号。”
- 两种模式均提示：“将覆盖这些账户的个人设置；用户之后仍可单独修改。新加入范围的账户继承适用的上级设置。”

这些是明确的客户端产品文案，尚未通过源后台非空组织和真实写入验证。精确的账户集合（停用/过期/删除/角色是否计数）、已开盘界限、自动模式每账户冻结时刻、手动重关盘后的当前期回退、上下级冲突优先级、多个祖先设置的继承顺序、普通用户香港继承与组织香港设置的交互都仍须本地明确实现并独立测试，不可伪称源端已证实。

## CSS布局

scope为 `data-v-5728fe05`，静态规则来自上述CSS并已存 `admin-lottery-static.json`：

| 区域 | 规则 |
|---|---|
| `.uniform-opening` | 白底，1px #dde6ef边框，14px圆角，display:flex、flex-wrap:wrap、align-items:center、gap:16px、padding:18px |
| 表单说明区 `>div` | flex:1、min-width:220px；h3为16px、下间距6px；p为12px、#718399、line-height:1.7 |
| label/input | label为flex居中、gap:10px、12px字；input白底、1px #d3dee9、7px圆角、max-width:150px、height:36px、padding:0 8px |
| 预览按钮 | 白字、#2177cb、无边框、7px圆角、height:36px、padding:0 16px；disabled opacity:.5 |
| `.uniform-opening-mask` | fixed inset:0、z-index:1200、#13263e80遮罩，flex居中，padding:16px、overflow:auto |
| 直接子 `.uniform-opening-modal` | box-sizing:border-box、白底、14px圆角、width:min(600px,100%)、max-height:calc(100dvh - 32px)、margin:0、padding:22px、line-height:1.7、overflow:auto |

弹层复用 `.issue-modal` footer：flex右对齐、gap:10px、margin-top:18px；按钮36px高、左右padding18px，最后一个按钮白字蓝底。共享 `.issue-modal` 在820px以下width:min(94vw,600px)、520px以下padding20px，但直接子uniform覆盖规则的选择器更具体，实际宽度/padding仍以该覆盖为准。表单自身wrap及弹层最大宽高支持小屏；未发现独立uniform-opening媒体查询，不能据此宣称全页移动视觉验收已通过。

## 编码前完整模块清单

1. 新建组织开盘时间服务与上述三个真实路径，GET只读；SUPER_ADMIN全平台、ADMIN_ISSUES管理员自身及后代，禁止财务及跨组织指定owner逃逸。与源客户端一样先读取，再预览，再显式确认。
2. preview返回精确作用账号数、规范时间、彩种和生效线索，以及绑定操作者/组织集合/市场模式/当前安排/配置版本的不可伪造token。token实现、有效期、一次性/幂等政策是本地选择；源只证明token被回传，未证明算法。PUT不能只信客户端affectedAccounts。
3. 原子更新范围内账户设置和组织继承规则，保留账户之后的个人覆盖；新加入范围的后代能继承适用祖先设置。明确近祖先优先与账户版本/继承来源；避免将某次批量写入快照误当成未来可继承规则。
4. 依据实际市场模式与每账户期次时刻决定本期/后续生效：自动已开盘期保留原安排；手动未开奖本期可重算并关盘。已开奖/已结算不改结果，已有订单保持期号/赔率/金额和账务，新单、快捷worker与业务GET共用有效调度。
5. 不改变范围外账户、历史结果或钱包；SQL规范化偏好与兼容组织规则在同一事务投影。模式/成员集合/期次时间变化使原预览失效，失败需重新预览；网络迟到和会话撤销不能使用旧草稿提交。
6. Vue恢复表单、源文案、确认遮罩/作用人数/效果文案、提交互斥和错误恢复；总管理员全平台、组织管理员真实组织预览均应实际运行。保留现有手动维护与自动采集功能，不以禁用占位替代实现。

## 本模块验收所需证据

- 隔离两级以上组织、范围外账号和新注册后代：预览集合、PUT实际设置、祖先继承和个人后续覆盖必须逐账号读回相符。
- 同市场自动/手动、开盘前/开盘后/已开奖、不同个人时间、未来安排及香港设置：只改一个变量，核对有效当前期/OPEN-CLOSED、新单准入和已有单期号保持。
- token伪造/跨管理员/跨彩种/改时间、范围或版本变化、会话撤销、超时及重试：拒绝或安全回读，不发生部分批量更新。
- MySQL真实事务故障回滚、独立连接/新PHP进程重启、规范化读回与JSON一致；不依赖只检查响应成功。
- 真实本地HTTP与浏览器完成读取→预览→确认→账号回读，桌面/390px确认弹层可读可操作；截图来源明确为本地实现。
- 日常预览保持默认采集关闭、不提交组织时间测试写入；升级先备份，只读核验原业务数据保持。源真实管理员行为与完整全站验收继续保留未知。

本文件是编码前证据与验收清单，未声称上述实现或测试已完成。
