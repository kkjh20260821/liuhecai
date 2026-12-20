# 自动开奖采集、来源切换与期次应用

2026-11-26。本轮按[编码前清单](./admin-lottery-sync-contract.md)补齐已有设置接口的自动模式、独立后台采集和供应商快照的实际应用。源发布客户端的模式开关、来源卡、主备次序与手动禁测已核对；源后台采集周期、冲突决策与成功写回执仍没有运行证据。本地明确采用下述政策，不能宣称全站等价完成。

## 已实现模块

- `backend/app/support/LotterySyncService.php`：两个市场共用持久租约、30秒轮询、优先级/添加次序主备读取、失败记录、配置版本核对和原子目录应用。网络在业务锁外进行，独立进程不会占用HTTP事件循环。
- `backend/scripts/lottery-sync-worker.php`：Windows独立常驻命令及单次执行；Linux `app/process/LotterySync.php` 由 `config/process.php` 注册单独进程。
- `AdminLotteryService`：现有 `PUT /api/admin/lottery/settings/{market}` 实际保存 `autoMode`，继续执行版本、权限和幂等回执。启用需部署开关、活跃采集心跳和至少一个启用来源；关闭不要求worker存活。
- `AdminLotterySources`：返回真实 `autoMode`、采用来源/时间、SYNC日志和运行状态；手动模式禁止测试网络请求，在网络返回后再次核对模式。测试本身不应用期次或结算。
- Vue `AdminLotteryManual.vue`：恢复自动/手动开关、模式成功/失败回读、来源卡、停止或运行状态、最近同步时间；来源弹窗按实际模式禁用测试。没有虚构 `/sync` 接口，也不把“刷新开奖数据”解释成强制采集。

部署与市场两级开关均须开启才应用数据。部署默认 `LOTTERY_SYNC_ENABLED=false`，未部署时页面如实显示“自动采集未启用”；部署后未启动worker显示未运行。心跳5秒内持久化一次，15秒新鲜度或未到期采集租约用于诊断，非操作系统进程存活证明；崩溃后的租约最多保留120秒。

## 应用规则与并发

仅读取已配置且enabled的来源。每次网络请求复用既有允许主机、证书校验、4秒上限、禁止重定向及512KiB限制；不发送业务会话。按最早到期市场调度，完成后安排下次30秒，慢澳门来源不会永久挤占香港。失败/不完整/过期/冲突按原顺序尝试备用来源。

每个市场根事务内取得120秒随机租约；请求前与返回后再次检查部署开关、租约、市场配置和全部有效来源的签名。模式/来源/时间或管理版本改变后，本次迟到结果被丢弃；lease过期不得提交。SQL应用失败不伪造成功日志，租约到期可由下次进程恢复。采集由系统身份执行，不依赖某个管理员会话常驻。

供应商必须明确提供已开奖期、七个互异球、开奖日期、下一期期号及日期。日期加当前平台每日开奖时间形成本地时刻；这不是源后台时刻算法的证明。未来结果和已过期的下一期拒绝；已有同期期次还必须满足其真实drawAt边界与日期。目录指针不后退，较旧已开奖快照即使下一期号相同也不能把账号回退期次改旧。香港下期日期完全取供应商数据，不按次日生成。

事务写入已开奖七球及来源 `LOTTERY_SOURCE:{id}:R{revision}`，下一期加入账号开盘调度；到个人开盘之前继续显示已开奖前期并保持关闭。无个人偏好的账号继承平台时间。被替换的旧当前期也纳入其实际时间窗，防止旧演示OPEN字段一直接受录单。同一快照不重复创建期次、结果版本、管理revision或采用时间；日志可记录重复观察COMPLETE，只有实际变更目录才记SYNCED。

已有不同号码、已有已结算目录、任一账户的已结算订单/明细或settledAt均受保护；下一期即使缺目录也检查已有结算单据。相同已留存结果可作为线索使用，保留原结果来源，不把手工或历史结果归因成新供应商结果。所有现有订单期号、赔率、金额和资金保持；本模块不执行29玩法结算、撤销、复核或删除任务。

## 存储与部署

