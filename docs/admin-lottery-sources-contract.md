# 开奖数据源管理：编码前契约

> 历史契约说明（2026-11-27）：本文件记录数据源模块编码前范围。后续 `LotterySyncService` 已接通本地自动采集/期次应用，但部署开关默认关闭，合成来源不代表源站运行证据；结算、撤销、待复核和整期删除仍未开放。当前边界以 `admin-lottery-sync-implementation.md` 为准。

2026-11-26。当前发布 `AdminDashboardView-_3XljjCF.js` 中的AdminIssueView（UTF-16 192846–223303）包含数据源弹窗，调用 `GET/POST /api/admin/lottery/sources?lotteryCode=...`、`PUT /sources/{id}?lotteryCode=...`、`POST /sources/{id}/test?lotteryCode=...`。六个开奖相关组件及25个开奖请求包装器已提取到 `docs/evidence/admin-lottery-static.json`；源管理员身份尚不可用，不把静态消费契约视为源后端成功实证。复用同一发布JS的既有REA Evidence `ev_adaa1cb67823972eb3bf8fb9b3eb8d3af08df3f85fc0ceb619fc1fd505d46723`，范围与限制仍有效。

弹窗包括最近采用来源、来源列表/优先级/主源备用源/启停、添加/编辑、181649快速填写和STANDARD_JSON样例、测试结果与七球、最近30条配置/测试/同步记录。表单消费 name/endpoint/format(UNITE49|STANDARD_JSON)/priority/enabled/revision；普通有开奖权限管理员可查看，只有SUPER_ADMIN可维护全平台源和测试。新增默认停用；同优先级按添加顺序。测试读取不改变业务期号、开奖和结算。源页面在手动模式下禁止测试；后台自动模式、开期/统一开盘、结算及删除任务是整体目标的独立部分，本轮不把它们缩减为配置成功。

已对客户端明示的 `https://181649.com/49api/lottery-last?lotteryType=2|1` 做两个公开GET并获得200，保存原始JSON于 `lottery-provider-runtime-2026-11-26.json`。UNITE49实测字段：code=10000，data.year/period/lotteryType/lotteryTime/nextLotteryNumber/nextLotteryTime/numberList。供应商id是8位并含彩种后缀，不能直接作7位期号。澳门返回2026329→2026330，香港2026124→2026125；香港下期开奖日期来自接口，不能按次日推导。STANDARD_JSON以源展示的lotteryCode/drawnIssueNumber/drawDate/numbers/nextIssueNumber/nextDrawDate为准。

实现分层：保存配置和版本/幂等回执，真实受限HTTPS GET与两种严格解析，测试记录及UI恢复。GET不创建默认来源或写业务状态。测试在网络等待之外释放业务状态锁；完成时重新验证身份与来源版本，拒绝已撤销会话/过期配置结果。网络只访问部署允许的主机，不传业务cookie/凭据，不跟随重定向，证书校验、超时和响应大小有上限；隔离回环HTTP只用于显式测试环境。错误、缺字段、重复号码、彩种错配、无效日期、过期和本地目录冲突要区分，不能伪造COMPLETE。

运行状态必须如实显示：本段是编码前状态，记录当时自动采集/期次应用worker尚未接入。当前后续实现已接通本地worker、期次应用和账户时间窗，但部署开关默认关闭，enabled仍不等于源后台已自动同步；29玩法结算/撤销/复核/删除仍未开放。测试是本地实现证据，不是源后台成功实证。

存储使用兼容app_state的lotterySources命名空间，无新DDL；MySQL需验证实际SQL失败回滚及独立连接回读。新增模块至少验证权限、版本/重试、真实HTTP、格式与失效竞态、30条保留、两市场隔离、测试不改期次/订单/资金及390px布局。源站Windows元数据新增独立运行证据 `client-download-runtime-2026-11-26.json`，原始客户端未下载/运行，也不作为本地客户端已交付。
