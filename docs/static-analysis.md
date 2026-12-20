# 大富豪站点静态资源分析

采集日期：2026-11-23。范围：浏览器已经观察到的本站 JavaScript/CSS，以及这些资源中明确引用的同站 JavaScript/CSS。只读获取文件，未执行下载脚本，未请求变更型业务接口，也未使用用户登录凭据。本文补充浏览器运行时调查；凡只有静态依据的能力均不等同于当前账号已可访问。

## 证据与覆盖范围

- 已下载 64 个资源：42 个 JS、22 个 CSS；原始 URL、引用来源、长度及 SHA-256 见 `evidence/source-assets-manifest.json`。
- JavaScript 总计 1,999,576 字节，Babel AST 和 REA 均成功解析 42 个文件，语法失败 0。
- REA Evidence：`ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`；资源目录摘要 `af701551b36e992f74d0a103f8ff6eca80e09394518343d8f1078e4695001374`。
- REA 全量记录见 `evidence/rea-static-evidence.json`，约 233 MB；摘要及限制见 `evidence/rea-static-summary.json`。图关系/部分语义分析受到结果预算限制，原文件及静态事实被保留，不能称为完整语义调用图。
- 手工检查并辅以 AST 提取：25 条路由声明，282 处 `/api/` 字符串/模板表达式，255 个不同表达式。后者包含动态查询、路径前缀及管理员功能，不等于 255 个已验证接口。
- 路由表：`evidence/routes-static.json`；接口字面量：`evidence/api-static.json`；UI 文案：`evidence/static-ui-strings.json`；核心业务函数：`evidence/static-business-functions.json`；CSS 规则和断点：`evidence/css-tokens-static.json`。
- JSON 中的 `charOffset` 是 JavaScript 解码后字符偏移，CSS `byteOffset` 是原 UTF-8 文件的字节偏移，从 0 开始；源文件未格式化、未改写。

## 完整路由声明

入口文件：`evidence/source-assets/index-DjsMS4mC.js`，路由数组字符偏移 90386 起。动态管理路径由 `auth-BVc-Uzok.js` 中构建时常量解析。

| 路径 | 页面/作用 | 静态条件 |
|---|---|---|
| `/login` | 入口口令、账号登录、重新验证、已记住账号 | public；已有账号且没有 `new=1` 时去首页 |
| `/` | 数据中心 | 登录；管理员另检查 BUSINESS_DATA_CENTER |
| `/sales` | 业务员列表、8 类玩法录入、快捷统计、订单管理 | 登录；管理员另检查 BUSINESS_SALESPERSONS |
| `/sales/add` | 新建业务员 | 同上 |
| `/sales/add?edit=<id>` | 修改业务员，同一个页面组件 | query.edit 必须全数字，不是额外路由声明 |
| `/sales/manager-replenishment/edit` | 当前管理员补货配置 | 使用同一个表单组件 |
| `/bet-details` | 统计明细 | ORDER_REVIEW；管理员另检查 BUSINESS_ORDER_REVIEW |
| `/issues` | 开奖数据、个人开盘时间 | SUPER_ADMIN 或 BOSS；管理员另检查 BUSINESS_ISSUES |
| `/download` | 客户端下载 | 管理员另检查 BUSINESS_DOWNLOAD |
| `/subscription` | 订阅管理 | accountPage=subscription；管理员 BUSINESS_ACCOUNT |
| `/devices` | 有效登录会话 | accountPage=devices；管理员 BUSINESS_ACCOUNT |
| `/tutorials` | 4 步教程 | accountPage=tutorials；管理员 BUSINESS_ACCOUNT |
| `/rewards` | 邀请/续费、返利管理、钱包流水 | 管理员另检查 BUSINESS_INVITES |
| `/feedback` | 私密反馈工单 | 登录；过期账号仍允许 |
| `/wechat-bind` | Windows 设备二维码确认 | public；需要 pairingId 查询参数与 URL hash token |
| `/trial-expired` | 试用结束说明组件 | 当前守卫通常跳过该组件，详见下文 |
| `/wechat-auto-prototype` | 微信全自动工作台 | WECHAT_AUTOMATION 且必须有 window.dafuhaoDesktop |
| `/dfh-control-75d3957c717019e8/login` | 平台后台登录 | adminPublic |
| `/dfh-control-75d3957c717019e8` | 平台管理后台 | SUPER_ADMIN 或 ADMIN |
| `/dfh-ledger-4f87c2a91b6d/login` | 账务登录 | adminPublic，accountingMode |
| `/dfh-ledger-4f87c2a91b6d` | 账务工作台 | admin，accountingMode |
| `/dfh-ledger-4f87c2a91b6d/view` | 授权码只读查账 | accountingCode 会话检查 |
| `/banks/add` | 旧入口 | 重定向 `/rewards` |
| `/zodiac-config/:pathMatch(.*)*` | 旧入口 | 重定向 `/` |
| `/admin/:pathMatch(.*)*` | 旧入口 | 重定向 `/` |
| `/:pathMatch(.*)*` | 未匹配路径 | 重定向 `/` |

