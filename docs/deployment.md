# 运行、数据库与部署

**全新安装请先看[详细部署手册](deployment-guide.zh-CN.md)。** 该手册以当前26个迁移/84表为准，完整列出Ubuntu/MySQL/Nginx/HTTPS/systemd、账号初始化、备份恢复与升级。本文后续保留了历史模块交付记录，旧阶段的表数、端口及“尚未实现”描述不代表当前版本。

2026-11-28最新交付：[删除任务提示条](./deletion-task-strip-implementation.md)：关闭运行窗后继续查看，实际工作器完成/暂停可重新显示，确认终态后本页收起；同一期两代按任务id隔离，找不到任务不误开新删除。源状态4组16快照、模板6组96几何0差异、新网页6/相关回归20、239单元/241模块构建及21项干净包验收通过。[源码运行ZIP](../releases/dafuhao-web-20261128-094343.zip)956文件，5份前端生产文件变化、608份后端字节保持；26迁移/84表及日常37业务键/28单/12人员/2反馈保持。源管理员实际回执、非零财务与全站等价仍未证明。

2026-11-28此前交付：[整期清理期号及开奖结果](./issue-catalog-deletion-implementation.md)：最终事务移除活动期号、全部开奖版本与当前指向；删除当前期后明确留空，管理员可恢复尚存期/开新期，不自动改投历史期。新网页2/原清理3/进度3/开奖7/结算5/完整快捷28/开奖页9、PHP622/MySQL49（含真实webman HTTP15与两次重启）、234单元/238模块构建及21项干净包验收通过。[源码运行ZIP](../releases/dafuhao-web-20261128-042745.zip)952文件，新增026迁移、仍84表，原25迁移字节保持；日常37业务键/28单/12人员/2反馈保持。旧完成任务不自动补删；源成功删除策略、非零财务和全站等价仍未证明。

2026-11-28此前交付：[工作台签名失败边界](./workbench-read-failure-implementation.md)：503/断网/超时不再落入整表读取；403等拒绝清除旧订单、选择和弹窗，过期拒绝不影响新表。基线额外整表2→0、拒绝后旧单2→0；源失败分支6组、新网页5/原调度5/真实金额2/可见页优先6、233单元/238模块构建及21项干净包验收通过。[源码运行ZIP](../releases/dafuhao-web-20261128-040843.zip)951文件，仅OrderList前端生产文件变化，607份后端、25迁移/84表及日常37业务键/28单/12人员/2反馈保持。当前7个发布增量已复核，初始全站、源非零财务及删除期号/开奖范围仍未等价证明。

2026-11-28此前交付：[整期清理进度与回执恢复](./issue-deletion-current-implementation.md)：三步进度、暂停原因/结果再查看；真实提交丢失回执后从UNKNOWN自动读回COMPLETED，仍仅提交1次。源模板15组/792项几何对照0差异，新网页3/回归15/233单元/238模块构建及21项干净包验收通过。[源码运行ZIP](../releases/dafuhao-web-20261128-040114.zip)951文件；5份前端生产文件变化，607份后端、25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源删除期号/开奖结果语义、后台成功回执、非零账务与全站等价仍未证明。

2026-11-28此前交付：[关闭自动后的可见金额回读](./visible-money-implementation.md)通知/恢复可见时最多读当前位置起两页，结构/版本/回执校验后更新财务，原文/选择/阅读位置保持；真实派奖470/净额450.80、零派奖0及撤销未知回读通过，旧CSV版本409。源函数4组、新网页8/原跨标签7/调度5/实际回执2/订单4通过；229单元/236模块构建、21项干净验包通过。[源码运行ZIP](../releases/dafuhao-web-20261128-034722.zip)949文件，2份前端生产文件变化、607份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源后台其他增量与非零账务及全站等价仍未证明。

2026-11-28此前交付：[网页跨标签业务提示](./business-refresh-implementation.md)接通成功写入/快捷完成→固定无业务正文提示→其他标签提前自身签名读取，频道及storage回退可用；真实7.50元录单提示从0→1，表单12.34元逐注回读。3组源闭包对照、新网页7/原调度5/手工10/订单4/实际回执2/快捷重点4通过；222单元/235模块构建和21项干净验包通过。[源码运行ZIP](../releases/dafuhao-web-20261128-033502.zip)947文件、4份前端生产文件变化、607份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源自动关闭时可见金额patch及非零账务等价仍待完成。

2026-11-28此前交付：[工作台刷新调度与签名复核](./workbench-scheduler-implementation.md)对齐随机首延迟、2秒签名轮询和提示只提前已有任务；相同签名30秒内不重复整表读取，失败/草稿不占用成功检查点，主动录单仍即时回读。上一发行包基线重复2次→当前0次；3组源时序/10次检查点、新网页5/原工作台13/优先页6/阅读3/实际回执2/快捷重点4通过。217单元/234模块构建及21项干净验包通过。[源码运行ZIP](../releases/dafuhao-web-20261128-032039.zip)945文件，2份前端生产文件变化、607份后端保持；25迁移/84表和日常37业务键/28单/12人员/2反馈保持。源跨标签/自动关闭可见金额分支及非零财务等价仍待核实。

2026-11-28此前交付：[工作台可见页优先刷新](./workbench-priority-refresh-implementation.md)按当前发布四页分组优先读取，500行第10页从先1改为先9/10，最终自然排序且锚点0px；版本/汇总冲突、失败、自动关闭和缩页不混合旧新金额。源函数21组对照、新网页6/原阅读3/工作台13/订单4/实际回执2/快捷28通过；211单元/233模块构建及21项干净验包通过。[源码运行ZIP](../releases/dafuhao-web-20261128-030510.zip)943文件，2份前端生产文件变化，607份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源其他调度/后台增量及非零财务等价仍未证明。

2026-11-28此前交付：[通知重连与当前源站复采](./stream-retry-implementation.md)重新只读采集64份公开资源及当前期/数据中心/9行全零结算；按新发布脚本接入75%–100%随机退避、online单次调度和有效连接保持。3组源函数对照、新网页3/原侧栏3/反馈6/奖励21项通过，203单元及232模块构建、21项干净验包通过。[源码运行ZIP](../releases/dafuhao-web-20261128-025615.zip)941文件；3份前端生产文件变化，607份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源可见页刷新与后台增量仍待复核，源非零财务和全站等价未证明。

2026-11-28此前交付：[数据中心权益与原单来源](./data-center-access-implementation.md)修复缺少次数时13单来源入口消失/赔率隐藏，按源权限分支显示次数与业务员筛选，同账号权益变化清除旧范围。新增网页5项、原数据中心11/归属7/窗口1/实际结算3项通过；[源码运行ZIP](../releases/dafuhao-web-20261128-024259.zip)938文件、21项干净验包、197单元/231模块构建通过。仅2份Vue变化，607份后端逐字节保持；25迁移/84表及日常37业务键、28单/12人员/2反馈保持。缺少次数字段为受控DTO分支，源风险预测及完整等价仍未证明。

2026-11-28此前交付：[真实MySQL下注与结算矩阵](./financial-matrix-implementation.md)完成港澳29玩法140笔录单、GROSS/NET共280次逐注核对及4次结算/撤销；Nginx→webman→MySQL共97项通过，独立Decimal核对七项金额，变更当前配置后仍按原单快照结算，重启及幂等回读通过。修复MySQL业务员新增/编辑微秒令牌投影，无新DDL。最新[源码运行ZIP](../releases/dafuhao-web-20261128-021909.zip)938文件、21项干净解压验收、197单元及231模块构建通过；前端保持。25迁移/84表及日常37业务键、28单/12人员/2反馈保持；源非零财务与全站等价仍未证明。

2026-11-28此前交付：[业务员投注子项弹窗](./order-items-dialog-implementation.md)补齐原文、六列表格、彩球/生肖、解析错误和中奖标记；删除成功后读取失败保留内容，15秒读取及归属/卸载保护，嵌套确认/试算焦点与层级可用。新增网页12/真实结算2项、30→20元子项删除及最终REMOVED、470元中奖与零派奖WON/撤销回读；9种留存模板CSS重放1872项0超差（数值容差0.1px，隐藏本地刷新/试算附加按钮）。原订单4/试算4/回执2/完整快捷28/单元197/231模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-020124.zip)938文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。无新DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。

2026-11-28此前交付：[订单下方插入弹窗](./order-insert-dialog-implementation.md)对齐720px编辑器、原文引用和初始焦点，修复彩种切换保留旧弹窗；账号/人员/市场/期次及卸载取消等待、忽略迟到回执，已保存插入仍可回读。相同提交原文改后还原仍复用原请求。新增网页11项、实际多玩法5.75元插入/逐注回读与超时恢复，三宽度270项留存模板CSS重放0超差（数值容差0.1px）；原订单4/结算回读2/单元197/229模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-014229.zip)936文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。无新DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。

2026-11-28此前交付：[平码、平特尾与平特肖金额页](./direct-entry-implementation.md)补齐49号码五列表和10尾/12生肖四列表、号码映射与逐行A/B赔率；按显示顺序单击保存，保留原请求恢复及新编辑金额。新增网页6项、3单71项17.75元全选保存/逐注与回执回读，另7.25元原请求恢复；9种保留模板/原CSS重放10557项几何及样式0超差（数值容差0.1px）。原手工10/归属9/工作台13/单元197/227模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-012859.zip)934文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。无新增DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。

2026-11-28此前交付：[连码、不中与生肖连选号页](./combination-entry-implementation.md)补齐21子玩法普通/胆拖、五列彩球及选择状态、当期生肖映射与A/B参数；生肖确认预览按年度配置排序，不中显示数字标签。新增网页6项、42单85注106.25元真实保存/逐注及回执回读；18种保留模板与原CSS重放、14868项几何/颜色0超差（数值容差0.1px）。原手工10/归属9/尾数5/工作台13/单元197/225模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-011417.zip)932文件、21项干净解压验收通过；5份前端文件变化、607份后端逐字节保持。无新增DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。

2026-11-28此前交付：[尾数连选号页](./tail-entry-implementation.md)补齐二至五尾连普通/拖头、彩球卡片、A/B参数和金额汇总。新增网页5项、8单32注80元实际保存及回读、四容器宽度7196项几何/颜色对照0超差（数值容差0.1px）；对照为留存模板与原CSS静态重放。原手工10/工作台13/单元197/224模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-010038.zip)929文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。清单解析版本从包内读取v17，无新增DDL；日常37业务键和28单/12业务员/2反馈保持。源非零财务及全站等价仍未证明。

2026-11-28此前交付：[录入起始词与短复式](./quick-entry-aliases-implementation.md)接通有条件“特吗/复始”规范、单字“复”和起始“是”，原文/金额块/UTF-16位置保留；中途声明和未知片段不自动入账。30条新源只读回执21范围内对照、9部分诊断/preview差异单列；原4条直接识别缺口关闭。服务109/MySQL13/新网页2/完整快捷28/结算复核1/解释回归66/11服务套件通过，包内197单元/222模块构建。最新[源码运行ZIP](../releases/dafuhao-web-20261128-004003.zip)927文件、20项验收通过；5份后端源文件变化，256份前端源码/dist保持。engine v17/preview v19/trace v20，无新DDL；日常37业务键和28单/12业务员/2反馈保持。全部词库、部分诊断及源非零财务等价仍未证明。

2026-11-28此前交付：[真实解释候选与明确修正](./quick-interpretation-search-implementation.md)接通已验证词上的有界单字删除；坏词仍不可保存，候选须载入并重新核对整单。22条新源只读回执（7条非空候选）投影、服务66、独立MySQL13、新网页2/2、完整快捷28/28、结算复核1/1、11项服务套件及干净包197单元/222模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-002348.zip)926文件、18项验收通过；仅新增/修改2份后端文件，256份前端源码及dist逐字节保持。trace v19、下注engine v16及25迁移/84表保持；日常37业务键和28单/12业务员/2反馈保持。完整词库/多编辑搜索、部分源直接错字别名及非零财务等价仍未证明。

2026-11-28此前交付：[解析过程的选号与计价展示](./quick-trace-display-implementation.md)对齐选号结构、计价公式、声明差额、警告及自动兼容记录；待复核原文按整单saveable阻断，勾选附言保留其他选项。283条保留trace/315子句共1276项纯函数对照、三宽度135项几何0差值、新增网页3/3、完整快捷28/28、订单结算回读2/2、单元197/197和222模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261128-000532.zip)925文件、干净解压16项验收通过；只改4份前端文件，605份后端逐字节保持。本轮几何属于源编译模板本地重放，解释候选搜索未实现；日常37业务键和28单/12业务员/2反馈保持，源非零财务及全站等价仍未证明。