无新DDL，MySQL继续迁移001–022。兼容 `app_state` 保存 `lotterySyncHeartbeatAt` 和 `lotterySync[market]` 的租约、尝试/成功/下次时间、状态与消息；`lotterySources[market].active` 保存真正采用的来源、revision、期号、快照摘要和时间。来源日志最多30条。实际目录、`lotteryManagement`、active/log与规范化 `issues/draw_results/runtime_issue_catalog_*` 在同根事务提交。备份应覆盖完整app_state与规范化表，不可仅拷贝issues。

新安装先按[部署说明](./deployment.md)安装Vue/webman和迁移，配置允许的来源主机。既有安装先等所有队列空闲，备份状态/数据库与.security，成套更新PHP/Vue并完整重启，不seed，不自动导入测试供应商数据。

Windows启用时，在后端 `.env` 设置 `LOTTERY_SYNC_ENABLED=true` 后重启API；另开一个后端终端：

```powershell
Set-Location D:\liuhecai\backend
php scripts/lottery-sync-worker.php
```

Linux同样设置开关，使用既有 `php start.php restart -d` 完整重启；独立 `lottery-sync` worker由webman启动。Windows应通过服务管理器守护CLI，关闭终端会停止该进程。需与API使用相同数据库、环境与允许主机。`php scripts/lottery-sync-worker.php --once` 只执行一次实际到期检查，仍遵守市场模式/nextAttemptAt，**不是只读检查命令**。

后台先添加/启用来源，再切换自动模式；启动前不开启外部请求。切回手动后停止新请求及未提交的应用，已安排期次仍按其持久时间窗开关盘。需要停用部署采集时，先将两个市场切手动，随后停止CLI或设置false并重启Linux/API；不要删除业务期次。已应用的期次不可回退至忽略lotteryManagement的旧代码；优先前滚，必要恢复应使用一致的整套代码与数据备份，不能覆盖后续合法订单。

## 验证重放与边界

在项目根运行：

```powershell
php backend/scripts/lottery-sync-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite lottery-sync
php backend/scripts/lottery-sources-smoke.php
php backend/scripts/lottery-manual-smoke.php
```

在frontend运行（共享5174/8789/8794，顺序执行）：

```powershell
npm run test:lottery-sync
npm run test:lottery-manual
npm run test:lottery-sources
npm run test:admin
npm run test:issues
npm run test:workbench
npm test
npm run build
```

服务专项43项涵盖禁用不写/不请求、启用条件、真实保存开关、主备、重复、时刻冲突、较旧快照、未开奖前期防倒退、跨账户结算保护、租约竞争/过期/恢复与市场公平性。MySQL22项使用自有33307新库，实际draw_results INSERT、issues INSERT、最终app_state UPDATE拒绝时整笔回滚；独立连接/新PHP进程读回及重复不增结果版本通过，22迁移再次执行全SKIP、77表且实例已关闭。

浏览器3条使用真正独立的PHP CLI与回环HTTP源，主源坏JSON后备用成功，普通账号和后台读取同一七球/下一期；另验证手动禁测、模式往返、失败保留真实旧状态与会话撤销。该动态供应商明确为合成fixture，不能视为源站供应商或源后台成功实证。截图为 `docs/verification/local-lottery-sync-{desktop,mobile}.png`。测试进程结束后采集CLI已退出，不留日常后台采集。

关联回归：手动浏览器7/7、来源6/6、后台14/14、业务开奖8/8、工作台12/12；来源服务48项、手动36项、开奖82项与工作台签名11项通过。来源MySQL24项再次通过。前端130项单元、189模块生产构建及213个PHP文件语法检查通过。汇总见 `docs/verification/lottery-sync-summary.json`，逐项日志均使用 `lottery-sync-` 前缀。

日常5180/8896已成套更新，升级备份 `backend/runtime/preview-before-lottery-sync-20261126.json` 及同名 `.security` 保留。只读核验确认部署采集关闭、港澳手动模式和手动禁测，无来源或SYNC日志；41个非会话活动键（含管理员凭据）逐内容保持，仍为28单/12业务员/2反馈，也没有新增lotterySync运行状态。`node tools/verification/verify-lottery-sync-preview.mjs http://127.0.0.1:5180` 可重放此核验，仅适用于备份后无其他合法业务写入的状态；结果见 `lottery-sync-preview-http.json`。

本地仍未完成统一组织开盘预览/应用、29玩法结算、撤销/复核/删除任务，以及正式支付、真实微信客户端与全站视觉验收；源后台自动采集具体政策也仍未知。各类测试通过不能替代这些整体目标。
