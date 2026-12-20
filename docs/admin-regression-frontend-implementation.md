# 回归案例前端交付

日期：2026-11-25。先完成发布组件、接口消费字段与样式审计，再实现页面。后端、数据库和部署说明见 [模块交付文档](./admin-regression-implementation.md)；源功能范围和未确认项见 [编码前清单](./admin-regression-contract.md)。

## 文件与交互

- `frontend/src/components/AdminRegressionCases.vue`：原文录入、筛选分页、解析抽屉、人工预期/意见、金标与修复验收、删除恢复、导入去重、所选运行、整期进度、完整证据导出。
- `frontend/src/domain/adminRegression.js`：严格响应校验、人工确认门禁、导入校验、状态标签、金额公式与声明合计对照。选择顺序和重复原样保留。
- `frontend/src/admin-regression.css`：473条源作用域规则隔离到 `.dfh-regression`，补充可读证据、响应状态及手机网格约束。
- `frontend/tests/adminRegression.test.js`、`frontend/tests/browser/admin-regression.spec.js`、`frontend/playwright.admin-regression.config.js`：领域与真实本地API浏览器验证。

组件以 `sessionKey` 隔离会话，发出 `busy-change` / `session-expired`，暴露 `refresh` / `canLeave`。AdminView负责权限导航和会话失效后的登录跳转。写响应未确认时保留原requestId及完整请求，只有主动重试才再次提交；冲突重读保留人工意见。未保存编辑离开需要确认。

最新运行按 `latestRunId` 读取，执行异常不会被以前的成功解析替代，也不会打开详情后自动重跑已有失败结果。当前过期结果和历史结果分别提示；历史仍显示原始结论。长版本串保留在title提示，正文展示接口提供的生产代次。程序结果引用只填入草稿，不能绕过逐项人工确认。

包额显示本段总价，不乘展开注数；声明合计按原文分组/整单范围比较。详情显示最近10次运行与20次审核，导出保留全部证据。本地导出实读为FIXED、金标、2次运行、4次事件，选择`01、02`、2注20元。

## 验证

从 `D:\liuhecai` 执行；浏览器配置自行启动隔离的5174/8789服务，结束后关闭。以下浏览器命令必须顺序执行，不能共用端口并发。

```powershell
npm run test:admin-regression --prefix frontend
npm run test:admin --prefix frontend
npm run test:admin-parser --prefix frontend
npm run test:quick --prefix frontend
npm test --prefix frontend
npm run build --prefix frontend
```

专项浏览器10项通过：完整创建→解析→预期确认→错误审核→重新解析→验收→金标→导出与历史；创建丢响应幂等；编辑关闭保护和版本冲突；导入/来源去重/恢复；所选批量与真实异步整期完成；390px手机证据/编辑无溢出；错误DTO禁止写入后恢复；删除确认框内丢响应重试；最新ERROR不替代；过期会话退出。最新ERROR场景使用明确的本地响应契约夹具，其余业务流程走隔离本地服务。全部专项测试捕获页面异常并断言为零。

手机曾发现两处真实溢出：明细网格默认列最小宽度，以及汇总状态/金额网格多出11px。已将对应列设为 `minmax(0,1fr)`、网格子项 `min-width:0`、数字输入宽度约束，并保留页面和抽屉 `scrollWidth <= clientWidth` 的严格断言；未以隐藏溢出放宽验证。

领域单元10项、完整前端单元102项通过。关联浏览器管理员12项、解析规则11项、快捷解析11项全部通过；连同专项共44项浏览器测试。生产构建成功，156个模块；回归组件JS约59.42kB，gzip约19.57kB。主入口约550.95kB，仍有既有的500kB构建提示。

日志：

- [专项浏览器10项](./verification/admin-regression-browser.txt)
- [领域单元10项](./verification/admin-regression-unit.txt)
- [完整单元102项](./verification/admin-regression-all-unit.txt)
- [构建](./verification/admin-regression-build.txt)
- [管理员关联](./verification/admin-regression-related-admin.txt)
- [解析规则关联](./verification/admin-regression-related-parser.txt)
- [快捷解析关联](./verification/admin-regression-related-quick.txt)

## 视觉核对与限制

列表、解析、预期编辑和历史使用源发布组件的结构与样式证据；桌面内容区已与源合成重放截图目视比较。源参考使用合成数据，本地使用真实隔离服务数据，不能把数据/成功通知差异当作像素等价证明。源后台未获得运行样本的字段与语法依然保留未确认状态；本轮不宣称全站完全等价。

- [桌面列表](./verification/local-admin-regression-list-desktop.png)
- [桌面解析](./verification/local-admin-regression-process-desktop.png)
- [桌面运行记录](./verification/local-admin-regression-runs-desktop.png)
- [整期运行完成](./verification/local-admin-regression-progress-desktop.png)
- [手机解析真实视口](./verification/local-admin-regression-process-mobile-viewport.png)
- [手机编辑真实视口](./verification/local-admin-regression-editor-mobile-viewport.png)
- [完整导出样本](./verification/local-admin-regression-export.json)

另外保留 `local-admin-regression-process-mobile.png` / `local-admin-regression-editor-mobile.png` 全页截图；固定抽屉在全页截图中随背景滚动位置落在画布中部，判断手机实际可用性应看上面的viewport图。归一化原文范围与词元证据可滚动查看，审核意见在抽屉底部可操作。离开保护、严格DTO门禁和异步整期轮询是本地明确增强，不冒称全部来自源实现。