2026-11-28此前交付：[数据中心异步读取与补货回执归属](./data-center-context-implementation.md)已补齐账号/彩种/期次/玩法/人员与代次保护、15秒读取超时/取消；切换后旧快照和已保存补货的迟到回执不能影响新页面，同范围重试复用原请求，已保存操作仍可回读。新增网页7/7、原数据中心11/11、实际结算/撤销及账户隔离3/3、真实窗口1/1、单元197/197和220模块构建通过。最新[源码运行ZIP](../releases/dafuhao-web-20261127-234428.zip)922文件，干净解压16项验收通过；770份应用源文件中仅DashboardView.vue变化，605份后端文件逐字节保持。日常37业务键及28单/12业务员/2反馈保持，源非零账本与全站等价仍未证明。

2026-11-28此前交付：[数据中心投注来源弹窗](./data-center-source-dialog-implementation.md)对齐八列、时分秒、金额格式、表内分页及遮罩；桌面800px，1440/390视口共64项几何与保留源CSS/静态模板重放差值0，非源站非空现场。新增网页6/6、原数据中心11/11、源格式15组及4个未知值保护、单元197/197、构建220模块通过。最新[源码运行ZIP](../releases/dafuhao-web-20261127-232835.zip)922文件、干净解压16项验收通过；生产只改DataCenterSources.vue，PHP/DDL/金额规则保持。日常37业务键及28单/12业务员/2反馈保持，源非零账本与全站等价仍未证明。

2026-11-28此前交付：[直接下注、组合清单和香港休市提醒](./manual-flow-implementation.md)按源发布流程对齐：四种金额玩法一次点击提交，组合确认显示前100个实际组合/A/B档位，120注真实回读300元；香港只在完整排期证明今日休市时提醒，取消保留输入，手工/快捷共用。源纯函数21、新网页10、原归属9、工作台13、单元197、219模块构建、新包16项验收和Nginx28项通过；快捷初次27/28，修正旧香港弹窗断言后定向2/2，28个唯一用例已覆盖。最新[源码运行ZIP](../releases/dafuhao-web-20261127-230728.zip)含922文件，旧包保留；PHP/DDL/规则保持。日常37业务键及28单/12业务员/2反馈保持，源非零账本与全站等价仍未证明。

2026-11-28此前交付：[手工下注归属与迟到回执](./manual-submission-context-implementation.md)已补齐账号/业务员/彩种/期次检查，切换后旧确认失效，同归属保留原requestId恢复。新增网页9/9、工作台13/13、单元188/188、213模块构建及新包16项验收通过；快捷初次26/28，独立复查后原始28项复跑全部通过，间歇性失败原因仍未确认，日志保留。最新[源码/运行ZIP](../releases/dafuhao-web-20261127-223531.zip)含917文件，旧包保留；生产仅SalesView.vue改变，PHP/DDL逐字节保持。日常37业务键及28单/12业务员/2反馈保持，源非零账本与全站等价仍未证明。

2026-11-28此前交付：[工作台长表缩放与滚动](./workbench-viewport-implementation.md)已补齐，缩放首行位移433.17→0.17px；新增网页3/3、工作台13/13、订单表12/12、单元188/188、构建213模块通过。最新[源码/运行ZIP](../releases/dafuhao-web-20261127-222222.zip)含917文件，干净解压16项验包及真实Nginx28项通过，旧包保留。仅Vue变更，无新DDL或结算规则变化；日常37业务键和28单/12业务员/2反馈保持。源非零账本及全站等价仍未证明。

2026-11-28代理结算闭环：[Nginx下注→保存七球→结算→撤销](./nginx-settlement-implementation.md)44项通过，实际30元单派奖470/退水1.20/净额441.20，订单/侧栏/数据中心/图片API一致；结算完成及撤销后重启保持原回执/原子项，旧提交仍UNDONE。原代理28项回归通过，日常37业务键及28单/12业务员/2反馈保持；本轮是JSON参考模型，不替代源非零账本、Linux/MySQL生产或TLS验收。

2026-11-28部署代理补验：[真实Nginx→Vue dist/webman](./nginx-deployment-implementation.md)28项通过，86个构建资产字节/MIME/缓存、30元下注幂等回读、SSE及19MiB原图上传/回读已实测；进程/端口释放，日常37业务键及28单/12业务员/2反馈保持。新增[简明部署入口](../deploy/README.md)，无产品代码或DDL变更；Windows实测不替代Linux/systemd/MySQL生产及TLS验收。

2026-11-28手工投注回读增量：[中文摘要、CSV及图片筛选](./manual-display-export-implementation.md)统一复用源兼容显示转换，原文/本金/子项/结算保留。12组源函数离线对照由9组不一致降为0；单元188、导出网页7、结算回读2、服务34及构建212模块通过，日常37业务键及28单/12业务员/2反馈保持。源手工单实际创建格式及服务端中文检索仍未证明。

2026-11-28争议导出增量：[CSV与图片识别金额](./disputed-order-export-implementation.md)已补齐，图片ERROR/取消行不计入有效投注汇总，正式净额仍读取原回执。源纯函数离线16组、单元186、导出网页6、结算回读2、订单表12及构建212模块通过；无新DDL，日常37业务键和28单/12业务员/2反馈保持。源争议单持久化及非零账本等价仍未证明。

2026-11-28工作台争议显示增量：[原金额与识别金额分开读取](./disputed-workbench-display-implementation.md)，逐页覆盖、标黄箭头、0/null及失败刷新保留已接通；统计与已保存回执保持账本口径。单元182/182、订单表网页12/12及最终样式专项2/2通过，构建212模块；日常37业务键和28单/12业务员/2反馈保持。本轮仅补客户端读取，源争议单创建/结算与争议导出等价仍未证明。

2026-11-28快捷保存门禁修复：[解析页与后台任务一致](./quick-review-gate-implementation.md)修复未声明复式的超量组合在trace待核却能自动生成40元订单的问题。预览保留暂算，队列及恢复PREVIEW均拒绝，明确复式/固定组/胆拖正常；混玩法和彩种无部分写入，图片录单回待核。服务44、图片记录4、MySQL14、完整快捷网页28/28、单元178及211模块构建通过；v16已部署，无新DDL，日常37业务键与28单/12业务员/2反馈保持。源正式任务写策略仍未证明。

2026-11-28条件组合增量：[别名、生肖号码池与结算](./quick-conditional-combination-implementation.md)依据26条源只读响应接通三全中数字路由、二/三全中生肖待核、四/五全中生肖、尾数固定组及显式复式展开；`二全中鼠牛各10`暂算10元而`二中二复式鼠牛各10`为280元。服务143、MySQL14、完整快捷网页27/27、单元178及211模块构建通过；v15已部署，无新DDL，日常37业务键及28单/12业务员/2反馈保持。任意条件DSL和源非零账本等价仍未证明。

2026-11-28平码选号增量：[生肖别名、尾数与结算](./quick-pingma-selector-implementation.md)依据29条新源只读响应，将`平码鼠各10`映射为平特肖1注10元，尾数仍展开普通平码并保留重复；包价、后续特码、混组拒绝及实际整期结算/撤销已贯通。服务147、MySQL16、完整快捷网页26/26、单元178及211模块构建通过。v14已部署，无新DDL（仍025/84表），日常37业务键及28单/12业务员/2反馈保持；源非零账本等价仍未证明。

2026-11-28省略计价词增量：[特码包价与待核尾段](./quick-bare-price-implementation.md)依据26条源只读响应修正`红波10`为总10元、`红波各10`为170元；`01 02 10`在特码为总10元，平码仍20元。多属性独立包价、部分诊断、队列/修改/结算本金已贯通。服务164、MySQL13、完整快捷网页25/25、单元178及211模块构建通过；v13已部署，日常37业务键及28单/12业务员/2反馈保持，无新DDL。

2026-11-28反馈页布局增量：[用户反馈空态/发布表单](./feedback-layout-implementation.md)依据源站四宽度8视图校正字体、容器、状态卡、列表留白和表单。840项几何测量差值均为0；反馈网页6/6、单元178/178、211模块构建通过。仅前端，无新DDL；日常37业务键及28单/12业务员/2反馈保持。非空源工单及源站非零结算仍未证明。

2026-11-28最新下注增量：[属性组/交集/分摊](./quick-property-composition-implementation.md)依据26条源trace接通特码多波色、命名集、头尾与生肖组、方向性交集、每组/每号码/整池包额；原顺序与重复号码保留。服务169、MySQL13、完整快捷网页24/24、单元178/178及211模块构建通过；解析身份v12，无新DDL，日常37业务键及28单/12业务员/2反馈保持。局部错误诊断及源财务等价仍有明确缺口。

2026-11-28最新结算增量：[订单/业绩/导出统一回执](./order-settlement-receipt-implementation.md)接通已保存玩家净额，修复零派奖中奖被显示未中及隐藏退水改变导出净额的问题。服务57、MySQL11、新网页2/2、原导出4/4、原订单表10/10、单元178/178及211模块构建通过；无新DDL（025/84表），日常37业务键及28单/12业务员/2反馈保持。源非零资金等价仍未证明。

2026-11-28最新下注增量：[操作附言“不要”](./quick-entry-note-implementation.md)依据27条源preview/trace响应接通独立价格、选号内附言、重复项拒绝、原文范围与原单修改；该词不表示排除/取消。服务138、MySQL13、完整快捷网页22/22、单元175通过；解析身份v11，无新DDL，日常37业务键及28单/12业务员/2反馈保持。

2026-11-28最新结算增量：[数据中心已保存结算回读](./data-center-settlement-implementation.md)已接通号码/组合、八类汇总与来源，明确玩家/收单方/占成后净额；仅使用已保存回执，撤销恢复未知，待结算/矛盾回执不显示部分合计。服务38、MySQL13、网页3/3、原数据中心11/11、单元175/175及211模块构建通过，无新DDL（仍025/84表）。日常37业务键及28单/12业务员/2反馈保持；源站非零公式与完整等价仍未证明。下文旧版本数字为历史记录。

2026-11-28最新下注语法：[连续选号与范围](./quick-number-sequence-implementation.md)依据28条源只读响应接通二位拆号、分隔/范围差别、尾数串、重复证据、胆拖与原文映射；服务161、MySQL13通过。解析身份v10，无新增DDL，日常37业务键及28单/12业务员/2反馈保持。

2026-11-28最新下注增量：[中文金额与财务大写](./quick-chinese-amount-implementation.md)接通共用PHP金额层、原文映射、包额/合计、队列和修改回读。34条源只读响应、服务170、MySQL13、快捷网页19/19、单元172与210模块构建通过；v9解析身份使旧任务重新核对，无新DDL，日常37业务键保持。

2026-11-28当前增量：[当期解析质量与原单统计](./current-document-statistics-implementation.md)已接通Vue/webman后台任务、真实解析与缓存、去重来源、原因/玩法/账户筛选及组织隔离。服务36、MySQL15、网页4/4、后台入口回归4/4、单元172/172与209模块构建通过；迁移001–025共84表，日常37业务键及28单/12业务员/2反馈保持。源后台任务成功语义仍未证明。下文旧版本数字属于历史阶段。

2026-11-28跨彩种清理续跑修复：精确提交回执允许共享工作台记录交错清理，拒绝内容变化/未提交绕过；快捷与OCR跳过冻结记录，迟到OCR不复活已删案例。跨彩种服务12、工作器6、MySQL10、删除网页3/3、真实OCR网页4/4及原业务服务回归通过；无新DDL/前端改动，日常37业务键与28单/12业务员/2反馈保持。[实现与复现](./deletion-overlap-implementation.md)。

2026-11-28整期删除已接通：所有账号范围统计、确认、持久后台任务、分批事务、未开始取消、失败续跑、丢响应查询及完成后期次封锁。服务34、MySQL13、网页3/3、原结算4/4与复核1/1、单元170/170、206模块构建通过。新增024两表，当前83表；日常37业务键及28单/12业务员/2反馈保持，未执行日常删除。[代码、范围与运行](./issue-deletion-implementation.md)。此前“未开放删除/81表”描述为对应历史版本；图片字节及私有审计保留，源真实删除语义仍未证明。

2026-11-28侧栏结算回读已接通：源形状`GET /api/bets/settlements`、正负金额、待结算/空账区分、SSE自动更新、断网保留上次值、彩种/账号与迟到响应隔离；服务29、MySQL9、网页3/3、原侧栏6/6、通知回归1/1、单元167/167、203模块构建通过。日常37业务键及28单/12业务员/2反馈保持，无新增DDL。[代码、语义与运行](./sidebar-settlement-implementation.md)。

2026-11-28待复核闭环已交付：历史原单重新解析、当前配置明确确认、多玩法拆单、带原因单条/批量软删除、丢失响应幂等恢复及手动重试原结算任务；服务27、MySQL12、网页完整流程1/1、结算网页回归4/4、单元160/160、构建201模块通过。复用023/81表，日常37业务键及28单/12业务员/2反馈保持。源资金语义及全站等价仍未证明。[使用、代码与复现](./settlement-review-implementation.md)。

