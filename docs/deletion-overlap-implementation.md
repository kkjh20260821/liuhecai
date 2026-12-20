# 跨彩种清理续跑与工作器衔接

2026-11-28。复核已交付整期删除与下注/OCR队列时，隔离复现两个问题，并完成修复。本增量不修改源站、不在日常数据上创建删除任务。[原整期清理范围](issue-deletion-contract.md)继续适用。

澳门和香港清理的工作台时间窗可能重叠。原实现中，澳门任务准备后失败，香港任务执行相同工作台记录时会被澳门封锁拒绝；即使解除此阻挡，澳门重试也会因共享记录已不存在而失败。失败实证保存在`docs/verification/issue-deletion-overlap-before-20261128.txt`，不是仅由源码猜测。

现已将根事务许可限制为某个原RUNNING任务本次实际提交游标对应的精确清单。其他期次封锁允许这个清单的删除，不允许顺便修改其他记录，也不能仅增加任务修订绕过封锁。另一任务已提交同账号、同集合、同稳定键及同原始哈希时，缺失记录才可记为完成；未提交游标、不同内容和同键被改写都仍冲突。列表位置会重排，回执使用原内容身份而非数组下标。原清单、任务总数和私有审计仍保留，不重新采集动态范围。

另一个问题是快捷任务和图片OCR在记录已冻结时仍尝试更新，被根事务拒绝后反复阻塞队列。现于扫描、锁内领取、识别结果回写和录单回写时检查冻结范围，跳过目标记录，下一期合法工作仍继续。图片已删除后迟到的识别成功/失败回执只释放工作器本地claim，不创建null案例或复活原图片。

代码：`backend/app/support/IssueDeletionScope.php`、`IssueDeletionGuard.php`、`IssueDeletionService.php`、`QuickTaskService.php`和`ImageOcrWorker.php`。无前端代码变化，无新增DDL，当前001–024、83表不变。

## 运行与证据

在`D:\liuhecai`执行：

```powershell
php backend/scripts/issue-deletion-overlap-smoke.php
php backend/scripts/deletion-worker-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite deletion-overlap --runtime-root C:\Users\Administrator\.codex\tmp\liuhecai-validation
```

在`D:\liuhecai\frontend`依次执行：

```powershell
npm run test:issue-deletion
npm run test:image-ocr
```

跨彩种服务12项，涵盖中断、两市场交错完成、重启恢复、同回执重放、未授权修订绕过拒绝、同键内容变化及列表重排。工作器6项，涵盖冻结跳过、不阻塞下一期、清理完成、迟到OCR成功/失败不复活。MySQL10项，注入澳门与香港各自SQL故障后分别续跑，独立连接确认两个任务COMPLETED、剩余仅下一期原单及相应逐注/链接，钱包保持。原删除网页3/3、OCR网页4/4；原删除服务34、结算28、复核27、快捷18、真实OCR22、图片案例8项回归通过。PHP8文件lint和Python1文件语法检查通过。[机器摘要](verification/deletion-overlap-summary-20261128.json)。

## 预览部署

仅同步PHP，队列空闲后按原进程环境备份重启8896，Vue预览5180保持。备份在`C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-deletion-overlap-20261128.json`及同名`.security`目录。执行`python tools/verification/verify-issue-settlement-preview.py --deletions`只读回查；原37业务键摘要及28单/12业务员/2反馈保持，没有配置策略、提交结算或删除。回退不得丢弃024任务私有清单和已提交游标。源端真实资金公式、支付清算及全站界面/功能等价继续保持未完成。