上表把 `/sales/add?edit=...` 单列说明，因此表格行数大于路由声明数。没有 `/sales/:id` 路由。点击业务员仅更新按账户隔离的选中业务员状态并导航 `/sales`；编辑入口才附带 edit 参数。依据：`SalesSidebar-DcNHA6D0.js` 的 `B/V` 操作与 `AddSalespersonView-BbjEkgmm.js` 的 `w` 计算属性。

`mobile=1` 是显式移动业务样式参数，导航守卫会沿非管理员页面保留它。2026-11-24 实测该参数改变登录布局，但当前账号 `/sales?mobile=1` 在桌面和 390px 视口均仍显示业务员录入页面。源码有“首页/记一笔/单据/我的”组件状态，但 `SalesView` 的 `mobileDesign` 属性默认 false，已发现的路由未向其传 true；这些组件状态目前不能认定为实际可达页面（证据 51、52、54）。`preview=1` 另有预览导航保留逻辑，不能据此认定全部生产功能有免登录体验模式。

## 账号边界与登录流程

`auth-BVc-Uzok.js` 中客户端请求包装器默认 GET，`credentials:include`，JSON 响应必须满足 HTTP 成功且 `code === "0"`，返回 `data`；错误含 `message/code/data`。请求附账户槽位、请求追踪及页面标识，体现多账号会话隔离。401 通常去 `/login?redirect=...`，登录/口令/管理员路径例外；TRIAL_EXPIRED 去奖励页；ORDER_RECORDING_PAUSED 显示暂停录单状态。

入口口令 POST `/api/auth/access`，请求 `{accessCode}`；重验 POST `/api/auth/access/reset`；登录 POST `/api/auth/login`；账号状态 GET `/api/auth/me`；退出 POST `/api/auth/logout`，忘记账号时加 `?forget=true`；已记住账号登录 POST `/api/auth/remembered/login`；改密 PUT `/api/auth/password`，`{currentPassword,newPassword}`。

试用过期：守卫允许 `/feedback` 和 `/rewards` 的非 rebates 标签，其他业务路由转 `/rewards?tab=rewards`。未过期账号访问 `/trial-expired` 转首页；过期账号也先经过上述转向逻辑。因而虽有“试用期已结束”组件，其当前稳定可达性尚未证实，不能把旧组件文案代替当前运行流程。

普通业务员/管理者存在不同可见范围。源码同时出现“仅直属，不能查看同级”和旧说明“可切换同级”文案，二者冲突；重建时应以运行时及接口权限为准，不能照搬冲突说明。用户与代理层级应在服务端校验，不依赖隐藏按钮。

## 数据中心的计算与交互边界

证据：`HomeView-9y-hh3Ar.js`，以 `function` 关键字计的字符偏移：`Me` 3235、`Ne` 3311、`q` 16928、`Bi` 19296、`Vi` 20017、`Yi` 21680、`qi` 21079、`Xi` 21782。以原文件定位函数名可复核。