2026-11-28本地整期结算与撤销已接通：后台按已保存七球和原单快照提交，订单/逐注/账号汇总/期次同事务保存；支持幂等重试、重启续跑、复核等待与原结果撤销。服务28、网页4/4、MySQL16、单元160/160、199模块构建通过。新增023迁移，当前新建库81表；日常28单/12业务员/2反馈及37业务键保持，未执行日常结算。[使用、事务与部署](./issue-settlement-implementation.md)。

2026-11-27选择池包总额交付：`包/共`按实际明细精确分摊，支持生肖展开、复式/胆拖、混合金额块和双地区；未声明复式的超长包额组合不可执行。31条源响应（含3条明确诊断差异）、98项服务、网页17/17、MySQL12项、单元154/154与194模块构建通过；预览v8保留37个非认证业务键及28单/12业务员/2反馈。[契约、实现与复现](./quick-package-total-implementation.md)。

2026-11-27合计核对升级：同步QuickDeclaredTotals、QuickParser、QuickTraceService、QuickTaskService、ParserRuleRuntime与Vue dist；队列空闲时备份、完整重启webman，无DDL、不seed。引擎v7已部署5180/8896并只读验收，原业务数据保持。精确步骤及回退限制见[合计核对交付](./quick-declared-total-implementation.md)。

2026-11-27复式语法升级：同步QuickCompoundSyntax、QuickHeaderPlan、QuickParser、QuickTraceService、ParserRuleRuntime及Vue dist，队列空闲后备份并完整重启webman；引擎v6，不seed，无新DDL。日常5180/8896已更新并保留28单/12业务员/2反馈与37个非认证键。SQL故障回滚、运行和回退限制见[复式交付](./quick-compound-implementation.md)。

2026-11-27共享标题语法升级：成套同步QuickHeaderPlan、QuickParser、QuickTraceService、ParserRuleRuntime，确认没有在途快捷任务后备份并完整重启webman；无新DDL，不seed。引擎身份为v5，旧队列证明会拒绝复用。日常8896已按原状态备份重启，并确认28单/12业务员/2反馈及37个非认证键不变。专项部署、验证及回退限制见[共享标题交付](./quick-shared-title-implementation.md)。

2026-11-27 邀请与返利接口增量：无查询 `GET /api/invites` 返回完整快照并附 `ownAccount/invites` 源别名，Vue本地筛选/搜索/10条分页；返利组织附 `nodes/ownRate/totalCount` 别名。单元154/154、奖励21/21、快照服务8项、预览GET、PHP lint 610文件0错误通过；5180/8896已更新且37个非认证业务键保持。[交付记录](./invitation-client-pagination-implementation.md)。









2026-11-27奖励协议拆分已部署至5180/8896；Vue与PHP必须配套更新，重启Webman，无新迁移、不运行seed。备份与精确运行/验证步骤见[奖励接口交付](./rewards-transport-implementation.md)。

## 当前网页端发布复核（2026-11-27）

当前预览仍为 `http://127.0.0.1:5180` + Webman `8896`。2026-11-27 当前工作区复验：前端全量单测 **140/140**、Vite **194 modules**；安全配置更新后 Playwright **10/10**、隔离 HTTP **44/44**、MySQL 8.0.43 隔离断言 **55 项**；全量 PHP lint **0 错误**。共享导航/路由巡检 **3/3**、帮助/下载 **2/2**；公开源站入口复核见 `docs/verification/live-public-recheck-final-2026-11-27.json`。账户中心视觉复核脚本会拦截非 GET 请求，并对本地反馈列表使用只读空态投影，不修改工单；不要把该脚本生成的源/本地截图当作业务数据迁移或后台写回验证。

移动壳最终 CSS 已按源站 390px 双行顶栏发布；同步更新 `frontend/dist` 后无需新增迁移，若后端代码未变化则无需重启 Webman。生产部署仍应成套替换前端 dist、保留当前 JSON/MySQL 状态并按下方回滚要求备份。

2026-11-27资金汇总筛选及后台流增量：`AdminView.vue` 新增独立流水号、会员、上级、付款人、套餐和渠道筛选，并订阅权限范围期次 SSE；隔离管理员资金浏览器与管理员流注销回归通过；`npm test` 139/139、Vite 194 modules、完整后台专项 `npm run test:admin` 17/17。

2026-11-27定时规则升级：同步 ParserRuleRuntime/Config、QuickTask/Trace、AdminParser/Regression 及 Vue 日期表单/领域校验和完整dist，确认快捷/图片/回归队列空闲后完整重启webman；无新迁移，MySQL仍使用001–022。旧预览、旧队列和旧回归作业因运行时升级需重新确认，不可仅改版本字符串。日常5180/8896已升级到 `literal-mapped-runtime-20261127-v4`；备份 `backend/runtime/preview-before-parser-scheduling-20261127-095402.json` 及同名 `.security`，原28单/12业务员/2反馈和39个非认证键保持。没有seed或在预览中创建规则/金标/案例。规则浏览器13/13、案例10/10、定时服务41/41、MySQL29/29及40/40通过；具体命令与回退边界见[定时规则交付](./parser-scheduling-implementation.md)。

2026-11-26 图片核对增量：成套发布 `QuickImageCaseService/ImageOcrWorker/QuickTaskService/ApiController`、Vue图片核对组件、OrderList及完整dist后重启Webman。无新迁移；MySQL需已有001–022。空body `/repair` 现在只返回建议，人工确认扩展携带rawText/requestId/可选traceCheck；旧接收客户端不得把建议回执当成订单成功。来源期号不再因重试更新为新期，跨期案例需先核实后重新提交。继续配套备份原图目录和数据库，等待图片/快捷队列及回归作业空闲，不运行seed。[实现、命令与回退约束](./image-review-implementation.md)。

该增量已更新至5180→8896，备份 `backend/runtime/preview-before-image-review-20261126.json`，原28单/12业务员/2反馈及12个业务键保持，日常OCR仍未配置。核验命令 `node tools/verification/verify-image-ocr-preview.mjs http://127.0.0.1:5180 --review`（仅用于紧接备份且没有其他合法业务变动时）。图片浏览器4/4、服务21/21、MySQL16/16及176模块构建通过；独立测试库已关闭。

2026-11-26 最新：图片OCR/人工修复代码已部署至5180→8896，日常预览保持 `IMAGE_OCR_ENGINE` 未配置。完整发布PHP、Vue dist及 `tools/windows-image-ocr.ps1`，Webman `max_package_size` 与Nginx `client_max_body_size` 均需32MiB以容纳20MiB原图的base64请求；应用仍限制原图20MiB。Windows自动OCR需系统PowerShell5.1、中文OCR语言组件、`proc_open`，设置 `IMAGE_OCR_ENGINE=windows`、`IMAGE_OCR_LANGUAGE=zh-Hans-CN` 后重启，使用具备IMAGE_BET/AUTO_PROCESS的账号。Linux引擎未接入。

本模块无新迁移，MySQL仍需001–022；数据库与私有原图目录 `DFH_IMAGE_CASE_STORAGE` 必须配套备份。升级前确认所有账号图片/快捷队列及回归作业空闲，不运行seed、不覆盖旧权益。预览备份 `backend/runtime/preview-before-image-ocr-20261126.json`，原28单/12业务员/2反馈保持；只读核验 `node tools/verification/verify-image-ocr-preview.mjs http://127.0.0.1:5180`。自动OCR测试使用隔离状态，日常预览未上传或修复图片。回放命令、真实引擎/MySQL证据及兼容回退要求见[本轮交付](./image-ocr-implementation.md)。

2026-11-26 最新：套餐查看上限/普通试用绑定已部署至5180→8896。前后端须配套发布并重启；无新迁移，但MySQL必须已有001–022。新注册试用天数/权限/上限来自当前TRIAL目录，DEMO_TRIAL_DAYS停用；旧账号数据/期限不迁移。备份 `backend/runtime/preview-before-order-view-limit-20261126.json`，原28单/12业务员/2反馈保留。58条浏览器、13项隔离MySQL、77项HTTP回归通过。部署核验、回退边界及运行命令见[本轮交付](./order-view-limit-implementation.md)。

2026-11-26 业务员目录/汇总增量已部署至 5180→8896，备份 `backend/runtime/preview-before-sales-directory-20261126.json`，无迁移、无 seed，原28单/12业务员/2反馈内容保留。`/api/salespersons` 返回不含 manager 的裸数组，Vue 合成管理员补货项；配套发布 API 解码与严格目录归一化模块。数据中心 summary 的原注额与占成后金额已分开，未知财务字段不填原注额。隔离 HTTP 77/77、浏览器29/29、单元121/121及构建通过；命令、边界与当前预览核验见 [本轮交付](./sales-directory-implementation.md)。

2026-11-26 工作台刷新签名增量：在保留 `runtime/preview-final-20261125.json` 内容的前提下，重启日常预览 webman（`8896`）加载 `WorkbenchReadSnapshot` 当前代码；重启前备份为 `runtime/preview-before-workbench-read-runtime-20261126.json`。当前接口 `GET /api/bets/workbench-read/orders` 已回读本地额度类比值和双市场显示范围，`/health` 与前端 `5180` 均返回 200。未运行 seed、未修改源站数据；恢复时停止 worker 并将该备份复制回状态文件后再启动。

2026-11-26 期次兼容增量：为加载 `GET /api/current-issue?lottery=macau|hongkong` 别名及兼容字段，日常预览再次重启 `8896`；重启前备份为 `runtime/preview-before-current-issue-alias-20261126.json`。未运行 seed；Webman smoke 66/66、开奖浏览器 8/8 通过。

2026-11-26 本地预览状态核对：一次 Webman smoke 误用了日常 `8896`，发现后停止进程并用 `runtime/preview-before-workbench-read-runtime-20261126.json` 恢复，未运行 seed。该基线恢复为 28 单/12 业务员/2 反馈，后端随后重启并通过 `/health`；只恢复本次 smoke 新增的状态，不清理备份中已有的记录。后续 HTTP smoke 必须使用独立 `verification-*` 状态和测试端口。

2026-11-26 数据中心汇总兼容增量：更新 `ApiController::summary` 后重启日常 `8896`，重启前备份为 `runtime/preview-before-data-center-summary-20261126.json`。仅用 GET 回读八行投影和非法范围 422；没有运行写入型 smoke，状态保持 28 单/12 业务员/2 反馈。

2026-11-26 数据中心详情读取增量：新增 `play-details`、`tema-numbers` 并注册 `tema-bet-records` 号码查询适配器；与汇总兼容代码一起成套重启 `8896`，重启前备份为 `runtime/preview-before-tema-bet-records-20261126.json`。只读 GET 回读49行/49行/分页来源，`/health` 200；隔离数据中心浏览器 10/10、服务 smoke 35/35。未知风险字段为 `null`；无表迁移、不运行日常写入型 smoke。

2026-11-26 客户端元数据兼容增量：注册 `/api/client-downloads/windows` 源站形状的只读路径；由于 `storage/client-releases` 当前没有发行文件，回读为 503 而非假成功。重启前备份为 `runtime/preview-before-client-windows-meta-20261126.json`；帮助页隔离回归 2/2，健康检查 200。

2026-11-25后台邀请代理升级：5180/8896已更新，原28单/12业务员/2反馈及33个非认证键保持；备份 `runtime/preview-before-admin-invites-20261125.json`。同步 `AdminInviteService.php`、`ApiController.php`、会员快照/Repository及完整前端dist，确认既有001–018迁移已应用后完整重启webman，不运行seed。默认 `ADMIN_TRIAL_INVITE_LIMIT=5`，可配置0；仅ADMIN_INVITES即可读取试用目录并创建。免费试用不写资金流水，内部超管父节点归集尚未贯通。接口、代码、隔离验证与回退约束见[邀请代理交付](./admin-invites-implementation.md)。

2026-11-25角色与域名升级：完整前后端已发布到5180/8896，备份 `runtime/preview-before-admin-roles-20261125.json`，33个非认证数据键内容不变。无需seed或新迁移。必须同步身份关联、鉴权、组织过滤和Vue；新增 `DOMAIN_PLATFORM_HOSTS`、`DOMAIN_TARGET_ADDRESSES`、`DOMAIN_BINDABLE_IPS`、`DOMAIN_CA_FILE`。生产HTTPS配置、保留Host、proc_open DNS子进程及至少两个HTTP worker要求见[角色交付的部署章节](./admin-roles-implementation.md)。当前单worker本机预览未配置公网目标，不能将保存域名当成上线。测试用33307 MySQL已正常关闭。


