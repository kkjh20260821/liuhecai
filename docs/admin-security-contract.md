# 安全配置：编码前功能与页面清单

日期：2026-11-25。此清单在生产实现之前形成。总目标仍为全站 Vue + webman 重建，本模块补齐现有「安全配置」只读说明页所缺的真实功能。源管理员身份不可用；当前证据为现行发布客户端、静态接口消费和本地合成重放，不能当作源服务成功写入证据。

## 源证据与页面边界

现行10份发布资源均GET 200，SHA-256与保存文件相同，见 `docs/evidence/admin-security-live-assets.json`。调用链为 AdminDashboardView → AdminSecurityConfigView → AdminTrafficMonitor、AdminSecurityMonitor → SecurityWorldMap。规则工作台直接包含于 AdminSecurityConfigView。独立资源诊断、微信运行和每日订单统计不是此页子组件，继续归入各自待完成模块；流量页自身包含少量进程资源字段。

完整[静态审计](./evidence/admin-security-static.json)覆盖4组件、7个请求helper、21函数、329条作用域CSS及888处字段访问；[字段说明](./evidence/admin-security-fields-audit.md)记录原文件UTF-16位置与语义。`node tools/research/admin_security_replay.mjs`已用保存发布文件和明确合成数据重放总览、指标明细、中国地图、主体详情、未保存规则五种视图；20条GET、零页面异常、390px页面宽度390。截图及记录为 `docs/evidence/admin-security-offline*`。外层反馈/会员/资金等未映射请求保留错误，不计入安全模块接口覆盖。没有调用源站写接口，也没有以这些合成样本证明源服务行为。

页面顺序与交互如下，编码前逐项覆盖：

1. 实时流量：5秒刷新，8张指标卡、60秒请求趋势、网站入口数据量、业务类别汇总、当前分钟接口/域名表；域名/类别过滤及请求量/平均耗时/服务错误排序。监控/健康检查单独计数，错误保留最近成功快照。
2. 流量历史：15分钟、1小时、24小时、7天四档；60秒刷新；时间、请求、平均耗时、4xx/5xx、429表格。未采集/停机时段不能补为零。
3. 安全态势：1/6/24小时选择（默认24）、拦截/观察/IP/类别4卡、卡片独立明细与50项分页、世界/中国地图及东南亚放大、地区选择和前8排行、12段趋势、类别分布、来源检索及事件详情。底部列表显示前50主体、详情最新30事件，和指标分页不同。IP与账号主体分开，地理库未知显示未知，不能猜测位置。
4. 规则：已发布版本/时间、草稿版本、规则数量与累计命中；七列表格（类别、主体、每分钟、突发、并发、模式、移除）。新增使用首个未占用类别/主体组合；客户端默认120/20/0/OBSERVE。未保存禁止发布，保存草稿、发布、选择历史版本回滚并发布新版本。
5. 共享行为：桌面与390px手机布局、局部表格横向滚动、可见性轮询、4秒读取超时、错误恢复、离开保护、会话失效、迟到响应隔离、丢写响应同请求重试。

## 源请求与字段

全部路径以前缀 `/api/admin/security-config` 开始，只有独立超级管理员可维护本地全局策略。权限为本地实现，源服务权限尚未实证。

| 方法与路径 | 已观察请求/响应消费 | 本地实现要求 |
|---|---|---|
| GET `/rate-limits` | draftRevision、publishedVersion、publishedAt、draftRules、publishedRules、historyVersions | 读真实持久策略与不可变版本 |
| PUT `/rate-limits/draft` | `{expectedRevision,rules}` | 严格字段/整数范围/唯一类别主体校验；仅保存草稿 |
| POST `/rate-limits/publish` | `{expectedRevision}` | 原子发布当前保存草稿；现有请求不强制终止 |
| POST `/rate-limits/rollback` | `{targetVersion}` | 历史快照生成新发布版本；不降低版本序号 |
| GET `/monitor` | generatedAt、recent、rejected、observed、sampleLimit、truncated、locations、geoAvailable | 真实规则命中事件与明确采样边界 |
| GET `/traffic` | traffic、edge、resources、history | 真实已完成请求/在途请求；来源分别标识 |
| GET `/traffic/history?minutes=` | available、bucketSeconds、points、note | 持久分钟汇总与采集缺口 |

