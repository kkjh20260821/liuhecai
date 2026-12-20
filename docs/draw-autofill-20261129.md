# 录入开奖自动填充

2026-11-29，已发布至当前公网网站。打开后台“开奖管理”对应期次的“录入开奖”时，自动读取该页最新期次记录和已持久化采集日志。已有七球结果立即显示；原为空的期次若在点击后采集已完成，则更新编辑器到最新保存版本并填入号码。

只采用相同彩种、已开奖期号和业务日期的完整七球结果。只把`drawnIssueNumber`视为开奖期号，不把来源的`issueNumber`（下一期）当作中奖期；未到该期配置开奖时间不从来源日志暂填。采集日志只采用成功SYNCED/COMPLETE的同步记录，不采用测试、冲突、失败或不完整记录；同一期多个记录中奖集合或特码不一致时提示核对。

未有结果时明确提示“尚未采集到本期完整开奖结果”，七框保留空白；可点击“重新读取本期采集结果”。此按钮重读本站采集数据，不绕过独立采集器直接反复访问外部来源。已有人工作答时保留输入；需要重新填充应先清空七框。

读取期间输入、关闭、换编辑器/彩种/会话或离开页面，会取消等待并隔离迟到响应。结果更新时使用最新期次修订及时间作为编辑基线；保存仍经过原expectedRevision校验，采集再次更新会要求核对。结果已结算或进入删除保护后不能从迟到读取继续编辑。

没有自动保存、自动结算或修改金额规则。仅更新Vue组件与纯函数，PHP及数据表无变更，后端未重启。

验证：246项前端单元测试、3项新增浏览器场景、7项原开奖维护浏览器回归通过。新增场景包括同期开奖结果自动填入后确认真实保存、上一期期号不可冒充本期、迟到响应不覆盖手工输入及新编辑器。公网验证只打开/取消弹窗，开奖写入0次；当前333期在21:02尚未有完整结果，显示未采集；已保存331期自动显示27、18、03、47、16、14及特码13。

证据：`docs/verification/draw-autofill-20261129/`，包括unit.log、new-browser.log、regression-browser.log、build.log、deployment.json、live.json与截图。发布保留旧哈希assets并最后原子切换HTML；用户需Ctrl+F5刷新旧页面。

复跑：

```powershell
Set-Location D:\liuhecai\frontend
npm test
node node_modules/@playwright/test/cli.js test --config=playwright.draw-autofill.config.js
node node_modules/@playwright/test/cli.js test --config=playwright.lottery-manual.config.js
```

浏览器用独立fixture和5174/8789端口，两个套件顺序执行。旧20261128发行ZIP未包含此增量；当前源代码和已运行dist已更新。回退只恢复前端配套源码与发布前dist，不还原旧订单或开奖状态。