| 操作 | 客户端动作 | 是否立即写业务数据 |
|---|---|---|
| 金额/次数、彩种/业务员筛选、手工/自动刷新 | 读取号码、汇总、玩法明细、补货记录；默认 30s，另有 45/60/90s | 否 |
| 计算并刷新 | `Bi` 先 GET 刷新 `q`，后 `Ne` 本地生成最大亏损方案 | 否 |
| 批量补货 | `Yi` 检查已有方案，非空时开启确认弹窗 D | 否 |
| 吃平均数 | `Vi` 本地生成超过目标净持货的补货项，再开确认弹窗 | 否 |
| 吃个数 | `Ui` 打开选码，`qi` 对指定号码计算并开确认弹窗 | 否 |
| 确认批量补货/确认吃个数 | `Xi` POST `/api/data-center/tema-replenishment` | 是 |
| 复制补货数据/复制吃号记录 | 剪贴板文本；数据在提交后复制失败时明确提示勿重提 | 不新增业务数据 |

净持货显示：`max(0, amount - replenishmentAmount)`。

吃平均数/指定号码建议：`max(0, round(max(0, amount - replenishmentAmount) - target))`，保留金额必须正数，赔率必须大于 1；结果是整数补货量。未选中的号码建议为 0。

最大亏损算法：给定各号后端返回的预计输赢 `P[i]`、补货赔率 `O > 1`、最大亏损 `L > 0`，初始总补货 `S=0`；循环求 `B[i]=max(0, ceil((S-L-P[i]-1e-8)/O))`，新 `S=sum(B)`，相等则收敛。超过 JS 安全整数、目标不可达或 10000 次迭代未收敛时报错。这里仅恢复前端方案计算，预计输赢 `projectedProfitLoss` 的后端公式尚不能从此页面确认。

确认请求字段：`requestId, salespersonId:null, lotteryCode, issueNumber, odds, replenishmentMode(MAX_LOSS|AVERAGE|NUMBERS), replenishmentValue, items:[{number,amount}]`。需要由后端幂等及当前期检查保证重复点击/断网重试不重复入账。

明细布局：`NUMBER` 号码、`SELECTION` 选择分类、`COMBINATION` 组合分组；组合支持分组加载更多。金额非零时可打开来源单据，展示期号/时间/业务员/下注内容/赔率/原始金额/占成金额/返水/原文。汇总字段包含 grossAmount、replenishmentAmount、netAmount、playerWinlose、hedgeWinlose、winlose；未开奖为 null，不应以 0 替代。

## 业务员、玩法和参数

表单提交结构：`name,email,password,accountType,shareRate,rebateEnabled,wechatName,wechatId,recordSelfMessage,remark,rules,playConfigs`。编辑另带 `expectedUpdatedAt` 用于更新冲突检查。管理员补货配置使用独立当前账户资源，不是普通业务员 ID。

校验：姓名 <=64 字；邮箱为 6–9 位数字加 @qq.com；业务员新建密码至少 6 字符且 UTF-8 不超过 72 字节；占成 0–100 最多 3 小数；微信名/ID 各 <=128 字；备注 <=500 字；规则最多 50 条；启用规则需要原文和替换且两者不同，局部排除与整条跳过不能同时填写；赔率 >0 最多 4 小数；返水 0–100 最多 3 小数。

预处理规则结构：`enabled,sourceText,replacementText,localExclusions,wholeSkipTerms`。默认示例“各→各数”，排除“数,肖,号,组”，默认未启用。玩法模板可应用/清除，一键全部允许/禁用、一键关闭返水、批量补全返水。

静态默认赔率/返水（不是当前所有账号实际配置）：表单加载后会以当前模板或当前业务员保存值覆盖下面的初始化值；主代理运行时已确认不同业务员参数可以不同，验收应按对应实例取值。

| 玩法 code | 默认赔率 A/B | 默认返水 A/B % |
|---|---|---|
| TE_MA | 47 | 4 |
| PING_MA | 7 | 8 |
| PING_TE_WEI | 1.8 / 2 | 3 / 5 |
| PING_TE_XIAO | 2 / 1.8 | 6 / 3 |
| ER_ZHONG_TE | 100 / 20 | 8（共享） |
| ER_ZHONG_ER | 60 | 8 |
| TE_CHUAN | 100 | 8 |
| SAN_ZHONG_SAN | 600 | 8 |
| SAN_ZHONG_ER | 20 / 100 | 8（共享） |
| XIAO_LIAN_2 / 3 / 4 / 5 | 4/3.5；10/9；30/28；100/90 | 均 8 |
| WEI_LIAN_2 / 3 / 4 / 5 | 3/3；7/7；16/16；47/47 | 均 8 |
| BU_ZHONG_4 ... BU_ZHONG_15 | 1.8、2、2.5、3、3.5、4、5、5.5、7、8.5、10.5、13 | 均 8 |

