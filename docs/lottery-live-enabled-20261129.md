# 自动开奖采集已启用

2026-11-29，已在当前公网部署开启澳门、香港的自动采集，并导入两地各最近十期完整开奖结果。访问后台 → 开奖管理，刷新后可见“自动模式”、采集进程状态和最近同步时间；下方期次目录显示结果。

| 市场 | 最近十期 | 最近已开奖 | 已安排下一期 |
|---|---|---|---|
| 澳门 | 2026323–2026332 | 2026332，2026-11-28 | 2026333，2026-11-29 |
| 香港 | 2026116–2026125 | 2026125，2026-11-28 | 2026126，2026-12-01 |

香港账户的“当前期”遵循原有账号开盘设置，在下一期自己的开盘时间前可能仍显示上一期；“已安排下一期”不代表所有账户立即开盘。采集只应用期号、开奖与明确下期开奖日期，不提交结算任务。

## 来源和核验

- 持续最新结果：`https://181649.com/49api/lottery-last?lotteryType=2`（澳门）、`lotteryType=1`（香港），使用现有UNITE49解析和严格证书/主机校验。
- 澳门历史：`https://history.macaumarksix.com/history/macaujc2/y/2026`，取最近十条完整结果。
- 香港历史：从香港赛马会当前公开页面的GlobalConfig及结果查询契约，使用`https://info.cld.hkjc.com/graphql/base-get/`的`marksixResult(lastNDraw=10)`读取十条官方结果。
- 两地最新一期均已与最新接口交叉核对，六正码集合和特码一致。香港官方历史常按号码大小排序；已有相同六正码集合及相同特码的记录保留原序，最新期按持续接口顺序保存以避免误报冲突。
- 香港官方历史给出开奖日期，不给实际开奖时分秒；新增历史显示时间使用已有本地香港开奖配置21:30，不能当作官方实际开奖时间。澳门历史保留接口的openTime。已存在期次保留其原开奖时间。

## 实际部署

实际环境快照`backend/runtime/local-public/private/environment.json`设为`LOTTERY_SYNC_ENABLED=true`。Windows专属采集进程由已有计划任务`Dafuhao Local Public Web`的supervisor启动并管理，执行`php scripts/lottery-sync-worker.php`；随开机启动，退出后自动尝试重启。API与采集器使用同一现有状态和相同允许主机配置。

两地后台均已设置autoMode=true、各配置一个启用的181649来源。默认30秒每市场检查一次，网络等待在独立进程中进行，不占用HTTP worker；状态中可读workerAlive和lastSuccessAt。

首次导入新增16期、补全2期原有空结果、保留2期已有一致结果。没有删除历史期次，没有覆盖已结算记录。未迁移MySQL，现有29笔订单、12业务员、2反馈，以及钱包、原单修订、结算和个人开盘设置均保持。

历史补齐是本次明确操作；后续持续采集会追加新期，不只保留十期，也不删除更早历史。自动模式的数据源冲突或过期时会记录错误并拒绝覆盖，不伪造成功。

## 验证

- 后台页面真实访问两地，模式为自动、workerAlive=true、lastSuccessAt有效，各十条完整七球结果可见。
- 已观察到每市场连续至少两轮SYNCED/COMPLETE回执，排除只开启开关而未抓取成功。
- 32项历史导入断言通过：十期结构、保留订单/当前指针、既有结果与结算状态、同输入重放、跨市场错误及号码冲突拒绝。
- 43项原自动同步断言通过。首次运行发现旧测试将固定2026-11-26夹具与实际系统日期混用，修正测试为使用原夹具时钟，未修改现有采集算法；失败日志保留。
- 原有订单、业务员、反馈、结算、钱包及个人开盘键逐项保持。没有执行结算。

证据目录：`docs/verification/lottery-live-20261129/`，包括来源原始响应、`normalized-ten-issues.json`、`import-check.json`、`import-apply.json`、`enable-result.json`、`live-admin-verification.json`、两地截图及`summary.json`。

## 停用和恢复

暂停某市场外部同步：在后台“开奖管理”切回手动；现有历史和订单保留。全局关闭时，在维护窗口正常停止本机部署，编辑私有环境快照将`LOTTERY_SYNC_ENABLED=false`，再启动；不要再手动起第二个采集器。

备份在`backend/runtime/local-public/private/before-lottery-activation-*`，包含导入前状态、安全sidecar及运行配置；更早的原业务快照为`before-lottery-enable-state.json`。仅按需要在停写维护窗口恢复配套数据，不能覆盖启用后新增的合法订单。

本次新增的离线历史导入工具`backend/scripts/import-ten-draw-results.php`支持先`--check`后`--apply`，只接受含来源摘要的两地十期规范化文件。它不是公开HTTP端点，不提供任意覆盖已有开奖结果的功能。旧20261128源码ZIP未重打包，当前部署代码及运维文档才包含本次导入工具与Windows监督进程修改。
