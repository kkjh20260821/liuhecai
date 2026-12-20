# 工作台签名读取失败与旧范围清理

根据最新公开部署脚本补齐网页刷新失败边界。编码前范围见[契约](workbench-read-failure-contract.md)。本次仅修改 `frontend/src/components/OrderList.vue`，不改变下注解析、结算金额、PHP或数据库。

## 行为

签名GET失败不会从finally继续发起整表GET，也不会记录成功检查点。503/断网/超时保留最后确认的表，后续正常签名可继续刷新。401/403、业务员不存在/禁用及玩法不可访问时，清除旧订单、汇总、选中项、明细/解析/图片弹窗和导出状态，同时取消进行中的旧读取；保留接口错误供核对。恢复合法响应后重新读表，旧选择不恢复。

签名响应同时绑定账号、彩种、期号、业务员/筛选范围及本地请求generation。较旧读取的成功或错误不能在一次明确刷新之后覆盖新表。原两秒随机调度、30秒成功检查点、可见页优先、草稿保护及auto-off可见金额回读继续复用。

本地成功响应仍使用已有access.viewLimit校验；有有效access但缺少签名时沿用原完整读取后备。源对缺失access的成功DTO还有可见页/整表后备，本次未扩展该异常DTO兼容，不宣称所有签名格式等价。

## 证据与复跑

`tools/research/compare-workbench-read-failure.mjs`在限制VM中回放留存源 `_u` 的6种失败分支：503不刷新；401/403与三种源业务拒绝清空旧范围，均不读取整表或更新检查点。只是静态部署代码的隔离回放，不是源站真实拒绝响应。

本地基线：实际原单数据配受控503，在检查点过期后额外整表GET为2；受控403仍留2张旧单。修复后对应均为0。专项还覆盖网络失败、15秒超时、原单选择/弹窗撤去、会话失效、本地业务员404、恢复和迟到旧403隔离。

```powershell
Set-Location D:\liuhecai
node tools/research/compare-workbench-read-failure.mjs
Set-Location .\frontend
npx playwright test --config playwright.workbench-read-failure.config.js
npx playwright test --config playwright.workbench-scheduler.config.js
npx playwright test --config playwright.visible-money.config.js
npx playwright test --config playwright.workbench-priority.config.js
npm test
npm run build
```

浏览器套件顺序运行，各自启动隔离5174/8789实例；不改日常5180/8896业务状态。发行包运行方法见[部署说明](deployment.md)。本次升级只需构建并更新Vue静态文件；回退可使用上一发行包前端，保留业务数据库和runtime。

源站管理员成功身份、非零正式财务账本和完整同类规则仍缺少权威回执。该修复没有补造这些证据。

## 最终验收

源失败分支6组，新网页5、原调度5/真实金额2/可见页优先6通过；233单元、238模块构建、21项干净验包通过。1份前端生产文件变化，607份后端逐字节保持；日常37业务键及28/12/2记录数保持。

运行包：`dafuhao-web-20261128-040843.zip`；SHA256：`406de162ba1577941a92e423dffdbc16083ecd897a90d637605a04e4f419d023`。汇总证据：`docs/verification/workbench-read-failure-summary-20261128.json`。
