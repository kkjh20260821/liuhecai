# 用户反馈网页布局交付

2026-11-28。按[修改前契约](feedback-layout-contract.md)，对齐用户 `/feedback` 的空态和发布表单。源站与本地均测量1440×1000、980×1000、690×1000、390×844，共8个视图；实测840项共享盒模型维度的差值均≤0.1px。此结果只覆盖列出的状态与测量项，不代表非空工单或全站逐像素等价。

`frontend/src/views/AppShell.vue` 为反馈路由提供独立容器类；`frontend/src/feedback.css` 的 `.fc-user` 规则调整字体、内边距、响应式断点、统计卡、筛选/搜索、分栏、空态、帮助卡及发布表单。`FeedbackCenter.vue` 给列表内容增加滚动容器，恢复源站8px内边距。业务接口和状态机未修改；管理员页面沿用原有样式。

源证据为 [feedback-layout-source-20261128.json](evidence/feedback-layout-source-20261128.json)，其现场CSS哈希与已保存发布资源一致。稳定的修改前本地记录为 `verification/feedback-layout-20261128/baseline.json`；最终本地记录为 `after.json`。`before.json` 的本地部分及initial-capture没有完整等待实时连接，仅保留作诊断，不能用作最终比较基线。坐标按文档坐标计算，隐藏节点不比较位置。

本地窄屏点击发布会平滑滚动到表单，源站观察到点击时不改变滚动；此既有行为保留，采样另记scrollY。非空源工单不可用，因此未据此更改详情和回复流程。源站采样未提交反馈、上传截图或打开详情触发已读，认证会话已退出。本地视觉采样仅投影GET为空态，保留实际工单。

在 `D:\liuhecai\frontend` 顺序执行浏览器专项，独占5174/8789；业务写入仅发生在隔离fixture：

```powershell
npm run test:feedback -- --reporter=line
npm run test:shell -- --reporter=line
npm test
npm run build
```

反馈网页6/6覆盖四宽度布局、生命周期、附件、失败/冲突恢复、移动草稿、幂等回复及SSE重连/会话失效；导航6/6、前端单元178/178及211模块构建通过。几何测试等待真实连接及布局稳定，避免把连接提示插入后的过渡状态误判为CSS差异。桌面/手机发布截图已人工检查，无页面横向溢出。

工作区根目录可重放只读日常预览采样与栈检查：

```powershell
node tools/verification/capture-feedback-layout.cjs after
node tools/verification/verify-local-stack.mjs
python tools/research/audit_inventory.py
```

当前5180读取更新后的Vue，dist已构建。没有PHP或数据库变动，无需重启webman或运行seed。迁移仍001–025、84表；日常37业务键的摘要及28单/12业务员/2反馈保持。正式发布前备份上一版前端dist，回退恢复该目录即可，不覆盖业务状态。测试、摘要与限制见 [验证汇总](verification/feedback-layout-summary-20261128.json)。