8 类首页玩法对应 29 个具体玩法 code。前端标签包含 A/B 特例“0尾/本命肖/全中三个”，具体判定必须与开奖结果及年份生肖表联动。

手动号码录入、按分类金额、普通组合/胆拖选择、每注金额、组合数/总金额预览均存在；组合上限 5000 注。快捷条件同类取并集、跨类别取交集，杀号排除命中任一条件。快捷条件来自 `/api/bets/quick/conditions`，不能只凭按钮名字硬编码全年生肖/五行映射。

2026-11-24 的浏览器实测补充（证据 57–62）：普通三中三选 4 码显示 4 组，二全中选 4 码显示 6 组；三中三拖头 1 胆+3 拖显示 3 组。将已有拖码改选到胆码区会从拖码区移出，2 胆+2 拖显示 2 组；再切换二全中时，选号及金额清空，但拖头模式保留。这里只验证表单预览和切换行为，未提交订单。完整输入/输出见功能清单 F04；截图和 DOM 文本分别保留。

快捷文本先 `/api/bets/quick/preview` 预览，再通过任务接口入队。字段涉及 sourceBatchId、sourceRawText、sourceOrder、sourceValidationRawText/sourceValidationOrder、sourceLotteryCode/sourceIssueNumber、fallbackLotteryCode、autoRegionDetect、previewCheck 和幂等 ID。港澳显式标记自动拆单；未标注地区使用默认彩种。客户端有未确认回执/手动草稿恢复、接单健康检查、原期变化保护和任务状态跟踪，不能简化为按钮即时成功。

订单相关能力包含原文搜索/错误单、自动刷新、单据子项、解析过程、修改原文、重解析、在指定单据下插入、单项/整单/批量/当前期删除、CSV/简约图/详情图导出。导出路径有差异：业务员 CSV 使用已加载列表，统计明细补齐分页；图片检查金额/中奖与子项，返水尾差允许并按订单汇总。额度登记早于文件生成/下载，后续失败补偿未知。详细依据见 [导出契约](./export-contract.md)。

补查 [录单契约](./manual-order-contract.md)：不中为指定数量的单一组合，不能沿用连码组合数。四不中普通选满后拒绝第 5 码，普通与拖头预览均为 1 注（63–65）；其他不中子玩法的同类逻辑目前为静态依据。持久提交/回执恢复由桌面桥接条件初始化，普通网页走直接发送分支，不能把恢复能力的代码存在等同于网页已启用。

图片录入接受 PNG/JPEG/WebP/GIF，<=20 MB，单次一张；图片识别、排队、待核对、修复都通过后端图片案例/队列接口。无后端 OCR/解析引擎代码，不能宣称恢复了识别准确率或全部语法。

## 统计、期次与历史范围

`BetDetailsView-BrFY0yeG.js` 的期号来自共用当前期状态（`ManagementHeader`）；查询、导出都固定当前 `issueNumber`。该组件没有历史期选择器或 route query 期号读取。列表每批 50，导出每批 200；导出图片每页 250 行。只应称“当前期统计明细”，不能虚构历史期查询页面。

`/issues` 提供所有期次的开奖记录分页（默认 20 条）及每个账号的每日开盘时间设置，状态为 OPEN/CLOSED/SETTLED。结果和结算由后台维护；公开页面更新的 openTime 不等于修改开奖结果。期号/开奖变化还有事件流通知。接口虽然接受 issueNumber 查询，不能仅据此认定 UI 具备历史统计入口。

另有邀请页“近30个业务日订单”，按每日 17:00 至次日 17:00 统计，这是账号订单数量报表，与历史订单明细不是同一入口。

## 账户、奖励和反馈

订阅管理：套餐名、试用/有效/过期状态、到期天数、当期已导出数量/额度、充值历史（成功/处理中/失败/取消/退款）。登录设备：当前设备/IP/登录/最后活跃/到期时间、移除会话确认。教程中心固定四步：团队配置、日常录单、复核结算、账户协作。

