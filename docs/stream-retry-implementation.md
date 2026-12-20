# 通知断线重连与当前源站复核

2026-11-28源站公开入口和64份依赖资源重新只读采集。没有执行源页面脚本或提交投注、补货、支付等业务写入。提供账号只用于独立短期认证及GET回读，最后注销；凭据、个人标识和具体账户金额未写入采样报告。

## 当前源站证据

当前澳门期为2026331，49个号码的金额、预计输赢和补货均为零；八类汇总金额为零、实际玩家输赢为null；结算侧栏9行全零。首个结算采集请求漏传issueNumber返回400，按留存客户端补齐后200，错误及修正分开保存，不能将400归因为源端变更。

公开64文件按逻辑文件名比较：28份逐字节相同，26份只变化依赖文件名，auth另变化构建标记；业务员/客户端两份CSS仅Vue scope标识变化，其余6份JavaScript及1份CSS需语义复核。本轮完成通知stream一项；业务员页发现可见页优先读取/刷新调度变化，后台和客户端相关发布变化仍待核。没有因此宣称完整新版本等价。报告：`docs/verification/source-release-comparison-20261128.json`；运行证据：`source-business-recheck-20261128.json`。

本轮先完成确定的 `rewardWalletStream` 重连变更。该模块由业务员侧栏使用，旧版固定指数等待；当前版变为 `Math.round(base*(0.75+random()*0.25))`，指数基准仍1秒至30秒。online事件通过1秒基准调度，已有连接或认证失效时不重连。

## 实现

`frontend/src/domain/streamRetry.js`提供一致延迟函数；`feedbackStream.js`用于结算侧栏与反馈，新增统一调度、活动请求互斥和finally释放控制器；保留65秒超时、事件去重、auth-expired终止及销毁清理。`RewardsView.vue`使用同一延迟和online策略，避免每次联网事件中断健康连接；认证失效后online不重试。通知只触发授权JSON重读，不直接产生、修改投注或结算金额。

当前源函数在受限VM中以失败响应fixture执行，随机值0/0.5/1分别比较7段指数延迟、重复online的即时请求数、唯一待重试定时器和dispose清理，均与本地函数一致。证据：`docs/verification/stream-retry-source-replay-20261128.json`。该测试没有网络能力，不是源站实时断网测试。

## 重放与部署

```powershell
Set-Location D:\liuhecai\frontend
node --test tests/streamRetry.test.js
Set-Location D:\liuhecai
node tools/research/compare-stream-retry.mjs
python tools/verification/run-stream-retry-checks.py
```

浏览器套件依次运行，独占5174/8789。新网页3项验证精确750ms重试、在线事件合并、认证失败终止、有效连接保持和导航后abort。原结算侧栏、反馈和奖励流程另回归。6项新单元测试验证延迟端点、指数封顶、事件去重、401/403、auth-expired、dispose及活动连接无重复请求；其中所有timers/fetch均是隔离fixture。

本轮无后端业务或DDL变化，部署时替换完整dist；源码预览由Vite加载。表结构仍25迁移/84表，备份和安装步骤见[部署手册](deployment.md)。此前MySQL下注结算矩阵仍是参考模型证据，本轮不重算业务金额；源非零财务、完整页面与当前所有发布增量等价仍未证明。

## 最终验收

新网页3、原侧栏3/反馈6/奖励21通过；203单元、232模块构建、21项干净包验收通过。607份后端保持，25迁移/84表及日常37业务键摘要、28单/12人员/2反馈保持。

运行包：`dafuhao-web-20261128-025615.zip`；SHA256：`b3100bb82b9290c08d3e4209b21989a3c720906a25fe2317a3483a7fac86a6fc`。汇总证据：`docs/verification/stream-retry-summary-20261128.json`。
