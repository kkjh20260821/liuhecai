# 教程中心响应式布局对齐

后续[共享导航交付](shell-layout-implementation.md)已消除本记录中的约1.30px手机头部差异；下文原始测量仍作为历史证据。

2026-11-27。依据[编码前契约](tutorial-layout-contract.md)及四个实时源页面视口，修正980px介绍栏过早堆叠、690px步骤过早变单列的问题。源站在900px切换介绍栏、680px切换步骤；1440/980/690/390px已逐项比较。

修改`frontend/src/views/TutorialsView.vue`的 scoped CSS 和`frontend/src/styles.css`的教程路由外层padding：容器、标题、介绍栏、步骤卡、编号、图标、描述、链接与提示区按实测布局对齐。图标的实际源盒模型是19×12px，不能仅从局部CSS的width推断高度。介绍栏桌面保持sticky，手机恢复单列，页面底部填满视口。

提示段落用“录单结果”描述本地可验证能力，移除重复的技术状态说明，保持与源段落相同的排版长度；不新增结算能力。四个业务入口和mobile=1上下文保留。

## 证据与检查

- [源几何基线](evidence/tutorial-layout-source-20261127.json)：从实际源DOM提取，测试期望不是从本地实现生成。
- `docs/verification/tutorial-layout-20261127/before.json`：四种宽度的源/本地几何及计算样式；认证会话已注销，没有业务写请求。`before-initial.json`为首次探索，不把其中退出不完整的记录当作已注销。
- `docs/verification/tutorial-layout-20261127/after.json`：日常5180预览的四种宽度；0个页面异常、0个横向溢出，测量完成后会话已注销。
- [验证摘要](verification/tutorial-layout-summary-20261127.json)：所有记录的教程盒模型相对容器上沿误差为0。共享手机导航的约1.30px高度差单独保留，不用负边距隐藏。
- `frontend/tests/browser/help.spec.js`增加从源测量文件读取的四宽度回归；帮助/下载/教程入口3/3通过，单元154/154、Vite194模块通过。
- 已查看980px源/本地对照和390px本地截图。这里只证明测量的布局，不能把矩形一致称为全站逐像素一致。

## 运行和部署

在`D:\liuhecai\frontend`执行：

```powershell
npm run test:help
npm test
npm run build
```

日常预览运行在5180，已通过Vite读取本次源文件。需要重采日常预览时在`D:\liuhecai`执行：

```powershell
node tools/verification/capture-tutorial-layout.cjs after
node tools/verification/verify-local-stack.mjs
```

源站重采才需要通过环境提供SOURCE_ACCESS、SOURCE_EMAIL、SOURCE_PASSWORD，并将参数改为before；凭据不写入代码或结果。before会同时采集源和本地。新源记录应保留旧基线并重新审核，不能仅为通过测试而覆盖源期望。

正式部署前备份上一版前端发行目录，再成套同步`frontend/dist`。本轮没有PHP/DDL变化，无需重启webman或重置数据。回退仅恢复上一版前端源码/发行目录，不回滚业务状态。日常37个非认证业务键内容保持，仍为28单、12业务员、2反馈。

完整业务清单和剩余范围见[网页交付](web-delivery.md)。管理员/财务成功写入、正式支付/非零结算、完整解析DSL以及其它页面逐像素一致性仍未证明。
