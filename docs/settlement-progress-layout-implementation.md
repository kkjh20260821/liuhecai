# 结算进度面板界面对齐

2026-11-28。按[编码前契约](settlement-progress-layout-contract.md)对齐整期结算/撤销的进度视图。首次仍明确选择赔率口径；任务开始后显示独立进度面板，账号汇总可展开，待复核单通过单独入口打开。未改PHP结算事务、计算公式或数据库结构。

## 已实现

`AdminIssueSettlement.vue` 使用原生模态dialog，按源布局呈现状态图标、标题、彩种期号卡、百分比、原单数、重读及返回入口。关闭后后台继续执行，Esc/Tab和焦点恢复保留；开奖列表刷新替换了原按钮时，回到对应期的有效结算/撤销按钮。

最终任务状态才显示100%，处理数等于总数仍运行时最高99%；总数未知/零且尚未完成时不设进度条value。提交丢响应隐藏再次提交入口，先重新读取进度。失败或待复核可显式继续同任务，策略仍可展开调整；已完成时显示“知道了”。上一轮撤销后保留“确认重新结算”；任务读取按本期最高代际匹配动作，不能用上一轮已完成撤销挡住新一轮撤销。隔离网页实际验证结算→撤销→再结算→再撤销，原单回读恢复且历史代际保留。

本地 `COMPLETED` 映射完成视觉，不改持久状态名。源端表示部分完成的 `REVIEW_WAIT` 文案没有直接照搬：本地保持“本期尚未提交任何结算”，复核通过后手动重试。展开账号汇总及本地参考策略属于保留功能，并非声称源站原进度面板具有相同内容。

## 源资源与布局验证

`tools/research/settlement_progress_layout.mjs` 校验留存JS散列及组件UTF-16范围，提取该组件50条CSS并保留媒体条件，生成 `frontend/src/issue-settlement-progress.generated.css`。额外记录21个原始状态helper/模板常量，用于离线回放，不将服务端结果注入生产。

`tools/research/replay_settlement_progress.mjs` 在127.0.0.1:8900使用本地Vue渲染原始组件，任务props为合成数据。源资源没有外网请求或页面异常，完成1440/390px的处理中、完成、提交不明、撤销共8个视图。记录为 `evidence/settlement-progress-layout-replay-20261128.json`。

本地浏览器用相同任务数值的GET回执比较1440/390px处理中与完成态：面板、标题、图标、期号卡、进度和说明的96项尺寸/相对位置最大差0px。该测量不包含本地展开汇总/复核表单，也不证明所有页面逐像素一致。源/本地截图和差异记录见 `verification/settlement-progress-geometry-20261128.json`。

## 运行与复现

```powershell
Set-Location D:\liuhecai
node tools/research/settlement_progress_layout.mjs
node tools/research/replay_settlement_progress.mjs
Set-Location D:\liuhecai\frontend
npm run test:issue-settlement
npm run test:settlement-review
npm test
npm run build
```

源组件回放占用8900后自动关闭；浏览器专项独占5174/8789，顺序执行。真实下注/结算/回读/撤销使用独立fixture，未向日常5180/8896提交写入。验证为结算网页5/5、复核1/1、单元172/172，构建210模块。

本轮只有前端更改，5180开发预览自动加载；正式部署发布完整 `frontend/dist`，回退恢复上一版完整dist。后端不用重启，无新增迁移，当前001–025共84表。日常业务摘要与28单/12业务员/2反馈通过只读复验保持。源真实非零结算与管理员/财务成功写回仍未验证。