规则类别为 GLOBAL/AUTH/WRITE/PARSE/WECHAT/ADMIN/READ/OTHER，主体为 IP/ACCOUNT，模式为 OBSERVE/ENFORCE/DISABLED；perMinute为1–100000，burst为1–10000，maxConcurrent为0–1000（0无并发限制）。类别主体唯一，最多16个有效组合。源增加按钮上限32但只有16种组合，不提供重复规则。最少保留一条，与源移除按钮一致。

事件消费字段为 time、subjectType、subject、requestCategory、ruleCategory、action、version；一个请求可命中多规则，规则命中数不等于被拦截请求数。traffic summary包括 requests、averageMs、p95UpperMs、serverErrors、clientErrors、limited、success；currentMinuteDetails按 `category|host|route-template` 分组，最多128组后归并。源资源文案为Java，本地使用准确的PHP进程/内存名称，未知数据库池指标为null。

## 本地运行语义与明确差异

源代码没有公开后端限流算法。实现使用连续补充令牌桶（perMinute/60每秒，burst为容量），并发以实际在途请求计数；此算法是明确本地决策，不称已证实源服务算法。初始策略采用一条GLOBAL/IP、120/20/0、DISABLED，避免把源“新增规则默认值”误认作正式发布配置。管理员可先观察再发布拦截。

GLOBAL与具体类别同时匹配；任一ENFORCE超限则429，带Retry-After，OBSERVE只记命中仍继续处理。未认证请求没有ACCOUNT主体，不信任输入username或任意Cookie来构造账号身份。业务与管理员账号命名空间分开。规则发布即时影响后续决策；旧在途请求继续计入新并发规则，不能借发布清空并发或反复增加额度。原登录失败保护继续独立生效。

GET不修改配置。写接口增加requestId，回滚增加expectedRevision，用于幂等和并发保护；丢响应重试原请求，冲突保留草稿等待明确刷新。已认证SUPER_ADMIN访问安全配置恢复入口免业务限流，健康检查不消耗业务额度，其他管理员请求仍按类别执行；这是本地防止全局策略锁死恢复入口的明确设计。

安全配置、桶、在途租约、采集和历史存入独立安全仓储，不能在每个请求上改写订单/账务根状态。MySQL新增019迁移，JSON开发使用按业务状态路径隔离的sidecar文件与锁。发布与决策使用同一安全事务，防止读取旧版本；业务账户身份读取不更新登录活动。高并发容量需要后续实测，不能由功能测试推导吞吐保证。

SSE在连接真正关闭后释放并发并记完成；普通响应结束才记耗时。在途租约不以固定TTL悄悄过期，进程异常只在可证明owner死亡时回收；无法判定保持占用并暴露诊断。重启后的采集历史保留；安全事件保留上限/时段及累计起点明确显示，不沿用源页面“重启后清零”错误文案。

默认只使用连接对端IP；仅配置明确可信代理后，从右向左剥离转发链。Host只作校验后的维度，不用于权限或账号归属。路由统一成模板，不保存原始查询、表单、正文、Cookie、Authorization或密码。网站入口来自显式配置的本机Nginx JSON日志，只消费时间、状态、计数字节与耗时；未配置时available=false。离线IP地理数据可选，无依据保持UNKNOWN/PRIVATE。

## 验收清单

- 从原文契约到完整Vue布局、七类请求与实际发布效果，不能只交付配置表。
- 单变量证明OBSERVE放行、ENFORCE429、DISABLED放行；全球/类别/IP/账号交叉；每分钟补充、突发及并发；发布/回滚/草稿隔离。
- 跨worker同时请求、旧lease跨发布、SSE持续占用与断开、进程死亡恢复、同requestId重放、revision冲突、真实数据库回滚。
- 真实HTTP流量与错误状态反映到秒/分钟统计、卡片、明细；监控请求分离；query和凭据未进入仓储；明细上限归并；历史停机缺口不补零。
- Nginx日志来源的真实解析、部分行/轮转/重启与不重复消费；不可用状态明确，不能用合成入口流量冒充真实部署采集。
- 桌面与手机源组件合成参考、完整交互浏览器验证、相关身份/规则/回归/业务链路回归；日常预览升级前备份，验证业务数据不变。

部署、源政策未知、采集边界与最终实际结果在实现文档逐项补充；未完成项保留在全站交付清单。
