# 真实Nginx代理后的下注、结算与撤销闭环

2026-11-28。按[验证前契约](nginx-settlement-contract.md)，扩展现有代理验证器的`--settlement`模式。它从空白随机JSON状态启动webman，所有登录、录单、后台七球维护、策略保存、结算提交/轮询、回读和撤销请求均经过实际Nginx；settlement timer负责推进真实任务，没有直接调用计算器替代HTTP提交。

当前[报告](verification/nginx-settlement-20261128.json)44项通过，包含原28项部署检查及16项结算/持久性检查。期次、订单ID、策略、实际保存的逐项和汇总回执、撤销状态、原始及恢复后明细摘要均保留在settlementEvidence。

| 本地参考样例 | 实际金额 |
|---|---:|
| 投注：特码07为10元、08为20元 | 本金30.00 |
| 正码01/02/03/04/05/10，特码07，含本金赔率47 | 派奖470.00 |
| 原单返水4%，按全部本金 | 退水1.20 |
| 玩家净额＝470＋1.20－30 | 441.20 |
| 收单方净额 | −441.20 |

07中奖逐注净额460.40、08未中逐注净额−19.20。订单汇总、业务员侧栏、数据中心和图片API回执均为441.20；JSON状态中的订单、策略、任务、期次在这些只读回读前后摘要一致。提交完成后重发同幂等键返回原COMPLETED任务，已结算单直接删除409。关闭期次后新的合法下注也返回ISSUE_CLOSED。

结算完成时完整重启隔离webman，API仍读取同一SETTLED回执。然后提交真实UNDO任务并等COMPLETED：原单恢复RECORDED，本金仍30，派奖/最终净额恢复null；原结算任务UNDONE。再次重启，原单及子项摘要保持，迟到的旧结算提交仍返回原UNDONE任务，不发生第二次派奖。

在 `D:\liuhecai`：

```powershell
python tools/verification/fetch-nginx-windows.py
python tools/verification/verify-nginx-deployment.py --settlement
# 原HTTP代理专项仍可单独运行，输出原28项报告
python tools/verification/verify-nginx-deployment.py
```

验证创建独立空闲回环端口、JSON状态、webman PID/日志、安全sidecar和图片目录。账号密码在进程内随机生成，不写入命令行或报告。CLI报告输出本轮随机目录，详细配置/日志/状态保留供复核。进程结束后只终止该脚本拥有的进程，端口确认释放；测试报告中的端口不能作为常驻预览地址。

`--settlement`只在本轮环境中启用SETTLEMENT_WORKER_ENABLED，其他队列/OCR/来源采集仍关闭。生产Vue、PHP、Nginx模板、001–025/84表及解析引擎v16均无修改，日常5180/8896没有录单、结算或删除，37业务键及28单/12业务员/2反馈保持。

本轮为Windows Nginx1.30.8与JSON参考模型实测。仍未验证Linux多进程/systemd、生产MySQL/TLS，也没有取得源站非零结算账本。当前待开奖图片汇总沿用源发布组件的展示差额，并注明待结算；正式结果使用校验后的保存回执。部署入口见[deploy说明](../deploy/README.md)，下注/结算操作见[流程说明](betting-settlement-workflow.md)。
