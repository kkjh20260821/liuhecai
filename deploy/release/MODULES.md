# 模块与页面结构

MySQL业务员配置保存：`NormalizedBusinessRepository.php` 将接口秒/微秒版本令牌精确投影到 `updated_at DATETIME(6)`，避免新增/编辑返回500；API乐观锁令牌保持不变，无新DDL。下注原单配置快照、七球结算及撤销使用既有事务。

| 模块 | 网页入口 | Vue代码 | PHP代码入口 |
|---|---|---|---|
| 登录与会话 | /login | src/views/LoginView.vue、src/router.js | AuthService.php、AdminAuthService.php |
| 数据中心 | / | src/views/DashboardView.vue | DataCenterService.php、DataCenterSettlementProjection.php |
| 数据中心权益与来源 | / | DashboardView.vue、DataCenterTable.vue：原始金额非零可打开来源；缺少次数字段不隐藏赔率/原单。按权益显示次数和业务员筛选，当前账号权益失效清空旧范围 | 复用只读快照/分页来源及服务端权益校验，无新增DDL |
| 数据中心异步归属 | / | DashboardView.vue：账号/彩种/期次/玩法/人员范围同步失效，15秒读取超时与取消；补货迟到回执隔离、原请求幂等恢复 | 复用已有补货日志接口，已保存操作不会因切换而撤销，无新增DDL |
| 投注来源明细 | /（金额来源弹窗） | src/components/DataCenterSources.vue：八列历史明细、时分秒、10条分页、超时/归属隔离 | DataCenterService.php，读取历史配置与原单，未知占成保留— |
| 业务员与下注 | /sales、/sales/add | src/views/SalesView.vue、SalesFormView.vue | PlayRules.php、PlayConfig.php、ApiController.php |
| 尾数连选号 | /sales → 尾数连 | TailCombinationEntry.vue、tail-entry.css：二至五尾连、彩球卡片、普通/胆拖、A/B参数及响应式汇总；保留组合二次确认 | 复用手工组合下注/回执/逐注接口，含0尾按B档，既有权限/禁录/期次校验，无新增DDL |
| 连码、不中及生肖连 | /sales → 对应玩法 | CombinationEntry.vue、combination-entry.css：21子玩法、普通/胆拖、五列号码及选择状态、当期生肖彩球卡片；生肖预览按年度配置排序 | 复用组合下注/回执/逐注接口；不中恰好选满1注、生肖含本年按B档，无新增DDL |
| 平码、平特尾及平特肖 | /sales → 对应玩法 | DirectAmountEntry.vue、direct-entry.css：49号码五列金额表、10尾/12生肖四列表、当期映射和逐行A/B赔率；一次点击保存 | 复用手工下注/原请求恢复/逐注快照接口，按显示顺序提交，无新增DDL |
| 手工下注归属 | /sales | SalesView.vue：确认/请求/回执绑定账号、业务员、彩种与期次；忽略切换或卸载后的旧回执，同归属复用原requestId恢复 | 复用既有手工提交与回执接口，无新增DDL |
| 下注确认与休市 | /sales | CombinationConfirmDialog.vue、manualFlow.js：前100组预览/档位；HongKongIntakeWarning.vue、useHongKongIntakeWarning.js：完整排期判断及手工/快捷共用提醒 | 复用issues读取及三类手工下注、快捷任务，无新增DDL |
| 快捷解析与任务 | /sales | src/components/QuickEntry.vue、QuickTraceDialog.vue | QuickParser.php、QuickTraceService.php、QuickTaskService.php |
| 解析过程展示 | /sales订单解析弹窗 | QuickTraceResult.vue、domain/quickTraceDisplay.js、quick-trace.css：选号结构/计价公式、声明差额、逐段提醒、兼容记录与返回解释；部分可执行但不可保存时仍显示整单阻断 | 复用已有只读trace与原单修改接口，不改变本金、注数、解析身份或结算 |
| 已验证解释候选 | /sales订单解析弹窗 | 载入候选后重新试算，原单不会自动保存 | QuickInterpretationSearch.php、QuickTraceService.php：支持词上的有界单字删除，候选整单严格复核，无新增DDL |
| 录入起始词与短复式 | /sales快捷录单/解析过程/原文修改 | 复用同一网页界面和任务回执 | QuickEntrySyntax.php、QuickCompoundSyntax.php、QuickParser.php：有条件规范“特吗/复始”、单字“复”、起始“是”；engine v17/preview v19/trace v20，保留原文与金额块及UTF-16来源 |
| 图片留存与人工核对 | /sales | src/components/QuickImageCaseDialog.vue | QuickImageCaseService.php、ImageOcrWorker.php、ImageOcrEngine.php |
| 订单、业绩与导出 | /bet-details、/sales | src/components/OrderList.vue、src/domain/orderRead.js、orderImages.js | OrderQuery.php、OrderDisplayProjection.php、OrderExportService.php |
| 订单下方插入 | /sales订单行 | OrderInsertDialog.vue、order-insert.css：源720px编辑弹窗、原文引用/焦点、相同原文原请求重试、归属切换及卸载取消等待 | 复用insert-after和逐单回执接口，后端解析/顺序/金额/结算保持，无新增DDL |
| 业务员子项明细 | /sales订单原文 | OrderItemsDialog.vue、order-items.css：原文、六列表格、彩球/生肖、错误行、中奖标记；稳定ID删除/原请求重试、成功后读失败保留内容、超时及归属隔离 | 复用items与删除接口，读取原单/已保存结算快照；零派奖WON保留，结算试算独立层，无新增DDL |
| 特码长表阅读 | /sales | src/state/useWorkbenchViewport.js：缩放/同范围刷新保留可见行，桌面辅助横向滚动条 | 复用原订单读取，不改资金或存储 |
| 长表优先刷新 | /sales后台刷新 | OrderList.vue、domain/workbenchRefresh.js：首个可见行确定四页优先组，最多4个并发读取；所有分页版本/汇总/额度一致后按自然页序提交，缩页与失败保持一致性 | 复用已有单页GET；无后端业务或DDL变化 |
| 工作台刷新调度 | /sales | OrderList.vue、domain/workbenchScheduler.js：随机首延迟、2秒签名轮询、连续提示提前同一个任务；成功回读后的相同签名30秒内不重复完整读取，主动录单仍立即回读 | 复用只读工作台签名，不改变订单或结算金额 |
| 跨标签业务提示 | /sales | domain/businessRefresh.js、api.js、SalesView.vue、OrderList.vue：成功业务写入及快捷完成发固定刷新提示；BroadcastChannel及storage回退，接收方只复核自身授权范围，不接收订单/金额 | 原有接口授权及原单回执保持，无新DDL |
| 可见金额回读 | /sales关闭自动时 | domain/visibleMoney.js、OrderList.vue：通知/恢复可见后读取当前位置起最多两页，稳定ID及原文/金额/配置一致才更新已保存财务回执；不插删旧表 | 后端原单/回执只读，旧整表导出仍需通过版本校验 |
| 结算试算、复核及撤销 | 订单子项/后台开奖管理 | src/components/ReferenceSettlementDialog.vue、AdminLotteryManual.vue | ReferenceSettlementCalculator.php、IssueSettlementService.php、SettlementReviewService.php |
| 通知断线恢复 | 结算侧栏、反馈、奖励 | feedbackStream.js、streamRetry.js、RewardsView.vue：指数基准75%–100%随机等待，online合并为一个重试，活动连接保持、认证失效终止 | 通知只触发授权JSON重读，不修改已保存结算或钱包金额 |
| 开奖与期次 | /issues | src/views/IssuesView.vue | AdminLotteryService.php、LotterySyncService.php、IssueSchedule.php |
| 账户、设备与邀请 | /subscription、/devices、/rewards | src/views/AccountView.vue、RewardsView.vue | MembershipPurchaseService.php、AccountDirectory.php、InvitationService.php |
| 反馈与教程 | /feedback、/tutorials | src/views/FeedbackView.vue、TutorialsView.vue | FeedbackService.php |
| 管理后台 | /dfh-control-75d3957c717019e8 | src/views/AdminView.vue、src/components/Admin*.vue | app/support/Admin*.php、安全控制器及服务 |
| 财务授权入口 | /dfh-ledger-4f87c2a91b6d/login | src/views/AdminLoginView.vue、AdminView.vue | AccountingAccess.php、AdminFinance.php |

