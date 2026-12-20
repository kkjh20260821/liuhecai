# 整期清理期号与开奖结果

本轮把已确认的页面功能差异落实到后端最终状态：新提交的整期清理任务完成时，会从活动目录移除期号和开奖结果。此前本地只删单据却保留期号/开奖，源站最新确认文案明确包含两者。编码前证据和边界见[契约](issue-catalog-deletion-contract.md)。

## 状态与事务

原单、图片元数据与关联记录仍按冻结清单分批提交。最后一批、期次目录移除、开奖号码所有SQL版本清除、当前期指针更新、任务COMPLETED和审计写入共用最终事务。SQL故障时这些最终变更一同回滚；此前成功批次保留，可继续原任务。

删除当前期使该彩种current=null，界面提示“当前期未配置”。不会自动挑选历史期收单；管理员可明确指定目录中尚存的一期，或填写期号和未来开奖时间开启新期。未来期未开盘且已无有效前期时，业务当前期仍为空，不能提前收单。另一彩种可继续实际手工和快捷录单。

根事务删除守卫禁止导入、自动源同步、旧编辑请求和原单请求复活已清理范围。原幂等请求在活动行不存在后仍返回同一任务。任务私有catalogSnapshot保存删除前的期次/开奖/管理策略，不在公开任务DTO中返回。既有财务审计、钱包及账户身份保留。

## MySQL与升级

新增 `backend/database/migrations/026_nullable_current_issue.sql`，只将 `runtime_issue_catalog_state.current_issue_number` 改为可空，表总数仍84。原001–025字节保持。`runtime_issue_catalog_entries`不再包含已清理期次，`draw_results`删除该期全部版本；`issues`关系键可继续承担保留财务审计外键，不作为活动目录读取。

更新代码前先备份数据库并运行：

```powershell
Set-Location D:\liuhecai\backend
php scripts/migrate.php
```

然后重启webman，重新构建并部署Vue。JSON开发模式无需DDL。旧版本已经完成的清理任务仍保持原范围，不在升级启动时自动补删其期次；新任务的scope.catalogIncluded显式启用新版范围，避免一次代码升级隐式批量改历史数据。完整安装与运行见[部署说明](deployment.md)。

回退前端可以使用上一ZIP；后端回退前必须先核查是否已有current=null或新范围完成任务，旧版不支持这种目录状态。不要用旧运行快照覆盖新业务数据；数据库/状态恢复只能使用经过核对的整套备份。

## 代码模块

`IssueDeletionService/Scope/Guard/Repository`负责最终目录事务及禁止复活；`IssueCatalog/IssueSchedule`负责明确缺失当前期、独立规则参考和未来期开盘；`MySqlStore/NormalizedBusinessRepository`负责NULL及目录、开奖结果SQL读回。`AdminLotteryService/IssueReadService`支持无当前期设置、列表、开期和确认；规则参考/回归试算及另一彩种快捷任务不再依赖澳门必须有活动当前期。

Vue的 `lotteryManual.js`接受严格的null空态；`AdminLotteryManual.vue`提示管理员明确恢复；`market.js`让业务页清除旧期号和开奖号码并提示未配置；`AdminIssueDeletion.vue`确认页写清期号/开奖也会清理。

## 复跑与证据

```powershell
Set-Location D:\liuhecai
python tools/verification/run-catalog-deletion-checks.py
python tools/verification/run-normalized-business-mysql.py --suite catalog-deletion
python tools/verification/run-normalized-business-mysql.py --suite issue-deletion
python tools/verification/run-normalized-business-mysql.py --suite catalog-deletion-http
Set-Location .\frontend
npx playwright test --config playwright.catalog-deletion.config.js
npx playwright test --config playwright.issue-deletion.config.js
npx playwright test --config playwright.deletion-current.config.js
npx playwright test --config playwright.lottery-manual.config.js
npx playwright test --config playwright.issue-settlement.config.js
npx playwright test --config playwright.quick.config.js
npx playwright test --config playwright.issues.config.js
npm test
npm run build
```

浏览器各套件、MySQL各套件分别顺序运行。全部删除与故障注入只针对隔离fixture和新建验证库；日常5180/8896只升级进程并读取，保留37个业务键及28订单/12业务员/2反馈。

基线日志 `issue-catalog-deletion-before-final-20261128.txt`证明COMPLETED后旧活动期仍存在。新服务19项断言、13套PHP共622断言；MySQL21项覆盖最终事务故障和重启，原清理MySQL13项继续通过。实际网页验证包含无当前期、活动行/开奖移除、另一彩种快捷任务SUCCESS、显式恢复后新单3.00元和空目录未来开期。

真实webman＋MySQL HTTP另有15项检查，包含实际后台timer清理、两次进程重启、两类账户读取及恢复后3.00元入单。MySQL专项共49项，三个自建库均关闭，26次迁移重跑全部SKIP、84表、0遗留故障触发器。其HTTP首次临时库迁移因工作区卷满失败；本轮已关闭库目录已可回退迁移到另一工作区卷，旧故障日志保留，重新在新库完成验证。临时路径记录在`docs/verification/issue-catalog-deletion-temp-relocation-20261128.json`。

首次手动开奖回归出现退出SSE先关闭编辑器、测试随后仍尝试点保存的时序失败；已将测试等待改为并行接受“SSE退出”或“保存触发退出”，未修改生产认证逻辑，并重跑完整套件。

源管理员成功回执仍缺失。移除活动期号/开奖结果已与可见文案对齐，但源服务端自动选择当前期、物理数据库删除和私有审计策略未实证；本地明确未配置恢复策略不冒充源行为。非零财务公式与全站等价仍未证明。

## 最终验收

新网页2、相关回归55通过；PHP13套622断言/19份生产PHP lint、MySQL49断言（真实webman HTTP15）通过；234单元、238模块构建、21项干净验包通过。26迁移/84表，原25迁移逐字节保持；日常37业务键、28/12/2记录保持。

运行包：`dafuhao-web-20261128-042745.zip`；SHA256：`c9dc25c0355d9ee1d99bebf5bca67afeb75691f0ed7b36b53e8c7597ebbbf7c9`。汇总证据：`docs/verification/issue-catalog-deletion-summary-20261128.json`。