奖励页：邀请代理、最多同时保留 5 个试用名额（实际值同时来自 API），三级及以下不提供试用；账号先申请 draft 自动分配，再二次确认创建；新代理密码至少 8 字符且 <=72 字节，须确认密码；下级返利比例不得超过上级可分配比例。正式开通/续费使用奖励钱包，升级按旧套餐剩余价值抵扣；自购返利和上下级差额返佣为分别记录的资金流水。返利管理只允许向上调整。试用代理删除恢复名额，但实际操作不可在调查阶段据文字推定执行成功。

反馈状态：待处理→处理中→待确认→已解决；管理员可关闭/恢复；用户已关闭工单不能自行继续回复/重开。正文/回复、未读、状态和关键词筛选、图片附件、实时事件、历史归档及管理员批量整理均存在。截图最多 3 张，每张 <=5 MB，PNG/JPG/WebP；标题/详细描述必填，回复最多1200字，关闭原因最多300字。

反馈接口通过函数拼接，字面量清单未完全展开：`/api/feedback`（用户）或 `/api/admin/feedback`（管理），GET `/overview`、GET `?page=...&status&query&unreadOnly&archived&year&category&pageSize`、GET `/{id}`、POST 根路径创建、POST `/{id}/replies`、POST `/{id}/actions`、POST `/{id}/read`（version）、GET `/attachments/{id}`、GET `/events`；管理端另 POST `/organize`。

## 微信绑定、客户端及后台边界

`/wechat-bind?pairingId=...#token`：hash token 读入 sessionStorage 后从 URL 去除；POST `/api/wechat-pairing/sessions/{id}/details` 读取设备，POST `/approve` 才确认；状态 PENDING/APPROVED/CONSUMED/EXPIRED，页面提示 5 分钟有效期。无有效扫码会话时只能验证缺失/过期状态。

Windows 下载有安装版/便携版接口，账户槽位随下载校验；支持桌面多窗口、剪贴板、自动更新等，但本站 JS 只能证明调用桥接 API，不能还原客户端主进程。macOS/Android/iOS 卡片存在不代表对应二进制已开放。

微信全自动组件包含账号/会话列表、业务员绑定、文本与图片采集、撤回/跳过/重处理、设备、队列、连接诊断和图片识别；依赖 `window.dafuhaoDesktop` 与服务器接口。普通 Vue 网页不能独立实现桌面微信采集，需配套客户端及接口契约。

独立后台/财务内部仅建立静态子模块清单。补查：2026-11-24 使用提供的账号登录独立后台，页面明确提示“该账号没有管理后台权限”（证据 56）；因此仍缺有权限身份的内部运行证据：

- 管理概览、会员列表/上下级关系、在线会话、登录禁止/解锁/强制下线、账号名/密码/套餐/期限/额度调整。
- 邀请代理、奖励钱包上下分、充值/资金流水筛选及汇总、套餐权益、角色权限、管理员域名。
- 管理范围数据中心、代理汇总、统计单据来源追踪、历史录入统计、解析质量和错误分类。
- 文本解析规则/基础字典/金标案例/草稿试算/回归门禁/发布/历史回滚，审核案例及回收站。
- 微信绑定配置、撤回关键词、设备连接/客户端/图片诊断及日志。
- 安全和流量监控、接口频率规则、资源监控、生肖配置、审计记录；“系统配置”当前只显示自动清理已停用，期次删除任务在开奖管理中另行存在。
- 公告草稿/预览/接收范围/发布时间/回执、后台反馈工作台及归档。
- 账务工作台复用后台组件的 accountingMode；授权码查账限定范围和有效期，只读。

2026-11-24 离线补查已提取 19 个导航模块、财务权限分支、授权码生命周期和资金筛选字段，见 [后台与财务补充](/D:/liuhecai/docs/admin-finance-analysis.md)。财务入口不整体等于只读：访客授权码及切换到被授予的账本才触发对应只读表达式。静态指标含 JVM 堆/GC，不能仅据文案确认服务端框架；webman 重建中的专属指标方案尚待确认。

