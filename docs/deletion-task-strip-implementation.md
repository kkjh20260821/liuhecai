# 删除任务提示与后台完成回读

网页开奖管理现已补齐源站的删除任务提示条：关闭运行窗口后可继续查看进度，任务完成或暂停后可重新显示结果，确认终态后收起。编码前证据及范围见[契约](deletion-task-strip-contract.md)。这是本页关注的任务提示，不是新增永久历史页面。

## 模块与流程

`AdminDeletionTasks.vue`读取当前彩种的现有GET任务接口，活动任务1.5秒、空闲5秒轮询，请求10秒超时。临时失败保留最后确认任务并显示重新连接；401/403清除任务及旧窗口。切换彩种、会话、权限和页面可见性取消旧读取，较早版本不能覆盖更新的进度。

`deletionTasks.js`按不可变任务id合并，保留revision较新的回执，按源顺序将活动/失败放在终态前。它区分“关闭后台运行窗口”和“确认完成”：关闭活动任务不停止服务器任务；已关注任务到达完成/暂停/取消可通知一次。已确认完成在本页面收起；重新载入不会把既有完成记录伪造成新通知。会话内切换彩种保留确认状态，只显示当前彩种任务。

`AdminLotteryManual.vue`在工具栏下挂载任务条，确认、编辑或其他任务窗口打开时不抢占，待窗口关闭再呈现待通知任务。`AdminIssueDeletion.vue`支持明确taskId回读；同一期两代任务各自打开，指定任务找不到时提示重新读取，不能退回新删除确认或误用另一代任务。继续、取消仍用原任务id，不新增后台操作语义。

`deletion-task-strip.css`只提取源当前组件7条CSS规则并限定在本地开奖管理容器。排队/完成两状态、1440/800/390px共6组、96项几何对照差异0；其他阶段文案按本地实际字段显示，未生成源数据库阻塞/自动重试信息。

PHP、数据库、迁移及下注/结算算法无变化，仍26迁移/84表。任务条使用公开状态，不读取任务私有原单或catalogSnapshot。

## 复跑与运行

在完整研究工作区依次运行浏览器套件，均使用隔离5174/8789实例：

```powershell
Set-Location D:\liuhecai
node tools/research/compare-deletion-task-inbox.mjs
node tools/research/derive-deletion-task-strip.mjs
Set-Location .\frontend
npx playwright test --config playwright.deletion-tasks.config.js
npx playwright test --config playwright.catalog-deletion.config.js
npx playwright test --config playwright.issue-deletion.config.js
npx playwright test --config playwright.deletion-current.config.js
npx playwright test --config playwright.lottery-manual.config.js
npx playwright test --config playwright.issue-settlement.config.js
npm test
npm run build
```

原生浏览器不需要客户端。本版升级只需构建并替换Vue静态文件；完整安装及MySQL026要求见[部署运行](deployment.md)。回退用上一发行包的前端代码/dist，保留业务数据库及运行文件。

## 证据边界

基线真实清理提交后关闭窗口，没有任务条；修复后只有一次实际POST，返回列表后有入口，真实工作器最终COMPLETED、期次移除，页面重新显示结果。中间RUNNING GET状态在测试中受控延迟，完成回执来自实际本地API；不是源站任务成功证据。其他受控DTO验证失败续跑、旧revision、跨彩种迟到响应、会话拒绝、编辑阻挡和同一期代次隔离。

源 `cn/dn/ln/un/vp` 在限制VM中的4组16个快照，与本地关注/关闭/完成确认状态一致。布局使用留存编译模板离线重放，不能替代源管理员动态验收。首次完整新增套件中末项试图编辑前项已真实删除的期次失败，改为编辑保留邻期后复跑；生产代码未为测试恢复已删期次。

源管理员/财务非零回执和全站一致性仍缺少权威证据，保持未完成判定。

活动重试/关闭窗口后会立即按实际任务状态重新安排轮询，避免沿用暂停态的空闲间隔。测试对照同时区分每个任务id的不可变generation；旧控制fixture复用同id改generation已改为独立新id，避免制造真实API不会返回的归属变化。

新增套件第二次完整运行的轮询断言曾依赖绝对请求次数，受窗口自己的GET与提示条GET交错影响；改为记录变更前次数并验证随后新增读取。同步补上暂停→运行时重排活动轮询，最终完整新增套件6项通过，早期失败日志保留。

## 最终验收

源状态4组16快照、模板6组96几何检查0差异；新网页6、期次清理2/原清理3/进度3/开奖7/结算5通过；239单元、241模块构建、21项干净验包通过。5份前端生产文件变化，608份后端字节保持，26迁移/84表及日常37业务键、28/12/2记录保持。

运行包：`dafuhao-web-20261128-094343.zip`；SHA256：`32650a485ad3dff89f1489d0344003025d629f4f85e0cd1eb175e2628c51464f`。汇总证据：`docs/verification/deletion-tasks-summary-20261128.json`。