Vue路径相对frontend；PHP服务路径相对backend/app/support。统一API路由在backend/config/route.php，主要控制器为backend/app/controller/ApiController.php。

数据库迁移在backend/database/migrations，001–025共25份：基础状态与领域表、账务/授权/反馈、快捷任务与修改审计、导出/公告/邀请/配对、账务投影/套餐、安全存储、订单/期次/补货关系投影、整期结算、整期删除及当期统计。实际运行同时使用app_state兼容状态和关系投影，不能只备份其中单张表。

Windows可选OCR与资源采样脚本在tools/windows-*.ps1及windows-resource-probe.vbs。未配置OCR时仍可留存原图并人工核对；不包含Windows/Android原生客户端。

## 整期清理网页进度

开奖管理→删除→核对范围→三步任务进度。丢失提交/继续/取消回执后自动读取原任务，不重复提交；准备前没有百分比，最终完成仅认COMPLETED。可返回后再次查看进度、暂停原因和清理结果。PHP/表结构/金额算法未改，本地范围差异见LIMITATIONS。

## 工作台读取失败边界

签名GET临时失败保留已确认列表，不继续整表读取；401/403或业务员/玩法访问拒绝清除旧表、汇总、选择、对话框和导出，正常响应恢复后重新读取。请求generation阻止较早拒绝回执清除明确刷新后的新表。仅Vue变化，后端、表结构、金额算法保持。

## 期次与开奖结果清理（迁移026）

新整期清理任务的最终事务移除活动目录期号、全部draw_results版本及当前指向；任务完成、最后一批和目录变更一起提交，故障一起回滚。保留私有财务/原始审计。删除当前期后current=NULL，管理员可明确指定尚存期或填写新期号/未来时间，系统不改投历史期；另一彩种仍可录单。新增026将SQL当前指针改为可空，26迁移/84表。旧任务不自动补删。

## 删除任务提示条

开奖管理工具栏下显示当前彩种的活动/失败任务，关闭进度窗可后台运行并从提示条重开。已关注任务到达完成/暂停可再次显示，确认完成后本页收起。编辑/确认窗口期间不抢占。按taskId隔离同期期次的两代任务，找不到指定任务只允许重查。AdminDeletionTasks.vue、deletionTasks.js及源CSS组成，后端/迁移/金额不变。
