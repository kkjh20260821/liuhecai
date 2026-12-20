# 反馈页布局校正交付

更新：2026-11-25。基于 [编码前补查契约](./feedback-responsive-contract.md) 和源站当前空列表/发布表单，修正用户反馈页的窄屏布局。

## 本轮改动

- `frontend/src/feedback.css`：用户页780px断点保持五张状态卡同排，隐藏次要说明；搜索栏按可用空间换行；列表/空态、标题卡、按钮和发布表单间距与已观察规则对齐，描述框最小155px。
- `frontend/src/components/FeedbackCenter.vue`：区分用户页样式、替换私密沟通图标，状态筛选提供 `aria-pressed`，装饰图标不再进入按钮名称。
- 继续使用原有webman反馈、附件、状态流转和SSE接口；没有数据库迁移。

源站新增101–103记录见 [证据索引](./evidence/feedback-responsive-index.json)。原始窗口实际为640×900，浏览器视口覆盖请求未让该窗口切到390px，因此未将103标作手机证据；源站窄屏断点来自当前可见页面及已保存发布CSS。源站表单只展开并取消，未提交反馈/附件。

## 验证

```powershell
Set-Location D:\liuhecai\frontend
npm run test:feedback -- --reporter=line
npm test
npm run build
```

实际结果：反馈专项 **4/4**、单元 **27/27**、生产构建 **118模块**通过。反馈专项使用隔离5174/8789服务和独立状态，覆盖创建/附件/双端处理/冲突恢复/归档、390px布局、失败保留输入、丢响应重试及SSE恢复。运行时日志在 `verification/feedback-responsive-*.txt`。未新增与样式实现镜像的单元测试。

本地390px用户页和发布表单截图已目视检查：五卡单排，分类与输入完整可用，页面无横向溢出。非空工单截图使用本地测试数据，不能证明源站非空布局完全一致。完整截图：`verification/local-feedback-user-mobile.png`、`local-feedback-create-mobile.png`、`local-feedback-user-desktop.png`、`local-feedback-admin-desktop.png`；日常预览截图：`local-feedback-preview-20261125.jpg`。

## 运行与边界

当前可打开 [5180反馈页](http://127.0.0.1:5180/feedback)，代理8896，使用 `backend/runtime/preview-final-20261125.json`。本轮健康检查和本地账号登录通过；未重启旧端口服务。演示入口 `local-demo-gate`、账号 `demo@example.test`、密码 `ChangeMe_12345`。

发布时执行生产构建并更新前端dist即可。已有预览的Vite热更新已核对，不需要重启后端。回退仅需恢复本轮两个前端文件并重新构建，不影响反馈数据。

全站仍未达到功能/像素等价：源站管理身份、非空结算样例、支付退款/真实返佣、开奖来源、OCR/完整语法、配套客户端及全页视觉验收仍待补齐。数据库规范化设计和账务镜像不等于全部业务都已迁出app_state。
