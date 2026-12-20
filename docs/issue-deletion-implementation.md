# 整期删除网页与后台任务交付

2026-11-28后续：[期号与开奖结果清理](issue-catalog-deletion-implementation.md)已交付。新任务在最终事务移除活动期号/开奖，删除当前期后明确未配置，新增026迁移；下文“保留期号/开奖”属于旧范围历史记录，不代表新任务。旧已完成任务不会自动补删；源成功策略仍未实证。

2026-11-28跨彩种清理续跑修复：精确提交回执允许共享工作台记录交错清理，拒绝内容变化/未提交绕过；快捷与OCR跳过冻结记录，迟到OCR不复活已删案例。跨彩种服务12、工作器6、MySQL10、删除网页3/3、真实OCR网页4/4及原业务服务回归通过；无新DDL/前端改动，日常37业务键与28单/12业务员/2反馈保持。[实现与复现](./deletion-overlap-implementation.md)。

2026-11-28。已按[契约](issue-deletion-contract.md)接通开奖管理删除确认、任务进度、失败继续和未开始取消。只在隔离fixture验证实际清理，不在日常预览执行删除。

## 网页使用

1. 本地超级管理员进入开奖管理，在目标彩种/期号点“删除”。
2. 核对所有账号订单数、账号数、已取消数、统计时间，以及工作台时间窗口；取消确认不会提交任务。
3. 确认后后台分批执行，窗口可“后台运行”。服务器准备后不可取消；未开始排队任务可“取消等待”。
4. 网络不明时先“查询任务状态”，不新建任务。FAILED点“继续删除”，从原游标继续；COMPLETED才显示100%。完成后期次为“已清理”，修改、设为本期和结算禁用；“删除”仍可查看原完成任务。

会清理业务状态中的原单和关联记录；原数据保存在服务器私有审计，图片字节仍在私有存储，不提供还原清理入口。账号、充值钱包、开奖结果和原结算财务审计保持。已有结算被清理后不能撤销该结算或重新结算。源非空删除结果、远程微信工作台及财务处理仍未证明。

## 代码模块

- `IssueDeletionService.php`：范围统计、鉴权、幂等、队列、准备、批次、重试、取消。
- `IssueDeletionScope.php`：账号开盘窗口、原单与ID关联记录清单、hash核对删除。
- `IssueDeletionGuard.php`：根存储事务封锁、AccountStore和工作器复活防护。
- `IssueDeletionRepository.php`：同事务移除规范订单/逐注/链接和关联SQL记录，持久任务/封锁。
- `AdminIssueDeletion.vue`、`domain/issueDeletion.js`：确认、进度/耗时/更新时间、未知提交恢复和回执校验。
- `AdminLotteryManual.vue`、`AdminLotteryService.php`：启用删除及清理状态显示；结算与复核服务遵守清理封锁。
- `024_issue_deletions.sql`：两张新表；JSON/MySqlStore、Bootstrap接入，后台0.5秒调度。

## 部署和验证

常规安装见[部署说明](deployment.md)：后端composer install，配置数据库后执行`php scripts/migrate.php`；Linux运行`php start.php start`，Windows运行`php windows.php`。前端npm install、npm run build，Nginx反代`/api`。生产须在替换代码前备份并应用024，当前001–024、83表。已有001–023环境没有删除任务写入时仍可运行；没有024则删除任务写入明确失败，不静默漏投影。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/issue-deletion-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite issue-deletion --runtime-root C:\Users\Administrator\.codex\tmp\liuhecai-validation
```

在`D:\liuhecai\frontend`顺序执行（隔离5174/8789）：

```powershell
npm run test:issue-deletion
npm run test:issue-settlement
npm run test:settlement-review
npm test
npm run build
```

服务34项；MySQL13项，含第二条SQL删除故障整批回滚、保留已完成批次、重启/独立连接读取、同请求重放和实际非零钱包保持；删除网页3/3，覆盖取消确认无POST、丢响应查询原任务、跨账号实际清理、香港别名、注入/权限拒绝、完成后禁用操作、下一期和其他彩种保留。原结算网页4/4、复核网页1/1；结算服务28、复核27、侧栏29、开奖维护36通过。原结算MySQL16项在024/83表下回归通过。单元170/170、206模块构建、PHP17文件lint与Python3文件语法检查通过。机器报告见[验证摘要](verification/issue-deletion-summary-20261128.json)。

## 日常预览和回退

日常5180→8896已更新，部署前检查快捷/OCR/回归/结算/删除队列空闲，保留原进程环境完整重启，不seed、不创建清理任务。首次重启被瞬时子进程检查拦下后未操作；重新核对只剩已知conhost再备份重启成功。

备份：`C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-issue-deletion-20261128.json`与同目录`preview-before-issue-deletion-20261128.security`。只读验收：`python tools/verification/verify-issue-settlement-preview.py --deletions`，仅管理员既有会话GET列表、统计、当前期和结算策略，不提交删除/下注/结算。日常37非认证业务键与28单/12业务员/2反馈保持。

回退代码前须停止新提交并处理在途任务。已提交的清理批次不能用旧JSON覆盖；保留024任务清单和封锁，禁止丢失后放开旧请求。无需回滚现有钱包。该模块完成本地清理链路，源站资金公式、支付清算和全站等价验收继续保持未完成。
