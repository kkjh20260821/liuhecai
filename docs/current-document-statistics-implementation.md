# 当期解析质量与原单统计交付

2026-11-28。Vue + webman 网页模块，对应[编码前发布资源契约](admin-order-statistics-contract.md)的“当期解析质量与历史原单”。源后台未获得成功会话，现有证据仅证明其视图与请求构造；以下为本地留存原单的实际解析任务，不宣称源端规则或人工正确率等价。

## 网页与统计口径

平台后台 → 订单统计默认进入“当期解析质量”。可选择全部、澳门、香港；首次无快照自动创建后台任务，已有快照可手动更新。页面每2秒查询运行任务，显示进度、缓存复用次数、失败及过期提示；离开页面不取消任务。提交回执丢失后先重新读取，避免盲目重复提交。历史录入统计、每日任务活动、单据追踪保留原入口。

仅纳入授权账号各自当前期的有效订单原文及未关联这些订单、仍留存的快捷任务原文。无原文手工单单列排除；历史期、已清理单据不重建。相同来源批次的多玩法拆单算一份来源，同批次原文或上下文冲突会拒绝新任务。按**完全相同原文**去重，空格/换行不归一；保留全部来源和不同账号、业务员、地区、期次、生肖与解析规则上下文。

任务冻结输入与实际发布解析配置，逐种原文调用 `QuickTraceService`。可保存结果归正常；有可执行部分而仍需核对归黄色待复核；识别玩法但不可执行归错误单；无投注玩法归未识别；运行或配置缺失归系统异常。同文不同上下文结果不一致，标记上下文冲突；系统异常不会被另一上下文的正常结果掩盖。输出程序判断，不自动修正原单或其金额。

质量、玩法、原因、账户筛选支持分页，每页20种原文；重复来源独立分页20份。摘要满足来源数 = 去重原文数 + 重复数，各质量分类合计 = 去重原文数。上下文结果冲突时注数与金额为未知，避免展示一个上下文代表全部来源。

## 后端、权限与持久化

| 方法 | 路径（均以 `/api/admin/order-statistics/current-documents` 开头） | 行为 |
|---|---|---|
| GET | `/latest?lotteryCode=ALL` | 当前授权范围最新任务；无任务返回 `NOT_STARTED`，不写状态 |
| POST | `/runs?lotteryCode=ALL` | 提交冻结统计任务，支持 `Idempotency-Key`，不接受原文/金额覆盖 |
| GET | `/runs/{id}` | 状态、进度、完整聚合及失效提示 |
| GET | `/runs/{id}/documents?filter&page&play&reason&account` | 原文与诊断摘要 |
| GET | 同上加 `documentId&sourcePage` | 本地扩展：来源订单/任务列表 |

`ALL/MACAU/HONGKONG` 接受香港别名 `HONG_KONG`。超级管理员覆盖业务账号；具有 `ORDER_STATISTICS` 且绑定业务账号的管理员只覆盖其组织后代。任务绑定提交管理员及授权账号集合；每次读取重校验权限，其他管理员不能凭任务ID读取原文。所有响应 `Cache-Control: no-store`。公开任务DTO不返回冻结配置、内部缓存或幂等键。

`CurrentDocumentStatistics.php` 负责范围、去重、任务和诊断；`CurrentDocumentRepository.php` 在 MySqlStore 同一事务中镜像任务至迁移025的 `local_current_document_runs`。表保存任务ID、权限范围hash、彩种、状态、完成/总量及JSON回执。当前全新库001–025共84表；`app_state` 仍保存任务、索引和解析缓存，不宣称已拆成独立缓存表。

每次tick最多处理一种原文，0.5秒调度；复用缓存必须同时匹配原文、版本和完整解析上下文，系统异常不缓存。缓存最多10000项；一次最多20000来源、5000原文、每份60000字。来源、期次或配置在运行中变化时失败，拒绝混合快照。完成后GET发现变化仅标记失效；当前来源冲突或超限也保留旧回执并附失效原因，不在GET重算或改账。

统计快照可能含原文与来源关系，作为私有历史诊断留存；整期业务清理不会自动删除既有统计回执。需要清除这类审计数据时应另行制定保留期，不能将业务清理描述为原文全面物理擦除。

## 运行与验证

升级前备份业务数据库/JSON及SecurityStore；MySQL在停止写入后先执行 `php scripts/migrate.php`，再启动webman，迁移025必须先于首次统计写入。JSON无需迁移。默认 `DOCUMENT_STATISTICS_WORKER_ENABLED=true`；设为false并重启可暂停调度，任务仍保留。前端发布完整 `frontend/dist`，通用步骤见[部署手册](deployment.md)。

```powershell
Set-Location D:\liuhecai
php backend/scripts/current-document-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite current-documents
Set-Location D:\liuhecai\frontend
npm run test:current-documents
npm test
npm run build
```

MySQL脚本仅针对其新建、独占33307端口的隔离实例，创建独立验证库并自行关闭；网页测试独占5174/8789。不要并发运行其他浏览器专项，不对5180/8896日常预览提交测试任务或重置数据。

本轮服务36项、MySQL15项通过。SQL故障注入验证进度/结果/缓存不部分提交，重开存储可续跑；账户权限、原始金额与整个业务摘要保持。浏览器覆盖真实后台任务、去重来源、原因筛选、丢失响应恢复、缓存、组织隔离、手机布局及彩种迟到响应。完整结果见[机器摘要](verification/current-document-summary-20261128.json)，截图见[390px页面](verification/local-current-documents-mobile-20261128.png)。

日常预览已更新，GET三种范围均为 `NOT_STARTED`，未创建统计任务；37业务键及28单/12业务员/2反馈不变。回退代码前先暂停统计工作器；保留025表及JSON诊断键以免丢失审计。需要恢复业务快照时先停止所有写入，不能用旧快照覆盖升级后的真实新单。
