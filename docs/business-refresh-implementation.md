# 网页跨标签业务变化提示

当前发布源脚本中的Vt/Ht桥接逻辑已接入网页：当前标签发送固定 `dafuhao:wechat-business-changed` 事件，其他标签通过 `dafuhao-wechat-business-changed` BroadcastChannel 接收固定 `refresh`；浏览器不支持或拒绝频道时，使用同名localStorage键及原生storage事件。通知不包含账号、订单、金额、凭据或可执行内容。

## 接线与边界

`frontend/src/domain/businessRefresh.js` 提供发布/订阅与业务路由分类。`api.js` 只在支持的录单、删除、修改、插入及业务员配置写入成功解码后发布；读接口、预览、trace、异步任务排队、失败请求不发布。账号在请求期间切换时不代旧身份发布。通知异常不改变已成功业务回执。`SalesView.vue` 在快捷任务已完成的recorded回执补发；`OrderList.vue` 在修改等完成回执补发并保留原标签即时回读。

接收页只通过已有调度器提前一次签名读取，不转发收到的提示，避免循环。实际订单仍由接收方的会话、市场、期次、人员及查询参数读取，草稿/焦点/自动开关/弹窗/导出门禁保留。组件卸载移除事件、频道或storage监听；无频道或存储失败时周期签名检查仍可工作。自动关闭时的源可见两页金额patch另待完成，本轮没有强制重载整表。

## 源证据与本地证明

来源为留存 `docs/evidence/live-assets-2026-11-28/wechatBusinessRefresh-e08W3y1q.js`，SHA256 `991d57d1e8482537ab1510599bb42ca69375a1ff4ad1fdc6f1597bf456d81e15`。Q/zt/Bt/Vt/Ht闭包在受限VM中以EventTarget/channel/storage fixture执行，频道可用、频道缺失、频道拒绝三种情形的发送值、事件次数、订阅清理与本地一致。离线结果见 `docs/verification/business-refresh-source-replay-20261128.json`，不是源站实际多标签写入证明。

两个真实同源网页及隔离webman验证：另一标签实际POST 7.50元单，接收页在下个2秒周期前500ms内的签名读取增量从0变1，并回读相同原单；原生storage回退同样通过。20条连续提示合并为一个读取；香港页收到澳门提示后仍查询香港，不显示澳门订单；清除草稿后才读取、关闭自动时不整表刷新、只读预览和失败写不广播、页面卸载不响应。另有可见下注表单按钮实际入单→其他标签回读12.34元与逐注检查。

首轮6项通过后补充实际表单用例；7项重跑曾在香港切换准备期推进时钟过早而未捕到签名轮询，随后明确等待香港订单响应及期次状态完成，7项全部重跑通过。失败记录为 `business-refresh-market-ready-initial-20261128.txt`；未通过放宽市场隔离断言或更改产品门禁解决。

这是共享当前账号的两个网页与市场隔离证明；没有将其称为两个不同登录身份的跨存储分区广播，亦不将提示当授权。已有后端账号隔离仍是数据边界。本轮不访问源站或写日常预览。

## 重放与部署

```powershell
Set-Location D:\liuhecai\frontend
node --test tests/businessRefresh.test.js
npx playwright test --config playwright.business-refresh.config.js
Set-Location D:\liuhecai
node tools/research/compare-business-refresh.mjs
python tools/verification/run-business-refresh-checks.py
```

浏览器套件依次独占5174/8789。部署只需更新完整dist，PHP和25迁移/84表不变；安装/备份见[部署手册](deployment.md)。源完整站点和非零账务等价仍未证明。

## 最终验收

源闭包3组、新网页7、原调度5/手工10/订单4/实际回执2/快捷重点4通过；222单元、235模块构建、21项干净包验收通过。607份后端保持，日常37业务键摘要、28单/12人员/2反馈保持。

运行包：`dafuhao-web-20261128-033502.zip`；SHA256：`184b2637b48e4e6499e5e98d0113a5ece9d41e48277a145bc932e36c35a11859`。证据：`docs/verification/business-refresh-summary-20261128.json`。