2026-11-25操作审计升级：成套发布前端 dist、`AdminAuditLog.php` 和 `ApiController.php`，完整重启 webman；无新迁移，不运行 seed。当前 5180/8896 已验证新审计查询、鉴权与默认分页，原 28 单/12 业务员/2 反馈及 17 个数据桶内容保留。备份 `runtime/preview-before-admin-audit-ui-20261125.json`；[模块、精确检查命令和限制](./admin-audit-implementation.md)、[预览回读证据](./verification/admin-audit-preview-http.json)。以下各阶段 PID 是当时历史值，操作前应重新核对端口归属。

2026-11-25套餐管理升级：同步新增 `MembershipCatalog.php`、`AdminPlanService.php` 及修改的Quote/ApiController/AdminMemberService，发布完整Vue构建并完整重启webman。报价前端必须支持LOCAL_CONFIGURED，不能只部署后端。无新迁移、无需重新seed。5180/8896已更新，后端PID24572，备份 `runtime/preview-before-admin-plans-20261125.json`；原15个业务/目录键内容不变。部署、隔离测试、只读预览复核与回退边界见[套餐交付](./admin-plans-implementation.md)。

2026-11-25会员管理升级：同步 `AdminMemberService.php`、`ApiController.php`、`AuthService.php`、`NormalizedBillingRepository.php` 和完整前端dist，完整重启webman。`/api/admin/members` 现为真实身份裸数组；旧财务分页读迁至 `/api/admin/finance-members`，财务钱包写和公开只读账本接口含义保留。无新迁移，MySQL复用001–015并在同事务同步账号投影。5180/8896已更新，备份 `runtime/preview-before-admin-members-20261125.json`，原12个业务区内容不变。范围/回放/普通管理员配置限制见[会员交付](./admin-members-implementation.md)。

2026-11-25统计明细升级：同步新增 `OrderDisplayProjection.php`、`SalesReportService.php` 及 `OrderQuery.php`/`ApiController.php` 读取出口，构建完整前端dist并完整重启webman。无表结构或数据迁移。5180/8896已更新，原进程环境与业务内容保留；本轮备份 `runtime/preview-before-order-table-20261125.json`。业绩API明确使用本地上海日历日口径，尚未验证源站非空日结算法。运行、38条浏览器及149项后端检查命令见 [本模块交付](./order-table-implementation.md)。回退须恢复配套前后端，保留当前业务数据。

更新：2026-11-24。当前可运行版本使用 Vue 3、Vite 6、PHP 8.1+、webman 2.2.5 / Workerman 5.2.4。依赖锁定在 `frontend/package-lock.json` 和 `backend/composer.lock`。

2026-11-27当前预览复核：Webman `8896` 已重启加载全平台临时禁录、TEMA只读配置和期次/订单 SSE，前端 `5180` 提供当前工作区代码；匿名 `GET /api/system/recording-status` 返回401，演示账号登录读取状态为200，默认未禁录；在 `frontend` 目录运行 `npm run test:preview-sse`（或 `python tools/verification/probe-preview-sse.py`）实测 TEMA 配置返回 `allowed/odds/rebateRate/shareRate`，两个流均返回200、`text/event-stream`及首个 `event: ready`。运行时状态仍是 `backend/runtime/preview-final-20261125.json`，最近一次发布备份为 `preview-final-20261125.json.before-tema-context-20261127-135720` 及 `.security` 同名前缀；后续本地核验登录变更了身份/会话元数据，订单、业务员、反馈、资金、队列、期次等业务区与备份逐项一致。不要用旧备份覆盖此后新增的合法业务状态。当前演示入口仍为 `local-demo-gate` / `demo@example.test` / `ChangeMe_12345`。

管理员期次事件流发布复核：继续同步 API Controller 后重启 `8896`，重启前状态备份为 `preview-final-20261125.json.before-admin-sse-expiry-20261127-142755` 及同名前缀 `.security`。管理员探针 `python tools/verification/probe-admin-sse.py` / `npm run test:admin-sse` 用本地演示超级管理员验证 `/api/admin/data-center/current-issue/events` 的 200、`text/event-stream`、`ready` 及注销后的 `auth-expired`；全栈只读探针确认匿名访问401。此次登录仅更新本地管理员会话/认证元数据，订单、业务员、反馈、资金和期次目录未触碰；不可用该备份覆盖之后的合法业务变化。

2026-11-27 首次启动补验：从无状态文件在 Windows 临时8897端口启动 `php windows.php`，health 200、匿名 auth 401，停止后临时状态清理；227个PHP文件 lint、Composer manifest校验通过。回执与验证边界见[`fresh-webman-start`](./verification/fresh-webman-start-2026-11-27.txt)。Linux/systemd/Nginx仍未在此 Windows 环境现场验证。

