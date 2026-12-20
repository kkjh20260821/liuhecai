# 整期清理进度与回执恢复

2026-11-28后续：[期号与开奖结果清理](issue-catalog-deletion-implementation.md)已交付。新任务在最终事务移除活动期号/开奖，删除当前期后明确未配置，新增026迁移；下文“保留期号/开奖”属于旧范围历史记录，不代表新任务。旧已完成任务不会自动补删；源成功策略仍未实证。

本轮根据最新源站公开网页部署包，还原三步进度窗和任务再查看入口，修复本地提交回执丢失后停在未知状态的问题。[编码前契约](issue-deletion-current-contract.md)记录了源证据及明确差异。

## 代码模块

- `frontend/src/components/AdminIssueDeletion.vue`：保留原本地范围确认、10秒请求边界及同一幂等键；提交/继续/取消响应不确定时自动读取原任务。generation/revision较旧的回执不能覆盖当前进度；新状态可清除已失效的请求错误。
- `frontend/src/components/IssueDeletionTask.vue`：独立原生dialog，按源模板展示任务状态、三步进度、实际已提交记录数、服务器时间和返回/重试/取消入口；准备前不显示百分比，COMPLETED前最高99%。
- `frontend/src/issue-deletion-task.css`：从已部署CSS提取此组件规则，仅去掉原Vue scope，保留响应布局和减少动画偏好。
- `frontend/src/domain/issueDeletion.js`：本地固定记录清单的阶段、耗时、任务入口文字投影；未生成源API才有的阻塞会话数、自动重试次数和时间。
- `frontend/src/components/AdminLotteryManual.vue`：已封锁任务显示“查看删除进度/暂停原因/清理结果”，仍读取原任务，不创建重复删除。

PHP、数据库及下注/结算金额算法均未修改。原本地删除范围保留期次和开奖结果，与源确认文本的“也删除期号与开奖结果”仍有差异；不能把本模块验收称为源站删除语义等价。

## 复跑

在完整研究工作区执行，浏览器套件必须顺序运行，各自使用独立5174/8789测试实例：

```powershell
Set-Location D:\liuhecai\frontend
npm test
npm run build
npx playwright test --config playwright.deletion-current.config.js
npx playwright test --config playwright.issue-deletion.config.js
npx playwright test --config playwright.lottery-manual.config.js
npx playwright test --config playwright.issue-settlement.config.js
```

`tools/research/derive-deletion-current-style.mjs`可重提CSS。`deletion-current-visual.spec.js`在本地隔离页面渲染保留源模板与本地组件，验证1440/800/390px及QUEUED/RUNNING/FAILED/CANCELLED/COMPLETED五种状态。受控任务只证明网页投影和丢失重试/取消回执的恢复；实际提交与清理由独立真实工作器测试证明。

基线证据：`docs/verification/deletion-current-before-20261128.json`为一次实际提交、0次自动读取、UNKNOWN；修复后`deletion-current-after-20261128.json`为一次提交、自动读取原任务、COMPLETED。真实原单删除404、下一期原单200、原任务唯一、重开直接显示完成，均在浏览器测试中核对。

生产部署与运行方法见[部署说明](deployment.md)，包内含RUNBOOK、模块说明和下注/结算操作说明。本模块升级仅需重新构建Vue并更新静态文件；已有数据库和业务运行数据应保留。回退使用前一不可变ZIP中的frontend/src和dist，不恢复或覆盖业务数据库。

## 最终验收

新网页3、清理回归3/手动开奖7/结算5通过；源模板15组/792几何检查0差异，233单元、238模块构建、21项干净验包通过。607份后端逐字节保持，日常37业务键及28/12/2记录数保持。

运行包：`dafuhao-web-20261128-040114.zip`；SHA256：`80c47d5c88a3e6dddc7cbd2bc19c328cd05934d3d9d941cc7cf3dd0e6bba9bf8`。汇总证据：`docs/verification/deletion-current-summary-20261128.json`。
