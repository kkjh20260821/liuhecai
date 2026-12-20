# 工作台可见页优先刷新

本轮对齐2026-11-28当前发布 `SalesView-Bq3Ng11W.js` 中的四页分组优先读取。500行、10页、阅读第10页的本地复现：修复前请求1～10，修复后先9、10，再1～8；最终表格仍按自然顺序显示500行，已观察锚点位移0px。最初基线的锚点受测试点击自动滚动影响，只能用它证明请求顺序，不用于宣称位移改善；后续开关用不移动视口的DOM点击检查。

## 源站依据与实现

留存发布文件SHA256为 `a32365eaef04984e4f2b4bcc62fb5454dae1991c8e1899af6dea78de55d6e91c`。Zl将可见页映射到四页组，优先读该组，再读其他组，按自然页序合并。该函数在受限VM中与本地分组算法对照21组，覆盖1/2/4/5/8/10/38页及首/中/末位置，顺序和合并结果一致。Qe签名谓词固定true，因此此对照只证明优先级与合并顺序；本地冲突门禁另用明确的API字段测试。

`frontend/src/domain/workbenchRefresh.js` 读取首个可见行决定组，适配已有单页GET接口，每组最多4个并发请求，组间依次运行。只有全部有效页的 `viewRevision/total/visibleTotal/viewLimit/viewLimited/summary` 一致、页码/行数/hasMore及稳定ID无冲突时才返回按自然页序排列的新快照。页数缩小会剔除超出的旧页；没有逐批覆盖部分表格。

`OrderList.vue` 仅在业务员后台静默刷新使用该读取器，原统计页、主动查询与加载更多保留已有流程。15秒取消、代次/归属、弹窗/草稿/导出/自动开关检查继续控制最终提交；读取失败保留旧行与旧汇总，版本冲突等待下次刷新。finally取消同一批剩余请求并释放控制器。源站多页端点与本地单页API不同，不把客户端算法对照称为端点或真实账务等价。

## 验证与运行

```powershell
Set-Location D:\liuhecai\frontend
node --test tests/workbenchRefresh.test.js
npx playwright test --config playwright.workbench-priority.config.js
Set-Location D:\liuhecai
node tools/research/compare-workbench-priority.mjs
python tools/verification/run-workbench-priority-checks.py
```

浏览器套件独占5174/8789，依次运行。新网页6项包含优先读取/自然顺序/阅读位置、版本冲突、汇总冲突、网络失败、中途关闭自动更新、500→60行缩页。它们使用明确标注的受控分页DTO，不冒充源站非空订单。8项新单元测试包含并发峰值4、组内版本变化、访问额度/汇总冲突、稳定ID重复/缺行、取消及空快照。原阅读锚定、工作台、订单操作、实际结算回读和快捷录单另回归。

无需后端或新DDL。部署时替换完整dist；已有PHP/25迁移84表保持，安装及恢复见[部署手册](deployment.md)。本轮不向日常8896或源站写业务。源站其余刷新调度、后台增量和非零财务等价仍待复核，本模块不支持全站完成声明。

## 最终验收

源函数21组、新网页6项、原阅读3/工作台13/订单4/实际回执2/快捷28通过。干净包21项、211单元/233模块构建通过；607份后端保持，日常37业务键摘要、28单/12人员/2反馈保持。

运行包：`dafuhao-web-20261128-030510.zip`；SHA256：`5089c7ae67e2347ac828932580bbf9425f41ebecdfbc571f59be9ab075211f7b`。完整证据：`docs/verification/workbench-priority-summary-20261128.json`。
