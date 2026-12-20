# 工作台自动刷新调度与签名复核

对齐2026-11-28当前发布的A调度器与k检查点。周期签名轮询采用0～1999ms随机首延迟，其后每2秒；变化提示以200～799ms延迟尝试提前现有任务，只保留一个计时器，不因连续提示而延后已安排的任务。停止和销毁清理任务。当前本地监听与源相同的same-window业务变化事件，以及恢复可见事件。

`frontend/src/domain/workbenchScheduler.js` 实现调度器及成功读取检查点；`OrderList.vue`继续从已有 `GET /api/bets/workbench-read/orders` 读取revision/rule/access。scope包含账号、市场、期次、人员、查询及已加载页数。签名/范围变化或距成功回读达到30秒才允许完整分页读取；只在完整读取成功提交后记录检查点。失败、取消、草稿阻断、旧范围回执均不标记成功。页面主动刷新、录单成功回读及加载更多不受检查点限制；自动关闭后仍保留原权益检查，统计页保持5秒周期。

没有改变后端、表结构或任何投注/结算金额。已有可见页优先、最多4请求一组和分页整体一致性检查继续生效。自动关闭时源站只更新可见两页金额的分支、跨标签BroadcastChannel仍需分别对齐，本轮不宣称这些已实现。

## 证据与测试范围

源文件：`docs/evidence/live-assets-2026-11-28/wechatBusinessRefresh-e08W3y1q.js`，SHA256 `991d57d1e8482537ab1510599bb42ca69375a1ff4ad1fdc6f1597bf456d81e15`。受限VM仅执行A/k两个无网络函数，比较3组随机时间轨迹和10次检查点结果，均与本地一致；不代表源站实际通知轨迹。重放报告：`docs/verification/workbench-scheduler-source-replay-20261128.json`。

使用上一发行包的实际OrderList组件在隔离端口复现，然后逐字节恢复当前组件：相同受控签名的后续两轮完整读取2次；修复后0次，签名仍轮询。原始订单接口保持实际本地HTTP，只覆盖变更签名便于精确控制时序；不是源站非空账户或财务证据。首次基线在初始订单请求完成前推进时钟，未采到轮询；修正为等待首次响应后复现，旧失败日志保留。此前单独50行长表fixture现在也同步投影其对应变更签名，不能使用无关空后端的签名代替它。原工作台两个故障/迟到回执用例此前等待无变化整表读取，现先通过实际API新增订单改变签名，再触发相同故障及归属检查；不绕过新的成功检查点。

新网页5项验证缓存抑制、签名变化与失败重试、连续业务提示/恢复可见、关闭自动、30秒边界与显式刷新、草稿阻断后恢复。新增6项单元检查计时器唯一、随机首延迟、2秒周期、提示只提前、停止/重启及成功检查点边界。原工作台、可见页优先、长表阅读、实际结算回读及4项快捷录单重点流程另外回归。

## 重放与部署

```powershell
Set-Location D:\liuhecai\frontend
node --test tests/workbenchScheduler.test.js
npx playwright test --config playwright.workbench-scheduler.config.js
Set-Location D:\liuhecai
node tools/research/compare-workbench-scheduler.mjs
python tools/verification/run-workbench-scheduler-checks.py
```

浏览器套件独占5174/8789，依次运行。日常5180/8896只读确认，不重置数据。已有站点替换完整dist即可，无新增DDL；25迁移/84表保持。安装、备份和恢复见[部署手册](deployment.md)。源站当前仅零账样本、非零账务与完整站点等价仍未证明。

## 最终验收

源时序3组/检查点10次、新网页5、原工作台13/优先页6/阅读3/实际回执2/快捷重点4通过；217单元、234模块构建、21项干净验包通过。607份后端保持，25迁移/84表及日常37业务键摘要、28单/12人员/2反馈保持。

运行包：`dafuhao-web-20261128-032039.zip`；SHA256：`47953ce03fa1cdc731ebf79dba3bd20c23b5e646ccc36e1529f510b35c29fa1c`。汇总证据：`docs/verification/workbench-scheduler-summary-20261128.json`。