**当前预览核验（2026-11-25）：[http://127.0.0.1:5180](http://127.0.0.1:5180) → webman 8896。** 使用独立状态 `backend/runtime/preview-final-20261125.json`，资金演示关闭；本轮端口、`/health`与浏览器本地登录通过。该预览已包含最新权限/到期/报价接口，以下各阶段的旧端口描述保留为历史记录。5180/8896已在运行，不要重复启动或用种子脚本覆盖此状态文件。

反馈布局更新只需构建并发布前端dist，无后端重启或数据库迁移。专项4/4、单元27/27与118模块构建通过，见 [反馈布局交付](./feedback-responsive-implementation.md)。全新安装仍使用本节下方的默认5173/8787命令；已有安装须检查端口和配置后再启动。

2026-11-25补充：会员到期路由与奖励钱包界面使用现有身份/奖励接口，无新数据库迁移或环境变量；构建并部署完整前端产物即可，续费报价仍需此前新版后端。专项 `npm run test:membership-access` 自动使用独立状态和端口，不修改日常账号。行为、回放和正式支付限制见 [交付记录](./membership-access-implementation.md)。

2026-11-25业务模块权限补充：将新前端与PHP源码成套发布并重启webman主进程，新增邀请直属钱包接收人只读接口 `GET /api/invites/wallet-recipients`；无迁移及环境变量变化。旧PHP进程不包含该接口。权限映射、专项测试及回滚边界见 [权限交付](./business-access-implementation.md)。

2026-11-25安全配置补充：一并发布 Vue dist、SecurityController/中间件/安全存储等 PHP 文件，MySQL 模式应用 `019_security_runtime.sql` 后完整重启 Webman；JSON 模式无需建表，但安全事件存入独立 `.security` sidecar，备份/恢复必须与对应 `DFH_STATE_PATH` 一起处理。默认不配置 GeoIP 或 Nginx 入口日志，监控如实显示 UNKNOWN / 不可用；生产开启 `ENFORCE` 前先确认代理来源、管理员权限与 OBSERVE 样本。细节见 [安全配置交付](./admin-security-implementation.md)。

2026-11-26 数据中心展示窗口兼容：同步 `backend/app/controller/ApiController.php` 并完整重启 webman；无迁移。`GET /api/data-center/display-window` 在期次目录不含已验证 `displayAt/endsAt` 时返回 `available=false` 和 `null`，不会推导预测时间。预览 HTTP 回读见[验证 JSON](./verification/display-window-preview-http.json)；首次发布备份为 `backend/runtime/preview-before-display-window-20261126.json`，时间校验加固后的二次发布备份为 `backend/runtime/preview-before-display-window-precision-20261126.json`。

2026-11-26 首页窗口接线：Vue 首页在独立并发读取窗口和主快照后，仅对当前彩种/期号且时间范围有效的返回值显示“距开奖”倒计时；查询失败不会阻塞汇总。日常预览期次目录没有窗口字段，因此保持“时段未知”。新增 `npm run test:dashboard-window` 使用隔离 Webman 期次 fixture 做端到端验证，无额外迁移；部署只需同步完整 `frontend/dist`，PHP 若已含上述接口则无需再改。截图和日志见[集成回归](./verification/dashboard-window-browser-2026-11-26.txt)及[截图](./verification/local-dashboard-window-api-e2e-2026-11-26.png)。

2026-11-26规范化业务投影：MySQL正式环境同步PHP代码后，执行 `php scripts/migrate.php` 应用 `020_normalized_business_runtime.sql`、`021_normalized_issue_catalog.sql` 和 `022_normalized_replenishment_log.sql` 并完整重启webman；MySQL模式写入业务员、期次/开奖、目录成员、订单/明细及本地补货操作日志的同事务投影，读取目录成员/顺序、当前期、排期、来源元数据、结果版本、账号开盘偏好及补货操作历史均从关系表覆盖回兼容 `app_state` 形状。JSON模式及外部API结构保持不变。当前新库迁移共22项，77张表（含 `schema_migrations`）。隔离回归运行 `python tools/verification/run-normalized-business-mysql.py`（24项repository/事务断言）及 `python tools/verification/run-issues-http-mysql.py`（真实Webman HTTP/MySQL 25项验证，含本地补货幂等/故障回滚）；脚本分别启动专用 `*_validation` MySQL 并在结束后正常关闭，禁止连接日常或生产库。数据边界见[规范化业务契约](./normalized-business-runtime-contract.md)与[数据中心补货实现说明](./data-center-replenishment-implementation.md)。本地补货日志不扣款/下注/结算。

## 1. Windows 本地运行（已验证）

2026-11-25计价分组升级：本次同时更新前端dist和 `QuickParser.php`、`QuickTraceService.php`、`OrderReviewService.php`，待队列空闲后完整重启webman。无数据库迁移；旧试算校验值需刷新。当前5180/8896已通过版本与业务保留核验，备份/回退及命令见 [计价分组交付](./quick-scopes-implementation.md)。

2026-11-25原文解析升级：同步 `QuickParser.php` 与 `QuickTraceService.php`，确认没有运行中队列后完整重启webman主进程。无新数据库迁移、无需重建前端。旧preview/trace校验值需重新试算；当前8896已完成升级并经5180代理验证。状态备份和精确回放见 [原文归一化交付](./quick-normalization-implementation.md)。

要求 Node 22+、PHP 8.1+，启用 `json`、`mbstring`、`openssl`、`curl`、`fileinfo`，MySQL 模式额外需要 `pdo_mysql`。本机实际为 Node 22.19.0、PHP 8.1.34。

录单工作台支持可配置的全局临时禁录：设置 `RECORDING_BLOCKED_UNTIL` 为未来 Unix 秒时间戳，并可用 `RECORDING_BLOCK_MESSAGE` 自定义提示；未设置或已过期会自动恢复。禁录由 API 最终强制，覆盖直接下注、快捷任务、插入后录单、图片识别/修复入单及后台队列；原图登记和只读查看仍保留。发布后用 `php scripts/recording-status-smoke.php` 验证默认、倒计时、过期、非法配置 fail-closed 及队列暂停行为；在 `frontend` 目录运行 `npm run test:recording-http` 验证真实隔离 Webman 登录后的 200/409 回执和业务状态未变，再运行 `npm run test:workbench -- --grep \"global recording pause\"` 验证网页控件。

```powershell
Set-Location D:\liuhecai\backend
php composer.phar install --no-interaction
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php scripts/seed-demo.php
php windows.php
```

本目录的 `windows.php` 调用真实 `support\App::run()`。由于 `config/server.php` 配置了 HTTP listen，当前锁定版本可直接在 Windows 启动一个 Workerman 进程。`php start.php start` 也已验证，不使用 PHP 内置服务器。Windows 采用前台单进程，终端 Ctrl+C 停止；Linux 才使用多进程和守护命令。

升级 PHP 接口后必须停止旧的 `windows.php` 进程再重新启动；例如设备列表响应形状等控制器/服务改动不会被已运行的 worker 热加载。重启前备份 `runtime` 中实际使用的状态 JSON 及其 `.security` sidecar，禁止用 `seed-demo.php` 覆盖日常预览。

当前 `ApiController::json()` 成功 envelope 的 `code` 按源站为字符串 `"0"`；错误 envelope 仍使用原字符串业务码。旧 worker 可能继续返回数字 `0`，前端短期兼容两种形状；发布后应完整重启，避免同一预览混用协议版本。

Windows 日常预览可用带归属校验的脚本重启并自动备份状态（默认只检查，不停止进程）：

```powershell
.\tools\deploy\restart-webman-preview.ps1 -Port 8896
.\tools\deploy\restart-webman-preview.ps1 -Port 8896 -Restart -Confirm:$false
```

2026-11-27已用该脚本完成日常8896重启；重启前后的订单、业务员、反馈、钱包、补货和期次目录均保持一致，健康/匿名边界/登录后DTO证据见 `docs/verification/preview-restart-2026-11-27.json`。

```powershell
# 第二个终端
Set-Location D:\liuhecai\frontend
npm ci
npm run dev -- --host 127.0.0.1
# 浏览器：http://127.0.0.1:5173
```

Vite 将 `/api`、`/health` 代理到 `127.0.0.1:8787`。前后端保持同源 Cookie。不要把 `VITE_API_BASE` 指向原站。

### 只读部署探活

已有预览使用 `5180 → 8896`；全新安装按上方命令通常使用 `5173 → 8787`。可用以下脚本检查任一组本地端口：

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-local-stack.mjs
# node tools/verification/verify-local-stack.mjs http://127.0.0.1:5173 http://127.0.0.1:8787
```

脚本只读取首页、下载页、健康端点和匿名拒绝边界，结果写入 `docs/verification/local-stack-health.json`；不会登录、创建订单、修改钱包或触发其他业务写操作。

## 2. 配置字段

| 字段 | 用途 |
|---|---|
| `APP_ENV`, `APP_DEBUG` | 环境标签、是否返回详细异常；公开环境将 debug 设为 false |
| `APP_HOST`, `APP_PORT` | HTTP 监听，默认仅 127.0.0.1:8787 |
| `APP_TIMEZONE` | 时间输出，默认 Asia/Shanghai |
| `APP_KEY`, `APP_ORIGIN` | 预留配置，当前未用于加密或 CORS，不能依赖它们提供保护 |
| `DB_DRIVER` | `json` 或 `mysql` |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_CHARSET` | MySQL 连接，当前字符集固定 utf8mb4 |
| `DEMO_ACCESS_CODE`, `DEMO_LOGIN`, `DEMO_PASSWORD` | 入口口令与初始业务身份；不是源站凭据。首次成功登录后身份及密码哈希保存在状态中，后续改密不会被环境初始值覆盖 |
| `DEMO_INVITE_LIMIT`, `DEMO_TRIAL_MAX_PARENT_DEPTH` | 试用邀请名额与最大父级深度，默认5、1。新注册天数/权限/查看上限来自当前TRIAL目录；DEMO_TRIAL_DAYS已停用。草稿不占名额 |
| `DEMO_ADMIN_LOGIN`, `DEMO_ADMIN_PASSWORD` | 首次成功登录时初始化独立管理员凭据；之后以持久化密码哈希为准，改环境变量不会重置已保存密码。管理员本人可在后台或财务工作台改密，成功会撤销该管理员全部会话 |
| `ACCOUNTING_DEMO_CODE` | 可选的固定财务演示码；设空禁用。实际临时码由财务管理员生成 |
| `SESSION_TTL_SECONDS` | 新业务会话有效期，默认 43200 秒、最低 900 秒；独立管理会话 12 小时，财务会话 1 小时 |
| `COOKIE_SECURE` | HTTPS 部署设 true，为业务、管理员与财务认证 Cookie 加 Secure；本地 HTTP 用 false |
| `REMEMBER_TTL_SECONDS` | 显式持久登录授权的有效期，默认 30 天；当前前端保持源站关闭记忆登录的状态 |
| `AUTH_FAILURE_LIMIT`, `AUTH_FAILURE_WINDOW_SECONDS` | 验证失败限流，默认 6 次/300 秒；触发 429 与 Retry-After |
| `ALLOW_DEMO_SEED` | 只有 true 时种子脚本可执行；不覆盖已有状态 |
| `WEBMAN_WORKERS` | Linux HTTP 进程数，Windows 固定 1 |
| `QUICK_WORKER_ENABLED` | 默认启用快捷原文队列定时器；设 false 停止该进程处理任务，已接收任务仍保存在状态存储 |
| `DFH_STATE_PATH` | JSON 状态文件绝对路径；独立测试实例必须与日常预览使用不同路径 |
| `DFH_FEEDBACK_STORAGE` | 反馈私有截图目录，默认 `backend/storage/feedback-attachments`；不要置于 public/，备份时与状态一起保留 |
| `SECURITY_STATE_PATH` | 安全模块独立 JSON sidecar 目录；留空时使用 `${DFH_STATE_PATH}.security`，不得与业务状态目录重合 |
| `SECURITY_WORKER_ENABLED` | 安全采集器开关；默认启用，只有明确停用采集时设为 `false` |
| `SECURITY_TRUSTED_PROXIES` | 受信代理 CIDR 列表，逗号分隔；默认空，只使用 Webman TCP 对端地址 |
| `SECURITY_ALLOWED_HOSTS` | 可选的额外可信 Host 白名单，逗号分隔；不设置时仍保留内置 localhost / APP_ORIGIN 检查 |
| `SECURITY_EDGE_LOG_PATH` | 可选的本机 Nginx JSONL 请求完成日志；未配置时入口指标不可用，不推算为 0 |
| `SECURITY_GEO_PATH` | 可选离线 CIDR 地理数据 JSON；没有匹配时来源地点保持 UNKNOWN / PRIVATE |

进程显式环境变量优先于 `.env`。修改任一配置后须重启整个 webman 主进程，不能只 reload worker；启动与工作进程均使用 immutable dotenv。原因、MySQL HTTP 验证和回放见 [启动验证](./mysql-http-verification.md)。

当前预览支持试用下级账号的草稿、注册、组织查询、备注/比例、删除和后台停用/启用；每个账号的业务员、订单、快捷任务、回执和导出额度独立存储。本地账务演示默认关闭：可配置 `BILLING_DEMO_MODE=true` 与 `DEMO_BILLING_PLANS` 启用模拟钱包入账/续费及邀请返利；演示价格/权益不代表源站。MySQL 模式已接入规范化账务镜像与流水读取，详细范围见第 3 节；其他业务仍使用 app_state。后台手工单账本调整已实现，支付、结算及剩余权限能力见交付状态。

## 3. MySQL 建库、迁移、种子

要求 MySQL >= 8.0.16。以下由数据库管理员在新库执行；替换示例密码，不复用系统 root 账号给 API：

```sql
CREATE DATABASE dafuhao_rebuild CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dafuhao_app'@'127.0.0.1' IDENTIFIED BY 'replace-with-your-app-secret';
GRANT SELECT, INSERT, UPDATE, DELETE ON dafuhao_rebuild.* TO 'dafuhao_app'@'127.0.0.1';
CREATE USER 'dafuhao_migrator'@'127.0.0.1' IDENTIFIED BY 'replace-with-your-migration-secret';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON dafuhao_rebuild.* TO 'dafuhao_migrator'@'127.0.0.1';
```

使用迁移账号配置 `.env` 的 `DB_*` 后：

```bash
cd backend
php scripts/migrate.php
php scripts/seed-demo.php
```

迁移有数据库互斥锁、文件校验摘要和重复执行检查；MySQL DDL 隐式提交，因此每个 CREATE 使用 IF NOT EXISTS，允许中断后重跑。已应用文件不可修改，应新增迁移。然后将 `.env` 改回应用账号，设置 `DB_DRIVER=mysql` 并重启 worker。

`001_demo_state.sql` 是 JSON 状态表。`002_domain_schema.sql` 及 `013`–`015` 迁移包含规范化账务表；账务演示在 `DB_DRIVER=mysql` 时会在同一个 `app_state` 数据库事务中把账号、钱包、流水、续费、返利和幂等回执镜像到 `runtime_account_links`、`wallets`、`ledger_transactions`、`ledger_entries`、`subscriptions`、`reward_accruals`、`billing_receipts`，并通过 `normalized_wallet_events` 提供分页/详情读取，JSON 模式仍只用于本地开发。该镜像不代表原站 DDL，也不等于已接入支付提供方或完整关系型业务实现。`013`、`014`、`015` 必须通过迁移脚本应用后再启动 MySQL API；可用 `php scripts/verify-billing-mysql.php` 在独立 `*_validation` 库验证。

套餐购买另外依赖增量迁移 `016_membership_purchase.sql`、`017_membership_admin_purchase_action.sql` 和 `018_membership_invite_registration.sql`；17号迁移补充标准化管理员套餐扣款使用的 `ADMIN_MEMBERSHIP` 动作，18号迁移允许 `INVITE_REGISTRATION` 购买动作和会员绑定来源。使用迁移账号执行 `php scripts/migrate.php` 应用后重启webman；`MySqlStore` 会检测所需购买投影表，表缺失或投影未就绪时拒绝购买而不回退到演示账务。新购买仍写入本地账号钱包及购买流水，绝不代表第三方充值或支付渠道结算成功。请在迁移前备份 `app_state` 与数据库；如果运行中的 `app_state` 已含 `LOCAL_WALLET_PURCHASE` / 新会员绑定记录而规范化购买投影尚未创建，先按明确的journal导入流程处理，不能只创建空投影或假设重放安全。2026-11-25 在全新隔离 MySQL 8.0.43 `*_validation` 数据库验证了 001–017 migration、跨连接购买/重放及 trigger 注入失败后的事务回滚（15项），18号迁移另需在同一空库重跑；见 [MySQL购买专项记录](./verification/membership-purchase-mysql.txt)。该脚本必须在专用 validation 库和允许测试 trigger 的隔离实例运行；不是并发压力测试，也不应指向生产或日常业务库。邀请正式套餐的本地 JSON/服务回放见[邀请正式套餐交付](./invite-registration-implementation.md)。

`019_security_runtime.sql` 新增独立 `security_control` 与 `security_records` 表，跨 worker 的规则、令牌桶、租约和采样事务使用安全专属表，不修改 `app_state`/业务表。正式环境须先执行 `php scripts/migrate.php` 并备份数据库；不要把 `tools/verification/run-admin-security-mysql.py` 指向日常库，它只在专用新建 validation 实例和空验证库运行。安全 JSON sidecar 也不与 `app_state` 混合备份；恢复时应将两者配对还原或清空安全历史并重新审阅已发布规则。

`020_normalized_business_runtime.sql` 新增订单/业务员投影所需表，并允许源时间缺失时保留 `NULL`；`021_normalized_issue_catalog.sql` 新增精确目录成员、顺序及开奖结果元数据读取所需结构。MySqlStore只有在规范化账号映射和完整迁移集合就绪时才会启用对应投影。**它们不是只读迁移**：首次启动会从 `app_state` 回填规范化业务数据，其后相关写操作在同一MySQL事务内同步；目录与偏好读取由关系表投影回兼容状态结构。运行前须备份数据库与状态；未知结算字段保持 `NULL`。当前JSON预览不受这些迁移影响；目标数据库已有状态时，应先在副本验证数据完整性，再切换连接。

`022_normalized_replenishment_log.sql` 为本地数据中心TEMA补货操作新增 `tema_replenishments`/`tema_replenishment_items`；MySQL模式必须应用022后才开放补货提交，记录/回执/app_state同一事务镜像和SQL读回。此操作不写钱包、订单/投注、开奖结果或结算；旧部署需完整备份数据库与 `app_state`，同步本次 PHP + Vue dist，运行 `php scripts/migrate.php` 后完整重启 Webman。详情及真实HTTP回归见[补货实现文档](./data-center-replenishment-implementation.md)。

后台规则解析和回归案例也有独立 MySQL 验收入口：在 Windows 验证机从仓库根目录执行 `python tools/verification/run-normalized-business-mysql.py --suite admin-parser` 或 `--suite admin-regression`。脚本只使用新建的 loopback MySQL validation 实例和空库，验证完成后会关闭自建实例；当前结果分别为25/25与40/40断言，22项迁移重跑均跳过。不得将脚本改指向日常/生产数据库。具体证据和剩余源站边界见[复验记录](./verification/recheck-2026-11-26.md)。

### 只读开奖证据快照（可选）

如需重放已保存的源站开奖页面证据，先执行 `php scripts/import-issue-evidence.php`，再通过 `DFH_ISSUE_CATALOG_PATH` 指向生成的 `issues-source-20261124.json` 后启动 webman。该目录只含 2026-11-24 的只读快照；默认启动仍使用 `database/seeds/issues.json`。它不连接源站、不实现自动开奖/结算，也不能替代正式数据源。完整边界和回放命令见 [开奖证据导入](./issues-evidence-import.md)。

`003_accounting_access.sql` 增加授权和访客会话两张规范化目标表（尚未接入 API 读写）。临时授权的 59 项 HTTP 验证、迁移和 15 项 MySQL 服务验证见 [授权模块](./accounting-access-implementation.md)。

`004_feedback_workflow.sql` 增加反馈元数据、消息元数据、已读、附件与请求回执五张规范化目标表。累计29张规范化表，含状态和迁移共31张；反馈运行时仍写 app_state。结构约束及16项MySQL验证见 [反馈模块](./feedback-implementation.md)。截图保存在私有目录，应用与 Nginx 请求上限已调整，支持三张各5 MiB图片的Base64 JSON上传。

`005_quick_tasks.sql` 再增加任务与任务订单关联两张表，当前累计31张规范化目标表、总计33张。迁移、状态/金额/唯一约束和跨连接任务事务已实测，见 [快捷原文模块](./quick-parse-implementation.md)。实际队列仍使用 JSON/app_state，与订单在同一锁或事务提交。重启 webman 后 Bootstrap 每500ms推进一个持久任务阶段；从 PROCESSING/PREVIEW 状态重启会继续复算，最终入库前再次校验配置与期次。

`006_order_reviews.sql` 增加原文修改审计、附言确认、幂等回执三张规范化目标表，该阶段累计34张、总36张。结构约束和跨连接事务13项通过；运行时仍写app_state。过程弹层和写入校验的部署、回放及差异见 [过程模块](./quick-trace-implementation.md)。

期次由 `backend/database/seeds/issues.json` 初始化为港澳独立的演示目录，不随系统日期自行编造期号。要导入已核验的目录，先备份状态，再执行 `php scripts/import-issues.php /absolute/path/issues.json`；文件必须包含两个市场、各自 current 及 items，结构参照种子文件。该命令不删除既有订单。`OPEN` 接收当前期订单，`CLOSED`/`SETTLED` 拒绝新录单；目前没有定时封盘或开奖服务，设置列表状态不会执行结算。

本机已在独立 MySQL 8.0.43 实例的 `dafuhao_validation` 库验证：首次迁移成功、再次跳过、24 表、29 玩法。未读取或修改原有 MySQL80 服务的数据。

## 4. Linux 部署模板

部署目录示例 `/srv/dafuhao`，PHP 需启用 `pcntl`、`posix`、`mbstring`、`pdo_mysql` 等扩展。

```bash
cd /srv/dafuhao/frontend
npm ci
npm run build
cd ../backend
composer install --no-dev --prefer-dist --optimize-autoloader
cp .env.example .env  # 首次安装；填写本项目自己的配置
mkdir -p runtime/logs storage
php scripts/migrate.php
php scripts/seed-demo.php
php start.php start   # 先前台检查
```

`deploy/dafuhao.service` 使用前台命令由 systemd 监管。创建专用 `dafuhao` 用户，将代码交给部署账号，只授予服务用户对 `storage/`、`runtime/` 的写权限，再安装模板：

```bash
sudo cp deploy/dafuhao.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now dafuhao
sudo systemctl status dafuhao
curl --fail http://127.0.0.1:8787/health
```

`deploy/nginx.conf` 提供 `/api/` 代理、Vue history fallback、静态资源缓存、大小限制和私有路径拒绝。替换域名、路径并配置 HTTPS；该示例自身只监听 HTTP。`deploy/logrotate.conf` 是日志轮转模板。安装前执行 `nginx -t`，再 reload。Linux/systemd/Nginx 模板未在本 Windows 会话中运行验证。

反馈截图通过鉴权 `/api/feedback/attachments/{id}` 或管理端对应接口读取；静态 `/uploads/` 与 `/private-downloads/` 仍返回 404。反馈 SSE 通过同一 `/api/` 代理，保持 `proxy_buffering off` 和 60 秒读取超时，后端每 15 秒发送心跳。OCR 上传未接入。不要将整个 `backend/` 或 `storage/` 设为公开 web 根目录。客户端安装包也没有自动复制到公开目录。

## 5. 验证、备份与恢复

客户端下载页使用私有 `CLIENT_RELEASE_DIR`（默认 `backend/storage/client-releases`）中的 `manifest.json` 与实际发行包。配置格式、登录下载端点和版本回退步骤见 [教程与下载交付](./help-download-implementation.md)。目录不属于 public/，不通过 Nginx 静态暴露；没有文件时按钮显示未提供。该功能没有新增数据库迁移，也未交付原生客户端或自动更新服务。

```bash
cd frontend
npm test
npm run build
cd ../backend
python ../tools/verification/run-isolated-business-smoke.py
```

`/health` 会实例化存储，存储不可用会返回失败；它目前没有独立队列/外部服务就绪探针。

完整业务 HTTP 验证包含关盘状态变化，必须在独立端口和独立状态文件执行；推荐 `tools/verification/run-isolated-business-smoke.py`，会自动运行当前 77 项断言并清理临时状态。统计明细分页/完整导出另有 28 项断言。步骤见 [验证回放](./verification/replay.md)。普通 smoke 不开启 `DFH_TEST_ISSUES` 时跳过这四项隔离环境断言，其余测试仍会写入带 `smoke_` 前缀的演示记录。

后台财务验证使用 `php scripts/admin_smoke.php http://127.0.0.1:8788`，必须配置独立的 `runtime/verification-finance-*.json`，脚本会重置该专用文件。55 项 HTTP 和 3 条浏览器 E2E 的完整启动步骤见 [后台财务实现](./admin-finance-implementation.md)。

浏览器验证现在自行建立隔离后端与样本，不依赖 HTTP smoke 的运行顺序。安装依赖后在 `frontend` 顺序运行 `npm run test:admin`、`npm run test:feedback`、`npm run test:quick`、`npm run test:orders`，会分别启动/停止 5174 的 Vite 和 8789 的 webman。默认使用已安装的 Edge；可安装 Playwright Chromium 并设置 `PLAYWRIGHT_CHANNEL=chromium`。确保两端口空闲，PHP 在 PATH 中；测试数据位于 `backend/runtime/verification-browser-*`，不会覆盖预览状态。反馈包含 SSE 自动更新与会话失效，快捷统计包含真实后台队列、混合入单、取消和重试。

账号验证另用 `php scripts/auth-smoke.php http://127.0.0.1:8788`，要求后端和脚本均配置 `DB_DRIVER=json`、同一个 `DFH_STATE_PATH`，且文件名以 `verification-auth-` 开头。该脚本会修改独立测试账号密码并验证全部会话失效，不能针对日常预览状态；最后正常路径恢复原测试密码。单独输出见 `docs/verification/auth-smoke.txt`。

更新前备份状态。旧版本业务会话在认证维护时把原始令牌存储键迁移为 SHA-256，并补齐公开设备 ID；原有有效 Cookie 继续可用，旧会话缺失的 User-Agent/IP 显示未知。业务改密成功使当前与其他设备全部退出，须用新密码重登；不会改变独立管理或财务凭据。浏览器不保存明文密码。

JSON 演示环境：先停止 worker，再复制 `.env`（作为私密配置）与 `storage/state.json` 到私有备份目录。恢复时同样停止 worker，用对应版本文件替换后重启并检查登录、订单和反馈。不要在 worker 写入期间直接复制状态文件。JSON 文件锁处理并发，但不保证崩溃时原子替换；需要崩溃事务保证时用 MySQL。

MySQL 示例（密码由交互输入，不放命令行）：

```bash
mysqldump --single-transaction --routines --triggers -h 127.0.0.1 -u backup_user -p dafuhao_rebuild > backup.sql
mysql -h 127.0.0.1 -u restore_user -p dafuhao_rebuild_restore < backup.sql
```

恢复演练应在新的数据库进行，核对 `schema_migrations`、`app_state` 和业务记录后再切换连接。Windows 使用 mysql 命令行 `source` 或 `--result-file`，避免 PowerShell 文本重定向改变二进制/字符编码。反馈私有附件目录须与数据库/JSON 同批次备份；恢复后验证附件鉴权与内容完整性。

升级保留旧代码目录与数据库备份；回退应用版本前确认迁移向后兼容。当前只新增表，不提供自动删表回退。真实资金/结算上线后必须使用新增版本和冲正，不应通过恢复旧库撤销已确认交易。

## 6. 订单操作模块升级

新增 `007_order_actions.sql` 的操作审计和请求回执两张目标表，当前累计36张规范化表、含状态和迁移共38张；实际API仍写JSON/MySQL app_state。运行 `php scripts/migrate.php` 后重启PHP服务，前端执行 `npm run build`。Windows终止对应 `php windows.php` 后重新启动；Linux使用部署服务重启，不要同时启动第二个占用相同端口的worker。

已有演示会话保存了旧权限数组，退出重登后获得新增的 `AUTO_PROCESS` 并显示“插入”。本会话5175/8790更新预览已重启，数据沿用预览副本。模块实现、42项服务/14项MySQL/4条浏览器验证和回放见 [订单操作交付](./order-actions-implementation.md)。删除为保留记录；旧版本不认识DELETED状态，回退前必须停止写入、备份整个状态并核对读取口径，不能删除审计或回执来回退。

生肖解析v2使用现有007数据库结构，无新迁移；必须重启webman加载新的QuickParser/QuickTraceService。旧试算校验会失效，先清空在途队列或记录失败回执后重新试算。当前预览5175/8790已更新，回放及26项专项服务验证见 [生肖包额模块](./zodiac-package-implementation.md)。


## 7. 图片/CSV与导出额度升级

`008_order_exports.sql` 增加导出事件、按订单去重的额度记录及幂等回执三张目标表，累计39张规范化表，含状态/迁移共41张。执行 `php scripts/migrate.php`、重建前端并重启 webman。配置 `DEMO_EXPORT_LIMIT=1888` 为独立演示额度，0禁止新增订单计额；已有使用量不会因修改配置消失。正式套餐规则仍待接入。

顺序运行 `php scripts/order-export-smoke.php`（backend）及 `npm run test:exports`、`npm run test:orders`、`npm run test:quick`（frontend）；浏览器测试独占5174/8789并创建专用样本。34项服务、14项MySQL、4条导出浏览器及回归结果见 [导出模块](./order-export-implementation.md)。

更新预览5175/8790已加载导出服务。升级前已停写备份 `backend/runtime/preview-before-order-exports-20261124.json`。回退须保留完整状态中的exportedOrders/orderExports/exportReceipts；生成图片失败或取消不能删除已登记额度，旧版本无额度校验时应停止开放导出写入。


## 8. 公告模块升级

执行 `php scripts/migrate.php` 应用009/010共七张目标表，重新构建前端并重启webman。公告模块交付时累计46张规范化目标表/48张总表；后续011应用后当前累计48张目标表/50张总表。API仍写app_state。运行 `php scripts/announcement-smoke.php`、`npm run test:announcements`；浏览器测试使用5174/8789独立状态。MySQL仅在本机专用 `*_validation` 库运行 `php scripts/verify-announcements-mysql.php`。

## 9. 账号与组织升级

`011_account_invitations.sql` 为 `accounts` 补充父级、试用权益及组织状态字段，并新增 `invite_account_drafts` 作为注册草稿/消费回执；迁移增加2张规范化目标表，当前共48张目标表、含 `app_state` 与 `schema_migrations` 共50张。先在目标库配置迁移权限并运行 `php scripts/migrate.php`，再构建前端并重启 webman。运行时账号目录及各账号业务分区目前仍通过 `app_state` 读写，迁移表属于目标结构，不代表 API Repository 已切换。

### 本地账务演示

在 `backend/.env` 配置 `BILLING_DEMO_MODE=true` 后，仅本地测试实例允许模拟入账/续费；默认保持 `false`。测试套餐以 JSON 字符串配置，例如：

```dotenv
BILLING_DEMO_MODE=true
DEMO_BILLING_PLANS='[{"code":"DEMO_30D","name":"演示月度套餐","priceCents":1000,"serviceDays":30,"enabled":true}]'
```

上例的 ¥10.00、30 天都是人为测试数据，不是原站价格/权益。完成后设回 `false` 并重启 webman。演示回放：`cd backend; php scripts/billing-demo-smoke.php`，另在 `frontend` 执行 `npm run test:billing`，两套回放均使用隔离测试状态。查询使用 `GET /api/account/membership` 与 `GET /api/invites/rewards-ledger?page=1`；本地直属下级转账为 `POST /api/invites/{id}/wallet-transfer`；资金写接口均要求 `Idempotency-Key`。JSON 模式保存在状态文件；MySQL 模式在 app_state 事务内同步规范化账务表，并从规范化表读取钱包与流水。生产支付、退款、回调、提现仍未接入；数据库目标表见 [数据库设计](./database-design.md)。

### 微信设备配对

`012_wechat_pairing.sql` 增加 `client_devices` 与 `pairing_sessions` 两张目标表，当前共50张目标表、含 `app_state` 与 `schema_migrations` 共52张。运行时配对状态暂写 JSON 的 `clientDevices`/`pairingSessions`，迁移表用于后续 Repository 切换；token 只存 SHA-256，默认5分钟有效，批准可幂等重试，消费后不可再次读取。

核心接口：`GET /api/invites`、`POST /api/invites/account-drafts`、`POST /api/invites`、`GET /api/invites/rebates`、`GET /api/invites/rewards`、`PUT /api/invites/{id}/remark`、`PUT /api/invites/rebates/{id}`、`DELETE /api/invites/{id}`、`GET /api/admin/accounts`、`PUT /api/admin/accounts/{id}/status`。登录态决定 owner；不能从请求体指定其他账号。新账号试用天数/权限/查看上限取当前TRIAL目录并持久绑定；名额默认5、最大邀请父级深度1，历史到期不改写。正式套餐注册和真实支付/回调/退款/提现仍未接入；仅在显式开启 `BILLING_DEMO_MODE` 时提供本地模拟入账、续费和返利，不扣真实款也不伪造源站权益。接口与本地设计边界见 [账号组织契约](./account-organization-contract.md)。

验证：backend 运行 `php scripts/account-organization-smoke.php`；MySQL 专用本机 `*_validation` 库运行 `php scripts/verify-accounts-mysql.php`；frontend 顺序运行 `npm run test:accounts`。浏览器测试使用独立状态，不依赖日常预览数据。

微信配对验证运行 `php scripts/pairing-smoke.php`。真实 HTTP 回放需使用独立端口和 `verification-pairing-*` 状态文件，执行 `php scripts/pairing-http-smoke.php http://127.0.0.1:8891`；该回放覆盖匿名拒绝、登录创建、token 哈希落盘、公开详情/批准/消费、幂等批准和过期持久化。前端页面回放执行 `cd frontend; npm run test:pairing`，覆盖 390px 视口、hash token 从地址栏移除、sessionStorage 一次性清理和确认请求顺序。HTTP 契约为登录后 `POST /api/wechat-pairing/sessions` 创建，公开 `POST /api/wechat-pairing/sessions/{id}/details` 查看，`POST /approve` 确认，`POST /consume` 完成一次性消费。网页入口 `/wechat-bind?pairingId=...#token` 会将 hash token 暂存于 sessionStorage，并在读取后从地址栏移除。

当前预览5175/8790已加载公告。用户入口“公告”、后台“公告管理”；新安装及正常预览不自动发布任何公告。更新前停写备份完整状态，正文/图片/阅读/请求/审计均在同一状态内。回退保留所有announcement状态桶；不能恢复旧库使已永久删除的公告重新可见。图像6张/每张5MiB/合计15MiB，Nginx和应用的22MiB JSON上限沿用反馈配置。大量图片需后续切换正式存储并验证事务。详见 [公告交付](./announcement-implementation.md)。


### 共用导航与下级钱包验收

新增 `npm run test:shell`，在前端目录执行；与其他浏览器测试顺序运行。它自动启动隔离5174/8789、JSON状态和演示资金，验证设置菜单、手机弹窗、全部直属下级、取消无写与丢响应幂等重试。常规预览仍默认关闭演示钱包；本轮不新增迁移或支付配置。完整说明见 [共用导航与下级钱包](./shell-wallet-implementation.md)。


### 数据中心模块升级与验证

本模块不新增表或迁移。更新 `DataCenterService.php`、API控制器和Vue源码后，构建前端并重启整个webman主进程；单独替换静态页面不能启用新增API。新增 `GET /api/data-center/snapshot` 和 `GET /api/data-center/play-bet-records`，均使用当前登录账号的业务分区，旧summary接口保留。

```powershell
Set-Location D:\liuhecai\backend
php scripts/data-center-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:dashboard
npm run test:orders
npm test
npm run build
```

浏览器测试独占5174/8789并自动生成隔离状态，须依次运行。服务测试35项、页面6条及订单回归4条通过；截图和边界见 [验收记录](./verification/data-center-validation.md)。当前5178→8894预览已重启加载新接口，继续使用 `preview-billing-20261124.json` 与原反馈附件目录，资金演示保持关闭。重启前副本为 `backend/runtime/preview-before-data-center-20261124-212232.json`；校验28订单、12业务员、2反馈内容未变。该副本含会话及业务数据，保留在私有runtime内，不公开提供下载。

该模块只读已有订单，不另存聚合表；回退应用版本无需撤销数据库迁移。预览期2026327与源站观察期2026328不同，本地期次为演示目录，不能直接当作实时开奖。占成、预计输赢、补货与结算没有正式规则输入，不应通过填0或启用演示钱包来解除方案限制。

### 开奖历史与时间设置升级

更新IssueReadService、IssueCatalog、API控制器和Vue源码后，构建前端并完整重启webman主进程。本模块无新迁移；新增GET `/api/issues/status` 与 `/api/issue-settings/{lottery}`，完整列表支持page/pageSize。设置兼容旧PATCH/dailyOpenTime，新增秒输入及expectedRevision；香港只读继承澳门。默认不启用自动开关盘，保存偏好不修改导入目录。

```powershell
Set-Location D:\liuhecai\backend
php scripts/issues-smoke.php
php scripts/issue-catalog-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:issues
npm run test:dashboard
npm run test:orders
npm test
npm run build
```

目录导入的openAt可选，格式为上海本地 `YYYY-MM-DD HH:mm:ss`，或带Z/±HH:mm时区的ISO字符串；drawAt必填，businessDate必须为真实日期，drawTime须含秒。可选winningNumbers为空或与numbers/special顺序一致的7项号码元数据。导入脚本仍为 `php scripts/import-issues.php /absolute/path/issues.json`，运行前备份；不会由目录状态执行结算。

当前5178→8894预览已完整重启，原28订单/12业务员/2反馈及偏好/目录保持一致；私有备份 `backend/runtime/preview-before-issues-20261124-215130.json`。复核与边界见 [开奖交付](./issues-implementation.md)。旧代码可能仅校验分钟输入，回退前需核对时间兼容；不要覆盖重启后新增业务数据。

### 共享侧栏与微信入口升级

本轮应用仅修改Vue前端。已有最新8894后端无需重启，也没有新迁移；前端执行 `npm ci`、`npm run build` 后发布dist，开发预览5178自动加载修改。业务员列表/详情/删除继续使用既有API，选择ID按账号保存在浏览器localStorage。软删除保留历史业务数据；不会停用未建立映射的业务员登录账号。

在frontend依次运行 `npm run test:sidebar`、`npm run test:pairing`、`npm run test:issues`、`npm run test:orders`、`npm run test:quick`，本轮分别通过5/10/7/4/7条，单元24条及104模块构建通过。侧栏等业务测试自动使用独立5174/8789；配对/入口套件独占5176并拦截API，不连接真实桌面客户端。不要将测试状态文件改为日常预览路径。

`/wechat-bind`仍处理二维码配对；`/wechat-auto-prototype`在普通浏览器回首页，有桥时检查认证、权限及桥明确提供的合法账号槽，再请求打开。尚无真实桌面host、退出桥或多账号槽请求协议，不能仅注入空桥就当客户端已经接入。代码、逐项日志与当前限制见 [共享侧栏交付](./sidebar-implementation.md) 和 [微信入口契约](./wechat-workspace-contract.md)。

### 订阅管理与登录设备升级

此次新增GET `/api/account/payments`及membership的remainingDays/todayOrders/rankingLimit/exportScope字段。更新前后端后须构建前端并完整重启webman；无新迁移。充值记录读取现有app_state中的订阅和同账号购买事件，全部当前可生成记录均标记本地演示，不能当成正式渠道流水。会员原payments钱包字段保留兼容，新页不使用它作为充值记录。

专项 `php scripts/subscription-read-smoke.php` 24项；前端 `npm run test:account-center` 7条。账务、导出、设置回归及截图见 [账户中心交付](./account-center-implementation.md)。默认关闭BILLING_DEMO_MODE，演示控件只在开启后出现且默认折叠；不添加正式支付配置。

账户中心交付时8895后端已启动并验证，使用私有 `runtime/preview-account-center-20261124.json` 和同名files副本。原8894重启命令与新5179 Vite启动命令被自动审批拒绝，原实例保留；当前5179未运行。以下命令仅连接该既有后端并打开 `http://127.0.0.1:5179/subscription`。后续新增的邀请订单统计API尚未在8895加载，不能仅启动此Vite预览就当作最新版全模块可用；须按文末升级段同步更新并重启后端。

```powershell
Set-Location D:\liuhecai\frontend
$env:DFH_API_TARGET='http://127.0.0.1:8895'
npm run dev -- --host 127.0.0.1 --port 5179 --strictPort
```

常规全新安装仍按本文默认5173/8787步骤，不需要使用这些验收端口。部署后应保持前后端版本配套，缺payments接口的旧后端会让新订阅页明确报错而不会展示假空记录。

### 邀请奖励三页升级

该三页布局阶段仅更新Vue组件、领域展示函数和CSS；既有webman邀请/账本/SSE接口兼容，无新迁移，无需为该阶段重启后端。前端执行`npm run build`后发布dist，沿用现有API代理。近30业务日订单现已由下面的后续模块交付，需要后端同步升级；正式付费注册/续费及真实财务计算仍未接入，不因页面更新启用支付或演示资金开关。

验证命令依次为`npm run test:rewards`（最新11条）、`npm run test:accounts`（3条）、`npm run test:billing`（1条）、`npm run test:shell`（5条）、`npm test`（27项）、`npm run build`（最新118模块），全部通过。日志、截图、协议差异和故障恢复说明见 [邀请奖励三页交付](./rewards-page-implementation.md)。测试独占5174/8789并在结束后释放，不修改日常预览状态；本次没有重新尝试此前被自动审批拒绝的预览启动/重启动作，5179仍未运行。

### 邀请账号近30业务日订单升级

同步更新PHP和Vue代码、重新构建前端，并完整重启webman主进程，使GET `/api/invites/{id}/orders`生效。此模块只读现有JSON/MySQL `app_state`，无新增表、迁移或缓存重建。部署目录和命令沿用本文Windows或Linux步骤；原8895/8894预览没有重启，因此没有本轮新增接口，单独发布前端或启动5179不足以验收。

统计日固定上海前一天17点至当天17点，展示末日使用UTC日期。带offset的`createdAt`按自身偏移解析；旧无offset时间按`APP_TIMEZONE`解释，必须与历史写入配置一致。若改变该配置，应先将旧记录迁移为带offset时间，不能直接把历史数据重新解释成另一时区。本地每条现存非DELETED父订单计一笔，含错误单和已结算单；源站服务端统计规则尚未证实。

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

上述依次通过48/54项服务、5/10/3条浏览器、27项单元及113模块构建。浏览器套件顺序独占5174/8789，自动生成隔离状态；最终端口已释放。无新增MySQL专项。截图、日志及异常恢复见 [订单统计交付](./invitation-orders-implementation.md)。回退时配套恢复旧前后端代码即可，此只读模块没有需要撤销的数据写入。

### 套餐目录与本地钱包购买升级（2026-11-25）

更新PHP、Vue及`backend/database/seeds/membership-plans-reference-20261124-v1.json`，构建前端并完整重启webman。新增目录/选项/报价GET以及 `POST /api/invites/{self或直属id}/renewal-intents`、`POST /api/invites/{self或直属id}/renew`。购买路径使用本地账户钱包，确认成功后才记本地扣款、返利事件、订单及会员绑定；既有本地演示账务入口仍独立。**不接入第三方/银行支付，也不表示源站支付行为或非零返利规则已验证。** 锁价目录版本来自本地版本化参考目录，它记录11月24日只读观察值，不是价格同步服务；不会修改现有试用配置。

旧无offset的会员到期时间按`APP_TIMEZONE`解释，保持与历史写入一致；所有带offset时间按其自身时区解析，报价输出使用上海时区。未知PAID套餐无法报价；需要账户保存可核对的`planCode`及`expiresAt`，不能靠名称推断编号或自动补历史数据。现有DEMO账号可查看从当前时刻开始的新开通参考报价，属于本地规则。

```powershell
Set-Location D:\liuhecai\backend
php scripts/membership-purchase-smoke.php
php scripts/membership-renewal-smoke.php
php scripts/account-organization-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:membership-renewal
npm run test:rewards
npm run test:invitation-orders
npm run test:accounts
npm run test:billing
npm test
npm run build
```

`membership-purchase-smoke.php` 在隔离JSON状态验证服务端购买、奖励、目标绑定、重复quote防双扣及后台会员资金接口；`invite-registration-smoke.php` 另验证正式套餐邀请注册、余额不足无副作用和注册幂等。`npm run test:membership-renewal` 当前7/7通过，使用独立的5174/8789服务，包含锁价和真实后端提交后丢弃响应、复用同请求读取原回执的浏览器回放；`npm run test:rewards` 现含本地钱包正式邀请注册流程。另有前端77项单元和135模块生产构建验证。MySQL专项原有15项断言，运行前须用环境变量指向独立本机33307 validation 实例，并先应用迁移（包括018）：

```powershell
Set-Location D:\liuhecai\backend
$env:DB_DRIVER = 'mysql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '33307'
$env:DB_NAME = 'dfh_membership_validation'
$env:DB_USER = '<dedicated-validation-user>'
$env:DB_PASSWORD = '<dedicated-validation-password>'
php scripts/migrate.php
php scripts/verify-membership-purchase-mysql.php
```

验证脚本要求全新库，提交真实本地购买并创建/清理一个故障注入 trigger，因此**绝不可连接生产库或含用户业务数据的日常数据库**。它证明本轮覆盖的续费/邀请投影对帐和 InnoDB 回滚，不是并发压测或完整生产放量验收；**JSON smoke/E2E 本身不是 MySQL 故障原子性验证。** 016–018修复后的内容与旧登记 checksum 不一致时，迁移器会安全停止；备份后人工检查旧 schema 与记录再制定专用兼容迁移，禁止改写 `schema_migrations` 来强行跳过。参考目录和计算仍属本地业务政策，源站非零返利、直属代付提交和退款/撤销未验证。部署旧实例需成套升级前后端与迁移；仅更新静态页不生效。回滚代码不能回滚已发生的钱包交易，购买journal必须保留，不能通过删回执或撤迁移重复扣款。

### 业务员工作区前端升级（2026-11-25）

本次只有Vue、CSS及前端测试变更，使用既有webman预览/队列/订单接口，无新增数据库表或迁移。现有5180开发预览直接加载更新；8896后端无需重启。正式部署先保留上一版前端发布目录，构建后整体替换静态文件；回退恢复完整旧目录，避免混用新旧文件。

```powershell
Set-Location D:\liuhecai\frontend
npm ci
npm test
npm run test:workbench
npm run build
Set-Location D:\liuhecai
node tools/verification/verify-workbench-preview.mjs
```

专项浏览器占用5174/8789，使用自动创建的隔离状态和模拟剪贴板；其他浏览器套件应顺序运行。最后一项为当前5180开发预览的只读验证，检查健康、提供的前端代码和业务状态内容，不登录或提交订单。正常页面监听须在HTTPS/localhost并获得浏览器读权限；初次仅建立基线，之后的新文本自动进入本地队列。可通过“自动剪贴板”和“自动刷新”分别关闭，偏好按账号保存在浏览器。

布局、竞态保护、测试、原站观察事件及OCR/原生客户端限制见[业务员工作区交付](./sales-workbench-implementation.md)。本轮没有修改原日常预览订单、业务员、反馈或支付数据。

### 年度生肖配置升级（2026-11-25）

同步更新整套PHP、Vue以及 `backend/database/seeds/quick-conditions.json`，构建前端并完整重启webman。本模块没有新增迁移；全新MySQL安装仍应用已有001–018。先确认所有账号没有PENDING/PROCESSING/PREVIEW快捷任务，备份数据库或锁读JSON状态；保留现有状态，不重新seed。后台提供GET/PUT `/api/admin/zodiac-configs/{year}`，业务只读 `/api/zodiac-configs/{year}`；Vue保存携带本地 `expectedRevision`。

```powershell
Set-Location D:\liuhecai\backend
php scripts/admin-zodiac-smoke.php
Set-Location D:\liuhecai\frontend
npm ci
npm test
npm run test:admin-zodiac
npm run build
```

浏览器验证使用独立5174/8789及隔离状态，其他套件顺序运行。生产按本文前部Windows/Linux方式重启整套webman；仅发布Vue会缺失新配置接口及解析联动。JSON仅用于开发，MySQL事务回滚专项命令、日志和截图见 [模块交付](./admin-zodiac-implementation.md)。

当前5180/8896已更新。重启前创建未覆盖旧文件的 `backend/runtime/preview-before-zodiac-20261125.json`；只读HTTP验证对比35个业务/审计/配置键，原28单/12业务员/2反馈保持，没有修改日常年度配置。以下命令需从工作区根目录执行，并且备份后没有其他合法业务变更：

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-admin-zodiac-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-zodiac-20261125.json
```

配置已投入使用后，不可回退到忽略 `zodiacConfigs`、订单快照和任务版本的旧解析代码。优先前滚修复；需回退时使用能读取这些字段的兼容版本，保留配置、订单、任务、审计和幂等回执。年度调整通过正常版本保护保存形成审计，不能覆盖整份旧业务备份。源金标/规则发布、结算、跨年五行仍不在已验证范围内。


### 解析规则工作台升级（2026-11-25）

同步部署新增 ParserRuleConfig、AdminParserService、ParserRuleRuntime、MappedText 及全部解析/任务/复核/账户投影改动，再构建 Vue、完整重启 webman。没有新增迁移，全新 MySQL 仍执行001–018。升级前所有账号队列须无 PENDING/PROCESSING/PREVIEW，并备份当前状态；保留业务数据，不重新seed。首次成功管理写才持久化默认规则快照，GET不会改变配置。

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-parser-smoke.php
php backend/scripts/parser-rule-runtime-smoke.php
node tools/verification/verify-admin-parser-http.mjs
Set-Location frontend
npm test
npm run test:admin-parser
npm run build
```

独立HTTP测试使用8791，浏览器测试使用8789/5174；后者与其他套件顺序运行。数据库结构、25项实际MySQL回滚/并发验证、支持的13类规则子集和所有未完成能力详见[规则工作台交付](./admin-parser-implementation.md)。后台仅SUPER_ADMIN可维护全局规则。

规则发布后，禁止回退到忽略新配置或发布代次的旧解析代码。使用工作台“回滚版本”切换业务生产规则，保持历史、代次和新单据；代码回退必须兼容新状态结构，不要回写旧整库备份。当前全局锁内运行金标的设计尚未经过生产规模压测。


规则工作台日常预览已更新到5180/8896，备份为 `backend/runtime/preview-before-admin-parser-20261125.json`。只登录/GET/退出的验证确认28单/12业务员/2反馈及33个非认证键保持，日常规则基线未持久化。以下命令用于紧接备份、没有其他合法业务写入时核对：

```powershell
node tools/verification/verify-admin-parser-preview.mjs http://127.0.0.1:5180 backend/runtime/preview-before-admin-parser-20261125.json
```


## 回归案例工作台升级（2026-11-25）

本轮新增全局案例、人工预期、完整运行证据及整期持久作业，真实状态存于 `app_state.state_json.regressionState`，不新增DDL；001–018继续适用。PHP、Vue与解析器版本需成套部署，完整重启webman。默认 `REGRESSION_WORKER_ENABLED` 不为 `false` 时，每0.5秒消费一个案例；该worker独立于业务快捷队列开关。Linux多worker通过MySQL根行锁串行提交，Windows单HTTP进程通过短tick让真实进度可读。

升级前等待所有账号快捷队列和回归作业空闲，再做状态/数据库备份；不重新seed。回归作业保存开始时的代码和发布版本，升级后旧代码身份不匹配会明确FAILED，不能以新代码继续贴旧版本标签；保留已完成项，重新发起回归可得到新版本结果。管理员改密或权限撤销也会终止对应待运行作业。暂停消费可以显式设置 `REGRESSION_WORKER_ENABLED=false` 后重启，不删除历史与回执。

后台 `/dfh-control-75d3957c717019e8` → “回归案例”。审核、导入、去重、回收均只影响案例库，不写业务账本。导入sourceUrl仅为来源记录，不需要额外网络出口；本地来源读取只查本环境cc133账户。

在项目根运行 `php backend/scripts/admin-regression-smoke.php`、`node tools/verification/verify-admin-regression-http.mjs`；在frontend运行 `npm run test:admin-regression`、`npm test`、`npm run build`。HTTP脚本独占8792并实际重启隔离服务，浏览器独占5174/8789；不得同时运行占用相同端口的套件。MySQL专用脚本、真实运行边界、升级限制和最终验证证据见[模块交付](./admin-regression-implementation.md)。

## 数据管理资源监控升级（2026-11-26）

同步发布ResourceMonitor/ResourceProbe、SecurityService/SecurityStore、Vue数据管理组件，并保留仓库tools/windows-resource-probe.ps1。Windows需PowerShell5.1与proc_open，Linux使用/proc（本轮未运行验证）。新安装应用001–022；本模块无新DDL，监控存储复用019。部署前等队列空闲、备份业务状态及.security整个目录或MySQL019表，停止worker后备份sidecar以保留恢复日志。构建Vue并完整重启webman，不seed。

后台 → 数据管理，等待首样本；只有独立SUPER_ADMIN可访问。CPU首样本null属正常，连接池未知不显示成零；无采样503、旧样本stale，历史异常仍保留旧点。SQL诊断只读活动状态，账号缺权限时明确不可用。运行、验证、截图、预览备份与回退细节见[资源监控交付](./admin-resources-implementation.md)。

## 开奖数据源配置与测试（2026-11-26）

部署AdminLotterySources/LotterySourceReader、ApiController路由及Vue组件，保留backend/resources/ca-bundle.pem；无新DDL，当前001–022仍适用。设置LOTTERY_SOURCE_HOSTS为允许读取的主机，默认181649.com；自定义CA可设LOTTERY_SOURCE_CA_FILE。Windows无PHP CA配置时用打包官方信任根，Linux保留系统库；不要关闭证书校验。正式服务LOTTERY_SOURCE_ALLOW_HTTP_LOOPBACK保持false。

来源配置是全平台设置，SUPER_ADMIN可修改/测试，有ADMIN_ISSUES的ADMIN只读。网络连接1.5秒/总4秒、不跟随跳转、512KiB；显式来源测试只写来源记录/审计，不更新期次与结算；独立采集worker与期次应用已实现，但需部署开关、来源和市场自动模式同时开启，日常预览默认关闭。备份app_state或JSON后成套发布、重启webman和构建Vue，不seed。精确命令、CA来源/哈希、回退及剩余目标见[来源模块交付](./admin-lottery-sources-implementation.md)与[自动采集交付](./admin-lottery-sync-implementation.md)。

## 手动开奖管理升级（2026-11-26）

同步部署AdminLotteryService/IssueSchedule、IssueCatalog/AccountStore/IssueReadService、MySqlStore/NormalizedBusinessRepository及工作台签名/新Vue页面。无新DDL，继续001–022；新管理期次依靠兼容状态+规范化目录共同恢复，不能仅备份issues表。升级前等队列空闲、备份全状态，再完整重启webman和构建Vue，不seed，不自动开启日常期次。

只有明确维护的新期/旧期进入时间窗，业务GET和录单事务同用当前时钟，无需定时器写状态。已启用管理期次后，禁止回退到忽略lotteryManagement的旧代码。个人偏好与平台继承的标志存app_state，系统默认SQL行不能视为用户已保存设置。自动来源同步、统一组织时间及结算/撤销/删除仍未开放。运行和真实HTTP/SQL重放见[交付](./admin-lottery-manual-implementation.md)。

旧JSON或兼容状态没有 `issueCatalog` 时，管理读取现与业务读取同样使用配置目录（`DFH_ISSUE_CATALOG_PATH` 或默认seed文件），GET不会持久化该回退。第一次显式维护事务才保存所用目录；升级既有安装不要重新seed或导入试验期次。当前5180/8896已完成该兼容修复和只读验证，修复前备份为 `backend/runtime/preview-before-lottery-manual-legacy-20261126.json` 及同名 `.security`。核验命令：在项目根运行 `node tools/verification/verify-lottery-manual-preview.mjs http://127.0.0.1:5180`；仅适用于原升级备份之后没有其他合法业务写入的预览状态。

## 自动开奖采集进程（2026-11-26）

现已实现独立采集和期次应用，更新此前“尚未接入”的状态。成套部署LotterySyncService/CLI/Linux进程、AdminLotteryService/Sources及Vue模式页面，继续001–022，无新DDL；先等待队列空闲并备份完整app_state、规范化业务表和.security，不seed。部署默认LOTTERY_SYNC_ENABLED=false，日常5180/8896保持关闭。

启用时API与采集进程同时设置LOTTERY_SYNC_ENABLED=true和相同数据库/来源主机配置。Windows完整重启API后，后端目录另起 `php scripts/lottery-sync-worker.php`；Linux完整重启webman，由config/process.php创建单独lottery-sync进程，避免外部网络等待阻塞HTTP。后台添加并启用来源，worker心跳正常后切换市场自动模式。`--once`会实际应用到期来源，不能用于日常只读核验。

停用先切两个市场为手动，再停止独立CLI或改部署开关重启。切模式不删除已安排时间窗，也不撤销已应用结果。备份应包含lotterySync运行状态、lotterySources.active/logs和lotteryManagement，不可仅复制issues。来源日期加平台每日开奖时刻是本地政策；已有期次时刻冲突、旧快照、已结算和不同七球均拒绝。此进程不执行结算/撤销/复核/删除。精确复现和SQL故障验证见[模块交付](./admin-lottery-sync-implementation.md)。

当前预览升级前备份为backend/runtime/preview-before-lottery-sync-20261126.json及.security；只读核验 `node tools/verification/verify-lottery-sync-preview.mjs http://127.0.0.1:5180`，仅适用于备份后无其他合法业务写入的状态，不会开启采集。
