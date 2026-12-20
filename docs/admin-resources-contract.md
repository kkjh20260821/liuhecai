# 后台数据管理运行监控：编码前契约

2026-11-26。当前发布的 `AdminDashboardView-_3XljjCF.js` 将后台“数据管理”路由到 `AdminDataManagementView`，并调用 `/api/admin/security-config/resources`、`/resources/history?minutes=15|60|1440`、`/resources/diagnostics`。该页与安全配置的限流/流量页面分开。源后台身份仍不可用；以下为现行客户端消费契约，不代表源服务端已运行验证。

页面结构：运行概况及5秒自动/手工刷新、诊断JSON下载；即时观察/缺失指标/持续告警与问题详情；实例/操作系统/核心/运行时间；CPU/系统内存/运行时内存/应用卷磁盘四卡；六组CPU/内存/连接占用/等待/请求速率/响应耗时趋势；实时会话或15分钟/1小时/24小时历史、实例筛选、点选时间与该分钟接口线索；手动诊断现场与最多20条数据库活动；本浏览器告警阈值；连接容量、请求结果分布及详细原始采样。

核心DTO：snapshot含instanceId/sampledAt/operatingSystem/processors/uptimeMs、可空CPU/内存/磁盘/线程/负载指标、garbageCollectors、pools、requests（windowSeconds/summary/active/droppedSamples/currentMinuteDetails）。历史返回state/end/note及points，每点保存snapshot/routesAt/routes/routeCount。诊断返回当前requests与database（available/sampledAt/note/truncated/rows）。各时间来自实际采集，不能用当前现场冒充历史。

实现要求：PHP/Webman实际指标替换JVM专属标签，不伪造Java堆或池。Windows系统指标通过固定PowerShell/原生API子进程异步采集，Linux通过/proc及PHP实际运行时采集；CPU差分没有前样本时为null。未知数据库池指标仍为null，MySQL诊断仅返回本库权限可见的活动状态/耗时，禁止SQL内容、用户凭据或任意查询。GET不触发业务状态升级或写入；采集worker周期持久化当前样本及分钟快照，历史缺口保留、不同worker/重启实例不拼接。

仅独立超级管理员可读取。实际原始快照和历史置于现有SecurityStore/019表（JSON为.security sidecar），不新增DDL。历史最多24小时，数据量有上限，旧样本清理只针对监控记录。采集失败、重启、停止、存储失败、格式异常、会话失效与迟到响应必须可辨识。阈值仅本浏览器保存、连续实时样本评估，不改变服务端参数或发送通知。

验收：真实Windows系统/进程指标、非阻塞tick及服务HTTP验证；JSON/MySQL当前/分钟快照、幂等采样、重启隔离、缺口、不采集SQL内容及故障回滚；普通/业务/账本身份拒读、GET与业务数据/配置不变。浏览器验证刷新/暂停/历史实例与点选、告警阈值、问题详情、诊断下载、迟到/超时/会话撤销和390px布局。完成后更新覆盖清单、运行及备份步骤。

恢复补充：当前实例首样本503时，历史和诊断仍可独立读取；页面不使用历史样本填充当前资源卡，导出中的snapshot保持null。
