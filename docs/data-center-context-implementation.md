# 数据中心异步读取与补货回执归属

2026-11-28。数据中心将快照、显示窗口、补货历史和业务员读取绑定当前范围；切换账号立即清除旧数据和补货草稿，切换彩种/期次/玩法/人员或卸载后，旧响应不能再影响当前页面。已发送并保存的补货操作仍保留，同范围结果不明时复用原请求安全重试。

## 依据与修复

先保留[契约](data-center-context-contract.md)和[发布资源片段](evidence/data-center-context-static-20261128.json)，再做隔离环境复现。源HomeView的Jr范围、请求代次检查、同步watch及卸载失效均可由保留资源确认。源账号切换和非空成功补货未经现场验证；本地identity.account保护属于会话隔离要求，不冒充源行为证据。

修复前，挂起旧快照后切换本地UI账号仍显示49行，旧响应能把业务日期改为2099-01-01；实际保存补货但挂起其响应后切换，旧成功提示仍出现。修复后切换时0行，新快照日期2099-02-02保留，旧成功提示为0；已保存requestId仍可从账本读回。测试只转换UI identity，服务端cookie未换账号。真正两个账户的隔离另由原结算回读3项回归验证。

生产仅修改`frontend/src/views/DashboardView.vue`：

- 读取绑定账号、彩种、期次、玩法、人员及代次，独立业务员代次；15秒AbortController超时，旧请求取消且迟到响应二次校验。显示窗口失败仍不阻塞快照。
- 同步范围监听关闭旧对话框，失效旧补货确认及回执；账号变化清空快照、历史、人员、金额、赔率、选号、计划及提示，重新加载。退出后停止认证读取。
- 补货计划保存原范围；POST捕获原请求及独立代次。旧成功/失败/finally不关闭新计划、不释放新提交锁、不在新页面刷新或提示。切换和卸载不撤销已经保存的操作。
- 同一范围丢失响应保留原requestId和body；重试返回同一记录，没有重复写入。复制结果提示也绑定范围。

没有修改PHP、数据库、解析器或金额算法。原JSON/MySQL账本、25份迁移、84表和v16解析身份保持。

## 验证与复现

以下命令在`D:\liuhecai\frontend`顺序运行，使用5174/8789独立fixture，不能与其他浏览器套件并行：

```powershell
npx playwright test --config=playwright.dashboard-context.config.js --reporter=line
npm run test:dashboard -- --reporter=line
npm run test:data-center-settlement -- --reporter=line
npm run test:dashboard-window -- --reporter=line
npm test
npm run build
```

新增7项通过：快照切账号、已保存补货的迟到成功、两笔保存响应交叉返回、新提交锁保护、同请求恢复、人员/历史/窗口迟到、卸载和15秒超时/退出。原数据中心11项、实际结算/撤销及账户范围3项、真实窗口1项通过。单元197项和220模块构建通过。

原数据中心初次10过1失败，因为旧断言等待已被取消的请求返回；改为验证原请求requestfailed后，完整11项通过。新增套件初次因跨测试已保存补货减少可补金额而有1项失败，测试补充独立50元原单，产品未为测试失败改动。原始/转录失败记录及最终日志在[汇总](verification/dashboard-context-summary-20261128.json)中列出。

只读预览验证：在仓库根运行`python tools/verification/verify-dashboard-context-preview.py`，检查5180实际提供的Vue模块与日常业务摘要；37个业务键、28单/12业务员/2反馈保持。不向日常8896提交测试业务。

## 交付与回退

最新ZIP及SHA256见[发布汇总](verification/web-release-summary-20261128.json)。包内RUNBOOK含PHP webman、Vue、数据库、Nginx运行步骤，MODULES列出模块路径，BETTING说明下注及本地参考结算。干净解压后重新安装、197单元、构建字节一致、独立webman实际30元下注/幂等/持久回读共16项验收。

旧构建保留在`backend/runtime/deployment-backups/dashboard-context-20261128/dist`，上一完整源码包保留在`releases/dafuhao-web-20261127-232835.zip`。如需回退，停止提供静态文件后替换为旧dist并验证index及其哈希资源成套，后端和数据库无需回滚。本模块未重跑Nginx资金套件；此前证据仍独立保留。Linux/systemd/TLS现场及源非零财务等价仍未证明。