资源里可见 Vue 运行时代码与 Vite/Rolldown 分包标识，原前端确为 Vue 架构。没有后端源码、服务器框架声明或数据库 DDL，后端语言/框架与数据库类型仍未知；时间字符串格式和响应 Date 不能证明后端类型或业务时区。

## 视觉基准（静态，需对照截图验证 CSS 层叠）

CSS 主文件 `index-DcC56Mes.css` 存在多轮主题覆盖，早期深色头栏和绿色按钮不代表当前最终外观。以下字节位置可复核后段规则；`css-tokens-static.json` 为规则库存，不是浏览器计算样式。

| 元素 | 值/布局 | 主 CSS 字节位置 |
|---|---|---|
| 字体 | Inter,-apple-system,BlinkMacSystemFont,PingFang SC,Microsoft YaHei,sans-serif；基础12px | 156525；基础21535 |
| 业务主题 | ink #202938；muted #718096；canvas #f0f4f8；line #e0e6ec | 156208 |
| 数据中心主题 | blue #326fd8；blue-dark #2358b3；soft #edf4ff；ink #233044；canvas #f2f5f9 | 232050 |
| 数据中心背景 | 左上淡蓝径向渐变 + #f5f8fc 至 canvas 纵向渐变 | 232232 |
| 白色头栏 | #fffffffa，底线 #e1e7ef | 172080 |
| 头栏尺寸 | 总高101px；management-header-v2 顶行55px，市场行43px；受层叠影响应取运行尺寸 | 176473、176632、180196 |
| 导航 | 13px/600，按钮32px；激活 #1679db；圆角6px | 177133、177406 |
| 主按钮 | #2867d7→#5595f1 渐变，圆角8px，轻阴影 | 169223、160142 |
| 澳门/香港 | 澳门蓝渐变；香港橙渐变 #d78a3d→#b76522 | 181058、181218 |
| 筛选卡 | 圆角16px，最小高72px，padding12/16/12/18，左4px蓝标 | 232567 |
| 详情/汇总卡 | 圆角16px；白底，line #dae3edeb；阴影 0 12px 32px #233f6612 | 232424、234549、250623 |
| 内容两栏 | 左自适应 + 右310px，间距20px；<=1500右286px/间距16px | 234450附近、251225 |
| 号码表 | 4列，表格字体11px；表头10px/700、高29px；数据行31px | 29437、236735、236930、237079 |
| 号码/生肖 | 号码12px/800；生肖9px #9aa5b4 | 237437、237512 |
| 盈亏 | 正数红 #dc2626；负数绿 #16a34a；中性 #526071 | 250285、250370、250453 |
| <=1180px | 汇总移至上方、主内容单列、号码表2列、筛选换行 | 132476、251451 |
| <=900px | 头栏改纵向；号码表1列 | 136544、199269 |
| <=760px | 主区padding10，卡片padding10，表格最小宽420横滚 | 251780 |
| <=640px | 隐藏部分logo文字，图标按钮，导航压缩 | 200567、273691、274959 |
| 显式mobile模式 | `mobile=1` 加 `.mobile-business`；另有移动业务专用布局 | 289438起 |

## 复核与重放

在 `D:\liuhecai` 执行：

```powershell
python tools/research/collect_assets.py
python tools/research/extract_static.py
node tools/research/ast_inventory.cjs
python tools/research/css_inventory.py
rea analyze-javascript-application D:\liuhecai\docs\evidence\source-assets --json > docs/evidence/rea-static-evidence.json
python tools/research/summarize_evidence.py
```

`ast_inventory.cjs` 使用本机已安装 rea-agents 所带的 `@babel/parser`，脚本中的依赖搜索路径在其他机器需调整。重新联网采集可能取得新版本资源，应保留旧 manifest/hash 并单独比较，不把新旧版本混作同一证据。要复核当前结果，直接读取已保存资源即可，不必重跑网络采集或大型 REA 分析。

尚不能从这些资源证明：真实后端数据表、完整解析语法/OCR、每种中奖及返水舍入公式、当前所有角色运行权限、付费扣款及返佣最终落账、客户端采集实现。上述内容需要受控样例、接口契约或指定可测试环境后才能做一致性验收。
